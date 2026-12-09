<?php

namespace Tests\Feature\ChatIa;

use App\Events\BackgroundProcessUpdated;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\FiltroDeArticulosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RespuestaDeCargaIa;
use App\Http\Controllers\Helpers\ColumnFiltersHelper;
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
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261207, unidad U5 (H5, media) — varias marcas (o proveedores, rubros) en UNA sola masiva.
 *
 * 🔴 EL CASO REAL (Pesca Mayorista, msj 701-704): el dueño pidió subir el costo 7 % a cuatro marcas; el asistente armó cuatro
 * tarjetas de masiva en el mismo mensaje y dos fueron rechazadas («Ya hay actualizaciones de artículos pendientes…»: el sistema
 * procesa de a dos). Con `igual` no hay forma de pedir «Surfish, Bando o Tica» en un filtro: dos filtros de marca se combinan
 * con AND y no alcanzan a nadie.
 *
 * Contrato: operador nuevo `uno_de` para marca, proveedor, rubro y subrubro (valor = los NOMBRES separados por coma), que viaja
 * como `{key: <columna>, type: search, uno_de: [ids]}` hasta `ColumnFiltersHelper::apply()` (whereIn). La pantalla nunca manda
 * `uno_de`: no cambia en nada. Más la regla del prompt: una tarjeta con uno_de, nunca una por cada una.
 *
 * Datos: marcas «Surfish U259» (2 artículos), «Bando U259» (1), «Tica U259» (1) y «Otra U259» (2), costo 1000 cada uno.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U259_Masiva_con_varias_marcas_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User El dueño. */
    protected $comercio;

    /** @var Brand[] Las marcas por nombre corto. */
    protected $marcas = [];

    /** @var Provider[] Los proveedores por nombre corto. */
    protected $proveedores = [];

    /** @var Article[] Los artículos por marca. */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => null]);

        $this->comercio = User::create([
            'name'             => 'Comercio masiva U259',
            'company_name'     => 'Pesquera U259',
            'email'            => 'masiva-u259-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'cauteloso',
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Asistente IA']);

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        foreach (['A', 'B', 'C'] as $letra) {
            $this->proveedores[$letra] = Provider::create(['name' => 'Proveedor ' . $letra . ' U259', 'user_id' => $this->comercio->id]);
        }

        // Marca => [cuántos artículos, proveedor].
        $plan = ['Surfish' => [2, 'A'], 'Bando' => [1, 'B'], 'Tica' => [1, 'A'], 'Otra' => [2, 'C']];

        foreach ($plan as $nombre => $datos) {
            $this->marcas[$nombre] = Brand::create(['name' => $nombre . ' U259', 'user_id' => $this->comercio->id]);

            for ($i = 1; $i <= $datos[0]; $i++) {
                $this->articulos[$nombre][] = Article::create([
                    'name'            => 'zz-u259 ' . $nombre . ' ' . $i,
                    'user_id'         => $this->comercio->id,
                    'status'          => 'active',
                    'cost'            => 1000,
                    'percentage_gain' => 30,
                    'brand_id'        => $this->marcas[$nombre]->id,
                    'provider_id'     => $this->proveedores[$datos[1]]->id,
                    'apply_provider_percentage_gain' => 0,
                ]);
            }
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

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Subile el costo 7% a Surfish, Bando y Tica', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * El input de la herramienta: costo +7 % para las marcas que se pasen con `uno_de`.
     *
     * @param  string  $valor
     * @return array
     */
    protected function input_de_subir_costo($valor)
    {
        return [
            'filtros' => [['campo' => 'marca', 'operador' => 'uno_de', 'valor' => $valor]],
            'cambios' => [['campo' => 'costo', 'operacion' => 'subir_porcentaje', 'valor' => 7]],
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
     * 🔴 CA11 (reproduce H5): UNA tarjeta alcanza a los 4 artículos de Surfish, Bando y Tica, legible «Marca: Surfish U259, Bando
     * U259 o Tica U259»; al confirmar y procesar los 4 quedan con costo 1070 y los 2 de «Otra U259» siguen en 1000. Hoy responde
     * «El operador "uno_de" no sirve…».
     *
     * @test
     */
    public function test_una_tarjeta_para_tres_marcas_y_solo_esas_cambian()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(
            ContextoDeCargaIa::de_la_conversacion($conversation),
            $assistant,
            $this->input_de_subir_costo('Surfish U259, Bando U259, Tica U259')
        );

        $this->assertTrue(!RespuestaDeCargaIa::es_negativa($respuesta), 'La tarjeta tiene que salir: ' . json_encode($respuesta));
        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertSame(4, $respuesta['articulos_alcanzados']);
        $this->assertContains('Marca: Surfish U259, Bando U259 o Tica U259', $respuesta['filtros_legibles']);

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame(4, (int) $accion->datos['total_estimado']);

        $masiva = $this->confirmar_y_procesar($conversation, $assistant, $respuesta);

        $this->assertSame('completed', $masiva->status);

        foreach (['Surfish', 'Bando', 'Tica'] as $marca) {
            foreach ($this->articulos[$marca] as $articulo) {
                $this->assertEquals(1070, $articulo->fresh()->cost, $articulo->name . ' sube 7 %.');
            }
        }

        foreach ($this->articulos['Otra'] as $articulo) {
            $this->assertEquals(1000, $articulo->fresh()->cost, $articulo->name . ' no es de las tres marcas: no cambia.');
        }
    }

    /**
     * 🔴 CA12: con una marca que no existe («Silstar U259») la respuesta es un error que la nombra y no crea tarjeta; y
     * `contar_articulos_por_filtro` con `uno_de` da 4 para las tres marcas y, con dos proveedores, la suma de ambos.
     *
     * @test
     */
    public function test_marca_inexistente_y_conteo_con_uno_de()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(
            ContextoDeCargaIa::de_la_conversacion($conversation),
            $assistant,
            $this->input_de_subir_costo('Surfish U259, Silstar U259')
        );

        $this->assertTrue(RespuestaDeCargaIa::es_negativa($respuesta), 'Con una marca inexistente no hay tarjeta: ' . json_encode($respuesta));
        $this->assertStringContainsString('Silstar U259', $respuesta['error']);
        $this->assertSame(0, AiMessageAction::where('ai_message_id', $assistant->id)->count(), 'No se crea ninguna tarjeta.');

        // El conteo con las tres marcas: 2 + 1 + 1.
        $por_marca = FiltroDeArticulosIaHelper::contar_para_la_ia($this->comercio->id, [
            'filtros' => [['campo' => 'marca', 'operador' => 'uno_de', 'valor' => 'Surfish U259, Bando U259, Tica U259']],
        ]);

        $this->assertTrue($por_marca['ok'], json_encode($por_marca));
        $this->assertSame(4, $por_marca['total']);

        // Con dos proveedores, la suma de ambos: A = Surfish (2) + Tica (1) = 3; B = Bando (1).
        $solo_a = FiltroDeArticulosIaHelper::contar_para_la_ia($this->comercio->id, [
            'filtros' => [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => 'Proveedor A U259']],
        ]);
        $solo_b = FiltroDeArticulosIaHelper::contar_para_la_ia($this->comercio->id, [
            'filtros' => [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => 'Proveedor B U259']],
        ]);

        $por_proveedor = FiltroDeArticulosIaHelper::contar_para_la_ia($this->comercio->id, [
            'filtros' => [['campo' => 'proveedor', 'operador' => 'uno_de', 'valor' => 'Proveedor A U259, Proveedor B U259']],
        ]);

        $this->assertTrue($por_proveedor['ok'], json_encode($por_proveedor));
        $this->assertSame($solo_a['total'] + $solo_b['total'], $por_proveedor['total']);
        $this->assertSame(4, $por_proveedor['total']);
    }

    /**
     * CA13 (la pantalla no cambia): `ColumnFiltersHelper::apply()` con `igual_que` da 2 como hoy; un filtro `search` con
     * `uno_de: []` no filtra por esa columna (los 6 artículos); y con `uno_de` de dos ids, hace whereIn (3). La pantalla nunca
     * manda `uno_de`.
     *
     * @test
     */
    public function test_la_pantalla_sin_uno_de_no_cambia()
    {
        $base = function () {
            return Article::where('user_id', $this->comercio->id)->where('status', 'active');
        };

        $igual = ColumnFiltersHelper::apply($base(), [['key' => 'brand_id', 'type' => 'search', 'igual_que' => $this->marcas['Surfish']->id]], 'article', Article::class);

        $this->assertSame(2, $igual['models']->count(), 'igual_que sigue igual que siempre.');

        $vacio = ColumnFiltersHelper::apply($base(), [['key' => 'brand_id', 'type' => 'search', 'uno_de' => []]], 'article', Article::class);

        $this->assertSame(6, $vacio['models']->count(), 'Un uno_de vacío no filtra por esa columna.');

        $dos = ColumnFiltersHelper::apply($base(), [['key' => 'brand_id', 'type' => 'search', 'uno_de' => [$this->marcas['Surfish']->id, $this->marcas['Bando']->id]]], 'article', Article::class);

        $this->assertSame(3, $dos['models']->count(), 'uno_de con dos ids: whereIn (Surfish 2 + Bando 1).');
    }

    /**
     * 🔴 CA14: el esquema de filtros trae `uno_de` en el enum de operador; la descripción de `proponer_actualizacion_masiva` y el
     * system prompt dicen «UNA tarjeta con uno_de» y «no propongas más de una tarjeta de masiva en el mismo mensaje»; y el
     * esquema ya no manda a «una tarjeta por bodega».
     *
     * @test
     */
    public function test_esquema_descripcion_y_regla_de_una_tarjeta()
    {
        $esquema = HerramientasDeCarga::esquema_de_filtros();

        $this->assertContains('uno_de', $esquema['items']['properties']['operador']['enum']);
        $this->assertStringNotContainsString('una tarjeta por bodega', $esquema['description']);
        $this->assertStringContainsString('uno_de', $esquema['description']);

        $descripcion = '';

        foreach (HerramientasDeCarga::definiciones() as $definicion) {
            if ($definicion['name'] === 'proponer_actualizacion_masiva') {
                $descripcion = $definicion['description'];
            }
        }

        $this->assertStringContainsString('UNA tarjeta con uno_de', $descripcion);
        $this->assertStringContainsString('no propongas más de una tarjeta de masiva en el mismo mensaje', $descripcion);

        list($conversation) = $this->conversacion();

        $prompt = (new AsistenteIaService())->build_system_prompt($conversation, $this->comercio, true);

        $this->assertStringContainsString('UNA tarjeta con uno_de', $prompt);
        $this->assertStringContainsString('no propongas más de una tarjeta de masiva en el mismo mensaje', $prompt);
    }
}
