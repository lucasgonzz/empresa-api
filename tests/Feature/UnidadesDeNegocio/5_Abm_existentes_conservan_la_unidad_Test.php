<?php

namespace Tests\Feature\UnidadesDeNegocio;

use Illuminate\Support\Facades\DB;

/**
 * Unidades de negocio (c1), CA12 - los ABM existentes de sucursales, cajas y puntos de venta asignan campo por campo: editar
 * una sucursal, una caja o un punto de venta NO pierde la unidad a la que pertenece.
 *
 * @group unidades-de-negocio
 */
class Abm_existentes_conservan_la_unidad_Test extends UnidadesDeNegocioTestCase
{
    /**
     * CA12: con Local Centro, Caja Local y PV 3 en "Local", `PUT api/address/{id}` (cambia la calle), `PUT api/caja/{id}`
     * (cambia el nombre) y `PUT api/afip-information/{id}` (cambia la razon social) dan 200 y las tres filas siguen con
     * el id de "Local".
     *
     * @test
     */
    public function test_address_caja_y_pv_conservan()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $sucursal = $this->crear_sucursal('Local Centro');
        $caja = $this->crear_caja_con_saldo('Caja Local', 0);
        $pv = $this->crear_punto_de_venta(3);

        $local = $this->crear_unidad('Local', [$sucursal->id], [$caja->id], [$pv->id]);
        $id_local = (int) $local['id'];

        $this->assertSame($id_local, $this->unidad_de('addresses', $sucursal->id), 'Precondicion: la sucursal esta en Local.');
        $this->assertSame($id_local, $this->unidad_de('cajas', $caja->id), 'Precondicion: la caja esta en Local.');
        $this->assertSame($id_local, $this->unidad_de('afip_information', $pv->id), 'Precondicion: el punto de venta esta en Local.');

        $this->putJson('api/address/'.$sucursal->id, [
            'street'        => 'Calle nueva',
            'street_number' => '123',
            'city'          => 'Rosario',
            'province'      => 'Santa Fe',
        ])->assertStatus(200);

        $this->putJson('api/caja/'.$caja->id, [
            'name'      => 'Caja Local renombrada',
            'current_acount_payment_methods' => [],
            'users'     => [],
            'moneda_id' => null,
        ])->assertStatus(200);

        $this->putJson('api/afip-information/'.$pv->id, [
            'razon_social' => 'Razon social nueva',
            'punto_venta'  => 3,
            'afip_ticket_production' => 0,
            'description'  => 'PV 3',
        ])->assertStatus(200);

        $this->assertSame('Calle nueva', DB::table('addresses')->where('id', $sucursal->id)->value('street'), 'El PUT de la sucursal cambio la calle.');
        $this->assertSame('Caja Local renombrada', DB::table('cajas')->where('id', $caja->id)->value('name'), 'El PUT de la caja cambio el nombre.');
        $this->assertSame('Razon social nueva', DB::table('afip_information')->where('id', $pv->id)->value('razon_social'), 'El PUT del punto de venta cambio la razon social.');

        $this->assertSame($id_local, $this->unidad_de('addresses', $sucursal->id), 'Editar la sucursal conserva su unidad.');
        $this->assertSame($id_local, $this->unidad_de('cajas', $caja->id), 'Editar la caja conserva su unidad.');
        $this->assertSame($id_local, $this->unidad_de('afip_information', $pv->id), 'Editar el punto de venta conserva su unidad.');
    }
}
