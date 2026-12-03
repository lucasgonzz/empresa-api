<?php

namespace Tests\Feature\Contabilidad;

use App\Models\MovimientoCaja;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - tesoreria (CA21): el movimiento entre cajas se asienta una sola vez (los dos
 * movimientos de caja que genera no producen otro) y un movimiento manual sin documento va contra
 * "Movimientos de caja a imputar".
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Tesoreria_entre_cajas_y_manual_Test extends ContabilidadTestCase
{
    /**
     * CA21: movimiento entre cajas de 3.000 de "Mostrador" a "Banco Nación": el banco 3.000 D y el
     * mostrador 3.000 H, en un solo asiento.
     *
     * @group contabilidad
     * @test
     */
    public function test_movimiento_entre_cajas()
    {
        $this->activar_contabilidad();

        $mostrador = $this->crear_caja_abierta('Mostrador', 5000);
        $banco = $this->crear_caja_abierta('Banco Nación', 0);

        $this->avanzar_reloj();

        $respuesta = $this->postJson('api/movimiento-entre-caja', [
            'from_caja_id' => $mostrador->id,
            'to_caja_id'   => $banco->id,
            'amount'       => 3000,
        ]);

        $respuesta->assertStatus(201);

        $transferencia_id = (int) $respuesta->json('model.id');

        /* Los dos movimientos (concepto Entre cajas = 5) de las cajas de la transferencia: el vinculo `movimiento_entre_caja_id` no se guarda. */
        $movimientos = DB::table('movimiento_cajas')
            ->where('concepto_movimiento_caja_id', 5)
            ->whereIn('caja_id', [$mostrador->id, $banco->id])
            ->pluck('id')
            ->all();

        $this->assertCount(2, $movimientos, 'Precondicion: la transferencia deja dos movimientos de caja.');

        $this->procesar();

        $this->assertEqualsWithDelta(3000, $this->delta_por_nombre('Banco Nación'), self::DELTA, 'El banco recibe 3.000');
        $this->assertEqualsWithDelta(-3000, $this->delta_por_nombre('Mostrador'), self::DELTA, 'El mostrador entrega 3.000');

        $asientos = $this->activos_de('movimiento_entre_cajas', $transferencia_id);

        $this->assertCount(1, $asientos, 'La transferencia tiene un solo asiento.');
        $this->assert_balancea($asientos[0]->id);

        $de_los_movimientos = DB::table('journal_entries')
            ->where('user_id', $this->usuario()->id)
            ->where('source_type', 'movimiento_cajas')
            ->whereIn('source_id', $movimientos)
            ->count();

        $this->assertEquals(0, $de_los_movimientos, 'Los dos movimientos de caja de la transferencia no generan otro asiento.');
    }

    /**
     * CA21: un ingreso manual de 500 (concepto Varios) a "Mostrador": el mostrador 500 D contra
     * "Movimientos de caja a imputar" 500 H.
     *
     * @group contabilidad
     * @test
     */
    public function test_ingreso_manual_a_imputar()
    {
        $this->activar_contabilidad();

        $mostrador = $this->crear_caja_abierta('Mostrador');

        $this->avanzar_reloj();

        $respuesta = $this->postJson('api/movimiento-caja', [
            'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_VARIOS,
            'ingreso'                     => 500,
            'egreso'                      => null,
            'notas'                       => 'Ingreso manual contable',
            'caja_id'                     => $mostrador->id,
            'apertura_caja_id'            => $mostrador->current_apertura_caja_id,
        ]);

        $respuesta->assertStatus(201);

        $movimiento_id = (int) $respuesta->json('model.id');

        $this->procesar();

        $this->assertEqualsWithDelta(500, $this->delta_por_nombre('Mostrador'), self::DELTA, 'Mostrador');
        $this->assertEqualsWithDelta(-500, $this->delta('2.1.04'), self::DELTA, 'Movimientos de caja a imputar');

        $asientos = $this->activos_de('movimiento_cajas', $movimiento_id);

        $this->assertCount(1, $asientos, 'El movimiento manual tiene su asiento.');
        $this->assert_balancea($asientos[0]->id);
    }

    /**
     * CA21 (al reves): un egreso manual de 200 saca de la caja y deja la imputacion pendiente al debe.
     *
     * @group contabilidad
     * @test
     */
    public function test_egreso_manual_a_imputar()
    {
        $this->activar_contabilidad();

        $mostrador = $this->crear_caja_abierta('Mostrador', 1000);

        $this->avanzar_reloj();

        $this->postJson('api/movimiento-caja', [
            'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_VARIOS,
            'ingreso'                     => null,
            'egreso'                      => 200,
            'notas'                       => 'Egreso manual contable',
            'caja_id'                     => $mostrador->id,
            'apertura_caja_id'            => $mostrador->current_apertura_caja_id,
        ])->assertStatus(201);

        $this->procesar();

        $this->assertEqualsWithDelta(-200, $this->delta_por_nombre('Mostrador'), self::DELTA, 'Mostrador baja 200');
        $this->assertEqualsWithDelta(200, $this->delta('2.1.04'), self::DELTA, 'Movimientos de caja a imputar queda al debe');
    }
}
