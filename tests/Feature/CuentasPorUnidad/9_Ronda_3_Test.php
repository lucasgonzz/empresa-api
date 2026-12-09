<?php

namespace Tests\Feature\CuentasPorUnidad;

use App\Http\Controllers\Helpers\CurrentAcountHelper;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cuentas por unidad (c3) - RONDA 3.
 *
 *  1. El sobrante que se libera despues (se borra o se edita la venta que lo saldaba) no queda sin imputar: el flag de cache es
 *     MONOTONO ("la cuenta tuvo alguna vez un cobro con unidad") y, prendido, cada venta mira el sobrante real.
 *  2. La API expone `activa_desde` (el corte que usa la deduccion de unidad por sucursal) para que el SPA aplique el mismo, y ese
 *     corte es ESTABLE aunque se borre la unidad mas vieja.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 *
 * @group cuentas-por-unidad
 */
class Ronda_3_Test extends CuentasPorUnidadTestCase
{
    /**
     * Sonda 3b: el cobro de 1.000 en Fabrica salda V-A; se BORRA V-A (el cobro queda con 1.000 de sobrante a favor de Fabrica) y se
     * vende V-C de 400 en Fabrica: V-C queda pagada por ese sobrante (aunque Local deba) y Fabrica queda con 600 a favor.
     *
     * @test
     */
    public function test_el_sobrante_liberado_por_borrar_una_venta_salda_la_venta_nueva()
    {
        $this->armar_escenario();

        $pago = $this->cobrar_ok($this->e['cuenta'], 1000, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $this->e['unidad_fabrica']]);

        $this->assert_imputacion($this->debito_de($this->e['venta_a']), 'pagado', 1000, 'Precondicion: V-A pagada');

        $this->en_fecha('2026-11-04');

        $this->deleteJson('api/sale/'.$this->e['venta_a']->id)->assertStatus(200);

        $venta_c = $this->vender($this->e['cliente'], $this->e['sucursal_fabrica'], 400, '2026-11-05');

        $this->assert_imputacion($this->debito_de($venta_c), 'pagado', 400, 'V-C la salda el sobrante que libero el borrado de V-A');
        $this->assertEquals([[(int) $this->debito_de($venta_c)->id, 400.0]], $this->imputaciones_de($pago->id), 'El cobro de Fabrica ahora paga V-C');

        $this->assert_imputacion($this->debito_de($this->e['venta_b']), 'sin_pagar', 0, 'La deuda de Local no se toca');

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => -600, 'Local' => 500, 'sin_unidad' => 0, 'consolidado' => -100], 'Sonda 3b');
    }

    /**
     * El mismo problema editando: el cobro de 1.000 saldaba V-A; V-A se edita a 600 (sobran 400) y una venta nueva de 300 en Fabrica
     * queda pagada por ese sobrante.
     *
     * @test
     */
    public function test_el_sobrante_liberado_por_editar_una_venta_salda_la_venta_nueva()
    {
        $this->armar_escenario();

        $pago = $this->cobrar_ok($this->e['cuenta'], 1000, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $this->e['unidad_fabrica']]);

        $this->en_fecha('2026-11-04');

        $this->actualizar_venta(
            $this->e['venta_a'],
            [$this->renglon($this->e['articulo'], 1, 600)],
            ['client_id' => $this->e['cliente']->id, 'address_id' => $this->e['sucursal_fabrica']->id]
        )->assertStatus(200);

        $venta_c = $this->vender($this->e['cliente'], $this->e['sucursal_fabrica'], 300, '2026-11-05');

        $this->assert_imputacion($this->debito_de($venta_c), 'pagado', 300, 'V-C la salda el sobrante que libero la edicion de V-A');

        $total = (float) DB::table('pagado_por')->where('haber_id', $pago->id)->sum('pagado');

        $this->assertEqualsWithDelta(900, $total, self::CENTAVO, 'El cobro paga V-A (600) y V-C (300).');

        $this->assert_cadena_cierra($this->e['cuenta']->id, 'Edicion');
    }

    /**
     * `activa_desde` coincide con el corte que usa la deduccion de unidad: un movimiento un segundo ANTES es Sin unidad y uno justo
     * EN ese instante va a la unidad de su sucursal.
     *
     * @test
     */
    public function test_activa_desde_es_el_corte_que_usa_la_deduccion()
    {
        $this->armar_escenario();

        $cuerpo = $this->pedir_saldos($this->e['cuenta']->id)->assertStatus(200)->json();

        $this->assertArrayHasKey('activa_desde', $cuerpo);

        $primera = DB::table('business_units')->where('user_id', $this->usuario()->id)->min('created_at');

        $this->assertTrue(Carbon::parse($cuerpo['activa_desde'])->eq(Carbon::parse($primera)), 'activa_desde es la primera business_units.created_at del dueño.');

        $corte = Carbon::parse($primera);

        list($cliente, $cuenta) = $this->cliente_con_cuenta($this->usuario()->id, 'Cliente del corte');

        foreach ([[$corte->copy()->subSecond(), 10], [$corte->copy(), 20]] as $par) {

            $venta = $this->insertar_venta($this->e['sucursal_fabrica']->id, $par[1], $par[0]->format('Y-m-d'));

            $this->movimiento($cuenta, ['sale_id' => $venta, 'detalle' => 'Venta del corte', 'debe' => $par[1], 'status' => 'sin_pagar', 'created_at' => $par[0]->format('Y-m-d H:i:s')]);
        }

        CurrentAcountHelper::checkSaldos($cuenta->id);

        $this->assert_saldos($cuenta->id, ['Fábrica' => 20, 'Local' => 0, 'sin_unidad' => 10, 'consolidado' => 30], 'El segundo anterior al corte es Sin unidad; el instante del corte, de la unidad');
    }

    /**
     * La fecha de activacion es estable: si se borra la unidad mas vieja, el corte NO se corre hacia adelante (si no, la historia se
     * reasignaria sola).
     *
     * @test
     */
    public function test_la_fecha_de_activacion_no_se_corre_al_borrar_la_unidad_mas_vieja()
    {
        $this->assert_esquema_cc();

        $this->dar_extension_multiempresa();

        $this->en_fecha('2026-11-01');
        $primera = $this->crear_unidad('Primera', [$this->crear_sucursal('Sucursal uno')->id]);

        $this->en_fecha('2026-11-10');
        $this->crear_unidad('Segunda', [$this->crear_sucursal('Sucursal dos')->id]);

        list($cliente, $cuenta) = $this->cliente_con_cuenta($this->usuario()->id, 'Cliente activacion');

        $antes = $this->pedir_saldos($cuenta->id)->assertStatus(200)->json('activa_desde');

        $this->assertTrue(Carbon::parse($antes)->eq(Carbon::parse('2026-11-01 10:00:00')), 'Precondicion: el corte es la primera unidad.');

        $this->deleteJson('api/business-units/'.$primera['id'])->assertStatus(200);

        $despues = $this->pedir_saldos($cuenta->id)->assertStatus(200)->json('activa_desde');

        $this->assertTrue(Carbon::parse($despues)->eq(Carbon::parse($antes)), 'Borrar la unidad mas vieja no corre el corte.');
    }
}
