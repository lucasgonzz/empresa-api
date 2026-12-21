<?php

namespace Tests\Feature\CurrentAcount;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t250-m82 (ticket 250, Arfren) — la nota de crédito de proveedor por importe libre se aplica a la
 * compra que el usuario eligió, y lo que sobra sigue FIFO. CA2-CA9, CA11a y CA15 del plan.
 *
 * La causa que se reproduce: el modal de la NC no manda destino y `CurrentAcountController::notaCredito()` no se lo pasa al
 * motor, así que la NC entra a la cola FIFO y salda la deuda MÁS VIEJA aunque el usuario tuviera marcada otra compra.
 *
 * Escenario base E: dueño del fixture, proveedor P con cuenta en pesos, D1 = Compra 1.000 (10/1), D2 = Compra 500 (10/2),
 * D3 = Compra 800 (10/3), todas `sin_pagar`, saldo 2.300. "Prendida" = el dueño tiene `nota_credito_proveedor_a_compra`.
 * Todo por el endpoint real `POST api/current-acount/nota-credito`; cada test crea lo que usa (también la fila del
 * catálogo de extensiones, que la base de testing no trae).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 *
 * @group cuenta-corriente
 */
class Nota_credito_proveedor_a_compra_elegida_Test extends EmpresaTestCase
{
    /** Slug de la extensión nueva (apagada por defecto). */
    const SLUG = 'nota_credito_proveedor_a_compra';

    /** Texto del 422 con la opción apagada (CA7). */
    const MSG_APAGADA = 'La opción de aplicar una nota de crédito a la compra elegida no está activada en este comercio. No se registró nada; podés registrarla sin elegir compra.';

    /** @var \App\Models\User Dueño del fixture. */
    protected $dueno;

    /** @var array Escenario armado por `escenario()`: proveedor, cuenta y las tres deudas. */
    protected $e = [];

    /**
     * Deja al dueño del fixture a mano y sin la extensión (el estado de producción: apagada).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', \Database\Seeders\testing\TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->prender(false);
    }

    // ------------------------------------------------------------------------------------------
    // Armadores
    // ------------------------------------------------------------------------------------------

    /**
     * Prende o apaga la extensión para un dueño (crea la fila del catálogo si falta: la base de testing no la tiene).
     *
     * @param bool $prendida
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function prender($prendida = true, $user = null)
    {
        $user = is_null($user) ? $this->dueno : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => self::SLUG, 'name' => 'Nota de crédito de proveedor a la compra elegida']);
        }

        if ($prendida) {
            $user->extencions()->syncWithoutDetaching([$extension->id]);
        } else {
            $user->extencions()->detach($extension->id);
        }
    }

    /**
     * Proveedor con sus dos cuentas corrientes (pesos y dólares).
     *
     * @param string $nombre
     * @param int|null $user_id  null = dueño del fixture.
     * @return \App\Models\Provider
     */
    protected function proveedor_con_cuentas($nombre, $user_id = null)
    {
        $user_id = is_null($user_id) ? $this->dueno->id : $user_id;

        $proveedor = Provider::create(['name' => 'zz '.$nombre.' '.uniqid(), 'user_id' => $user_id, 'status' => 'active']);

        CreditAccountHelper::crear_credit_accounts('provider', $proveedor->id, $user_id);

        return $proveedor;
    }

    /**
     * Cuenta corriente de un proveedor en una moneda.
     *
     * @param \App\Models\Provider $proveedor
     * @param int $moneda_id
     * @return \App\Models\CreditAccount
     */
    protected function cuenta_de($proveedor, $moneda_id = 1)
    {
        $cuenta = CreditAccount::where('model_name', 'provider')->where('model_id', $proveedor->id)->where('moneda_id', $moneda_id)->first();

        $this->assertNotNull($cuenta, 'Falta la cuenta del proveedor '.$proveedor->id.' en la moneda '.$moneda_id);

        return $cuenta;
    }

    /**
     * Un movimiento sembrado a mano en una cuenta de proveedor (sin recalcular: quien recalcula es el test).
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param array $campos  debe o haber, created_at, status y lo que haga falta.
     * @return \App\Models\CurrentAcount
     */
    protected function movimiento($cuenta, $campos)
    {
        $base = [
            'credit_account_id' => $cuenta->id,
            'provider_id'       => $cuenta->model_id,
            'user_id'           => $cuenta->user_id,
            'moneda_id'         => $cuenta->moneda_id,
            'is_provisorio'     => 0,
            'pagandose'         => 0,
            'detalle'           => 'Movimiento de prueba',
            'status'            => isset($campos['haber']) ? 'pago_from_client' : 'sin_pagar',
        ];

        return CurrentAcount::create(array_merge($base, $campos));
    }

    /**
     * Una deuda (compra) del proveedor.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param float $monto
     * @param string $fecha  'Y-m-d'.
     * @param string $detalle
     * @param array $extra
     * @return \App\Models\CurrentAcount
     */
    protected function deuda($cuenta, $monto, $fecha, $detalle, $extra = [])
    {
        return $this->movimiento($cuenta, array_merge(['debe' => $monto, 'detalle' => $detalle, 'created_at' => $fecha.' 10:00:00', 'updated_at' => $fecha.' 10:00:00'], $extra));
    }

    /**
     * Arma el escenario base E y lo deja en `$this->e`.
     *
     * @return array
     */
    protected function escenario()
    {
        $proveedor = $this->proveedor_con_cuentas('Proveedor NC a compra');
        $cuenta = $this->cuenta_de($proveedor);

        $d1 = $this->deuda($cuenta, 1000, '2026-01-10', 'Compra N°1001');
        $d2 = $this->deuda($cuenta, 500, '2026-02-10', 'Compra N°1002');
        $d3 = $this->deuda($cuenta, 800, '2026-03-10', 'Compra N°1003');

        CurrentAcountHelper::checkSaldos($cuenta->id);

        $this->e = ['proveedor' => $proveedor, 'cuenta' => $cuenta->fresh(), 'd1' => $d1, 'd2' => $d2, 'd3' => $d3];

        return $this->e;
    }

    /**
     * Registra una nota de crédito por el endpoint real.
     *
     * @param float $monto
     * @param mixed $to_pay_id  null = sin destino (el campo ni se manda).
     * @param array $extra  Pisa o suma campos del pedido.
     * @param \App\Models\CreditAccount|null $cuenta  null = la del escenario.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function nc($monto, $to_pay_id = null, $extra = [], $cuenta = null)
    {
        $cuenta = is_null($cuenta) ? $this->e['cuenta'] : $cuenta;

        $cuerpo = [
            'credit_account_id' => $cuenta->id,
            'model_name'        => $cuenta->model_name,
            'model_id'          => $cuenta->model_id,
            'form'              => ['nota_credito' => $monto, 'description' => 'NC de prueba t250'],
        ];

        if (!is_null($to_pay_id)) {
            $cuerpo['to_pay_id'] = $to_pay_id;
        }

        return $this->postJson('api/current-acount/nota-credito', array_merge($cuerpo, $extra));
    }

    /**
     * Foto de las cuentas indicadas: movimientos, imputaciones y saldo de cada cuenta. Sirve para afirmar "no se escribió nada".
     *
     * @param array $cuentas  Cuentas corrientes (modelos).
     * @return array
     */
    protected function foto($cuentas)
    {
        $ids_cuentas = [];

        foreach ($cuentas as $cuenta) {
            $ids_cuentas[] = $cuenta->id;
        }

        $movimientos = CurrentAcount::whereIn('credit_account_id', $ids_cuentas)->orderBy('id')
            ->get(['id', 'credit_account_id', 'debe', 'haber', 'saldo', 'status', 'pagandose', 'to_pay_id', 'to_pay_ids'])->toArray();

        $ids = array_column($movimientos, 'id');

        $imputaciones = DB::table('pagado_por')->where(function ($q) use ($ids) {
            $q->whereIn('debe_id', $ids)->orWhereIn('haber_id', $ids);
        })->orderBy('debe_id')->orderBy('haber_id')->get(['debe_id', 'haber_id', 'pagado'])->map(function ($fila) {
            return (array) $fila;
        })->all();

        $saldos = DB::table('credit_accounts')->whereIn('id', $ids_cuentas)->orderBy('id')->pluck('saldo', 'id')->all();

        return [$movimientos, $imputaciones, $saldos];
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
     * Filas de `pagado_por` de un haber como [debe_id => pagado].
     *
     * @param int $haber_id
     * @return array
     */
    protected function imputaciones_de($haber_id)
    {
        $filas = [];

        foreach (DB::table('pagado_por')->where('haber_id', $haber_id)->get() as $fila) {
            $filas[(int) $fila->debe_id] = (float) $fila->pagado;
        }

        return $filas;
    }

    // ------------------------------------------------------------------------------------------
    // CA2-CA6: la NC va a la compra elegida y el resto sigue como siempre
    // ------------------------------------------------------------------------------------------

    /**
     * CA2: prendida, NC 300 con `to_pay_id = D3` -> D3 queda `pagandose` 300 y D1/D2 intactas. Hoy D1 queda con 300.
     *
     * @test
     */
    public function nc_parcial_se_aplica_a_la_compra_elegida()
    {
        $this->prender(true);
        $e = $this->escenario();

        $respuesta = $this->nc(300, $e['d3']->id);

        $respuesta->assertStatus(201);

        $nota = CurrentAcount::find((int) $respuesta->json('current_acount.id'));

        $this->assertNotNull($nota, 'La respuesta tiene que traer la NC creada.');

        // La causa del ticket: sin destino, D1 (la más vieja) se queda con los 300 y D3 (la marcada) queda intacta.
        $this->assert_deuda($e['d1'], 'sin_pagar', 0, 'CA2');
        $this->assert_deuda($e['d3'], 'pagandose', 300, 'CA2');
        $this->assert_deuda($e['d2'], 'sin_pagar', 0, 'CA2');
        $this->assertEquals($e['d3']->id, $nota->to_pay_id, 'La NC guarda su destino.');

        $this->assertEquals([(int) $e['d3']->id => 300.0], $this->imputaciones_de($nota->id), 'Una sola fila de pagado_por: (D3, NC, 300).');
        $this->assertEquals(2000, (float) $e['cuenta']->fresh()->saldo);

        $this->assertEquals($e['d3']->id, $respuesta->json('destino.id'));
        $this->assertSame($e['d3']->detalle, $respuesta->json('destino.detalle'));
        $this->assertEquals(300, $respuesta->json('destino.aplicado'));
        $this->assertEquals(0, $respuesta->json('destino.remanente'));
    }

    /**
     * CA3: NC exacta de 800 a D3 -> D3 pagado, D1 y D2 intactas.
     *
     * @test
     */
    public function nc_exacta_salda_solo_la_compra()
    {
        $this->prender(true);
        $e = $this->escenario();

        $respuesta = $this->nc(800, $e['d3']->id);

        $respuesta->assertStatus(201);

        $this->assert_deuda($e['d3'], 'pagado', 800, 'CA3');
        $this->assert_deuda($e['d1'], 'sin_pagar', 0, 'CA3');
        $this->assert_deuda($e['d2'], 'sin_pagar', 0, 'CA3');
        $this->assertEquals(1500, (float) $e['cuenta']->fresh()->saldo);
        $this->assertEquals(800, $respuesta->json('destino.aplicado'));
        $this->assertEquals(0, $respuesta->json('destino.remanente'));
    }

    /**
     * CA4: NC de 1.000 a D3 -> D3 pagado (800) y el remanente de 200 sigue FIFO a D1.
     *
     * @test
     */
    public function el_remanente_sigue_fifo()
    {
        $this->prender(true);
        $e = $this->escenario();

        $respuesta = $this->nc(1000, $e['d3']->id);

        $respuesta->assertStatus(201);

        $this->assert_deuda($e['d3'], 'pagado', 800, 'CA4');
        $this->assert_deuda($e['d1'], 'pagandose', 200, 'CA4');
        $this->assert_deuda($e['d2'], 'sin_pagar', 0, 'CA4');
        $this->assertEquals(1300, (float) $e['cuenta']->fresh()->saldo);
        $this->assertEquals(800, $respuesta->json('destino.aplicado'));
        $this->assertEquals(200, $respuesta->json('destino.remanente'));
    }

    /**
     * CA5: NC de 2.600 a D3 -> salda las tres y queda saldo a favor de 300.
     *
     * @test
     */
    public function el_remanente_sin_deuda_queda_a_favor()
    {
        $this->prender(true);
        $e = $this->escenario();

        $respuesta = $this->nc(2600, $e['d3']->id);

        $respuesta->assertStatus(201);

        foreach (['d1', 'd2', 'd3'] as $clave) {
            $this->assert_deuda($e[$clave], 'pagado', (float) $e[$clave]->debe, 'CA5 '.$clave);
        }

        $this->assertEquals(
            [(int) $e['d3']->id => 800.0, (int) $e['d1']->id => 1000.0, (int) $e['d2']->id => 500.0],
            $this->imputaciones_de((int) $respuesta->json('current_acount.id')),
            'La NC imputa primero a D3 y después FIFO a D1 y D2.'
        );
        $this->assertEquals(-300, (float) $e['cuenta']->fresh()->saldo);
        $this->assertEquals(1800, $respuesta->json('destino.remanente'));
    }

    /**
     * CA6 (regresión): prendida y SIN `to_pay_id`, la NC sigue FIFO como hoy y la respuesta no trae `destino`.
     *
     * @test
     */
    public function sin_seleccion_sigue_fifo_como_hoy()
    {
        $this->prender(true);
        $e = $this->escenario();

        $respuesta = $this->nc(300);

        $respuesta->assertStatus(201);

        $nota = CurrentAcount::find((int) $respuesta->json('current_acount.id'));

        $this->assertNull($nota->to_pay_id);
        $this->assert_deuda($e['d1'], 'pagandose', 300, 'CA6');
        $this->assert_deuda($e['d3'], 'sin_pagar', 0, 'CA6');
        $this->assertArrayNotHasKey('destino', $respuesta->json(), 'Sin destino pedido la respuesta es la de siempre.');
    }

    // ------------------------------------------------------------------------------------------
    // CA7-CA9: rechazos sin escribir
    // ------------------------------------------------------------------------------------------

    /**
     * CA7: con la opción apagada un `to_pay_id` se rechaza (si se ignorara, se aplicaría en silencio a la más vieja).
     *
     * @test
     */
    public function con_la_opcion_apagada_el_destino_se_rechaza_sin_escribir()
    {
        $e = $this->escenario();

        $antes = $this->foto([$e['cuenta']]);

        $respuesta = $this->nc(300, $e['d3']->id);

        $respuesta->assertStatus(422);
        $this->assertSame('extension_apagada', $respuesta->json('error_destino_nota_credito'));
        $this->assertSame(self::MSG_APAGADA, $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto([$e['cuenta']]), 'El rechazo no puede dejar nada escrito.');
    }

    /**
     * CA8: cada destino que no sirve se explica con su código y su texto, y no se escribe nada.
     *
     * @test
     */
    public function destino_invalido_se_explica_y_no_escribe()
    {
        $this->prender(true);

        $generico = function ($id) {
            return 'El movimiento #'.$id.' no es una deuda pendiente de esta cuenta corriente (puede ser de otra moneda, de otro proveedor, un pago o un movimiento provisorio). No se registró nada.';
        };

        foreach (['pagada', 'otro_proveedor', 'dolares', 'pago', 'otra_nc', 'provisorio', 'inexistente', 'texto', 'cliente'] as $caso) {

            $e = $this->escenario();
            $cuenta = $e['cuenta'];
            $cuentas = [$cuenta];
            $cuenta_del_pedido = $cuenta;
            $esperado_codigo = 'destino_invalido';
            $esperado_mensaje = null;

            switch ($caso) {
                case 'pagada':
                    // D3 ya saldada por un pago dirigido de 800.
                    $this->movimiento($cuenta, ['haber' => 800, 'to_pay_id' => $e['d3']->id, 'detalle' => 'Pago dirigido', 'created_at' => '2026-03-20 10:00:00', 'updated_at' => '2026-03-20 10:00:00']);
                    CurrentAcountHelper::check_saldos_y_pagos($cuenta->id);
                    $this->assertSame('pagado', $e['d3']->fresh()->status, 'Precondición: D3 quedó pagada por el pago dirigido.');
                    $destino = $e['d3']->id;
                    $esperado_codigo = 'sin_saldo_pendiente';
                    $esperado_mensaje = 'La '.$e['d3']->detalle.' ya no tiene saldo pendiente. No se registró nada: elegí otra compra o registrala sin elegir compra.';
                    break;

                case 'otro_proveedor':
                    $otro = $this->proveedor_con_cuentas('Otro proveedor');
                    $cuenta_otro = $this->cuenta_de($otro);
                    $ajena = $this->deuda($cuenta_otro, 700, '2026-01-20', 'Compra N°2001');
                    CurrentAcountHelper::checkSaldos($cuenta_otro->id);
                    $cuentas[] = $cuenta_otro;
                    $destino = $ajena->id;
                    $esperado_mensaje = $generico($ajena->id);
                    break;

                case 'dolares':
                    $cuenta_usd = $this->cuenta_de($e['proveedor'], 2);
                    $en_dolares = $this->deuda($cuenta_usd, 90, '2026-01-20', 'Compra N°3001');
                    CurrentAcountHelper::checkSaldos($cuenta_usd->id);
                    $cuentas[] = $cuenta_usd;
                    $destino = $en_dolares->id;
                    $esperado_mensaje = $generico($en_dolares->id);
                    break;

                case 'pago':
                    $pago = $this->movimiento($cuenta, ['haber' => 100, 'detalle' => 'Pago', 'created_at' => '2026-03-25 10:00:00', 'updated_at' => '2026-03-25 10:00:00']);
                    CurrentAcountHelper::check_saldos_y_pagos($cuenta->id);
                    $destino = $pago->id;
                    $esperado_mensaje = $generico($pago->id);
                    break;

                case 'otra_nc':
                    $otra_nc = $this->movimiento($cuenta, ['haber' => 50, 'status' => 'nota_credito', 'detalle' => 'Nota Credito N°1', 'created_at' => '2026-03-26 10:00:00', 'updated_at' => '2026-03-26 10:00:00']);
                    CurrentAcountHelper::check_saldos_y_pagos($cuenta->id);
                    $destino = $otra_nc->id;
                    $esperado_mensaje = $generico($otra_nc->id);
                    break;

                case 'provisorio':
                    $provisorio = $this->deuda($cuenta, 300, '2026-03-12', 'Compra N°1004', ['is_provisorio' => 1]);
                    $destino = $provisorio->id;
                    $esperado_mensaje = $generico($provisorio->id);
                    break;

                case 'inexistente':
                    $destino = (int) CurrentAcount::max('id') + 100000;
                    $esperado_codigo = 'destino_inexistente';
                    $esperado_mensaje = 'El movimiento elegido ya no existe. No se registró nada.';
                    break;

                case 'texto':
                    $destino = 'abc';
                    break;

                case 'cliente':
                    // La NC de un cliente no cambia: con destino se rechaza.
                    $cliente = Client::create(['name' => 'zz Cliente NC a compra '.uniqid(), 'user_id' => $this->dueno->id]);
                    CreditAccountHelper::crear_credit_accounts('client', $cliente->id, $this->dueno->id);
                    $cuenta_cliente = CreditAccount::where('model_name', 'client')->where('model_id', $cliente->id)->where('moneda_id', 1)->first();
                    $deuda_cliente = CurrentAcount::create(['credit_account_id' => $cuenta_cliente->id, 'client_id' => $cliente->id, 'user_id' => $this->dueno->id,
                        'moneda_id' => 1, 'debe' => 400, 'pagandose' => 0, 'is_provisorio' => 0, 'status' => 'sin_pagar', 'detalle' => 'Venta de prueba',
                        'created_at' => '2026-01-10 10:00:00', 'updated_at' => '2026-01-10 10:00:00']);
                    CurrentAcountHelper::checkSaldos($cuenta_cliente->id);
                    $cuentas = [$cuenta_cliente];
                    $cuenta_del_pedido = $cuenta_cliente;
                    $destino = $deuda_cliente->id;
                    $esperado_codigo = 'solo_proveedores';
                    $esperado_mensaje = 'Elegir la deuda a la que se aplica la nota de crédito sólo está disponible en la cuenta corriente de un proveedor. No se registró nada.';
                    break;
            }

            $antes = $this->foto($cuentas);

            $respuesta = $this->nc(300, $destino, [], $cuenta_del_pedido);

            $respuesta->assertStatus(422);
            $this->assertSame($esperado_codigo, $respuesta->json('error_destino_nota_credito'), $caso.': código');
            $this->assertArrayNotHasKey('errors', $respuesta->json(), $caso.': el 422 nuevo no trae `errors`, la SPA muestra `message`.');

            if (!is_null($esperado_mensaje)) {
                $this->assertSame($esperado_mensaje, $respuesta->json('message'), $caso.': mensaje');
            }

            $this->assertEquals($antes, $this->foto($cuentas), $caso.': el rechazo no puede dejar nada escrito.');
        }
    }

    /**
     * CA9: cuenta de otro dueño, `model_id` de otro proveedor con la cuenta de P y empleado limitado: nada escrito.
     *
     * @test
     */
    public function cuenta_ajena_y_empleado_limitado_no_escriben()
    {
        $this->prender(true);
        $e = $this->escenario();

        // (a) Cuenta corriente de OTRO dueño.
        $otro_duenio = User::create(['name' => 'zz Otro dueño '.uniqid(), 'company_name' => 'Otro negocio', 'email' => 'otro-'.uniqid().'@test.local', 'password' => bcrypt('x')]);
        $proveedor_ajeno = $this->proveedor_con_cuentas('Proveedor del otro dueño', $otro_duenio->id);
        $cuenta_ajena = $this->cuenta_de($proveedor_ajeno);
        $deuda_ajena = $this->deuda($cuenta_ajena, 900, '2026-01-15', 'Compra N°9001');
        CurrentAcountHelper::checkSaldos($cuenta_ajena->id);

        $antes = $this->foto([$e['cuenta'], $cuenta_ajena]);

        $respuesta = $this->nc(300, $deuda_ajena->id, [], $cuenta_ajena);
        $respuesta->assertStatus(422);
        $this->assertSame('cuenta_ajena', $respuesta->json('error_destino_nota_credito'));
        $this->assertSame('La cuenta corriente indicada no corresponde a este proveedor. No se registró nada.', $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto([$e['cuenta'], $cuenta_ajena]), 'Cuenta ajena: nada escrito.');

        // (b) La cuenta es de P pero el pedido dice que el proveedor es otro (propio).
        $otro = $this->proveedor_con_cuentas('Otro proveedor propio');
        $this->cuenta_de($otro);
        $antes = $this->foto([$e['cuenta']]);

        $respuesta = $this->nc(300, $e['d3']->id, ['model_id' => $otro->id]);
        $respuesta->assertStatus(422);
        $this->assertSame('cuenta_ajena', $respuesta->json('error_destino_nota_credito'));
        $this->assertEquals($antes, $this->foto([$e['cuenta']]), 'model_id que no es el de la cuenta: nada escrito.');

        // (c) Empleado con alcance de clientes asignados: 403 como hoy, sin escribir.
        $permiso = PermissionEmpresa::where('slug', 'client.index.only_assigned')->first();

        if (is_null($permiso)) {
            $permiso = PermissionEmpresa::forceCreate(['name' => 'Ver sólo sus clientes asignados', 'slug' => 'client.index.only_assigned', 'model_name' => 'Clientes']);
        }

        DB::table('users')->where('id', $this->dueno->id)->update(['assigned_clients_scope_enabled' => 1]);

        $empleado = User::create(['name' => 'zz Empleado limitado '.uniqid(), 'email' => 'zz-limitado-'.uniqid().'@example.test', 'password' => bcrypt('x'), 'owner_id' => $this->dueno->id]);
        $empleado->permissions()->attach([$permiso->id]);

        session()->forget(['auth_user', 'owner']);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::find($empleado->id), 'web');

        $antes = $this->foto([$e['cuenta']]);

        $respuesta = $this->nc(300, $e['d3']->id);
        $respuesta->assertStatus(403);
        $this->assertEquals($antes, $this->foto([$e['cuenta']]), 'Empleado limitado: nada escrito.');
    }

    // ------------------------------------------------------------------------------------------
    // CA11a y CA15
    // ------------------------------------------------------------------------------------------

    /**
     * CA11a: dos NC de 500 seguidas a D3 releen el saldo pendiente; una tercera ya no tiene a qué aplicarse y se rechaza.
     *
     * @test
     */
    public function dos_nc_seguidas_releen_el_saldo_bajo_candado()
    {
        $this->prender(true);
        $e = $this->escenario();

        $primera = $this->nc(500, $e['d3']->id);
        $primera->assertStatus(201);
        $this->assert_deuda($e['d3'], 'pagandose', 500, 'CA11a primera');

        $segunda = $this->nc(500, $e['d3']->id);
        $segunda->assertStatus(201);
        $this->assert_deuda($e['d3'], 'pagado', 800, 'CA11a segunda');
        $this->assert_deuda($e['d1'], 'pagandose', 200, 'CA11a segunda');
        $this->assertEquals(300, $segunda->json('destino.aplicado'), 'La segunda sólo encontró 300 pendientes en D3.');
        $this->assertEquals(200, $segunda->json('destino.remanente'));

        $antes = $this->foto([$e['cuenta']]);

        $tercera = $this->nc(100, $e['d3']->id);
        $tercera->assertStatus(422);
        $this->assertSame('sin_saldo_pendiente', $tercera->json('error_destino_nota_credito'));
        $this->assertEquals($antes, $this->foto([$e['cuenta']]), 'La tercera no escribe nada.');
    }

    /**
     * CA15 (regresión): una NC vieja cuya descripción dice "compra N°99" y sin `to_pay_id` NO se reinterpreta: sigue en D1.
     *
     * @test
     */
    public function una_nc_vieja_no_se_reinterpreta_por_su_descripcion()
    {
        $this->prender(true);
        $e = $this->escenario();

        $respuesta = $this->postJson('api/current-acount/nota-credito', [
            'credit_account_id' => $e['cuenta']->id,
            'model_name'        => 'provider',
            'model_id'          => $e['proveedor']->id,
            'form'              => ['nota_credito' => 300, 'description' => 'compra N°1003'],
        ]);

        $respuesta->assertStatus(201);

        $nota = CurrentAcount::find((int) $respuesta->json('current_acount.id'));

        $this->assertNull($nota->to_pay_id);
        $this->assert_deuda($e['d1'], 'pagandose', 300, 'CA15 antes');

        $this->getJson('api/check-saldos/'.$e['cuenta']->id)->assertStatus(200);

        $this->assert_deuda($e['d1'], 'pagandose', 300, 'CA15 después de check-saldos');
        $this->assert_deuda($e['d3'], 'sin_pagar', 0, 'CA15 después de check-saldos');
        $this->assertNull($nota->fresh()->to_pay_id, 'Ningún código lee `description` para elegir destino.');
    }
}
