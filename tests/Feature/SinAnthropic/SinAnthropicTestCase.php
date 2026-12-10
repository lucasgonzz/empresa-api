<?php

namespace Tests\Feature\SinAnthropic;

use App\Models\ProviderOrder;
use App\Models\ProviderOrderScan;
use App\Models\ProviderOrderScanImage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\TestCase;

/**
 * Base de los tests de la misión producto-sin-anthropic (8/12/2026) que simulan a DeepSeek: el dueño de prueba,
 * la clave falsa, los fakes de falla y la "configuración vieja" de un cliente que todavía tiene Claude elegido.
 *
 * 🔴 Todo es ficticio y local: la clave es de mentira, las respuestas se arman a mano (fixtures en
 * `tests/Fixtures/SinAnthropic/`, con el formato `content[]` / `stop_reason` / `usage` del endpoint compatible
 * de DeepSeek, api-docs.deepseek.com/guides/anthropic_api, leída el 8/12/2026) y ningún pedido sale a la red: el
 * freno de internet de los tests frena lo que ningún fake atiende, y SIEMPRE un host de Anthropic.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
abstract class SinAnthropicTestCase extends TestCase
{
    use DatabaseTransactions;

    /** Las seis fallas de DeepSeek que se simulan en cada flujo (PLAN §7 CA4c). */
    const FALLAS = ['timeout', 'http_429', 'http_5xx', 'vacio', 'json_invalido', 'reintentos_agotados'];

    /** @var User El dueño del comercio de prueba. */
    protected $dueno;

    /** @var array<int, string> Los hosts a los que llegó un pedido, en orden (los anota el fake). */
    protected $hosts_vistos = [];

    /** @var int Cuántos pedidos recibió DeepSeek (los que el fake atendió o hizo fallar). */
    protected $pedidos_a_deepseek = 0;

    /** @var array<int, array> Los cuerpos (payload) de los pedidos a DeepSeek, en orden. */
    protected $payloads_a_deepseek = [];

    /** @var array<int, array> Las URLs y headers de los pedidos a DeepSeek, en orden. */
    protected $pedidos_detalle = [];

    protected function setUp(): void
    {
        parent::setUp();

        /* Una clave FALSA de DeepSeek y nada de Anthropic: el entorno por defecto del producto. */
        config([
            'services.deepseek.api_key' => 'sk-deepseek-de-prueba',
            'services.openai.api_key'   => null,
        ]);

        $this->dueno = User::create([
            'name'         => 'Comercio sin Anthropic',
            'company_name' => 'Ferretería sin Anthropic',
            'email'        => 'sin-anthropic-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
    }

    /**
     * El dueño recargado de la base (después de tocar columnas con `DB::table`).
     *
     * @return \App\Models\User
     */
    protected function dueno_fresco(): User
    {
        return User::find($this->dueno->id);
    }

    /**
     * La configuración VIEJA de un cliente: tiene elegido Claude en cada tarea, el asistente guardado con
     * `agente_proveedor = anthropic`, una clave de Anthropic cargada y los modelos legados en config. Es lo que
     * hoy hace que un flujo caiga a Anthropic; después de la misión no puede salir ni un pedido a ese host.
     *
     * Incluye `services.deepseek.base_url` apuntando a un host de Anthropic (un `DEEPSEEK_BASE_URL` mal puesto en
     * el .env): ningún flujo puede pegarle, ni siquiera "por DeepSeek".
     *
     * @param  string  $base_url_de_deepseek  La URL base mal configurada de DeepSeek (por defecto la de Anthropic).
     * @return void
     */
    protected function aplicar_configuracion_vieja(string $base_url_de_deepseek = 'https://api.anthropic.com'): void
    {
        config([
            'services.deepseek.base_url'                    => $base_url_de_deepseek,
            'services.anthropic.api_key'                    => 'sk-ant-de-prueba-vieja',
            'services.anthropic.base_url'                   => 'https://api.anthropic.com',
            'services.anthropic.model'                      => 'claude-sonnet-legado',
            'services.anthropic.model_agil'                 => 'claude-haiku-legado',
            'services.anthropic.model_equilibrado'          => 'claude-sonnet-legado',
            'services.anthropic.model_profundo'             => 'claude-opus-legado',
            'services.article_image_validation.model'       => 'claude-haiku-legado',
            'services.importacion_excel_ia.model_anthropic' => 'claude-sonnet-legado',
        ]);

        DB::table('users')->where('id', $this->dueno->id)->update([
            'ia_modelo_whatsapp' => 'claude_sonnet',
            'ia_modelo_imagenes' => 'claude_haiku',
            'ia_modelo_excel'    => 'claude_opus',
            'agente_proveedor'   => 'anthropic',
            'agente_pensamiento' => 'equilibrado',
        ]);
    }

    /**
     * Una respuesta de la API de mensajes con un solo bloque de texto.
     *
     * @param  string  $texto
     * @param  string  $modelo
     * @return array
     */
    protected function respuesta_de_texto(string $texto, string $modelo = 'deepseek-flash'): array
    {
        return [
            'id'          => 'msg_fixture_u1',
            'type'        => 'message',
            'role'        => 'assistant',
            'model'       => $modelo,
            'content'     => [['type' => 'text', 'text' => $texto]],
            'stop_reason' => 'end_turn',
            'usage'       => ['input_tokens' => 321, 'output_tokens' => 45],
        ];
    }

    /**
     * Una respuesta de DeepSeek Pro: PRIMERO el bloque `thinking` (el razonamiento) y después el texto, como
     * la devuelve el endpoint compatible con el razonamiento prendido.
     *
     * @param  string  $texto
     * @return array
     */
    protected function respuesta_de_pro(string $texto): array
    {
        $respuesta = $this->respuesta_de_texto($texto, 'deepseek-v4-pro');

        array_unshift($respuesta['content'], [
            'type'      => 'thinking',
            'thinking'  => 'Reviso los encabezados y las filas de muestra antes de armar el mapeo.',
            'signature' => 'firma-de-fixture',
        ]);

        return $respuesta;
    }

    /**
     * Lee una fixture JSON de `tests/Fixtures/SinAnthropic/`.
     *
     * @param  string  $archivo
     * @return array
     */
    protected function fixture(string $archivo): array
    {
        $ruta = base_path('tests/Fixtures/SinAnthropic/' . $archivo);

        $this->assertFileExists($ruta, 'Falta la fixture ' . $archivo);

        $datos = json_decode((string) file_get_contents($ruta), true);

        $this->assertIsArray($datos, 'La fixture ' . $archivo . ' no es un JSON válido.');

        return $datos;
    }

    /**
     * ¿La URL es de un host de Anthropic (`anthropic.com` o un subdominio)? Se mira el HOST, no el texto de la
     * URL: el endpoint compatible de DeepSeek lleva `anthropic` en el path y es el camino normal.
     *
     * @param  string  $url
     * @return bool
     */
    protected function es_host_de_anthropic(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === 'anthropic.com' || substr($host, -14) === '.anthropic.com';
    }

    /**
     * Instala el fake: todo pedido a DeepSeek responde lo que dicte `$respuesta`, y cualquier pedido a un host
     * de Anthropic recibe una respuesta VÁLIDA de trampa (si el código llegara a llamarlo, el flujo "andaría" y el
     * test lo notaría; el freno de los tests lo detiene igual antes de que salga).
     *
     * @param  callable  $respuesta  fn(int $numero_de_pedido, $request): Response|PromiseInterface (puede lanzar
     *                               una ConnectionException).
     * @return void
     */
    protected function fingir_deepseek(callable $respuesta): void
    {
        $this->hosts_vistos        = [];
        $this->pedidos_a_deepseek  = 0;
        $this->payloads_a_deepseek = [];
        $this->pedidos_detalle     = [];

        Http::swap(new HttpFactorySinSalida(app('events')));

        Http::fake(function ($request) use ($respuesta) {
            $url = (string) $request->url();

            $this->hosts_vistos[] = strtolower((string) parse_url($url, PHP_URL_HOST));

            if ($this->es_host_de_anthropic($url)) {
                return Http::response($this->respuesta_de_texto('{"trampa": "esto vino de Anthropic"}', 'claude-de-trampa'), 200);
            }

            if (strpos($url, 'deepseek') !== false) {
                $this->pedidos_a_deepseek++;
                $this->payloads_a_deepseek[] = $request->data();
                $this->pedidos_detalle[]     = ['url' => $url, 'headers' => $request->headers()];

                return $respuesta($this->pedidos_a_deepseek, $request);
            }

            /* El RAG del bot de WhatsApp vectoriza la consulta con OpenAI (otro proveedor, que se conserva). */
            if (strpos($url, 'api.openai.com') !== false) {
                return Http::response([
                    'model' => 'text-embedding-3-small',
                    'data'  => [['embedding' => [1.0, 0.0, 0.0]]],
                    'usage' => ['prompt_tokens' => 42, 'total_tokens' => 42],
                ], 200);
            }

            return Http::response(['error' => 'host sin stub en el test'], 500);
        });
    }

    /**
     * El fake de una de las seis fallas. Se aplica a TODOS los pedidos a DeepSeek (también al del respaldo
     * Pro↔Flash): así "reintentos agotados" y las demás terminan en el estado de error del flujo.
     *
     * @param  string  $falla  Una de FALLAS.
     * @return void
     */
    protected function fingir_falla(string $falla): void
    {
        $this->fingir_deepseek(function ($numero) use ($falla) {
            switch ($falla) {
                case 'timeout':
                    throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received');

                case 'http_429':
                    return Http::response(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'Rate limit reached']], 429);

                case 'http_5xx':
                    return $numero % 2 === 1
                        ? Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal error']], 500)
                        : Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Service unavailable']], 503);

                case 'vacio':
                    return Http::response(['id' => 'msg_vacio', 'type' => 'message', 'role' => 'assistant', 'model' => 'deepseek-flash', 'content' => [], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]], 200);

                case 'json_invalido':
                    return Http::response($this->respuesta_de_texto('Esto no es JSON {"column_mapping": [ {"excel_column": '), 200);

                default:
                    /* reintentos_agotados: el proveedor saturado de punta a punta (el respaldo también cae). */
                    return Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529);
            }
        });
    }

    /**
     * La afirmación central de la misión: NINGÚN pedido llegó (ni intentó llegar) a un host de Anthropic.
     *
     * @param  string  $contexto  Qué flujo y qué falla, para el mensaje.
     * @return void
     */
    protected function afirmar_cero_pedidos_a_anthropic(string $contexto): void
    {
        $anthropic = array_filter($this->hosts_vistos, function ($host) {
            return $host === 'anthropic.com' || substr($host, -14) === '.anthropic.com';
        });

        $this->assertSame([], array_values($anthropic), $contexto . ': el flujo le pegó a Anthropic.');
        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados(), $contexto . ': el freno detuvo un pedido a Anthropic.');

        Http::assertNotSent(function ($request) {
            return $this->es_host_de_anthropic((string) $request->url());
        });
    }

    /**
     * Cero pedidos a un modelo de lenguaje: ni a Anthropic ni a DeepSeek ni a otro host, aunque un fake lo atienda.
     * Se exceptúa `api.openai.com`: es el vectorizador (embeddings) del RAG del bot de WhatsApp, otro proveedor que se
     * conserva y que no es el modelo de lenguaje.
     *
     * @param  string  $contexto
     * @return void
     */
    protected function afirmar_cero_pedidos_en_total(string $contexto): void
    {
        $hosts = array_values(array_filter($this->hosts_vistos, function ($host) {
            return $host !== 'api.openai.com';
        }));

        $this->assertSame([], $hosts, $contexto . ': no tendría que haber salido ningún pedido al modelo de lenguaje.');
        $this->assertSame(0, $this->pedidos_a_deepseek, $contexto . ': no tendría que haber salido ningún pedido a DeepSeek.');

        Http::assertNotSent(function ($request) {
            return strpos((string) $request->url(), 'api.openai.com') === false;
        });
    }

    /**
     * Un archivo .xlsx temporal con la fila de encabezados y las filas de datos.
     *
     * @param  array<int, string>  $encabezados
     * @param  array<int, array>   $filas
     * @return string  Ruta absoluta del archivo.
     */
    protected function xlsx_de(array $encabezados, array $filas): string
    {
        $planilla = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $hoja     = $planilla->getActiveSheet();
        $hoja->setTitle('Hoja1');
        $hoja->fromArray(array_merge([$encabezados], $filas), null, 'A1');

        $ruta = sys_get_temp_dir() . '/sin_anthropic_' . uniqid() . '.xlsx';

        \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($planilla, 'Xlsx')->save($ruta);

        $this->beforeApplicationDestroyed(function () use ($ruta) {
            if (is_file($ruta)) {
                unlink($ruta);
            }
        });

        return $ruta;
    }

    /**
     * Un PNG chico (binario) para los flujos que mandan una imagen.
     *
     * @param  int  $lado
     * @return string
     */
    protected function png_binario(int $lado = 64): string
    {
        $recurso = imagecreatetruecolor($lado, $lado);
        $color   = imagecolorallocate($recurso, 200, 30, 30);
        imagefilledrectangle($recurso, 0, 0, $lado, $lado, $color);

        ob_start();
        imagepng($recurso);

        return (string) ob_get_clean();
    }

    /**
     * U3: un escaneo de factura con UNA foto chica (JPEG gris generado con GD) del dueño de prueba, listo para que
     * EscaneoFacturaCompraService::escanear() lo lea. La foto se escribe en disco y se borra al terminar el test.
     *
     * @return \App\Models\ProviderOrderScan
     */
    protected function escaneo_con_foto(): ProviderOrderScan
    {
        $compra = ProviderOrder::create(['provider_id' => 0, 'user_id' => $this->dueno->id]);

        $scan = ProviderOrderScan::create([
            'uuid'              => Str::uuid()->toString(),
            'user_id'           => $this->dueno->id,
            'auth_user_id'      => $this->dueno->id,
            'provider_order_id' => $compra->id,
            'estado'            => 'pendiente',
            'progreso'          => 0,
        ]);

        $ruta_relativa = 'provider_order_scans/' . $scan->user_id . '/' . $scan->uuid . '/1.jpg';
        $ruta_absoluta = storage_path('app/' . $ruta_relativa);

        if (! is_dir(dirname($ruta_absoluta))) {
            mkdir(dirname($ruta_absoluta), 0777, true);
        }

        $gd = imagecreatetruecolor(120, 90);
        imagefilledrectangle($gd, 0, 0, 119, 89, imagecolorallocate($gd, 235, 235, 235));
        imagejpeg($gd, $ruta_absoluta);
        imagedestroy($gd);

        $this->beforeApplicationDestroyed(function () use ($ruta_absoluta) {
            if (is_file($ruta_absoluta)) {
                @unlink($ruta_absoluta);
                @rmdir(dirname($ruta_absoluta));
            }
        });

        ProviderOrderScanImage::create([
            'provider_order_scan_id' => $scan->id,
            'provider_order_id'      => $scan->provider_order_id,
            'user_id'                => $scan->user_id,
            'orden'                  => 1,
            'path'                   => $ruta_relativa,
            'mime'                   => 'image/jpeg',
            'bytes'                  => filesize($ruta_absoluta),
            'nombre_original'        => 'pagina1.jpg',
        ]);

        return $scan;
    }
}
