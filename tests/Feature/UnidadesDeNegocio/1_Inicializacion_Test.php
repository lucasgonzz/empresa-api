<?php

namespace Tests\Feature\UnidadesDeNegocio;

use Illuminate\Support\Facades\DB;

/**
 * Unidades de negocio (c1), CA1 - la primera lectura de un dueño sin unidades crea "Principal" con TODAS sus
 * sucursales, cajas y puntos de venta; es idempotente y no toca lo de otro dueño.
 *
 * @group unidades-de-negocio
 */
class Inicializacion_Test extends UnidadesDeNegocioTestCase
{
    /**
     * CA1: dueño con extension, 2 sucursales, 3+ cajas y 2 puntos de venta, ninguna unidad. `GET api/business-units`
     * devuelve 200 con una unidad "Principal" que tiene todo lo del dueño, y `sin_unidad` vacio.
     *
     * @test
     */
    public function test_crea_principal_con_todo()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $this->crear_sucursal('Local Centro');
        $this->crear_caja_con_saldo('Caja Local', 0);
        $this->crear_punto_de_venta(3);

        $this->assertSame(0, DB::table('business_units')->where('user_id', $this->usuario()->id)->count(), 'Precondicion: el dueño no tiene unidades.');

        $respuesta = $this->getJson('api/business-units');

        $respuesta->assertStatus(200);

        $modelos = $respuesta->json('models');

        $this->assertCount(1, $modelos, 'Se crea una sola unidad.');
        $this->assertSame('Principal', $modelos[0]['name']);

        $esperado = [
            'address_ids'          => $this->ids_del_duenio('addresses'),
            'caja_ids'             => $this->ids_del_duenio('cajas'),
            'afip_information_ids' => $this->ids_del_duenio('afip_information'),
        ];

        $this->assertGreaterThanOrEqual(2, count($esperado['address_ids']), 'Precondicion: el dueño tiene al menos 2 sucursales.');
        $this->assertGreaterThanOrEqual(2, count($esperado['afip_information_ids']), 'Precondicion: el dueño tiene al menos 2 puntos de venta.');

        foreach ($esperado as $clave => $ids) {
            $this->assertSame($ids, $this->ordenados($modelos[0][$clave]), 'Principal trae todo: '.$clave);
            $this->assertSame([], $this->ordenados($respuesta->json('sin_unidad.'.$clave)), 'No queda nada sin unidad: '.$clave);
        }

        $principal = (int) $modelos[0]['id'];

        foreach (['addresses', 'cajas', 'afip_information'] as $tabla) {

            foreach ($this->ids_del_duenio($tabla) as $id) {
                $this->assertSame($principal, $this->unidad_de($tabla, $id), $tabla.' #'.$id.' queda en Principal.');
            }
        }
    }

    /**
     * CA1: un segundo GET sigue mostrando una sola unidad (no duplica "Principal").
     *
     * @test
     */
    public function test_idempotente()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $primero = $this->getJson('api/business-units');
        $primero->assertStatus(200);

        $segundo = $this->getJson('api/business-units');
        $segundo->assertStatus(200);

        $this->assertCount(1, $segundo->json('models'), 'El segundo GET no crea otra unidad.');
        $this->assertSame($primero->json('models.0.id'), $segundo->json('models.0.id'), 'Es la misma unidad.');
        $this->assertSame(1, DB::table('business_units')->where('user_id', $this->usuario()->id)->count(), 'Una sola fila en la base.');

        /* El tablero tambien asegura la unidad inicial, sin duplicarla. */
        $this->pedir_tablero()->assertStatus(200);

        $this->assertSame(1, DB::table('business_units')->where('user_id', $this->usuario()->id)->count(), 'El tablero no duplica Principal.');
    }

    /**
     * CA1: las sucursales, cajas y puntos de venta de otro dueño siguen con `business_unit_id` en null.
     *
     * @test
     */
    public function test_no_toca_otro_duenio()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $otro = $this->otro_duenio();
        $sucursal = $this->crear_sucursal('Sucursal ajena', $otro->id);
        $caja = $this->crear_caja_con_saldo('Caja ajena', 10, null, $otro->id);
        $pv = $this->crear_punto_de_venta(9, $otro->id);

        $this->getJson('api/business-units')->assertStatus(200);

        $this->assertNull($this->unidad_de('addresses', $sucursal->id), 'La sucursal ajena no se asigna.');
        $this->assertNull($this->unidad_de('cajas', $caja->id), 'La caja ajena no se asigna.');
        $this->assertNull($this->unidad_de('afip_information', $pv->id), 'El punto de venta ajeno no se asigna.');
        $this->assertSame(0, DB::table('business_units')->where('user_id', $otro->id)->count(), 'El otro dueño no recibe unidades.');
    }
}
