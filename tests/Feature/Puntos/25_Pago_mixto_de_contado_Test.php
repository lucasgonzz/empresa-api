<?php

namespace Tests\Feature\Puntos;

use Database\Seeders\testing\TestingFerreteriaSeeder;

/**
 * Archivo 25 — CA3: la venta de CONTADO cobrada con VARIOS medios (el reparto de Vender).
 *
 * Reglas del PLAN §2.4, todas sobre una venta de $2.420 (base $2.000), con la configuración de
 * Masquito (Efectivo tasa 2; Transferencia y Mercado Pago con la tasa del programa; Debito sin
 * elegir):
 *
 *   - La base se PRORRATEA por lo cobrado con cada medio: base_porción = base x importe / total cobrado.
 *   - Las porciones de medios elegidos se juntan en UN balde por tasa efectiva (misma tasa = mismo
 *     balde, sin importar el medio ni cuántos renglones sean).
 *   - El redondeo (floor del tramo) va sobre el total de cada balde y no sobre cada porción.
 *   - Lo cobrado con un medio no elegido cuenta en el denominador pero no suma.
 *
 * Cuentas que fijan los tests:
 *
 *   | Reparto                                   | Baldes (base)          | Puntos        |
 *   |-------------------------------------------|------------------------|---------------|
 *   | Efectivo 1210 + Transferencia 1210        | tasa 2: 1000, tasa 1: 1000 | 1x2 + 1x1 = 3 |
 *   | Transferencia 1210 + Mercado Pago 1210    | tasa 1: 2000           | 2             |
 *   | Efectivo 1210 + Efectivo 1210             | tasa 2: 2000           | 2x2 = 4       |
 *   | Transferencia 1815 + Mercado Pago 605     | tasa 1: 1500 + 500     | 2 (no 1 + 0)  |
 *   | Transferencia 1210 + Debito 1210          | tasa 1: 1000           | 1             |
 */
class Pago_mixto_de_contado_Test extends PuntosPorMedioDePagoTestCase
{
    /**
     * Mitad en Efectivo (tasa 2) y mitad en Transferencia (tasa 1): $1.000 a 2 y $1.000 a 1 = 3.
     *
     * @group puntos
     * @test
     */
    public function test_mitad_a_2_y_mitad_a_1_suma_3()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $venta = $this->vender_de_contado([
            [self::EFECTIVO, self::MITAD_VENTA],
            [self::TRANSFERENCIA, self::MITAD_VENTA],
        ]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(3, (float) $lote->puntos, self::DELTA, 'Mitad a 2 y mitad a 1 tiene que dar 3 puntos.');
        $this->assertEqualsWithDelta(self::BASE_VENTA, (float) $lote->monto_base, self::DELTA);
        $this->assertEqualsWithDelta(3, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * Dos medios elegidos con la tasa del programa suman lo mismo que hoy sin filtro: un solo balde.
     *
     * @group puntos
     * @test
     */
    public function test_dos_medios_con_tasa_general_suman_como_hoy()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $venta = $this->vender_de_contado([
            [self::TRANSFERENCIA, self::MITAD_VENTA],
            [self::MERCADO_PAGO, self::MITAD_VENTA],
        ]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(2, (float) $lote->puntos, self::DELTA, 'Dos medios con la tasa del programa sobre $2.000 dan 2, igual que sin filtro.');
        $this->assertEqualsWithDelta(self::BASE_VENTA, (float) $lote->monto_base, self::DELTA);
    }

    /**
     * Partir un mismo medio en dos renglones del reparto no cambia el resultado: Efectivo 1210 +
     * Efectivo 1210 da lo mismo que Efectivo 2420 (4 puntos).
     *
     * @group puntos
     * @test
     */
    public function test_partir_un_medio_en_dos_renglones_no_cambia_los_puntos()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $venta = $this->vender_de_contado([
            [self::EFECTIVO, self::MITAD_VENTA],
            [self::EFECTIVO, self::MITAD_VENTA],
        ]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(4, (float) $lote->puntos, self::DELTA, 'Dos renglones de Efectivo suman como uno solo: 4 puntos.');
        $this->assertEqualsWithDelta(self::BASE_VENTA, (float) $lote->monto_base, self::DELTA);
    }

    /**
     * El redondeo va sobre el TOTAL de la misma tasa y no porción por porción: Transferencia $1.815
     * (base $1.500) + Mercado Pago $605 (base $500) son $2.000 a tasa 1 = 2 puntos, y no
     * floor(1,5) + floor(0,5) = 1 + 0.
     *
     * @group puntos
     * @test
     */
    public function test_el_redondeo_va_sobre_el_total_de_la_misma_tasa()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $venta = $this->vender_de_contado([
            [self::TRANSFERENCIA, 1815],
            [self::MERCADO_PAGO, 605],
        ]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(
            2,
            (float) $lote->puntos,
            self::DELTA,
            'Las porciones de la misma tasa se juntan antes de redondear: 1.500 + 500 = 2.000 = 2 puntos (no 1 + 0).'
        );
        $this->assertEqualsWithDelta(self::BASE_VENTA, (float) $lote->monto_base, self::DELTA);
    }

    /**
     * Sólo cuenta la porción de los medios elegidos: Transferencia $1.210 + Debito $1.210 (no
     * elegido) deja $1.000 de base elegible = 1 punto, y ese monto queda en el lote.
     *
     * @group puntos
     * @test
     */
    public function test_solo_cuenta_la_porcion_de_los_medios_elegidos()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $venta = $this->vender_de_contado([
            [self::TRANSFERENCIA, self::MITAD_VENTA],
            [self::DEBITO, self::MITAD_VENTA],
        ]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(1, (float) $lote->puntos, self::DELTA, 'Sólo la mitad cobrada con un medio elegido suma: 1 punto.');
        $this->assertEqualsWithDelta(
            1000,
            (float) $lote->monto_base,
            self::DELTA,
            'El monto_base del lote es la parte de la base que corresponde a los medios elegidos.'
        );
        $this->assertEqualsWithDelta(1, $this->saldo_de_puntos($cliente), self::DELTA);
    }
}
