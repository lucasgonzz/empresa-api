<?php

namespace Tests\Feature\Contabilidad;

use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use App\Models\CreditAccount;

/**
 * Contabilidad (b1) - sumas y saldos del escenario mixto (CA14): el balance cierra (suma del debe =
 * suma del haber) y los saldos del mayor coinciden con los reportes actuales que leen las tablas
 * operativas (`ContabilidadRepository`), que hacen de oraculo.
 *
 * El escenario junto es CA3 + CA4 + CA5 + CA6 + CA8 + CA9 en junio de 2030.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Sumas_y_saldos_cuadra_con_reportes_Test extends ContabilidadTestCase
{
    /**
     * Arma el escenario mixto completo y procesa.
     *
     * @return array  Ids de los clientes con saldo de cuenta corriente al final del escenario.
     */
    protected function armar_escenario_mixto()
    {
        $this->activar_contabilidad();

        $banco = $this->crear_caja_abierta('Banco Nación');
        $mostrador = $this->crear_caja_abierta('Mostrador');

        /* CA3: venta a cuenta corriente con factura A y costo. */
        $articulo_600 = $this->articulo_con_costo('zz Articulo mixto 600', 600);
        $cliente_a = $this->crear_cliente_cc('zz Cliente mixto A');
        $venta_a = $this->venta_a_cuenta_corriente($articulo_600, 1, 1210, $cliente_a);
        $this->facturar_venta($venta_a, 210);

        /* CA4: venta de contado a la caja. */
        $this->venta_de_contado($articulo_600, 1, 1000, $mostrador);

        /* CA5: compra con IVA y percepciones. */
        $proveedor = $this->crear_proveedor_cc('zz Proveedor mixto');
        $this->compra_con_factura($proveedor, 10000, 2100, 300, 250, '2030-06-01');

        /* CA6: el cliente A cobra con un cheque de 1.210 y lo deposita en el banco. */
        $cheque = $this->cobrar_con_cheque($cliente_a, 1210, 'MIX-1210');
        $this->avanzar_reloj();
        $this->putJson('api/cheque/cobrar', ['cheque_id' => $cheque->id, 'caja_id' => $banco->id])->assertStatus(200);

        /* CA8: gasto con IVA en efectivo. */
        $this->crear_gasto_en_efectivo($this->crear_concepto_de_gasto('Luz'), 1210, 210, $mostrador);

        /* CA9: venta de 2 u a 605 con factura y devolucion de 1 u con su nota facturada. */
        $articulo_300 = $this->articulo_con_costo('zz Articulo mixto 300', 300);
        $cliente_b = $this->crear_cliente_cc('zz Cliente mixto B');
        $venta_b = $this->venta_a_cuenta_corriente($articulo_300, 2, 605, $cliente_b);
        $this->facturar_venta($venta_b, 210);
        $nota = $this->devolver_unidades($venta_b, $articulo_300, 2, 1, 605);
        $this->facturar_nota_de_credito($nota, $venta_b, 105);

        $this->procesar();

        return [$cliente_a->id, $cliente_b->id];
    }

    /**
     * Fila de la respuesta de sumas y saldos por codigo de cuenta.
     *
     * @param array $filas
     * @param string $codigo
     * @return array
     */
    protected function fila_por_codigo($filas, $codigo)
    {
        foreach ($filas as $fila) {

            if ((string) $fila['code'] === (string) $codigo) {
                return $fila;
            }
        }

        $this->fail('La respuesta de sumas y saldos no trae la cuenta '.$codigo);
    }

    /**
     * CA14: el balance cierra y los saldos coinciden con `ContabilidadRepository` del mismo rango y dueño.
     *
     * @group contabilidad
     * @test
     */
    public function test_escenario_mixto_cuadra_con_contabilidad_repository()
    {
        list($cliente_a_id, $cliente_b_id) = $this->armar_escenario_mixto();

        $respuesta = $this->getJson('api/contabilidad/sumas-y-saldos?desde='.self::DESDE.'&hasta='.self::HASTA);

        $respuesta->assertStatus(200);

        $this->assertTrue((bool) $respuesta->json('balancea'), 'El balance de sumas y saldos tiene que cerrar.');
        $this->assertEqualsWithDelta(
            (float) $respuesta->json('totals.debit'),
            (float) $respuesta->json('totals.credit'),
            self::DELTA,
            'Suma del debe = suma del haber.'
        );
        $this->assertGreaterThan(0, (float) $respuesta->json('totals.debit'));

        $filas = $respuesta->json('models');

        $duenio = $this->usuario()->id;

        /* Ventas (acreedor) = ventas_brutas - devoluciones. */
        $ventas = $this->fila_por_codigo($filas, '4.1');

        $this->assertEqualsWithDelta(
            ContabilidadRepository::ventas_brutas($duenio, self::DESDE, self::HASTA) - ContabilidadRepository::devoluciones($duenio, self::DESDE, self::HASTA),
            (float) $ventas['credit'] - (float) $ventas['debit'],
            self::DELTA,
            'Ventas = ventas brutas - devoluciones'
        );

        /* IVA debito = iva_debito - iva_notas_credito. */
        $iva_debito = $this->fila_por_codigo($filas, '2.1.03');

        $this->assertEqualsWithDelta(
            ContabilidadRepository::iva_debito($duenio, self::DESDE, self::HASTA) - ContabilidadRepository::iva_notas_credito($duenio, self::DESDE, self::HASTA),
            (float) $iva_debito['credit'] - (float) $iva_debito['debit'],
            self::DELTA,
            'IVA debito fiscal = iva_debito - iva_notas_credito'
        );

        /* Costo de ventas = costo vendido - costo devuelto. */
        $cmv = $this->fila_por_codigo($filas, '5.1');

        $this->assertEqualsWithDelta(
            ContabilidadRepository::costo_mercaderia_vendida($duenio, self::DESDE, self::HASTA) - ContabilidadRepository::costo_mercaderia_devuelta($duenio, self::DESDE, self::HASTA),
            (float) $cmv['debit'] - (float) $cmv['credit'],
            self::DELTA,
            'Costo de mercaderias vendidas'
        );

        /* IVA credito y percepciones. */
        $iva_credito = $this->fila_por_codigo($filas, '1.1.05.01');

        $this->assertEqualsWithDelta(
            ContabilidadRepository::iva_credito($duenio, self::DESDE, self::HASTA),
            (float) $iva_credito['debit'] - (float) $iva_credito['credit'],
            self::DELTA,
            'IVA credito fiscal'
        );

        $percepciones = ContabilidadRepository::percepciones_sufridas($duenio, self::DESDE, self::HASTA);

        $percepcion_iva = $this->fila_por_codigo($filas, '1.1.05.02');
        $percepcion_iibb = $this->fila_por_codigo($filas, '1.1.05.03');

        $this->assertEqualsWithDelta((float) $percepciones['iva'], (float) $percepcion_iva['debit'] - (float) $percepcion_iva['credit'], self::DELTA, 'Percepciones de IVA');
        $this->assertEqualsWithDelta((float) $percepciones['iibb'], (float) $percepcion_iibb['debit'] - (float) $percepcion_iibb['credit'], self::DELTA, 'Percepciones de IIBB');

        /* Deudores = suma de los saldos de cuenta corriente de los clientes del escenario. */
        $saldo_de_los_clientes = (float) CreditAccount::where('model_name', 'client')
            ->whereIn('model_id', [$cliente_a_id, $cliente_b_id])
            ->where('moneda_id', 1)
            ->sum('saldo');

        $this->assertEqualsWithDelta($saldo_de_los_clientes, $this->delta('1.1.03'), self::DELTA, 'Deudores = saldo de las cuentas corrientes del escenario');
        $this->assertEqualsWithDelta(605, $saldo_de_los_clientes, self::DELTA, 'Precondicion: el unico cliente que debe es el de la devolucion parcial.');

        /* Todos los asientos generados balancean uno por uno. */
        $sin_balancear = \Illuminate\Support\Facades\DB::table('journal_entries')
            ->join('journal_entry_lines', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.user_id', $duenio)
            ->groupBy('journal_entries.id')
            ->havingRaw('ABS(SUM(journal_entry_lines.debit) - SUM(journal_entry_lines.credit)) > 0.005')
            ->pluck('journal_entries.id')
            ->all();

        $this->assertSame([], $sin_balancear, 'Ningun asiento puede quedar desbalanceado.');
    }

    /**
     * CA14 (arbol): las filas padre de sumas y saldos acumulan a sus hijas.
     *
     * @group contabilidad
     * @test
     */
    public function test_sumas_y_saldos_acumula_los_padres()
    {
        $this->armar_escenario_mixto();

        $respuesta = $this->getJson('api/contabilidad/sumas-y-saldos?desde='.self::DESDE.'&hasta='.self::HASTA);

        $respuesta->assertStatus(200);

        $filas = $respuesta->json('models');

        $padre = $this->fila_por_codigo($filas, '1.1.01');

        $suma_debe = 0;
        $suma_haber = 0;

        foreach ($filas as $fila) {

            if (strpos((string) $fila['code'], '1.1.01.') === 0) {
                $suma_debe += (float) $fila['debit'];
                $suma_haber += (float) $fila['credit'];
            }
        }

        $this->assertGreaterThan(0, $suma_debe, 'Precondicion: las cajas tienen movimientos.');
        $this->assertEqualsWithDelta($suma_debe, (float) $padre['debit'], self::DELTA, 'El padre 1.1.01 acumula el debe de sus subcuentas.');
        $this->assertEqualsWithDelta($suma_haber, (float) $padre['credit'], self::DELTA, 'El padre 1.1.01 acumula el haber de sus subcuentas.');
    }
}
