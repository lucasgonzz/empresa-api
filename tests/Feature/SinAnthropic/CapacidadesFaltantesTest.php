<?php

namespace Tests\Feature\SinAnthropic;

use App\Exceptions\AsistenteIaException;
use App\Models\AiMessage;
use App\Models\AiMessageImagen;
use App\Models\AiTokenUsage;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderScan;
use App\Models\ProviderOrderScanImage;
use App\Http\Controllers\Helpers\asistente_ia\BusquedaPorCodigoDeBarrasIaHelper;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\BusquedaPorCodigoDeBarrasService;
use App\Services\EscaneoFacturaCompraService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\Feature\AsistenteWhatsapp\AsistenteWhatsappTestCase;

/**
 * Misión producto-sin-anthropic (8/12/2026), CA2: lo que DeepSeek NO tiene igual que Claude y el comportamiento
 * definido para cada capacidad (PLAN §2): nunca otro proveedor en silencio, nunca Anthropic.
 *
 * Este archivo lo crea U1 con la capacidad que le toca —la TRANSCRIPCIÓN DE FOTOS del asistente (E12/E13), que
 * hasta hoy iba a Haiku de Anthropic fijo: ahora la lee DeepSeek Flash (`model_vision`, el único DeepSeek que
 * ve imágenes; evidencia: api-docs.deepseek.com/quick_start/pricing, "Vision ✓" en Flash, leída el 8/12/2026)
 * con el thinking apagado—. U3 agrega en este mismo archivo las capacidades de sus flujos (PDF como texto, PDF
 * escaneado, búsqueda web rechazada, relectura del escaneo) en métodos propios.
 *
 * 🔴 Ningún test sale a la red: el fake atiende sólo a DeepSeek y a un host de Anthropic lo frena el freno.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class CapacidadesFaltantesTest extends AsistenteWhatsappTestCase
{
    /** Lo que "lee" el modelo con visión en los fakes. */
    const TRANSCRIPCION = 'Botella de aceite de girasol Natura 1,5 L. Código de barras: 7 798111 212032';

    /** @var array<int, array> Los pedidos que salieron: url, headers y body. */
    protected $salidos = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension(self::SLUG_ASISTENTE);

        Storage::fake('local');

        config([
            'services.deepseek.api_key' => 'sk-deepseek-de-prueba',
            'services.openai.api_key'   => null,
        ]);
    }

    /**
     * Guarda una foto (PNG chico) en el mensaje del dueño.
     *
     * @param  \App\Models\AiMessage  $mensaje
     * @return \App\Models\AiMessageImagen
     */
    protected function guardar_foto_del_turno(AiMessage $mensaje)
    {
        $recurso = imagecreatetruecolor(30, 30);
        ob_start();
        imagepng($recurso);
        $binario = ob_get_clean();

        $path = 'asistente_imagenes/' . $this->comercio->id . '/' . $mensaje->id . '/1.webp';

        Storage::disk('local')->put($path, $binario);

        return AiMessageImagen::create([
            'ai_message_id' => $mensaje->id,
            'user_id'       => $this->comercio->id,
            'orden'         => 1,
            'path'          => $path,
            'mime'          => 'image/webp',
            'bytes'         => strlen($binario),
        ]);
    }

    /**
     * Un turno con una foto del dueño, listo para responder.
     *
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function turno_con_una_foto(): array
    {
        $conversation = $this->conversacion_whatsapp();
        $con_foto     = $this->mensaje($conversation, 'user', 'listo', ['contenido' => '¿Qué producto es?']);

        $this->guardar_foto_del_turno($con_foto);

        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Un fake que anota cada pedido y responde: la transcripción (primer pedido) o el fin de turno (los demás).
     * Un host de Anthropic recibe una respuesta de trampa (el freno igual lo detiene).
     *
     * @param  bool  $falla_la_transcripcion
     * @return void
     */
    protected function fingir_transcripcion(bool $falla_la_transcripcion = false): void
    {
        $this->salidos = [];

        Http::swap(new HttpFactorySinSalida(app('events')));

        Http::fake(function ($request) use ($falla_la_transcripcion) {
            $url = (string) $request->url();

            $this->salidos[] = ['url' => $url, 'headers' => $request->headers(), 'body' => $request->data()];

            if (strpos((string) parse_url($url, PHP_URL_HOST), 'anthropic.com') !== false) {
                return Http::response(['content' => [['type' => 'text', 'text' => 'FOTO 1: trampa de Anthropic']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]], 200);
            }

            if (count($this->salidos) === 1 && $falla_la_transcripcion) {
                return Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'falla de prueba']], 500);
            }

            $texto = count($this->salidos) === 1 ? 'FOTO 1: ' . self::TRANSCRIPCION : 'Es un aceite Natura.';

            return Http::response([
                'model'       => 'deepseek-flash',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => $texto]],
                'usage'       => ['input_tokens' => 900, 'output_tokens' => 60],
            ], 200);
        });
    }

    /**
     * CA2: la foto del asistente se transcribe con DeepSeek Flash: POST a `…/anthropic/v1/messages` con
     * `model = deepseek-flash`, thinking apagado, la clave por `Authorization: Bearer`, SIN `x-api-key` ni
     * `anthropic-version`; el consumo queda con `proveedor = deepseek`; y la respuesta del turno no lleva imágenes.
     *
     * @return void
     */
    public function test_foto_del_asistente_va_a_flash(): void
    {
        $this->fingir_transcripcion();

        [$conversation, $assistant] = $this->turno_con_una_foto();

        $this->assertSame('Es un aceite Natura.', (new AsistenteIaService())->responder($conversation, $assistant));

        $this->assertGreaterThanOrEqual(2, count($this->salidos));

        $transcripcion = $this->salidos[0];
        $headers       = array_change_key_case($transcripcion['headers'], CASE_LOWER);

        $this->assertSame('https://api.deepseek.com/anthropic/v1/messages', $transcripcion['url']);
        $this->assertSame('deepseek-flash', $transcripcion['body']['model']);
        $this->assertSame('disabled', $transcripcion['body']['thinking']['type'], 'Leer una foto no necesita razonar: thinking apagado.');
        $this->assertArrayHasKey('authorization', $headers, 'La clave de DeepSeek viaja por Authorization: Bearer.');
        $this->assertSame(['Bearer sk-deepseek-de-prueba'], $headers['authorization']);
        $this->assertArrayNotHasKey('x-api-key', $headers);
        $this->assertArrayNotHasKey('anthropic-version', $headers);
        $this->assertArrayNotHasKey('anthropic-beta', $headers);

        $bloques = json_encode($transcripcion['body']['messages']);

        $this->assertStringContainsString('"type":"image"', (string) $bloques, 'La transcripción SÍ lleva la imagen.');

        foreach (array_slice($this->salidos, 1) as $salido) {
            $this->assertStringNotContainsString('"type":"image"', (string) json_encode($salido['body']['messages']), 'La respuesta del turno va con el texto transcripto, sin imágenes.');
        }

        $fila = AiTokenUsage::where('user_id', $this->comercio->id)->where('proceso', 'chat_transcripcion_foto')->first();

        $this->assertNotNull($fila, 'La transcripción registra su consumo.');
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame('deepseek-flash', $fila->modelo);

        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }

    /**
     * Con una configuración VIEJA (asistente guardado en Claude y clave de Anthropic cargada) la foto igual la lee
     * DeepSeek: ningún pedido a Anthropic.
     *
     * @return void
     */
    public function test_foto_del_asistente_con_configuracion_vieja_no_llama_a_anthropic(): void
    {
        config(['services.anthropic.api_key' => 'sk-ant-de-prueba-vieja']);
        \Illuminate\Support\Facades\DB::table('users')->where('id', $this->comercio->id)->update(['agente_proveedor' => 'anthropic', 'agente_pensamiento' => 'equilibrado']);

        $this->fingir_transcripcion();

        [$conversation, $assistant] = $this->turno_con_una_foto();

        $this->assertSame('Es un aceite Natura.', (new AsistenteIaService())->responder($conversation, $assistant));

        foreach ($this->salidos as $salido) {
            $this->assertStringNotContainsString('anthropic.com', (string) parse_url($salido['url'], PHP_URL_HOST), 'Salió un pedido a ' . $salido['url']);
        }

        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }

    /**
     * Si DeepSeek no puede leer la foto, el turno termina con el error de transcripción existente (no hay otro
     * proveedor al que caer) y el turno no se manda sin leer las imágenes.
     *
     * @return void
     */
    public function test_si_deepseek_no_puede_leer_la_foto_el_turno_falla_claro_y_sin_otro_proveedor(): void
    {
        config(['services.anthropic.api_key' => 'sk-ant-de-prueba-vieja']);

        $this->fingir_transcripcion(true);

        [$conversation, $assistant] = $this->turno_con_una_foto();

        $mensaje = null;

        try {
            (new AsistenteIaService())->responder($conversation, $assistant);
        } catch (AsistenteIaException $e) {
            $mensaje = $e->getMessage();
        }

        $this->assertNotNull($mensaje, 'Sin poder leer las fotos el turno tiene que fallar.');
        $this->assertStringNotContainsString('Haiku', (string) $mensaje, 'El error no nombra a un modelo de Anthropic.');

        foreach ($this->salidos as $salido) {
            $this->assertStringNotContainsString('anthropic.com', (string) parse_url($salido['url'], PHP_URL_HOST));
            $this->assertStringContainsString('deepseek', $salido['url']);
        }

        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }

    /* =====================================================================
     * U3 — escaneo de facturas (foto) y búsqueda web por código de barras
     * ================================================================== */

    /**
     * Lee una fixture JSON de `tests/Fixtures/SinAnthropic/`.
     *
     * @param  string  $archivo
     * @return array
     */
    protected function fixture_u3(string $archivo): array
    {
        $datos = json_decode((string) file_get_contents(base_path('tests/Fixtures/SinAnthropic/' . $archivo)), true);

        $this->assertIsArray($datos, 'La fixture ' . $archivo . ' no es un JSON válido.');

        return $datos;
    }

    /**
     * Un escaneo del comercio con una foto chica en disco (se borra al terminar).
     *
     * @return \App\Models\ProviderOrderScan
     */
    protected function escaneo_u3_con_foto(): ProviderOrderScan
    {
        $compra = ProviderOrder::create(['provider_id' => 0, 'user_id' => $this->comercio->id]);

        $scan = ProviderOrderScan::create([
            'uuid'              => Str::uuid()->toString(),
            'user_id'           => $this->comercio->id,
            'auth_user_id'      => $this->comercio->id,
            'provider_order_id' => $compra->id,
            'estado'            => 'pendiente',
            'progreso'          => 0,
        ]);

        $relativa = 'provider_order_scans/' . $scan->user_id . '/' . $scan->uuid . '/1.jpg';
        $absoluta = storage_path('app/' . $relativa);

        if (! is_dir(dirname($absoluta))) {
            mkdir(dirname($absoluta), 0777, true);
        }

        $gd = imagecreatetruecolor(120, 90);
        imagefilledrectangle($gd, 0, 0, 119, 89, imagecolorallocate($gd, 235, 235, 235));
        imagejpeg($gd, $absoluta);
        imagedestroy($gd);

        $this->beforeApplicationDestroyed(function () use ($absoluta) {
            if (is_file($absoluta)) {
                @unlink($absoluta);
                @rmdir(dirname($absoluta));
            }
        });

        ProviderOrderScanImage::create([
            'provider_order_scan_id' => $scan->id,
            'provider_order_id'      => $scan->provider_order_id,
            'user_id'                => $scan->user_id,
            'orden'                  => 1,
            'path'                   => $relativa,
            'mime'                   => 'image/jpeg',
            'bytes'                  => filesize($absoluta),
            'nombre_original'        => 'pagina1.jpg',
        ]);

        return $scan;
    }

    /**
     * Fake de DeepSeek que anota los pedidos y contesta con las fixtures en orden (la última se repite). Un host
     * de Anthropic recibe una respuesta de trampa (el freno lo detiene igual).
     *
     * @param  array<int, mixed>  $respuestas  Nombres de fixture o un entero con el status de un error.
     * @return void
     */
    protected function fingir_secuencia_u3(array $respuestas): void
    {
        $this->salidos = [];

        Http::swap(new HttpFactorySinSalida(app('events')));

        Http::fake(function ($request) use ($respuestas) {
            $url = (string) $request->url();

            $this->salidos[] = ['url' => $url, 'headers' => $request->headers(), 'body' => $request->data()];

            if (strpos((string) parse_url($url, PHP_URL_HOST), 'anthropic.com') !== false) {
                return Http::response(['content' => [['type' => 'text', 'text' => '{"trampa": "Anthropic"}']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]], 200);
            }

            if (strpos($url, 'deepseek') === false) {
                return Http::response(['error' => 'host sin stub en el test'], 500);
            }

            $numero    = count(array_filter($this->salidos, function ($salido) {
                return strpos($salido['url'], 'deepseek') !== false;
            })) - 1;
            $respuesta = $respuestas[min($numero, count($respuestas) - 1)];

            if (is_int($respuesta)) {
                return Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'falla de prueba']], $respuesta);
            }

            return Http::response($this->fixture_u3($respuesta), 200);
        });
    }

    /**
     * Los pedidos que salieron a DeepSeek (el endpoint de mensajes), sin contar hosts auxiliares.
     *
     * @return array<int, array>
     */
    protected function pedidos_a_deepseek_u3(): array
    {
        return array_values(array_filter($this->salidos, function ($salido) {
            return strpos($salido['url'], 'api.deepseek.com') !== false;
        }));
    }

    /**
     * CA2: la relectura de revisión del escaneo es de Flash con el razonamiento prendido (Pro no ve la foto), sin
     * `fallbacks` ni header beta de Anthropic; la primera lectura va sin razonar. Todo por `Authorization: Bearer`.
     *
     * @return void
     */
    public function test_escaneo_relectura_flash_con_razonamiento(): void
    {
        $this->fingir_secuencia_u3(['escaneo_factura_mal_leida_flash.json', 'escaneo_factura_flash.json']);

        $lectura = (new EscaneoFacturaCompraService())->escanear($this->escaneo_u3_con_foto());

        $pedidos = $this->pedidos_a_deepseek_u3();

        $this->assertCount(2, $pedidos);
        $this->assertTrue($lectura['lectura']['revisada']);

        $this->assertSame('https://api.deepseek.com/anthropic/v1/messages', $pedidos[1]['url']);
        $this->assertSame('deepseek-flash', $pedidos[0]['body']['model']);
        $this->assertSame('deepseek-flash', $pedidos[1]['body']['model']);
        $this->assertSame('disabled', $pedidos[0]['body']['thinking']['type']);
        $this->assertSame('enabled', $pedidos[1]['body']['thinking']['type']);

        foreach ($pedidos as $pedido) {
            $headers = array_change_key_case($pedido['headers'], CASE_LOWER);

            $this->assertArrayNotHasKey('fallbacks', $pedido['body']);
            $this->assertArrayNotHasKey('anthropic-beta', $headers);
            $this->assertArrayNotHasKey('anthropic-version', $headers);
            $this->assertArrayNotHasKey('x-api-key', $headers);
            $this->assertSame(['Bearer sk-deepseek-de-prueba'], $headers['authorization']);
        }

        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }

    /**
     * Un `.env` que ponga a Pro como modelo del escaneo no manda la foto a Pro (que la reemplaza en silencio por
     * «[Unsupported Image]»): la lectura y la relectura van a Flash, el modelo con visión.
     *
     * @return void
     */
    public function test_escaneo_con_pro_configurado_no_manda_la_foto_a_pro(): void
    {
        config([
            'services.escaneo_factura_compra.model'          => 'deepseek-v4-pro',
            'services.escaneo_factura_compra.model_revision' => 'deepseek-v4-pro',
        ]);

        $this->fingir_secuencia_u3(['escaneo_factura_mal_leida_flash.json', 'escaneo_factura_flash.json']);

        (new EscaneoFacturaCompraService())->escanear($this->escaneo_u3_con_foto());

        foreach ($this->pedidos_a_deepseek_u3() as $pedido) {
            $this->assertSame('deepseek-flash', $pedido['body']['model'], 'La imagen nunca viaja a deepseek-v4-pro.');
            $this->assertStringContainsString('"type":"image"', (string) json_encode($pedido['body']['messages']));
        }
    }

    /**
     * Sin clave de DeepSeek (aunque haya una de Anthropic cargada) el escaneo falla claro, nombrando
     * DEEPSEEK_API_KEY, y no sale ni un pedido a ningún host.
     *
     * @return void
     */
    public function test_escaneo_sin_clave_de_deepseek_falla_claro_y_sin_pedidos(): void
    {
        config(['services.deepseek.api_key' => null, 'services.anthropic.api_key' => 'sk-ant-de-prueba-vieja']);

        $this->fingir_secuencia_u3(['escaneo_factura_flash.json']);

        $mensaje = null;

        try {
            (new EscaneoFacturaCompraService())->escanear($this->escaneo_u3_con_foto());
        } catch (\RuntimeException $e) {
            $mensaje = $e->getMessage();
        }

        $this->assertNotNull($mensaje);
        $this->assertStringContainsString('DEEPSEEK_API_KEY', $mensaje);
        $this->assertStringNotContainsString('ANTHROPIC', $mensaje);
        $this->assertSame([], $this->salidos, 'Sin clave no se hace ningún pedido.');
    }

    /**
     * CA2 / R3: la búsqueda web declara la herramienta de DeepSeek con la forma EXACTA de su doc (fixture citada),
     * sin `max_uses` ni `tool_choice`, con Flash sin razonar y por Bearer; los pedidos van sólo a DeepSeek.
     *
     * @return void
     */
    public function test_busqueda_web_declara_la_herramienta_de_deepseek_tal_cual_su_doc(): void
    {
        $this->fingir_secuencia_u3(['busqueda_web_flash.json']);

        $servicio = new BusquedaPorCodigoDeBarrasService($this->comercio);
        $web      = $servicio->buscar_en_la_web('7799999000018');

        $declaracion = $this->fixture_u3('busqueda_web_declaracion_deepseek.json');

        $this->assertStringContainsString('api-docs.deepseek.com/guides/web_tools', $declaracion['_fuente'], 'La fixture cita la doc oficial.');

        $pedidos = $this->pedidos_a_deepseek_u3();

        $this->assertCount(1, $pedidos);
        $this->assertSame($declaracion['declaracion'], $pedidos[0]['body']['tools']);
        $this->assertSame('deepseek-flash', $pedidos[0]['body']['model']);
        $this->assertSame('disabled', $pedidos[0]['body']['thinking']['type']);
        $this->assertArrayNotHasKey('tool_choice', $pedidos[0]['body']);
        $this->assertSame(['Bearer sk-deepseek-de-prueba'], array_change_key_case($pedidos[0]['headers'], CASE_LOWER)['authorization']);
        $this->assertSame('Cinta Métrica Ferrolux 5 m x 19 mm', $web['nombre']);
        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }

    /**
     * CA2: si DeepSeek rechaza la herramienta (400/422), el helper del asistente dice «No pude buscar … en internet»
     * y el motivo es `busqueda_web_no_disponible`; no se cae a Serper ni a otro proveedor (un solo pedido, a
     * DeepSeek) y tampoco a Anthropic aunque haya una clave vieja cargada.
     *
     * @dataProvider proveedor_de_rechazos
     *
     * @param  int  $status
     * @return void
     */
    public function test_busqueda_web_rechazada_no_cae_a_otro_proveedor(int $status): void
    {
        config([
            'services.serper.api_key'    => 'serper-de-prueba',
            'services.anthropic.api_key' => 'sk-ant-de-prueba-vieja',
        ]);

        $this->fingir_secuencia_u3([$status]);

        $servicio = new BusquedaPorCodigoDeBarrasService($this->comercio);

        $this->assertNull($servicio->buscar_en_la_web('7799999000018'));
        $this->assertSame('busqueda_web_no_disponible', $servicio->motivo_de_falla());

        $resultado = BusquedaPorCodigoDeBarrasIaHelper::buscar($this->comercio->id, '7799999000018');

        $this->assertStringContainsString('No pude buscar', (string) $resultado['error']);
        $this->assertStringContainsString('internet', (string) $resultado['error']);

        foreach ($this->salidos as $salido) {
            $host = (string) parse_url($salido['url'], PHP_URL_HOST);

            $this->assertStringNotContainsString('serper', $host);
            $this->assertStringNotContainsString('anthropic.com', $host);
        }

        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }

    /**
     * @return array<string, array>
     */
    public function proveedor_de_rechazos(): array
    {
        return ['400 herramienta rechazada' => [400], '422 herramienta rechazada' => [422]];
    }

    /**
     * El buscador de DeepSeek que contesta con su bloque de error documentado (`web_search_tool_result_error`) cuenta
     * como «no pude buscar»: sin resultado, sin nombre inventado.
     *
     * @return void
     */
    public function test_busqueda_con_el_bloque_de_error_del_buscador_no_es_un_producto(): void
    {
        $this->fingir_secuencia_u3(['busqueda_web_error_flash.json']);

        $servicio = new BusquedaPorCodigoDeBarrasService($this->comercio);

        $this->assertNull($servicio->buscar_en_la_web('7799999000018'));
        $this->assertSame('busqueda_web_no_disponible', $servicio->motivo_de_falla());
    }

    /**
     * La búsqueda web registra su consumo con `proveedor = deepseek` y el modelo que contestó, y cuenta una vez para el
     * tope diario.
     *
     * @return void
     */
    public function test_busqueda_web_registra_el_consumo_con_proveedor_deepseek(): void
    {
        $this->fingir_secuencia_u3(['busqueda_web_flash.json']);

        $resultado = BusquedaPorCodigoDeBarrasIaHelper::buscar($this->comercio->id, '7799999000018');

        $this->assertSame('Cinta Métrica Ferrolux 5 m x 19 mm', $resultado['nombre']);

        $fila = AiTokenUsage::where('user_id', $this->comercio->id)->where('proceso', BusquedaPorCodigoDeBarrasIaHelper::PROCESO_WEB)->first();

        $this->assertNotNull($fila);
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame('deepseek-flash', $fila->modelo);
        $this->assertSame(1, BusquedaPorCodigoDeBarrasIaHelper::busquedas_web_de_hoy($this->comercio->id));
    }

    /**
     * Sin clave de DeepSeek la búsqueda no sale: motivo `sin_clave_de_deepseek` y cero pedidos.
     *
     * @return void
     */
    public function test_busqueda_web_sin_clave_de_deepseek_no_sale(): void
    {
        config(['services.deepseek.api_key' => null, 'services.anthropic.api_key' => 'sk-ant-de-prueba-vieja']);

        $this->fingir_secuencia_u3(['busqueda_web_flash.json']);

        $servicio = new BusquedaPorCodigoDeBarrasService($this->comercio);

        $this->assertNull($servicio->buscar_en_la_web('7799999000018'));
        $this->assertSame('sin_clave_de_deepseek', $servicio->motivo_de_falla());
        $this->assertSame([], $this->salidos);
    }
}
