<?php

namespace Tests\Feature\Puntos;

use App\Models\SistemaDePuntos;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 27 — CA6: COMPATIBILIDAD. Con el filtro apagado todo funciona como hoy.
 *
 * Es la parte del cambio que más clientes tocaría si saliera mal: todos los comercios con
 * `puntos_clientes` arrancan con el filtro apagado y no pueden notar nada. Lo que se fija:
 *
 *   - Con el filtro apagado el medio de pago no cuenta, aunque el programa tenga medios y tasas
 *     propias cargados: una venta cobrada con un medio "no elegido" suma como siempre.
 *   - La cuenta corriente sigue sumando al pagarse entera (el flujo del archivo 2).
 *   - No se crea ninguna fila en `puntos_reglas_de_venta`: sin filtro no hay regla que congelar.
 *   - Un programa que NUNCA prendió el filtro (`filtro_medio_de_pago_desde` null) no consulta
 *     esa tabla ni una sola vez: el costo nuevo, para quien no lo usa, es cero.
 *   - Una venta de cuenta corriente creada ANTES de prender el filtro conserva el camino viejo
 *     (suma al pagarse entera): la historia no se reescribe.
 *
 * Los números son los de siempre: $2.420 con IVA 21% = $2.000 de base = 2 puntos a 1 por tramo.
 */
class Compatibilidad_filtro_apagado_Test extends PuntosPorMedioDePagoTestCase
{
    /**
     * Con el filtro apagado y medios cargados, la venta de contado cobrada con un medio que NO
     * está entre los elegidos suma como hoy, y la tasa propia de un medio elegido se ignora.
     *
     * @group puntos
     * @test
     */
    public function test_con_filtro_apagado_un_medio_no_elegido_suma_como_hoy()
    {
        $this->dar_extencion();

        // Programa con los medios de Masquito cargados pero el filtro APAGADO.
        $this->crear_programa_por_el_abm(0, self::MEDIOS_DE_MASQUITO);

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $con_debito   = $this->vender_de_contado([[self::DEBITO, self::TOTAL_VENTA]]);
        $con_efectivo = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]]);

        $this->assertEqualsWithDelta(2, $this->puntos_de_la_venta($con_debito), self::DELTA, 'Sin filtro, Debito suma como hoy: 2 puntos.');
        $this->assertEqualsWithDelta(
            2,
            $this->puntos_de_la_venta($con_efectivo),
            self::DELTA,
            'Sin filtro la tasa propia de Efectivo no rige: suma con la tasa del programa (2 puntos, no 4).'
        );
        $this->assertEqualsWithDelta(4, $this->saldo_de_puntos($cliente), self::DELTA);

        // Sin filtro no se congela ninguna regla.
        $this->assertEquals(0, $this->reglas_de_la_venta($con_debito->id), 'Con el filtro apagado no se crea regla por venta.');
        $this->assertEquals(0, $this->reglas_de_la_venta($con_efectivo->id));
    }

    /**
     * Con el filtro apagado, la venta de cuenta corriente suma 0 al emitirse y suma al pagarse
     * entera (el flujo actual), sin importar los medios ni las tasas cargadas.
     *
     * @group puntos
     * @test
     */
    public function test_con_filtro_apagado_la_cuenta_corriente_suma_al_pagarse_entera()
    {
        $this->dar_extencion();
        $this->crear_programa_por_el_abm(0, self::MEDIOS_DE_MASQUITO);

        $cliente = $this->cliente_de_cuenta_corriente();

        $venta = $this->vender_a_cuenta_corriente();

        $this->assertCount(0, $this->movimientos_de_la_venta($venta), 'La venta de cuenta corriente no suma al emitirse.');

        // Un pago parcial tampoco: es todo o nada, como hoy.
        $this->pagar($cliente, 1000, 0)->assertStatus(201);

        $this->assertCount(0, $this->movimientos_de_la_venta($venta), 'Un pago parcial no suma.');

        // El pago que la salda: suma por el flujo de siempre.
        $this->pagar($cliente, self::TOTAL_VENTA - 1000, 0)->assertStatus(201);

        $this->assertEquals('pagado', $this->debito_de_la_venta($venta)->fresh()->status);
        $this->assertEqualsWithDelta(
            2,
            $this->puntos_de_la_venta($venta),
            self::DELTA,
            'Con el filtro apagado la venta de cuenta corriente suma al pagarse entera: $2.000 = 2 puntos.'
        );
        $this->assertEqualsWithDelta(2, $this->saldo_de_puntos($cliente), self::DELTA);
        $this->assertEquals(0, $this->reglas_de_la_venta($venta->id), 'Con el filtro apagado no se crea regla por venta.');
    }

    /**
     * 🔴 El costo cero: un programa que nunca prendió el filtro (`filtro_medio_de_pago_desde` null)
     * no toca `puntos_reglas_de_venta` ni el pivot de medios en TODO el flujo (alta de contado,
     * alta de cuenta corriente, pagos y el recálculo de la cuenta), pero sigue otorgando los puntos
     * de siempre. Es el mismo criterio de los archivos 11 y 21 para la extensión.
     *
     * Hoy pasa en verde (las tablas ni existen): es una guarda de regresión del gate barato.
     *
     * @group puntos
     * @test
     */
    public function test_con_filtro_nunca_usado_no_se_consulta_la_tabla_de_reglas()
    {
        $this->dar_extencion();

        // Programa por el ABM SIN las claves nuevas: el filtro nunca se prendió.
        $sistema = $this->crear_programa_por_el_abm();

        $cliente_contado = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);
        $cliente_cuenta  = $this->cliente_de_cuenta_corriente();

        // Se mide recién desde acá: el log sólo ve el flujo de ventas y pagos, no la configuración.
        DB::enableQueryLog();
        DB::flushQueryLog();

        $contado = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]]);
        $cuenta  = $this->vender_a_cuenta_corriente();

        $this->pagar($cliente_cuenta, 1000, 1)->assertStatus(201);
        $this->pagar($cliente_cuenta, self::TOTAL_VENTA - 1000, 0)->assertStatus(201);

        $consultas = [];

        foreach (DB::getQueryLog() as $consulta) {

            foreach (['puntos_reglas_de_venta', 'current_acount_payment_method_sistema_de_puntos'] as $tabla) {

                if (stripos($consulta['query'], $tabla) !== false) {
                    $consultas[] = $consulta['query'];
                    break;
                }
            }
        }

        DB::disableQueryLog();

        $this->assertCount(
            0,
            $consultas,
            'Un programa que nunca usó el filtro no puede consultar las tablas nuevas: '.implode(' | ', $consultas)
        );

        // Y los puntos siguen siendo los de siempre (si no, la guarda no mide nada).
        $this->assertEqualsWithDelta(2, $this->puntos_de_la_venta($contado), self::DELTA);
        $this->assertEqualsWithDelta(2, $this->puntos_de_la_venta($cuenta), self::DELTA);
        $this->assertEqualsWithDelta(2, $this->saldo_de_puntos($cliente_contado), self::DELTA);
        $this->assertEqualsWithDelta(2, $this->saldo_de_puntos($cliente_cuenta), self::DELTA);
        $this->assertNull(SistemaDePuntos::find($sistema->id)->filtro_medio_de_pago_desde);
    }

    /**
     * Una venta de cuenta corriente creada ANTES de prender el filtro conserva la regla vieja: al
     * pagarse entera suma como hoy (histórica protegida). Una venta igual creada DESPUÉS de
     * prenderlo, pagada de la misma forma, no suma.
     *
     * @group puntos
     * @test
     */
    public function test_venta_creada_antes_de_prender_el_filtro_conserva_la_regla_vieja()
    {
        $this->dar_extencion();

        // Programa con los medios cargados y el filtro APAGADO.
        $sistema = $this->crear_programa_por_el_abm(0, self::MEDIOS_DE_MASQUITO);

        $cliente = $this->cliente_de_cuenta_corriente();

        // La venta histórica: a cuenta corriente, sin pagar, creada antes de prender el filtro.
        $historica = $this->vender_a_cuenta_corriente();

        // Un minuto después el comercio prende el filtro: desde esa fecha las ventas nacen con regla.
        $this->avanzar_reloj(60);

        $this->editar_programa_por_el_abm($sistema, 1, self::MEDIOS_DE_MASQUITO)->assertStatus(200);

        $this->assertEquals(1, (int) $this->fila_del_programa($sistema->id)['filtrar_por_medio_de_pago']);

        // La nueva: la misma venta a cuenta corriente, ya con el filtro prendido.
        $nueva = $this->vender_a_cuenta_corriente();

        // Se paga todo lo que se debe (las dos ventas) con Efectivo, un medio elegido.
        $this->pagar($cliente, self::TOTAL_VENTA * 2, 0)->assertStatus(201);

        $this->assertEquals('pagado', $this->debito_de_la_venta($historica)->fresh()->status);
        $this->assertEquals('pagado', $this->debito_de_la_venta($nueva)->fresh()->status);

        $this->assertEqualsWithDelta(
            2,
            $this->puntos_de_la_venta($historica),
            self::DELTA,
            'La venta creada antes de prender el filtro conserva el camino viejo: suma al pagarse entera.'
        );
        $this->assertEquals(0, $this->reglas_de_la_venta($historica->id), 'La venta histórica no tiene regla aplicada.');

        $this->assertCount(
            0,
            $this->movimientos_de_la_venta($nueva),
            'La venta creada con el filtro prendido, toda a cuenta corriente, no suma aunque se pague entera.'
        );
        $this->assertEqualsWithDelta(2, $this->saldo_de_puntos($cliente), self::DELTA);
    }
}
