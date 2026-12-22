<?php

namespace Tests\Feature\CobrosPorEntregar;

use Database\Seeders\testing\TestingFerreteriaSeeder;

/**
 * Archivo 2 — CA2: con la opción PRENDIDA, una venta de CONTADO con fecha de entrega se considera
 * cobrada al vender y cuenta en el día de la venta; marcarla entregada no mueve ningún día.
 *
 * Escenario: venta de $1.000.000 en efectivo el lunes 14/12/2026, con entrega el miércoles 16/12.
 *
 * Todos estos tests fallan HOY porque la columna de la opción no existe (`prender_opcion()` lo dice)
 * y porque el filtro `terminada = 1` deja la venta pendiente fuera de las tres superficies.
 *
 * @group cobros_por_entregar
 */
class Venta_de_contado_cobrada_al_vender_Test extends CobrosPorEntregarTestCase
{
    /**
     * El lunes ya refleja el millón en Flujo de caja, Ventas del día y caja vieja, y la venta sigue
     * siendo una entrega pendiente (Por entregar y ruta del miércoles).
     *
     * @test
     */
    public function test_lunes_refleja_el_millon_y_sigue_por_entregar()
    {
        $this->prender_opcion(1);
        $this->en_lunes();

        $venta = $this->vender_contado_pendiente(self::TOTAL);

        // Flujo de caja del lunes.
        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Cobros en mostrador del lunes.');
        $this->assertEqualsWithDelta(0, $this->cobranzas_cc(self::LUNES), self::DELTA, 'Sin cuenta corriente: ninguna cobranza.');
        $this->assertEqualsWithDelta(self::TOTAL, $this->total_ingresos(self::LUNES), self::DELTA, 'Total de ingresos del lunes.');

        // Ventas del día: la incluye, todavía con terminada = 0.
        $fila = $this->fila_de_ventas_del(self::LUNES, $venta->id);

        $this->assertNotNull($fila, 'Ventas del lunes tiene que incluir la venta pendiente de entrega.');
        $this->assertEquals(0, (int) $fila['terminada'], 'Sigue pendiente de entrega.');

        // Caja vieja.
        $this->assertEqualsWithDelta(self::TOTAL, $this->caja_vieja(self::LUNES), self::DELTA, 'Caja vieja del lunes.');

        // Sigue siendo una entrega pendiente.
        $this->assertContains($venta->id, $this->ids_por_entregar(), 'Sigue en Por entregar.');
        $this->assertContains($venta->id, $this->ids_de_la_ruta_del_miercoles(), 'Sigue en la ruta del miércoles.');

        // Otro día no la ve.
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::MIERCOLES), self::DELTA);
        $this->assertEqualsWithDelta(0, $this->caja_vieja(self::MIERCOLES), self::DELTA);
    }

    /**
     * Cierra la caja el lunes; el miércoles marca la venta entregada DOS veces (el reintento de un
     * celular con mala señal): ambas responden 201 sin crear movimientos ni filas de cuenta
     * corriente, el lunes sigue valiendo $1.000.000, el miércoles queda en cero y el saldo y el
     * cierre de la apertura del lunes son idénticos a los de antes.
     *
     * @test
     */
    public function test_marcar_entregada_dos_veces_no_agrega_nada_ni_toca_el_cierre()
    {
        $this->prender_opcion(1);
        $this->en_lunes();

        $venta = $this->vender_contado_pendiente(self::TOTAL);

        // Antes de entregar, el lunes ya tiene el millón (la venta sigue pendiente).
        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Antes de entregar el lunes ya vale $1.000.000.');

        $caja = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        // Se cierra el turno del lunes.
        $this->putJson('api/cerrar-caja/'.$caja->id)->assertStatus(200);

        // Foto del cierre y de la plata ANTES de entregar.
        $plata_antes = $this->foto_de_plata();
        $aperturas_antes = $this->foto_de_aperturas($caja->id);
        $saldos_antes = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $movimientos_antes = $this->movimientos_de($venta)->toArray();

        // Miércoles: se entrega, y se reintenta.
        $this->en_miercoles();

        $this->marcar_entregada($venta);
        $this->marcar_entregada($venta);

        $this->assertEquals(1, (int) $venta->fresh()->terminada);

        // Ni una fila nueva ni modificada de plata.
        $this->assertEquals($plata_antes, $this->foto_de_plata(), 'Entregar (dos veces) no puede crear, borrar ni cambiar plata.');
        $this->assertEquals($movimientos_antes, $this->movimientos_de($venta)->toArray(), 'Los movimientos de la venta quedan idénticos.');

        // El día cerrado queda igual: apertura y saldos.
        $this->assertEquals($aperturas_antes, $this->foto_de_aperturas($caja->id), 'La apertura del lunes no se modifica.');
        $this->assertEquals($saldos_antes, $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO), 'El saldo de la caja no cambia al entregar.');

        // Los reportes: el lunes conserva el millón; el miércoles no suma nada.
        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'El lunes sigue valiendo $1.000.000.');
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::MIERCOLES), self::DELTA, 'El miércoles no suma el cobro otra vez.');
        $this->assertEqualsWithDelta(self::TOTAL, $this->caja_vieja(self::LUNES), self::DELTA);
        $this->assertEqualsWithDelta(0, $this->caja_vieja(self::MIERCOLES), self::DELTA);
    }

    /**
     * Tesorería: exactamente UN movimiento de ingreso por $1.000.000 atado a la venta, fechado el
     * lunes, y sigue siendo uno solo después de entregar. Las dos fuentes (Tesorería y el reporte de
     * ventas) cuentan la misma plata una sola vez.
     *
     * @test
     */
    public function test_tesoreria_un_solo_movimiento_del_lunes()
    {
        $this->prender_opcion(1);
        $this->en_lunes();

        $venta = $this->vender_contado_pendiente(self::TOTAL);

        // La misma plata que Tesorería ya fecha el lunes tiene que verse en el reporte de ventas.
        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'El reporte del lunes cuenta el millón antes de entregar.');

        $movimientos = $this->movimientos_de($venta);

        $this->assertCount(1, $movimientos, 'Exactamente un movimiento de caja para la venta.');

        $movimiento = $movimientos->first();

        $this->assertEqualsWithDelta(self::TOTAL, (float) $movimiento->ingreso, self::DELTA, 'Ingreso por el total.');
        $this->assertEquals(self::LUNES, $movimiento->created_at->toDateString(), 'Fechado el lunes.');
        $this->assertEquals(
            $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO)->id,
            (int) $movimiento->caja_id,
            'En la caja elegida.'
        );

        // Entregar el miércoles no agrega un segundo movimiento ni cambia la fecha del primero.
        $this->en_miercoles();
        $this->marcar_entregada($venta);

        $despues = $this->movimientos_de($venta);

        $this->assertCount(1, $despues, 'Después de entregar sigue habiendo un solo movimiento.');
        $this->assertEquals($movimiento->id, $despues->first()->id);
        $this->assertEquals(self::LUNES, $despues->first()->created_at->toDateString());

        // La plata del reporte es la misma que la de Tesorería: un solo millón, el lunes.
        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA);
    }
}
