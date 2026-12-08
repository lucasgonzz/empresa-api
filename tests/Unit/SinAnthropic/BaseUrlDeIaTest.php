<?php

namespace Tests\Unit\SinAnthropic;

use App\Exceptions\BaseUrlDeIaInvalidaException;
use App\Http\Controllers\Helpers\asistente_ia\ProveedorIaHelper;
use Illuminate\Http\Client\ConnectionException;
use Tests\TestCase;

/**
 * Misión producto-sin-anthropic (8/12/2026), ronda 2: la URL base de la IA (`DEEPSEEK_BASE_URL`) es configurable y no
 * puede apuntar a Anthropic, ni escrita de formas raras (mayúsculas, puerto, userinfo, esquema relativo, punto final,
 * codificada). La validación mira el HOST parseado, no el texto.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class BaseUrlDeIaTest extends TestCase
{
    /**
     * Bases que apuntan a Anthropic y se tienen que rechazar.
     *
     * @return array<string, array>
     */
    public function proveedor_de_bases_rechazadas(): array
    {
        return [
            'host directo'                 => ['https://api.anthropic.com'],
            'dominio raiz'                 => ['https://anthropic.com'],
            'subdominio con path'          => ['https://api.anthropic.com/v1'],
            'mayusculas y puerto'          => ['https://API.Anthropic.com:443/'],
            'userinfo engañoso'            => ['https://api.deepseek.com@api.anthropic.com'],
            'userinfo con clave'           => ['https://usuario:clave@api.anthropic.com/x'],
            'http sin tls'                 => ['http://api.anthropic.com'],
            'esquema relativo'             => ['//api.anthropic.com/anthropic'],
            'sin esquema'                  => ['api.anthropic.com/anthropic'],
            'punto final del host'         => ['https://api.anthropic.com./'],
            'host codificado'              => ['https://api%2eanthropic.com'],
            'espacios alrededor'           => ['  https://api.anthropic.com  '],
            'subdominio profundo'          => ['https://a.b.anthropic.com'],
            'barra invertida'              => ['https://api.deepseek.com\\@api.anthropic.com'],
            // Ronda 3: lista estricta (^https?:// + host ASCII). Estas formas las ve distinto parse_url y cURL.
            'sin esquema ni path'          => ['api.anthropic.com'],
            'una sola barra https'         => ['https:/api.anthropic.com'],
            'una sola barra http con path' => ['http:/api.anthropic.com/anthropic'],
            'punto ideografico U+3002'     => ["https://api.anthropic\u{3002}com"],
            'punto de ancho completo'      => ["https://api.anthropic\u{FF0E}com"],
            'esquema en mayusculas 1 barra' => ['HTTPS:/api.anthropic.com'],
            'esquema distinto de http'     => ['ftp://api.deepseek.com'],
            'byte no ascii en el path'     => ["https://api.deepseek.com/an\u{e9}"],
            // Ronda 4: lista cerrada propia. parse_url ve el host `api.anthropic.com:80`, cURL conecta a api.anthropic.com.
            'doble puerto http'            => ['http://api.anthropic.com:80:80'],
            'doble puerto https'           => ['https://api.anthropic.com:443:443'],
            'doble puerto y mayusculas'    => ['http://API.anthropic.com:80:80'],
            'puerto no numerico'           => ['http://api.anthropic.com:80:x'],
            'puerto fuera de rango'        => ['https://api.anthropic.com:99999'],
            'puerto vacio'                 => ['https://api.anthropic.com:'],
            'host entre corchetes'         => ['https://[api.anthropic.com]'],
            'ipv6 literal'                 => ['https://[::1]'],
            'espacio final'                => ['https://api.deepseek.com/anthropic '],
            'path con porcentaje'          => ['https://api.deepseek.com/a%2fb'],
            'arroba tras query'            => ['https://x?@api.anthropic.com'],
            'arroba tras fragmento'        => ['https://api.anthropic.com#@x'],
            'userinfo con deepseek'        => ['https://api.anthropic.com@api.deepseek.com/anthropic'],
            'query'                        => ['https://api.deepseek.com/anthropic?x=1'],
            'puerto cero'                  => ['https://api.deepseek.com:0'],
            // Cambio de expectativa deliberado: la lista cerrada ya no admite host con punto final; es más estricto,
            // no más laxo. Antes `https://api.deepseek.com./` pasaba (el host se normalizaba quitando el punto).
            'host con punto final'         => ['https://api.deepseek.com./'],
        ];
    }

    /**
     * @dataProvider proveedor_de_bases_rechazadas
     *
     * @param  string  $url
     * @return void
     */
    public function test_rechaza_las_bases_de_anthropic(string $url): void
    {
        try {
            ProveedorIaHelper::validar_base_url($url, 'DEEPSEEK_BASE_URL');
            $this->fail('Tenía que rechazar ' . $url);
        } catch (BaseUrlDeIaInvalidaException $e) {
            $this->assertStringContainsString('DEEPSEEK_BASE_URL', $e->getMessage(), 'El mensaje nombra la variable mal configurada.');
            $this->assertInstanceOf(ConnectionException::class, $e, 'Entra por el camino de error de conexión que cada flujo ya maneja.');
        }
    }

    /**
     * Bases legítimas que NO se rechazan (incluidas parecidas que no son de Anthropic).
     *
     * @return array<string, array>
     */
    public function proveedor_de_bases_validas(): array
    {
        return [
            'endpoint compatible de deepseek' => ['https://api.deepseek.com/anthropic'],
            'con barra final'                 => ['https://api.deepseek.com/anthropic/'],
            'host de prueba'                  => ['https://deepseek.test/anthropic'],
            'otro dominio con anthropic'      => ['https://evil-anthropic.com'],
            'dominio que termina parecido'    => ['https://notanthropic.com'],
            'anthropic en el path'            => ['https://api.deepseek.com/anthropic.com'],
            'vacía (no sale ningún pedido)'   => [''],
            'raíz de deepseek'                => ['https://api.deepseek.com'],
            'fake local con puerto'           => ['http://localhost:8080'],
            'esquema en mayúsculas'           => ['HTTPS://api.deepseek.com/anthropic'],
            'ipv4 con puerto y barra'         => ['https://127.0.0.1:1/'],
            'puerto máximo'                   => ['http://localhost:65535'],
        ];
    }

    /**
     * @dataProvider proveedor_de_bases_validas
     *
     * @param  string  $url
     * @return void
     */
    public function test_acepta_las_bases_legitimas(string $url): void
    {
        $this->assertSame($url, ProveedorIaHelper::validar_base_url($url, 'DEEPSEEK_BASE_URL'));
    }

    /**
     * `url_messages()` aplica la validación y no arma la URL de un proveedor mal configurado.
     *
     * @return void
     */
    public function test_url_messages_rechaza_una_base_de_anthropic_y_arma_la_legitima(): void
    {
        config(['services.deepseek.base_url' => 'https://api.deepseek.com/anthropic']);
        $this->assertSame('https://api.deepseek.com/anthropic/v1/messages', ProveedorIaHelper::url_messages('deepseek'));

        config(['services.deepseek.base_url' => 'https://API.Anthropic.com:443/']);
        $this->expectException(BaseUrlDeIaInvalidaException::class);
        $this->expectExceptionMessage('DEEPSEEK_BASE_URL');
        ProveedorIaHelper::url_messages('deepseek');
    }

    /**
     * Propiedad: para toda URL que el validador acepta, el host que usaría un cliente HTTP (el texto entre `://` y el
     * primer `:`, `/` o fin) coincide con el host validado, no contiene `:` ni `@`, y parse_url ve exactamente el
     * mismo host y puerto. Así no hay forma de que parse_url y cURL discrepen sobre a dónde se conecta.
     *
     * @return void
     */
    public function test_el_host_efectivo_de_toda_url_aceptada_coincide_con_el_validado(): void
    {
        $aceptadas = [
            'https://api.deepseek.com/anthropic', 'https://api.deepseek.com', 'http://localhost:8080',
            'HTTPS://Api.DeepSeek.com/anthropic', 'https://127.0.0.1:1/', 'http://localhost:65535/x/y',
            'https://deepseek.test/anthropic/', 'https://evil-anthropic.com',
        ];

        foreach ($aceptadas as $url) {
            $this->assertSame($url, ProveedorIaHelper::validar_base_url($url, 'DEEPSEEK_BASE_URL'));

            preg_match('~^https?://([^:/]*)(?::([0-9]+))?(?:/|$)~i', $url, $partes);
            $host_efectivo = strtolower(rtrim($partes[1], '.'));
            $parseado      = parse_url($url);

            $this->assertNotContains(':', str_split($host_efectivo), $url);
            $this->assertNotContains('@', str_split($host_efectivo), $url);
            $this->assertSame($host_efectivo, strtolower(rtrim($parseado['host'], '.')), 'parse_url ve el mismo host: ' . $url);
            $this->assertSame(isset($partes[2]) && $partes[2] !== '' ? (int) $partes[2] : null, isset($parseado['port']) ? $parseado['port'] : null, $url);
            $this->assertFalse(isset($parseado['user']) || isset($parseado['query']) || isset($parseado['fragment']), $url);
            $this->assertNotSame('anthropic.com', $host_efectivo);
            $this->assertNotSame('.anthropic.com', substr($host_efectivo, -14));
        }
    }

    /**
     * Cliente real: para cada URL aceptada se hace el pedido con cURL de verdad, con CURLOPT_CONNECT_TO que lleva
     * cualquier host al socket local, y el servidor ve en el header Host el mismo host validado. Una URL rechazada
     * no llega a conectar.
     *
     * @return void
     */
    public function test_el_cliente_real_conecta_al_host_validado(): void
    {
        if (! function_exists('curl_init') || ! function_exists('stream_socket_server')) {
            $this->markTestSkipped('Hace falta cURL y sockets.');
        }

        $servidor = stream_socket_server('tcp://127.0.0.1:0', $codigo, $mensaje);
        $puerto   = (int) substr(strrchr(stream_socket_get_name($servidor, false), ':'), 1);
        $hosts    = [];

        foreach (['http://localhost:8080/x', 'http://deepseek.test:9999/anthropic', 'http://127.0.0.1:1/', 'http://localhost:8080/y'] as $url) {
            ProveedorIaHelper::validar_base_url($url, 'DEEPSEEK_BASE_URL');
            $esperado   = strtolower(parse_url($url, PHP_URL_HOST));
            $puerto_url = (int) parse_url($url, PHP_URL_PORT);

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CONNECT_TO => [$esperado . ':' . $puerto_url . ':127.0.0.1:' . $puerto],
                // Sin proxy del entorno (http_proxy puede mandar los hosts no locales a un agujero negro).
                CURLOPT_PROXY      => '',
                CURLOPT_TIMEOUT    => 2,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            curl_exec($ch);
            curl_close($ch);

            $conexion = @stream_socket_accept($servidor, 2);
            $this->assertNotFalse($conexion, 'Llegó el pedido: ' . $url);
            $cabecera = (string) fread($conexion, 4096);
            fclose($conexion);
            preg_match('/^Host: ([^:\r\n]+)/mi', $cabecera, $m);
            $this->assertSame($esperado, strtolower($m[1]), 'El host efectivo es el validado: ' . $url);
        }

        fclose($servidor);
    }
}
