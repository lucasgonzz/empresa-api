<?php

namespace Tests\Feature\Contabilidad;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - un comercio SIN la extension no ve ni sufre cambios (CA17), y con la extension
 * Vender solo anota una fila en la bandeja de eventos sin frenarse (CA18).
 *
 * Cubre: cero SQL contable durante las operaciones de negocio sin la extension (el gate no toca la
 * base en regimen), los endpoints en 403, el programador de tareas sin los comandos de contabilidad,
 * exactamente una sentencia sobre `accounting_events` dentro de la venta con la extension y ninguna
 * sobre `journal_entries`, y que una falla de la bandeja no tire la venta.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Sin_extension_no_cambia_nada_Test extends ContabilidadTestCase
{
    /**
     * Cuenta cuantas sentencias de una lista mencionan una tabla (o prefijo) en su texto.
     *
     * @param array $consultas
     * @param string $patron  Expresion regular (sin delimitadores).
     * @return array  Las sentencias que coinciden.
     */
    protected function sentencias_que_tocan(array $consultas, $patron)
    {
        $coinciden = [];

        foreach ($consultas as $sql) {

            if (preg_match('/'.$patron.'/i', $sql)) {
                $coinciden[] = $sql;
            }
        }

        return $coinciden;
    }

    /**
     * Reconstruye el programador de tareas con el estado actual de las extensiones (el kernel lo arma
     * al arrancar la aplicacion) y devuelve los comandos programados.
     *
     * @return array  Textos de comando de cada evento programado.
     */
    protected function comandos_programados()
    {
        $kernel = app(\Illuminate\Contracts\Console\Kernel::class);

        $metodo = new \ReflectionMethod($kernel, 'defineConsoleSchedule');
        $metodo->setAccessible(true);
        $metodo->invoke($kernel);

        $comandos = [];

        foreach (app(Schedule::class)->events() as $evento) {
            $comandos[] = (string) $evento->command;
        }

        return $comandos;
    }

    /**
     * CA17: sin la extension, las operaciones de negocio no ejecutan ni una SQL contable (ni
     * `accounting_*` ni `journal_entr*`) y el gate no toco la base en regimen (`$db_hits` = 0).
     *
     * @group contabilidad
     * @test
     */
    public function test_sin_extension_cero_sql_contable()
    {
        /* Precondicion armada adentro del test: el dueño no tiene la extension. */
        $this->quitar_extension_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');
        $articulo = $this->articulo_con_costo('zz Articulo sin extension', 600);
        $cliente = $this->crear_cliente_cc('zz Cliente sin extension');
        $proveedor = $this->crear_proveedor_cc('zz Proveedor sin extension');
        $concepto = $this->crear_concepto_de_gasto('Luz');
        $cheque = $this->cobrar_con_cheque($cliente, 300, 'SIN-EXT');

        $caja = $caja->fresh();

        /* El gate se precalienta: despues de esto no puede volver a la base. */
        $this->assertFalse(AccountingGate::owner_enabled($this->usuario()->id), 'Sin la extension el gate dice que no.');
        AccountingGate::any_owner_enabled();
        AccountingGate::$db_hits = 0;

        /** Sentencias ejecutadas durante las operaciones. */
        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        $this->venta_a_cuenta_corriente($articulo, 1, 1210, $cliente);
        $this->venta_de_contado($articulo, 1, 1000, $caja);
        $this->compra_con_factura($proveedor, 10000, 2100, 300, 250, '2030-06-01');
        $this->registrar_pago('client', $cliente->id, [$this->fila_de_pago('Efectivo', 200, $caja->id)]);
        $this->crear_gasto_en_efectivo($concepto, 1210, 210, $caja);

        $this->postJson('api/movimiento-caja', [
            'concepto_movimiento_caja_id' => \App\Models\MovimientoCaja::CONCEPTO_VARIOS,
            'ingreso'                     => 500,
            'egreso'                      => null,
            'notas'                       => 'Manual sin extension',
            'caja_id'                     => $caja->id,
            'apertura_caja_id'            => $caja->current_apertura_caja_id,
        ])->assertStatus(201);

        $this->avanzar_reloj();

        $this->putJson('api/cheque/cobrar', ['cheque_id' => $cheque->id, 'caja_id' => $caja->id])->assertStatus(200);

        $this->assertGreaterThan(20, count($consultas), 'El listener tiene que haber visto las consultas de las operaciones.');

        $contables = $this->sentencias_que_tocan($consultas, 'accounting_|journal_entr');

        $this->assertCount(0, $contables, 'Sin la extension no puede haber SQL contable. Primera: '.(isset($contables[0]) ? $contables[0] : ''));

        $this->assertSame(0, AccountingGate::$db_hits, 'El gate no tiene que consultar la base en regimen.');
    }

    /**
     * CA17: todos los endpoints `api/contabilidad/*` contestan 403 sin la extension.
     *
     * @group contabilidad
     * @test
     */
    public function test_endpoints_403()
    {
        $this->quitar_extension_contabilidad();

        $lecturas = [
            'cuentas', 'roles', 'diario', 'mayor', 'sumas-y-saldos', 'pendientes', 'configuracion', 'asientos/1',
        ];

        foreach ($lecturas as $ruta) {
            $this->getJson('api/contabilidad/'.$ruta)->assertStatus(403);
        }

        $this->postJson('api/contabilidad/cuentas', ['code' => '9.9', 'name' => 'Intento', 'type' => 'asset'])->assertStatus(403);
        $this->putJson('api/contabilidad/cuentas/1', ['name' => 'Intento'])->assertStatus(403);
        $this->deleteJson('api/contabilidad/cuentas/1')->assertStatus(403);
        $this->putJson('api/contabilidad/roles/1', ['accounting_account_id' => 1])->assertStatus(403);
        $this->postJson('api/contabilidad/asientos', ['date' => '2030-06-01', 'description' => 'Intento', 'lines' => []])->assertStatus(403);
        $this->putJson('api/contabilidad/asientos/1', ['description' => 'Intento'])->assertStatus(403);
        $this->deleteJson('api/contabilidad/asientos/1')->assertStatus(403);
        $this->postJson('api/contabilidad/procesar')->assertStatus(403);
        $this->putJson('api/contabilidad/configuracion', ['locked_until' => '2030-06-30'])->assertStatus(403);
    }

    /**
     * CA17: sin la extension el programador de tareas no tiene los comandos de contabilidad.
     *
     * @group contabilidad
     * @test
     */
    public function test_schedule_sin_comandos()
    {
        $this->quitar_extension_contabilidad();

        $comandos = $this->comandos_programados();

        $this->assertNotEmpty($comandos, 'Precondicion: el programador tiene tareas.');

        foreach ($comandos as $comando) {
            $this->assertStringNotContainsString('contabilidad:', $comando, 'Sin la extension no se programa ningun comando de contabilidad.');
        }
    }

    /**
     * CA17 (control positivo): con la extension el programador tiene `contabilidad:procesar` cada
     * minuto y `contabilidad:conciliar` a las 04:20.
     *
     * @group contabilidad
     * @test
     */
    public function test_schedule_con_extension_tiene_los_dos_comandos()
    {
        $this->dar_extension_contabilidad();

        $programados = [];

        $kernel = app(\Illuminate\Contracts\Console\Kernel::class);

        $metodo = new \ReflectionMethod($kernel, 'defineConsoleSchedule');
        $metodo->setAccessible(true);
        $metodo->invoke($kernel);

        foreach (app(Schedule::class)->events() as $evento) {

            if (strpos((string) $evento->command, 'contabilidad:') !== false) {
                $programados[(string) $evento->command] = $evento->expression;
            }
        }

        $procesar = null;
        $conciliar = null;

        foreach ($programados as $comando => $expresion) {

            if (strpos($comando, 'contabilidad:procesar') !== false) {
                $procesar = $expresion;
            }

            if (strpos($comando, 'contabilidad:conciliar') !== false) {
                $conciliar = $expresion;
            }
        }

        $this->assertSame('* * * * *', $procesar, 'contabilidad:procesar corre cada minuto.');
        $this->assertSame('20 4 * * *', $conciliar, 'contabilidad:conciliar corre todas las noches a las 04:20.');
    }

    /**
     * CA18: con la extension, `POST api/sale` ejecuta exactamente una sentencia sobre
     * `accounting_events` y ninguna sobre `journal_entries`; el asiento aparece recien al procesar.
     *
     * @group contabilidad
     * @test
     */
    public function test_con_extension_vender_solo_encola()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo vender encola', 600);
        $cliente = $this->crear_cliente_cc('zz Cliente vender encola');

        /* Gate precalentado, igual que en regimen. */
        AccountingGate::owner_enabled($this->usuario()->id);
        AccountingGate::any_owner_enabled();

        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1210, $cliente);

        $eventos = $this->sentencias_que_tocan($consultas, 'accounting_events');
        $diario = $this->sentencias_que_tocan($consultas, 'journal_entr');

        $this->assertCount(1, $eventos, 'Vender deja exactamente una sentencia sobre accounting_events. Vistas: '.implode(' || ', $eventos));
        $this->assertStringContainsStringIgnoringCase('insert', $eventos[0], 'Y es el insert de la bandeja.');
        $this->assertCount(0, $diario, 'Vender no escribe ni lee asientos.');

        $this->assertCount(0, $this->asientos_de('sales', $venta->id), 'El asiento todavia no existe.');

        $this->procesar();

        $this->assertCount(1, $this->activos_de('sales', $venta->id), 'El asiento aparece recien al procesar.');
    }

    /**
     * CA18: si la bandeja de eventos falla, la venta igual se guarda (201). La falla se simula con un
     * listener que lanza una excepcion apenas se ejecuta una sentencia sobre `accounting_events`.
     *
     * @group contabilidad
     * @test
     */
    public function test_falla_de_la_bandeja_no_tira_la_venta()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo bandeja rota', 600);
        $cliente = $this->crear_cliente_cc('zz Cliente bandeja rota');

        $fallo_simulado = false;

        DB::listen(function ($consulta) use (&$fallo_simulado) {

            if (stripos($consulta->sql, 'accounting_events') !== false) {
                $fallo_simulado = true;
                throw new \RuntimeException('Falla simulada de la bandeja de eventos contables.');
            }
        });

        /* `venta_a_cuenta_corriente` exige el 201 del endpoint. */
        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1210, $cliente);

        $this->assertTrue($fallo_simulado, 'Precondicion: la venta intento escribir en la bandeja y fallo.');
        $this->assertNotNull(DB::table('sales')->where('id', $venta->id)->first(), 'La venta quedo guardada.');
        $this->assertEquals(1, DB::table('current_acounts')->where('sale_id', $venta->id)->count(), 'Y su cuenta corriente tambien.');
    }
}
