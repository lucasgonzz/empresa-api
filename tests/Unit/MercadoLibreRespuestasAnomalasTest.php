<?php

namespace Tests\Unit;

use App\Services\MercadoLibre\MercadoLibreOperacionException;
use App\Services\MercadoLibre\ProductService;
use GuzzleHttp\Psr7\Response as HttpResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Prueba el tratamiento de respuestas anómalas sin usar el canal ni una base de datos. */
class MercadoLibreRespuestasAnomalasTest extends TestCase
{
    /** El cuerpo incorrecto de una validación exitosa no habilita la creación. */
    public function test_validacion_con_http_200_pero_sin_confirmacion_debe_fallar(): void
    {
        $servicio = $this->producto_con_respuesta(200, '<html>upstream failure</html>');

        $this->expectException(MercadoLibreOperacionException::class);
        $servicio->validar();
    }

    /** Un 404 durante una escritura debe rechazar la actualización. */
    public function test_publicacion_desaparecida_durante_un_put_no_se_da_por_actualizada(): void
    {
        $servicio = $this->producto_con_respuesta(404, '{"message":"Technical provider detail"}');

        Log::swap(new NullLogger());
        try {
            $this->expectException(MercadoLibreOperacionException::class);
            $servicio->actualizar();
        } finally {
            Log::clearResolvedInstance('log');
        }
    }

    /** Un estado de infraestructura no se muestra como si fuera un remedio de moderación. */
    public function test_el_texto_de_moderacion_descarta_errores_de_infraestructura(): void
    {
        $servicio = $this->producto_con_respuesta(200, '');

        $this->assertSame('', $servicio->moderacion('HTTP 502: upstream internal failure'));
        $this->assertSame('Revisá la foto principal.', $servicio->moderacion('Revisá la foto principal.'));
        $this->assertSame('Revisá el código de barras de 13 dígitos.', $servicio->moderacion('Revisá el código de barras de 13 dígitos.'));
    }

    /** Expone los caminos internos mientras simula una única respuesta del proveedor. */
    protected function producto_con_respuesta(int $status, string $cuerpo): ProductService
    {
        return new class($status, $cuerpo) extends ProductService {
            private $respuesta;

            public function __construct(int $status, string $cuerpo)
            {
                $this->notify_on_api_error = false;
                $this->respuesta = new Response(new HttpResponse($status, [], $cuerpo));
            }

            public function validar(): array
            {
                return $this->validar_con_mercado_libre([]);
            }

            public function actualizar(): void
            {
                $this->make_request('PUT', 'items/MLA123', ['available_quantity' => 2]);
            }

            public function moderacion(string $texto): string
            {
                return $this->texto_de_moderacion($texto);
            }

            protected function meli_authenticated_request(string $method, string $endpoint, array $data = [], array $request_headers = [], $reintentar_5xx = true)
            {
                return $this->respuesta;
            }
        };
    }
}
