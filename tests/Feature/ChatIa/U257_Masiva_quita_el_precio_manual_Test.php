<?php

namespace Tests\Feature\ChatIa;

use App\Events\BackgroundProcessUpdated;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RespuestaDeCargaIa;
use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\MasiveUpdate;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261207, unidad U3 (H3, alta) — la actualización masiva del asistente quita el precio manual.
 *
 * 🔴 EL CASO REAL (Pesca Mayorista, msj 719-722): el dueño pidió «sacales el precio manual» a los 570 artículos que lo tienen y
 * el asistente dijo que no se podía: `precio_manual` sólo acepta `setear`, `subir_porcentaje` y `bajar_porcentaje`, con un número.
 * El motor compartido con la pantalla tampoco vacía (la rama `set_` ignora un valor vacío).
 *
 * Contrato: operación nueva `quitar` SÓLO para `precio_manual`; el form viaja `{type: number, key: set_price, value: null,
 * vaciar: true}`; la pantalla (que no manda `vaciar`) no cambia en nada; el precio vuelve a calcularse con costo y margen; la
 * reversión genérica devuelve el precio manual. Molde: U251 (quitar proveedor, misión de ayer).
 *
 * Datos: tres artículos con precio manual (costo 100, margen 50, `price` 130, 140, 150) y uno sin precio manual.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U257_Masiva_quita_el_precio_manual_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User El dueño. */
    protected $comercio;

    /** @var Article[] Los tres con precio manual. */
    protected $manuales = [];

    /** @var Article El que no tiene precio manual. */
    protected $calculado;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => null]);

        $this->comercio = User::create([
            'name'             => 'Comercio masiva U257',
            'company_name'     => 'Pesquera U257',
            'email'            => 'masiva-u257-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'cauteloso',
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Asistente IA']);

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        foreach ([130, 140, 150] as $indice => $precio) {
            $articulo = Article::create([
                'name'            => 'zz-u257 reel ' . ($indice + 1),
                'user_id'         => $this->comercio->id,
                'status'          => 'active',
                'cost'            => 100,
                'percentage_gain' => 0,
                'price'           => $precio,
                'apply_provider_percentage_gain' => 0,
            ]);

            // El precio final de un precio manual es el manual.
            DB::table('articles')->where('id', $articulo->id)->update(['price' => $precio, 'final_price' => $precio]);

            $this->manuales[] = $articulo->fresh();
        }

        $this->calculado = Article::create([
            'name'            => 'zz-u257 reel calculado',
            'user_id'         => $this->comercio->id,
            'status'          => 'active',
            'cost'            => 100,
            'percentage_gain' => 50,
            'apply_provider_percentage_gain' => 0,
        ]);
    }

    /**
     * Conversación con el assistant pendiente que propone.
     *
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Sacales el precio manual a todos los que lo tengan', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * El input de la herramienta: filtro `precio_manual no_en_blanco` y el cambio `quitar` (sin valor).
     *
     * @param  string  $campo
     * @return array
     */
    protected function input_de_quitar($campo = 'precio_manual')
    {
        return [
            'filtros' => [['campo' => 'precio_manual', 'operador' => 'no_en_blanco']],
            'cambios' => [['campo' => $campo, 'operacion' => 'quitar']],
        ];
    }

    /**
     * Confirma la tarjeta por el endpoint y corre el job a mano (como el worker).
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  array  $respuesta  La respuesta de proponer().
     * @return MasiveUpdate
     */
    protected function confirmar_y_procesar(AiConversation $conversation, AiMessage $assistant, array $respuesta)
    {
        $assistant->estado = 'listo';
        $assistant->save();

        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        Auth::forgetGuards();
        $this->actingAs($this->comercio, 'web');

        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $respuesta['tarjeta_id'] . '/confirmar')->assertStatus(200);

        $masiva = MasiveUpdate::where('user_id', $this->comercio->id)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($masiva);

        Notification::fake();
        MasiveUpdateHelper::process_update($masiva->fresh());

        return $masiva->fresh();
    }

    /**
     * El precio final que daría el cálculo (costo 100, margen 50) para un artículo SIN precio manual, medido con el mismo
     * `ArticleHelper::setFinalPrice` que usa la tanda.
     *
     * @return float
     */
    protected function precio_calculado_de_referencia()
    {
        $referencia = Article::create([
            'name'            => 'zz-u257 referencia',
            'user_id'         => $this->comercio->id,
            'status'          => 'active',
            'cost'            => 100,
            'percentage_gain' => 0,
            'apply_provider_percentage_gain' => 0,
        ]);

        // ->fresh(): Article::create no trae el iva_id que pone la base; la tanda sí lo lee.
        ArticleHelper::setFinalPrice($referencia->fresh(), $this->comercio->id, $this->comercio);

        return (float) $referencia->fresh()->final_price;
    }

    /**
     * 🔴 CA5 (reproduce H3): la tarjeta sale con el renglón «Precio manual → sin precio manual…» y 3 alcanzados; al confirmar y
     * procesar, los 3 quedan con `price` null y su `final_price` calculado por costo y margen; el que no tenía precio manual no
     * se toca; la masiva queda `completed`. Hoy responde el error de `cambio_numerico`.
     *
     * @test
     */
    public function test_masiva_quita_el_precio_manual_y_recalcula()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar());

        $this->assertTrue(!RespuestaDeCargaIa::es_negativa($respuesta), 'La tarjeta tiene que salir: ' . json_encode($respuesta));
        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertSame(3, $respuesta['articulos_alcanzados']);

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame(3, (int) $accion->datos['total_estimado'], 'El estimado de la tarjeta son los 3 con precio manual.');
        $this->assertStringContainsString('Precio manual → sin precio manual', json_encode($accion->presentacion, JSON_UNESCAPED_UNICODE));

        // Nada se aplicó todavía.
        $this->assertEquals(130, $this->manuales[0]->fresh()->price);

        $esperado = $this->precio_calculado_de_referencia();

        $this->assertGreaterThan(0, $esperado, 'Precondición: el cálculo da un precio.');
        $this->assertNotContains($esperado, [130.0, 140.0, 150.0], 'Precondición: el calculado no coincide con ningún manual.');

        $masiva = $this->confirmar_y_procesar($conversation, $assistant, $respuesta);

        $this->assertSame('completed', $masiva->status);

        foreach ($this->manuales as $articulo) {
            $fresco = $articulo->fresh();

            $this->assertNull($fresco->price, $articulo->name . ' quedó sin precio manual.');
            $this->assertEquals($esperado, (float) $fresco->final_price, $articulo->name . ' vuelve al precio calculado con costo y margen.');
        }

        $this->assertNull($this->calculado->fresh()->price, 'El que no tenía precio manual no se toca.');
    }

    /**
     * 🔴 CA6: revertir esa masiva (como lo hace la pantalla) devuelve los tres precios manuales 130, 140 y 150.
     *
     * @test
     */
    public function test_revertir_devuelve_el_precio_manual()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar());

        $this->assertTrue(!empty($respuesta['ok']), 'La tarjeta tiene que salir: ' . json_encode($respuesta));

        $masiva = $this->confirmar_y_procesar($conversation, $assistant, $respuesta);

        $this->assertSame('completed', $masiva->status);
        $this->assertNull($this->manuales[0]->fresh()->price, 'Precondición: la masiva les sacó el precio manual.');
        $this->assertTrue(MasiveUpdateHelper::can_revert($masiva));

        $reversion = MasiveUpdateHelper::create_pending_revert($masiva, $this->comercio->id);
        MasiveUpdateHelper::process_revert($reversion->fresh(), $masiva->fresh());

        foreach ([130, 140, 150] as $indice => $precio) {
            $this->assertEquals($precio, $this->manuales[$indice]->fresh()->price, $this->manuales[$indice]->name . ' recupera su precio manual.');
        }
    }

    /**
     * CA7 (compatibilidad de la pantalla): `apply_form_change` con `{type: number, key: set_price, value: null}` SIN `vaciar` no
     * cambia nada (devuelve null); con `vaciar: true` (lo que manda el asistente) sí lo quita y devuelve el cambio de siempre.
     * `quitar` con `costo` responde el error de hoy («…setear, subir_porcentaje o bajar_porcentaje»).
     *
     * @test
     */
    public function test_sin_vaciar_no_cambia_y_quitar_costo_es_error()
    {
        $articulo = $this->manuales[0];

        $sin_vaciar = MasiveUpdateHelper::apply_form_change($articulo, ['type' => 'number', 'key' => 'set_price', 'value' => null], $this->comercio, $this->comercio->id);

        $this->assertNull($sin_vaciar, 'Sin vaciar (la pantalla) no hay cambio.');
        $this->assertEquals(130, $articulo->fresh()->price, 'El precio manual sigue.');

        // Con `vaciar: true` (lo que manda el asistente) sí.
        $cambio = MasiveUpdateHelper::apply_form_change($articulo->fresh(), ['type' => 'number', 'key' => 'set_price', 'value' => null, 'vaciar' => true], $this->comercio, $this->comercio->id);

        $this->assertNotNull($cambio, 'Con vaciar: true el precio manual se quita.');
        $this->assertSame('price', $cambio['prop_key']);
        $this->assertEquals(130, $cambio['old_value']);
        $this->assertNull($cambio['new_value']);
        $this->assertSame('set', $cambio['operation']);
        $this->assertSame('set_price', $cambio['form_key']);
        $this->assertNull($articulo->fresh()->price);

        // Un artículo que ya no tiene precio manual: nada que quitar.
        $ya_sin_precio = MasiveUpdateHelper::apply_form_change($this->calculado->fresh(), ['type' => 'number', 'key' => 'set_price', 'value' => null, 'vaciar' => true], $this->comercio, $this->comercio->id);

        $this->assertNull($ya_sin_precio, 'Si ya era null no hay cambio.');

        // Para costo (o cualquier otro numérico) sigue el error de hoy.
        list($conversation, $assistant) = $this->conversacion();

        $con_costo = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar('costo'));

        $this->assertTrue(RespuestaDeCargaIa::es_negativa($con_costo));
        $this->assertStringContainsString('setear, subir_porcentaje o bajar_porcentaje', $con_costo['error']);
    }

    /**
     * 🔴 CA8: si uno de los alcanzados no tiene costo, la tarjeta avisa «1 no tiene costo…»; la descripción de la herramienta
     * dice que `precio_manual` además admite quitar y el system prompt trae la regla («nunca digas que no se puede»).
     *
     * @test
     */
    public function test_aviso_sin_costo_descripcion_y_regla()
    {
        list($conversation, $assistant) = $this->conversacion();

        // Con costo en los tres: no hay aviso de costo.
        $sin_aviso = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar());

        $this->assertTrue(!empty($sin_aviso['ok']), 'La tarjeta tiene que salir: ' . json_encode($sin_aviso));
        $this->assertStringNotContainsString('no tiene costo', json_encode(AiMessageAction::find($sin_aviso['tarjeta_id'])->presentacion, JSON_UNESCAPED_UNICODE));

        // Uno de los cuatro con precio manual y sin costo.
        $sin_costo = Article::create([
            'name'    => 'zz-u257 reel sin costo',
            'user_id' => $this->comercio->id,
            'status'  => 'active',
            'cost'    => null,
            'price'   => 160,
            'apply_provider_percentage_gain' => 0,
        ]);

        DB::table('articles')->where('id', $sin_costo->id)->update(['price' => 160, 'final_price' => 160, 'cost' => null]);

        $con_aviso = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar());

        $this->assertTrue(!empty($con_aviso['ok']), json_encode($con_aviso));

        $texto = json_encode(AiMessageAction::find($con_aviso['tarjeta_id'])->presentacion, JSON_UNESCAPED_UNICODE);

        $this->assertMatchesRegularExpression('/1 no tiene costo/u', $texto, 'La tarjeta avisa cuántos no tienen costo: ' . $texto);
        $this->assertStringContainsString('quedan sin precio de venta hasta que les cargues el costo', $texto);

        // La descripción de la herramienta.
        $descripcion = '';

        foreach (HerramientasDeCarga::definiciones() as $definicion) {
            if ($definicion['name'] === 'proponer_actualizacion_masiva') {
                $descripcion = json_encode($definicion, JSON_UNESCAPED_UNICODE);
            }
        }

        $this->assertStringContainsString('precio_manual además admite quitar', $descripcion);

        // La regla del system prompt.
        list($conversation2) = $this->conversacion();

        $prompt = (new AsistenteIaService())->build_system_prompt($conversation2, $this->comercio, true);

        $this->assertStringContainsString('precio_manual quitar', $prompt);
        $this->assertStringContainsString('nunca digas que no se puede', $prompt);
    }
}
