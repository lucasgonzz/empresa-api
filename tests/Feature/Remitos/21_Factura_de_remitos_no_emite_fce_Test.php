<?php

namespace Tests\Feature\Remitos;

use App\Models\AfipTipoComprobante;

/**
 * Factura de remitos (a3b) - por ahora NO emite Factura de Credito Electronica MiPyME (FCE).
 *
 * El seguimiento de FCE (mision fce-mipyme) busca la deuda de una factura consolidada por
 * `consolidacion_facturacion_id`, y la factura de remitos se une por `delivery_notes.invoice_sale_id`: una
 * FCE de remitos quedaria en el seguimiento como "sin cuenta corriente", con avisos falsos. Hasta que se
 * resuelva, la vista previa y la factura de remitos responden 422 si el tipo pedido es FCE (201, 206 o 211),
 * sin crear contenedora, sin comprobante y sin tocar los remitos. Con Factura A sigue todo igual.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Factura_de_remitos_no_emite_fce_Test extends RemitosTestCase
{
    use FacturaDeRemitosEscenarios;

    /**
     * Codigos de FCE A, B y C.
     *
     * @return array
     */
    public function tipos_fce()
    {
        return ['FCE A (201)' => [201], 'FCE B (206)' => [206], 'FCE C (211)' => [211]];
    }

    /**
     * Pedir una FCE (vista previa o factura) es 422 con el texto exacto y no graba nada.
     *
     * @group remitos
     * @test
     * @dataProvider tipos_fce
     * @param int $codigo
     */
    public function test_pedir_fce_es_422_y_no_graba_nada($codigo)
    {
        $e = $this->escenario_factura_de_remitos();

        $tipo = AfipTipoComprobante::where('codigo', $codigo)->first();

        if (is_null($tipo)) {
            $tipo = AfipTipoComprobante::forceCreate(['codigo' => $codigo, 'name' => 'Factura de Credito Electronica '.$codigo]);
        }

        $mensaje = 'La factura de remitos todavía no puede ser una Factura de Crédito Electrónica MiPyME. Elegí Factura A o B.';

        $contenedoras = $this->cantidad_de_contenedoras();
        $comprobantes = $this->cantidad_de_comprobantes();

        $previa = $this->postJson('api/delivery-notes/invoice/preview', [
            'client_id'                => $e['cliente']->id,
            'delivery_note_ids'        => [$e['r1']['id']],
            'afip_tipo_comprobante_id' => $tipo->id,
        ]);

        $previa->assertStatus(422);
        $this->assertSame($mensaje, $previa->json('message'));

        $factura = $this->facturar_remitos($e['cliente'], [$e['r1']['id']], ['afip_tipo_comprobante_id' => $tipo->id]);

        $factura->assertStatus(422);
        $this->assertSame($mensaje, $factura->json('message'));

        $this->assertEquals($contenedoras, $this->cantidad_de_contenedoras(), 'No se creo ninguna contenedora.');
        $this->assertEquals($comprobantes, $this->cantidad_de_comprobantes(), 'No se creo ningun comprobante.');
        $this->assertEquals(0, $this->arca->emisiones, 'No se le pidio nada a ARCA.');
        $this->assertNull($this->contenedora_de_remito($e['r1']['id']), 'El remito no queda tomado.');
        $this->assertEquals([$e['a']->id => null], $this->cantidad_facturada_de_remito($e['r1']['id']), 'El renglon no queda facturado.');

        /* Control: el mismo pedido con Factura A sale bien. */
        $this->factura_ok($e['cliente'], [$e['r1']['id']]);
    }
}
