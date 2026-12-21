<?php

namespace Tests\Feature\CurrentAcount;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ExtencionEmpresa;
use App\Models\Provider;
use App\Models\ProviderOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t250-m82 (ticket 250, Arfren) — el destino de la nota de crédito persiste cuando la cuenta se vuelve a
 * imputar y se libera bien cuando se borra la NC o la compra destino. CA12, CA13 y CA14 del plan.
 *
 * Escenario base E (ver `Nota_credito_proveedor_a_compra_elegida_Test`): D1 = Compra 1.000 (10/1), D2 = Compra 500 (10/2),
 * D3 = Compra 800 (10/3), todas `sin_pagar`. D3 nace de una compra REAL (`provider_orders`) para poder borrarla por su
 * endpoint (CA14). Después de cada NC dirigida a D3 se mira la reimputación y los borrados por los endpoints reales.
 *
 * Hoy los tres fallan porque la NC dirigida nunca se guarda con destino (el controlador no lo pasa): no hay destino que
 * persistir.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 *
 * @group cuenta-corriente
 */
class Nota_credito_a_compra_reimputacion_y_borrado_Test extends EmpresaTestCase
{
    /** Slug de la extensión nueva. */
    const SLUG = 'nota_credito_proveedor_a_compra';

    /** @var \App\Models\User Dueño del fixture. */
    protected $dueno;

    /** @var array Escenario: proveedor, cuenta, deudas y la compra real de D3. */
    protected $e = [];

    /**
     * Prende la extensión del dueño (crea la fila del catálogo si falta) y arma el escenario.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', \Database\Seeders\testing\TestingFerreteriaSeeder::USER_EMAIL)->first();

        $extension = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => self::SLUG, 'name' => 'Nota de crédito de proveedor a la compra elegida']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extension->id]);

        $this->armar_escenario();
    }

    /**
     * Arma el escenario base E con D3 atada a una compra real.
     *
     * @return void
     */
    protected function armar_escenario()
    {
        $proveedor = Provider::create(['name' => 'zz Proveedor reimputación '.uniqid(), 'user_id' => $this->dueno->id, 'status' => 'active']);

        CreditAccountHelper::crear_credit_accounts('provider', $proveedor->id, $this->dueno->id);

        $cuenta = CreditAccount::where('model_name', 'provider')->where('model_id', $proveedor->id)->where('moneda_id', 1)->first();

        $compra = ProviderOrder::create([
            'user_id'     => $this->dueno->id,
            'provider_id' => $proveedor->id,
            'total'       => 800,
            'moneda_id'   => 1,
            'created_at'  => '2026-03-10 10:00:00',
        ]);

        $d1 = $this->movimiento($cuenta, ['debe' => 1000, 'detalle' => 'Compra N°1001', 'created_at' => '2026-01-10 10:00:00', 'updated_at' => '2026-01-10 10:00:00']);
        $d2 = $this->movimiento($cuenta, ['debe' => 500, 'detalle' => 'Compra N°1002', 'created_at' => '2026-02-10 10:00:00', 'updated_at' => '2026-02-10 10:00:00']);
        $d3 = $this->movimiento($cuenta, ['debe' => 800, 'detalle' => 'Compra N°1003', 'provider_order_id' => $compra->id, 'created_at' => '2026-03-10 10:00:00', 'updated_at' => '2026-03-10 10:00:00']);

        CurrentAcountHelper::checkSaldos($cuenta->id);

        $this->e = ['proveedor' => $proveedor, 'cuenta' => $cuenta->fresh(), 'd1' => $d1, 'd2' => $d2, 'd3' => $d3, 'compra' => $compra];
    }

    /**
     * Un movimiento sembrado a mano en la cuenta del escenario.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param array $campos
     * @return \App\Models\CurrentAcount
     */
    protected function movimiento($cuenta, $campos)
    {
        return CurrentAcount::create(array_merge([
            'credit_account_id' => $cuenta->id,
            'provider_id'       => $cuenta->model_id,
            'user_id'           => $cuenta->user_id,
            'moneda_id'         => $cuenta->moneda_id,
            'is_provisorio'     => 0,
            'pagandose'         => 0,
            'detalle'           => 'Movimiento de prueba',
            'status'            => isset($campos['haber']) ? 'pago_from_client' : 'sin_pagar',
        ], $campos));
    }

    /**
     * Registra una NC por el endpoint real, dirigida o no.
     *
     * @param float $monto
     * @param int|null $to_pay_id
     * @return \App\Models\CurrentAcount  La NC creada.
     */
    protected function nc($monto, $to_pay_id = null)
    {
        $cuerpo = [
            'credit_account_id' => $this->e['cuenta']->id,
            'model_name'        => 'provider',
            'model_id'          => $this->e['proveedor']->id,
            'form'              => ['nota_credito' => $monto, 'description' => 'NC de prueba t250'],
        ];

        if (!is_null($to_pay_id)) {
            $cuerpo['to_pay_id'] = $to_pay_id;
        }

        $respuesta = $this->postJson('api/current-acount/nota-credito', $cuerpo);

        $respuesta->assertStatus(201);

        $nota = CurrentAcount::find((int) $respuesta->json('current_acount.id'));

        $this->assertNotNull($nota);

        return $nota;
    }

    /**
     * Imputaciones (debe_id, haber_id, pagado) de los movimientos de la cuenta, ordenadas.
     *
     * @return array
     */
    protected function imputaciones()
    {
        $ids = CurrentAcount::where('credit_account_id', $this->e['cuenta']->id)->pluck('id');

        return DB::table('pagado_por')->whereIn('debe_id', $ids)->orderBy('debe_id')->orderBy('haber_id')
            ->get(['debe_id', 'haber_id', 'pagado'])->map(function ($fila) {
                return [(int) $fila->debe_id, (int) $fila->haber_id, (float) $fila->pagado];
            })->all();
    }

    /**
     * Estado e imputación de una deuda, releída de la base.
     *
     * @param \App\Models\CurrentAcount $debito
     * @param string $status
     * @param float $pagandose
     * @param string $contexto
     * @return void
     */
    protected function assert_deuda($debito, $status, $pagandose, $contexto)
    {
        $fresco = $debito->fresh();

        $this->assertSame($status, $fresco->status, $contexto.': status de '.$debito->detalle);
        $this->assertEquals($pagandose, (float) $fresco->pagandose, $contexto.': pagandose de '.$debito->detalle);
    }

    /**
     * CA12: el destino sobrevive a `check-saldos`, a un crédito histórico nuevo y a un pago sin destino que se borra.
     *
     * @test
     */
    public function el_destino_sobrevive_check_saldos_con_y_sin_creditos()
    {
        $e = $this->e;
        $nota = $this->nc(300, $e['d3']->id);

        $this->assertEquals($e['d3']->id, $nota->to_pay_id, 'Precondición: la NC se guardó con su destino.');

        $esperado = [[(int) $e['d3']->id, (int) $nota->id, 300.0]];

        $this->assertEquals($esperado, $this->imputaciones(), 'Después de registrarla.');

        // (a) Re-imputación de la cuenta entera.
        $this->getJson('api/check-saldos/'.$e['cuenta']->id)->assertStatus(200);

        $this->assert_deuda($e['d3'], 'pagandose', 300, 'check-saldos');
        $this->assertEquals($esperado, $this->imputaciones(), 'check-saldos conserva (D3, NC, 300).');

        // (b) Un crédito histórico (movimiento con debe < 0) pasa por CreditosHistoricosHelper y la NC sigue en D3.
        $this->movimiento($e['cuenta'], ['debe' => -100, 'detalle' => 'Crédito histórico', 'created_at' => '2026-04-01 10:00:00', 'updated_at' => '2026-04-01 10:00:00']);

        $this->getJson('api/check-saldos/'.$e['cuenta']->id)->assertStatus(200);

        $this->assert_deuda($e['d3'], 'pagandose', 300, 'con crédito histórico');
        $this->assertContains([(int) $e['d3']->id, (int) $nota->id, 300.0], $this->imputaciones(), 'El crédito histórico no le saca la NC a D3.');

        // (c) Un pago de 400 sin destino, posterior a la NC, y su baja por el endpoint real.
        $fecha_pago = date('Y-m-d H:i:s', strtotime('+1 hour'));

        $pago = $this->movimiento($e['cuenta'], ['haber' => 400, 'detalle' => 'Pago sin destino', 'created_at' => $fecha_pago, 'updated_at' => $fecha_pago]);

        CurrentAcountHelper::check_saldos_y_pagos($e['cuenta']->id);

        $this->assert_deuda($e['d3'], 'pagandose', 300, 'con el pago');

        $this->deleteJson('api/current-acount/provider/'.$pago->id)->assertStatus(200);

        $this->assert_deuda($e['d3'], 'pagandose', 300, 'borrado el pago');
        $this->assertContains([(int) $e['d3']->id, (int) $nota->id, 300.0], $this->imputaciones(), 'Borrar un pago ajeno no mueve el destino de la NC.');
        $this->assertEquals($e['d3']->id, $nota->fresh()->to_pay_id);
    }

    /**
     * CA13: borrar la NC libera todo: las tres deudas vuelven a `sin_pagar`, sin imputaciones de esa NC y con saldo 2.300.
     *
     * @test
     */
    public function borrar_la_nc_libera_todo()
    {
        $e = $this->e;
        $nota = $this->nc(1000, $e['d3']->id);

        $this->assert_deuda($e['d3'], 'pagado', 800, 'Precondición');
        $this->assert_deuda($e['d1'], 'pagandose', 200, 'Precondición');

        $this->deleteJson('api/current-acount/provider/'.$nota->id)->assertStatus(200);

        foreach (['d1', 'd2', 'd3'] as $clave) {
            $this->assert_deuda($e[$clave], 'sin_pagar', 0, 'NC borrada');
        }

        $this->assertSame(0, DB::table('pagado_por')->where('haber_id', $nota->id)->count(), 'Ninguna imputación de la NC borrada.');
        $this->assertEquals(2300, (float) $e['cuenta']->fresh()->saldo);
    }

    /**
     * CA14: borrar la compra destino suelta el `to_pay_id` y la NC pasa a FIFO (D1) con saldo 1.200.
     *
     * @test
     */
    public function borrar_la_compra_destino_pasa_la_nc_a_fifo()
    {
        $e = $this->e;
        $nota = $this->nc(300, $e['d3']->id);

        $this->assert_deuda($e['d3'], 'pagandose', 300, 'Precondición');

        $this->deleteJson('api/provider-order/'.$e['compra']->id)->assertStatus(200);

        $this->assertNull($nota->fresh()->to_pay_id, 'La NC pierde el destino que ya no existe.');
        $this->assertNull(CurrentAcount::find($e['d3']->id), 'La deuda de la compra borrada ya no está.');
        $this->assert_deuda($e['d1'], 'pagandose', 300, 'La NC pasó a FIFO');
        $this->assertEquals(1200, (float) $e['cuenta']->fresh()->saldo);
    }
}
