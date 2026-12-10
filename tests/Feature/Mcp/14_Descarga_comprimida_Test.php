<?php

namespace Tests\Feature\Mcp;

use App\Services\AsistenteIa\Mcp\DescargadorDeExcelMcp;
use Illuminate\Http\Client\Factory;
use Tests\Fakes\EntornoSinCredenciales;
use Tests\TestCase;

/**
 * Misión mcp-listas-excel, ronda 3 (revisión 2, R2-2): el tope de bytes del Excel bajado por URL se cuenta sobre lo que se
 * INFLA en memoria o disco, no sobre lo que viaja por la red. Un cuerpo gzip de unos KB que se descomprime a decenas de MB
 * (una «bomba») tiene que rechazarse con un mensaje claro, sin Fatal de memoria y con el pico de memoria acotado.
 *
 * Contra el handler real (servidor `php -S` local, como Descarga_real_con_curl_Test).
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Descarga_comprimida_Test extends TestCase
{
    /** @var resource|null */
    protected $servidor;

    /** @var int */
    protected $puerto;

    /** @var string */
    protected $carpeta;

    protected function setUp(): void
    {
        parent::setUp();

        DescargadorGzipLocalDePrueba::$ip_fijada = '127.0.0.1';

        $this->carpeta = sys_get_temp_dir() . '/mcp_gzip_' . uniqid();
        mkdir($this->carpeta);

        file_put_contents($this->carpeta . '/router.php', <<<'PHP'
<?php
$ruta = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($ruta === '/bomba') {
    // 60 MB de ceros comprimidos en gzip (unos 60 KB en la red), armados de a pedazos para no inflar acá.
    header('Content-Type: application/octet-stream');
    header('Content-Encoding: gzip');
    $contexto = deflate_init(ZLIB_ENCODING_GZIP);
    $pedazo = str_repeat("\0", 1048576);
    for ($i = 0; $i < 60; $i++) {
        echo deflate_add($contexto, $pedazo, ZLIB_NO_FLUSH);
    }
    echo deflate_add($contexto, '', ZLIB_FINISH);
} elseif ($ruta === '/ok') {
    header('Content-Type: application/octet-stream');
    echo "PK\x03\x04contenido";
} else {
    http_response_code(404);
}
PHP
        );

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

        for ($intento = 0; $intento < 50; $intento++) {
            $conexion = @fsockopen('127.0.0.1', $this->puerto, $errno, $errstr, 0.2);
            if ($conexion) {
                fclose($conexion);
                break;
            }
            usleep(100000);
        }

        config(['proteccion_asistente.mcp_excel.segundos_descarga' => 8]);
        // Un tope chico: 1 MB. La bomba infla a 60 MB.
        config(['proteccion_asistente.mcp_excel.max_bytes_archivo' => 1048576]);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->servidor)) {
            $estado = proc_get_status($this->servidor);
            @posix_kill($estado['pid'], 15);
            proc_close($this->servidor);
        }

        @unlink($this->carpeta . '/router.php');
        @rmdir($this->carpeta);

        parent::tearDown();
    }

    /**
     * @param  string  $ruta
     * @return string
     */
    protected function url($ruta)
    {
        return 'http://localhost:' . $this->puerto . $ruta;
    }

    /**
     * 🔴 Una bomba gzip (60 KB que se infla a 60 MB, con tope de 1 MB) se rechaza con un mensaje claro y el pico de memoria queda
     * acotado: nada de inflar el cuerpo entero en PHP.
     *
     * @test
     */
    public function una_bomba_gzip_se_rechaza_sin_inflar_en_memoria()
    {
        $antes = memory_get_peak_usage(true);

        $resultado = (new DescargadorGzipLocalDePrueba(null))->bajar($this->url('/bomba'));

        $crecimiento = memory_get_peak_usage(true) - $antes;

        $this->assertArrayHasKey('error', $resultado, 'Tenía que rechazarla: ' . json_encode(array_keys($resultado)));
        $this->assertArrayNotHasKey('bytes', $resultado);
        $this->assertStringNotContainsString('tardó demasiado', $resultado['error'], 'No es un problema de tiempo.');
        $this->assertLessThan(20 * 1048576, $crecimiento, 'El pico de memoria creció ' . round($crecimiento / 1048576, 1) . ' MB (la bomba infla a 60 MB).');
    }

    /**
     * 🔴 El pedido no acepta compresión: pide `Accept-Encoding: identity` y no decodifica por su cuenta.
     *
     * @test
     */
    public function el_pedido_no_acepta_compresion()
    {
        $opciones = (new DescargadorGzipLocalDePrueba(null))->opciones_del_pedido($this->url('/ok'), '127.0.0.1', 5, 1000);

        $this->assertFalse($opciones['decode_content'], 'Guzzle no descomprime.');
        $this->assertSame('identity', $opciones['headers']['Accept-Encoding']);
    }

    /**
     * 🔴 Una conexión rechazada no dice «tardó demasiado»: es otro problema.
     *
     * @test
     */
    public function una_conexion_rechazada_no_se_dice_como_demora()
    {
        DescargadorGzipLocalDePrueba::$ip_fijada = '127.0.0.2';

        $resultado = (new DescargadorGzipLocalDePrueba(null))->bajar($this->url('/ok'));

        $this->assertArrayHasKey('error', $resultado, json_encode($resultado));
        $this->assertStringNotContainsString('tardó demasiado', $resultado['error']);
    }
}

/**
 * El descargador de producción con la guarda de URL relajada para el servidor local (acepta http://localhost:PUERTO y devuelve la
 * IP que el test quiere fijar) y un cliente HTTP real fuera de la fachada que frena la suite.
 */
class DescargadorGzipLocalDePrueba extends DescargadorDeExcelMcp
{
    /** @var string */
    public static $ip_fijada = '127.0.0.1';

    public function url_permitida($url)
    {
        return self::$ip_fijada;
    }

    protected function google_http()
    {
        return (new Factory())->withOptions($this->google_http_options());
    }
}
