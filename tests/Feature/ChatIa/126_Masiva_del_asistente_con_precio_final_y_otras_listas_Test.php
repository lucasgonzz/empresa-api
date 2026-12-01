<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Precios\MasivaPorLista\MasivaPorListaTestCase;

/**
 * La tarjeta del asistente y la masiva dicen lo mismo con «Precio final» y otras listas (misión
 * precios-masivos-listas, ronda 3, hallazgo H2 de la revisión 2A).
 *
 * El asistente le promete al dueño que a los artículos que calculan con margen el cambio de "Precio
 * manual" "no les mueve el precio". La masiva de la pantalla, en esa cuenta, ahora fija el precio y
 * vacía el margen (regla de la ficha); la que arma el asistente NO tiene que entrar en esa rama:
 * tiene que hacer exactamente lo que su tarjeta promete.
 *
 * Se arma la tarjeta con el helper real, se toma el `update_form` que quedó en ella y se corre por el
 * mismo endpoint que usa la confirmación.
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 ni de PHP 8.1.
 *
 * @group chat-ia
 * @group precios-masivos-listas
 */
class Masiva_del_asistente_con_precio_final_y_otras_listas_Test extends MasivaPorListaTestCase
{
    use \Tests\Support\EjecutaMasivasAsincronas;
    use \Tests\Support\AfterCommitComoEnProduccion;

    const CATEGORIA = 'Adhesivos P126';

    /** @var \App\Models\PriceType */
    protected $precio_final;

    /** @var \App\Models\Article */
    protected $con_margen;

    /** @var \App\Models\Article */
    protected $manual;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ejecutar_after_commit_como_en_produccion();

        Notification::fake();

        config(['services.anthropic.api_key' => null]);

        $this->armar_comercios();

        $this->precio_final = $this->crear_lista_precio_final_del_dueno();

        $categoria = Category::create(['name' => self::CATEGORIA, 'user_id' => $this->dueno->id]);

        $this->con_margen = $this->crear_articulo($this->dueno, ['name' => 'zz-p126 con margen', 'cost' => 100, 'percentage_gain' => 30, 'category_id' => $categoria->id]);
        $this->manual     = $this->crear_articulo($this->dueno, ['name' => 'zz-p126 manual', 'cost' => 100, 'price' => 400, 'category_id' => $categoria->id]);

        $this->recalcular_como_hoy([$this->con_margen->id, $this->manual->id], $this->dueno->id);
    }

    /**
     * Arma la tarjeta del asistente para estos cambios sobre la categoría de prueba.
     *
     * @param  array $cambios
     * @return array [respuesta de proponer, renglones de la tarjeta, update_form de la tarjeta]
     */
    protected function proponer(array $cambios)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Cambiale el precio a la categoría',
            'estado'             => 'listo',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(
            ContextoDeCargaIa::de_la_conversacion($conversation),
            $assistant,
            [
                'filtros' => [['campo' => 'categoria', 'operador' => 'igual', 'valor' => self::CATEGORIA]],
                'cambios' => $cambios,
            ]
        );

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        return [$respuesta, $tarjeta->presentacion['renglones'], $tarjeta->datos['update_form']];
    }

    /**
     * @param  int $article_id
     * @return object
     */
    protected function fila_del_articulo($article_id)
    {
        return DB::table('articles')->where('id', $article_id)->first();
    }

    /**
     * (1) "Setear el precio manual": la tarjeta dice que a uno de los dos no le mueve el precio (el que
     * calcula con margen) y la masiva cumple: ese artículo queda con su margen, sin precio manual y con
     * su precio final; el de precio manual pasa a 500.
     *
     * @return void
     */
    public function test_setear_precio_manual_la_tarjeta_y_la_masiva_dicen_lo_mismo()
    {
        $final_con_margen = (float) $this->fila_del_articulo($this->con_margen->id)->final_price;

        list($respuesta, $renglones, $update_form) = $this->proponer([
            ['campo' => 'precio_manual', 'operacion' => 'setear', 'valor' => 500],
        ]);

        $this->assertContains(
            ['etiqueta' => 'Atención', 'valor' => '1 de 2 artículos no usa precio manual: este cambio no le mueve el precio'],
            $renglones,
            'La tarjeta avisa que a uno no le mueve el precio.'
        );

        $masiva = $this->masiva([$this->con_margen->id, $this->manual->id], $update_form);

        $this->assertSame(1, (int) $masiva->affected_count, 'Cambió sólo el de precio manual, como dice la tarjeta.');

        $a = $this->fila_del_articulo($this->con_margen->id);

        $this->assertNull($a->price, 'Al de margen no se le fija precio manual.');
        $this->assertEqualsWithDelta(30, (float) $a->percentage_gain, 0.005, 'Al de margen no se le vacía el margen.');
        $this->assertEqualsWithDelta($final_con_margen, (float) $a->final_price, 0.005, 'Su precio final no cambia.');

        $m = $this->fila_del_articulo($this->manual->id);

        $this->assertEqualsWithDelta(500, (float) $m->price, 0.005, 'El de precio manual pasa a 500.');
    }

    /**
     * (2) "Subir el precio manual 10 %": a uno no le mueve el precio, al otro sí (400 a 440).
     *
     * @return void
     */
    public function test_subir_precio_manual_la_tarjeta_y_la_masiva_dicen_lo_mismo()
    {
        $final_con_margen = (float) $this->fila_del_articulo($this->con_margen->id)->final_price;

        list($respuesta, $renglones, $update_form) = $this->proponer([
            ['campo' => 'precio_manual', 'operacion' => 'subir_porcentaje', 'valor' => 10],
        ]);

        $this->assertContains(
            ['etiqueta' => 'Atención', 'valor' => '1 de 2 artículos no usa precio manual: este cambio no le mueve el precio'],
            $renglones
        );

        $masiva = $this->masiva([$this->con_margen->id, $this->manual->id], $update_form);

        $this->assertSame(1, (int) $masiva->affected_count);

        $a = $this->fila_del_articulo($this->con_margen->id);

        $this->assertEqualsWithDelta(30, (float) $a->percentage_gain, 0.005, 'Su margen no se toca.');
        $this->assertEqualsWithDelta($final_con_margen, (float) $a->final_price, 0.005, 'Su precio final no cambia.');
        $this->assertEqualsWithDelta(440, (float) $this->fila_del_articulo($this->manual->id)->price, 0.005, '400 + 10 % = 440.');
    }
}
