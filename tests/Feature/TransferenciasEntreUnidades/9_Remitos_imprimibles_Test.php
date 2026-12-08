<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use App\Http\Controllers\Helpers\PdfLinkHelper;
use App\Http\Controllers\Helpers\unit_transfers\UnitTransferNoteData;
use App\Http\Controllers\UnitTransferController;
use App\Models\DepositMovement;
use Illuminate\Support\Facades\Route;

/**
 * Transferencias entre unidades (c2), CA12 - los remitos de salida y de recepción: los datos que se imprimen (número, unidades y
 * sucursales, renglones con lote y vencimiento, diferencia y su destino) y la ruta del PDF, protegida por dueño.
 *
 * 🔴 EL PDF REAL NO SE PUEDE PEDIR DESDE PHPUNIT: el constructor de las clases Pdf termina en un `exit` que mata el proceso del
 * test. Por eso los datos salen de `UnitTransferNoteData` (puro, se prueba acá) y la ruta se prueba con el controlador fingido en el
 * contenedor, como en `Remitos/3_Remito_con_y_sin_precio_Test`.
 *
 * @group transferencias-entre-unidades
 */
class Remitos_imprimibles_Test extends TransferenciasTestCase
{
    /** Lo que contesta el controlador fingido. */
    const PDF_FINGIDO = '%PDF-fingido-transferencia';

    /**
     * Renglón de los datos del remito por nombre de artículo (null si no está).
     *
     * @param array $datos
     * @param string $articulo
     * @return array|null
     */
    protected function renglon_de($datos, $articulo)
    {
        foreach ($datos['lines'] as $renglon) {

            if ($renglon['article'] === $articulo) {
                return $renglon;
            }
        }

        return null;
    }

    /**
     * CA12: tras el envío de CA2, el remito de salida lleva el título con el número, "unidad · sucursal" de cada lado, los dos
     * renglones (chocolate con lote L1 y vencimiento 10/03/2027, cucurucho sin lote) y la nota del envío.
     *
     * @test
     */
    public function test_datos_del_remito_de_salida()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $datos = UnitTransferNoteData::build(DepositMovement::find($id), 'salida');

        $this->assertSame('Remito de salida N° 00000001', $datos['title']);
        $this->assertSame('Fábrica · '.$e['a']->street, $datos['from']);
        $this->assertSame('Local · '.$e['b']->street, $datos['to']);
        $this->assertSame('Se enviaron 150', $datos['notes']);
        $this->assertCount(2, $datos['lines']);

        $chocolate = $this->renglon_de($datos, 'Base helado chocolate');
        $cucurucho = $this->renglon_de($datos, 'Cucurucho');

        $this->assertNotNull($chocolate, 'Renglón de chocolate.');
        $this->assertSame('L1', $chocolate['lot']);
        $this->assertSame('10/03/2027', $chocolate['expires']);
        $this->assertEquals(100.0, (float) $chocolate['sent']);

        $this->assertNotNull($cucurucho, 'Renglón de cucurucho.');
        $this->assertSame('', (string) $cucurucho['lot'], 'Sin lote.');
        $this->assertSame('', (string) $cucurucho['expires'], 'Sin vencimiento.');
        $this->assertEquals(150.0, (float) $cucurucho['sent']);
    }

    /**
     * CA12: tras CA4 (chocolate llegó 95 con merma) el remito de recepción lleva el título con su número, lo enviado, lo recibido, la
     * diferencia y su destino en palabras.
     *
     * @test
     */
    public function test_datos_del_remito_de_recepcion()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'merma']], 'Llegó con una caja rota')->assertStatus(200);

        $datos = UnitTransferNoteData::build(DepositMovement::find($id), 'recepcion');

        $this->assertSame('Remito de recepción N° 00000001', $datos['title']);
        $this->assertSame('Llegó con una caja rota', $datos['notes']);

        $chocolate = $this->renglon_de($datos, 'Base helado chocolate');
        $cucurucho = $this->renglon_de($datos, 'Cucurucho');

        $this->assertEquals(100.0, (float) $chocolate['sent']);
        $this->assertEquals(95.0, (float) $chocolate['received']);
        $this->assertEquals(5.0, (float) $chocolate['difference'], 'Diferencia = enviado - recibido.');
        $this->assertSame('Merma', $chocolate['destination']);

        $this->assertEquals(150.0, (float) $cucurucho['received']);
        $this->assertEquals(0.0, (float) $cucurucho['difference']);
        $this->assertSame('', (string) $cucurucho['destination'], 'Sin diferencia no hay destino.');
    }

    /**
     * CA12: pedir el remito de recepción de una transferencia que todavía no se recibió es un error de negocio (\DomainException).
     *
     * @test
     */
    public function test_recepcion_sin_recibir_falla()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->expectException(\DomainException::class);

        UnitTransferNoteData::build(DepositMovement::find($id), 'recepcion');
    }

    /**
     * Middleware de la ruta web del PDF, o null si la ruta no existe.
     *
     * @return array|null
     */
    protected function middleware_de_la_ruta_del_pdf()
    {
        foreach (Route::getRoutes() as $ruta) {

            if ($ruta->uri() === 'unit-transfer/pdf/{id}') {
                return $ruta->gatherMiddleware();
            }
        }

        return null;
    }

    /**
     * Reemplaza el controlador del PDF por uno que contesta un PDF fijo, sin armar nada.
     *
     * @return void
     */
    protected function fingir_el_controlador_del_pdf()
    {
        $this->assertTrue(class_exists(UnitTransferController::class), 'Falta la clase App\\Http\\Controllers\\UnitTransferController.');

        $this->app->instance(UnitTransferController::class, new class {
            /**
             * @return \Illuminate\Http\Response
             */
            public function pdf()
            {
                return response(Remitos_imprimibles_Test::PDF_FINGIDO, 200)->header('Content-Type', 'application/pdf');
            }
        });
    }

    /**
     * CA12: la ruta `unit-transfer/pdf/{id}` existe con `descarga.comercio:deposit_movement,id`; el dueño la baja (application/pdf) y
     * el dueño de otra transferencia no (404).
     *
     * @test
     */
    public function test_ruta_protegida_y_responde_pdf()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->assertContains('descarga.comercio:deposit_movement,id', (array) $this->middleware_de_la_ruta_del_pdf(), 'La ruta del PDF tiene que pasar por descarga.comercio con el tipo deposit_movement.');

        $this->assertEquals([$this->usuario()->id], PdfLinkHelper::duenios_del_recurso('deposit_movement', $id), 'El dueño del recurso es el dueño de la transferencia.');

        $this->fingir_el_controlador_del_pdf();

        $respuesta = $this->get('unit-transfer/pdf/'.$id.'?note=salida');

        $respuesta->assertStatus(200);

        $this->assertStringContainsString('application/pdf', (string) $respuesta->headers->get('Content-Type'));
        $this->assertEquals(self::PDF_FINGIDO, $respuesta->getContent());

        /* La transferencia de otro dueño no se baja: el mismo 404 de "no existe", con la ruta registrada. */
        $ajena = $this->transferencia_de_otro_duenio();

        $this->get('unit-transfer/pdf/'.$ajena['id'].'?note=salida')->assertStatus(404);
    }
}
