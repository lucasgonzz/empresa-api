<?php

namespace Tests\Feature\Remitos;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Contabilidad\ContabilidadTestCase;

/**
 * Remitos y entregas (a3a) - contabilidad (con la extension `contabilidad` del bloque b1):
 * la muestra y el costo de ventas de una venta por remitos.
 *
 * Cubre CA18 (una muestra asienta "Muestras sin cargo" contra Mercaderias por unidades x costo
 * unitario; anular la deshace; procesar dos veces no duplica; un remito de entrega no asienta
 * nada propio) y CA19 (en una venta por remitos el costo de ventas sigue a lo remitido: la venta
 * asienta Deudores contra Ventas, y cada remito agrega su costo).
 *
 * Extiende `ContabilidadTestCase` (fecha fija 2030-06-01, activacion del plan, foto de saldos) y
 * usa los escenarios de `RemitosEscenarios`. El modulo de contabilidad es el que asienta: aca
 * se mide por diferencia contra la foto que saca `activar_contabilidad()`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Contabilidad_muestra_y_costo_por_remito_Test extends ContabilidadTestCase
{
    use RemitosEscenarios;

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
     * Activa la contabilidad y arma un articulo A de costo 60 con 50 en el deposito D1.
     *
     * @return array  ['d1', 'a', 'cliente']
     */
    protected function escenario_contable()
    {
        $this->activar_contabilidad();

        $d1 = $this->sucursal();

        return [
            'd1'      => $d1,
            'a'       => $this->remitos_articulo('zz Remito contable A', 60, [$d1->id => 50]),
            'cliente' => $this->remitos_cliente('Heladería Sur'),
        ];
    }

    /**
     * CA18: una muestra de 3 A (costo 60) asienta Muestras sin cargo D 180 / Mercaderias H 180; la
     * cuenta existe una sola vez con su rol; procesar de nuevo no duplica; anular la muestra y
     * procesar deja el saldo de Muestras en 0.
     *
     * @group remitos
     * @test
     */
    public function test_muestra_asienta_muestras_sin_cargo()
    {
        $e = $this->escenario_contable();

        $muestra = $this->muestra_ok([[$e['a'], 3]], ['client_id' => $e['cliente']->id, 'address_id' => $e['d1']->id]);

        $this->procesar();

        $asientos = $this->activos_de('delivery_notes', $muestra['id']);

        $this->assertCount(1, $asientos, 'La muestra tiene un unico asiento activo.');

        $this->assert_lineas($asientos[0]->id, [
            '5.2.02'    => [180, 0],
            '1.1.06.01' => [0, 180],
        ], 'Asiento de la muestra');

        $this->assert_balancea($asientos[0]->id);

        $this->assertStringContainsString('Remito de muestra N° '.$muestra['num'], (string) $asientos[0]->description);

        $this->assertEqualsWithDelta(180, $this->delta_por_nombre('Muestras sin cargo'), self::DELTA, 'Muestras sin cargo (debe).');
        $this->assertEqualsWithDelta(-180, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias (haber).');

        /* La cuenta nace una sola vez y tiene su rol. */
        $this->assertEquals(
            1,
            DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', 'Muestras sin cargo')->count(),
            'La cuenta Muestras sin cargo existe una sola vez.'
        );

        $cuenta_id = $this->cuenta_id_por_nombre('Muestras sin cargo');

        $this->assertEquals(
            1,
            DB::table('accounting_account_roles')->where('user_id', $this->usuario()->id)->where('role', 'samples')->where('accounting_account_id', $cuenta_id)->count(),
            'La cuenta Muestras sin cargo tiene el rol samples.'
        );

        /* Procesar de nuevo no duplica. */
        $cantidad = $this->asientos_de('delivery_notes', $muestra['id'])->count();

        $this->procesar();

        $this->assertCount($cantidad, $this->asientos_de('delivery_notes', $muestra['id']), 'Procesar dos veces deja los mismos asientos.');

        /* Anular: contraasiento y saldo en 0. */
        $this->anular_remito($muestra['id'])->assertStatus(200);

        $this->procesar();

        $this->assertCount(0, $this->activos_de('delivery_notes', $muestra['id']), 'Anulada, no queda asiento activo.');
        $this->assertGreaterThan($cantidad, $this->asientos_de('delivery_notes', $muestra['id'])->count(), 'La anulacion deja el contraasiento.');

        $this->assertEqualsWithDelta(0, $this->delta_por_nombre('Muestras sin cargo'), self::DELTA, 'Saldo de Muestras sin cargo.');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.06.01'), self::DELTA, 'Saldo de Mercaderias.');
    }

    /**
     * CA18: un remito de entrega no es un documento contable propio: cero asientos del origen
     * `delivery_notes`.
     *
     * @group remitos
     * @test
     */
    public function test_remito_de_entrega_no_asienta_por_si_mismo()
    {
        $e = $this->escenario_contable();

        $venta = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);

        $remito = $this->remito_ok($venta, [[$e['a'], 6]]);

        $this->procesar();

        $this->assertNotNull($this->remito_en_base($remito['id']), 'Precondicion: el remito existe.');

        $this->assertEquals(
            0,
            DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', 'delivery_notes')->count(),
            'Un remito de entrega no genera asientos con source_type delivery_notes.'
        );
    }

    /**
     * CA19: venta por remitos de A 12 x $100 (costo 60) a cuenta corriente. La venta asienta Deudores
     * 1.200 / Ventas 1.200 y costo 0; un remito de 6 le agrega 360 de costo contra Mercaderias (version
     * nueva del asiento de la venta); anularlo vuelve el costo a 0.
     *
     * @group remitos
     * @test
     */
    public function test_costo_de_ventas_por_lo_remitido()
    {
        $e = $this->escenario_contable();

        $venta = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);

        $this->procesar();

        $this->assertCount(1, $this->activos_de('sales', $venta->id), 'Precondicion: la venta tiene su asiento.');

        $this->assertEqualsWithDelta(1200, $this->delta('1.1.03'), self::DELTA, 'Deudores por ventas.');
        $this->assertEqualsWithDelta(-1200, $this->delta('4.1'), self::DELTA, 'Ventas.');
        $this->assertEqualsWithDelta(0, $this->delta('5.1'), self::DELTA, 'Costo de ventas: nada se entrego todavia.');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias: nada salio todavia.');

        /* Remito de 6: el costo de 6 x 60 entra en el asiento de la venta. */
        $remito = $this->remito_ok($venta, [[$e['a'], 6]]);

        $this->procesar();

        $this->assertEqualsWithDelta(360, $this->delta('5.1'), self::DELTA, 'Costo de ventas por lo remitido.');
        $this->assertEqualsWithDelta(-360, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias.');
        $this->assertEqualsWithDelta(1200, $this->delta('1.1.03'), self::DELTA, 'Deudores no cambia.');
        $this->assertEqualsWithDelta(-1200, $this->delta('4.1'), self::DELTA, 'Ventas no cambia.');

        $activos = $this->activos_de('sales', $venta->id);

        $this->assertCount(1, $activos, 'Un unico asiento activo de la venta (version nueva).');
        $this->assertEquals(2, (int) $activos[0]->version, 'El asiento de la venta pasa a la version 2.');

        $this->assert_lineas($activos[0]->id, [
            '1.1.03'    => [1200, 0],
            '4.1'       => [0, 1200],
            '5.1'       => [360, 0],
            '1.1.06.01' => [0, 360],
        ], 'Asiento de la venta con el costo del remito');

        /* Anular el remito: el costo vuelve a 0. */
        $this->anular_remito($remito['id'])->assertStatus(200);

        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('5.1'), self::DELTA, 'Anulado el remito, el costo vuelve a 0.');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias vuelve a 0.');
        $this->assertCount(1, $this->activos_de('sales', $venta->id), 'Sigue un unico asiento activo.');
    }

    /**
     * CA19 (control): una venta comun de 12 asienta su costo de 720 al venderse, como siempre.
     *
     * @group remitos
     * @test
     */
    public function test_una_venta_comun_sigue_con_su_costo()
    {
        $e = $this->escenario_contable();

        $venta = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['a'], 12, 100]]);

        $this->procesar();

        $this->assertCount(1, $this->activos_de('sales', $venta->id), 'La venta comun tiene su asiento.');
        $this->assertEqualsWithDelta(720, $this->delta('5.1'), self::DELTA, 'Costo de ventas de una venta comun: 12 x 60.');
        $this->assertEqualsWithDelta(-720, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias.');
    }
}
