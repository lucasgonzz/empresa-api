<?php

namespace Tests\Feature\CuentasPorUnidad;

use Illuminate\Support\Facades\DB;

/**
 * Cuentas por unidad (c3) - un cobro de una unidad salda SOLO las deudas de esa unidad (plan §6: CA2 a CA6).
 *
 * Escenario base: V-B de 500 en Local (01/11, la mas vieja) y V-A de 1.000 en Fabrica (02/11). Con FIFO un cobro sin unidad
 * saldaria primero V-B; con unidad Fabrica tiene que ir a V-A aunque sea mas nueva.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Imputacion_por_unidad_Test extends CuentasPorUnidadTestCase
{
    /**
     * CA2: cobro de 300 en efectivo en Caja Fabrica con unidad Fabrica -> el movimiento queda con la unidad, saldos Fabrica 700,
     * Local 500, consolidado 1.200; V-A pagandose 300, V-B sin pagar; `pagado_por` con una fila (V-A, 300).
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_pago_en_fabrica_700_500()
    {
        $this->armar_escenario();

        $pago = $this->cobrar_ok($this->e['cuenta'], 300, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $this->e['unidad_fabrica']]);

        $this->assertSame($this->e['unidad_fabrica'], (int) DB::table('current_acounts')->where('id', $pago->id)->value('business_unit_id'), 'El cobro graba su unidad.');

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 700, 'Local' => 500, 'sin_unidad' => 0, 'consolidado' => 1200], 'CA2');

        $debito_a = $this->debito_de($this->e['venta_a']);
        $debito_b = $this->debito_de($this->e['venta_b']);

        $this->assert_imputacion($debito_a, 'pagandose', 300, 'CA2 V-A');
        $this->assert_imputacion($debito_b, 'sin_pagar', 0, 'CA2 V-B');
        $this->assertEquals([[(int) $debito_a->id, 300.0]], $this->imputaciones_de($pago->id), 'pagado_por: una sola fila (V-A, 300).');
    }

    /**
     * CA3 (control, como hoy): el mismo cobro SIN unidad se imputa FIFO: V-B (la mas vieja) queda pagandose 300 y V-A sin tocar;
     * los saldos por unidad pasan a Fabrica 1.000, Local 500, sin unidad -300, consolidado 1.200.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_pago_sin_unidad_fifo_como_hoy()
    {
        $this->armar_escenario();

        $pago = $this->cobrar_ok($this->e['cuenta'], 300, $this->e['caja_fabrica'], self::FECHA_COBRO);

        $debito_a = $this->debito_de($this->e['venta_a']);
        $debito_b = $this->debito_de($this->e['venta_b']);

        $this->assert_imputacion($debito_b, 'pagandose', 300, 'CA3 V-B');
        $this->assert_imputacion($debito_a, 'sin_pagar', 0, 'CA3 V-A');
        $this->assertEquals([[(int) $debito_b->id, 300.0]], $this->imputaciones_de($pago->id));

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 1000, 'Local' => 500, 'sin_unidad' => -300, 'consolidado' => 1200], 'CA3');
    }

    /**
     * CA4: cobro de 1.200 en Fabrica -> V-A pagado, V-B sin pagar (nada imputado); saldos Fabrica -200, Local 500, consolidado
     * 300. Despues una venta V-C de 150 en Deposito Fabrica (04/11) queda pagada por el mismo cobro (el sobrante quedo a favor
     * de Fabrica): Fabrica -50, Local 500, consolidado 450.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_sobrante_queda_en_la_unidad()
    {
        $this->armar_escenario();

        $pago = $this->cobrar_ok($this->e['cuenta'], 1200, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $this->e['unidad_fabrica']]);

        $debito_a = $this->debito_de($this->e['venta_a']);
        $debito_b = $this->debito_de($this->e['venta_b']);

        $this->assert_imputacion($debito_a, 'pagado', 1000, 'CA4 V-A');
        $this->assert_imputacion($debito_b, 'sin_pagar', 0, 'CA4 V-B');

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => -200, 'Local' => 500, 'sin_unidad' => 0, 'consolidado' => 300], 'CA4 cobro');

        $venta_c = $this->vender($this->e['cliente'], $this->e['sucursal_fabrica'], 150, '2026-11-04');
        $debito_c = $this->debito_de($venta_c);

        $this->assert_imputacion($debito_c, 'pagado', 150, 'CA4 V-C la salda el mismo cobro');
        $this->assert_imputacion($debito_b, 'sin_pagar', 0, 'CA4 V-B sigue sin tocar');

        $imputaciones = $this->imputaciones_de($pago->id);
        $debes = [];
        foreach ($imputaciones as $fila) {
            $debes[$fila[0]] = $fila[1];
        }

        $this->assertEqualsWithDelta(1000, $debes[(int) $debito_a->id], self::CENTAVO, 'El cobro pago V-A por 1.000.');
        $this->assertArrayHasKey((int) $debito_c->id, $debes, 'El cobro tambien pago V-C.');
        $this->assertEqualsWithDelta(150, $debes[(int) $debito_c->id], self::CENTAVO);
        $this->assertArrayNotHasKey((int) $debito_b->id, $debes, 'El cobro de Fabrica nunca toca la deuda de Local.');

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => -50, 'Local' => 500, 'sin_unidad' => 0, 'consolidado' => 450], 'CA4 con V-C');
    }

    /**
     * CA5: "Chequear saldos" (re-imputacion completa de la cuenta) respeta la unidad: sobre CA2, `GET api/check-saldos/{cuenta}`
     * deja la misma imputacion (V-A 300, V-B 0) y los mismos saldos.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_chequear_saldos_respeta_la_unidad()
    {
        $this->armar_escenario();

        $pago = $this->cobrar_ok($this->e['cuenta'], 300, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $this->e['unidad_fabrica']]);

        $this->getJson('api/check-saldos/'.$this->e['cuenta']->id)->assertStatus(200);

        $debito_a = $this->debito_de($this->e['venta_a']);
        $debito_b = $this->debito_de($this->e['venta_b']);

        $this->assert_imputacion($debito_a, 'pagandose', 300, 'CA5 V-A');
        $this->assert_imputacion($debito_b, 'sin_pagar', 0, 'CA5 V-B');
        $this->assertEquals([[(int) $debito_a->id, 300.0]], $this->imputaciones_de($pago->id), 'CA5: misma imputacion que CA2.');

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 700, 'Local' => 500, 'sin_unidad' => 0, 'consolidado' => 1200], 'CA5');
    }

    /**
     * CA6: un cobro de Fabrica dirigido a un movimiento de Local (`to_pay`, o `to_pay_ids` con uno de cada unidad) responde 422
     * con el texto exacto y NO escribe nada (misma cantidad de movimientos de cuenta, de caja e imputaciones antes y despues).
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_pago_dirigido_a_otra_unidad_422()
    {
        $this->armar_escenario();

        $debito_a = $this->debito_de($this->e['venta_a']);
        $debito_b = $this->debito_de($this->e['venta_b']);

        $mensaje = 'El movimiento elegido es de la unidad «Local» y el pago es de «Fábrica». Elegí la misma unidad.';

        $antes = $this->foto_de_escrituras();

        $con_to_pay = $this->cobrar($this->e['cuenta'], 300, $this->e['caja_fabrica'], self::FECHA_COBRO, [
            'business_unit_id' => $this->e['unidad_fabrica'],
            'to_pay'           => ['id' => $debito_b->id],
        ]);

        $con_to_pay->assertStatus(422);
        $this->assertSame($mensaje, $con_to_pay->json('message'));
        $this->assertSame($antes, $this->foto_de_escrituras(), 'El 422 con to_pay no escribe nada.');

        $con_lista = $this->cobrar($this->e['cuenta'], 300, $this->e['caja_fabrica'], self::FECHA_COBRO, [
            'business_unit_id' => $this->e['unidad_fabrica'],
            'to_pay'           => ['id' => $debito_a->id],
            'to_pay_ids'       => [$debito_a->id, $debito_b->id],
        ]);

        $con_lista->assertStatus(422);
        $this->assertSame($mensaje, $con_lista->json('message'));
        $this->assertSame($antes, $this->foto_de_escrituras(), 'El 422 con to_pay_ids no escribe nada.');

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 1000, 'Local' => 500, 'sin_unidad' => 0, 'consolidado' => 1500], 'CA6: la cuenta queda como estaba');
    }
}
