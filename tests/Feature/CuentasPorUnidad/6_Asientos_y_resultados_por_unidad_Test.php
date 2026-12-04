<?php

namespace Tests\Feature\CuentasPorUnidad;

use App\Models\MovimientoCaja;
use Illuminate\Support\Facades\DB;

/**
 * Cuentas por unidad (c3) - los asientos contables llevan la unidad de negocio y el estado de resultados se puede pedir por
 * unidad (plan §6: CA14 y CA15).
 *
 * La unidad del asiento se graba en `journal_entries.business_unit_id` SOLO si el dueño tiene `multiempresa`, y va FUERA del
 * hash (no se regenera ningun asiento existente). Escenario con contabilidad: V-B de 500 en Local Centro (01/06/2030) y V-A de
 * 1.000 en Deposito Fabrica (02/06/2030), a cuenta corriente.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Asientos_y_resultados_por_unidad_Test extends CuentasPorUnidadTestCase
{
    /** Fechas del escenario contable (el reloj de la suite de contabilidad es junio de 2030). */
    const FECHAS = ['local' => '2030-06-01', 'fabrica' => '2030-06-02'];

    /**
     * Activa la contabilidad y arma el escenario base con las fechas de junio de 2030.
     *
     * @return void
     */
    protected function armar_escenario_contable()
    {
        $this->activar_contabilidad();

        $this->armar_escenario(true, self::FECHAS);
    }

    /**
     * Unidad de un asiento (null si no tiene).
     *
     * @param object $asiento  Fila de `journal_entries`.
     * @return int|null
     */
    protected function unidad_del_asiento($asiento)
    {
        return is_null($asiento->business_unit_id) ? null : (int) $asiento->business_unit_id;
    }

    /**
     * Estado de resultados por el endpoint real, con o sin unidad.
     *
     * @param int|null $unidad  null = sin el parametro.
     * @return array
     */
    protected function resultados($unidad = null)
    {
        $url = 'api/contabilidad/estado-de-resultados?desde=2030-06-01&hasta=2030-06-30'.(is_null($unidad) ? '' : '&business_unit_id='.$unidad);

        $respuesta = $this->getJson($url);

        $respuesta->assertStatus(200);

        return $respuesta->json();
    }

    /**
     * CA14: V-A y V-B procesadas -> sus asientos activos con la unidad Fabrica y Local; el cobro de 300 en Fabrica -> asiento con
     * Fabrica; un movimiento de caja de Caja Local -> Local; un gasto pagado con dos cajas de unidades distintas -> null (y uno
     * pagado con una sola caja de Fabrica -> Fabrica).
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_asientos_con_unidad()
    {
        $this->armar_escenario_contable();

        $pago = $this->cobrar_ok($this->e['cuenta'], 300, $this->e['caja_fabrica'], '2030-06-03', ['business_unit_id' => $this->e['unidad_fabrica']]);

        /* Movimiento manual de 500 en Caja Local. */
        $this->en_fecha('2030-06-03', '11:00:00');

        $caja_local = $this->e['caja_local']->fresh();

        $respuesta_caja = $this->postJson('api/movimiento-caja', [
            'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_VARIOS,
            'ingreso'                     => 500,
            'egreso'                      => null,
            'notas'                       => 'Ingreso manual en Local',
            'caja_id'                     => $caja_local->id,
            'apertura_caja_id'            => $caja_local->current_apertura_caja_id,
        ]);

        $respuesta_caja->assertStatus(201);

        $movimiento_id = (int) $respuesta_caja->json('model.id');

        /* Gasto pagado con dos cajas de unidades distintas, y otro con una sola caja de Fabrica. */
        $concepto = $this->crear_concepto_de_gasto('Gasto por unidad');

        $gasto_repartido = $this->crear_gasto_con_cajas($concepto, [[$this->e['caja_fabrica'], 400], [$this->e['caja_local'], 200]]);
        $gasto_de_fabrica = $this->crear_gasto_con_cajas($concepto, [[$this->e['caja_fabrica'], 100]]);

        $this->procesar();

        $de_a = $this->activos_de('sales', $this->e['venta_a']->id);
        $de_b = $this->activos_de('sales', $this->e['venta_b']->id);

        $this->assertCount(1, $de_a, 'Precondicion: V-A tiene su asiento.');
        $this->assertCount(1, $de_b, 'Precondicion: V-B tiene su asiento.');

        $this->assertSame($this->e['unidad_fabrica'], $this->unidad_del_asiento($de_a[0]), 'El asiento de V-A es de Fabrica.');
        $this->assertSame($this->e['unidad_local'], $this->unidad_del_asiento($de_b[0]), 'El asiento de V-B es de Local.');

        $del_pago = $this->activos_de('current_acounts', $pago->id);

        $this->assertCount(1, $del_pago, 'Precondicion: el cobro tiene su asiento.');
        $this->assertSame($this->e['unidad_fabrica'], $this->unidad_del_asiento($del_pago[0]), 'El asiento del cobro es de Fabrica.');

        $del_movimiento = $this->activos_de('movimiento_cajas', $movimiento_id);

        $this->assertCount(1, $del_movimiento, 'Precondicion: el movimiento manual tiene su asiento.');
        $this->assertSame($this->e['unidad_local'], $this->unidad_del_asiento($del_movimiento[0]), 'El movimiento de Caja Local es de Local.');

        $del_repartido = $this->activos_de('expenses', $gasto_repartido->id);

        $this->assertCount(1, $del_repartido, 'Precondicion: el gasto repartido tiene su asiento.');
        $this->assertNull($this->unidad_del_asiento($del_repartido[0]), 'Un gasto pagado con cajas de dos unidades no tiene unidad.');

        $del_de_fabrica = $this->activos_de('expenses', $gasto_de_fabrica->id);

        $this->assertCount(1, $del_de_fabrica, 'Precondicion: el gasto de una caja tiene su asiento.');
        $this->assertSame($this->e['unidad_fabrica'], $this->unidad_del_asiento($del_de_fabrica[0]), 'Un gasto de una sola caja toma la unidad de la caja.');
    }

    /**
     * CA14: borrar V-A genera un contraasiento con la unidad Fabrica (copia la del original).
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_contraasiento_copia_la_unidad()
    {
        $this->armar_escenario_contable();

        $this->procesar();

        $original = $this->activos_de('sales', $this->e['venta_a']->id);

        $this->assertCount(1, $original, 'Precondicion: V-A tiene su asiento.');

        $this->en_fecha('2030-06-04');

        $this->deleteJson('api/sale/'.$this->e['venta_a']->id)->assertStatus(200);

        $this->procesar();

        $asientos = $this->asientos_de('sales', $this->e['venta_a']->id);

        $this->assertEquals(['reversed', 'reversal'], $asientos->pluck('status')->all(), 'Precondicion: el original queda revertido y aparece su contraasiento.');

        $this->assertSame($this->e['unidad_fabrica'], $this->unidad_del_asiento($asientos[0]), 'El original sigue siendo de Fabrica.');
        $this->assertSame($this->e['unidad_fabrica'], $this->unidad_del_asiento($asientos[1]), 'El contraasiento copia la unidad del original.');
    }

    /**
     * CA14 (hash): la unidad va FUERA del hash. Un asiento ya generado sin la extension no se regenera al prenderla (misma
     * cantidad de asientos y mismo hash tras conciliar) y una venta nueva del mismo tipo, con la extension, si trae su unidad.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_hash_igual()
    {
        $this->assert_esquema_cc();

        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo hash por unidad', 600);

        $venta_sin_extension = $this->venta_a_cuenta_corriente($articulo, 1, 1000);

        $this->procesar();

        $antes = $this->activos_de('sales', $venta_sin_extension->id);

        $this->assertCount(1, $antes, 'Precondicion: la venta tiene su asiento.');
        $this->assertNull($this->unidad_del_asiento($antes[0]), 'Sin la extension el asiento no tiene unidad.');

        $this->dar_extension_multiempresa();
        $this->crear_unidad('Fábrica', [$this->sucursal()->id]);
        $this->crear_unidad('Local', [$this->crear_sucursal('Local Centro')->id]);

        $this->conciliar('2030-06-01');

        $despues = $this->asientos_de('sales', $venta_sin_extension->id);

        $this->assertCount(1, $despues, 'Prender la extension no regenera el asiento existente (no hay version nueva ni contraasiento).');
        $this->assertSame($antes[0]->hash, $despues[0]->hash, 'El hash del asiento no cambia: la unidad esta fuera del hash.');

        $venta_nueva = $this->venta_a_cuenta_corriente($articulo, 1, 1000);

        $this->procesar();

        $nuevo = $this->activos_de('sales', $venta_nueva->id);

        $this->assertCount(1, $nuevo);
        $this->assertNotNull($this->unidad_del_asiento($nuevo[0]), 'Con la extension, el asiento nuevo trae la unidad de la sucursal de la venta.');

        $this->conciliar('2030-06-01');

        $this->assertSame($nuevo[0]->hash, $this->activos_de('sales', $venta_nueva->id)[0]->hash, 'Conciliar no cambia el hash del asiento con unidad.');
        $this->assertCount(1, $this->asientos_de('sales', $venta_nueva->id), 'Conciliar no versiona el asiento con unidad.');
    }

    /**
     * CA15: estado de resultados por unidad: Fabrica 1.000, Local 500, sin parametro 1.500 y `business_unit_id=0` (sin unidad) 0.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_resultados_por_unidad()
    {
        $this->armar_escenario_contable();

        $this->procesar();

        $this->assertEqualsWithDelta(1500, (float) $this->resultados()['ingresos']['total'], self::DELTA, 'Sin parametro: las ventas de las dos unidades.');
        $this->assertEqualsWithDelta(1000, (float) $this->resultados($this->e['unidad_fabrica'])['ingresos']['total'], self::DELTA, 'Fabrica');
        $this->assertEqualsWithDelta(500, (float) $this->resultados($this->e['unidad_local'])['ingresos']['total'], self::DELTA, 'Local');
        $this->assertEqualsWithDelta(0, (float) $this->resultados(0)['ingresos']['total'], self::DELTA, 'Sin unidad: nada');
    }

    /**
     * CA15 (sin multiempresa): dueño con contabilidad y SIN la extension -> los asientos no tienen unidad, el parametro se ignora
     * (1.500 aunque se pida una unidad) y generar los asientos no emite SQL con `business_unit`.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_sin_multiempresa_null_y_cero_sql()
    {
        $this->assert_esquema_cc();

        $this->activar_contabilidad();

        $this->quitar_extension_multiempresa();

        $articulo = $this->articulo_con_costo('zz Articulo sin multiempresa', 600);

        $consultas = $this->sql_de(function () use ($articulo) {
            $this->venta_a_cuenta_corriente($articulo, 1, 1000);
            $this->venta_a_cuenta_corriente($articulo, 1, 500);

            $this->procesar();
        });

        $this->assertGreaterThan(30, count($consultas), 'El listener tiene que haber visto las ventas y el procesamiento.');
        $this->assertCount(0, $this->sentencias_que_tocan($consultas, 'business_unit'), 'Sin multiempresa, la contabilidad no toca business_unit.');

        $con_unidad = DB::table('journal_entries')->where('user_id', $this->usuario()->id)->whereNotNull('business_unit_id')->count();

        $this->assertSame(0, $con_unidad, 'Ningun asiento tiene unidad.');

        $this->assertEqualsWithDelta(1500, (float) $this->resultados()['ingresos']['total'], self::DELTA, 'Precondicion: las dos ventas.');
        $this->assertEqualsWithDelta(1500, (float) $this->resultados(1)['ingresos']['total'], self::DELTA, 'El parametro business_unit_id se ignora sin la extension.');
    }

    /**
     * Gasto por el endpoint real pagado en efectivo con una o varias cajas.
     *
     * @param \App\Models\ExpenseConcept $concepto
     * @param array $cajas  [[Caja, monto], ...]
     * @return \App\Models\Expense
     */
    protected function crear_gasto_con_cajas($concepto, $cajas)
    {
        $this->en_fecha('2030-06-03', '12:00:00');

        $metodos = [];
        $total = 0;

        foreach ($cajas as $par) {
            $metodos[] = [
                'current_acount_payment_method_id' => $this->metodo_de_pago('Efectivo')->id,
                'amount'                           => $par[1],
                'caja_id'                          => $par[0]->id,
            ];
            $total += $par[1];
        }

        $respuesta = $this->postJson('api/expense', [
            'expense_concept_id' => $concepto->id,
            'amount'             => $total,
            'moneda_id'          => 1,
            'importe_iva'        => 0,
            'observations'       => 'Gasto de cuentas por unidad '.$total,
            'created_at'         => '2030-06-03 12:00:00',
            'payment_methods'    => $metodos,
        ]);

        $respuesta->assertStatus(201);

        $gasto = \App\Models\Expense::find($respuesta->json('model.id'));

        $this->assertNotNull($gasto, 'El POST no dejo el gasto.');

        return $gasto;
    }
}
