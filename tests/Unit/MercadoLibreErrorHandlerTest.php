<?php

namespace Tests\Unit;

use App\Services\MercadoLibre\ErrorHandler;
use PHPUnit\Framework\TestCase;

class MercadoLibreErrorHandlerTest extends TestCase
{
    /** Comprueba que las causas reconocidas explican qué corregir y que el proveedor aporta solo datos reconocidos. */
    public function test_traduce_los_campos_del_producto_y_oculta_texto_tecnico()
    {
        $avisos = ErrorHandler::parse_meli_error([
            'message' => 'Private response from provider',
            'cause' => [
                ['code' => 'item.attribute.missing_required', 'message' => 'The attributes [MODEL, BRAND, PRIVATE_CODE] are required for category MLA5232'],
                ['code' => 'future.vendor.detail', 'message' => 'Private API detail'],
            ],
        ], 400);
        $texto = implode(' ', array_column($avisos, 'mensaje'));

        $this->assertStringContainsString('Modelo', $texto);
        $this->assertStringContainsString('Marca', $texto);
        $this->assertStringContainsString('soporte', $texto);
        foreach (['PRIVATE_CODE', 'MLA5232', 'Private API detail', 'future.vendor.detail', 'item.attribute.missing_required'] as $secreto) {
            $this->assertStringNotContainsString($secreto, json_encode($avisos));
        }
    }

    /** Una respuesta defectuosa no se muestra y el estado HTTP orienta la recuperación. */
    public function test_proveedor_sin_json_y_sesion_cortada_tienen_indicaciones_distintas()
    {
        $temporal = ErrorHandler::parse_meli_error('<html>Bad Gateway private host</html>', 502);
        $conexion = ErrorHandler::parse_meli_error(['error' => 'invalid_grant', 'message' => 'Private OAuth detail'], 400);

        $this->assertStringContainsString('unos minutos', $temporal[0]['mensaje']);
        $this->assertStringContainsString('Reconectar', $conexion[0]['mensaje']);
        $this->assertStringNotContainsString('Private', json_encode([$temporal, $conexion]));
    }
}
