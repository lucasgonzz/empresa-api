<?php

namespace Tests\Feature\Mcp;

use App\Services\AsistenteIa\Mcp\DescargadorDeExcelMcp;
use Illuminate\Http\Client\Factory;
use Tests\Fakes\EntornoSinCredenciales;
use Tests\TestCase;

/**
 * Misión mcp-listas-excel, ronda 4 (revisión 3, R3-2): cuando el servidor manda el Excel comprimido, a quien llama le llega el
 * mensaje que pide servirlo sin compresión (Guzzle envuelve la excepción de on_headers en una RequestException: el motivo está en
 * getPrevious()).
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Descarga_comprimida_mensaje_Test extends TestCase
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

        $this->carpeta = sys_get_temp_dir() . '/mcp_gzipmsg_' . uniqid();
        mkdir($this->carpeta);

        file_put_contents($this->carpeta . '/router.php', <<<'PHP'
<?php
header('Content-Type: application/octet-stream');
header('Content-Encoding: gzip');
echo gzencode(str_repeat("\0", 1000000));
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
     * 🔴 El rechazo por Content-Encoding dice que se sirva sin compresión (no «no respondió»).
     *
     * @test
     */
    public function el_rechazo_por_compresion_llega_con_su_mensaje()
    {
        $resultado = (new DescargadorGzipMensajeDePrueba(null))->bajar('http://localhost:' . $this->puerto . '/x.xlsx');

        $this->assertArrayHasKey('error', $resultado, json_encode($resultado));
        $this->assertStringContainsString('sin compresión', $resultado['error']);
    }
}

/**
 * El descargador de producción con la guarda de URL relajada para el servidor local y un cliente HTTP real fuera de la fachada.
 */
class DescargadorGzipMensajeDePrueba extends DescargadorDeExcelMcp
{
    public function url_permitida($url)
    {
        return '127.0.0.1';
    }

    protected function google_http()
    {
        return (new Factory())->withOptions($this->google_http_options());
    }
}
