<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b2), CA8 - posicion de IVA mensual con arrastre, sacada del mayor (la misma fuente que los
 * libros). La formula sigue el formulario de la declaracion jurada: el saldo tecnico a favor pasa al mes
 * siguiente, y recien despues se restan percepciones y retenciones (saldo de libre disponibilidad).
 *
 * Junio: DF 2.625, NC 210, CF 5.880 y percepcion de IVA 600. Julio: una factura de neto 30.000 (IVA 6.300) y
 * una compra de neto 5.000 (IVA 1.050). Se pide la posicion de agosto: la cadena trae junio, julio y agosto.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Posicion_de_iva_con_arrastre_Test extends LibrosYCierreTestCase
{
    /**
     * Suma del debe o del haber de una cuenta en un rango de fechas de asiento (sin filtrar por tipo de
     * asiento: en estos escenarios todavia no hay cierre ni apertura).
     *
     * @param string $codigo  Codigo de la cuenta.
     * @param string $columna  'debit' | 'credit'
     * @param string $desde
     * @param string $hasta
     * @return float
     */
    protected function suma_de_lineas($codigo, $columna, $desde, $hasta)
    {
        $suma = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.accounting_account_id', $this->cuenta_id($codigo))
            ->where('journal_entries.date', '>=', $desde)
            ->where('journal_entries.date', '<=', $hasta)
            ->sum('journal_entry_lines.'.$columna);

        return round((float) $suma, 2);
    }

    /**
     * CA8: junio deja saldo tecnico a favor de 3.465 y percepciones de 600 como libre disponibilidad; julio
     * los consume (determinado 1.785 y a pagar 1.185); agosto arranca en cero. El debito y el credito de cada
     * mes coinciden con el mayor del mes.
     *
     * @group contabilidad
     * @test
     */
    public function test_arrastre_tecnico_y_libre_disponibilidad_junio_julio_agosto()
    {
        $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2030-08-31');
        $this->activar_contabilidad();

        $ventas = $this->escenario_de_ventas_de_junio(false);
        $compras = $this->escenario_de_compras_de_junio(false);

        /* Julio: factura de neto 30.000 con IVA 6.300 y compra de neto 5.000 con IVA 1.050. */
        $this->mover_reloj('2030-07-10');
        $articulo = $this->articulo_con_costo('zz Articulo posicion de julio', 0);
        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 36300, $ventas['cliente']);
        $this->facturar_venta($venta, 6300, '2030-07-10');

        $this->compra_con_factura($compras['proveedor'], 5000, 1050, 0, 0, '2030-07-08');

        $this->procesar();

        $this->mover_reloj('2030-08-31');

        $respuesta = $this->getJson('api/contabilidad/posicion-iva?mes=2030-08');

        $respuesta->assertStatus(200);

        $this->assertSame('certificados', $respuesta->json('retenciones_origen'), 'Las retenciones de IVA vienen de los certificados.');

        $meses = $respuesta->json('models');

        $this->assertCount(3, $meses, 'La cadena va desde el mes de la activacion (junio) hasta el pedido (agosto).');
        $this->assertSame(['2030-06', '2030-07', '2030-08'], [$meses[0]['mes'], $meses[1]['mes'], $meses[2]['mes']]);

        /* Junio. */
        $junio = $meses[0];

        $this->assertEqualsWithDelta(2625, (float) $junio['debito_fiscal'], self::DELTA, 'Junio: debito fiscal');
        $this->assertEqualsWithDelta(210, (float) $junio['notas_credito'], self::DELTA, 'Junio: notas de credito');
        $this->assertEqualsWithDelta(5880, (float) $junio['credito_fiscal'], self::DELTA, 'Junio: credito fiscal');
        $this->assertEqualsWithDelta(0, (float) $junio['tecnico_anterior'], self::DELTA, 'Junio: el primer mes arranca sin saldo anterior');
        $this->assertEqualsWithDelta(3465, (float) $junio['tecnico_a_favor'], self::DELTA, 'Junio: saldo tecnico a favor');
        $this->assertEqualsWithDelta(0, (float) $junio['determinado'], self::DELTA, 'Junio: IVA determinado');
        $this->assertEqualsWithDelta(600, (float) $junio['percepciones'], self::DELTA, 'Junio: percepciones de IVA');
        $this->assertNotNull($junio['retenciones'], 'Las retenciones vienen informadas aunque sean cero.');
        $this->assertEqualsWithDelta(0, (float) $junio['retenciones'], self::DELTA, 'Junio: retenciones de IVA');
        $this->assertEqualsWithDelta(600, (float) $junio['libre_a_favor'], self::DELTA, 'Junio: saldo de libre disponibilidad');
        $this->assertEqualsWithDelta(0, (float) $junio['a_pagar'], self::DELTA, 'Junio: nada a pagar');

        /* Julio. */
        $julio = $meses[1];

        $this->assertEqualsWithDelta(6300, (float) $julio['debito_fiscal'], self::DELTA, 'Julio: debito fiscal');
        $this->assertEqualsWithDelta(0, (float) $julio['notas_credito'], self::DELTA, 'Julio: sin notas de credito');
        $this->assertEqualsWithDelta(1050, (float) $julio['credito_fiscal'], self::DELTA, 'Julio: credito fiscal');
        $this->assertEqualsWithDelta(3465, (float) $julio['tecnico_anterior'], self::DELTA, 'Julio: el tecnico de junio pasa a julio');
        $this->assertEqualsWithDelta(0, (float) $julio['tecnico_a_favor'], self::DELTA, 'Julio: lo consumio');
        $this->assertEqualsWithDelta(1785, (float) $julio['determinado'], self::DELTA, 'Julio: 6.300 - 1.050 - 3.465');
        $this->assertEqualsWithDelta(600, (float) $julio['libre_anterior'], self::DELTA, 'Julio: la libre disponibilidad de junio pasa a julio');
        $this->assertEqualsWithDelta(0, (float) $julio['libre_a_favor'], self::DELTA, 'Julio: la consumio');
        $this->assertEqualsWithDelta(1185, (float) $julio['a_pagar'], self::DELTA, 'Julio: 1.785 - 600');

        /* Agosto: sin movimientos y sin saldos que arrastrar. */
        $agosto = $meses[2];

        foreach (['debito_fiscal', 'notas_credito', 'credito_fiscal', 'tecnico_anterior', 'tecnico_a_favor', 'determinado', 'percepciones', 'retenciones', 'libre_anterior', 'libre_a_favor', 'a_pagar'] as $clave) {

            $this->assertNotNull($agosto[$clave], 'Agosto trae "'.$clave.'" informado.');
            $this->assertEqualsWithDelta(0, (float) $agosto[$clave], self::DELTA, 'Agosto: '.$clave);
        }

        /* El debito y el credito de cada mes son los del mayor. */
        $this->assertEqualsWithDelta($this->suma_de_lineas('2.1.03', 'credit', '2030-06-01', '2030-06-30'), (float) $junio['debito_fiscal'], self::DELTA, 'Junio: DF = haber de 2.1.03');
        $this->assertEqualsWithDelta($this->suma_de_lineas('2.1.03', 'debit', '2030-06-01', '2030-06-30'), (float) $junio['notas_credito'], self::DELTA, 'Junio: NC = debe de 2.1.03');
        $this->assertEqualsWithDelta($this->suma_de_lineas('1.1.05.01', 'debit', '2030-06-01', '2030-06-30'), (float) $junio['credito_fiscal'], self::DELTA, 'Junio: CF = debe de 1.1.05.01');
        $this->assertEqualsWithDelta($this->suma_de_lineas('2.1.03', 'credit', '2030-07-01', '2030-07-31'), (float) $julio['debito_fiscal'], self::DELTA, 'Julio: DF = haber de 2.1.03');
        $this->assertEqualsWithDelta($this->suma_de_lineas('1.1.05.01', 'debit', '2030-07-01', '2030-07-31'), (float) $julio['credito_fiscal'], self::DELTA, 'Julio: CF = debe de 1.1.05.01');
    }
}
