<?php

namespace Tests\Feature\Mcp;

use App\Services\AsistenteIa\Mcp\DescargadorDeExcelMcp;
use Illuminate\Http\Client\Factory;
use Tests\Fakes\EntornoSinCredenciales;
use Tests\Fakes\StreamHttpSinSalida;
use Tests\TestCase;

/**
 * Misión mcp-listas-excel, ronda 2 (revisión 1, hallazgos H3 y H4): la descarga del Excel por URL contra el handler REAL
 * (sin Http::fake), con un servidor local efímero en 127.0.0.1.
 *
 *  - H3: la conexión tiene que ir a la IP validada (CURLOPT_RESOLVE aplicado). Con `stream => true` Guzzle usa su
 *    StreamHandler y el pin se ignoraba (DNS rebinding): se mide que ahora NO.
 *  - H4: el tope de tiempo es TOTAL (conexión + redirecciones + cuerpo): un servidor que manda un byte cada tanto se
 *    corta en `segundos_descarga`; y el tope de bytes se aplica durante la lectura.
 *
 * El descargador de prueba sólo cambia la guarda de URL (para aceptar http://localhost:PUERTO y devolver la IP que el
 * test quiere fijar): el pedido, el pin, los topes y las redirecciones son el código de producción.
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Descarga_real_con_curl_Test extends TestCase
{
    /** @var resource|null El proceso del servidor local. */
    protected $servidor;

    /** @var int El puerto del servidor local. */
    protected $puerto;

    /** @var string La carpeta temporal del servidor. */
    protected $carpeta;

    protected function setUp(): void
    {
        parent::setUp();

        DescargadorLocalDePrueba::$ip_fijada = '127.0.0.1';
        DescargadorLocalDePrueba::$conteo_de_validaciones = 0;

        $this->carpeta = sys_get_temp_dir() . '/mcp_curl_' . uniqid();
        mkdir($this->carpeta);

        file_put_contents($this->carpeta . '/router.php', <<<'PHP'
<?php
$ruta = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($ruta === '/ok') {
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    echo "PK\x03\x04contenido";
} elseif ($ruta === '/redirige') {
    header('Location: http://localhost:' . $_SERVER['SERVER_PORT'] . '/ok', true, 302);
} elseif ($ruta === '/lento') {
    // Un byte cada 0,2 s durante 40 s: nunca falla el timeout "por lectura", sólo uno TOTAL lo corta.
    header('Content-Type: application/octet-stream');
    for ($i = 0; $i < 200; $i++) {
        echo 'x';
        flush();
        usleep(200000);
    }
} elseif ($ruta === '/grande') {
    // Sin Content-Length (chunked): el tope de bytes se tiene que aplicar leyendo.
    header('Content-Type: application/octet-stream');
    for ($i = 0; $i < 400; $i++) {
        echo str_repeat('y', 8192);
        flush();
    }
} else {
    http_response_code(404);
}
PHP
        );

        // Puerto libre.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->puerto = (int) explode(':', stream_socket_get_name($socket, false))[1];
        fclose($socket);

        $this->servidor = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->puerto, $this->carpeta . '/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            array_merge(array_filter(getenv(), 'is_string'), EntornoSinCredenciales::para_procesos_hijos())
        );

        // Espera a que el servidor acepte conexiones.
        for ($intento = 0; $intento < 50; $intento++) {
            $conexion = @fsockopen('127.0.0.1', $this->puerto, $errno, $errstr, 0.2);
            if ($conexion) {
                fclose($conexion);
                break;
            }
            usleep(100000);
        }

        config(['proteccion_asistente.mcp_excel.segundos_descarga' => 6]);
        config(['proteccion_asistente.mcp_excel.max_bytes_archivo' => 20971520]);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->servidor)) {
            $estado = proc_get_status($this->servidor);
            // El servidor integrado de PHP se corta con SIGTERM.
            @posix_kill($estado['pid'], 15);
            proc_close($this->servidor);
        }

        @unlink($this->carpeta . '/router.php');
        @rmdir($this->carpeta);

        parent::tearDown();
    }

    /**
     * @return \App\Services\AsistenteIa\Mcp\DescargadorDeExcelMcp
     */
    protected function descargador()
    {
        return new DescargadorLocalDePrueba(null);
    }

    /**
     * La URL local con el host `localhost` (el que se fija con CURLOPT_RESOLVE).
     *
     * @param  string  $ruta
     * @return string
     */
    protected function url($ruta)
    {
        return 'http://localhost:' . $this->puerto . $ruta;
    }

    /**
     * 🔴 H3, control: sin ningún pin raro, el descargador baja el archivo del servidor local con el handler real.
     *
     * @test
     */
    public function baja_el_archivo_con_el_handler_real()
    {
        $resultado = $this->descargador()->bajar($this->url('/ok'));

        $this->assertArrayHasKey('bytes', $resultado, json_encode($resultado));
        $this->assertSame("PK\x03\x04contenido", $resultado['bytes']);
    }

    /**
     * 🔴 H3: la conexión REAL va a la IP validada. El host `localhost` se fija a 127.0.0.2 (donde no escucha nadie): si el
     * pin se aplica, la descarga falla; si se ignorara (como con StreamHandler), `localhost` resolvería a 127.0.0.1 y
     * bajaría el archivo del servidor local. Es el mismo caso que el DNS rebinding: el nombre apunta a una IP, la
     * validada es otra.
     *
     * @test
     */
    public function la_conexion_real_va_a_la_ip_validada_y_no_a_la_que_resuelve_el_nombre()
    {
        DescargadorLocalDePrueba::$ip_fijada = '127.0.0.2';

        $resultado = $this->descargador()->bajar($this->url('/ok'));

        $this->assertArrayHasKey('error', $resultado, 'El pin a 127.0.0.2 se tiene que respetar: ' . json_encode($resultado));
        $this->assertArrayNotHasKey('bytes', $resultado);
    }

    /**
     * 🔴 H3, medición: con las opciones viejas (`stream => true`) el mismo pin se ignoraba y la descarga llegaba a
     * 127.0.0.1; con las del descargador no. Documenta por qué se cambió el handler.
     *
     * @test
     */
    public function con_stream_el_pin_se_ignoraba_y_ahora_no()
    {
        if (!ini_get('allow_url_fopen')) {
            $this->markTestSkipped('Sin allow_url_fopen Guzzle usa CURL aunque se pida stream: no hay diferencia que medir.');
        }

        $regla = 'localhost:' . $this->puerto . ':127.0.0.2';

        // El freno de la suite reemplaza el wrapper http:// de PHP: se restaura SÓLO acá (servidor local) para medir el StreamHandler.
        stream_wrapper_restore('http');

        try {
            $viejo = (new Factory())
                ->withOptions(['allow_redirects' => false, 'stream' => true, 'curl' => [CURLOPT_RESOLVE => [$regla]]])
                ->timeout(3)->get($this->url('/ok'));
        } finally {
            StreamHttpSinSalida::instalar();
        }

        $this->assertSame(200, $viejo->status(), 'Con stream el pin se ignora: llega al servidor de 127.0.0.1.');

        $opciones = $this->descargador()->opciones_del_pedido($this->url('/ok'), '127.0.0.2', 3, 1000);

        $this->assertArrayNotHasKey('stream', $opciones);

        $this->expectException(\Throwable::class);

        (new Factory())->withOptions($opciones)->timeout(3)->get($this->url('/ok'));
    }

    /**
     * 🔴 H3: las opciones que llegan a CURL: la regla de resolución con la IP validada, sin `stream`, con tope de tiempo.
     *
     * @test
     */
    public function las_opciones_del_pedido_fijan_la_ip_sin_stream_y_con_timeout_total()
    {
        $opciones = $this->descargador()->opciones_del_pedido('https://ejemplo.com/x.xlsx', '93.184.216.34', 7, 1000);

        $this->assertSame(['ejemplo.com:443:93.184.216.34'], $opciones['curl'][CURLOPT_RESOLVE]);
        $this->assertArrayNotHasKey('stream', $opciones);
        $this->assertSame(7, $opciones['timeout']);
        $this->assertFalse($opciones['allow_redirects']);
        $this->assertTrue(is_callable($opciones['progress']));
    }

    /**
     * 🔴 H3: cada salto de una redirección se valida y se fija de nuevo.
     *
     * @test
     */
    public function cada_redireccion_se_valida_de_nuevo()
    {
        $resultado = $this->descargador()->bajar($this->url('/redirige'));

        $this->assertArrayHasKey('bytes', $resultado, json_encode($resultado));
        $this->assertGreaterThanOrEqual(2, DescargadorLocalDePrueba::$conteo_de_validaciones, 'El primer pedido y la redirección se validan.');
    }

    /**
     * 🔴 H4: el tope de tiempo es TOTAL. El servidor manda un byte cada 0,2 s durante 40 s (ninguna lectura se pasa de
     * tiempo): con `segundos_descarga` = 6 la descarga se corta en unos 4 segundos, no a los 40.
     *
     * @test
     */
    public function un_servidor_lento_se_corta_en_el_tope_total()
    {
        $inicio = microtime(true);

        $resultado = $this->descargador()->bajar($this->url('/lento'));

        $duracion = microtime(true) - $inicio;

        $this->assertArrayHasKey('error', $resultado, json_encode($resultado));
        $this->assertLessThan(8.0, $duracion, 'Cortó a los ' . round($duracion, 1) . ' s (tope de 6 s; el servidor mandaba durante 40 s).');
    }

    /**
     * 🔴 H4: el tope de bytes se aplica mientras se lee, aunque el servidor no mande Content-Length.
     *
     * @test
     */
    public function el_tope_de_bytes_corta_durante_la_lectura()
    {
        config(['proteccion_asistente.mcp_excel.max_bytes_archivo' => 100000]);

        $resultado = $this->descargador()->bajar($this->url('/grande'));

        $this->assertArrayHasKey('error', $resultado, json_encode($resultado));
        $this->assertStringContainsString('pesa más', $resultado['error']);
    }
}

/**
 * El descargador de producción con la guarda de URL relajada para el servidor local: acepta http://localhost:PUERTO y
 * devuelve la IP que el test quiere fijar. Todo lo demás (pedido, pin, topes, redirecciones) es código de producción.
 */
class DescargadorLocalDePrueba extends DescargadorDeExcelMcp
{
    /** @var string La IP "validada" que se fija para cualquier host. */
    public static $ip_fijada = '127.0.0.1';

    /** @var int Cuántas veces se validó una URL. */
    public static $conteo_de_validaciones = 0;

    public function url_permitida($url)
    {
        self::$conteo_de_validaciones++;

        return self::$ip_fijada;
    }

    /**
     * Un cliente HTTP REAL (sin pasar por la fachada Http de la suite, que frena todo pedido): el servidor es el local de este test.
     *
     * @return \Illuminate\Http\Client\PendingRequest
     */
    protected function google_http()
    {
        return (new Factory())->withOptions($this->google_http_options());
    }
}
