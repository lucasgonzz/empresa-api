<?php

namespace Tests\Feature\CuentasPorUnidad;

use Illuminate\Support\Facades\DB;

/**
 * Cuentas por unidad (c3) - nota de credito, nota de debito, saldo inicial y cobro con unidad (plan §6: CA7 y CA8).
 *
 * Los movimientos que no tienen documento con sucursal (cobros, NC, ND, saldo inicial) graban su unidad; una unidad ajena o un
 * dueño sin la extension se rechaza con 422 y sin escribir nada.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Movimientos_manuales_con_unidad_Test extends CuentasPorUnidadTestCase
{
    /**
     * Las cuatro operaciones con una unidad dada, para probar el mismo rechazo en todas. Para el saldo inicial usa una cuenta
     * vacia (la de otro cliente).
     *
     * @param int $unidad_id
     * @return array  [nombre => TestResponse]
     */
    protected function las_cuatro_con_unidad($unidad_id)
    {
        list($cliente_vacio, $cuenta_vacia) = $this->cliente_con_cuenta($this->usuario()->id, 'Cliente sin movimientos');

        $this->en_fecha(self::FECHA_COBRO);

        return [
            'pago'          => $this->cobrar($this->e['cuenta'], 100, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $unidad_id]),
            'nota_credito'  => $this->nota_de_credito($this->e['cuenta'], 100, self::FECHA_COBRO, ['business_unit_id' => $unidad_id]),
            'nota_debito'   => $this->nota_de_debito($this->e['cuenta'], 50, self::FECHA_COBRO, ['business_unit_id' => $unidad_id]),
            'saldo_inicial' => $this->saldo_inicial_de($cuenta_vacia, 2000, ['business_unit_id' => $unidad_id]),
        ];
    }

    /**
     * CA7: una unidad de OTRO dueño en pago, NC, ND o saldo inicial -> 422 "La unidad de negocio elegida no es de este negocio."
     * y nada escrito.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_unidad_ajena_422()
    {
        $this->armar_escenario();

        $otro = $this->otro_duenio();
        $unidad_ajena = $this->unidad_de_otro_duenio($otro->id);

        $antes = $this->foto_de_escrituras();

        foreach ($this->las_cuatro_con_unidad($unidad_ajena) as $nombre => $respuesta) {
            $respuesta->assertStatus(422);
            $this->assertSame(self::MSG_UNIDAD_AJENA, $respuesta->json('message'), 'Operacion: '.$nombre);
        }

        $this->assertSame($antes, $this->foto_de_escrituras(), 'Ninguna de las cuatro escribio nada.');

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 1000, 'Local' => 500, 'sin_unidad' => 0, 'consolidado' => 1500], 'CA7 ajena');
    }

    /**
     * CA7: si el dueño no tiene `multiempresa`, mandar una unidad (aunque sea suya) tambien es 422 y no escribe nada.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_sin_extension_422()
    {
        $this->armar_escenario();

        $this->quitar_extension_multiempresa();

        $antes = $this->foto_de_escrituras();

        foreach ($this->las_cuatro_con_unidad($this->e['unidad_fabrica']) as $nombre => $respuesta) {
            $respuesta->assertStatus(422);
            $this->assertSame(self::MSG_UNIDAD_AJENA, $respuesta->json('message'), 'Operacion: '.$nombre);
        }

        $this->assertSame($antes, $this->foto_de_escrituras(), 'Ninguna de las cuatro escribio nada.');
    }

    /**
     * CA8: sobre el cobro de 300 en Fabrica (CA2): NC de 100 en Local -> Local 400 y queda imputada a V-B (no a V-A); ND de 50
     * en Fabrica -> Fabrica 750; consolidado 1.150 = credit_accounts.saldo. Y el saldo inicial de 2.000 en Local sobre una cuenta
     * vacia de otro cliente -> Local 2.000, consolidado 2.000.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_nc_nd_y_saldo_inicial()
    {
        $this->armar_escenario();

        $this->cobrar_ok($this->e['cuenta'], 300, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $this->e['unidad_fabrica']]);

        $debito_a = $this->debito_de($this->e['venta_a']);
        $debito_b = $this->debito_de($this->e['venta_b']);

        /* NC de 100 en Local. */
        $respuesta_nc = $this->nota_de_credito($this->e['cuenta'], 100, '2026-11-04', ['business_unit_id' => $this->e['unidad_local']]);

        $respuesta_nc->assertStatus(201);

        $nc_id = (int) $respuesta_nc->json('current_acount.id');

        $this->assertSame($this->e['unidad_local'], (int) DB::table('current_acounts')->where('id', $nc_id)->value('business_unit_id'), 'La NC graba su unidad.');

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 700, 'Local' => 400, 'sin_unidad' => 0, 'consolidado' => 1100], 'CA8 NC');

        $this->assertEquals([[(int) $debito_b->id, 100.0]], $this->imputaciones_de($nc_id), 'La NC de Local se imputa a V-B y no a V-A.');
        $this->assert_imputacion($debito_b, 'pagandose', 100, 'CA8 V-B tras la NC');
        $this->assert_imputacion($debito_a, 'pagandose', 300, 'CA8 V-A solo conserva el cobro de Fabrica');

        /* ND de 50 en Fabrica. */
        $respuesta_nd = $this->nota_de_debito($this->e['cuenta'], 50, '2026-11-05', ['business_unit_id' => $this->e['unidad_fabrica']]);

        $respuesta_nd->assertStatus(201);

        $nd_id = (int) $respuesta_nd->json('current_acount.id');

        $this->assertSame($this->e['unidad_fabrica'], (int) DB::table('current_acounts')->where('id', $nd_id)->value('business_unit_id'), 'La ND graba su unidad.');

        $this->assert_saldos($this->e['cuenta']->id, ['Fábrica' => 750, 'Local' => 400, 'sin_unidad' => 0, 'consolidado' => 1150], 'CA8 ND');

        /* Saldo inicial de 2.000 en Local, sobre una cuenta vacia de otro cliente. */
        list($cliente_vacio, $cuenta_vacia) = $this->cliente_con_cuenta($this->usuario()->id, 'Cliente con saldo inicial');

        $this->en_fecha('2026-11-06');

        $respuesta_si = $this->saldo_inicial_de($cuenta_vacia, 2000, ['business_unit_id' => $this->e['unidad_local']]);

        $respuesta_si->assertStatus(201);

        $this->assert_saldos($cuenta_vacia->id, ['Fábrica' => 0, 'Local' => 2000, 'sin_unidad' => 0, 'consolidado' => 2000], 'CA8 saldo inicial');
    }
}
