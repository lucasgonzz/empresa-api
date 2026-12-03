<?php

namespace Tests\Feature\Importaciones;

use Illuminate\Support\Facades\DB;

/**
 * Importaciones (d3), CA7 - asientos del despacho (contabilidad activa ANTES del despacho): la compra va a
 * "Mercaderia en transito" con la cotizacion del despacho, el registro de los gastos suma al transito y a los
 * creditos fiscales, y la liquidacion pasa todo a "Mercaderias" dejando el transito en cero.
 *
 * Rojo esperado ANTES de construir: la ruta `POST api/import-dispatches` no existe (404 en vez de 201).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Asientos_Test extends ImportacionesTestCase
{
    /**
     * Cantidad de asientos del dueño (todos los estados).
     *
     * @return int
     */
    protected function cantidad_de_asientos_del_duenio()
    {
        return DB::table('journal_entries')->where('user_id', $this->usuario()->id)->count();
    }

    /**
     * CA7: compra (transito D 10.000.000 / Proveedores H 10.000.000 con moneda 2, cotizacion 1.000 y 10.000 u$s),
     * registro (transito D 2.500.000, IVA de importacion D 2.142.000, percepcion de IVA D 600.000, de Ganancias D
     * 600.000 / caja a imputar H 5.842.000) y liquidacion (Mercaderias D 12.500.000 / transito H 12.500.000): el saldo
     * de la cuenta de transito queda en 0. Cada asiento balancea.
     *
     * @group importaciones
     * @test
     */
    public function test_compra_registro_y_liquidacion_dejan_transito_en_cero()
    {
        $this->assert_esquema();
        $this->escenario_contable_de_importacion();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);
        $compra = $this->compra_del_despacho($despacho['id']);

        $this->liquidar($despacho['id'], '2030-05-20')->assertStatus(200);

        $liquidacion_id = (int) DB::table('import_dispatch_settlements')->where('import_dispatch_id', $despacho['id'])->value('id');

        $this->procesar();

        /* La compra: Mercaderia en transito (no Mercaderias) contra Proveedores, en dolares a la cotizacion del despacho. */
        $asiento_compra = $this->asiento_vigente_de('provider_orders', $compra->id);

        $this->assertSame(self::FECHA_DESPACHO, $this->dia($asiento_compra->date), 'La compra se asienta a la fecha del despacho.');

        $this->assert_lineas_por_nombre($asiento_compra->id, [
            self::CUENTA_TRANSITO    => [10000000, 0],
            self::CUENTA_PROVEEDORES => [0, 10000000],
        ], 'Asiento de la compra del despacho');

        $linea_proveedores = DB::table('journal_entry_lines')
            ->where('journal_entry_id', $asiento_compra->id)
            ->where('accounting_account_id', $this->cuenta_id_por_nombre(self::CUENTA_PROVEEDORES))
            ->first();

        $this->assertSame(2, (int) $linea_proveedores->currency_id, 'La deuda queda en dolares.');
        $this->assertEqualsWithDelta(1000, (float) $linea_proveedores->exchange_rate, 0.0001, 'A la cotizacion del despacho.');
        $this->assertEqualsWithDelta(10000, (float) $linea_proveedores->currency_amount, self::DELTA, 'Por 10.000 u$s.');

        /* El registro de los gastos. */
        $asiento_registro = $this->asiento_vigente_de('import_dispatches', $despacho['id']);

        $this->assertSame(self::FECHA_DESPACHO, $this->dia($asiento_registro->date));

        $this->assert_lineas_por_nombre($asiento_registro->id, [
            self::CUENTA_TRANSITO             => [2500000, 0],
            self::CUENTA_IVA_IMPORTACION      => [2142000, 0],
            self::CUENTA_PERCEPCION_IVA       => [600000, 0],
            self::CUENTA_PERCEPCION_GANANCIAS => [600000, 0],
            self::CUENTA_CAJA_A_IMPUTAR       => [0, 5842000],
        ], 'Asiento de registro del despacho');

        /* La liquidacion. */
        $asiento_liquidacion = $this->asiento_vigente_de('import_dispatch_settlements', $liquidacion_id);

        $this->assertSame('2030-05-20', $this->dia($asiento_liquidacion->date));

        $this->assert_lineas_por_nombre($asiento_liquidacion->id, [
            self::CUENTA_MERCADERIAS => [12500000, 0],
            self::CUENTA_TRANSITO    => [0, 12500000],
        ], 'Asiento de liquidacion');

        /* Mercaderia en transito: 10.000.000 + 2.500.000 - 12.500.000 = 0. */
        $this->assertEqualsWithDelta(0, $this->delta_por_nombre(self::CUENTA_TRANSITO), self::DELTA, 'El transito queda en cero.');
        $this->assertEqualsWithDelta(12500000, $this->delta_por_nombre(self::CUENTA_MERCADERIAS), self::DELTA, 'Mercaderias suma el costo puesto.');

        /* Las cuentas nuevas nacieron con su nombre. */
        foreach ([self::CUENTA_TRANSITO, self::CUENTA_IVA_IMPORTACION, self::CUENTA_PERCEPCION_IVA, self::CUENTA_PERCEPCION_GANANCIAS] as $nombre) {
            $this->assertNotNull($this->cuenta_id_por_nombre($nombre), 'Tiene que existir la cuenta "'.$nombre.'".');
        }
    }

    /**
     * CA7: correr `procesar()` dos veces no duplica asientos.
     *
     * @group importaciones
     * @test
     */
    public function test_idempotente()
    {
        $this->assert_esquema();
        $this->escenario_contable_de_importacion();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $this->liquidar($despacho['id'], '2030-05-20')->assertStatus(200);

        $this->procesar();

        $cantidad = $this->cantidad_de_asientos_del_duenio();

        $this->assertGreaterThan(0, DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', 'import_dispatches')->count(), 'Precondicion: el registro genero su asiento.');

        $this->procesar();

        $this->assertSame($cantidad, $this->cantidad_de_asientos_del_duenio(), 'Procesar de nuevo no agrega asientos.');
        $this->assertCount(1, $this->activos_de('import_dispatches', $despacho['id']), 'Un solo asiento vigente del registro.');
    }

    /**
     * CA7: cambiar el TC a 1.100 con el despacho en transito versiona la compra: v1 anulada, su contraasiento y v2 con
     * transito D 11.000.000; la deuda en dolares sigue en 10.000 u$s.
     *
     * @group importaciones
     * @test
     */
    public function test_cambio_de_tc_versiona_la_compra()
    {
        $this->assert_esquema();
        $this->escenario_contable_de_importacion();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);
        $compra = $this->compra_del_despacho($despacho['id']);

        $this->procesar();

        $this->assertCount(1, $this->asientos_de('provider_orders', $compra->id), 'Precondicion: la compra tiene su asiento v1.');

        $this->editar_despacho($despacho['id'], ['exchange_rate' => 1100])->assertStatus(200);

        $this->procesar();

        $asientos = $this->asientos_de('provider_orders', $compra->id);

        $this->assertCount(3, $asientos, 'Original, contraasiento y version nueva.');
        $this->assertSame('reversed', $asientos[0]->status);
        $this->assertSame('reversal', $asientos[1]->status);
        $this->assertSame('active', $asientos[2]->status);
        $this->assertSame(1, (int) $asientos[0]->version);
        $this->assertSame(2, (int) $asientos[2]->version, 'La compra pasa a la version 2.');

        $this->assert_lineas_por_nombre($asientos[2]->id, [
            self::CUENTA_TRANSITO    => [11000000, 0],
            self::CUENTA_PROVEEDORES => [0, 11000000],
        ], 'Compra a TC 1.100');

        $this->assertEqualsWithDelta(10000, $this->saldo_en_dolares_del_exterior(), self::DELTA, 'La cuenta corriente sigue en 10.000 u$s.');
        $this->assertEqualsWithDelta(1100, (float) $this->despacho($despacho['id'])->exchange_rate, 0.0001);
    }
}
