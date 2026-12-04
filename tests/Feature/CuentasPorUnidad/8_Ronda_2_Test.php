<?php

namespace Tests\Feature\CuentasPorUnidad;

use App\Models\CurrentAcount;
use Illuminate\Support\Facades\DB;

/**
 * Cuentas por unidad (c3) - RONDA 2 (hallazgos de la revision independiente).
 *
 *  1. Historia previa: al prender la extension, la unidad de una venta o compra VIEJA no se deduce de su sucursal (los cobros
 *     viejos no tienen unidad y quedarian descuadrados: Principal +1.000 / Sin unidad -1.000 en un cliente que debia 0). Lo
 *     anterior a la primera unidad de negocio del dueño queda en "Sin unidad" salvo que la fila tenga la unidad grabada.
 *  2. Extension apagada: la imputacion vuelve a FIFO para todos los cobros, aunque tengan unidad grabada.
 *  3. Cheque emitido rechazado por el proveedor: la nota de debito hereda la unidad del pago de origen.
 *  4. Costo en Vender con extension: la re-imputacion no se dispara por el solo hecho de haber un cobro con unidad; solo si
 *     ese cobro quedo con SOBRANTE (el unico caso en que una venta nueva de su unidad lo necesita).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 *
 * @group cuentas-por-unidad
 */
class Ronda_2_Test extends CuentasPorUnidadTestCase
{
    /**
     * Ronda 2, punto 1: venta 1.000 y cobro 1.000 SIN extension; se prende multiempresa -> la cuenta que debia 0 sigue en 0 en
     * todas las filas (Principal 0, sin unidad 0). Una venta NUEVA de 500 en una sucursal de Principal -> Principal 500. El
     * tablero (deuda por unidad) dice lo mismo.
     *
     * @test
     */
    public function test_historia_previa_no_descuadra_al_prender_la_extension()
    {
        $this->assert_esquema_cc();

        $this->quitar_extension_multiempresa();

        $this->en_fecha('2026-11-01');

        $sucursal = $this->sucursal();
        $caja = $this->crear_caja_abierta('Caja historia');
        $articulo = $this->articulo_con_costo('zz Articulo historia', 10, 100000);

        list($cliente, $cuenta) = $this->cliente_con_cuenta($this->usuario()->id, 'Cliente con historia');

        $this->vender($cliente, $sucursal, 1000, '2026-11-01', $articulo);
        $this->cobrar_ok($cuenta, 1000, $caja, '2026-11-02');

        $this->assert_cadena_cierra($cuenta->id, 'Historia sin extension');

        /* Se prende la extension unos dias despues: la primera lectura crea "Principal" con todas las sucursales. */
        $this->en_fecha('2026-11-05');

        $this->dar_extension_multiempresa();

        $cuerpo = $this->assert_saldos($cuenta->id, ['Principal' => 0, 'sin_unidad' => 0, 'consolidado' => 0], 'Historia previa');

        $this->assertCount(1, $cuerpo['unidades'], 'Solo existe la unidad Principal.');

        $tablero = $this->pedir_tablero('2026-11-01', '2026-11-30')->assertStatus(200)->json();

        $principal = $this->fila_de($tablero, 'Principal');

        $this->assertNotNull($principal, 'Precondicion: el tablero trae Principal.');
        $this->assertEqualsWithDelta(0, $principal['deuda_clientes_pesos'], self::CENTAVO, 'Tablero: Principal sin deuda de la historia.');
        $this->assertEqualsWithDelta(0, $tablero['sin_unidad']['deuda_clientes_pesos'], self::CENTAVO, 'Tablero: Sin unidad en 0.');
        $this->assertEqualsWithDelta(0, $tablero['consolidado']['deuda_clientes_pesos'], self::CENTAVO, 'Tablero: consolidado en 0.');

        /* Una venta nueva (posterior a la activacion) si va a la unidad de su sucursal. */
        $this->vender($cliente, $sucursal, 500, '2026-11-06', $articulo);

        $this->assert_saldos($cuenta->id, ['Principal' => 500, 'sin_unidad' => 0, 'consolidado' => 500], 'Venta nueva en Principal');

        $tablero = $this->pedir_tablero('2026-11-01', '2026-11-30')->assertStatus(200)->json();

        $this->assertEqualsWithDelta(500, $this->fila_de($tablero, 'Principal')['deuda_clientes_pesos'], self::CENTAVO, 'Tablero: Principal 500.');
        $this->assertEqualsWithDelta(0, $tablero['sin_unidad']['deuda_clientes_pesos'], self::CENTAVO);
    }

    /**
     * Ronda 2, punto 2: cobro de 1.200 en Fabrica (V-A pagada, V-B sin pagar); se QUITA la extension; cobro de 300 sin unidad;
     * "Chequear saldos" re-imputa como siempre (FIFO para todos): V-B queda pagada (el cobro de Fabrica ya no se limita a su
     * unidad).
     *
     * @test
     */
    public function test_extension_apagada_vuelve_a_fifo()
    {
        $this->armar_escenario();

        $this->cobrar_ok($this->e['cuenta'], 1200, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $this->e['unidad_fabrica']]);

        $debito_a = $this->debito_de($this->e['venta_a']);
        $debito_b = $this->debito_de($this->e['venta_b']);

        $this->assert_imputacion($debito_a, 'pagado', 1000, 'Precondicion: V-A pagada por el cobro de Fabrica');
        $this->assert_imputacion($debito_b, 'sin_pagar', 0, 'Precondicion: V-B sin tocar');

        $this->quitar_extension_multiempresa();

        $this->cobrar_ok($this->e['cuenta'], 300, $this->e['caja_fabrica'], '2026-11-04');

        $this->getJson('api/check-saldos/'.$this->e['cuenta']->id)->assertStatus(200);

        $this->assert_imputacion($debito_b, 'pagado', 500, 'Sin la extension, V-B (la mas vieja) la salda FIFO el cobro de 1.200');
        $this->assert_imputacion($debito_a, 'pagado', 1000, 'Sin la extension, V-A queda pagada con lo que sobra mas el cobro de 300');
        $this->assert_cadena_cierra($this->e['cuenta']->id, 'Extension apagada');
    }

    /**
     * Ronda 2, punto 3: un pago a proveedor de Fabrica con cheque propio; el proveedor lo rechaza -> la nota de debito que devuelve
     * la deuda hereda la unidad Fabrica y el saldo de Fabrica vuelve a 800.
     *
     * @test
     */
    public function test_nota_de_debito_del_cheque_rechazado_hereda_la_unidad()
    {
        $this->armar_escenario();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor cheque unidad');
        $cuenta = $this->cuenta_corriente_de('provider', $proveedor->id);

        $this->sembrar_compra_a_cuenta($proveedor, $this->e['sucursal_fabrica'], 800, '2026-11-02');

        $this->en_fecha(self::FECHA_COBRO);

        $pago = $this->cobrar_ok($cuenta, 300, null, self::FECHA_COBRO, [
            'business_unit_id'               => $this->e['unidad_fabrica'],
            'current_acount_payment_methods' => [$this->fila_de_cheque(300, 'UNI-300')],
        ]);

        $this->assert_saldos($cuenta->id, ['Fábrica' => 500, 'Local' => 0, 'sin_unidad' => 0, 'consolidado' => 500], 'Precondicion: pago con cheque');

        $cheque = \App\Models\Cheque::where('current_acount_id', $pago->id)->where('tipo', 'emitido')->first();

        $this->assertNotNull($cheque, 'Precondicion: el pago dejo un cheque emitido.');

        $this->en_fecha('2026-11-05');

        $respuesta = $this->putJson('api/cheque/rechazar-por-proveedor', ['cheque_id' => $cheque->id]);

        $respuesta->assertStatus(200);

        $nota = CurrentAcount::find((int) $respuesta->json('nota_debito.id'));

        $this->assertNotNull($nota, 'Precondicion: se cargo la nota de debito.');
        $this->assertSame($this->e['unidad_fabrica'], (int) $nota->business_unit_id, 'La nota hereda la unidad del pago de origen.');

        $this->assert_saldos($cuenta->id, ['Fábrica' => 800, 'Local' => 0, 'sin_unidad' => 0, 'consolidado' => 800], 'La deuda vuelve a Fabrica');
    }

    /**
     * Ronda 2, punto 4: con la extension, una cuenta con 200 pagos (uno con unidad, ya imputado del todo) y saldo previo deudor:
     * la venta nueva NO dispara la re-imputacion (ningun borrado de `pagado_por`). Y el caso con SOBRANTE sigue disparandola
     * (CA4): ver el test de aceptacion.
     *
     * @test
     */
    public function test_vender_con_extension_no_reimputa_por_un_cobro_con_unidad_ya_imputado()
    {
        $this->assert_esquema_cc();

        $this->dar_extension_multiempresa();

        $this->en_fecha('2026-11-01');

        $sucursal = $this->sucursal();
        $caja = $this->crear_caja_abierta('Caja volumen');
        $articulo = $this->articulo_con_costo('zz Articulo volumen', 10, 100000);

        $unidad = $this->crear_unidad('Fábrica', [$sucursal->id], [$caja->id]);

        list($cliente, $cuenta) = $this->cliente_con_cuenta($this->usuario()->id, 'Cliente con 200 pagos');

        $this->vender($cliente, $sucursal, 5000, '2026-11-01', $articulo);

        /* El cobro con unidad: queda imputado del todo (hay deuda de sobra), sin sobrante. */
        $this->cobrar_ok($cuenta, 100, $caja, '2026-11-02', ['business_unit_id' => $unidad['id']]);

        /* 199 cobros sembrados sin unidad (con su imputacion al dia): la cuenta tiene 200 pagos y sigue debiendo. */
        for ($i = 0; $i < 199; $i++) {
            $this->movimiento($cuenta, ['haber' => 1, 'detalle' => 'Pago sembrado '.$i, 'created_at' => '2026-11-02 12:'.str_pad((string) intdiv($i, 60), 2, '0', STR_PAD_LEFT).':'.str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT)]);
        }

        \App\Http\Controllers\Helpers\CurrentAcountHelper::check_saldos_y_pagos($cuenta->id);

        $saldo_previo = (float) DB::table('credit_accounts')->where('id', $cuenta->id)->value('saldo');

        $this->assertGreaterThan(0, $saldo_previo, 'Precondicion: saldo previo deudor.');

        /* Primera venta (cache fria) y segunda (cache tibia): ninguna re-imputa. */
        foreach (['2026-11-03', '2026-11-04'] as $fecha) {

            $consultas = $this->sql_de(function () use ($cliente, $sucursal, $articulo, $fecha) {
                $this->vender($cliente, $sucursal, 300, $fecha, $articulo);
            });

            $this->assertGreaterThan(50, count($consultas), 'El listener vio la venta.');
            $this->assertCount(0, $this->sentencias_que_tocan($consultas, 'delete from .pagado_por'), 'La venta del '.$fecha.' no re-imputa la cuenta.');
        }

        $this->assert_cadena_cierra($cuenta->id, 'Cuenta con 200 pagos');
    }
}
