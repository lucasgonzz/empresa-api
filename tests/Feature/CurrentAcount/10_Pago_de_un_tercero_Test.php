<?php

namespace Tests\Feature\CurrentAcount;

use App\Http\Controllers\Helpers\currentAcount\CurrentAcountPagoAltaHelper;
use App\Http\Controllers\Helpers\currentAcount\ThirdPartyPaymentHelper;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Misión pago-terceros-cc (14/12/2026): el pago de una cuenta corriente de CLIENTE puede indicar que
 * lo hizo un tercero (otro cliente ya cargado), con `third_party_client_id` en
 * `POST api/current-acount/pago`.
 *
 * Reglas que fijan estos tests:
 *  - el pago queda asentado en la cuenta del titular y relacionado con el cliente tercero;
 *  - el tercero NO toca saldos: ni su cuenta ni la del titular cambian distinto de un pago común;
 *  - sin tercero (clave ausente, null, '' o 0) el pago es el de siempre;
 *  - se rechaza con 422 (y sin crear nada) el mismo cliente de la cuenta, un cliente ajeno,
 *    inexistente o borrado, y un tercero en la cuenta de un proveedor;
 *  - la lista de movimientos trae al tercero (en los dos caminos de carga) aunque después se borre;
 *  - el recibo imprime quién pagó (texto del helper y fila 'PAGADO POR:' en NewPagoPdf);
 *  - borrar el pago no deja nada colgado.
 *
 * Molde del escenario y del payload: 6_Pago_a_varios_movimientos_Test.
 *
 * IMPORTANTE: código compatible con PHP 7.4 (sin sintaxis de PHP 8).
 */
class Pago_de_un_tercero_Test extends TestCase
{
    use DatabaseTransactions;

    /** Mensaje cuando el tercero es el mismo cliente de la cuenta. */
    const MENSAJE_MISMO_CLIENTE = 'El cliente que hizo el pago no puede ser el mismo de la cuenta corriente.';

    /** Mensaje cuando el tercero no es un cliente de este comercio. */
    const MENSAJE_NO_EXISTE = 'El cliente que hizo el pago no existe en este comercio.';

    /** Mensaje cuando se manda un tercero en la cuenta de un proveedor. */
    const MENSAJE_SOLO_CLIENTES = 'Un pago de un tercero se registra sólo en la cuenta corriente de un cliente.';

    /**
     * Autentica con el usuario 500 o saltea el test si la base de testing no lo tiene.
     *
     * @return void
     */
    protected function entrar()
    {
        $user = User::find(500);

        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        $this->actingAs($user, 'web');
    }

    /**
     * Un cliente con cuenta corriente en pesos.
     *
     * @param string $nombre_cliente
     * @param array $extra Atributos extra del cliente (cuit, dni, user_id...).
     * @return array [client, credit_account]
     */
    protected function cliente_con_cuenta($nombre_cliente, $extra = [])
    {
        $client = Client::create(array_merge([
            'name'    => $nombre_cliente,
            'user_id' => 500,
        ], $extra));

        $credit_account = CreditAccount::create([
            'model_name' => 'client',
            'model_id'   => $client->id,
            'moneda_id'  => 1,
            'user_id'    => 500,
        ]);

        return [$client, $credit_account];
    }

    /**
     * Escenario base: cliente A «Cuenta Titular» con un débito de venta de 1000 y cliente B
     * «Juan Tercero» (cuit 20111111112) sin movimientos.
     *
     * @param string $sufijo Para no repetir nombres entre escenarios del mismo test.
     * @return array
     */
    protected function escenario($sufijo = '')
    {
        list($titular, $cuenta_titular) = $this->cliente_con_cuenta('Cuenta Titular '.$sufijo);
        list($tercero, $cuenta_tercero) = $this->cliente_con_cuenta('Juan Tercero', ['cuit' => '20111111112']);

        $venta = Sale::create([
            'user_id'   => 500,
            'client_id' => $titular->id,
            'moneda_id' => 1,
            'total'     => 1000,
            'terminada' => 1,
        ]);

        $debito = CurrentAcount::create([
            'detalle'           => 'Venta N°'.$venta->id,
            'debe'              => 1000,
            'pagandose'         => 0,
            'status'            => 'sin_pagar',
            'client_id'         => $titular->id,
            'sale_id'           => $venta->id,
            'credit_account_id' => $cuenta_titular->id,
            'user_id'           => 500,
            'created_at'        => Carbon::now()->subDays(1),
        ]);

        /** El saldo de la cuenta se recalcula como lo hace el sistema al cargar un débito. */
        $cuenta_titular->saldo = 1000;
        $cuenta_titular->save();

        return [
            'titular'        => $titular,
            'cuenta_titular' => $cuenta_titular,
            'tercero'        => $tercero,
            'cuenta_tercero' => $cuenta_tercero,
            'debito'         => $debito,
        ];
    }

    /**
     * Payload de POST api/current-acount/pago sin caja, igual al que arma la SPA.
     *
     * @param array $e Escenario.
     * @param float $monto
     * @param array $overrides
     * @return array
     */
    protected function payload_pago($e, $monto, $overrides = [])
    {
        $metodo = CurrentAcountPaymentMethod::first();

        return array_merge([
            'description'                    => 'Pago de un tercero (test)',
            'credit_account_id'              => $e['cuenta_titular']->id,
            'is_provisorio'                  => 0,
            'model_name'                     => 'client',
            'model_id'                       => $e['titular']->id,
            'haber'                          => $monto,
            'current_date'                   => 1,
            'to_pay'                         => null,
            'payment_plan_cuota'             => null,
            'current_acount_payment_methods' => [
                [
                    'current_acount_payment_method_id' => $metodo->id,
                    'amount'                           => $monto,
                    'caja_id'                          => null,
                ],
            ],
        ], $overrides);
    }

    /**
     * Cantidad de movimientos de cuenta corriente que existen hoy (para probar que no se creó nada).
     *
     * @return int
     */
    protected function cantidad_de_movimientos()
    {
        return CurrentAcount::count();
    }

    /**
     * Saldo actual de una cuenta corriente, leído de la base.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @return float
     */
    protected function saldo_de($cuenta)
    {
        return (float) CreditAccount::find($cuenta->id)->saldo;
    }

    /**
     * CA1: el pago de 400 con tercero queda en la cuenta del titular y relacionado con B.
     *
     * @group current-acount
     * @test
     */
    public function registra_el_pago_con_el_tercero()
    {
        $this->entrar();
        $e = $this->escenario('CA1');

        $response = $this->postJson('api/current-acount/pago', $this->payload_pago($e, 400, [
            'third_party_client_id' => $e['tercero']->id,
        ]));

        $response->assertStatus(201);

        $pago = CurrentAcount::find((int) $response->json('current_acount.id'));

        $this->assertNotNull($pago, 'El pago tiene que existir.');
        $this->assertEquals('pago_from_client', $pago->status);
        $this->assertEquals($e['titular']->id, $pago->client_id);
        $this->assertEquals(400, (float) $pago->haber);
        $this->assertEquals(
            $e['tercero']->id,
            $pago->third_party_client_id,
            'El pago tiene que quedar relacionado con el cliente tercero.'
        );
        $this->assertEquals(
            $e['tercero']->id,
            $response->json('current_acount.third_party_client_id'),
            'La respuesta tiene que traer third_party_client_id.'
        );
    }

    /**
     * CA2: el tercero no toca saldos; un pago de 1000 con tercero deja lo mismo que uno sin tercero.
     *
     * @group current-acount
     * @test
     */
    public function el_tercero_no_cambia_saldos_y_la_deuda_se_cancela_igual()
    {
        $this->entrar();
        $e = $this->escenario('CA2a');

        $respuesta = $this->postJson('api/current-acount/pago', $this->payload_pago($e, 400, [
            'third_party_client_id' => $e['tercero']->id,
        ]));

        $respuesta->assertStatus(201);

        // Sin esto el test pasaría igual con la clave ignorada: tiene que haber tercero asentado.
        $this->assertEquals(
            $e['tercero']->id,
            CurrentAcount::find((int) $respuesta->json('current_acount.id'))->third_party_client_id
        );

        $this->assertEquals(600, $this->saldo_de($e['cuenta_titular']), 'El titular debe 1000 - 400.');
        $this->assertEquals(0, $this->saldo_de($e['cuenta_tercero']), 'La cuenta del tercero no se toca.');
        $this->assertEquals(0, CurrentAcount::where('client_id', $e['tercero']->id)->count());
        $this->assertEquals(0, CurrentAcount::where('credit_account_id', $e['cuenta_tercero']->id)->count());

        // Escenario gemelo: pago de 1000 con tercero contra pago de 1000 sin tercero.
        $con = $this->escenario('CA2b');
        $sin = $this->escenario('CA2c');

        $this->postJson('api/current-acount/pago', $this->payload_pago($con, 1000, [
            'third_party_client_id' => $con['tercero']->id,
        ]))->assertStatus(201);
        $this->postJson('api/current-acount/pago', $this->payload_pago($sin, 1000))->assertStatus(201);

        $this->assertEquals(0, $this->saldo_de($con['cuenta_titular']));
        $this->assertEquals(0, $this->saldo_de($sin['cuenta_titular']));
        $this->assertEquals($sin['debito']->fresh()->status, $con['debito']->fresh()->status);
        $this->assertEquals('pagado', $con['debito']->fresh()->status, 'El débito queda saldado igual.');
        $this->assertEquals(
            (float) $sin['debito']->fresh()->pagandose,
            (float) $con['debito']->fresh()->pagandose
        );
    }

    /**
     * Valores de «sin tercero»: clave ausente, null, vacío y cero.
     *
     * @return array
     */
    public function valores_sin_tercero()
    {
        return [
            'ausente' => [false, null],
            'null'    => [true, null],
            'vacio'   => [true, ''],
            'cero'    => [true, 0],
        ];
    }

    /**
     * CA3: sin tercero el pago es el de siempre.
     *
     * @dataProvider valores_sin_tercero
     * @group current-acount
     * @test
     *
     * @param bool $mandar_clave Si se manda la clave third_party_client_id.
     * @param mixed $valor Valor de la clave.
     */
    public function sin_tercero_el_pago_es_el_de_siempre($mandar_clave, $valor)
    {
        $this->entrar();
        $e = $this->escenario('CA3');

        $overrides = $mandar_clave ? ['third_party_client_id' => $valor] : [];

        $response = $this->postJson('api/current-acount/pago', $this->payload_pago($e, 400, $overrides));

        $response->assertStatus(201);

        $pago = CurrentAcount::find((int) $response->json('current_acount.id'));

        $this->assertNull($pago->third_party_client_id);
        $this->assertEquals(600, $this->saldo_de($e['cuenta_titular']));

        // La clave de la respuesta existe y es null (la columna tiene que existir).
        $this->assertArrayHasKey(
            'third_party_client_id',
            $response->json('current_acount'),
            'La respuesta del pago tiene que traer la clave third_party_client_id.'
        );
        $this->assertNull($response->json('current_acount.third_party_client_id'));
    }

    /**
     * CA3: la lista trae, en cada movimiento, la clave third_party_client (null si no hay).
     *
     * @group current-acount
     * @test
     */
    public function la_lista_trae_la_clave_del_tercero_en_null()
    {
        $this->entrar();
        $e = $this->escenario('CA3lista');

        $this->postJson('api/current-acount/pago', $this->payload_pago($e, 400))->assertStatus(201);

        $lista = $this->getJson('api/current-acount/'.$e['cuenta_titular']->id.'/10');

        $lista->assertStatus(200);

        $movimientos = $lista->json('models');

        $this->assertGreaterThanOrEqual(2, count($movimientos));

        foreach ($movimientos as $movimiento) {

            $this->assertArrayHasKey(
                'third_party_client',
                $movimiento,
                'Cada movimiento de la lista tiene que traer la clave third_party_client.'
            );
            $this->assertNull($movimiento['third_party_client']);
        }
    }

    /**
     * CA4: el tercero no puede ser el mismo cliente de la cuenta.
     *
     * @group current-acount
     * @test
     */
    public function rechaza_al_mismo_cliente_de_la_cuenta()
    {
        $this->entrar();
        $e = $this->escenario('CA4');

        $antes = $this->cantidad_de_movimientos();

        $response = $this->postJson('api/current-acount/pago', $this->payload_pago($e, 400, [
            'third_party_client_id' => $e['titular']->id,
        ]));

        $response->assertStatus(422);
        $this->assertEquals(self::MENSAJE_MISMO_CLIENTE, $response->json('message'));
        $this->assertEquals($antes, $this->cantidad_de_movimientos(), 'No se crea ningún movimiento.');
        $this->assertEquals(1000, $this->saldo_de($e['cuenta_titular']));
    }

    /**
     * CA5: cliente de otro dueño, inexistente o borrado (soft delete) -> 422 y nada creado.
     *
     * @group current-acount
     * @test
     */
    public function rechaza_un_cliente_ajeno_inexistente_o_borrado()
    {
        $this->entrar();
        $e = $this->escenario('CA5');

        // Otro dueño, creado dentro de la transacción del test (la columna clients.user_id tiene FK).
        $otro_dueno = User::create([
            'name'     => 'Otro comercio (test)',
            'email'    => 'otro-comercio-pago-terceros@example.test',
            'password' => 'sintetica',
        ]);

        $ajeno = Client::create(['name' => 'Cliente de otro dueño', 'user_id' => $otro_dueno->id]);

        $borrado = Client::create(['name' => 'Cliente borrado', 'user_id' => 500]);
        $borrado->delete();

        $ids = [
            'ajeno'       => $ajeno->id,
            'inexistente' => 999999999,
            'borrado'     => $borrado->id,
        ];

        $antes = $this->cantidad_de_movimientos();

        foreach ($ids as $caso => $id) {

            $response = $this->postJson('api/current-acount/pago', $this->payload_pago($e, 400, [
                'third_party_client_id' => $id,
            ]));

            $response->assertStatus(422);
            $this->assertEquals(self::MENSAJE_NO_EXISTE, $response->json('message'), 'Caso '.$caso);
            $this->assertEquals($antes, $this->cantidad_de_movimientos(), 'Caso '.$caso.': no se crea nada.');
        }

        $this->assertEquals(1000, $this->saldo_de($e['cuenta_titular']));
    }

    /**
     * CA6: en la cuenta de un proveedor un tercero se rechaza con 422.
     *
     * @group current-acount
     * @test
     */
    public function rechaza_tercero_en_cuenta_de_proveedor()
    {
        $this->entrar();
        $e = $this->escenario('CA6');

        $provider_id = \App\Models\Provider::create(['name' => 'Proveedor del tercero', 'user_id' => 500])->id;

        $cuenta_proveedor = CreditAccount::create([
            'model_name' => 'provider',
            'model_id'   => $provider_id,
            'moneda_id'  => 1,
            'user_id'    => 500,
        ]);

        $antes = $this->cantidad_de_movimientos();

        $response = $this->postJson('api/current-acount/pago', $this->payload_pago($e, 400, [
            'credit_account_id'     => $cuenta_proveedor->id,
            'model_name'            => 'provider',
            'model_id'              => $provider_id,
            'third_party_client_id' => $e['tercero']->id,
        ]));

        $response->assertStatus(422);
        $this->assertEquals(self::MENSAJE_SOLO_CLIENTES, $response->json('message'));
        $this->assertEquals($antes, $this->cantidad_de_movimientos(), 'No se crea ningún movimiento.');
    }

    /**
     * CA7: la lista muestra al tercero en los dos caminos de carga (de siempre y por período) y
     * después de borrar al tercero.
     *
     * @group current-acount
     * @test
     */
    public function la_lista_muestra_al_tercero_en_los_dos_caminos_y_aunque_se_borre()
    {
        $this->entrar();
        $e = $this->escenario('CA7');

        $response = $this->postJson('api/current-acount/pago', $this->payload_pago($e, 400, [
            'third_party_client_id' => $e['tercero']->id,
        ]));

        $response->assertStatus(201);

        $pago_id = (int) $response->json('current_acount.id');

        $urls = [
            'de siempre' => 'api/current-acount/'.$e['cuenta_titular']->id.'/10',
            'por período' => 'api/current-acount/'.$e['cuenta_titular']->id.'/10?desde='.Carbon::now()->format('Y-m-d'),
        ];

        foreach ($urls as $camino => $url) {

            $fila = $this->fila_del_pago($url, $pago_id);

            $this->assertNotNull($fila, 'Camino '.$camino.': el pago tiene que estar en la lista.');
            $this->assertNotNull($fila['third_party_client'] ?? null, 'Camino '.$camino.': falta el tercero.');
            $this->assertEquals($e['tercero']->id, $fila['third_party_client']['id']);
            $this->assertEquals('Juan Tercero', $fila['third_party_client']['name']);
            $this->assertEquals('20111111112', $fila['third_party_client']['cuit']);
        }

        // El tercero se borra (soft delete): el pago sigue diciendo quién pagó.
        $e['tercero']->delete();

        foreach ($urls as $camino => $url) {

            $fila = $this->fila_del_pago($url, $pago_id);

            $this->assertNotNull($fila['third_party_client'] ?? null, 'Camino '.$camino.': falta el tercero borrado.');
            $this->assertEquals('Juan Tercero', $fila['third_party_client']['name']);
        }
    }

    /**
     * Busca en la lista (GET) la fila del pago.
     *
     * @param string $url
     * @param int $pago_id
     * @return array|null
     */
    protected function fila_del_pago($url, $pago_id)
    {
        $lista = $this->getJson($url);

        $lista->assertStatus(200);

        foreach ($lista->json('models') as $movimiento) {

            if ((int) $movimiento['id'] === $pago_id) {
                return $movimiento;
            }
        }

        return null;
    }

    /**
     * CA8: texto del recibo con CUIT, con DNI, sin documento y sin tercero.
     *
     * @group current-acount
     * @test
     */
    public function texto_del_recibo_con_cuit_dni_sin_documento_y_sin_tercero()
    {
        $this->entrar();
        $e = $this->escenario('CA8');

        $response = $this->postJson('api/current-acount/pago', $this->payload_pago($e, 100, [
            'third_party_client_id' => $e['tercero']->id,
        ]));

        $response->assertStatus(201);

        $pago_con_cuit = CurrentAcount::find((int) $response->json('current_acount.id'));

        $this->assertEquals(
            'Pago realizado por Juan Tercero (CUIT 20111111112)',
            ThirdPartyPaymentHelper::receipt_text($pago_con_cuit)
        );

        $con_dni = Client::create(['name' => 'Ana Dni', 'dni' => '30111222', 'user_id' => 500]);
        $sin_documento = Client::create(['name' => 'Pedro Sin Doc', 'user_id' => 500]);

        $pago_con_dni = CurrentAcount::find(
            (int) $this->postJson('api/current-acount/pago', $this->payload_pago($e, 100, [
                'third_party_client_id' => $con_dni->id,
            ]))->assertStatus(201)->json('current_acount.id')
        );

        $pago_sin_documento = CurrentAcount::find(
            (int) $this->postJson('api/current-acount/pago', $this->payload_pago($e, 100, [
                'third_party_client_id' => $sin_documento->id,
            ]))->assertStatus(201)->json('current_acount.id')
        );

        $pago_sin_tercero = CurrentAcount::find(
            (int) $this->postJson('api/current-acount/pago', $this->payload_pago($e, 100))
                ->assertStatus(201)->json('current_acount.id')
        );

        $this->assertEquals('Pago realizado por Ana Dni (DNI 30111222)', ThirdPartyPaymentHelper::receipt_text($pago_con_dni));
        $this->assertEquals('Pago realizado por Pedro Sin Doc', ThirdPartyPaymentHelper::receipt_text($pago_sin_documento));
        $this->assertNull(ThirdPartyPaymentHelper::receipt_text($pago_sin_tercero));
    }

    /**
     * CA8: el PDF del recibo (que no se ejecuta en PHPUnit) llama al helper y dibuja 'PAGADO POR:'.
     * Se verifica leyendo el fuente, como los demás tests de PDF.
     *
     * @group current-acount
     * @test
     */
    public function el_recibo_imprime_el_texto()
    {
        $fuente = file_get_contents(
            base_path('app/Http/Controllers/Pdf/CurrentAcount/NewPagoPdf.php')
        );

        $this->assertStringContainsString(
            'ThirdPartyPaymentHelper::receipt_text',
            $fuente,
            'NewPagoPdf tiene que pedirle el texto al helper.'
        );
        $this->assertStringContainsString(
            'PAGADO POR:',
            $fuente,
            'NewPagoPdf tiene que dibujar la fila PAGADO POR:.'
        );
    }

    /**
     * CA9: borrar el pago devuelve el saldo del titular y no deja nada colgado en el tercero.
     *
     * @group current-acount
     * @test
     */
    public function borrar_el_pago_no_deja_nada_colgado()
    {
        $this->entrar();
        $e = $this->escenario('CA9');

        $response = $this->postJson('api/current-acount/pago', $this->payload_pago($e, 400, [
            'third_party_client_id' => $e['tercero']->id,
        ]));

        $response->assertStatus(201);

        $pago_id = (int) $response->json('current_acount.id');

        // Sólo vale si el pago realmente se asentó con tercero (si no, el borrado no prueba nada).
        $this->assertEquals($e['tercero']->id, CurrentAcount::find($pago_id)->third_party_client_id);

        $this->deleteJson('api/current-acount/client/'.$pago_id)->assertSuccessful();

        $this->assertNull(CurrentAcount::find($pago_id), 'El pago ya no existe.');
        $this->assertEquals(1000, $this->saldo_de($e['cuenta_titular']), 'El saldo del titular vuelve a 1000.');
        $this->assertNotNull(Client::find($e['tercero']->id), 'El tercero sigue existiendo.');
        $this->assertEquals(0, $this->saldo_de($e['cuenta_tercero']));
        $this->assertEquals(0, CurrentAcount::where('credit_account_id', $e['cuenta_tercero']->id)->count());
    }

    /**
     * CA10: registrar() sin la clave (como lo llaman el endoso y el asistente) deja el tercero en
     * null, y CLAVES conoce la clave nueva.
     *
     * @group current-acount
     * @test
     */
    public function registrar_sin_la_clave_deja_el_tercero_en_null()
    {
        $this->entrar();
        $e = $this->escenario('CA10');

        $this->assertContains(
            'third_party_client_id',
            CurrentAcountPagoAltaHelper::CLAVES,
            'CLAVES tiene que incluir third_party_client_id.'
        );

        $metodo = CurrentAcountPaymentMethod::first();

        $pago = CurrentAcountPagoAltaHelper::registrar([
            'credit_account_id'              => $e['cuenta_titular']->id,
            'model_name'                     => 'client',
            'model_id'                       => $e['titular']->id,
            // Copia del payload de los llamadores reales (ChequeController, PropuestaPagoIaHelper): mandan is_provisorio = 0.
            'is_provisorio'                  => 0,
            'haber'                          => 200,
            'description'                    => 'Pago por helper sin tercero',
            'current_date'                   => 1,
            'current_acount_payment_methods' => [
                [
                    'current_acount_payment_method_id' => $metodo->id,
                    'amount'                           => 200,
                    'caja_id'                          => null,
                ],
            ],
        ]);

        $this->assertNotNull($pago->id);
        $this->assertNull(CurrentAcount::find($pago->id)->third_party_client_id);
        $this->assertEquals(800, $this->saldo_de($e['cuenta_titular']));
    }
}
