<?php

namespace App\Http\Controllers\Helpers\contabilidad\cierre;

use App\Http\Controllers\Helpers\contabilidad\asientos\ChartOfAccountsHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\JournalEntryService;
use App\Http\Controllers\Helpers\contabilidad\estados\LedgerBalanceQuery;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cierre y reapertura de un ejercicio contable (mision contabilidad-libros-cierre, b2).
 *
 * Cerrar genera, en una sola transaccion y bajo el candado de la configuracion del dueño (el mismo que serializa
 * la numeracion de asientos), hasta cinco asientos automaticos que llevan el `fiscal_year_id` del ejercicio:
 *   1. `fx_revaluation` (fin del ejercicio): revaluacion de los saldos en moneda extranjera.
 *   2. `fiscal_year_result` (fin): refundicion, ingresos y egresos contra "Resultado del ejercicio" (3.3).
 *   3. `fiscal_year_closing` (fin): cierre de todas las cuentas patrimoniales con saldo.
 *   4. `fiscal_year_opening` (dia siguiente): apertura, espejo exacto del cierre.
 *   5. `fiscal_year_result_assignment` (dia siguiente): pasa 3.3 a "Resultados no asignados" (3.2).
 * Despues bloquea las fechas hasta el fin del ejercicio, lo marca cerrado y crea el ejercicio siguiente.
 *
 * Reabrir (solo el dueño, con motivo y del ultimo cerrado hacia atras) anula esos asientos con contraasientos de
 * su misma fecha, devuelve el cierre de fechas a su valor anterior y deja el ejercicio abierto: volver a cerrar
 * genera la version siguiente de cada asiento.
 */
class FiscalYearCloser
{
    /**
     * Tipos de asiento que genera el cierre, en el orden en que se graban.
     *
     * @var array
     */
    const CLOSING_TYPES = ['fx_revaluation', 'fiscal_year_result', 'fiscal_year_closing', 'fiscal_year_opening', 'fiscal_year_result_assignment'];

    /**
     * Cierra un ejercicio.
     *
     * @param int $owner_id
     * @param int|null $employee_id  Quien cierra.
     * @param int $id  Ejercicio.
     * @return \App\Models\AccountingFiscalYear  El ejercicio cerrado.
     *
     * @throws \DomainException  422 con el mensaje del primer chequeo que falla; 404 si no existe.
     */
    public static function close($owner_id, $employee_id, $id)
    {
        $year = FiscalYearHelper::own($owner_id, $id);

        if ($year->status === 'closed') {
            throw new \DomainException('El ejercicio ya está cerrado.', 422);
        }

        // Los chequeos procesan los pendientes: se corren antes de abrir la transaccion de escritura.
        foreach (FiscalYearHelper::checks($owner_id, $year) as $check) {

            if (!$check['ok']) {
                throw new \DomainException($check['message'], 422);
            }
        }

        DB::transaction(function () use ($owner_id, $employee_id, $id) {

            $settings = AccountingSetting::where('user_id', $owner_id)->lockForUpdate()->first();

            if (is_null($settings)) {
                throw new \DomainException('La contabilidad todavía no está activada para este comercio.', 422);
            }

            // Doble clic o dos pestañas: con el candado tomado se vuelve a mirar el estado.
            $year = AccountingFiscalYear::where('user_id', $owner_id)->where('id', $id)->lockForUpdate()->first();

            if ($year->status === 'closed') {
                throw new \DomainException('El ejercicio ya está cerrado.', 422);
            }

            self::write_closing($owner_id, $employee_id, $settings, $year);
        });

        return $year->fresh();
    }

    /**
     * Reabre un ejercicio cerrado: anula con contraasientos los del cierre y devuelve las fechas.
     *
     * @param int $owner_id
     * @param int|null $employee_id
     * @param int $id
     * @param bool $is_owner  Solo el dueño puede reabrir.
     * @param string|null $reason  Motivo (obligatorio).
     * @return \App\Models\AccountingFiscalYear
     *
     * @throws \DomainException  403 si no es el dueño; 422 sin motivo, si no esta cerrado, si hay un ejercicio posterior
     *                           cerrado o fechas cerradas despues del ejercicio; 404 si no existe.
     */
    public static function reopen($owner_id, $employee_id, $id, $is_owner, $reason)
    {
        if (!$is_owner) {
            throw new \DomainException('Solo el dueño puede reabrir un ejercicio cerrado.', 403);
        }

        $reason = trim((string) $reason);

        if ($reason === '') {
            throw new \DomainException('Contá por qué reabrís el ejercicio.', 422);
        }

        FiscalYearHelper::own($owner_id, $id);

        DB::transaction(function () use ($owner_id, $employee_id, $id, $reason) {

            $settings = AccountingSetting::where('user_id', $owner_id)->lockForUpdate()->first();
            $year = AccountingFiscalYear::where('user_id', $owner_id)->where('id', $id)->lockForUpdate()->first();

            if (is_null($settings) || is_null($year)) {
                throw new \DomainException('No encontramos el ejercicio.', 404);
            }

            if ($year->status !== 'closed') {
                throw new \DomainException('El ejercicio no está cerrado.', 422);
            }

            $start = substr((string) $year->start_date, 0, 10);
            $end = substr((string) $year->end_date, 0, 10);

            // Se reabre del ultimo cerrado hacia atras.
            $later = AccountingFiscalYear::where('user_id', $owner_id)->where('status', 'closed')->where('start_date', '>', $start)->orderBy('start_date', 'DESC')->first();

            if (!is_null($later)) {
                throw new \DomainException('Primero reabrí el ejercicio del '.self::date_text($later->start_date).' al '.self::date_text($later->end_date).'.', 422);
            }

            $locked = empty($settings->locked_until) ? null : substr((string) $settings->locked_until, 0, 10);

            if (!is_null($locked) && $locked > $end) {
                throw new \DomainException('Hay períodos cerrados después del ejercicio (hasta el '.self::date_text($locked).'). Reabrilos primero.', 422);
            }

            // Los contraasientos llevan la fecha ORIGINAL de cada asiento: la configuracion que se le pasa a reverse() va
            // sin cierre de fechas (solo en memoria), asi no se corren al primer dia abierto aunque haya periodos cerrados
            // despues del ejercicio. El cierre de fechas real se toca recien despues.
            $settings->locked_until = null;

            // Contraasiento de cada asiento vigente del cierre, en orden inverso al de su grabacion.
            $entries = DB::table('journal_entries')
                ->where('user_id', $owner_id)
                ->where('fiscal_year_id', $year->id)
                ->whereIn('source_type', self::CLOSING_TYPES)
                ->where('status', 'active')
                ->orderBy('id', 'DESC')
                ->get();

            foreach ($entries as $entry) {

                JournalEntryService::reverse($entry, $settings);

                DB::table('journal_entries')->where('reverses_entry_id', $entry->id)->update(['fiscal_year_id' => $year->id]);
            }

            // El cierre de fechas vuelve a su valor anterior al cierre, sin pasar del vigente (el dueño pudo haberlo bajado).
            $previous = is_null($year->previous_locked_until) ? null : substr((string) $year->previous_locked_until, 0, 10);
            $restored = (is_null($previous) || is_null($locked)) ? null : min($previous, $locked);

            DB::table('accounting_settings')->where('id', $settings->id)->update(['locked_until' => $restored, 'locked_by_employee_id' => $employee_id, 'updated_at' => date('Y-m-d H:i:s')]);

            $year->status = 'open';
            $year->closed_at = null;
            $year->closed_by_employee_id = null;
            $year->save();

            FiscalYearHelper::log(
                $owner_id,
                $year->id,
                'reopen',
                $locked,
                $restored,
                $employee_id,
                'Reapertura del ejercicio del '.self::date_text($start).' al '.self::date_text($end).'. Motivo: '.$reason
            );
        });

        return AccountingFiscalYear::find($id);
    }

    /**
     * Refundicion de resultados: una linea por cuenta de ingresos y egresos con saldo, que lo lleva a cero, y el
     * resultado. Suma TODO lo que haya hasta el fin del ejercicio y todavia no se paso a "Resultado del ejercicio"
     * (las refundiciones anteriores cuentan, asi que una cuenta ya refundida no se vuelve a refundir).
     *
     * @param int $owner_id
     * @param string $start  Inicio del ejercicio (no filtra: se refunde lo pendiente hasta el fin).
     * @param string $end  Fin del ejercicio.
     * @return array  result (ganancia positiva), lines (por cuenta, sin la contrapartida), summary (para la vista previa).
     */
    public static function result_lines($owner_id, $start, $end)
    {
        $balances = LedgerBalanceQuery::balances_by_account($owner_id, null, $end);

        $accounts = DB::table('accounting_accounts')->where('user_id', $owner_id)->whereIn('type', ['income', 'expense'])->get()->keyBy('id');

        $lines = [];
        $summary = [];
        $result = 0.0;

        foreach ($balances as $account_id => $balance) {

            if (!isset($accounts[$account_id])) {
                continue;
            }

            $net = round($balance['debit'] - $balance['credit'], 2);

            if (abs($net) < 0.005) {
                continue;
            }

            $result -= $net;

            $lines[] = [
                'accounting_account_id' => (int) $account_id,
                'role'                  => null,
                'debit'                 => $net < 0 ? abs($net) : 0.0,
                'credit'                => $net > 0 ? $net : 0.0,
            ];

            $summary[] = ['code' => $accounts[$account_id]->code, 'name' => $accounts[$account_id]->name, 'saldo' => $net];
        }

        usort($summary, function ($a, $b) {
            return strnatcmp($a['code'], $b['code']);
        });

        return ['result' => round($result, 2), 'lines' => $lines, 'summary' => $summary];
    }

    /**
     * Graba los asientos del cierre, el cierre de fechas, el estado del ejercicio, el historial y el ejercicio
     * siguiente. Quien llama tiene tomado el candado de la configuracion.
     *
     * @param int $owner_id
     * @param int|null $employee_id
     * @param \App\Models\AccountingSetting $settings
     * @param \App\Models\AccountingFiscalYear $year
     * @return void
     *
     * @throws \DomainException  Si algun asiento no balancea (se deshace todo).
     */
    protected static function write_closing($owner_id, $employee_id, $settings, $year)
    {
        $start = substr((string) $year->start_date, 0, 10);
        $end = substr((string) $year->end_date, 0, 10);
        $next_day = Carbon::parse($end)->addDay()->format('Y-m-d');
        $label = 'del '.self::date_text($start).' al '.self::date_text($end);

        // 1. Revaluacion de los saldos en moneda extranjera.
        $revaluation = FxRevaluationHelper::build($owner_id, $end);

        self::write_entry($owner_id, $settings, $year, 'fx_revaluation', $end, 'Revaluación de saldos en moneda extranjera al '.self::date_text($end), $revaluation['lines']);

        // 2. Refundicion: ingresos y egresos contra "Resultado del ejercicio".
        $refund = self::result_lines($owner_id, $start, $end);
        $lines = $refund['lines'];

        if (count($lines) > 0 && abs($refund['result']) >= 0.005) {
            $lines[] = [
                'accounting_account_id' => ChartOfAccountsHelper::account_for($owner_id, 'fiscal_year_result'),
                'role'                  => 'fiscal_year_result',
                'debit'                 => $refund['result'] < 0 ? abs($refund['result']) : 0.0,
                'credit'                => $refund['result'] > 0 ? $refund['result'] : 0.0,
            ];
        }

        self::write_entry($owner_id, $settings, $year, 'fiscal_year_result', $end, 'Refundición de resultados del ejercicio '.$label, $lines);

        // 3 y 4. Cierre de las cuentas patrimoniales y apertura espejo del ejercicio siguiente.
        $closing = self::closing_lines($owner_id, $end);

        self::write_entry($owner_id, $settings, $year, 'fiscal_year_closing', $end, 'Asiento de cierre del ejercicio '.$label, $closing);

        $opening = [];

        foreach ($closing as $line) {
            $mirror = $line;
            $mirror['debit'] = $line['credit'];
            $mirror['credit'] = $line['debit'];
            $opening[] = $mirror;
        }

        self::write_entry($owner_id, $settings, $year, 'fiscal_year_opening', $next_day, 'Asiento de apertura del ejercicio que sigue al '.self::date_text($end), $opening);

        // 5. Asignacion del resultado a "Resultados no asignados".
        $assignment = [];

        if (abs($refund['result']) >= 0.005) {

            $amount = abs($refund['result']);
            $gain = $refund['result'] > 0;

            $assignment[] = ['accounting_account_id' => ChartOfAccountsHelper::account_for($owner_id, 'fiscal_year_result'), 'role' => 'fiscal_year_result', 'debit' => $gain ? $amount : 0.0, 'credit' => $gain ? 0.0 : $amount];
            $assignment[] = ['accounting_account_id' => ChartOfAccountsHelper::account_for($owner_id, 'retained_earnings'), 'role' => 'retained_earnings', 'debit' => $gain ? 0.0 : $amount, 'credit' => $gain ? $amount : 0.0];
        }

        self::write_entry($owner_id, $settings, $year, 'fiscal_year_result_assignment', $next_day, 'Asignación del resultado del ejercicio '.$label.' a resultados no asignados', $assignment);

        // Cierre de fechas: hasta el fin del ejercicio (sin bajar uno que ya fuera posterior).
        $before = empty($settings->locked_until) ? null : substr((string) $settings->locked_until, 0, 10);
        $after = (!is_null($before) && $before > $end) ? $before : $end;

        DB::table('accounting_settings')->where('id', $settings->id)->update(['locked_until' => $after, 'locked_by_employee_id' => $employee_id, 'updated_at' => date('Y-m-d H:i:s')]);

        $year->status = 'closed';
        $year->closed_at = Carbon::now()->format('Y-m-d H:i:s');
        $year->closed_by_employee_id = $employee_id;
        $year->previous_locked_until = $before;
        $year->result_amount = $refund['result'];
        $year->save();

        FiscalYearHelper::log($owner_id, $year->id, 'close', $before, $after, $employee_id, 'Cierre del ejercicio '.$label.' (resultado '.number_format($refund['result'], 2, ',', '.').')');

        // El ejercicio siguiente nace abierto si todavia no existe.
        if (!AccountingFiscalYear::where('user_id', $owner_id)->where('start_date', '>', $start)->exists()) {

            $next_start = Carbon::parse($next_day);

            AccountingFiscalYear::create([
                'user_id'    => $owner_id,
                'start_date' => $next_start->format('Y-m-d'),
                'end_date'   => $next_start->copy()->addYear()->subDay()->format('Y-m-d'),
                'status'     => 'open',
            ]);
        }
    }

    /**
     * Lineas del asiento de cierre: una por cuenta patrimonial, referencia y moneda con saldo hasta el fin del
     * ejercicio (sin cierre ni apertura de otros ejercicios), con el saldo invertido. Las que llevan moneda
     * guardan el importe en moneda.
     *
     * @param int $owner_id
     * @param string $end
     * @return array
     */
    protected static function closing_lines($owner_id, $end)
    {
        $records = LedgerBalanceQuery::lines($owner_id)
            ->join('accounting_accounts as a', 'a.id', '=', 'l.accounting_account_id')
            ->whereIn('a.type', ['asset', 'liability', 'equity'])
            ->where('e.date', '<=', $end)
            ->groupBy('l.accounting_account_id', 'l.reference_type', 'l.reference_id', 'l.currency_id', 'a.code')
            ->orderBy('a.code')
            ->selectRaw('l.accounting_account_id as account_id, l.reference_type, l.reference_id, l.currency_id, SUM(l.debit) as debit, SUM(l.credit) as credit, SUM(CASE WHEN l.currency_amount IS NULL THEN 0 WHEN l.debit > 0 THEN l.currency_amount ELSE -l.currency_amount END) as currency')
            ->get();

        $lines = [];

        foreach ($records as $record) {

            $net = round((float) $record->debit - (float) $record->credit, 2);

            if (abs($net) < 0.005) {
                continue;
            }

            $line = [
                'accounting_account_id' => (int) $record->account_id,
                'role'                  => null,
                'reference_type'        => $record->reference_type,
                'reference_id'          => $record->reference_id,
                'debit'                 => $net < 0 ? abs($net) : 0.0,
                'credit'                => $net > 0 ? $net : 0.0,
                'detail'                => 'Cierre de ejercicio',
            ];

            if (!is_null($record->currency_id)) {

                $currency = abs(round((float) $record->currency, 2));

                $line['currency_id'] = (int) $record->currency_id;
                $line['currency_amount'] = $currency;
                $line['exchange_rate'] = $currency > 0 ? round(abs($net) / $currency, 6) : null;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Graba un asiento del cierre (si tiene lineas) con la version siguiente y el ejercicio al que pertenece.
     *
     * @param int $owner_id
     * @param \App\Models\AccountingSetting $settings
     * @param \App\Models\AccountingFiscalYear $year
     * @param string $type  Tipo de asiento (`source_type`).
     * @param string $date
     * @param string $description
     * @param array $lines
     * @return void
     *
     * @throws \DomainException  Si el asiento no balancea.
     */
    protected static function write_entry($owner_id, $settings, $year, $type, $date, $description, array $lines)
    {
        if (count($lines) === 0) {
            return;
        }

        $debit = 0.0;
        $credit = 0.0;

        foreach ($lines as $line) {
            $debit += (float) $line['debit'];
            $credit += (float) $line['credit'];
        }

        if (abs(round($debit - $credit, 2)) >= 0.005) {
            throw new \DomainException('El asiento "'.$description.'" no balancea por '.number_format(abs($debit - $credit), 2, ',', '.').': revisá los asientos antes de cerrar.', 422);
        }

        $version = 1 + (int) DB::table('journal_entries')->where('user_id', $owner_id)->where('source_type', $type)->where('source_id', $year->id)->max('version');

        JournalEntryService::create_entry($owner_id, $settings, [
            'date'           => $date,
            'description'    => $description,
            'source_type'    => $type,
            'source_id'      => $year->id,
            'version'        => $version,
            'status'         => 'active',
            'hash'           => null,
            'is_manual'      => 0,
            'fiscal_year_id' => $year->id,
        ], $lines);
    }

    /**
     * Fecha 'dd/mm/aaaa' de una fecha o fecha-hora.
     *
     * @param string $date
     * @return string
     */
    protected static function date_text($date)
    {
        return Carbon::parse(substr((string) $date, 0, 10))->format('d/m/Y');
    }
}
