<?php

namespace Tests\Feature\Contabilidad;

use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b2), CA1 y CA2 - el Libro IVA Ventas se arma desde los comprobantes autorizados y CUADRA
 * con el mayor (una sola fuente): el IVA del libro es el movimiento del mes de la cuenta del rol
 * `vat_output`, y si no coincide al centavo la respuesta lo dice con el motivo.
 *
 * Escenario (junio de 2030, cliente "Heladeria Sur SRL"): FA 1 (21% neto 10.000, 10,5% neto 2.000), FB 2
 * consumidor final (21% neto 1.000), NC 1 sobre la FA (21% neto 1.000) y FA 3 (21% neto 500 y exento 300).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Libro_iva_ventas_cuadra_con_el_mayor_Test extends LibrosYCierreTestCase
{
    /**
     * CA1: el libro de junio tiene 4 renglones, los totales por alicuota del plan, la nota de credito en
     * negativo y el IVA del libro igual al del mayor y al del reporte operativo (debito menos notas de
     * credito).
     *
     * @group contabilidad
     * @test
     */
    public function test_libro_de_junio_cuadra_con_el_mayor_y_el_repositorio()
    {
        $escenario = $this->escenario_de_ventas_de_junio();

        $respuesta = $this->getJson('api/contabilidad/libro-iva/ventas?mes=2030-06');

        $respuesta->assertStatus(200);

        $libro = $respuesta->json();

        $this->assertCount(4, $libro['models'], 'Cuatro comprobantes en el mes.');

        /* Orden: fecha, tipo, punto de venta y numero. */
        $orden = [];

        foreach ($libro['models'] as $renglon) {
            $orden[] = $renglon['cbte_tipo'].'-'.$renglon['cbte_numero'];
        }

        $this->assertSame(['1-1', '6-2', '3-1', '1-3'], $orden, 'Orden del libro: 10/06, 12/06, 15/06 y 20/06.');

        $totales = $libro['totals'];

        $iva_21 = $this->alicuota_de($totales, '0005');
        $iva_105 = $this->alicuota_de($totales, '0004');

        $this->assertNotNull($iva_21, 'Los totales traen la alicuota 21%.');
        $this->assertNotNull($iva_105, 'Los totales traen la alicuota 10,5%.');
        $this->assertEqualsWithDelta(10500, (float) $iva_21['neto'], self::DELTA, 'Neto 21%: 10.000 + 1.000 - 1.000 + 500');
        $this->assertEqualsWithDelta(2205, (float) $iva_21['iva'], self::DELTA, 'IVA 21%');
        $this->assertEqualsWithDelta(2000, (float) $iva_105['neto'], self::DELTA, 'Neto 10,5%');
        $this->assertEqualsWithDelta(210, (float) $iva_105['iva'], self::DELTA, 'IVA 10,5%');
        $this->assertEqualsWithDelta(300, (float) $totales['exento'], self::DELTA, 'Exento');
        $this->assertEqualsWithDelta(15215, (float) $totales['total'], self::DELTA, 'Total del libro: 14.310 + 1.210 - 1.210 + 905');

        $this->assertEqualsWithDelta(2415, (float) $libro['iva_libro'], self::DELTA, 'IVA del libro');
        $this->assertEqualsWithDelta(2415, (float) $libro['iva_mayor'], self::DELTA, 'IVA del mayor (haber - debe de 2.1.03 en junio)');

        /* El mayor leido de la base, sin pasar por el endpoint. */
        $mayor = -$this->saldo_de_cuenta_id($this->cuenta_id('2.1.03'), '2030-06-01', '2030-06-30');

        $this->assertEqualsWithDelta(2415, $mayor, self::DELTA, 'El mayor de IVA debito fiscal en junio.');

        /* Y el reporte operativo: debito 2.625 menos notas de credito 210. */
        $duenio = $this->usuario()->id;

        $debito = ContabilidadRepository::iva_debito($duenio, '2030-06-01', '2030-06-30');
        $notas = ContabilidadRepository::iva_notas_credito($duenio, '2030-06-01', '2030-06-30');

        $this->assertEqualsWithDelta(2625, $debito, self::DELTA, 'IVA debito del reporte operativo.');
        $this->assertEqualsWithDelta(210, $notas, self::DELTA, 'IVA de notas de credito del reporte operativo.');
        $this->assertEqualsWithDelta($debito - $notas, (float) $libro['iva_libro'], self::DELTA, 'El libro nuevo coincide con el reporte operativo.');

        $this->assertTrue($libro['cuadra'], 'El libro cuadra con el mayor.');
        $this->assertEqualsWithDelta(0, (float) $libro['diferencia'], self::DELTA);
        $this->assertNotNull($libro['diferencia'], 'La diferencia viene informada aunque sea cero.');

        /* La nota de credito figura con importes negativos. */
        $nota = $this->renglon_de($libro['models'], 3, 1);

        $this->assertNotNull($nota, 'La nota de credito esta en el libro.');
        $this->assertEqualsWithDelta(-1210, (float) $nota['total'], self::DELTA, 'Total de la NC en negativo.');
        $this->assertEqualsWithDelta(-210, (float) $nota['iva'], self::DELTA, 'IVA de la NC en negativo.');

        $nota_alicuota = $this->alicuota_de($nota, '0005');

        $this->assertNotNull($nota_alicuota);
        $this->assertEqualsWithDelta(-1000, (float) $nota_alicuota['neto'], self::DELTA, 'Neto de la NC en negativo.');

        /* La factura A con dos alicuotas y la B de consumidor final. */
        $fa1 = $this->renglon_de($libro['models'], 1, 1);

        $this->assertEqualsWithDelta(14310, (float) $fa1['total'], self::DELTA);
        $this->assertCount(2, $fa1['alicuotas'], 'La FA 1 tiene dos alicuotas.');
        $this->assertSame(self::CUIT_CLIENTE, (string) $fa1['doc_numero']);
        $this->assertSame('Heladeria Sur SRL', $fa1['denominacion']);
        $this->assertSame(80, (int) $fa1['doc_tipo']);

        $fb = $this->renglon_de($libro['models'], 6, 2);

        $this->assertSame(99, (int) $fb['doc_tipo'], 'Consumidor final: tipo de documento 99.');
        $this->assertSame('CONSUMIDOR FINAL', $fb['denominacion']);
        $this->assertFalse((bool) $fb['incompleto']);
    }

    /**
     * CA2: un asiento manual del mes a IVA debito fiscal descuadra el libro: `cuadra=false`, la diferencia
     * es el importe manual y el detalle lo explica con el motivo "asientos_manuales".
     *
     * @group contabilidad
     * @test
     */
    public function test_asiento_manual_al_iva_df_descuadra_y_se_explica()
    {
        $this->escenario_de_ventas_de_junio();

        $this->alta_manual('2030-06-05', 'Ajuste manual de IVA', [['4.1', 50, 0], ['2.1.03', 0, 50]])->assertStatus(201);

        $libro = $this->getJson('api/contabilidad/libro-iva/ventas?mes=2030-06')->assertStatus(200)->json();

        $this->assertFalse($libro['cuadra'], 'Con un asiento manual al IVA el libro no cuadra.');
        $this->assertEqualsWithDelta(2415, (float) $libro['iva_libro'], self::DELTA, 'El libro sigue en 2.415 (viene de los comprobantes).');
        $this->assertEqualsWithDelta(2465, (float) $libro['iva_mayor'], self::DELTA, 'El mayor suma los 50 manuales.');
        $this->assertEqualsWithDelta(50, (float) $libro['diferencia'], self::DELTA, 'Diferencia = mayor - libro.');

        $manual = $this->detalle_con_motivo($libro['detalle'], 'asientos_manuales');

        $this->assertNotNull($manual, 'El detalle explica la diferencia con asientos manuales.');
        $this->assertEqualsWithDelta(50, (float) $manual['importe'], self::DELTA);
    }

    /**
     * CA2: un comprobante de una venta anterior a la activacion (sin asiento) figura en el libro y el detalle
     * lo senala con el motivo "sin_asiento"; el libro no cuadra por el IVA de ese comprobante.
     *
     * @group contabilidad
     * @test
     */
    public function test_comprobante_anterior_a_la_activacion_figura_sin_asiento()
    {
        $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2030-06-30');

        /* La venta existe ANTES de activar: queda por debajo de la marca de agua y no tiene asiento. */
        $articulo = $this->articulo_con_costo('zz Articulo anterior a la activacion', 0);
        $venta_vieja = $this->venta_a_cuenta_corriente($articulo, 1, 605);

        $this->escenario_de_ventas_de_junio(true);

        $vieja = $this->facturar_con_detalle($venta_vieja, 1, 'A', 1, 4, [['21', 500, 105]], 0, 0, self::CUIT_CLIENTE, '2030-06-03');

        $this->procesar();

        $this->assertCount(0, $this->asientos_de('afip_tickets', $vieja->id), 'Precondicion: el comprobante de la venta vieja no tiene asiento.');

        $libro = $this->getJson('api/contabilidad/libro-iva/ventas?mes=2030-06')->assertStatus(200)->json();

        $this->assertCount(5, $libro['models'], 'Los cuatro del escenario y el anterior a la activacion.');
        $this->assertNotNull($this->renglon_por_origen($libro['models'], 'afip_tickets', $vieja->id), 'El comprobante viejo esta en el libro.');

        $this->assertEqualsWithDelta(2520, (float) $libro['iva_libro'], self::DELTA, '2.415 + 105');
        $this->assertEqualsWithDelta(2415, (float) $libro['iva_mayor'], self::DELTA, 'El mayor no tiene el IVA del comprobante viejo.');
        $this->assertFalse($libro['cuadra']);
        $this->assertEqualsWithDelta(-105, (float) $libro['diferencia'], self::DELTA, 'Diferencia = mayor - libro.');

        $item = $this->detalle_con_motivo($libro['detalle'], 'sin_asiento', $vieja->id);

        $this->assertNotNull($item, 'El detalle senala el comprobante sin asiento.');
        $this->assertSame('afip_tickets', $item['source_type']);
        $this->assertEqualsWithDelta(105, (float) $item['libro'], self::DELTA);
        $this->assertNotNull($item['mayor'], 'El mayor del comprobante viene informado aunque sea cero.');
        $this->assertEqualsWithDelta(0, (float) $item['mayor'], self::DELTA);
    }
}
