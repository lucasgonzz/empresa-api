<?php

namespace Tests\Feature\CuentasPorUnidad;

use Illuminate\Support\Facades\DB;

/**
 * Cuentas por unidad (c3) - el saldo de una cuenta corriente repartido por unidad de negocio (plan §6: CA1, CA9, CA10, CA11).
 *
 * El saldo por unidad es una LECTURA derivada de los mismos movimientos: la cadena de saldos no se parte y el consolidado es
 * siempre `credit_accounts.saldo`. La unidad de una venta o de una compra es la de su sucursal; lo que no tiene unidad cae en
 * "Sin unidad".
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Saldo_por_unidad_Test extends CuentasPorUnidadTestCase
{
    /**
     * CA1 (ejemplo del maestro): venta de 1.000 en Fabrica y de 500 en Local -> Fabrica 1.000, Local 500, sin unidad 0 y
     * consolidado 1.500 = credit_accounts.saldo = saldo del ultimo movimiento. Las ventas NO graban la unidad (se deduce de su
     * sucursal).
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_ejemplo_del_maestro_1000_500_1500()
    {
        $this->armar_escenario();

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 1000, 'Local' => 500, 'sin_unidad' => 0, 'consolidado' => 1500], 'CA1');

        $debito_a = $this->debito_de($this->e['venta_a']);
        $debito_b = $this->debito_de($this->e['venta_b']);

        $this->assertNull(DB::table('current_acounts')->where('id', $debito_a->id)->value('business_unit_id'), 'La venta no graba la unidad: se deduce de su sucursal.');
        $this->assertNull(DB::table('current_acounts')->where('id', $debito_b->id)->value('business_unit_id'));

        $cuerpo = $this->pedir_saldos($this->e['cuenta']->id)->json();

        $this->assertSame((int) $this->e['cuenta']->id, (int) $cuerpo['credit_account_id']);
        $this->assertSame(1, (int) $cuerpo['moneda_id']);

        $ids = [];
        foreach ($cuerpo['unidades'] as $unidad) {
            $ids[$unidad['name']] = (int) $unidad['id'];
        }

        $this->assertSame($this->e['unidad_fabrica'], $ids['Fábrica']);
        $this->assertSame($this->e['unidad_local'], $ids['Local']);
    }

    /**
     * CA1 (todas las unidades del dueño): una unidad sin movimientos de esa cuenta viene igual, con saldo 0.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_una_unidad_sin_movimientos_viene_con_saldo_cero()
    {
        $this->armar_escenario();

        $tercera = $this->crear_sucursal('Sucursal norte');
        $this->crear_unidad('Norte', [$tercera->id]);

        $cuerpo = $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 1000, 'Local' => 500, 'Norte' => 0, 'sin_unidad' => 0, 'consolidado' => 1500], 'CA1 unidad sin movimientos');

        $this->assertCount(3, $cuerpo['unidades'], 'Vienen las tres unidades del dueño.');
    }

    /**
     * CA9 (la sucursal manda, decision de c1): sobre el cobro de 300 en Fabrica, se pasa "Local Centro" a Fabrica -> Fabrica 1.200
     * (la venta sigue a su sucursal; el pago queda en Fabrica), Local 0, consolidado 1.200.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_la_venta_sigue_a_su_sucursal()
    {
        $this->armar_escenario();

        $this->cobrar_ok($this->e['cuenta'], 300, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $this->e['unidad_fabrica']]);

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 700, 'Local' => 500, 'sin_unidad' => 0, 'consolidado' => 1200], 'Precondicion: CA2');

        $this->putJson('api/business-units/'.$this->e['unidad_fabrica'], $this->cuerpo_de_unidad(
            'Fábrica',
            [$this->e['sucursal_fabrica']->id, $this->e['sucursal_local']->id],
            [$this->e['caja_fabrica']->id]
        ))->assertStatus(200);

        $this->assertSame($this->e['unidad_fabrica'], $this->unidad_de('addresses', $this->e['sucursal_local']->id), 'Precondicion: Local Centro paso a Fabrica.');

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 1200, 'Local' => 0, 'sin_unidad' => 0, 'consolidado' => 1200], 'CA9');
    }

    /**
     * CA10 (proveedores): compra a cuenta corriente de 800 con sucursal Deposito Fabrica -> saldo de la cuenta del proveedor:
     * Fabrica 800, consolidado 800; pago de 300 al proveedor en Fabrica -> Fabrica 500.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_proveedor_por_unidad()
    {
        $this->armar_escenario();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor por unidad');
        $cuenta = $this->cuenta_corriente_de('provider', $proveedor->id);

        $this->en_fecha('2026-11-02');
        $this->sembrar_compra_a_cuenta($proveedor, $this->e['sucursal_fabrica'], 800, '2026-11-02');

        $this->assert_saldos($cuenta->id, ['Fábrica' => 800, 'Local' => 0, 'sin_unidad' => 0, 'consolidado' => 800], 'CA10 compra');

        $this->cobrar_ok($cuenta, 300, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $this->e['unidad_fabrica']]);

        $this->assert_saldos($cuenta->id, ['Fábrica' => 500, 'Local' => 0, 'sin_unidad' => 0, 'consolidado' => 500], 'CA10 pago');
    }

    /**
     * CA11: la cuenta corriente de OTRO dueño responde 404 y no se filtra nada.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_cuenta_ajena_404()
    {
        $this->armar_escenario();

        $otro = $this->otro_duenio();
        list($cliente_ajeno, $cuenta_ajena) = $this->cliente_con_cuenta($otro->id, 'Cliente ajeno');

        $respuesta = $this->pedir_saldos($cuenta_ajena->id);

        $respuesta->assertStatus(404);
        $this->assertSame(self::MSG_CUENTA_INEXISTENTE, $respuesta->json('message'));

        $this->pedir_saldos(99999999)->assertStatus(404);
    }

    /**
     * CA11: sin la extension `multiempresa` el saldo por unidad y las opciones responden 403.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_sin_extension_403()
    {
        $this->armar_escenario();

        $this->quitar_extension_multiempresa();

        $this->pedir_saldos($this->e['cuenta']->id)->assertStatus(403);
        $this->getJson('api/business-units/opciones')->assertStatus(403);
    }

    /**
     * CA11: `opciones` responde 200 a un empleado SIN el permiso `unidades_negocio.index` (lo usan los formularios de cobro de
     * cualquier empleado) y trae solo las unidades del dueño, no las de otro.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_opciones_sin_permiso()
    {
        $this->armar_escenario();

        $otro = $this->otro_duenio();
        $this->unidad_de_otro_duenio($otro->id, 'Unidad ajena');

        $empleado = $this->crear_empleado([]);

        $this->assertEmpty($empleado->permissions->pluck('slug')->all(), 'Precondicion: el empleado no tiene permisos.');

        $this->actuar_como($empleado);

        $respuesta = $this->getJson('api/business-units/opciones');

        $respuesta->assertStatus(200);

        $nombres = [];
        foreach ($respuesta->json() as $opcion) {
            $this->assertArrayHasKey('id', $opcion);
            $this->assertArrayHasKey('name', $opcion);
            $this->assertArrayHasKey('color', $opcion);
            $nombres[] = $opcion['name'];
        }

        sort($nombres);

        $this->assertSame(['Fábrica', 'Local'], $nombres, 'Solo las unidades del dueño.');
    }
}
