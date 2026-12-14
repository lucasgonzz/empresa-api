<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\DimensionSearchRunHelper;
use App\Http\Controllers\Helpers\asistente_ia\BloquesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PedidosDeImagenIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Jobs\EnviarPedidoDeImagenAlAdminJob;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiTokenUsage;
use App\Models\IaImagenPedido;
use App\Models\SerperUsageEvent;
use App\Services\ImageSearch\SerperImageSearchProvider;
use App\Services\ProductFacts\ProductFactsResearchService;
use App\Services\ProductFacts\SaldoDeIaAgotado;
use App\Services\ProductFacts\SerperLinkResolver;
use App\Services\ProductFacts\TopeSerperDemo;
use App\Services\ProductFacts\TopeSerperDemoAgotado;
use App\Services\ProductInfoLookupService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\EscondeColumnas;

/**
 * El saldo mensual en dólares lo consumen los tokens, Serper Y las imágenes de OpenAI, y al agotarse frena el
 * agente, las búsquedas pagas de Serper y los pedidos de imagen (misión saldo-mensual-agentes, 14/12/2026;
 * §2.3, §11 y Addendum del plan; CA12 a CA15).
 *
 * Protege:
 *   - el gasto del mes consolidado (tokens + Serper + imágenes con consumo registrado del mes) y su corte;
 *   - `saldo_agotado()`: false sin tope efectivo, true al alcanzarlo;
 *   - el embudo único de Serper (`TopeSerperDemo::ejecutar()`), `agotado()` y los llamadores directos
 *     (proveedor de imágenes, ficha por código de barras, descripción con IA, corrida de medidas): sin llamar a
 *     `google.serper.dev`, sin grabar `serper_usage_events` y con el texto del SALDO, no el de la demo;
 *   - `pedir()` de una imagen con saldo agotado: sin pedido y con el texto del saldo para el modelo;
 *   - el contexto `saldo_ia` que el ERP manda en el alta de la imagen (período YYYY-MM de Argentina y gasto sin
 *     imágenes en micro-USD) sólo cuando el plan tiene un tope efectivo;
 *   - sin cupo diario: tope de interacciones null = responde por más mensajes que haya hoy.
 *
 * Fixture (como el del test 40): hoy = 15/12/2026 12:00 (Argentina), tope US$ 10, tarifa de claude-opus-5 a
 * US$ 25 el millón de salida. Nada sale a la red y no se usa ninguna credencial real.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe ni argumentos nombrados.
 */
class Saldo_mensual_imagenes_y_serper_Test extends AsistenteWhatsappTestCase
{
    use EscondeColumnas;

    /** Clave de Serper de mentira del dueño (alfanumérica, 40). */
    const CLAVE_SERPER = 'dueno9Serper0123456789abcdefABCDEF01234';

    const PRECIOS = [
        'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00'));

        config(['services.serper.api_key' => '']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /* -------------------------------------------------------------------------------------------------
     | El gasto consolidado y el corte
     * ---------------------------------------------------------------------------------------------- */

    /**
     * El gasto del mes suma tokens (3,00) + Serper (11 consultas cobradas a 0,50 = 5,50) + una imagen
     * registrada (0,05); `gasto_sin_imagenes_del_mes()` es lo de siempre. No cuentan: una imagen de
     * noviembre, una de otro dueño ni una imagen sin consumo registrado.
     *
     * @test
     */
    public function el_gasto_del_mes_consolida_tokens_serper_e_imagenes()
    {
        $this->con_tope_de_gasto(10);
        $this->tokens_por(3.00);
        $this->eventos_de_serper();
        $this->guardar_precio_de_serper('0.5');

        $this->imagen_con_consumo($this->comercio, 0.05, '2026-12');
        $this->imagen_con_consumo($this->comercio, 0.40, '2026-11');
        $this->imagen_con_consumo($this->otro_dueno(), 0.40, '2026-12');
        $this->imagen_sin_consumo($this->comercio);

        $dueno = $this->comercio->fresh();

        $this->assertEqualsWithDelta(8.5, TopeDeTokensHelper::gasto_sin_imagenes_del_mes($dueno), 0.000001);
        $this->assertEqualsWithDelta(0.05, TopeDeTokensHelper::gasto_de_imagenes_del_mes($dueno), 0.000001);
        $this->assertEqualsWithDelta(8.55, TopeDeTokensHelper::gasto_del_mes($dueno), 0.000001);
        $this->assertEqualsWithDelta(8.55, TopeDeTokensHelper::estado($dueno)['consumo_usd'], 0.000001);
    }

    /**
     * Base sin migrar (la tabla de imágenes sin las columnas del consumo): el gasto sigue siendo el de
     * tokens + Serper, sin lanzar.
     *
     * @test
     */
    public function sin_las_columnas_del_consumo_el_gasto_no_lanza_y_no_suma_imagenes()
    {
        $this->sin_la_columna('ia_imagen_pedidos', 'costo_usd', function () {
            /* `sin_la_columna()` revierte la transacción: el dueño y sus tokens se arman acá adentro. */
            $this->comercio = $this->otro_dueno();
            $this->con_tope_de_gasto(10);
            $this->tokens_por(3.00);

            $dueno = $this->comercio->fresh();

            $this->assertEqualsWithDelta(3.0, TopeDeTokensHelper::gasto_del_mes($dueno), 0.000001);
            $this->assertFalse(TopeDeTokensHelper::saldo_agotado($dueno));
        });
    }

    /**
     * CA12: tope US$ 10, tokens US$ 9,96 + imagen 0,05 → `saldo_agotado` true; un mensaje por el panel
     * contesta el límite sin despachar el job; `mi-consumo-ia` dice 100 % sin un solo dólar.
     *
     * @test
     */
    public function con_la_imagen_el_saldo_se_agota_y_el_agente_corta_sin_despachar()
    {
        Queue::fake();
        $this->dar_extension();
        $this->con_tope_de_gasto(10);
        $this->tokens_por(9.96);

        $this->assertFalse(TopeDeTokensHelper::saldo_agotado($this->comercio->fresh()), 'Con 9,96 de 10 todavía queda saldo.');

        $this->imagen_con_consumo($this->comercio, 0.05, '2026-12');

        $this->assertTrue(TopeDeTokensHelper::saldo_agotado($this->comercio->fresh()));

        $r = $this->mensaje_por_el_panel();

        $r->assertStatus(201);
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, $r->json('assistant_message.contenido'));
        Queue::assertNotPushed(ResponderMensajeChatIaJob::class);

        $consumo = $this->actingAs($this->comercio, 'sanctum')->getJson('api/mi-consumo-ia');

        $consumo->assertStatus(200);
        $this->assertSame(100, $consumo->json('porcentaje_del_plan'));

        foreach (['consumo_usd', 'tope_usd', 'costo_usd', 'imagenes_usd', '10.01'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $consumo->getContent());
        }
    }

    /**
     * Sin tope de gasto (o sin tabla de precios, que no rige) `saldo_agotado()` es siempre false.
     *
     * @test
     */
    public function sin_tope_efectivo_el_saldo_nunca_se_agota()
    {
        $this->tokens_por(500.00);
        $this->imagen_con_consumo($this->comercio, 4.9, '2026-12');

        $this->assertFalse(TopeDeTokensHelper::saldo_agotado($this->comercio->fresh()), 'Sin tope no hay saldo que agotar.');

        $this->comercio->plan_ia_tope_gasto_usd_mensual = 10;
        $this->comercio->plan_ia_precios = null;
        $this->comercio->save();

        $this->assertFalse(TopeDeTokensHelper::saldo_agotado($this->comercio->fresh()), 'Un tope sin tabla de precios no rige.');
    }

    /**
     * CA15: un paquete sin cupo diario (interacciones null, tokens null) responde aunque el dueño ya tenga
     * muchísimas respuestas hoy, mientras el gasto esté bajo el tope.
     *
     * @test
     */
    public function sin_cupo_diario_el_agente_sigue_respondiendo()
    {
        Queue::fake();
        $this->dar_extension();
        $this->con_tope_de_gasto(10);
        $this->comercio->plan_ia_tope_interacciones_diarias = null;
        $this->comercio->plan_ia_tope_tokens_mensual = null;
        $this->comercio->save();

        $filas = [];

        for ($i = 1; $i <= 500; $i++) {
            $filas[] = [
                'user_id'                     => $this->comercio->id,
                'auth_user_id'                => $this->comercio->id,
                'proceso'                     => 'chat_mensaje',
                'proveedor'                   => 'anthropic',
                'modelo'                      => 'claude-opus-5',
                'input_tokens'                => 0,
                'output_tokens'               => 1,
                'cache_creation_input_tokens' => 0,
                'cache_read_input_tokens'     => 0,
                'referencia_id'               => 900000 + $i,
                'created_at'                  => Carbon::now(),
                'updated_at'                  => Carbon::now(),
            ];
        }

        AiTokenUsage::insert($filas);

        $estado = TopeDeTokensHelper::estado($this->comercio->fresh());

        $this->assertSame(500, $estado['consumo_interacciones']);
        $this->assertFalse($estado['supero']);

        $r = $this->mensaje_por_el_panel();

        $r->assertStatus(201);
        $this->assertNotSame(TopeDeTokensHelper::MENSAJE_LIMITE, $r->json('assistant_message.contenido'));
        $this->assertNotSame(TopeDeTokensHelper::MENSAJE_LIMITE_DIARIO, $r->json('assistant_message.contenido'));
        Queue::assertPushed(ResponderMensajeChatIaJob::class);
    }

    /* -------------------------------------------------------------------------------------------------
     | Serper con el saldo agotado
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA13 (embudo): con el saldo agotado `ejecutar()` tira SaldoDeIaAgotado (que es una
     * TopeSerperDemoAgotado, así los `catch` de siempre la atajan) con el texto del saldo y SIN correr la
     * llamada; `agotado()` da true y los textos son los del saldo, no los de la demo.
     *
     * @test
     */
    public function el_embudo_de_serper_no_llama_con_el_saldo_agotado()
    {
        $this->saldo_agotado_del_dueno();

        $llamo = false;

        try {
            TopeSerperDemo::ejecutar($this->comercio->id, function () use (&$llamo) {
                $llamo = true;

                return 'respuesta';
            });

            $this->fail('Con el saldo agotado ejecutar() no puede llamar.');
        } catch (SaldoDeIaAgotado $e) {
            $this->assertInstanceOf(TopeSerperDemoAgotado::class, $e);
            $this->assertSame(TopeSerperDemo::MENSAJE_SALDO, $e->getMessage());
            $this->assertStringContainsString('saldo de IA', $e->getMessage());
            $this->assertStringNotContainsString('demo', strtolower($e->getMessage()));
        }

        $this->assertFalse($llamo);

        /* Un empleado se resuelve a su dueño. */
        $this->assertTrue(TopeSerperDemo::agotado($this->empleado));
        $this->assertTrue(TopeSerperDemo::agotado($this->comercio->id));
        $this->assertTrue(TopeSerperDemo::agotado($this->comercio->id, true));

        $this->assertSame(TopeSerperDemo::MENSAJE_SALDO, TopeSerperDemo::mensaje($this->comercio->id));
        $this->assertStringContainsString('saldo de IA', TopeSerperDemo::detalle_sin_buscar($this->comercio->id));
        $this->assertStringContainsString('saldo de IA', TopeSerperDemo::criterio_no_buscado($this->comercio->id));
        $this->assertStringNotContainsString('demo', strtolower(TopeSerperDemo::detalle_sin_buscar($this->comercio->id)));

        /* Lo que el SPA lee de la demo no cambia: fuera de una demo, no aplica. */
        $this->assertFalse(TopeSerperDemo::aplica($this->comercio->id));
        $this->assertNull(TopeSerperDemo::restantes($this->comercio->id));
        $this->assertSame(['aplica' => false, 'tope' => null, 'usadas' => null, 'restantes' => null], TopeSerperDemo::estado($this->comercio->id));
    }

    /**
     * CA13: con saldo disponible llama como hoy, y sin tope de gasto nunca frena; los textos son los de la
     * demo (constantes intactas).
     *
     * @test
     */
    public function con_saldo_disponible_o_sin_tope_serper_llama_como_siempre()
    {
        $this->con_tope_de_gasto(10);
        $this->tokens_por(3.00);

        $this->assertFalse(TopeSerperDemo::agotado($this->comercio->id));
        $this->assertSame('ok', TopeSerperDemo::ejecutar($this->comercio->id, function () {
            return 'ok';
        }));
        $this->assertSame(TopeSerperDemo::MENSAJE, TopeSerperDemo::mensaje($this->comercio->id));
        $this->assertSame(TopeSerperDemo::DETALLE_SIN_BUSCAR, TopeSerperDemo::detalle_sin_buscar($this->comercio->id));
        $this->assertSame(TopeSerperDemo::CRITERIO_NO_BUSCADO, TopeSerperDemo::criterio_no_buscado($this->comercio->id));

        $this->comercio->plan_ia_tope_gasto_usd_mensual = 0;
        $this->comercio->save();
        $this->tokens_por(900.00);

        $this->assertFalse(TopeSerperDemo::agotado($this->comercio->id));
        $this->assertSame('ok', TopeSerperDemo::ejecutar($this->comercio->id, function () {
            return 'ok';
        }));
    }

    /**
     * CA13 (llamador directo): el proveedor de imágenes por Serper no sale a la red ni graba un evento, y
     * devuelve el fallo marcado como cupo agotado con el texto del saldo.
     *
     * @test
     */
    public function el_proveedor_de_imagenes_no_busca_con_el_saldo_agotado()
    {
        $this->saldo_agotado_del_dueno();
        Http::fake(['*' => Http::response(['images' => []], 200)]);

        $proveedor = (new SerperImageSearchProvider(self::CLAVE_SERPER))
            ->usageContext(['user_id' => $this->comercio->id, 'process' => 'imagenes']);

        $fallo = $proveedor->buscar('taladro percutor');

        $this->assertTrue(!empty($fallo['tope_demo']), 'El motor lo trata como cupo agotado, no como error.');
        $this->assertStringContainsString('saldo de IA', (string) $fallo['error']);
        $this->assertStringNotContainsString('demo', strtolower((string) $fallo['error']));

        $this->no_se_llamo_a_serper();
    }

    /**
     * CA13 (llamador directo): la ficha por código de barras tira el texto del saldo sin llamar.
     *
     * @test
     */
    public function la_ficha_por_codigo_no_busca_con_el_saldo_agotado()
    {
        $this->saldo_agotado_del_dueno();
        $this->comercio->serper_api_key = self::CLAVE_SERPER;
        $this->comercio->save();
        Http::fake(['*' => Http::response(['organic' => []], 200)]);

        $servicio = app()->make(ProductFactsResearchService::class, ['owner' => $this->comercio->fresh(), 'person' => null]);

        try {
            $servicio->research('7791234567898');

            $this->fail('Con el saldo agotado la ficha no puede buscar.');
        } catch (SaldoDeIaAgotado $e) {
            $this->assertSame(TopeSerperDemo::MENSAJE_SALDO, $e->getMessage());
        }

        $this->no_se_llamo_a_serper();
    }

    /**
     * CA13 (llamador directo): el preview de la descripción con IA no pega a Serper y el error dice el
     * texto del saldo, no «limite de la demo».
     *
     * @test
     */
    public function la_descripcion_con_ia_no_busca_con_el_saldo_agotado()
    {
        $this->saldo_agotado_del_dueno();
        Http::fake(['*' => Http::response(['organic' => []], 200)]);

        $servicio = new ProductInfoLookupService($this->comercio->id, '', '', 0);
        $metodo = new \ReflectionMethod(ProductInfoLookupService::class, 'fetch_serper_web_results');
        $metodo->setAccessible(true);

        $error = null;
        $args = ['taladro percutor 550 w', self::CLAVE_SERPER, &$error];
        $resultado = $metodo->invokeArgs($servicio, $args);

        $this->assertSame([], $resultado);
        $this->assertStringContainsString('saldo de IA', (string) $error);
        $this->assertStringNotContainsString('demo', strtolower((string) $error));

        $this->no_se_llamo_a_serper();
    }

    /**
     * CA13 (pre-chequeo de corridas): la corrida de medidas del catálogo no arranca con el saldo agotado:
     * 422 con el texto del saldo y sin corrida nueva.
     *
     * @test
     */
    public function la_corrida_de_medidas_no_arranca_con_el_saldo_agotado()
    {
        $this->saldo_agotado_del_dueno();

        $corridas = DB::table('dimension_search_runs')->where('user_id', $this->comercio->id)->count();

        $resultado = DimensionSearchRunHelper::crear_del_catalogo($this->comercio->fresh());

        $this->assertSame(422, $resultado['status']);
        $this->assertSame(TopeSerperDemo::MENSAJE_SALDO, $resultado['message']);
        $this->assertNull($resultado['run']);
        $this->assertSame($corridas, DB::table('dimension_search_runs')->where('user_id', $this->comercio->id)->count());
    }

    /**
     * CA13: `/resolve` es gratis y no pasa por el embudo: no se frena con el saldo agotado.
     *
     * @test
     */
    public function resolve_no_se_frena_con_el_saldo_agotado()
    {
        $this->saldo_agotado_del_dueno();
        Http::fake([SerperLinkResolver::URL => Http::response(['organic' => [['link' => 'https://fabricante.test/producto']]], 200)]);

        $cuerpo = ['organic' => [['title' => 'Fuente', 'link' => 'https://www.google.com/goto?url=opaco']]];

        $resuelto = (new SerperLinkResolver())->resolver($cuerpo, self::CLAVE_SERPER, ['user_id' => $this->comercio->id], microtime(true) + 60);

        $this->assertSame('https://fabricante.test/producto', $resuelto['organic'][0]['link']);
        Http::assertSent(function ($request) {
            return $request->url() === SerperLinkResolver::URL;
        });
    }

    /* -------------------------------------------------------------------------------------------------
     | Imagen con el saldo agotado
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA14: con el saldo agotado `pedir()` no deja pedido ni fila nueva y devuelve el texto del saldo para
     * que el agente se lo cuente al dueño; con saldo, el pedido nace como siempre.
     *
     * @test
     */
    public function pedir_una_imagen_con_el_saldo_agotado_no_crea_pedido()
    {
        config([
            'services.admin_api.url'         => 'https://admin.saldo.test',
            'services.admin_api.client_uuid' => 'uuid-del-cliente-de-prueba',
            'services.admin_api.inbound_key' => 'clave-inbound-de-prueba',
        ]);

        $this->con_tope_de_gasto(10);
        $this->tokens_por(3.00);

        $mensaje = $this->mensaje_del_asistente();

        $con_saldo = PedidosDeImagenIaHelper::pedir($this->comercio->id, $mensaje, ['prompt' => 'Una placa de oferta']);

        $this->assertNotNull($con_saldo['pedido'], 'Con saldo el pedido nace como siempre.');

        $this->tokens_por(7.00);

        $antes = IaImagenPedido::where('user_id', $this->comercio->id)->count();

        $sin_saldo = PedidosDeImagenIaHelper::pedir($this->comercio->id, $this->mensaje_del_asistente(), ['prompt' => 'Otra placa']);

        $this->assertNull($sin_saldo['pedido']);
        $this->assertNull($sin_saldo['bloque']);
        $this->assertFalse($sin_saldo['es_error']);
        $this->assertStringContainsString('No se pidió la imagen', $sin_saldo['texto']);
        $this->assertStringContainsString('saldo de IA del mes', $sin_saldo['texto']);
        $this->assertSame($antes, IaImagenPedido::where('user_id', $this->comercio->id)->count());
    }

    /* -------------------------------------------------------------------------------------------------
     | El contexto saldo_ia del alta (Addendum)
     * ---------------------------------------------------------------------------------------------- */

    /**
     * Addendum: el alta ya autenticada lleva `saldo_ia` = {periodo YYYY-MM, gasto_sin_imagenes_microusd entero}
     * cuando el plan tiene tope efectivo. El gasto es el de tokens + Serper (8,50) SIN las imágenes: el admin
     * las suma él, dentro de su lock. La consulta de capacidades no lo lleva.
     *
     * @test
     */
    public function el_alta_manda_el_saldo_sin_imagenes_cuando_hay_tope()
    {
        $this->conectar_con_el_admin();
        $this->con_tope_de_gasto(10);
        $this->tokens_por(3.00);
        $this->eventos_de_serper();
        $this->guardar_precio_de_serper('0.5');
        $this->imagen_con_consumo($this->comercio, 0.75, '2026-12');

        $pedido = $this->pedido_pendiente();

        Http::fake(['admin.saldo.test/*' => Http::sequence()
            ->push(['proveedor' => 'openai', 'acepta_referencia' => true], 200)
            ->push(['ok' => true, 'estado' => 'pendiente', 'proveedor' => 'openai'], 201)]);

        (new EnviarPedidoDeImagenAlAdminJob($pedido->id))->handle();

        $cuerpos = $this->cuerpos_al_admin();

        $this->assertCount(2, $cuerpos);
        $this->assertArrayNotHasKey('saldo_ia', $cuerpos[0], 'La consulta de capacidades no lleva el saldo.');
        $this->assertArrayHasKey('saldo_ia', $cuerpos[1]);
        $this->assertSame(['periodo', 'gasto_sin_imagenes_microusd'], array_keys($cuerpos[1]['saldo_ia']));
        $this->assertSame('2026-12', $cuerpos[1]['saldo_ia']['periodo']);
        $this->assertIsInt($cuerpos[1]['saldo_ia']['gasto_sin_imagenes_microusd']);
        $this->assertSame(8500000, $cuerpos[1]['saldo_ia']['gasto_sin_imagenes_microusd']);
        $this->assertNotNull($pedido->fresh()->enviado_al_admin_en);
    }

    /**
     * Addendum: el mes es el de Argentina. A las 23:30 del 31/12 en Buenos Aires ya es 1/1 en UTC, y el
     * período del alta tiene que seguir siendo 2026-12.
     *
     * @test
     */
    public function el_periodo_del_alta_es_el_mes_de_argentina()
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 23:30:00', 'America/Argentina/Buenos_Aires'));

        $this->conectar_con_el_admin();
        $this->con_tope_de_gasto(10);

        $pedido = $this->pedido_pendiente();

        Http::fake(['admin.saldo.test/*' => Http::sequence()
            ->push(['proveedor' => 'openai', 'acepta_referencia' => true], 200)
            ->push(['ok' => true, 'estado' => 'pendiente', 'proveedor' => 'openai'], 201)]);

        (new EnviarPedidoDeImagenAlAdminJob($pedido->id))->handle();

        $cuerpos = $this->cuerpos_al_admin();

        $this->assertSame('2026-12', $cuerpos[1]['saldo_ia']['periodo']);
        $this->assertSame(0, $cuerpos[1]['saldo_ia']['gasto_sin_imagenes_microusd']);
    }

    /**
     * Addendum: sin tope efectivo (sin tope de gasto, o sin tabla de precios) el alta es la de siempre, sin
     * `saldo_ia`: el admin sigue con el circuito del plan de imágenes (ERP anterior).
     *
     * @test
     */
    public function sin_tope_efectivo_el_alta_no_lleva_saldo_ia()
    {
        $this->conectar_con_el_admin();
        $this->tokens_por(3.00);

        $pedido = $this->pedido_pendiente();

        Http::fake(['admin.saldo.test/*' => Http::sequence()
            ->push(['proveedor' => 'openai', 'acepta_referencia' => true], 200)
            ->push(['ok' => true, 'estado' => 'pendiente', 'proveedor' => 'openai'], 201)]);

        (new EnviarPedidoDeImagenAlAdminJob($pedido->id))->handle();

        $cuerpos = $this->cuerpos_al_admin();

        $this->assertCount(2, $cuerpos);
        $this->assertArrayNotHasKey('saldo_ia', $cuerpos[1]);
        $this->assertSame('uuid-del-cliente-de-prueba', $cuerpos[1]['client_uuid']);
        $this->assertSame($pedido->uuid, $cuerpos[1]['uuid']);

        $this->comercio->plan_ia_tope_gasto_usd_mensual = 10;
        $this->comercio->plan_ia_precios = null;
        $this->comercio->save();

        $segundo = $this->pedido_pendiente();

        /* El primer fake ya tiene la secuencia agotada y gana sobre uno nuevo: se arranca con un cliente HTTP limpio. */
        Http::swap(new \Tests\Fakes\HttpFactorySinSalida(app('events')));
        Http::fake(['admin.saldo.test/*' => Http::sequence()
            ->push(['proveedor' => 'openai', 'acepta_referencia' => true], 200)
            ->push(['ok' => true, 'estado' => 'pendiente', 'proveedor' => 'openai'], 201)]);

        (new EnviarPedidoDeImagenAlAdminJob($segundo->id))->handle();

        $cuerpos = $this->cuerpos_al_admin();

        $this->assertArrayNotHasKey('saldo_ia', end($cuerpos));
    }

    /**
     * El admin, con el nuevo contrato, rechaza el alta con 429 `saldo_ia_agotado` (el saldo del mes se agotó entre
     * el pedido y el alta): es un rechazo DEFINITIVO. El job no lanza (la cola no reintenta), no vuelve a llamar al
     * admin, el pedido queda fallido y el bloque le muestra al dueño el mensaje del saldo del mes.
     *
     * @test
     */
    public function el_429_saldo_ia_agotado_del_admin_es_definitivo_y_le_muestra_el_saldo_al_dueno()
    {
        $this->conectar_con_el_admin();

        $pedido = $this->pedido_pendiente();

        AiMessage::whereKey($pedido->ai_message_id)->update(['bloques' => json_encode([[
            'tipo'   => BloquesIaHelper::TIPO_IMAGEN,
            'uuid'   => $pedido->uuid,
            'estado' => 'pendiente',
        ]])]);

        Http::fake(['admin.saldo.test/*' => Http::sequence()
            ->push(['proveedor' => 'openai', 'acepta_referencia' => true], 200)
            ->push(['code' => 'saldo_ia_agotado', 'message' => 'sin saldo'], 429)]);

        (new EnviarPedidoDeImagenAlAdminJob($pedido->id))->handle();

        $this->assertCount(2, $this->cuerpos_al_admin(), 'Capacidades + alta, sin reintento.');

        $pedido->refresh();

        $this->assertSame('fallida', $pedido->estado);
        $this->assertStringContainsString('saldo_ia_agotado', (string) $pedido->error);

        $bloque = AiMessage::find($pedido->ai_message_id)->bloques[0];

        $this->assertSame('fallida', $bloque['estado']);
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, $bloque['error']);
    }

    /* -------------------------------------------------------------------------------------------------
     | Fixture
     * ---------------------------------------------------------------------------------------------- */

    /**
     * Tope de gasto y tabla de precios, como si los hubiera mandado el admin.
     *
     * @param  float  $tope
     * @return void
     */
    protected function con_tope_de_gasto($tope)
    {
        $this->comercio->plan_ia_tope_gasto_usd_mensual = $tope;
        $this->comercio->plan_ia_precios = json_encode(self::PRECIOS);
        $this->comercio->save();
    }

    /**
     * Deja el saldo del dueño agotado: tope US$ 10, tokens por 9,96 e imagen registrada por 0,05.
     *
     * @return void
     */
    protected function saldo_agotado_del_dueno()
    {
        $this->con_tope_de_gasto(10);
        $this->tokens_por(9.96);
        $this->imagen_con_consumo($this->comercio, 0.05, '2026-12');

        $this->assertTrue(TopeDeTokensHelper::saldo_agotado($this->comercio->fresh()), 'El escenario tiene que dejar el saldo agotado.');
    }

    /**
     * Tokens del mes por `$usd` dólares: salida de claude-opus-5 a US$ 25 el millón.
     *
     * @param  float  $usd
     * @return void
     */
    protected function tokens_por($usd)
    {
        AiTokenUsage::create([
            'user_id'                     => $this->comercio->id,
            'auth_user_id'                => $this->comercio->id,
            'proceso'                     => 'chat_mensaje',
            'proveedor'                   => 'anthropic',
            'modelo'                      => 'claude-opus-5',
            'input_tokens'                => 0,
            'output_tokens'               => (int) round($usd / 25 * 1000000),
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);
    }

    /**
     * 11 consultas cobradas del dueño en diciembre (8 de 1 crédito, 1 sin informar, 1 de 2 créditos, y el
     * resto no cuenta: 3 fallidas y un /resolve).
     *
     * @return void
     */
    protected function eventos_de_serper()
    {
        $en_el_mes = Carbon::parse('2026-12-10 10:00:00');

        for ($i = 0; $i < 8; $i++) {
            $this->evento_de_serper(true, 1, $en_el_mes);
        }

        $this->evento_de_serper(true, null, $en_el_mes);
        $this->evento_de_serper(true, 2, $en_el_mes);

        for ($i = 0; $i < 3; $i++) {
            $this->evento_de_serper(false, null, $en_el_mes);
        }

        $this->evento_de_serper(true, 0, $en_el_mes, SerperLinkResolver::PROCESO);
    }

    /**
     * @param  bool  $ok
     * @param  float|int|null  $creditos
     * @param  \Carbon\Carbon  $cuando
     * @param  string  $proceso
     * @return void
     */
    protected function evento_de_serper($ok, $creditos, $cuando, $proceso = 'imagenes')
    {
        SerperUsageEvent::create([
            'event_uuid'  => (string) Str::uuid(),
            'user_id'     => $this->comercio->id,
            'process'     => $proceso,
            'endpoint'    => 'search',
            'query'       => 'consulta de prueba',
            'ok'          => $ok,
            'http_status' => $ok ? 200 : 500,
            'credits'     => $creditos,
            'occurred_at' => $cuando,
        ]);
    }

    /**
     * El precio por consulta que empujó el admin (tabla de instancia `admin_sync_settings`).
     *
     * @param  string  $precio
     * @return void
     */
    protected function guardar_precio_de_serper($precio)
    {
        DB::table('admin_sync_settings')->updateOrInsert(
            ['key' => 'serper_usd_por_consulta'],
            ['value' => $precio, 'created_at' => now(), 'updated_at' => now()]
        );
    }

    /**
     * Un pedido de imagen del dueño con su consumo ya registrado en el período indicado.
     *
     * @param  \App\Models\User  $dueno
     * @param  float  $costo
     * @param  string  $periodo  YYYY-MM
     * @return \App\Models\IaImagenPedido
     */
    protected function imagen_con_consumo($dueno, $costo, $periodo)
    {
        return IaImagenPedido::create([
            'uuid'                 => (string) Str::uuid(),
            'user_id'              => $dueno->id,
            'prompt'               => 'Una placa',
            'tamano'               => 'cuadrada',
            'estado'               => 'lista',
            'costo_usd'            => $costo,
            'consumo_registrado_en' => Carbon::now(),
            'consumo_periodo'      => $periodo,
        ]);
    }

    /**
     * Un pedido de imagen entregada pero sin consumo informado (admin viejo): no suma.
     *
     * @param  \App\Models\User  $dueno
     * @return \App\Models\IaImagenPedido
     */
    protected function imagen_sin_consumo($dueno)
    {
        return IaImagenPedido::create([
            'uuid'   => (string) Str::uuid(),
            'user_id' => $dueno->id,
            'prompt' => 'Una placa',
            'tamano' => 'cuadrada',
            'estado' => 'lista',
        ]);
    }

    /**
     * Un mensaje del asistente (canal app) donde mostrar la imagen.
     *
     * @return \App\Models\AiMessage
     */
    protected function mensaje_del_asistente()
    {
        $conversacion = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
            'titulo'       => 'Imagen',
        ]);

        return AiMessage::create([
            'ai_conversation_id' => $conversacion->id,
            'rol'                => 'assistant',
            'estado'             => 'listo',
            'contenido'          => 'Te la estoy haciendo.',
            'canal'              => 'app',
        ]);
    }

    /**
     * Un pedido pendiente del dueño, todavía sin enviar al admin.
     *
     * @return \App\Models\IaImagenPedido
     */
    protected function pedido_pendiente()
    {
        $mensaje = $this->mensaje_del_asistente();

        return IaImagenPedido::create([
            'uuid'          => (string) Str::uuid(),
            'user_id'       => $this->comercio->id,
            'ai_message_id' => $mensaje->id,
            'prompt'        => 'Una placa',
            'tamano'        => 'cuadrada',
            'estado'        => 'pendiente',
        ]);
    }

    /**
     * La conexión (falsa) con el admin que necesita el job de alta.
     *
     * @return void
     */
    protected function conectar_con_el_admin()
    {
        config([
            'services.admin_api.url'         => 'https://admin.saldo.test',
            'services.admin_api.client_uuid' => 'uuid-del-cliente-de-prueba',
            'services.admin_api.inbound_key' => 'clave-inbound-de-prueba',
        ]);
    }

    /**
     * Los cuerpos JSON que se mandaron al admin, en orden.
     *
     * @return array<int, array>
     */
    protected function cuerpos_al_admin()
    {
        $cuerpos = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'admin.saldo.test') !== false) {
                $cuerpos[] = json_decode($par[0]->body(), true) ?: [];
            }
        }

        return $cuerpos;
    }

    /**
     * Ninguna llamada salió hacia Serper y no quedó ningún evento de consumo del dueño.
     *
     * @return void
     */
    protected function no_se_llamo_a_serper()
    {
        Http::assertNotSent(function ($request) {
            return strpos($request->url(), 'serper.dev') !== false;
        });

        $this->assertSame(0, SerperUsageEvent::where('user_id', $this->comercio->id)->count());
    }

    /**
     * Manda un mensaje por el chat del panel, el camino que corta el tope.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function mensaje_por_el_panel()
    {
        $conversacion = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
        ]);

        return $this->actingAs($this->comercio, 'sanctum')
                    ->postJson('api/ai-conversations/' . $conversacion->id . '/messages', [
                        'contenido' => '¿Cómo venís hoy?',
                        'acciones'  => true,
                    ]);
    }
}
