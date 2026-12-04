<?php

namespace Tests\Feature\CuentasPorUnidad;

use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Models\CreditAccount;

/**
 * Cuentas por unidad (c3) - el tablero de unidades de negocio suma la deuda de clientes por unidad (plan §6: CA13).
 *
 * Escenario: el de CA2 (Fabrica 700, Local 500) + otro cliente con una cuenta de 250.000 sin movimientos (saldo anterior a la
 * extension: cae en "Sin unidad") + un cliente en dolares con una venta de US$ 300 en Local Centro. El consolidado sigue siendo
 * la suma de `credit_accounts.saldo` de los clientes.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Tablero_deuda_por_unidad_Test extends CuentasPorUnidadTestCase
{
    /**
     * CA13: `GET api/business-units/dashboard?desde=2026-11-01&hasta=2026-11-30` -> Fabrica `deuda_clientes_pesos` 700, Local 500,
     * `sin_unidad` 250.000 y consolidado 251.200 = suma de las filas = suma de `credit_accounts.saldo` de los clientes en pesos;
     * Local `deuda_clientes_dolares` 300 y consolidado en dolares 300.
     *
     * @group cuentas-por-unidad
     * @test
     */
    public function test_deuda_por_unidad_251200()
    {
        $this->armar_escenario();

        $this->cobrar_ok($this->e['cuenta'], 300, $this->e['caja_fabrica'], self::FECHA_COBRO, ['business_unit_id' => $this->e['unidad_fabrica']]);

        /* Otro cliente con 250.000 de saldo anterior, sin ningun movimiento. */
        $this->crear_deuda_de_cliente(250000, 1);

        /* Cliente en dolares: una venta de US$ 300 en Local Centro (venta insertada, debito sembrado y cadena recalculada). */
        list($cliente_usd, $cuenta_pesos_usd) = $this->cliente_con_cuenta($this->usuario()->id, 'Cliente en dolares');

        $cuenta_usd = CreditAccount::where('model_name', 'client')->where('model_id', $cliente_usd->id)->where('moneda_id', 2)->first();

        $this->assertNotNull($cuenta_usd, 'Precondicion: el cliente tiene su cuenta en dolares.');

        $venta_usd = $this->insertar_venta($this->e['sucursal_local']->id, 300, '2026-11-07');

        $this->movimiento($cuenta_usd, [
            'sale_id'    => $venta_usd,
            'detalle'    => 'Venta en dolares',
            'debe'       => 300,
            'status'     => 'sin_pagar',
            'moneda_id'  => 2,
            'created_at' => '2026-11-07 12:00:00',
        ]);

        CurrentAcountHelper::checkSaldos($cuenta_usd->id);

        $tablero = $this->pedir_tablero()->assertStatus(200)->json();

        $fabrica = $this->fila_de($tablero, 'Fábrica');
        $local = $this->fila_de($tablero, 'Local');

        $this->assertNotNull($fabrica);
        $this->assertNotNull($local);

        $this->assertArrayHasKey('deuda_clientes_pesos', $fabrica, 'Cada fila por unidad trae la deuda de clientes en pesos.');
        $this->assertArrayHasKey('deuda_clientes_dolares', $fabrica);

        $this->assertEqualsWithDelta(700, $fabrica['deuda_clientes_pesos'], self::CENTAVO, 'Fabrica');
        $this->assertEqualsWithDelta(500, $local['deuda_clientes_pesos'], self::CENTAVO, 'Local');
        $this->assertEqualsWithDelta(250000, $tablero['sin_unidad']['deuda_clientes_pesos'], self::CENTAVO, 'Sin unidad');
        $this->assertEqualsWithDelta(251200, $tablero['consolidado']['deuda_clientes_pesos'], self::CENTAVO, 'Consolidado en pesos');

        $this->assertEqualsWithDelta(0, $fabrica['deuda_clientes_dolares'], self::CENTAVO);
        $this->assertEqualsWithDelta(300, $local['deuda_clientes_dolares'], self::CENTAVO, 'Local en dolares');
        $this->assertEqualsWithDelta(0, $tablero['sin_unidad']['deuda_clientes_dolares'], self::CENTAVO);
        $this->assertEqualsWithDelta(300, $tablero['consolidado']['deuda_clientes_dolares'], self::CENTAVO, 'Consolidado en dolares');

        /* El consolidado es la suma de las filas y la suma de credit_accounts.saldo de los clientes del dueño. */
        $suma_filas = $fabrica['deuda_clientes_pesos'] + $local['deuda_clientes_pesos'] + $tablero['sin_unidad']['deuda_clientes_pesos'];

        $this->assertEqualsWithDelta($tablero['consolidado']['deuda_clientes_pesos'], $suma_filas, self::CENTAVO, 'Consolidado = suma de las filas');

        $suma_cuentas = (float) CreditAccount::where('user_id', $this->usuario()->id)->where('model_name', 'client')->where('moneda_id', 1)->sum('saldo');

        $this->assertEqualsWithDelta($suma_cuentas, $tablero['consolidado']['deuda_clientes_pesos'], self::CENTAVO, 'Consolidado = suma de credit_accounts.saldo de clientes en pesos');
    }
}
