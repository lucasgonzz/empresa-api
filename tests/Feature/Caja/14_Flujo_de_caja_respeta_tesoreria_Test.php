<?php

namespace Tests\Feature\Caja;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Misión cajas-permisos-reintento, CA7-CA9: el Flujo de Caja y su drill-down no muestran, a un
 * empleado, nada que esté abierto POR CAJA de una caja que no ve en Tesorería.
 *
 * Los totales del negocio (gastos pagados, total de egresos) NO se acotan: son los mismos para el
 * empleado y para el dueño. Lo que se acota es el desglose por caja y método, la plata en tránsito
 * (liquidaciones pendientes) y el filtro `caja_id` pedido a mano.
 *
 * Se compara por diferencias e ids: el fixture tiene cajas sin listas que todos ven.
 *
 * @group caja
 */
class Flujo_de_caja_respeta_tesoreria_Test extends TesoreriaPorSucursalTestCase
{
    /** Mensaje del 403 de una caja que el empleado no ve (el mismo que usan aperturas y resumen). */
    const MENSAJE_CAJA_NO_VISIBLE = 'No tenés permiso para ver esta caja en Tesorería. Pedile al dueño que te agregue en la caja, en «Quiénes la ven en Tesorería».';

    /** Tolerancia para comparar importes. */
    const DELTA = 0.01;

    /**
     * CA7: el desglose de egresos por caja oculta la Caja B a Brisa; los totales no cambian.
     *
     * @test
     * @return void
     */
    public function test_desglose_por_caja_oculta_las_cajas_no_visibles()
    {
        $this->gasto_del_dueno([
            $this->fila_de_pago($this->caja_a, 100),
            $this->fila_de_pago($this->caja_b, 300),
        ], 'gasto en dos cajas');

        foreach (['pesos', 'consolidado'] as $moneda) {
            $this->actuar_como($this->owner);
            $del_dueno = $this->pedir_flujo(['moneda' => $moneda]);

            $this->actuar_como($this->brisa);
            $de_brisa = $this->pedir_flujo(['moneda' => $moneda]);

            $this->assertEquals(100, $this->total_de_caja($del_dueno['egresos_por_caja_metodo'], $this->caja_a), $moneda . ': el dueño ve Caja A.');
            $this->assertEquals(300, $this->total_de_caja($del_dueno['egresos_por_caja_metodo'], $this->caja_b), $moneda . ': el dueño ve Caja B.');

            $this->assertEquals(100, $this->total_de_caja($de_brisa['egresos_por_caja_metodo'], $this->caja_a), $moneda . ': Brisa ve Caja A.');
            $this->assertSame(0, $this->filas_de_caja($de_brisa['egresos_por_caja_metodo'], $this->caja_b), $moneda . ': Brisa no ve ninguna fila de Caja B.');

            $this->assertEqualsWithDelta($del_dueno['gastos_pagados'], $de_brisa['gastos_pagados'], self::DELTA, $moneda . ': gastos_pagados igual.');
            $this->assertEqualsWithDelta($del_dueno['total_egresos'], $de_brisa['total_egresos'], self::DELTA, $moneda . ': total_egresos igual.');
        }
    }

    /**
     * CA8: la plata en tránsito y su detalle sólo cuentan las liquidaciones de cajas visibles.
     *
     * @test
     * @return void
     */
    public function test_plata_en_transito_y_su_detalle_solo_cuentan_cajas_visibles()
    {
        $fecha = Carbon::today()->addDays(5)->toDateString();
        $movimiento_a = $this->crear_liquidacion_pendiente($this->caja_a, 1000, 950, $fecha);
        $movimiento_b = $this->crear_liquidacion_pendiente($this->caja_b, 2000, 1900, $fecha);

        $this->actuar_como($this->owner);
        $total_dueno = (float) $this->pedir_flujo()['plata_en_transito']['total_estimado'];

        $this->actuar_como($this->brisa);
        $total_brisa = (float) $this->pedir_flujo()['plata_en_transito']['total_estimado'];

        $this->actuar_como($this->beto);
        $total_beto = (float) $this->pedir_flujo()['plata_en_transito']['total_estimado'];

        $this->assertEqualsWithDelta(1900, $total_dueno - $total_brisa, self::DELTA, 'Brisa no cuenta los 1900 de Caja B.');
        $this->assertEqualsWithDelta(950, $total_dueno - $total_beto, self::DELTA, 'Beto no cuenta los 950 de Caja A.');

        $ids_brisa = $this->ids_de_detalle_de_liquidaciones($this->brisa);
        $this->assertContains($movimiento_a, $ids_brisa, 'Brisa ve la liquidación de Caja A en el detalle.');
        $this->assertNotContains($movimiento_b, $ids_brisa, 'Brisa no ve la liquidación de Caja B en el detalle.');

        $ids_dueno = $this->ids_de_detalle_de_liquidaciones($this->owner);
        $this->assertContains($movimiento_a, $ids_dueno, 'El dueño ve la liquidación de Caja A.');
        $this->assertContains($movimiento_b, $ids_dueno, 'El dueño ve la liquidación de Caja B.');
    }

    /**
     * CA9: pedir a mano una `caja_id` que no ve da 403; el dueño no cambia (200).
     *
     * @test
     * @return void
     */
    public function test_caja_id_no_visible_da_403_y_el_dueno_no_cambia()
    {
        $hoy = Carbon::today()->toDateString();
        $flujo = 'api/reportes/flujo-caja?desde=' . $hoy . '&hasta=' . $hoy . '&moneda=pesos&caja_id=';
        $detalle = 'api/reportes/detalle?concepto=gastos&desde=' . $hoy . '&hasta=' . $hoy . '&caja_id=';

        $this->actuar_como($this->brisa);

        $response = $this->getJson($flujo . $this->caja_b->id);
        $response->assertStatus(403);
        $this->assertSame(self::MENSAJE_CAJA_NO_VISIBLE, $response->json('message'), 'Flujo con Caja B.');

        $this->getJson($detalle . $this->caja_b->id)->assertStatus(403);
        $this->getJson($flujo . $this->caja_otro_dueno->id)->assertStatus(403);
        $this->getJson($flujo . $this->caja_a->id)->assertStatus(200);

        $this->actuar_como($this->owner);
        $this->getJson($flujo . $this->caja_b->id)->assertStatus(200);
        $this->getJson($flujo . $this->caja_otro_dueno->id)->assertStatus(200);
    }

    // ------------------------------------------------------------------
    // Ayudantes
    // ------------------------------------------------------------------

    /**
     * GET api/reportes/flujo-caja del día de hoy y devuelve el array `flujo_caja` (falla si no es 200).
     *
     * @param array $extra Parámetros adicionales (moneda, caja_id...).
     * @return array
     */
    protected function pedir_flujo(array $extra = [])
    {
        $hoy = Carbon::today()->toDateString();
        $consulta = array_merge(['desde' => $hoy, 'hasta' => $hoy, 'moneda' => 'pesos'], $extra);

        $response = $this->getJson('api/reportes/flujo-caja?' . http_build_query($consulta));

        if ($response->getStatusCode() !== 200) {
            $this->fail('GET api/reportes/flujo-caja devolvió ' . $response->getStatusCode() . ': ' . $response->getContent());
        }

        return $response->json('flujo_caja');
    }

    /**
     * Suma el total de las filas del desglose que son de una caja.
     *
     * @param array $filas Filas `{caja_id, current_acount_payment_method_id, total}`.
     * @param \App\Models\Caja $caja
     * @return float
     */
    protected function total_de_caja(array $filas, $caja)
    {
        $total = 0.0;

        foreach ($filas as $fila) {
            if (isset($fila['caja_id']) && (int) $fila['caja_id'] === (int) $caja->id) {
                $total += (float) $fila['total'];
            }
        }

        return $total;
    }

    /**
     * Cuenta las filas del desglose que son de una caja.
     *
     * @param array $filas Filas del desglose.
     * @param \App\Models\Caja $caja
     * @return int
     */
    protected function filas_de_caja(array $filas, $caja)
    {
        $cantidad = 0;

        foreach ($filas as $fila) {
            if (isset($fila['caja_id']) && (int) $fila['caja_id'] === (int) $caja->id) {
                $cantidad++;
            }
        }

        return $cantidad;
    }

    /**
     * Inserta un movimiento de ingreso de la caja con liquidación estimada a futuro.
     *
     * @param \App\Models\Caja $caja
     * @param float $ingreso Monto bruto.
     * @param float $monto_neto Monto neto estimado.
     * @param string $fecha Fecha de liquidación estimada (Y-m-d).
     * @return int Id del movimiento.
     */
    protected function crear_liquidacion_pendiente($caja, $ingreso, $monto_neto, $fecha)
    {
        $ahora = Carbon::now()->format('Y-m-d H:i:s');

        return (int) DB::table('movimiento_cajas')->insertGetId([
            'caja_id'                      => $caja->id,
            'apertura_caja_id'             => $caja->current_apertura_caja_id,
            'ingreso'                      => $ingreso,
            'monto_neto_estimado'          => $monto_neto,
            'fecha_liquidacion_estimada'   => $fecha,
            'created_at'                   => $ahora,
            'updated_at'                   => $ahora,
        ]);
    }

    /**
     * Ids de movimiento que ve un usuario en el detalle `liquidaciones_pendientes` (página grande).
     *
     * @param \App\Models\User $actor
     * @return int[]
     */
    protected function ids_de_detalle_de_liquidaciones($actor)
    {
        $this->actuar_como($actor);

        $hoy = Carbon::today()->toDateString();
        $response = $this->getJson('api/reportes/detalle?concepto=liquidaciones_pendientes&desde=' . $hoy . '&hasta=' . $hoy . '&moneda=pesos&per_page=500');

        $response->assertStatus(200);

        $ids = [];

        foreach ((array) $response->json('registros') as $registro) {
            $ids[] = (int) $registro['id'];
        }

        return $ids;
    }
}
