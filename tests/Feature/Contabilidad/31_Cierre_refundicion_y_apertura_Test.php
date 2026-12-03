<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b2), CA13, CA14 y CA15 - cierre de ejercicio: refundicion de resultados a "Resultado del
 * ejercicio" (3.3), asiento de cierre, asiento de apertura espejo del anterior, asignacion de 3.3 a
 * "Resultados no asignados" (3.2), creacion del ejercicio siguiente y bloqueo de fechas.
 *
 * Escenario de `escenario_de_estados()`: resultado del ejercicio 01/06/2030 al 31/12/2030 de 3.000 (ventas
 * 10.000, costo 6.000, gastos 1.000). El cierre se hace con el reloj en el 05/01/2031.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Cierre_refundicion_y_apertura_Test extends LibrosYCierreTestCase
{
    /**
     * Arma el escenario, toma las fotos de antes del cierre y deja el reloj en el 05/01/2031.
     *
     * @return array  ['ejercicio' => array, 'antes' => balance al 31/12/2030, 'escenario' => array]
     */
    protected function escenario_listo_para_cerrar()
    {
        $escenario = $this->escenario_de_estados();

        $ejercicio = $this->ejercicio_que_empieza('2030-06-01');

        $this->assertNotNull($ejercicio, 'El primer ejercicio empieza en la fecha de activacion.');
        $this->assertSame('2030-12-31', substr((string) $ejercicio['end_date'], 0, 10), 'Termina el 31/12 del año de activacion.');
        $this->assertSame('open', $ejercicio['status']);

        $this->assertNull(
            DB::table('accounting_settings')->where('user_id', $this->usuario()->id)->value('locked_until'),
            'Precondicion: el dueño no tiene periodos cerrados.'
        );

        $antes = $this->balance('2030-12-31');

        $this->mover_reloj('2031-01-05');

        return ['ejercicio' => $ejercicio, 'antes' => $antes, 'escenario' => $escenario];
    }

    /**
     * Fecha de cierre configurada del dueño, 'Y-m-d' o null.
     *
     * @return string|null
     */
    protected function locked_until()
    {
        $valor = $this->getJson('api/contabilidad/configuracion')->assertStatus(200)->json('model.locked_until');

        return is_null($valor) ? null : substr((string) $valor, 0, 10);
    }

    /**
     * CA13: el cierre genera el asiento de refundicion del 31/12/2030 (ingresos y egresos contra 3.3), todas
     * las cuentas de resultados quedan en cero a esa fecha, el estado de resultados del ejercicio sigue
     * dando 3.000 y el balance no cambia salvo que 3.3 vale 3.000 y el renglon sin cerrar vale 0.
     *
     * @group contabilidad
     * @test
     */
    public function test_refundicion()
    {
        $listo = $this->escenario_listo_para_cerrar();
        $id = (int) $listo['ejercicio']['id'];

        $this->cerrar_ejercicio($id)->assertStatus(200);

        $asientos = $this->asientos_del_cierre('fiscal_year_result', $id);

        $this->assertCount(1, $asientos, 'Un asiento de refundicion.');
        $this->assertSame('active', $asientos[0]->status);
        $this->assertSame('2030-12-31', substr((string) $asientos[0]->date, 0, 10), 'Se fecha en el fin del ejercicio.');
        $this->assertSame(0, (int) $asientos[0]->is_manual, 'Es automatico: no se edita a mano.');

        $subcuenta = DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', 'zz Servicios del ejercicio')->value('code');

        $this->assert_lineas($asientos[0]->id, [
            '4.1'      => [10000, 0],
            '5.1'      => [0, 6000],
            $subcuenta => [0, 1000],
            '3.3'      => [0, 3000],
        ], 'Refundicion');
        $this->assert_balancea($asientos[0]->id);

        /* Todas las cuentas de resultados suman cero al 31/12/2030. */
        $resultados = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('accounting_accounts', 'accounting_accounts.id', '=', 'journal_entry_lines.accounting_account_id')
            ->where('journal_entries.user_id', $this->usuario()->id)
            ->whereIn('accounting_accounts.type', ['income', 'expense'])
            ->where('journal_entries.date', '<=', '2030-12-31')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.credit), 0) - COALESCE(SUM(journal_entry_lines.debit), 0) as saldo')
            ->value('saldo');

        $this->assertEqualsWithDelta(0, (float) $resultados, self::DELTA, 'Ingresos y egresos quedan en cero tras la refundicion.');

        /* El estado de resultados del ejercicio sigue mostrando 3.000 (excluye la refundicion). */
        $estado = $this->estado_de_resultados('2030-06-01', '2030-12-31');

        $this->assertEqualsWithDelta(3000, (float) $estado['resultado'], self::DELTA, 'El estado de resultados no pierde el resultado.');
        $this->assertEqualsWithDelta(10000, (float) $this->nodo($estado['ingresos']['cuentas'], '4.1')['balance'], self::DELTA, 'Ventas del ejercicio');

        /* El balance: lo mismo que antes, con 3.3 en 3.000 y el renglon virtual en 0. */
        $despues = $this->balance('2030-12-31');

        $this->assertTrue($despues['cuadra']);
        $this->assertEqualsWithDelta((float) $listo['antes']['activo']['total'], (float) $despues['activo']['total'], self::DELTA, 'Activo igual');
        $this->assertEqualsWithDelta((float) $listo['antes']['pasivo']['total'], (float) $despues['pasivo']['total'], self::DELTA, 'Pasivo igual');
        $this->assertEqualsWithDelta((float) $listo['antes']['patrimonio_neto']['total'], (float) $despues['patrimonio_neto']['total'], self::DELTA, 'Patrimonio neto igual');
        $this->assertNotNull($despues['resultado_sin_cerrar']);
        $this->assertEqualsWithDelta(0, (float) $despues['resultado_sin_cerrar'], self::DELTA, 'El resultado ya no esta sin cerrar.');

        $resultado_del_ejercicio = $this->nodo($despues['patrimonio_neto']['cuentas'], '3.3');

        $this->assertNotNull($resultado_del_ejercicio, 'El balance muestra 3.3.');
        $this->assertEqualsWithDelta(3000, (float) $resultado_del_ejercicio['balance'], self::DELTA, '3.3 vale 3.000 al 31/12/2030.');

        $cerrado = $this->ejercicio_que_empieza('2030-06-01');

        $this->assertSame('closed', $cerrado['status']);
        $this->assertEqualsWithDelta(3000, (float) $cerrado['result_amount'], self::DELTA, 'El ejercicio guarda su resultado.');
    }

    /**
     * CA14: el asiento de apertura del 01/01/2031 es el espejo exacto del de cierre del 31/12/2030 (mismas
     * cuentas, referencias, monedas e importes invertidos, y cada uno balancea) y la asignacion del
     * 01/01/2031 pasa 3.000 de 3.3 a 3.2 sin cambiar los totales del balance.
     *
     * @group contabilidad
     * @test
     */
    public function test_apertura_espejo_y_asignacion()
    {
        $listo = $this->escenario_listo_para_cerrar();
        $id = (int) $listo['ejercicio']['id'];

        $this->cerrar_ejercicio($id)->assertStatus(200);

        $cierre = $this->asientos_del_cierre('fiscal_year_closing', $id);
        $apertura = $this->asientos_del_cierre('fiscal_year_opening', $id);

        $this->assertCount(1, $cierre, 'Un asiento de cierre.');
        $this->assertCount(1, $apertura, 'Un asiento de apertura.');
        $this->assertSame('2030-12-31', substr((string) $cierre[0]->date, 0, 10), 'El cierre es del 31/12/2030.');
        $this->assertSame('2031-01-01', substr((string) $apertura[0]->date, 0, 10), 'La apertura es del 01/01/2031.');
        $this->assert_balancea($cierre[0]->id);
        $this->assert_balancea($apertura[0]->id);

        $lineas_cierre = $this->lineas_ordenadas($cierre[0]->id);
        $lineas_apertura = $this->lineas_ordenadas($apertura[0]->id);

        $this->assertGreaterThan(3, count($lineas_cierre), 'El cierre lleva todas las cuentas patrimoniales con saldo.');
        $this->assertCount(count($lineas_cierre), $lineas_apertura, 'La apertura tiene las mismas lineas que el cierre.');

        foreach ($lineas_cierre as $i => $cerrada) {

            $abierta = $lineas_apertura[$i];

            $this->assertSame($cerrada['cuenta'], $abierta['cuenta'], 'Misma cuenta en la linea '.$i);
            $this->assertSame($cerrada['ref'], $abierta['ref'], 'Misma referencia en la linea '.$i);
            $this->assertSame($cerrada['moneda'], $abierta['moneda'], 'Misma moneda en la linea '.$i);
            $this->assertEqualsWithDelta($cerrada['haber'], $abierta['debe'], self::DELTA, 'El haber del cierre es el debe de la apertura, linea '.$i);
            $this->assertEqualsWithDelta($cerrada['debe'], $abierta['haber'], self::DELTA, 'El debe del cierre es el haber de la apertura, linea '.$i);
        }

        /* El cierre solo lleva cuentas patrimoniales (activo, pasivo, patrimonio): nada de ingresos ni egresos. */
        $tipos = DB::table('journal_entry_lines')
            ->join('accounting_accounts', 'accounting_accounts.id', '=', 'journal_entry_lines.accounting_account_id')
            ->where('journal_entry_lines.journal_entry_id', $cierre[0]->id)
            ->pluck('accounting_accounts.type')
            ->unique()
            ->values()
            ->all();

        foreach ($tipos as $tipo) {
            $this->assertContains($tipo, ['asset', 'liability', 'equity'], 'El cierre no lleva cuentas de resultados.');
        }

        /* Asignacion del resultado: asiento aparte, normal. */
        $asignacion = $this->asientos_del_cierre('fiscal_year_result_assignment', $id);

        $this->assertCount(1, $asignacion, 'Un asiento de asignacion.');
        $this->assertSame('2031-01-01', substr((string) $asignacion[0]->date, 0, 10));
        $this->assertSame('active', $asignacion[0]->status);

        $this->assert_lineas($asignacion[0]->id, ['3.3' => [3000, 0], '3.2' => [0, 3000]], 'Asignacion');
        $this->assert_balancea($asignacion[0]->id);

        /* Balance al 01/01/2031: 3.3 en cero, 3.2 con 3.000 mas y los mismos totales. */
        $apertura_balance = $this->balance('2031-01-01');

        $tres_tres = $this->nodo($apertura_balance['patrimonio_neto']['cuentas'], '3.3');
        $tres_dos = $this->nodo($apertura_balance['patrimonio_neto']['cuentas'], '3.2');
        $tres_dos_antes = $this->nodo($listo['antes']['patrimonio_neto']['cuentas'], '3.2');

        $this->assertNotNull($tres_tres, 'El balance muestra 3.3 aunque valga cero.');
        $this->assertEqualsWithDelta(0, (float) $tres_tres['balance'], self::DELTA, '3.3 queda en cero.');
        $this->assertNotNull($tres_dos, 'El balance muestra 3.2.');
        $this->assertEqualsWithDelta(
            (is_null($tres_dos_antes) ? 0 : (float) $tres_dos_antes['balance']) + 3000,
            (float) $tres_dos['balance'],
            self::DELTA,
            '3.2 = saldo anterior + 3.000'
        );
        $this->assertTrue($apertura_balance['cuadra']);
        $this->assertEqualsWithDelta((float) $listo['antes']['activo']['total'], (float) $apertura_balance['activo']['total'], self::DELTA, 'Mismo Activo');
        $this->assertEqualsWithDelta((float) $listo['antes']['pasivo']['total'], (float) $apertura_balance['pasivo']['total'], self::DELTA, 'Mismo Pasivo');
    }

    /**
     * CA14: el cierre crea el ejercicio siguiente (01/01/2031 al 31/12/2031, abierto), deja el cierre de
     * fechas en el 31/12/2030 y escribe el movimiento "close" en el historial.
     *
     * @group contabilidad
     * @test
     */
    public function test_crea_ejercicio_siguiente_y_bloquea()
    {
        $listo = $this->escenario_listo_para_cerrar();
        $id = (int) $listo['ejercicio']['id'];

        $this->assertNull($this->ejercicio_que_empieza('2031-01-01'), 'Precondicion: todavia no hay ejercicio 2031.');

        $this->cerrar_ejercicio($id)->assertStatus(200);

        $siguiente = $this->ejercicio_que_empieza('2031-01-01');

        $this->assertNotNull($siguiente, 'Se creo el ejercicio siguiente.');
        $this->assertSame('2031-12-31', substr((string) $siguiente['end_date'], 0, 10));
        $this->assertSame('open', $siguiente['status']);

        $this->assertSame('2030-12-31', $this->locked_until(), 'Quedan bloqueadas las fechas hasta el fin del ejercicio.');

        $acciones = [];

        foreach ($this->ejercicios()['logs'] as $log) {
            $acciones[] = $log['action'];
        }

        $this->assertContains('close', $acciones, 'El historial registra el cierre.');

        /* Los cinco asientos del cierre quedan vinculados al ejercicio. */
        foreach (['fiscal_year_result', 'fiscal_year_closing', 'fiscal_year_opening', 'fiscal_year_result_assignment'] as $tipo) {

            $asientos = $this->asientos_del_cierre($tipo, $id);

            $this->assertCount(1, $asientos, 'Un asiento '.$tipo);
            $this->assertSame($id, (int) $asientos[0]->fiscal_year_id, $tipo.' lleva el fiscal_year_id del ejercicio.');
        }
    }

    /**
     * CA15: despues del cierre no se puede asentar a mano en una fecha cerrada, el dueño no puede bajar el
     * cierre de fechas por debajo del fin del ejercicio y cerrar dos veces es un error; los tres sin escribir
     * nada.
     *
     * @group contabilidad
     * @test
     */
    public function test_bloqueos_y_mensajes()
    {
        $listo = $this->escenario_listo_para_cerrar();
        $id = (int) $listo['ejercicio']['id'];

        $this->cerrar_ejercicio($id)->assertStatus(200);

        $foto = $this->foto_de_asientos();

        $manual = $this->alta_manual('2030-12-15', 'Intento en periodo cerrado', [['4.1', 10, 0], ['2.1.03', 0, 10]]);

        $manual->assertStatus(422);
        $this->assertSame('El período está cerrado hasta el 31/12/2030. Usá una fecha posterior.', $manual->json('message'));

        $configuracion = $this->putJson('api/contabilidad/configuracion', ['locked_until' => '2030-11-30']);

        $configuracion->assertStatus(422);
        $this->assertSame(
            'El ejercicio del 01/06/2030 al 31/12/2030 está cerrado. Para cambiar esas fechas, reabrí el ejercicio.',
            $configuracion->json('message')
        );
        $this->assertSame('2030-12-31', $this->locked_until(), 'El cierre de fechas no se movio.');

        $segundo = $this->cerrar_ejercicio($id);

        $segundo->assertStatus(422);
        $this->assertSame('El ejercicio ya está cerrado.', $segundo->json('message'));

        $this->assertSame($foto, $this->foto_de_asientos(), 'Los tres rechazos no escribieron asientos.');
    }

    /**
     * CA15: no se cierra un ejercicio antes de que termine (reloj al 20/12/2030) y el rechazo no escribe
     * nada.
     *
     * @group contabilidad
     * @test
     */
    public function test_no_cierra_antes_de_fin_de_ejercicio()
    {
        $listo = $this->escenario_listo_para_cerrar();
        $id = (int) $listo['ejercicio']['id'];

        $this->mover_reloj('2030-12-20');

        $foto = $this->foto_de_asientos();

        $respuesta = $this->cerrar_ejercicio($id);

        $respuesta->assertStatus(422);
        $this->assertSame('El ejercicio termina el 31/12/2030: se puede cerrar desde el 01/01/2031.', $respuesta->json('message'));
        $this->assertSame($foto, $this->foto_de_asientos(), 'El rechazo no escribio asientos.');
        $this->assertSame('open', $this->ejercicio_que_empieza('2030-06-01')['status'], 'Sigue abierto.');
        $this->assertNull($this->locked_until(), 'No se movio el cierre de fechas.');
    }

    /**
     * CA15: con un comprobante sin contabilizar (una venta en dolares sin cotizacion) el cierre se rechaza y
     * manda a resolverlo en Pendientes.
     *
     * @group contabilidad
     * @test
     */
    public function test_no_cierra_con_pendientes()
    {
        $listo = $this->escenario_listo_para_cerrar();
        $id = (int) $listo['ejercicio']['id'];

        DB::table('dolar_cotizacion_registros')->where('user_id', $this->usuario()->id)->delete();

        $articulo = $this->articulo_con_costo('zz Articulo sin cotizar al cierre', 0);
        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 100);

        DB::table('sales')->where('id', $venta->id)->update(['moneda_id' => 2, 'valor_dolar' => null]);

        $this->conciliar('2030-06-01');

        $this->assertCount(1, $this->getJson('api/contabilidad/pendientes')->assertStatus(200)->json('models'), 'Precondicion: un comprobante en Pendientes.');

        $foto = $this->foto_de_asientos();

        $respuesta = $this->cerrar_ejercicio($id);

        $respuesta->assertStatus(422);
        $this->assertSame('Hay 1 comprobantes sin contabilizar. Resolvelos en Pendientes antes de cerrar.', $respuesta->json('message'));
        $this->assertSame($foto, $this->foto_de_asientos(), 'El rechazo no escribio asientos.');
        $this->assertSame('open', $this->ejercicio_que_empieza('2030-06-01')['status']);
    }

    /**
     * Vista previa: antes de que termine el ejercicio no se puede cerrar (un chequeo en falso) y despues si,
     * con el resultado a refundir.
     *
     * @group contabilidad
     * @test
     */
    public function test_vista_previa_informa_chequeos_y_resultado()
    {
        $listo = $this->escenario_listo_para_cerrar();
        $id = (int) $listo['ejercicio']['id'];

        $this->mover_reloj('2030-12-20');

        $antes = $this->getJson('api/contabilidad/ejercicios/'.$id.'/vista-previa')->assertStatus(200)->json();

        $this->assertFalse($antes['puede_cerrar'], 'Antes del fin del ejercicio no se puede cerrar.');

        $en_falso = 0;

        foreach ($antes['checks'] as $chequeo) {

            if (!$chequeo['ok']) {
                $en_falso++;
                $this->assertNotEmpty($chequeo['message'], 'El chequeo en falso trae su mensaje.');
            }
        }

        $this->assertGreaterThanOrEqual(1, $en_falso, 'Hay al menos un chequeo en falso (la fecha).');

        $this->mover_reloj('2031-01-05');

        $despues = $this->getJson('api/contabilidad/ejercicios/'.$id.'/vista-previa')->assertStatus(200)->json();

        $this->assertTrue($despues['puede_cerrar'], 'Terminado el ejercicio y sin pendientes se puede cerrar.');
        $this->assertEqualsWithDelta(3000, (float) $despues['resultado'], self::DELTA, 'La vista previa informa el resultado.');

        foreach ($despues['checks'] as $chequeo) {
            $this->assertTrue((bool) $chequeo['ok'], 'Todos los chequeos pasan: '.$chequeo['key']);
        }

        $this->assertSame('open', $this->ejercicio_que_empieza('2030-06-01')['status'], 'La vista previa no cierra nada.');
    }

    /**
     * CA15: sumas y saldos de un rango que cruza el cierre no duplica movimientos (excluye el asiento de
     * cierre y el de apertura): el debe y el haber de Deudores son los de sus movimientos reales. Y un rango
     * que empieza en la apertura la muestra como saldo inicial.
     *
     * @group contabilidad
     * @test
     */
    public function test_sumas_y_saldos_cruzando_ejercicios_no_duplica()
    {
        $listo = $this->escenario_listo_para_cerrar();
        $id = (int) $listo['ejercicio']['id'];

        $this->cerrar_ejercicio($id)->assertStatus(200);

        $deudores = $this->cuenta_id('1.1.03');

        /* Rango que cruza: movimientos reales de Deudores entre el 01/06/2030 y el 31/01/2031. */
        $reales = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.accounting_account_id', $deudores)
            ->whereNotIn('journal_entries.source_type', ['fiscal_year_closing', 'fiscal_year_opening'])
            ->where('journal_entries.date', '>=', '2030-06-01')
            ->where('journal_entries.date', '<=', '2031-01-31')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as debe, COALESCE(SUM(journal_entry_lines.credit), 0) as haber')
            ->first();

        $this->assertGreaterThan(0, (float) $reales->debe, 'Precondicion: Deudores tiene movimientos reales.');

        $respuesta = $this->getJson('api/contabilidad/sumas-y-saldos?desde=2030-06-01&hasta=2031-01-31')->assertStatus(200);

        $this->assertTrue((bool) $respuesta->json('balancea'), 'El balance de sumas y saldos cierra.');

        $fila = null;

        foreach ($respuesta->json('models') as $candidata) {

            if ((string) $candidata['code'] === '1.1.03') {
                $fila = $candidata;
            }
        }

        $this->assertNotNull($fila, 'Sumas y saldos trae Deudores.');
        $this->assertEqualsWithDelta((float) $reales->debe, (float) $fila['debit'], self::DELTA, 'Debe de Deudores = movimientos reales (sin cierre ni apertura).');
        $this->assertEqualsWithDelta((float) $reales->haber, (float) $fila['credit'], self::DELTA, 'Haber de Deudores = movimientos reales (sin cierre ni apertura).');
        $this->assertEqualsWithDelta($this->saldos_base[$deudores] + 12100, (float) $fila['debit_balance'] - (float) $fila['credit_balance'], self::DELTA, 'Saldo de Deudores');

        /* Rango que empieza en la apertura: Deudores arranca con el saldo que abrio el ejercicio. */
        $nuevo = $this->getJson('api/contabilidad/sumas-y-saldos?desde=2031-01-01&hasta=2031-01-31')->assertStatus(200);

        $this->assertTrue((bool) $nuevo->json('balancea'), 'El primer mes del ejercicio nuevo balancea.');

        $fila_nueva = null;

        foreach ($nuevo->json('models') as $candidata) {

            if ((string) $candidata['code'] === '1.1.03') {
                $fila_nueva = $candidata;
            }
        }

        $this->assertNotNull($fila_nueva, 'Deudores esta en el primer mes del ejercicio nuevo.');
        $this->assertEqualsWithDelta($this->saldos_base[$deudores] + 12100, (float) $fila_nueva['debit_balance'] - (float) $fila_nueva['credit_balance'], self::DELTA, 'La apertura le da el saldo inicial.');
    }
}
