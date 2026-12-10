<?php

namespace Tests\Feature\FacturarATerceros;

use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión facturar-a-terceros (CA4) — la deuda sigue siendo del cliente.
 *
 * ─── Qué se pide ──────────────────────────────────────────────────────────────────────────────
 *
 * «La cuenta corriente y los reportes de Juan no cambian por facturar a un tercero. Sólo cambia el receptor
 * fiscal.» La venta conserva `client_id = Juan` y su movimiento de cuenta corriente sale de la VENTA, no del
 * ticket: facturar a Empresa X no crea ni cambia movimientos, no toca el saldo de Juan, no modifica la venta y
 * no crea ningún `Client` con el CUIT del tercero (el tercero vive en su propia tabla, no es un cliente).
 *
 * Se mide con una foto antes y otra después de facturar: filas de `current_acounts` de la venta (id, cliente,
 * debe, haber, saldo, estado), saldo de la cuenta de crédito de Juan, `client_id`/`total` de la venta y cantidad
 * de clientes del comercio.
 *
 * @group facturar-a-terceros
 * @group cuenta-corriente
 */
class Cuenta_Corriente_Del_Cliente_No_Cambia_Test extends EmpresaTestCase
{
    use FacturarATercerosEscenarios;

    /**
     * Prepara el transporte simulado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->fat_preparar();
    }

    /**
     * Limpia lo que creó el test antes del rollback.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->fat_limpiar();

        parent::tearDown();
    }

    /**
     * Foto de lo que NO tiene que cambiar al facturar: movimientos de la venta, saldo de la cuenta de Juan,
     * datos de la venta y cantidad de clientes del comercio.
     *
     * @param  \App\Models\Client $juan
     * @param  \App\Models\Sale   $venta
     * @return array
     */
    protected function foto_de_la_deuda($juan, $venta)
    {
        return [
            'movimientos' => DB::table('current_acounts')
                                ->where('sale_id', $venta->id)
                                ->orderBy('id')
                                ->get(['id', 'client_id', 'credit_account_id', 'debe', 'haber', 'saldo', 'status'])
                                ->map(function ($fila) {
                                    return (array) $fila;
                                })
                                ->all(),
            'saldo_de_la_cuenta' => (float) CreditAccount::where('model_name', 'client')->where('model_id', $juan->id)->where('moneda_id', 1)->value('saldo'),
            'venta'              => DB::table('sales')->where('id', $venta->id)->first(['client_id', 'total', 'save_current_acount', 'omitir_en_cuenta_corriente']),
            'clientes_del_comercio' => Client::where('user_id', $this->fat_user_id())->count(),
        ];
    }

    /**
     * CA4 — Venta de Juan a cuenta corriente ($12.100) facturada a Empresa X: los movimientos de la venta son
     * los mismos (cantidad, `client_id = Juan`, `debe = 12100`), el saldo de Juan sigue igual, `sales.client_id`
     * y `sales.total` no cambian y no existe ningún `Client` con el CUIT del tercero ni movimiento a su nombre.
     *
     * @test
     */
    public function test_la_deuda_sigue_en_juan()
    {
        $juan = $this->fat_crear_juan();
        $tercero_id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $venta = $this->fat_crear_venta($juan->id, true);

        $antes = $this->foto_de_la_deuda($juan, $venta);

        $this->assertNotEmpty($antes['movimientos'], 'Precondición: la venta a cuenta corriente dejó su movimiento en la cuenta de Juan.');
        $this->assertCount(1, $antes['movimientos']);
        $this->assertSame($juan->id, (int) $antes['movimientos'][0]['client_id']);
        $this->assertEquals(12100, $antes['movimientos'][0]['debe'], 'Precondición: la deuda es la de la venta.');

        $this->fat_facturar_ok($venta, 1, $tercero_id);

        $despues = $this->foto_de_la_deuda($juan, $venta);

        $this->assertEquals($antes['movimientos'], $despues['movimientos'], 'Facturar a un tercero no crea ni cambia movimientos de la cuenta corriente.');
        $this->assertEquals($antes['saldo_de_la_cuenta'], $despues['saldo_de_la_cuenta'], 'El saldo de Juan no cambia.');
        $this->assertEquals($antes['venta'], $despues['venta'], 'La venta conserva su cliente y su total.');
        $this->assertSame($juan->id, (int) Sale::findOrFail($venta->id)->client_id);
        $this->assertSame($antes['clientes_del_comercio'], $despues['clientes_del_comercio'], 'El tercero no se crea como cliente.');

        $this->assertSame(0, Client::where('cuit', $this->fat_cuit_empresa_x())->count(), 'No existe ningún cliente con el CUIT de Empresa X.');
        $this->assertSame(0, DB::table('current_acounts')->where('client_id', '!=', $juan->id)->where('sale_id', $venta->id)->count(), 'Ningún movimiento de esa venta a nombre de otro.');
    }

    /**
     * CA4 — El tercero tampoco aparece en lo que se ve «del cliente»: el listado de ventas de Juan sigue trayendo
     * esa venta con `client_id = Juan` y el listado de clientes no suma a Empresa X.
     *
     * @test
     */
    public function test_el_tercero_no_aparece_como_cliente_ni_cambia_las_ventas_de_juan()
    {
        $juan = $this->fat_crear_juan();
        $tercero_id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $venta = $this->fat_crear_venta($juan->id, true);

        $this->fat_facturar_ok($venta, 1, $tercero_id);

        $ventas_de_juan = Sale::where('client_id', $juan->id)->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        $this->assertSame([(int) $venta->id], $ventas_de_juan, 'La venta sigue siendo de Juan.');
        $this->assertSame(0, Sale::where('client_id', '!=', $juan->id)->where('id', $venta->id)->count());
        $this->assertSame(
            0,
            Client::where('user_id', $this->fat_user_id())->where('name', 'Empresa X SA')->count(),
            'Empresa X SA no es un cliente del comercio.'
        );
    }
}
