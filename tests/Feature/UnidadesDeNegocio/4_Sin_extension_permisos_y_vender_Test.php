<?php

namespace Tests\Feature\UnidadesDeNegocio;

use Illuminate\Support\Facades\DB;

/**
 * Unidades de negocio (c1), CA10 y CA11 - sin la extension `multiempresa` todos los endpoints dan 403; los permisos
 * `unidades_negocio.index` y `unidades_negocio.editar` separan lectura de escritura; y Vender no sufre: ni la venta ni los
 * listados de sucursales y cajas ejecutan una sola SQL con `business_unit`, con la extension apagada y tambien prendida.
 *
 * El Coordinador mide ademas la cantidad total de consultas del mismo POST en develop y en la rama (delta 0).
 *
 * @group unidades-de-negocio
 */
class Sin_extension_permisos_y_vender_Test extends UnidadesDeNegocioTestCase
{
    /**
     * Cuerpo minimo valido de una unidad (para que un 403 no se confunda con un 422).
     *
     * @return array
     */
    protected function cuerpo_basico()
    {
        return $this->cuerpo_de_unidad('Unidad de prueba');
    }

    /**
     * CA10: sin la extension, los cinco endpoints contestan 403 (con un id que existe, para que el 403 no sea un 404) y no
     * escriben nada.
     *
     * @test
     */
    public function test_endpoints_403_sin_extension()
    {
        $this->assert_esquema();

        $this->quitar_extension_multiempresa();

        $existente = DB::table('business_units')->insertGetId([
            'user_id' => $this->usuario()->id, 'name' => 'Preexistente', 'color' => '#000000', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $foto = $this->foto_de_unidades();

        $pedidos = [
            ['GET', 'api/business-units', []],
            ['POST', 'api/business-units', $this->cuerpo_basico()],
            ['GET', 'api/business-units/dashboard?desde=2026-11-01&hasta=2026-11-30', []],
            ['PUT', 'api/business-units/'.$existente, $this->cuerpo_de_unidad('Renombrada')],
            ['DELETE', 'api/business-units/'.$existente, []],
        ];

        foreach ($pedidos as $pedido) {

            $respuesta = $this->json($pedido[0], $pedido[1], $pedido[2]);

            $this->assertSame(403, $respuesta->getStatusCode(), $pedido[0].' '.$pedido[1].' sin la extension tiene que dar 403.');
        }

        $this->assertSame(1, DB::table('business_units')->where('user_id', $this->usuario()->id)->count(), 'Los 403 no crean ni borran unidades.');
        $this->assertSame('Preexistente', DB::table('business_units')->where('id', $existente)->value('name'), 'Ni renombran.');
        $this->assertEquals($foto, $this->foto_de_unidades(), 'Ni mueven recursos.');
    }

    /**
     * CA10: con la extension, un empleado sin `unidades_negocio.index` recibe 403 en el tablero y en el listado; con
     * `index` y sin `editar` lee (200) pero toda escritura es 403 y no cambia nada; con ambos puede crear (201).
     *
     * @test
     */
    public function test_permisos_de_empleado()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $unidad = $this->crear_unidad('Existente');
        $foto = $this->foto_de_unidades();
        $filas = DB::table('business_units')->count();

        /* Sin ningun permiso. */
        $this->actuar_como($this->crear_empleado([]));

        $this->assertSame(403, $this->pedir_tablero()->getStatusCode(), 'Sin index, el tablero es 403.');
        $this->assertSame(403, $this->getJson('api/business-units')->getStatusCode(), 'Sin index, el listado es 403.');

        /* Solo lectura. */
        $this->actuar_como($this->crear_empleado(['unidades_negocio.index']));

        $this->getJson('api/business-units')->assertStatus(200);
        $this->pedir_tablero()->assertStatus(200);

        $escrituras = [
            ['POST', 'api/business-units', $this->cuerpo_basico()],
            ['PUT', 'api/business-units/'.$unidad['id'], $this->cuerpo_de_unidad('Renombrada')],
            ['DELETE', 'api/business-units/'.$unidad['id'], []],
        ];

        foreach ($escrituras as $escritura) {

            $respuesta = $this->json($escritura[0], $escritura[1], $escritura[2]);

            $this->assertSame(403, $respuesta->getStatusCode(), $escritura[0].' sin `editar` tiene que dar 403.');
        }

        $this->assertSame($filas, DB::table('business_units')->count(), 'Los 403 no escriben.');
        $this->assertSame('Existente', DB::table('business_units')->where('id', $unidad['id'])->value('name'));
        $this->assertEquals($foto, $this->foto_de_unidades());

        /* Con editar tambien. */
        $this->actuar_como($this->crear_empleado(['unidades_negocio.index', 'unidades_negocio.editar']));

        $this->postJson('api/business-units', $this->cuerpo_basico())->assertStatus(201);
    }

    /**
     * Una pasada de lo que usa Vender (sin las unidades de por medio): la venta de contado, el listado de sucursales y el
     * de cajas. Devuelve las sentencias SQL ejecutadas.
     *
     * @param \App\Models\Article $articulo
     * @param \App\Models\Caja $caja
     * @return array
     */
    protected function sql_de_vender($articulo, $caja)
    {
        $consultas = [];
        $grabando = true;

        DB::listen(function ($consulta) use (&$consultas, &$grabando) {

            if ($grabando) {
                $consultas[] = $consulta->sql;
            }
        });

        $this->venta_de_contado($articulo, 1, 100, $caja);
        $this->getJson('api/address')->assertStatus(200);
        $this->getJson('api/caja')->assertStatus(200);

        $grabando = false;

        return $consultas;
    }

    /**
     * CA11 (extension apagada): ninguna sentencia de la venta de contado, de `GET api/address` ni de `GET api/caja` menciona
     * `business_unit`.
     *
     * @test
     */
    public function test_vender_cero_sql_sin_extension()
    {
        $this->assert_esquema();

        $this->quitar_extension_multiempresa();

        $articulo = $this->articulo_con_costo('zz Articulo sin unidades', 60);
        $caja = $this->crear_caja_abierta('Mostrador sin unidades');

        $consultas = $this->sql_de_vender($articulo, $caja);

        $this->assertGreaterThan(20, count($consultas), 'El listener tiene que haber visto las consultas de la venta y de los dos listados.');
        $this->assertCount(0, $this->sentencias_que_tocan($consultas, 'business_unit'), 'Sin la extension, Vender no puede tocar business_unit.');
    }

    /**
     * CA11 (extension prendida con dos unidades asignadas): tampoco. La unidad se deduce al leer, Vender no cambia.
     *
     * @test
     */
    public function test_vender_cero_sql_con_extension()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $articulo = $this->articulo_con_costo('zz Articulo con unidades', 60);
        $caja = $this->crear_caja_abierta('Mostrador con unidades');
        $local = $this->crear_sucursal('Local Centro');

        $this->crear_unidad('Fábrica', [], [$caja->id]);
        $this->crear_unidad('Local', [$local->id]);

        $this->assertGreaterThanOrEqual(2, DB::table('business_units')->where('user_id', $this->usuario()->id)->count(), 'Precondicion: hay dos unidades asignadas.');

        $consultas = $this->sql_de_vender($articulo, $caja);

        $this->assertGreaterThan(20, count($consultas));
        $this->assertCount(0, $this->sentencias_que_tocan($consultas, 'business_unit'), 'Con la extension prendida, Vender tampoco toca business_unit.');
    }

    /**
     * CA11 (control positivo): el mismo tipo de listener SI ve `business_unit` en `GET api/business-units`; sin esto los dos
     * tests anteriores podrian pasar por vacio.
     *
     * @test
     */
    public function test_control_positivo()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $consultas = $this->sql_de(function () {
            $this->getJson('api/business-units')->assertStatus(200);
        });

        $this->assertGreaterThan(0, count($this->sentencias_que_tocan($consultas, 'business_unit')), 'El listado de unidades SI ejecuta SQL de business_unit.');
    }

    /**
     * Ejecuta un bloque y devuelve las sentencias SQL que corrio.
     *
     * @param callable $bloque
     * @return array
     */
    protected function sql_de($bloque)
    {
        $consultas = [];
        $grabando = true;

        DB::listen(function ($consulta) use (&$consultas, &$grabando) {

            if ($grabando) {
                $consultas[] = $consulta->sql;
            }
        });

        $bloque();

        $grabando = false;

        return $consultas;
    }

    /**
     * Sentencias de una lista que coinciden con una expresion regular (sin delimitadores).
     *
     * @param array $consultas
     * @param string $patron
     * @return array
     */
    protected function sentencias_que_tocan(array $consultas, $patron)
    {
        $coinciden = [];

        foreach ($consultas as $sql) {

            if (preg_match('/'.$patron.'/i', $sql)) {
                $coinciden[] = $sql;
            }
        }

        return $coinciden;
    }
}
