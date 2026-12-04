<?php

namespace Tests\Feature\CuentasPorUnidad;

/**
 * Cuentas por unidad (c3) - sin la extension (o con ella pero sin elegir unidad) la cuenta corriente corre EXACTAMENTE el camino
 * de hoy: ninguna sentencia SQL menciona `business_unit` (plan §6: CA12).
 *
 * Mide, con un listener de SQL, las operaciones de la cuenta corriente: venta a cuenta (`POST api/sale`), cobro, nota de credito,
 * nota de debito, saldo inicial, listado de la cuenta y "Chequear saldos". El control positivo prueba que el listener SI ve
 * `business_unit` cuando el cobro trae una unidad (sin el, los otros dos podrian pasar por vacio).
 *
 * Cada test exige primero la columna nueva (precondicion de esquema): lo que se fija es que, CON la funcionalidad construida, el
 * camino de siempre no la toca. El Coordinador mide ademas la cantidad de consultas de `POST api/sale` y de `POST pago` contra
 * develop (delta 0).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Sin_extension_no_cambia_nada_Test extends CuentasPorUnidadTestCase
{
    /**
     * Arma lo que usan las operaciones: un cliente con cuenta y una venta previa (para que haya algo que cobrar), una cuenta vacia
     * (saldo inicial), una caja abierta y un articulo.
     *
     * @return array
     */
    protected function armar_operaciones()
    {
        $this->en_fecha('2026-11-01');

        $sucursal = $this->sucursal();
        $caja = $this->crear_caja_abierta('Mostrador sin unidades');
        $articulo = $this->articulo_con_costo('zz Articulo sin unidades cc', 10, 100000);

        list($cliente, $cuenta) = $this->cliente_con_cuenta($this->usuario()->id, 'Cliente sin unidades');
        list($cliente_vacio, $cuenta_vacia) = $this->cliente_con_cuenta($this->usuario()->id, 'Cliente vacio sin unidades');

        $this->vender($cliente, $sucursal, 800, '2026-11-01', $articulo);

        return compact('sucursal', 'caja', 'articulo', 'cliente', 'cuenta', 'cuenta_vacia');
    }

    /**
     * Corre las siete operaciones SIN unidad y devuelve las sentencias SQL que ejecutaron.
     *
     * @param array $o  Lo que armo `armar_operaciones()`.
     * @return array
     */
    protected function sql_de_las_operaciones($o)
    {
        return $this->sql_de(function () use ($o) {

            $this->vender($o['cliente'], $o['sucursal'], 300, '2026-11-02', $o['articulo']);

            $this->cobrar($o['cuenta'], 100, $o['caja'], '2026-11-03')->assertStatus(201);

            $this->nota_de_credito($o['cuenta'], 50, '2026-11-04')->assertStatus(201);

            $this->nota_de_debito($o['cuenta'], 20, '2026-11-05')->assertStatus(201);

            $this->saldo_inicial_de($o['cuenta_vacia'], 1000)->assertStatus(201);

            $this->getJson('api/current-acount/'.$o['cuenta']->id.'/50')->assertStatus(200);

            $this->getJson('api/check-saldos/'.$o['cuenta']->id)->assertStatus(200);
        });
    }

    /**
     * CA12: dueño SIN `multiempresa` -> ninguna sentencia de las siete operaciones contiene `business_unit`.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_cero_sql_sin_extension()
    {
        $this->assert_esquema_cc();

        $this->quitar_extension_multiempresa();

        $o = $this->armar_operaciones();

        $consultas = $this->sql_de_las_operaciones($o);

        $this->assertGreaterThan(50, count($consultas), 'El listener tiene que haber visto las consultas de las siete operaciones.');
        $this->assertCount(0, $this->sentencias_que_tocan($consultas, 'business_unit'), 'Sin la extension, la cuenta corriente no puede tocar business_unit.');

        $this->assert_cadena_cierra($o['cuenta']->id, 'Sin extension');
    }

    /**
     * CA12: dueño CON `multiempresa` y dos unidades armadas, pero sin `business_unit_id` en el pedido -> tampoco: la unidad se
     * deduce de la sucursal al leer, no al escribir.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_cero_sql_con_extension_sin_unidad()
    {
        $this->assert_esquema_cc();

        $this->dar_extension_multiempresa();

        $o = $this->armar_operaciones();

        $otra = $this->crear_sucursal('Local Centro');

        $this->crear_unidad('Fábrica', [$o['sucursal']->id], [$o['caja']->id]);
        $this->crear_unidad('Local', [$otra->id]);

        $consultas = $this->sql_de_las_operaciones($o);

        $this->assertGreaterThan(50, count($consultas));
        $this->assertCount(0, $this->sentencias_que_tocan($consultas, 'business_unit'), 'Con la extension y sin unidad en el pedido, la cuenta corriente no toca business_unit.');

        $this->assert_cadena_cierra($o['cuenta']->id, 'Con extension sin unidad');
    }

    /**
     * CA12 (control positivo): el mismo listener SI ve `business_unit` cuando el cobro trae una unidad; sin esto los dos tests
     * anteriores podrian pasar por vacio.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_control_positivo()
    {
        $this->assert_esquema_cc();

        $this->dar_extension_multiempresa();

        $o = $this->armar_operaciones();

        $unidad = $this->crear_unidad('Fábrica', [$o['sucursal']->id], [$o['caja']->id]);

        $consultas = $this->sql_de(function () use ($o, $unidad) {
            $this->cobrar($o['cuenta'], 100, $o['caja'], '2026-11-03', ['business_unit_id' => $unidad['id']])->assertStatus(201);
        });

        $this->assertGreaterThan(0, count($this->sentencias_que_tocan($consultas, 'business_unit')), 'El cobro con unidad SI ejecuta SQL de business_unit.');
    }
}
