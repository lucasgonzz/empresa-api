<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Category;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261217, unidad A13 (W23): un precio final dictado no se aproxima con un porcentaje.
 *
 * Caso real: un dueño tenía 11 artículos a $ 6.300 (precio igual al costo) y pidió «ponerlas a 6580». El asistente
 * convirtió el pedido en «precio final +4,44 %» (la masiva de precio final no acepta `setear`): 6.300 × 1,0444 da
 * $ 6.579,72, no $ 6.580. La propuesta ya calcula `ejemplos_de_precio` (antes → después) pero nadie los comparaba con
 * el precio que la persona había dictado.
 *
 * Lo que se pide: cuando el mensaje dicta un destino («a 6580», «en $6.580», «que queden en…») y algún ejemplo queda a
 * menos de 1 % de ese precio pero distinto, la respuesta suma `precio_pedido` con el número real, el dictado y la
 * salida (precio manual si lo usan; costo `setear` si el precio es igual al costo, avisando que cambia el costo; el
 * margen en masa no queda justo: de a uno con `precio_final_objetivo`). NO bloquea la tarjeta: se arma igual.
 *
 * Los tests corren el helper de la herramienta con la conversación real. «Subilas 4,44 %» (un porcentaje dicho por la
 * persona), y los destinos que sí se alcanzan exactos o están lejos del ejemplo, son de no regresión: no tiene que
 * aparecer `precio_pedido`.
 *
 * @group w17
 */
class W17_13_Precio_final_dictado_en_masiva_Test extends TestCase
{
    use DatabaseTransactions;

    /** Categoría de los 11 artículos. */
    const CATEGORIA = 'Pintureria W17';

    /** @var \App\Models\User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);

        $this->comercio = User::create([
            'name'             => 'Comercio masiva W17',
            'company_name'     => 'Pintureria W17',
            'email'            => 'masiva-w17-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'cauteloso',
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        $categoria = Category::create(['name' => self::CATEGORIA, 'user_id' => $this->comercio->id]);

        // Once artículos con el precio de venta igual al costo ($ 6.300): sin margen, sin precio manual.
        for ($i = 1; $i <= 11; $i++) {
            $articulo = Article::create([
                'name'            => 'Latex W17 ' . str_pad($i, 2, '0', STR_PAD_LEFT),
                'user_id'         => $this->comercio->id,
                'status'          => 'active',
                'category_id'     => $categoria->id,
                // IVA 0 % (id 6 del sembrado de testing): el precio final es el costo, sin IVA que lo mueva.
                'iva_id'          => 6,
                'cost'            => 6300,
                'percentage_gain' => 0,
                'apply_provider_percentage_gain' => 0,
            ]);

            DB::table('articles')->where('id', $articulo->id)->update(['cost' => 6300, 'price' => null, 'final_price' => 6300]);
        }
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Propone «precio final +$porcentaje %» sobre la categoría, con $pedido como mensaje de la persona.
     *
     * @param  string  $pedido
     * @param  float  $porcentaje
     * @return array  La respuesta de la herramienta.
     */
    protected function proponer_precio_final($pedido, $porcentaje = 4.44)
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return PropuestaActualizacionMasivaIaHelper::proponer(
            ContextoDeCargaIa::de_la_conversacion($conversation),
            $assistant,
            [
                'filtros' => [['campo' => 'categoria', 'operador' => 'igual', 'valor' => self::CATEGORIA]],
                'cambios' => [['campo' => 'precio_final', 'operacion' => 'subir_porcentaje', 'valor' => $porcentaje]],
            ]
        );
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA35. 11 artículos a $ 6.300 = costo, «ponerlas a 6580» y precio final +4,44 %: la respuesta trae
     * `precio_pedido` con el 6.580 que se dictó y el 6.579,72 que de verdad quedaría, y la tarjeta se arma igual.
     *
     * @test
     */
    public function ca35_un_precio_dictado_que_el_porcentaje_no_alcanza_se_avisa_y_la_tarjeta_sale_igual()
    {
        $respuesta = $this->proponer_precio_final('Las 11 ponerlas a 6580');

        $this->assertTrue(!empty($respuesta['ok']), 'La tarjeta se arma igual: ' . json_encode($respuesta));
        $this->assertNotNull(AiMessageAction::find($respuesta['tarjeta_id']));

        // Precondición: el ejemplo dice lo que de verdad queda ($ 6.579,72).
        $this->assertMatchesRegularExpression('/6\.579,72/u', json_encode($respuesta['ejemplos_de_precio'], JSON_UNESCAPED_UNICODE));

        $this->assertArrayHasKey('precio_pedido', $respuesta, json_encode(array_keys($respuesta)));

        $aviso = json_encode($respuesta['precio_pedido'], JSON_UNESCAPED_UNICODE);

        $this->assertMatchesRegularExpression('/6\.?580/u', $aviso, 'Dice el precio que se dictó: ' . $aviso);
        $this->assertMatchesRegularExpression('/6\.?579[,.]72/u', $aviso, 'Y el que de verdad queda: ' . $aviso);
    }

    /**
     * CA35 (otras formas de dictar el destino). «a $6.580», «en 6580», «que queden en $ 6.580» también cuentan.
     *
     * @test
     */
    public function ca35_las_otras_formas_de_dictar_el_destino_tambien_avisan()
    {
        foreach (['Poneles el precio a $6.580', 'Quiero que queden en $ 6.580', 'Dejalas en 6580 cada una'] as $pedido) {
            $respuesta = $this->proponer_precio_final($pedido);

            $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));
            $this->assertArrayHasKey('precio_pedido', $respuesta, 'Con «' . $pedido . '».');
        }
    }

    /**
     * CA35 (no regresión). Con «subilas 4,44 %» la persona dictó un PORCENTAJE, no un precio: no hay `precio_pedido`.
     *
     * @test
     */
    public function ca35_si_la_persona_dicta_un_porcentaje_no_hay_aviso()
    {
        $respuesta = $this->proponer_precio_final('Subilas 4,44 %');

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertArrayNotHasKey('precio_pedido', $respuesta);
    }

    /**
     * CA35 (no regresión). Un destino que el porcentaje alcanza justo (6.300 × 1,10 = 6.930) o que queda lejos del
     * ejemplo (menos de 1 % no se cumple: 7.500 está a más de 8 %) tampoco avisa: el aviso es sólo para el «casi».
     *
     * @test
     */
    public function ca35_un_destino_exacto_o_lejano_no_avisa()
    {
        $exacto = $this->proponer_precio_final('Ponelas a 6930', 10);
        $this->assertTrue(!empty($exacto['ok']), json_encode($exacto));
        $this->assertArrayNotHasKey('precio_pedido', $exacto, 'Queda justo en 6.930.');

        $lejano = $this->proponer_precio_final('Ponelas a 7500', 10);
        $this->assertTrue(!empty($lejano['ok']), json_encode($lejano));
        $this->assertArrayNotHasKey('precio_pedido', $lejano, 'Queda a más de 1 % del dictado.');
    }

    /**
     * CA35 (RONDA 2). Con un porcentaje en el mensaje no hay aviso, aunque otro número del mensaje (el del filtro: «de hasta 6585»)
     * quede a menos de 1 % del ejemplo.
     *
     * @test
     */
    public function ca35_con_un_porcentaje_en_el_mensaje_no_hay_aviso_aunque_un_numero_del_filtro_se_parezca()
    {
        $respuesta = $this->proponer_precio_final('Las de hasta 6585 subilas 4,44 %');

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertArrayNotHasKey('precio_pedido', $respuesta);
    }

    /**
     * CA35 (RONDA 2). El destino es el número que SIGUE al verbo de destino, nunca el del filtro: «las que están a 6580 ponerlas a
     * 6900» dicta 6900 (lejos del ejemplo): sin aviso.
     *
     * @test
     */
    public function ca35_el_destino_es_el_que_sigue_al_verbo_y_no_el_del_filtro()
    {
        $respuesta = $this->proponer_precio_final('Las que están a 6580 ponerlas a 6900');

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertArrayNotHasKey('precio_pedido', $respuesta);

        $de_hasta = $this->proponer_precio_final('Las de 6580 o menos pasalas a 6900');

        $this->assertArrayNotHasKey('precio_pedido', $de_hasta);
    }
}
