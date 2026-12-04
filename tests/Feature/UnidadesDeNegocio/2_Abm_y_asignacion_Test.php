<?php

namespace Tests\Feature\UnidadesDeNegocio;

use Illuminate\Support\Facades\DB;

/**
 * Unidades de negocio (c1), CA2 a CA4 - alta y reasignacion, validaciones con sus textos exactos, recursos ajenos que no
 * escriben nada, quitar un recurso de una unidad, borrar una unidad y la regla de que siempre queda una.
 *
 * @group unidades-de-negocio
 */
class Abm_y_asignacion_Test extends UnidadesDeNegocioTestCase
{
    /**
     * Arma el dueño con la unidad "Principal" (primer GET) y tres recursos propios para mover: la sucursal "Local
     * Centro", la "Caja Local" y el punto de venta 3.
     *
     * @return array  {sucursal, caja, pv, principal} ids.
     */
    protected function armar_con_principal()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $sucursal = $this->crear_sucursal('Local Centro');
        $caja = $this->crear_caja_con_saldo('Caja Local', 0);
        $pv = $this->crear_punto_de_venta(3);

        $principal = $this->getJson('api/business-units');
        $principal->assertStatus(200);

        return [
            'sucursal'  => $sucursal->id,
            'caja'      => $caja->id,
            'pv'        => $pv->id,
            'principal' => (int) $principal->json('models.0.id'),
        ];
    }

    /**
     * CA2: `POST api/business-units` con una sucursal, una caja y un punto de venta devuelve 201 con la unidad y sus
     * ids; en la base los tres quedan en la unidad nueva y "Principal" conserva el resto.
     *
     * @test
     */
    public function test_alta_y_reasignacion()
    {
        $e = $this->armar_con_principal();

        $antes = [
            'addresses'        => $this->ids_del_duenio('addresses'),
            'cajas'            => $this->ids_del_duenio('cajas'),
            'afip_information' => $this->ids_del_duenio('afip_information'),
        ];

        $respuesta = $this->postJson('api/business-units', $this->cuerpo_de_unidad('Local', [$e['sucursal']], [$e['caja']], [$e['pv']], '#0a84ff'));

        $respuesta->assertStatus(201);

        $this->assertSame('Local', $respuesta->json('model.name'));
        $this->assertSame('#0a84ff', $respuesta->json('model.color'));
        $this->assertSame([$e['sucursal']], $this->ordenados($respuesta->json('model.address_ids')));
        $this->assertSame([$e['caja']], $this->ordenados($respuesta->json('model.caja_ids')));
        $this->assertSame([$e['pv']], $this->ordenados($respuesta->json('model.afip_information_ids')));

        $local = (int) $respuesta->json('model.id');

        $this->assertNotSame($e['principal'], $local, 'Es una unidad nueva.');
        $this->assertSame($local, $this->unidad_de('addresses', $e['sucursal']));
        $this->assertSame($local, $this->unidad_de('cajas', $e['caja']));
        $this->assertSame($local, $this->unidad_de('afip_information', $e['pv']));

        /* Principal conserva el resto: todo lo que tenia menos lo que se movio. */
        $this->assertSame(array_values(array_diff($antes['addresses'], [$e['sucursal']])), $this->ids_de_unidad('addresses', $e['principal']));
        $this->assertSame(array_values(array_diff($antes['cajas'], [$e['caja']])), $this->ids_de_unidad('cajas', $e['principal']));
        $this->assertSame(array_values(array_diff($antes['afip_information'], [$e['pv']])), $this->ids_de_unidad('afip_information', $e['principal']));

        $this->assertSame(2, DB::table('business_units')->where('user_id', $this->usuario()->id)->count());
    }

    /**
     * Ids (ordenados) de las filas del dueño que pertenecen a una unidad.
     *
     * @param string $tabla
     * @param int $unidad_id
     * @return array
     */
    protected function ids_de_unidad($tabla, $unidad_id)
    {
        return $this->ordenados(DB::table($tabla)->where('user_id', $this->usuario()->id)->where('business_unit_id', $unidad_id)->pluck('id')->all());
    }

    /**
     * CA3: nombre vacio (con espacios) y nombre repetido (sin distinguir mayusculas ni espacios de los extremos) dan 422
     * con el texto exacto; y no se crea nada.
     *
     * @test
     */
    public function test_validaciones_con_textos()
    {
        $e = $this->armar_con_principal();

        $this->postJson('api/business-units', $this->cuerpo_de_unidad('Local', [$e['sucursal']]))->assertStatus(201);

        $filas = DB::table('business_units')->where('user_id', $this->usuario()->id)->count();
        $foto = $this->foto_de_unidades();

        $vacio = $this->postJson('api/business-units', $this->cuerpo_de_unidad('  '));

        $vacio->assertStatus(422);
        $this->assertSame(self::MSG_NOMBRE_VACIO, $vacio->json('message'));

        $repetido = $this->postJson('api/business-units', $this->cuerpo_de_unidad(' local '));

        $repetido->assertStatus(422);
        $this->assertSame('Ya hay una unidad de negocio llamada «Local»', $repetido->json('message'));

        $this->assertSame($filas, DB::table('business_units')->where('user_id', $this->usuario()->id)->count(), 'Los 422 no crean unidades.');
        $this->assertEquals($foto, $this->foto_de_unidades(), 'Los 422 no mueven nada.');

        /* La edicion valida igual: dejar la unidad sin nombre es 422. */
        $unidad = DB::table('business_units')->where('user_id', $this->usuario()->id)->where('name', 'Local')->value('id');

        $edicion = $this->putJson('api/business-units/'.$unidad, $this->cuerpo_de_unidad('   ', [$e['sucursal']]));

        $edicion->assertStatus(422);
        $this->assertSame(self::MSG_NOMBRE_VACIO, $edicion->json('message'));
    }

    /**
     * CA3: una sucursal, una caja o un punto de venta de otro dueño en la lista da 422 con el texto exacto y NINGUNA
     * fila cambia (foto de `business_unit_id` de las tres tablas igual antes y despues), tanto en el alta como en la
     * edicion.
     *
     * @test
     */
    public function test_ajeno_no_escribe_nada()
    {
        $e = $this->armar_con_principal();

        $otro = $this->otro_duenio();
        $ajena = $this->crear_sucursal('Sucursal ajena', $otro->id);
        $caja_ajena = $this->crear_caja_con_saldo('Caja ajena', 0, null, $otro->id);
        $pv_ajeno = $this->crear_punto_de_venta(8, $otro->id);

        $existente = $this->crear_unidad('Local', [$e['sucursal']]);

        $foto = $this->foto_de_unidades();
        $filas = DB::table('business_units')->count();

        $casos = [
            'sucursal ajena'       => [[$e['sucursal'], $ajena->id], [], []],
            'caja ajena'           => [[], [$e['caja'], $caja_ajena->id], []],
            'punto de venta ajeno' => [[], [], [$e['pv'], $pv_ajeno->id]],
        ];

        foreach ($casos as $nombre => $listas) {

            $alta = $this->postJson('api/business-units', $this->cuerpo_de_unidad('Nueva '.$nombre, $listas[0], $listas[1], $listas[2]));

            $alta->assertStatus(422);
            $this->assertSame(self::MSG_AJENO, $alta->json('message'), 'Alta con '.$nombre);

            $edicion = $this->putJson('api/business-units/'.$existente['id'], $this->cuerpo_de_unidad('Local', $listas[0], $listas[1], $listas[2]));

            $edicion->assertStatus(422);
            $this->assertSame(self::MSG_AJENO, $edicion->json('message'), 'Edicion con '.$nombre);

            $this->assertEquals($foto, $this->foto_de_unidades(), 'Con '.$nombre.' no cambia ninguna fila.');
            $this->assertSame($filas, DB::table('business_units')->count(), 'Con '.$nombre.' no se crea ninguna unidad.');
        }
    }

    /**
     * CA4: un PUT de "Local" sin la caja que tenia deja esa caja en null (sin unidad) y aparece en
     * `sin_unidad.caja_ids` del listado; lo que sigue en la lista queda asignado.
     *
     * @test
     */
    public function test_quitar_deja_sin_unidad()
    {
        $e = $this->armar_con_principal();

        $local = $this->crear_unidad('Local', [$e['sucursal']], [$e['caja']], [$e['pv']]);

        $respuesta = $this->putJson('api/business-units/'.$local['id'], $this->cuerpo_de_unidad('Local', [$e['sucursal']], [], [$e['pv']]));

        $respuesta->assertStatus(200);

        $this->assertSame([], $this->ordenados($respuesta->json('model.caja_ids')));
        $this->assertNull($this->unidad_de('cajas', $e['caja']), 'La caja quitada queda sin unidad.');
        $this->assertSame((int) $local['id'], $this->unidad_de('addresses', $e['sucursal']), 'La sucursal que sigue en la lista conserva la unidad.');
        $this->assertSame((int) $local['id'], $this->unidad_de('afip_information', $e['pv']), 'El punto de venta que sigue conserva la unidad.');

        $listado = $this->getJson('api/business-units');

        $listado->assertStatus(200);
        $this->assertContains($e['caja'], $this->ordenados($listado->json('sin_unidad.caja_ids')), 'La caja aparece en sin_unidad.');
    }

    /**
     * CA4: `DELETE` de una unidad (habiendo otra) da 200, borra la fila y deja sus recursos en null.
     *
     * @test
     */
    public function test_borrar()
    {
        $e = $this->armar_con_principal();

        $local = $this->crear_unidad('Local', [$e['sucursal']], [$e['caja']], [$e['pv']]);

        $this->deleteJson('api/business-units/'.$local['id'])->assertStatus(200);

        $this->assertSame(0, DB::table('business_units')->where('id', $local['id'])->count(), 'La fila se borra.');
        $this->assertNull($this->unidad_de('addresses', $e['sucursal']));
        $this->assertNull($this->unidad_de('cajas', $e['caja']));
        $this->assertNull($this->unidad_de('afip_information', $e['pv']));
        $this->assertSame(1, DB::table('business_units')->where('user_id', $this->usuario()->id)->count(), 'Queda Principal.');
    }

    /**
     * CA4: borrar la unica unidad da 422 con el texto exacto y no cambia nada.
     *
     * @test
     */
    public function test_no_borra_la_unica()
    {
        $e = $this->armar_con_principal();

        $foto = $this->foto_de_unidades();

        $respuesta = $this->deleteJson('api/business-units/'.$e['principal']);

        $respuesta->assertStatus(422);
        $this->assertSame(self::MSG_UNICA, $respuesta->json('message'));
        $this->assertSame(1, DB::table('business_units')->where('id', $e['principal'])->count(), 'La unidad sigue.');
        $this->assertEquals($foto, $this->foto_de_unidades(), 'Los recursos siguen asignados.');
    }
}
