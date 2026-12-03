<?php

namespace Tests\Feature\BienesDeUso;

use Illuminate\Support\Facades\DB;

/**
 * Bienes de uso (d2), CA9 y CA10 - baja y venta de un bien: vista previa del resultado, asiento de la baja (con su
 * resultado), validaciones con texto exacto, cuotas posteriores que se borran y anulacion de la baja.
 *
 * Escenario: contabilidad activada el 15/12/2026; "Freezer horizontal" de $1.200.000, vida 60 meses, alta 01/01/2027
 * (cuota de 20.000).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Baja_y_venta_Test extends BienesDeUsoTestCase
{
    /**
     * Arma el escenario con las cuotas de enero a junio registradas y asentadas (hoy 01/07/2027).
     *
     * @return array  El bien creado.
     */
    protected function escenario_con_seis_cuotas()
    {
        $this->escenario_contable('2026-12-15', '2027-07-01');

        $bien = $this->crear_bien();

        $this->amortizar();
        $this->procesar();

        $this->assertCount(6, $this->cuotas_de($bien['id']), 'Precondicion: seis cuotas (enero a junio).');

        return $bien;
    }

    /**
     * Da de baja un bien por el endpoint real.
     *
     * @param int $bien_id
     * @param array $cuerpo  date, type, price, notes.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function dar_de_baja($bien_id, $cuerpo)
    {
        return $this->postJson('api/fixed-assets/'.$bien_id.'/dispose', $cuerpo);
    }

    /**
     * CA9: vista previa de la venta del 15/07/2027 a 1.000.000 (amortizado 120.000, valor de libro 1.080.000,
     * resultado -80.000); la venta genera el asiento de la baja del 15/07/2027 con sus cuatro renglones y las
     * cuentas nuevas nacen con los codigos del plan; el comando de 2027-07 despues ya no crea cuotas del bien.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_preview_y_venta_con_perdida()
    {

        $bien = $this->escenario_con_seis_cuotas();

        $preview = $this->getJson('api/fixed-assets/'.$bien['id'].'/disposal-preview?date=2027-07-15&type=sale&price=1000000');

        $preview->assertStatus(200);
        $this->assertEqualsWithDelta(120000, (float) $preview->json('accumulated'), self::DELTA, 'Amortizado a la baja.');
        $this->assertEqualsWithDelta(1080000, (float) $preview->json('book_value'), self::DELTA, 'Valor de libro.');
        $this->assertEqualsWithDelta(-80000, (float) $preview->json('result'), self::DELTA, 'Precio menos valor de libro: perdida.');

        $this->assertNull(DB::table('fixed_assets')->where('id', $bien['id'])->value('disposed_at'), 'La vista previa no da de baja.');

        $respuesta = $this->dar_de_baja($bien['id'], ['date' => '2027-07-15', 'type' => 'sale', 'price' => 1000000, 'notes' => 'Vendido a Frio Sur']);

        $respuesta->assertStatus(200);

        $fila = DB::table('fixed_assets')->where('id', $bien['id'])->first();

        $this->assertSame('2027-07-15', $this->dia($fila->disposed_at));
        $this->assertSame('sale', $fila->disposal_type);
        $this->assertEqualsWithDelta(1000000, (float) $fila->disposal_price, self::DELTA);
        $this->assertSame('Vendido a Frio Sur', $fila->disposal_notes);

        $this->procesar();

        $asientos = $this->activos_de('fixed_assets', $bien['id']);

        $this->assertCount(1, $asientos, 'Un asiento vigente de la baja.');
        $this->assertSame('2027-07-15', $this->dia($asientos[0]->date));

        $this->assert_lineas_por_nombre($asientos[0]->id, [
            self::CUENTA_AMORT_ACUMULADA => [120000, 0],
            self::CUENTA_DEUDORES        => [1000000, 0],
            self::CUENTA_RESULTADO       => [80000, 0],
            self::CUENTA_BIENES          => [0, 1200000],
        ], 'Asiento de la venta con perdida');

        $lineas = $this->lineas_por_nombre($asientos[0]->id);

        $this->assertSame('4.3', $lineas[self::CUENTA_RESULTADO]['code'], 'El resultado por venta nace en 4.3 (libre en el plan por defecto).');
        $this->assertSame('1.1.07', $lineas[self::CUENTA_DEUDORES]['code'], 'Los deudores por venta nacen en 1.1.07.');
        $this->assertSame('1.2.01', $lineas[self::CUENTA_BIENES]['code'], 'Se acredita la cuenta Bienes de uso del plan.');

        $this->assertSame('income', DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', self::CUENTA_RESULTADO)->value('type'));
        $this->assertSame('asset', DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', self::CUENTA_DEUDORES)->value('type'));

        /* El comando de julio ya no amortiza el bien vendido. */
        $this->mover_reloj('2027-08-01');

        $this->assertSame(0, $this->amortizar());
        $this->assertStringContainsString('periodo=2027-07 cuotas=0', $this->salida_del_comando);
        $this->assertCount(6, $this->cuotas_de($bien['id']), 'Despues de la baja no hay mas cuotas.');
    }

    /**
     * CA9: el listado no trae al bien dado de baja salvo que se pida `status=disposed` o `status=all`.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_el_listado_filtra_por_estado()
    {

        $bien = $this->escenario_con_seis_cuotas();

        $this->dar_de_baja($bien['id'], ['date' => '2027-07-15', 'type' => 'sale', 'price' => 1000000])->assertStatus(200);

        $ids = function ($query) {

            $respuesta = $this->getJson('api/fixed-assets?date=2027-12-31'.$query)->assertStatus(200);

            $resultado = [];

            foreach ($respuesta->json('models') as $renglon) {
                $resultado[] = (int) $renglon['id'];
            }

            return $resultado;
        };

        $this->assertNotContains((int) $bien['id'], $ids(''), 'Por defecto no salen los dados de baja.');
        $this->assertNotContains((int) $bien['id'], $ids('&status=active'));
        $this->assertContains((int) $bien['id'], $ids('&status=disposed'));
        $this->assertContains((int) $bien['id'], $ids('&status=all'));
    }

    /**
     * CA9: vender el bien por 1.200.000 deja una ganancia de 120.000 (vista previa y asiento: el resultado va al
     * haber).
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_venta_con_ganancia()
    {

        $bien = $this->escenario_con_seis_cuotas();

        $preview = $this->getJson('api/fixed-assets/'.$bien['id'].'/disposal-preview?date=2027-07-15&type=sale&price=1200000')->assertStatus(200);

        $this->assertEqualsWithDelta(120000, (float) $preview->json('result'), self::DELTA, 'Ganancia de 120.000.');

        $this->dar_de_baja($bien['id'], ['date' => '2027-07-15', 'type' => 'sale', 'price' => 1200000])->assertStatus(200);

        $this->procesar();

        $asientos = $this->activos_de('fixed_assets', $bien['id']);

        $this->assertCount(1, $asientos);

        $this->assert_lineas_por_nombre($asientos[0]->id, [
            self::CUENTA_AMORT_ACUMULADA => [120000, 0],
            self::CUENTA_DEUDORES        => [1200000, 0],
            self::CUENTA_BIENES          => [0, 1200000],
            self::CUENTA_RESULTADO       => [0, 120000],
        ], 'Asiento de la venta con ganancia');
    }

    /**
     * CA9: una baja por rotura (sin precio) el 10/04/2027 con enero a marzo registrados: se acreditan los bienes de
     * uso, se debita lo amortizado (60.000) y todo el valor de libro (1.140.000) va a resultado; sin deudores.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_baja_por_rotura()
    {
        $this->escenario_contable('2026-12-15', '2027-04-01');

        $bien = $this->crear_bien();

        $this->amortizar();
        $this->procesar();

        $this->assertCount(3, $this->cuotas_de($bien['id']), 'Precondicion: tres cuotas (enero a marzo).');

        $preview = $this->getJson('api/fixed-assets/'.$bien['id'].'/disposal-preview?date=2027-04-10&type=write_off')->assertStatus(200);

        $this->assertEqualsWithDelta(60000, (float) $preview->json('accumulated'), self::DELTA);
        $this->assertEqualsWithDelta(1140000, (float) $preview->json('book_value'), self::DELTA);
        $this->assertEqualsWithDelta(-1140000, (float) $preview->json('result'), self::DELTA, 'Sin precio, todo el valor de libro es perdida.');

        $this->dar_de_baja($bien['id'], ['date' => '2027-04-10', 'type' => 'write_off', 'notes' => 'Se rompio el compresor'])->assertStatus(200);

        $this->procesar();

        $asientos = $this->activos_de('fixed_assets', $bien['id']);

        $this->assertCount(1, $asientos);
        $this->assertSame('2027-04-10', $this->dia($asientos[0]->date));

        $this->assert_lineas_por_nombre($asientos[0]->id, [
            self::CUENTA_AMORT_ACUMULADA => [60000, 0],
            self::CUENTA_RESULTADO       => [1140000, 0],
            self::CUENTA_BIENES          => [0, 1200000],
        ], 'Asiento de la baja por rotura');

        $fila = DB::table('fixed_assets')->where('id', $bien['id'])->first();

        $this->assertSame('write_off', $fila->disposal_type);
        $this->assertNull($fila->disposal_price, 'Una baja sin venta no guarda precio.');
    }

    /**
     * CA9: validaciones de la baja con el texto exacto y sin cambiar el bien: segunda baja, fecha anterior al alta y
     * venta sin precio.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_validaciones()
    {

        $bien = $this->escenario_con_seis_cuotas();

        /* Fecha anterior al alta. */
        $anterior = $this->dar_de_baja($bien['id'], ['date' => '2026-12-31', 'type' => 'write_off']);

        $anterior->assertStatus(422);
        $this->assertSame('La fecha de baja no puede ser anterior a la fecha de alta (01/01/2027).', $anterior->json('message'));

        /* Venta sin precio. */
        $sin_precio = $this->dar_de_baja($bien['id'], ['date' => '2027-07-15', 'type' => 'sale']);

        $sin_precio->assertStatus(422);
        $this->assertSame('Poné el precio de venta.', $sin_precio->json('message'));

        $this->assertNull(DB::table('fixed_assets')->where('id', $bien['id'])->value('disposed_at'), 'Los 422 no dan de baja.');

        /* Segunda baja. */
        $this->dar_de_baja($bien['id'], ['date' => '2027-07-15', 'type' => 'sale', 'price' => 1000000])->assertStatus(200);

        $segunda = $this->dar_de_baja($bien['id'], ['date' => '2027-07-20', 'type' => 'write_off']);

        $segunda->assertStatus(422);
        $this->assertSame('El bien ya está dado de baja.', $segunda->json('message'));
        $this->assertSame('2027-07-15', $this->dia(DB::table('fixed_assets')->where('id', $bien['id'])->value('disposed_at')), 'La segunda baja no cambia la fecha.');
    }

    /**
     * CA10: con las cuotas de enero a agosto registradas y asentadas, dar de baja el 15/07/2027 borra las de julio
     * y agosto; las corridas de julio y agosto quedan con su contraasiento y sin asiento vigente; el asiento de la
     * baja lleva 120.000 de amortizacion acumulada.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_baja_borra_cuotas_posteriores()
    {
        $this->escenario_contable('2026-12-15', '2027-09-01');

        $bien = $this->crear_bien();

        $this->amortizar();
        $this->procesar();

        $this->assertCount(8, $this->cuotas_de($bien['id']), 'Precondicion: enero a agosto.');

        $corridas = $this->corridas_por_periodo();

        $this->assertSame(1, $this->cantidad_de_asientos('fixed_asset_depreciation_runs', $corridas['2027-07'], 'active'), 'Precondicion: julio asentado.');
        $this->assertSame(1, $this->cantidad_de_asientos('fixed_asset_depreciation_runs', $corridas['2027-08'], 'active'), 'Precondicion: agosto asentado.');

        $this->dar_de_baja($bien['id'], ['date' => '2027-07-15', 'type' => 'sale', 'price' => 1000000])->assertStatus(200);

        $this->procesar();

        $this->assertSame(['2027-01', '2027-02', '2027-03', '2027-04', '2027-05', '2027-06'], $this->periodos_de($bien['id']), 'Quedan enero a junio.');

        foreach (['2027-07', '2027-08'] as $periodo) {

            $corrida = $corridas[$periodo];

            $this->assertSame(0, $this->cantidad_de_asientos('fixed_asset_depreciation_runs', $corrida, 'active'), 'La corrida '.$periodo.' queda sin asiento vigente.');
            $this->assertSame(1, $this->cantidad_de_asientos('fixed_asset_depreciation_runs', $corrida, 'reversed'), 'El original de '.$periodo.' queda anulado.');
            $this->assertSame(1, $this->cantidad_de_asientos('fixed_asset_depreciation_runs', $corrida, 'reversal'), 'Con su contraasiento ('.$periodo.').');
        }

        $baja = $this->activos_de('fixed_assets', $bien['id']);

        $this->assertCount(1, $baja);
        $this->assertEqualsWithDelta(120000, $this->lineas_por_nombre($baja[0]->id)[self::CUENTA_AMORT_ACUMULADA]['debit'], self::DELTA, 'La baja lleva la amortizacion acumulada hasta junio.');

        /* El mayor de la amortizacion acumulada queda coherente: 120.000 acumulados y todos debitados por la baja. */
        $this->assertEqualsWithDelta(0, $this->delta_por_nombre(self::CUENTA_AMORT_ACUMULADA), self::DELTA, 'La baja cancela toda la amortizacion acumulada.');
    }

    /**
     * CA10: anular la baja revierte el asiento de la baja, el bien vuelve a estar vigente y el comando recrea las
     * cuotas de julio y agosto.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_anular_baja()
    {
        $this->escenario_contable('2026-12-15', '2027-09-01');

        $bien = $this->crear_bien();

        $this->amortizar();
        $this->procesar();

        $this->dar_de_baja($bien['id'], ['date' => '2027-07-15', 'type' => 'sale', 'price' => 1000000])->assertStatus(200);
        $this->procesar();

        $this->assertCount(6, $this->cuotas_de($bien['id']), 'Precondicion: la baja dejo seis cuotas.');

        $this->postJson('api/fixed-assets/'.$bien['id'].'/undo-disposal')->assertStatus(200);

        $this->procesar();

        $fila = DB::table('fixed_assets')->where('id', $bien['id'])->first();

        $this->assertNull($fila->disposed_at, 'El bien vuelve a estar vigente.');
        $this->assertNull($fila->disposal_type);
        $this->assertNull($fila->disposal_price);

        $this->assertSame(0, $this->cantidad_de_asientos('fixed_assets', $bien['id'], 'active'), 'El asiento de la baja ya no esta vigente.');
        $this->assertSame(1, $this->cantidad_de_asientos('fixed_assets', $bien['id'], 'reversal'), 'Queda su contraasiento.');

        $this->assertSame(0, $this->amortizar());
        $this->assertStringContainsString('periodo=2027-08 cuotas=2', $this->salida_del_comando, 'El comando recrea julio y agosto.');
        $this->assertCount(8, $this->cuotas_de($bien['id']));

        $this->procesar();

        $julio = DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', 'fixed_asset_depreciation_runs')->where('status', 'active')->where('date', '2027-07-31')->count();
        $agosto = DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', 'fixed_asset_depreciation_runs')->where('status', 'active')->where('date', '2027-08-31')->count();

        $this->assertSame(1, $julio, 'Vuelve el asiento de julio.');
        $this->assertSame(1, $agosto, 'Vuelve el asiento de agosto.');
    }
}
