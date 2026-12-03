<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - plan de cuentas editable, roles ("a que cuenta va cada operacion") y subcuentas
 * automaticas por caja (CA19).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Plan_de_cuentas_roles_y_subcuentas_Test extends ContabilidadTestCase
{
    /**
     * Payload de alta de una cuenta bajo un padre.
     *
     * @param string $codigo
     * @param string $nombre
     * @param string $tipo
     * @param string $codigo_del_padre
     * @return array
     */
    protected function payload_de_cuenta($codigo, $nombre, $tipo, $codigo_del_padre)
    {
        return [
            'code'        => $codigo,
            'name'        => $nombre,
            'type'        => $tipo,
            'parent_id'   => $this->cuenta_id($codigo_del_padre),
            'is_postable' => 1,
            'is_active'   => 1,
        ];
    }

    /**
     * CA19: alta de "1.1.07 Anticipos" (201), edicion del nombre (200), borrado de una cuenta sin
     * movimientos (200) y borrado de una cuenta con movimientos o de sistema (422).
     *
     * @group contabilidad
     * @test
     */
    public function test_abm_de_cuentas()
    {
        $this->activar_contabilidad();

        /* Alta. */
        $alta = $this->postJson('api/contabilidad/cuentas', $this->payload_de_cuenta('1.1.07', 'Anticipos', 'asset', '1.1'));

        $alta->assertStatus(201);

        $id = (int) $alta->json('model.id');

        $fila = DB::table('accounting_accounts')->where('id', $id)->first();

        $this->assertNotNull($fila, 'El alta guarda la cuenta.');
        $this->assertEquals($this->usuario()->id, (int) $fila->user_id);
        $this->assertEquals('1.1.07', $fila->code);
        $this->assertEquals('Anticipos', $fila->name);
        $this->assertEquals(0, (int) $fila->is_system, 'Una cuenta creada a mano no es de sistema.');

        /* Edicion del nombre. */
        $edicion = $this->putJson('api/contabilidad/cuentas/'.$id, array_merge($this->payload_de_cuenta('1.1.07', 'Anticipos a proveedores', 'asset', '1.1'), ['id' => $id]));

        $edicion->assertStatus(200);

        $this->assertEquals('Anticipos a proveedores', DB::table('accounting_accounts')->where('id', $id)->value('name'));

        /* Una cuenta sin movimientos se puede borrar. */
        $otra = $this->postJson('api/contabilidad/cuentas', $this->payload_de_cuenta('1.1.08', 'Cuenta sin uso', 'asset', '1.1'));

        $otra->assertStatus(201);

        $this->deleteJson('api/contabilidad/cuentas/'.$otra->json('model.id'))->assertStatus(200);

        $this->assertEquals(0, DB::table('accounting_accounts')->where('id', $otra->json('model.id'))->count(), 'La cuenta sin movimientos se borra.');

        /* Con movimientos: 422 y no se borra. */
        $this->alta_manual('2030-06-05', 'Usa la cuenta', [['1.1.07', 100, 0], ['3.1', 0, 100]])->assertStatus(201);

        $borrado = $this->deleteJson('api/contabilidad/cuentas/'.$id);

        $borrado->assertStatus(422);
        $this->assertEquals('La cuenta tiene movimientos: desactivala en lugar de borrarla', $borrado->json('message'));
        $this->assertEquals(1, DB::table('accounting_accounts')->where('id', $id)->count(), 'La cuenta con movimientos sigue existiendo.');

        /* Una cuenta de sistema (la que algun rol necesita) tampoco se borra. */
        $this->deleteJson('api/contabilidad/cuentas/'.$this->cuenta_id('4.1'))->assertStatus(422);
        $this->assertEquals(1, DB::table('accounting_accounts')->where('id', $this->cuenta_id('4.1'))->count());
    }

    /**
     * CA19: cambiar el rol `sales` a una cuenta nueva "4.1.01 Ventas mayoristas": la venta siguiente va
     * a la nueva y las anteriores siguen en "4.1 Ventas", sin contraasientos (el hash va por rol, no por
     * cuenta).
     *
     * @group contabilidad
     * @test
     */
    public function test_cambiar_rol_afecta_solo_lo_nuevo()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo cambio de rol', 600);

        $primera = $this->venta_a_cuenta_corriente($articulo, 1, 1000);

        $this->procesar();

        $this->assertEqualsWithDelta(-1000, $this->delta('4.1'), self::DELTA, 'Precondicion: la primera venta va a 4.1.');

        /* La cuenta nueva y el cambio del rol. */
        $nueva = $this->postJson('api/contabilidad/cuentas', $this->payload_de_cuenta('4.1.01', 'Ventas mayoristas', 'income', '4.1'));

        $nueva->assertStatus(201);

        $roles = $this->getJson('api/contabilidad/roles')->assertStatus(200)->json('models');

        $rol_ventas = null;

        foreach ($roles as $rol) {

            if ($rol['role'] === 'sales' && empty($rol['reference_type'])) {
                $rol_ventas = $rol;
            }
        }

        $this->assertNotNull($rol_ventas, 'El plan tiene el rol sales.');

        $this->putJson('api/contabilidad/roles/'.$rol_ventas['id'], ['accounting_account_id' => $nueva->json('model.id')])->assertStatus(200);

        /* La venta siguiente va a la cuenta nueva. */
        $segunda = $this->venta_a_cuenta_corriente($articulo, 1, 2000);

        $this->procesar();

        $this->conciliar('2030-06-01');

        $this->assertEqualsWithDelta(-1000, $this->delta('4.1'), self::DELTA, 'Las ventas anteriores siguen en 4.1.');
        $this->assertEqualsWithDelta(-2000, $this->delta('4.1.01'), self::DELTA, 'La venta nueva va a 4.1.01.');

        $this->assertCount(1, $this->asientos_de('sales', $primera->id), 'La venta anterior no se re-asienta: sin contraasientos.');
        $this->assertCount(1, $this->asientos_de('sales', $segunda->id));

        $this->assertEquals(
            0,
            DB::table('journal_entries')->where('user_id', $this->usuario()->id)->whereIn('status', ['reversed', 'reversal'])->count(),
            'Cambiar un rol no genera contraasientos.'
        );
    }

    /**
     * CA19: la primera venta con la caja "Banco Galicia" crea la subcuenta "1.1.01.0N Banco Galicia" una
     * sola vez, con su rol por caja; las ventas siguientes la reutilizan.
     *
     * @group contabilidad
     * @test
     */
    public function test_subcuenta_automatica_por_caja()
    {
        $this->activar_contabilidad();

        $galicia = $this->crear_caja_abierta('Banco Galicia');

        $articulo = $this->articulo_con_costo('zz Articulo subcuenta de caja', 600);

        $this->assertEquals(0, DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', 'Banco Galicia')->count(), 'Precondicion: todavia no hay subcuenta.');

        $this->venta_de_contado($articulo, 1, 1000, $galicia, 'Transferencia');
        $this->venta_de_contado($articulo, 1, 1500, $galicia, 'Transferencia');

        $this->procesar();

        $cuentas = DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', 'Banco Galicia')->get();

        $this->assertCount(1, $cuentas, 'La subcuenta se crea una sola vez.');
        $this->assertStringStartsWith('1.1.01.', $cuentas[0]->code);
        $this->assertEquals($this->cuenta_id('1.1.01'), (int) $cuentas[0]->parent_id, 'Cuelga de Caja y bancos.');

        $rol = DB::table('accounting_account_roles')
            ->where('user_id', $this->usuario()->id)
            ->where('role', 'cash')
            ->where('reference_type', 'caja')
            ->where('reference_id', $galicia->id)
            ->first();

        $this->assertNotNull($rol, 'La subcuenta tiene su rol por caja.');
        $this->assertEquals($cuentas[0]->id, (int) $rol->accounting_account_id);

        $this->assertEqualsWithDelta(2500, $this->delta_por_nombre('Banco Galicia'), self::DELTA, 'Las dos ventas entran en la misma subcuenta.');
    }
}
