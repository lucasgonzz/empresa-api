<?php

namespace Tests\Feature\CuentasPorUnidad;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cuentas por unidad (c3) - RONDA 4: la fecha de activacion vive en la BASE (`users.multiempresa_desde`), no en la cache.
 *
 * Cada actualizacion de cliente corre `cache:clear` y se puede borrar la unidad mas vieja si quedan dos: con la fecha en cache, el
 * corte saltaba a la segunda unidad y "Chequear saldos" des-imputaba ventas ya cobradas. Se graba una sola vez, al crearse la
 * primera unidad, y nunca se mueve hacia adelante.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 *
 * @group cuentas-por-unidad
 */
class Ronda_4_Test extends CuentasPorUnidadTestCase
{
    /**
     * Sonda 4b: la unidad A nace el 01/11 y la unidad B (con la sucursal de Fabrica) el 10/11; la venta V-A de Fabrica es del 05/11
     * (despues de la activacion) y el cobro de 1.000 de la unidad B la salda. Se borra la unidad A y se vacia la cache (como el
     * deploy): "Chequear saldos" deja V-A pagada y Fabrica en 0 (el corte sigue siendo el del 01/11).
     *
     * @test
     */
    public function test_vaciar_la_cache_y_borrar_la_unidad_mas_vieja_no_des_imputa()
    {
        $this->assert_esquema_cc();
        $this->assertTrue(\Schema::hasColumn('users', 'multiempresa_desde'), 'Falta la columna users.multiempresa_desde (migracion de la ronda 4).');

        $this->dar_extension_multiempresa();

        $this->en_fecha('2026-11-01');
        $unidad_a = $this->crear_unidad('Principal', [$this->crear_sucursal('Sucursal A')->id]);

        $fabrica = $this->crear_sucursal('Depósito Fábrica');
        $caja = $this->crear_caja_abierta('Caja Fábrica');
        $articulo = $this->articulo_con_costo('zz Articulo ronda 4', 10, 100000);
        list($cliente, $cuenta) = $this->cliente_con_cuenta($this->usuario()->id, 'Juan');

        $venta = $this->vender($cliente, $fabrica, 1000, '2026-11-05', $articulo);

        $this->en_fecha('2026-11-10');
        $unidad_b = $this->crear_unidad('Fábrica', [$fabrica->id], [$caja->id]);

        $this->cobrar_ok($cuenta, 1000, $caja, '2026-11-11', ['business_unit_id' => $unidad_b['id']]);

        $debito = $this->debito_de($venta);

        $this->assert_imputacion($debito, 'pagado', 1000, 'Precondicion: V-A pagada por el cobro de Fabrica');
        $this->assert_saldos($cuenta->id, ['Fábrica' => 0, 'sin_unidad' => 0, 'consolidado' => 0], 'Precondicion');

        $this->deleteJson('api/business-units/'.$unidad_a['id'])->assertStatus(200);

        Cache::flush();
        $this->olvidar_el_gate_de_multiempresa();

        $this->getJson('api/check-saldos/'.$cuenta->id)->assertStatus(200);

        $this->assert_imputacion($debito, 'pagado', 1000, 'Tras vaciar la cache y borrar la unidad mas vieja, V-A sigue pagada');
        $this->assert_saldos($cuenta->id, ['Fábrica' => 0, 'sin_unidad' => 0, 'consolidado' => 0], 'Fabrica sigue en 0');
    }

    /**
     * Sonda 4: borrar la unidad mas vieja SIN haber leido saldos antes no corre el corte: la fecha se grabo al crear la primera unidad.
     * Y con datos previos (la columna vacia y las unidades ya creadas) se completa con la mas vieja antes de borrar.
     *
     * @test
     */
    public function test_la_fecha_se_graba_al_crear_la_primera_unidad_y_no_se_mueve()
    {
        $this->assert_esquema_cc();

        $this->dar_extension_multiempresa();

        $this->en_fecha('2026-11-01');
        $primera = $this->crear_unidad('Primera', [$this->crear_sucursal('Sucursal uno')->id]);

        $this->assertSame('2026-11-01 10:00:00', (string) DB::table('users')->where('id', $this->usuario()->id)->value('multiempresa_desde'), 'Se grabo al crear la primera unidad.');

        $this->en_fecha('2026-11-10');
        $segunda = $this->crear_unidad('Segunda', [$this->crear_sucursal('Sucursal dos')->id]);

        $this->assertSame('2026-11-01 10:00:00', (string) DB::table('users')->where('id', $this->usuario()->id)->value('multiempresa_desde'), 'La segunda unidad no la mueve.');

        list($cliente, $cuenta) = $this->cliente_con_cuenta($this->usuario()->id, 'Cliente fecha');

        $this->deleteJson('api/business-units/'.$primera['id'])->assertStatus(200);

        $this->assertTrue(Carbon::parse($this->pedir_saldos($cuenta->id)->json('activa_desde'))->eq(Carbon::parse('2026-11-01 10:00:00')), 'Borrar la primera sin haber leido saldos no corre el corte.');

        /* Datos previos: columna vacia con unidades ya creadas; se completa con la mas vieja ANTES de borrar. */
        $tercera = $this->crear_unidad('Tercera', [$this->crear_sucursal('Sucursal tres')->id]);

        DB::table('users')->where('id', $this->usuario()->id)->update(['multiempresa_desde' => null]);

        $this->deleteJson('api/business-units/'.$segunda['id'])->assertStatus(200);

        $this->assertSame('2026-11-10 10:00:00', (string) DB::table('users')->where('id', $this->usuario()->id)->value('multiempresa_desde'), 'Con la columna vacia se completa con la unidad mas vieja que habia al borrar.');
    }

    /**
     * Un dueño con Principal y la columna vacia (datos previos): el alta de otra unidad NO graba su propia fecha; la fecha queda en la de
     * Principal.
     *
     * @test
     */
    public function test_el_alta_de_una_unidad_no_adelanta_la_fecha_de_activacion()
    {
        $this->assert_esquema_cc();

        $this->dar_extension_multiempresa();

        $this->en_fecha('2026-11-01');
        $this->crear_unidad('Principal', [$this->crear_sucursal('Sucursal uno')->id]);

        DB::table('users')->where('id', $this->usuario()->id)->update(['multiempresa_desde' => null]);

        $this->en_fecha('2026-11-10');
        $this->crear_unidad('Otra', [$this->crear_sucursal('Sucursal dos')->id]);

        $this->assertSame('2026-11-01 10:00:00', (string) DB::table('users')->where('id', $this->usuario()->id)->value('multiempresa_desde'), 'La fecha queda en la de Principal, no en la de la unidad nueva.');
    }
}
