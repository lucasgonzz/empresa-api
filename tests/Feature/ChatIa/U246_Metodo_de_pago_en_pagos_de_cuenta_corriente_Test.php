<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Models\Client;
use App\Models\CurrentAcount;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261205, unidad U8 (problema F7, media) — `consultar_movimientos_de_cuenta_corriente` dice
 * con qué método se pagó cada pago.
 *
 * 🔴 EL CASO REAL (San Blas, conversación 61 del 04/12/2026): «¿cómo pagó Fulano sus últimos pagos, en efectivo o por
 * transferencia?». La herramienta devolvía las filas de la cuenta sin el método de cobro y el asistente sólo pudo decir
 * «los cinco pagos figuran sin método», que es lo único que la herramienta podía decir. El dato existe: la relación
 * `CurrentAcount::current_acount_payment_methods()` (pivot `current_acount_current_acount_payment_method`, con `amount`)
 * que el asistente no usaba. `consultar_datos` no lo salva (el pivot real no guarda `user_id`, y esa consulta filtra por él).
 *
 * Contrato: al FINAL de cada fila con `haber > 0`, `metodos_de_pago` = `[{metodo, monto}]` (monto = `amount` del pivot);
 * un pago sin ninguna fila de pivot trae `[]` («sin método cargado»). Las claves de siempre no cambian.
 *
 * Fixture (PLAN §6): un cliente con un pago de 5.000 (3.000 Efectivo + 2.000 Transferencia), otro de 1.500 Transferencia,
 * otro de 800 sin método y una venta de 10.000 al debe.
 *
 * Ningún test sale a la red. IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados.
 *
 * @group chat-ia
 */
class U246_Metodo_de_pago_en_pagos_de_cuenta_corriente_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    /** @var Client */
    protected $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $this->comercio = User::create([
            'name'     => 'Comercio U246',
            'email'    => 'u246-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $this->cliente = Client::create(['name' => 'Cliente U246', 'user_id' => $this->comercio->id]);

        $efectivo      = $this->metodo('Efectivo');
        $transferencia = $this->metodo('Transferencia');

        $base = Carbon::now()->subDays(10);

        // Una venta al debe (no es un pago: no lleva método).
        $this->movimiento(['detalle' => 'Venta U246', 'debe' => 10000, 'haber' => null, 'saldo' => 10000, 'status' => 'sin_pagar', 'created_at' => $base->copy()->addDay()]);

        // El pago de 5.000: 3.000 en efectivo y 2.000 por transferencia.
        $pago_mixto = $this->movimiento(['detalle' => 'Pago mixto U246', 'haber' => 5000, 'debe' => null, 'saldo' => 5000, 'status' => 'pago_from_client', 'created_at' => $base->copy()->addDays(2)]);
        $this->pivot($pago_mixto, $efectivo, 3000);
        $this->pivot($pago_mixto, $transferencia, 2000);

        // El pago de 1.500 por transferencia.
        $pago_transferencia = $this->movimiento(['detalle' => 'Pago transferencia U246', 'haber' => 1500, 'debe' => null, 'saldo' => 3500, 'status' => 'pago_from_client', 'created_at' => $base->copy()->addDays(3)]);
        $this->pivot($pago_transferencia, $transferencia, 1500);

        // El pago de 800 sin ninguna fila de método (como los de San Blas).
        $this->movimiento(['detalle' => 'Pago sin metodo U246', 'haber' => 800, 'debe' => null, 'saldo' => 2700, 'status' => 'pago_from_client', 'created_at' => $base->copy()->addDays(4)]);
    }

    /**
     * El método de pago por nombre (lo crea si el fixture de la base no lo trae).
     *
     * @param  string  $nombre
     * @return CurrentAcountPaymentMethod
     */
    protected function metodo($nombre)
    {
        $metodo = CurrentAcountPaymentMethod::where('name', $nombre)->whereNull('c_a_payment_method_type_id')->first();

        return is_null($metodo) ? CurrentAcountPaymentMethod::create(['name' => $nombre]) : $metodo;
    }

    /**
     * Un movimiento de la cuenta corriente del cliente.
     *
     * @param  array  $columnas
     * @return CurrentAcount
     */
    protected function movimiento(array $columnas)
    {
        return CurrentAcount::create(array_merge([
            'user_id'   => $this->comercio->id,
            'client_id' => $this->cliente->id,
        ], $columnas));
    }

    /**
     * Una fila del pivot de métodos de pago del movimiento (sin `user_id`: como lo deja el cobro real).
     *
     * @param  CurrentAcount  $movimiento
     * @param  CurrentAcountPaymentMethod  $metodo
     * @param  float  $monto
     * @return void
     */
    protected function pivot(CurrentAcount $movimiento, CurrentAcountPaymentMethod $metodo, $monto)
    {
        DB::table('current_acount_current_acount_payment_method')->insert([
            'current_acount_id'                => $movimiento->id,
            'current_acount_payment_method_id' => $metodo->id,
            'amount'                           => $monto,
            'created_at'                       => now(),
            'updated_at'                       => now(),
        ]);
    }

    /**
     * Los métodos de una fila ordenados por nombre, como `[metodo => monto]`.
     *
     * @param  array  $fila
     * @return array<string, float>
     */
    protected function metodos_de($fila)
    {
        $this->assertArrayHasKey('metodos_de_pago', $fila, 'La fila de un pago trae `metodos_de_pago`: ' . json_encode(array_keys($fila)));

        $metodos = [];

        foreach ($fila['metodos_de_pago'] as $metodo) {
            $metodos[$metodo['metodo']] = (float) $metodo['monto'];
        }

        ksort($metodos);

        return $metodos;
    }

    /**
     * CA25: los pagos traen `metodos_de_pago`: el mixto reparte 3.000 Efectivo + 2.000 Transferencia, el de transferencia
     * trae un solo método y el que no tiene método trae `[]`; la venta (debe) no lo trae o lo trae vacío; las claves de
     * siempre quedan idénticas y lo nuevo va al final.
     *
     * @test
     */
    public function los_pagos_traen_su_metodo()
    {
        $respuesta = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle((int) $this->comercio->id, (int) $this->cliente->id, 'haber');

        $this->assertSame(3, $respuesta['movimientos_encontrados'], 'Los tres pagos.');

        $por_monto = [];

        foreach ($respuesta['movimientos'] as $fila) {
            $por_monto[(int) $fila['haber']] = $fila;
        }

        $this->assertEquals(['Efectivo' => 3000.0, 'Transferencia' => 2000.0], $this->metodos_de($por_monto[5000]));
        $this->assertEquals(['Transferencia' => 1500.0], $this->metodos_de($por_monto[1500]));
        $this->assertSame([], $por_monto[800]['metodos_de_pago'], 'Un pago sin método cargado trae una lista vacía, no la omite.');

        // Las claves de siempre, intactas y en su orden; lo nuevo al final.
        $claves = array_keys($por_monto[5000]);

        $this->assertSame(
            ['movimiento_id', 'fecha', 'detalle', 'debe', 'haber', 'saldo', 'estado', 'venta_id', 'credit_account_id'],
            array_slice($claves, 0, 9)
        );
        $this->assertSame('metodos_de_pago', end($claves), 'Lo nuevo va al final de la fila.');

        // La venta al debe no es un pago: sin clave, o vacía.
        $todos = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle((int) $this->comercio->id, (int) $this->cliente->id, 'todos');

        $venta = null;

        foreach ($todos['movimientos'] as $fila) {
            if ($fila['debe'] > 0) {
                $venta = $fila;
            }
        }

        $this->assertNotNull($venta, 'La venta al debe está en «todos».');
        $this->assertTrue(!isset($venta['metodos_de_pago']) || $venta['metodos_de_pago'] === [], 'La venta (debe) no trae método de pago.');
    }

    /**
     * La descripción de la herramienta le explica al modelo qué es `metodos_de_pago` y qué decir si viene vacío.
     *
     * @test
     */
    public function la_descripcion_lo_dice()
    {
        $descripcion = '';

        foreach ((new AsistenteIaService())->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === 'consultar_movimientos_de_cuenta_corriente') {
                $descripcion = (string) $herramienta['description'];
            }
        }

        $this->assertNotSame('', $descripcion, 'consultar_movimientos_de_cuenta_corriente está entre las herramientas de lectura.');
        $this->assertTrue(strpos($descripcion, 'metodos_de_pago') !== false, 'La descripción explica `metodos_de_pago`.');
    }
}
