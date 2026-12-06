<?php

namespace Tests\Feature\ChatIa;

use App\Events\BackgroundProcessUpdated;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RespuestaDeCargaIa;
use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Brand;
use App\Models\ExtencionEmpresa;
use App\Models\MasiveUpdate;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261206, unidad U3 (G3, media) — la actualización masiva del asistente puede dejar a los artículos
 * SIN proveedor.
 *
 * 🔴 EL CASO REAL (Pesca Mayorista, conv. 71, msj 592): el dueño pidió «dejá sin proveedor a los de la marca Varios» y el asistente
 * no pudo: `proveedor` sólo acepta `asignar` con un nombre. El motor compartido con la pantalla tampoco vacía (la rama `search` de
 * `apply_form_change` exige un valor lleno y distinto de 0).
 *
 * Contrato: operación nueva `quitar` SÓLO para `proveedor`; el form viaja con `vaciar: true`; la pantalla (que no manda `vaciar`)
 * no cambia en nada. La reversión genérica devuelve el proveedor.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U251_Masiva_quita_el_proveedor_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User El dueño. */
    protected $comercio;

    /** @var Provider */
    protected $albatros;

    /** @var Brand */
    protected $varios;

    /** @var Article[] Los tres de la marca Varios, con proveedor Albatros. */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => null]);

        $this->comercio = User::create([
            'name'             => 'Comercio masiva U251',
            'company_name'     => 'Pesquera U251',
            'email'            => 'masiva-u251-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'cauteloso',
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Asistente IA']);

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        $this->albatros = Provider::create(['name' => 'Albatros U251', 'user_id' => $this->comercio->id]);
        $this->varios   = Brand::create(['name' => 'Varios U251', 'user_id' => $this->comercio->id]);

        for ($i = 1; $i <= 3; $i++) {
            $this->articulos[] = Article::create([
                'name'            => 'zz-u251 anzuelo ' . $i,
                'user_id'         => $this->comercio->id,
                'status'          => 'active',
                'cost'            => 1000,
                'percentage_gain' => 30,
                'provider_id'     => $this->albatros->id,
                'brand_id'        => $this->varios->id,
                // La columna tiene default 1: sin esto los tres «usan el margen del proveedor» y el caso «sin ninguno» no existe.
                'apply_provider_percentage_gain' => 0,
            ]);
        }
    }

    /**
     * Conversación con el assistant pendiente que propone.
     *
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Dejá sin proveedor a los de la marca Varios', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * El input de la herramienta: marca «Varios U251» y proveedor `quitar` (sin valor).
     *
     * @param  string  $campo
     * @return array
     */
    protected function input_de_quitar($campo = 'proveedor')
    {
        return [
            'filtros' => [['campo' => 'marca', 'operador' => 'igual', 'valor' => 'Varios U251']],
            'cambios' => [['campo' => $campo, 'operacion' => 'quitar']],
        ];
    }

    /**
     * 🔴 CA9 (reproduce G3): la tarjeta sale con el renglón «Proveedor → sin proveedor»; al confirmarla y correr el job los 3
     * artículos quedan con `provider_id` null y la masiva en `completed`. Hoy responde «la única operación es asignar».
     *
     * @test
     */
    public function test_masiva_quita_el_proveedor()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar());

        $this->assertTrue(!RespuestaDeCargaIa::es_negativa($respuesta), 'La tarjeta tiene que salir: ' . json_encode($respuesta));
        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertSame(3, $respuesta['articulos_alcanzados']);

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertContains(
            ['etiqueta' => 'Cambio', 'valor' => 'Proveedor → sin proveedor'],
            $accion->presentacion['renglones']
        );

        // Nada se aplicó todavía.
        $this->assertEquals($this->albatros->id, $this->articulos[0]->fresh()->provider_id);

        $masiva = $this->confirmar_y_procesar($conversation, $assistant, $respuesta);

        $this->assertSame('completed', $masiva->status);

        foreach ($this->articulos as $articulo) {
            $this->assertNull($articulo->fresh()->provider_id, $articulo->name . ' quedó sin proveedor.');
        }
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
     * 🔴 CA10: revertir esa masiva (como lo hace la pantalla) devuelve los 3 artículos a Albatros.
     *
     * @test
     */
    public function test_revertir_devuelve_el_proveedor()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar());

        $this->assertTrue(!empty($respuesta['ok']), 'La tarjeta tiene que salir: ' . json_encode($respuesta));

        $masiva = $this->confirmar_y_procesar($conversation, $assistant, $respuesta);

        $this->assertSame('completed', $masiva->status);
        $this->assertNull($this->articulos[0]->fresh()->provider_id, 'Precondición: la masiva los dejó sin proveedor.');
        $this->assertTrue(MasiveUpdateHelper::can_revert($masiva));

        $reversion = MasiveUpdateHelper::create_pending_revert($masiva, $this->comercio->id);
        MasiveUpdateHelper::process_revert($reversion->fresh(), $masiva->fresh());

        foreach ($this->articulos as $articulo) {
            $this->assertEquals($this->albatros->id, $articulo->fresh()->provider_id, $articulo->name . ' vuelve a Albatros.');
        }
    }

    /**
     * CA11 (compatibilidad de la pantalla): `apply_form_change` con `{type: search, key: provider_id, value: 0}` y con `value: null`
     * SIN `vaciar` no cambia el proveedor (devuelve null); con `vaciar: true` sí lo vacía y devuelve el cambio de siempre
     * (operation set, form_key provider_id). `quitar` con `categoria` responde el error de hoy.
     *
     * @test
     */
    public function test_la_pantalla_sin_vaciar_no_cambia_nada()
    {
        $articulo = $this->articulos[0];

        $con_cero = MasiveUpdateHelper::apply_form_change($articulo, ['type' => 'search', 'key' => 'provider_id', 'value' => 0], $this->comercio, $this->comercio->id);
        $con_null = MasiveUpdateHelper::apply_form_change($articulo->fresh(), ['type' => 'search', 'key' => 'provider_id', 'value' => null], $this->comercio, $this->comercio->id);

        $this->assertNull($con_cero, 'Con value 0 (la pantalla) no hay cambio.');
        $this->assertNull($con_null, 'Con value null y sin vaciar (la pantalla) no hay cambio.');
        $this->assertEquals($this->albatros->id, $articulo->fresh()->provider_id, 'El proveedor sigue.');

        // Con `vaciar: true` (lo que manda el asistente) sí.
        $cambio = MasiveUpdateHelper::apply_form_change($articulo->fresh(), ['type' => 'search', 'key' => 'provider_id', 'value' => null, 'vaciar' => true], $this->comercio, $this->comercio->id);

        $this->assertNotNull($cambio, 'Con vaciar: true el proveedor se quita.');
        $this->assertSame('provider_id', $cambio['prop_key']);
        $this->assertEquals($this->albatros->id, $cambio['old_value']);
        $this->assertNull($cambio['new_value']);
        $this->assertSame('set', $cambio['operation']);
        $this->assertSame('provider_id', $cambio['form_key']);
        $this->assertNull($articulo->fresh()->provider_id);

        // Para categoría (o cualquier otra relación) sigue el error de hoy.
        list($conversation, $assistant) = $this->conversacion();

        $con_categoria = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar('categoria'));

        $this->assertTrue(RespuestaDeCargaIa::es_negativa($con_categoria));
        $this->assertStringContainsString('la única operación es asignar', $con_categoria['error']);
    }

    /**
     * CA12: si uno de los alcanzados usa el margen del proveedor (`apply_provider_percentage_gain = 1`), la tarjeta trae el aviso
     * «1 usa el margen del proveedor: sin proveedor, su precio se recalcula sin ese margen.». Sin ninguno, no hay aviso.
     *
     * @test
     */
    public function test_aviso_de_margen_del_proveedor()
    {
        list($conversation, $assistant) = $this->conversacion();

        $sin_aviso = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar());

        $this->assertTrue(!empty($sin_aviso['ok']), 'La tarjeta tiene que salir: ' . json_encode($sin_aviso));
        $this->assertStringNotContainsString('margen del proveedor', json_encode(AiMessageAction::find($sin_aviso['tarjeta_id'])->presentacion, JSON_UNESCAPED_UNICODE), 'Sin artículos con margen del proveedor no hay aviso.');

        $this->articulos[1]->apply_provider_percentage_gain = 1;
        $this->articulos[1]->save();

        $con_aviso = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar());

        $this->assertTrue(!empty($con_aviso['ok']), json_encode($con_aviso));

        $texto = json_encode(AiMessageAction::find($con_aviso['tarjeta_id'])->presentacion, JSON_UNESCAPED_UNICODE);

        $this->assertMatchesRegularExpression('/1 usa(n)? el margen del proveedor/u', $texto, 'La tarjeta avisa cuántos usan el margen del proveedor: ' . $texto);
        $this->assertStringContainsString('sin proveedor, su precio se recalcula sin ese margen', $texto);
    }
}
