<?php

namespace Tests\Feature\CurrentAcount;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\Provider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t250-m82 (ticket 250, Arfren) — CA17: comando `cuenta_corriente:dirigir_nota_credito`, la reparación
 * controlada de una nota de crédito de proveedor que quedó aplicada a la deuda más vieja en lugar de la compra elegida.
 *
 * Contrato del comando (plan §2.2): `--cuenta=ID --nota=ID --destino=ID [--aplicar] [--respaldo=/ruta/abs.json]
 * [--revertir]`. Simula por defecto; con `--aplicar` exige un respaldo en una ruta absoluta fuera del código, persiste el
 * `to_pay_id` de la NC, recalcula la cuenta con la rutina existente y valida antes y después que no cambien importes,
 * fechas ni saldos. `--revertir` restaura exacto desde el respaldo. Independiente de la extensión. Todo sobre datos
 * sintéticos que crea cada test.
 *
 * Escenario: cuenta de proveedor con D_viejo 1.000 (2026-01), D_destino 500 (2026-02) y la NC de 300 (2026-03, `to_pay_id`
 * null) imputada FIFO a D_viejo. Reparar la dirige a D_destino: D_viejo 300 -> 0 y D_destino 0 -> 300.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 *
 * @group cuenta-corriente
 */
class Reparar_destino_de_nota_credito_Test extends EmpresaTestCase
{
    /** Nombre del comando. */
    const COMANDO = 'cuenta_corriente:dirigir_nota_credito';

    /** @var string Carpeta temporal (fuera del código) para los respaldos. */
    private $carpeta;

    /**
     * Crea la carpeta temporal de los respaldos.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->carpeta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cc-nc-destino-'.bin2hex(random_bytes(8));
        mkdir($this->carpeta, 0700);
    }

    /**
     * Borra la carpeta temporal.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        foreach (glob($this->carpeta.DIRECTORY_SEPARATOR.'*') ?: [] as $archivo) {
            if (is_file($archivo)) {
                unlink($archivo);
            }
        }

        rmdir($this->carpeta);

        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------
    // Armadores
    // ------------------------------------------------------------------------------------------

    /**
     * Crea un proveedor (o cliente) con su cuenta en pesos.
     *
     * @param string $tipo  'provider' | 'client'
     * @param int $moneda_id
     * @return \App\Models\CreditAccount
     */
    private function cuenta_nueva($tipo = 'provider', $moneda_id = 1)
    {
        $usuario = $this->app['auth']->user()->id;

        $duenio = $tipo === 'client'
            ? Client::create(['name' => 'zz NC destino '.bin2hex(random_bytes(3)), 'user_id' => $usuario, 'saldo_pesos' => 0])
            : Provider::create(['name' => 'zz NC destino '.bin2hex(random_bytes(3)), 'user_id' => $usuario, 'status' => 'active']);

        CreditAccountHelper::crear_credit_accounts($tipo, $duenio->id, $usuario);

        return CreditAccount::where('model_name', $tipo)->where('model_id', $duenio->id)->where('moneda_id', $moneda_id)->first();
    }

    /**
     * Un movimiento sembrado a mano (sin recalcular).
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param array $campos
     * @return \App\Models\CurrentAcount
     */
    private function movimiento($cuenta, $campos)
    {
        $base = [
            'credit_account_id' => $cuenta->id,
            'user_id'           => $cuenta->user_id,
            'moneda_id'         => $cuenta->moneda_id,
            'is_provisorio'     => 0,
            'pagandose'         => 0,
            'detalle'           => 'Movimiento de prueba',
            'status'            => isset($campos['haber']) ? 'pago_from_client' : 'sin_pagar',
        ];

        $base[$cuenta->model_name === 'client' ? 'client_id' : 'provider_id'] = $cuenta->model_id;

        return CurrentAcount::create(array_merge($base, $campos));
    }

    /**
     * Un movimiento con fecha 'Y-m-d' (hora fija).
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param string $fecha
     * @param array $campos
     * @return \App\Models\CurrentAcount
     */
    private function en_fecha($cuenta, $fecha, $campos)
    {
        return $this->movimiento($cuenta, array_merge($campos, ['created_at' => $fecha.' 10:00:00', 'updated_at' => $fecha.' 10:00:00']));
    }

    /**
     * El escenario del plan: D_viejo 1.000, D_destino 500 y la NC de 300 (sin destino) imputada FIFO a D_viejo.
     *
     * @param string $tipo  'provider' | 'client'
     * @param int $moneda_id
     * @return array cuenta, viejo, destino, nc
     */
    private function escenario($tipo = 'provider', $moneda_id = 1)
    {
        $cuenta = $this->cuenta_nueva($tipo, $moneda_id);

        $viejo = $this->en_fecha($cuenta, '2026-01-10', ['debe' => 1000, 'detalle' => 'Compra N°99']);
        $destino = $this->en_fecha($cuenta, '2026-02-10', ['debe' => 500, 'detalle' => 'Compra N°100']);
        $nc = $this->en_fecha($cuenta, '2026-03-10', ['haber' => 300, 'status' => 'nota_credito', 'detalle' => 'Nota Credito N°1', 'description' => 'compra N°100']);

        CurrentAcountHelper::check_saldos_y_pagos($cuenta->id);

        return ['cuenta' => $cuenta->fresh(), 'viejo' => $viejo->fresh(), 'destino' => $destino->fresh(), 'nc' => $nc->fresh()];
    }

    /**
     * Foto completa de una cuenta: movimientos (todo lo que el comando puede o no puede tocar), imputaciones y saldos.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @return array
     */
    private function foto($cuenta)
    {
        $movimientos = DB::table('current_acounts')->where('credit_account_id', $cuenta->id)->orderBy('id')->get();

        $ids = $movimientos->pluck('id')->all();

        $imputaciones = DB::table('pagado_por')->where(function ($q) use ($ids) {
            $q->whereIn('debe_id', $ids)->orWhereIn('haber_id', $ids);
        })->orderBy('debe_id')->orderBy('haber_id')->get(['debe_id', 'haber_id', 'pagado', 'total_pago', 'a_cubrir', 'fondos_iniciales', 'nuevos_fondos', 'remantente', 'created_at'])
            ->map(function ($fila) {
                return (array) $fila;
            })->all();

        $tabla = $cuenta->model_name === 'client' ? 'clients' : 'providers';

        return [
            'cuenta'       => (array) DB::table('credit_accounts')->where('id', $cuenta->id)->first(),
            'duenio'       => (array) DB::table($tabla)->where('id', $cuenta->model_id)->first(),
            'movimientos'  => $movimientos->map(function ($fila) {
                return (array) $fila;
            })->all(),
            'imputaciones' => $imputaciones,
        ];
    }

    /**
     * Lo que NUNCA puede cambiar: importes, fechas y saldos de los movimientos y de la cuenta y el proveedor.
     *
     * @param array $foto  Salida de `foto()`.
     * @return array
     */
    private function lo_intocable($foto)
    {
        $movimientos = [];

        foreach ($foto['movimientos'] as $fila) {
            $movimientos[$fila['id']] = [$fila['debe'], $fila['haber'], $fila['created_at'], $fila['saldo']];
        }

        return [$movimientos, $foto['cuenta']['saldo'], isset($foto['duenio']['saldo']) ? $foto['duenio']['saldo'] : null];
    }

    /**
     * Corre el comando y devuelve [exit, salida].
     *
     * @param array $opciones  Sin las tres obligatorias, que salen del escenario salvo que se las pise.
     * @param array $e  Escenario.
     * @return array
     */
    private function correr($opciones, $e)
    {
        $parametros = array_merge([
            '--cuenta'  => $e['cuenta']->id,
            '--nota'    => $e['nc']->id,
            '--destino' => $e['destino']->id,
        ], $opciones);

        // Precondición con mensaje claro: el comando tiene que estar registrado (rojo por la ausencia de la funcionalidad).
        $this->assertArrayHasKey(self::COMANDO, Artisan::all(), 'Falta el comando '.self::COMANDO.'.');

        $exit = Artisan::call(self::COMANDO, $parametros);

        return [$exit, Artisan::output()];
    }

    /**
     * Ruta del respaldo dentro de la carpeta temporal.
     *
     * @param string $nombre
     * @return string
     */
    private function ruta($nombre = 'respaldo.json')
    {
        return $this->carpeta.DIRECTORY_SEPARATOR.$nombre;
    }

    // ------------------------------------------------------------------------------------------
    // Los tests
    // ------------------------------------------------------------------------------------------

    /**
     * Sin `--aplicar` el comando simula: exit 0, muestra el diff y no escribe nada.
     *
     * @test
     */
    public function simular_no_escribe()
    {
        $e = $this->escenario();

        $this->assertEquals(300, (float) $e['viejo']->pagandose, 'Precondición: la NC está imputada a la deuda más vieja.');

        $antes = $this->foto($e['cuenta']);

        list($exit, $salida) = $this->correr([], $e);

        $this->assertSame(0, $exit, $salida);
        $this->assertStringContainsString('SIMULACIÓN: no se escribió nada', $salida);
        $this->assertStringContainsString('#'.$e['viejo']->id, $salida, 'El diff nombra la deuda que se libera.');
        $this->assertStringContainsString('#'.$e['destino']->id, $salida, 'El diff nombra la deuda destino.');
        $this->assertEquals($antes, $this->foto($e['cuenta']), 'Simular no escribe.');
        $this->assertSame([], glob($this->carpeta.DIRECTORY_SEPARATOR.'*'), 'Simular no deja archivos.');
    }

    /**
     * `--aplicar` sin respaldo, con ruta relativa o dentro del código se rechaza con exit 1 y sin escribir.
     *
     * @test
     */
    public function aplicar_exige_respaldo_protegido()
    {
        $e = $this->escenario();

        $antes = $this->foto($e['cuenta']);

        $casos = [
            'sin respaldo'     => [],
            'ruta relativa'    => ['--respaldo' => 'respaldo-relativo.json'],
            'dentro del código' => ['--respaldo' => base_path('storage'.DIRECTORY_SEPARATOR.'respaldo-nc-destino.json')],
            'carpeta inexistente' => ['--respaldo' => $this->carpeta.DIRECTORY_SEPARATOR.'no-existe'.DIRECTORY_SEPARATOR.'respaldo.json'],
        ];

        foreach ($casos as $nombre => $opciones) {

            list($exit, $salida) = $this->correr(array_merge(['--aplicar' => true], $opciones), $e);

            $this->assertSame(1, $exit, $nombre.': '.$salida);
            $this->assertEquals($antes, $this->foto($e['cuenta']), $nombre.': no se escribió nada.');
        }

        $this->assertFileDoesNotExist(base_path('storage'.DIRECTORY_SEPARATOR.'respaldo-nc-destino.json'));
        $this->assertFileDoesNotExist(base_path('respaldo-relativo.json'));
    }

    /**
     * `--aplicar --respaldo`: la NC queda dirigida, D_destino absorbe los 300 y D_viejo queda libre; importes, fechas y saldos
     * no cambian; el JSON trae `antes` y `despues`; la segunda corrida dice que ya está aplicada y no cambia nada.
     *
     * @test
     */
    public function aplicar_dirige_sin_tocar_importes_fechas_ni_saldos()
    {
        $e = $this->escenario();

        $antes = $this->foto($e['cuenta']);

        list($exit, $salida) = $this->correr(['--aplicar' => true, '--respaldo' => $this->ruta()], $e);

        $this->assertSame(0, $exit, $salida);

        $this->assertEquals($e['destino']->id, $e['nc']->fresh()->to_pay_id, 'La NC queda con su destino.');
        $this->assertSame('pagandose', $e['destino']->fresh()->status);
        $this->assertEquals(300, (float) $e['destino']->fresh()->pagandose);
        $this->assertSame('sin_pagar', $e['viejo']->fresh()->status);
        $this->assertEquals(0, (float) $e['viejo']->fresh()->pagandose);

        $despues = $this->foto($e['cuenta']);

        $this->assertEquals($this->lo_intocable($antes), $this->lo_intocable($despues), 'Importes, fechas y saldos no cambian.');
        $this->assertEquals(
            [[(int) $e['destino']->id, (int) $e['nc']->id, 300.0]],
            DB::table('pagado_por')->where('haber_id', $e['nc']->id)->get()->map(function ($f) {
                return [(int) $f->debe_id, (int) $f->haber_id, (float) $f->pagado];
            })->all(),
            'La NC imputa sus 300 a D_destino.'
        );

        $this->assertFileExists($this->ruta());
        $respaldo = json_decode(file_get_contents($this->ruta()), true);

        $this->assertIsArray($respaldo);
        $this->assertArrayHasKey('antes', $respaldo);
        $this->assertArrayHasKey('despues', $respaldo);

        // Segunda corrida: ya está aplicada y no cambia nada.
        list($exit_2, $salida_2) = $this->correr(['--aplicar' => true, '--respaldo' => $this->ruta('segundo.json')], $e);

        $this->assertSame(0, $exit_2, $salida_2);
        $this->assertStringContainsString('ya está aplicada', $salida_2);
        $this->assertEquals($despues, $this->foto($e['cuenta']), 'Repetir no cambia nada.');
    }

    /**
     * La segunda corrida (idempotencia) también en simulación: dice "ya está aplicada" y no escribe.
     *
     * @test
     */
    public function es_idempotente()
    {
        $e = $this->escenario();

        $this->correr(['--aplicar' => true, '--respaldo' => $this->ruta()], $e);

        $aplicada = $this->foto($e['cuenta']);

        list($exit, $salida) = $this->correr([], $e);

        $this->assertSame(0, $exit, $salida);
        $this->assertStringContainsString('ya está aplicada', $salida);
        $this->assertEquals($aplicada, $this->foto($e['cuenta']));
    }

    /**
     * `--revertir` simula por defecto; con `--aplicar --respaldo` deja la cuenta EXACTAMENTE como estaba antes.
     *
     * @test
     */
    public function revertir_vuelve_exacto()
    {
        $e = $this->escenario();

        $antes = $this->foto($e['cuenta']);

        $this->correr(['--aplicar' => true, '--respaldo' => $this->ruta()], $e);

        $aplicada = $this->foto($e['cuenta']);

        $this->assertNotEquals($antes, $aplicada, 'Precondición: la reparación cambió algo.');

        // Simulación de la reversión: no escribe.
        list($exit, $salida) = $this->correr(['--revertir' => true, '--respaldo' => $this->ruta()], $e);

        $this->assertSame(0, $exit, $salida);
        $this->assertStringContainsString('SIMULACIÓN: no se escribió nada', $salida);
        $this->assertEquals($aplicada, $this->foto($e['cuenta']), 'Simular la reversión no escribe.');

        // Reversión real.
        list($exit, $salida) = $this->correr(['--revertir' => true, '--aplicar' => true, '--respaldo' => $this->ruta()], $e);

        $this->assertSame(0, $exit, $salida);
        $this->assertNull($e['nc']->fresh()->to_pay_id, 'La NC vuelve a no tener destino.');
        $this->assertEquals($antes, $this->foto($e['cuenta']), 'La cuenta vuelve idéntica a la foto previa.');
    }

    /**
     * Rechazos (exit 1, nada escrito): NC con otro destino, destino ajeno / pagado después de recalcular / pago / provisorio,
     * NC de otra cuenta, duplicado y cuenta de cliente.
     *
     * @test
     */
    public function rechaza_destino_o_nota_invalidos_y_duplicados()
    {
        $casos = ['nc_con_otro_destino', 'destino_de_otra_cuenta', 'destino_pagado_al_recalcular', 'destino_es_un_pago', 'destino_provisorio',
            'nc_de_otra_cuenta', 'duplicado_por_to_pay_id', 'duplicado_por_devolucion', 'cuenta_de_cliente'];

        foreach ($casos as $caso) {

            $e = $this->escenario($caso === 'cuenta_de_cliente' ? 'client' : 'provider');
            $cuentas = [$e['cuenta']];
            $opciones = [];

            switch ($caso) {
                case 'nc_con_otro_destino':
                    $otro = $this->en_fecha($e['cuenta'], '2026-02-20', ['debe' => 200, 'detalle' => 'Compra N°101']);
                    $e['nc']->update(['to_pay_id' => $otro->id]);
                    CurrentAcountHelper::check_saldos_y_pagos($e['cuenta']->id);
                    break;

                case 'destino_de_otra_cuenta':
                    $otra_cuenta = $this->cuenta_nueva();
                    $ajeno = $this->en_fecha($otra_cuenta, '2026-02-10', ['debe' => 500, 'detalle' => 'Compra N°900']);
                    CurrentAcountHelper::check_saldos_y_pagos($otra_cuenta->id);
                    $opciones = ['--destino' => $ajeno->id];
                    $cuentas[] = $otra_cuenta;
                    break;

                case 'destino_pagado_al_recalcular':
                    // Un pago dirigido anterior a la NC ya salda D_destino: la NC no tendría qué imputarle.
                    $this->en_fecha($e['cuenta'], '2026-03-01', ['haber' => 500, 'to_pay_id' => $e['destino']->id, 'detalle' => 'Pago dirigido']);
                    CurrentAcountHelper::check_saldos_y_pagos($e['cuenta']->id);
                    break;

                case 'destino_es_un_pago':
                    $pago = $this->en_fecha($e['cuenta'], '2026-03-20', ['haber' => 50, 'detalle' => 'Pago']);
                    CurrentAcountHelper::check_saldos_y_pagos($e['cuenta']->id);
                    $opciones = ['--destino' => $pago->id];
                    break;

                case 'destino_provisorio':
                    $provisorio = $this->en_fecha($e['cuenta'], '2026-02-15', ['debe' => 300, 'is_provisorio' => 1, 'detalle' => 'Compra provisoria']);
                    $opciones = ['--destino' => $provisorio->id];
                    break;

                case 'nc_de_otra_cuenta':
                    $otra_cuenta = $this->cuenta_nueva();
                    $this->en_fecha($otra_cuenta, '2026-01-10', ['debe' => 400, 'detalle' => 'Compra N°901']);
                    $nc_ajena = $this->en_fecha($otra_cuenta, '2026-03-10', ['haber' => 100, 'status' => 'nota_credito', 'detalle' => 'Nota Credito N°2']);
                    CurrentAcountHelper::check_saldos_y_pagos($otra_cuenta->id);
                    $opciones = ['--nota' => $nc_ajena->id];
                    $cuentas[] = $otra_cuenta;
                    break;

                case 'duplicado_por_to_pay_id':
                    // Otra NC de la cuenta ya está dirigida a D_destino.
                    $this->en_fecha($e['cuenta'], '2026-03-15', ['haber' => 50, 'status' => 'nota_credito', 'detalle' => 'Nota Credito N°3', 'to_pay_id' => $e['destino']->id]);
                    CurrentAcountHelper::check_saldos_y_pagos($e['cuenta']->id);
                    break;

                case 'duplicado_por_devolucion':
                    // Otra NC de la cuenta ya es la devolución de la compra de D_destino.
                    $compra_id = \App\Models\ProviderOrder::create(['user_id' => $e['cuenta']->user_id, 'provider_id' => $e['cuenta']->model_id,
                        'total' => 500, 'moneda_id' => 1, 'created_at' => '2026-02-10 10:00:00'])->id;
                    $e['destino']->update(['provider_order_id' => $compra_id]);
                    $this->en_fecha($e['cuenta'], '2026-03-15', ['haber' => 50, 'status' => 'nota_credito', 'detalle' => 'Nota Credito N°4', 'devolucion_provider_order_id' => $compra_id]);
                    CurrentAcountHelper::check_saldos_y_pagos($e['cuenta']->id);
                    break;

                case 'cuenta_de_cliente':
                    break;
            }

            $antes = [];

            foreach ($cuentas as $cuenta) {
                $antes[$cuenta->id] = $this->foto($cuenta);
            }

            list($exit, $salida) = $this->correr(array_merge(['--aplicar' => true, '--respaldo' => $this->ruta($caso.'.json')], $opciones), $e);

            $this->assertSame(1, $exit, $caso.': '.$salida);

            foreach ($cuentas as $cuenta) {
                $this->assertEquals($antes[$cuenta->id], $this->foto($cuenta), $caso.': nada escrito.');
            }

            $this->assertFileDoesNotExist($this->ruta($caso.'.json'), $caso.': no escribe respaldo si rechaza.');
        }
    }

    /**
     * Una cuenta que ya tenía diferencias ajenas a la NC (la rutina existente la dejaría distinta de como está) se muestra,
     * pero `--aplicar` se niega: no se mezcla esta reparación con arreglos que nadie pidió.
     *
     * @test
     */
    public function rechaza_cuenta_con_diferencias_previas()
    {
        $e = $this->escenario();

        // Diferencia previa ajena a la NC: una deuda marcada pagada sin que nada la haya pagado.
        DB::table('current_acounts')->where('id', $e['destino']->id)->update(['status' => 'pagado', 'pagandose' => 500]);

        $antes = $this->foto($e['cuenta']);

        list($exit, $salida) = $this->correr(['--aplicar' => true, '--respaldo' => $this->ruta()], $e);

        $this->assertSame(1, $exit, $salida);
        $this->assertEquals($antes, $this->foto($e['cuenta']), 'No escribe.');
        $this->assertFileDoesNotExist($this->ruta());
    }

    /**
     * Otra cuenta del mismo proveedor (la de dólares) queda idéntica.
     *
     * @test
     */
    public function no_toca_otra_cuenta()
    {
        $e = $this->escenario();

        $cuenta_usd = CreditAccount::where('model_name', 'provider')->where('model_id', $e['cuenta']->model_id)->where('moneda_id', 2)->first();

        $this->assertNotNull($cuenta_usd, 'Precondición: el proveedor tiene su cuenta en dólares.');

        $this->en_fecha($cuenta_usd, '2026-01-10', ['debe' => 90, 'detalle' => 'Compra USD']);
        $this->en_fecha($cuenta_usd, '2026-03-10', ['haber' => 20, 'status' => 'nota_credito', 'detalle' => 'Nota Credito USD']);
        CurrentAcountHelper::check_saldos_y_pagos($cuenta_usd->id);

        $antes_usd = $this->foto($cuenta_usd);

        list($exit, $salida) = $this->correr(['--aplicar' => true, '--respaldo' => $this->ruta()], $e);

        $this->assertSame(0, $exit, $salida);
        $this->assertEquals($e['destino']->id, $e['nc']->fresh()->to_pay_id, 'Precondición: la reparación se aplicó.');
        $this->assertEquals($antes_usd, $this->foto($cuenta_usd), 'La otra cuenta del proveedor no se toca.');
    }
}
