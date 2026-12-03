<?php

namespace Tests\Feature\Remitos;

use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Contabilidad\LibrosYCierreTestCase;

/**
 * Factura de remitos (a3b) - contabilidad (b1) y libro de IVA ventas (b2) con la contabilidad activa.
 *
 * Cubre CA13 (la contenedora no asienta la venta; su comprobante traspasa el IVA de Ventas al IVA debito
 * fiscal una sola vez; Deudores y Ventas siguen siendo los de las ventas; el costo de ventas sigue a lo
 * remitido; procesar dos veces no duplica y cada asiento balancea) y CA14 (el libro de IVA ventas del mes
 * tiene UNA fila, la de la contenedora; cuadra con el mayor y con el reporte operativo; el TXT trae un
 * comprobante).
 *
 * Extiende `LibrosYCierreTestCase` (b2, y por ella `ContabilidadTestCase`: fecha fija 01/06/2030,
 * `activar_contabilidad`, `procesar`, `delta`) y usa los escenarios de remitos (a3a) y de factura de
 * remitos (a3b), como `8_Contabilidad_muestra_y_costo_por_remito_Test`. El comprobante sale por
 * `MakeAfipTicket` con `ArcaLocalParaRemitos`: el emisor real deja el snapshot fiscal que lee el libro.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Factura_de_remitos_contabilidad_y_libro_iva_Test extends LibrosYCierreTestCase
{
    use RemitosEscenarios;
    use FacturaDeRemitosEscenarios;

    /**
     * setUp: la base de contabilidad y despues la extension de remitos, los conceptos y el permiso
     * armados dentro de la transaccion.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extencion_remitos();
        $this->asegurar_conceptos_remitos();
        $this->asegurar_permiso_muestras();
    }

    /**
     * Escenario contable: sin comprobantes en junio de 2030, contabilidad activa y el escenario de la
     * factura de remitos (V1, V2, R1, R2) ya armado.
     *
     * @return array
     */
    protected function escenario_contable_de_factura()
    {
        $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2030-06-30');

        $this->activar_contabilidad();

        return $this->escenario_factura_de_remitos();
    }

    /**
     * Comprobante (afip_ticket) de la contenedora, leido de la base.
     *
     * @param int $factura_id
     * @return object
     */
    protected function comprobante_de($factura_id)
    {
        $ticket = DB::table('afip_tickets')->where('sale_id', $factura_id)->first();

        $this->assertNotNull($ticket, 'La contenedora '.$factura_id.' tiene su comprobante.');

        return $ticket;
    }

    /**
     * CA13: V1, V2, R1, R2 y la factura de remitos. La contenedora no tiene asiento de venta; su
     * comprobante tiene UN asiento (Ventas D = IVA debito fiscal H = el IVA del pedido a ARCA); Deudores
     * queda en 3.200, Ventas en 3.200 menos el IVA traspasado, el IVA debito fiscal en el IVA del
     * comprobante y el costo de ventas en lo remitido (6 x 60 + 5 x 120); procesar dos veces no
     * agrega asientos y todos balancean.
     *
     * @group remitos
     * @test
     */
    public function test_contabilidad_no_duplica_venta_ni_iva()
    {
        $e = $this->escenario_contable_de_factura();

        $factura = $this->factura_ok($e['cliente'], [$e['r1']['id'], $e['r2']['id']]);

        $this->procesar();

        $ticket = $this->comprobante_de($factura['id']);

        $iva = (float) $ticket->importe_iva;

        $this->assertGreaterThan(0, $iva, 'El comprobante tiene IVA.');
        $this->assertEqualsWithDelta((float) $this->arca->payload['ImpIVA'], $iva, self::DELTA, 'importe_iva = ImpIVA del pedido SOAP.');

        /* La contenedora no asienta la venta; su comprobante asienta el traspaso del IVA, una vez. */
        $this->assertCount(0, $this->asientos_de('sales', $factura['id']), 'La contenedora no tiene asiento de venta.');

        $asientos = $this->activos_de('afip_tickets', $ticket->id);

        $this->assertCount(1, $asientos, 'Un unico asiento activo del comprobante.');

        $this->assert_lineas($asientos[0]->id, [
            '4.1'    => [$iva, 0],
            '2.1.03' => [0, $iva],
        ], 'Asiento del comprobante de la factura de remitos');

        $this->assert_balancea($asientos[0]->id);

        /* Mayores: lo de las ventas, sin duplicar. */
        $this->assertEqualsWithDelta(3200, $this->delta('1.1.03'), self::DELTA, 'Deudores por ventas: la deuda de V1 y V2.');
        $this->assertEqualsWithDelta(-(3200 - $iva), $this->delta('4.1'), self::DELTA, 'Ventas: 3.200 menos el IVA traspasado.');
        $this->assertEqualsWithDelta(-$iva, $this->delta('2.1.03'), self::DELTA, 'IVA debito fiscal: el del comprobante, una vez.');
        $this->assertEqualsWithDelta(6 * 60 + 5 * 120, $this->delta('5.1'), self::DELTA, 'Costo de ventas por lo remitido, sin cambios por facturar.');
        $this->assertEqualsWithDelta(-(6 * 60 + 5 * 120), $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias por lo remitido.');

        /* Procesar de nuevo no agrega asientos, y todos los activos balancean. */
        $cantidad = DB::table('journal_entries')->where('user_id', $this->usuario()->id)->count();

        $this->procesar();

        $this->assertEquals($cantidad, DB::table('journal_entries')->where('user_id', $this->usuario()->id)->count(), 'Procesar dos veces deja los mismos asientos.');

        foreach (DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('status', 'active')->get() as $asiento) {
            $this->assert_balancea($asiento->id);
        }
    }

    /**
     * CA14: el libro de IVA ventas de junio tiene UNA fila (la de la contenedora) con neto + IVA = 1.600 y
     * alicuota 21% del snapshot; V1 y V2 no tienen fila; el libro cuadra con el mayor (sin diferencias), el
     * IVA del libro es el haber del IVA debito fiscal y el del reporte operativo; el TXT de ventas trae
     * un comprobante y un registro de alicuota.
     *
     * @group remitos
     * @test
     */
    public function test_libro_de_iva_una_fila_y_cuadra_con_el_mayor()
    {
        $e = $this->escenario_contable_de_factura();

        $factura = $this->factura_ok($e['cliente'], [$e['r1']['id'], $e['r2']['id']]);

        $this->procesar();

        $ticket = $this->comprobante_de($factura['id']);

        $iva = (float) $ticket->importe_iva;

        $libro = $this->getJson('api/contabilidad/libro-iva/ventas?mes=2030-06')->assertStatus(200)->json();

        $this->assertCount(1, $libro['models'], 'Una sola fila en el libro: la de la contenedora.');

        $fila = $libro['models'][0];

        $this->assertSame('afip_tickets', $fila['source_type']);
        $this->assertEquals($ticket->id, (int) $fila['source_id'], 'La fila es el comprobante de la contenedora.');
        $this->assertEqualsWithDelta(1600, (float) $fila['total'], self::DELTA, 'Total de la fila.');
        $this->assertEqualsWithDelta($iva, (float) $fila['iva'], self::DELTA, 'IVA de la fila.');
        $this->assertFalse((bool) $fila['incompleto'], 'La fila tiene su detalle de alicuotas (snapshot).');
        $this->assertSame(80, (int) $fila['doc_tipo']);
        $this->assertSame('30712345671', (string) $fila['doc_numero']);

        $alicuota = $this->alicuota_de($fila, '0005');

        $this->assertNotNull($alicuota, 'La fila trae la alicuota 21%.');
        $this->assertEqualsWithDelta(1600, (float) $alicuota['neto'] + (float) $alicuota['iva'], self::DELTA, 'Neto + IVA al 21% = 1.600.');
        $this->assertEqualsWithDelta($iva, (float) $alicuota['iva'], self::DELTA, 'IVA al 21%.');

        foreach ($libro['models'] as $renglon) {
            $this->assertNotSame('sales', $renglon['source_type'], 'Ninguna venta por remitos figura en el libro.');
        }

        /* Cuadre con el mayor y con el reporte operativo. */
        $this->assertEqualsWithDelta($iva, (float) $libro['iva_libro'], self::DELTA, 'IVA del libro.');
        $this->assertEqualsWithDelta($iva, (float) $libro['iva_mayor'], self::DELTA, 'IVA del mayor.');
        $this->assertTrue($libro['cuadra'], 'El libro cuadra con el mayor.');
        $this->assertEqualsWithDelta(0, (float) $libro['diferencia'], self::DELTA);
        $this->assertCount(0, $libro['detalle'], 'Sin diferencias que explicar.');

        $mayor = -$this->saldo_de_cuenta_id($this->cuenta_id('2.1.03'), '2030-06-01', '2030-06-30');

        $this->assertEqualsWithDelta($iva, $mayor, self::DELTA, 'Haber del IVA debito fiscal en el mayor.');
        $this->assertEqualsWithDelta($iva, ContabilidadRepository::iva_debito($this->usuario()->id, '2030-06-01', '2030-06-30'), self::DELTA, 'IVA debito del reporte operativo.');

        /* TXT: un comprobante y una alicuota. */
        $this->assertCount(1, $this->registros_del_txt('ventas', '2030-06', 'comprobantes'), 'El TXT de comprobantes trae uno.');
        $this->assertCount(1, $this->registros_del_txt('ventas', '2030-06', 'alicuotas'), 'El TXT de alicuotas trae uno.');
    }
}
