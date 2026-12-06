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
use App\Models\ArticleDiscount;
use App\Models\ProviderDiscount;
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
 * Misión asistente-diario-20261206, U3 (revisión 1, hallazgo mayor): quitar el proveedor con la masiva del asistente y REVERTIRLA no
 * puede duplicar los descuentos del proveedor.
 *
 * La ida deja provider_id en null y no toca los article_discounts (la guarda «sin proveedor nuevo» de aplicar_al_asignar_proveedor).
 * La vuelta ponía el proveedor otra vez y volvía a materializar sus descuentos sobre artículos que nunca los perdieron: dos filas del
 * 10 %, y el costo y el precio bajaban sin aviso. Con la preferencia aplicar_descuentos_proveedor_al_asignar prendida.
 *
 * @group chat-ia
 */
class U254_Quitar_y_revertir_no_duplica_descuentos_Test extends TestCase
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
            'aplicar_descuentos_proveedor_al_asignar' => 1,
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Asistente IA']);

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        $this->albatros = Provider::create(['name' => 'Albatros U251', 'user_id' => $this->comercio->id]);
        ProviderDiscount::create(['provider_id' => $this->albatros->id, 'percentage' => 10]);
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

            // El descuento del 10 % de Albatros ya cargado en el artículo (lo que dejó una compra o la ficha).
            ArticleDiscount::create([
                'article_id'  => $this->articulos[$i - 1]->id,
                'provider_id' => $this->albatros->id,
                'percentage'  => 10,
                'tipo'        => ArticleDiscount::TIPO_BONIFICACION_PROVEEDOR,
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
     * Quitar el proveedor y revertir deja cada artículo con la misma cantidad de descuentos, el mismo costo y el mismo precio final.
     *
     * @test
     */
    public function test_quitar_y_revertir_no_duplica_los_descuentos_del_proveedor()
    {
        $antes = [];

        foreach ($this->articulos as $articulo) {
            $antes[$articulo->id] = [
                'descuentos' => ArticleDiscount::where('article_id', $articulo->id)->count(),
            ];

            $this->assertSame(1, $antes[$articulo->id]['descuentos'], 'Precondición: un descuento del 10 % por artículo.');
        }

        list($conversation, $assistant) = $this->conversacion();

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_quitar());

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));

        $masiva = $this->confirmar_y_procesar($conversation, $assistant, $respuesta);

        $this->assertSame('completed', $masiva->status);
        $this->assertNull($this->articulos[0]->fresh()->provider_id, 'Precondición: quedó sin proveedor.');

        // El «antes» de costo y precio es el que dejó la ida, calculado por el mismo motor que la vuelta: sin proveedor los
        // descuentos del artículo siguen ahí, así que la reversión no tiene que moverlos.
        foreach ($this->articulos as $articulo) {
            $antes[$articulo->id]['costo']  = (float) $articulo->fresh()->costo_real;
            $antes[$articulo->id]['precio'] = (float) $articulo->fresh()->final_price;
        }

        $reversion = MasiveUpdateHelper::create_pending_revert($masiva, $this->comercio->id);
        MasiveUpdateHelper::process_revert($reversion->fresh(), $masiva->fresh());

        foreach ($this->articulos as $articulo) {
            $this->assertEquals($this->albatros->id, $articulo->fresh()->provider_id);
            $this->assertSame($antes[$articulo->id]['descuentos'], ArticleDiscount::where('article_id', $articulo->id)->count(), $articulo->name . ': mismos descuentos.');
            $this->assertEqualsWithDelta($antes[$articulo->id]['costo'], (float) $articulo->fresh()->costo_real, 0.005, $articulo->name . ': mismo costo.');
            $this->assertEqualsWithDelta($antes[$articulo->id]['precio'], (float) $articulo->fresh()->final_price, 0.005, $articulo->name . ': mismo precio final.');
        }
    }
}
