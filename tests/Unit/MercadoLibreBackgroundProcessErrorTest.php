<?php

namespace Tests\Unit;

use App\Http\Controllers\Helpers\BackgroundProcessHelper;
use App\Models\BackgroundProcess;
use App\Models\SyncFromMeliArticle;
use PHPUnit\Framework\TestCase;

/** Comprueba la salida que comparten el centro de procesos, el detalle y el broadcast. */
class MercadoLibreBackgroundProcessErrorTest extends TestCase
{
    /** Un error histórico externo no debe verse en el payload de una importación de Mercado Libre. */
    public function test_el_centro_de_procesos_no_publica_el_error_crudo_de_una_importacion_meli(): void
    {
        $crudo = 'Mercado Libre API error: {"error":"invalid_grant","message":"TECH_PRIVATE"}';
        $proceso = new BackgroundProcess();
        $proceso->setRawAttributes(['id' => 35, 'tipo' => 'importacion_meli', 'error_message' => $crudo]);

        $payload = BackgroundProcessHelper::payload($proceso);

        $this->assertStringContainsString('Reconectar', $payload['error_message']);
        $this->assertStringNotContainsString('TECH_PRIVATE', $payload['error_message']);
        $this->assertStringNotContainsString('invalid_grant', $payload['error_message']);
        $this->assertSame($crudo, $proceso->error_message);

        $proceso->tipo = 'otro_proceso';

        $this->assertSame($crudo, BackgroundProcessHelper::payload($proceso)['error_message']);
    }

    /** La proyección de la referencia respeta el límite de visibilidad del historial de Mercado Libre. */
    public function test_la_referencia_de_importacion_no_expone_la_columna_cruda(): void
    {
        $modelo = new SyncFromMeliArticle();
        $modelo->setRawAttributes([
            'id' => 21,
            'error_message' => 'TECH_PRIVATE',
            'error_message_crudo' => 'TECH_PRIVATE',
        ]);
        $proyeccion = new \ReflectionMethod(BackgroundProcessHelper::class, 'atributos_cortos');
        $proyeccion->setAccessible(true);

        $detalle = $proyeccion->invoke(null, $modelo);

        $this->assertArrayNotHasKey('error_message_crudo', $detalle);
        $this->assertStringNotContainsString('TECH_PRIVATE', $detalle['error_message']);
        $this->assertSame(21, $detalle['id']);
    }
}
