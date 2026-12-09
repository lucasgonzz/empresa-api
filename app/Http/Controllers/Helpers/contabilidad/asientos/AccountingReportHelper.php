<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

use App\Http\Controllers\Helpers\contabilidad\estados\LedgerBalanceQuery;
use App\Models\AccountingAccount;
use App\Models\JournalEntry;
use Illuminate\Support\Facades\DB;

/**
 * Libros contables de solo lectura (mision contabilidad-nucleo, b1): libro diario, mayor y sumas y
 * saldos. Antes de leer, cada uno procesa los eventos pendientes del dueño, asi el libro nunca muestra
 * menos de lo que ya se cargo.
 */
class AccountingReportHelper
{
    /** Asientos por pagina del diario. */
    const JOURNAL_PER_PAGE = 50;

    /** Renglones por pagina del mayor. */
    const LEDGER_PER_PAGE = 200;

    /**
     * Libro diario paginado, ordenado por fecha y numero.
     *
     * @param int $owner_id
     * @param string $from  'Y-m-d'
     * @param string $to    'Y-m-d'
     * @param int $page
     * @return array  models, total, per_page, current_page, last_page, pending_count.
     */
    public static function journal($owner_id, $from, $to, $page = 1)
    {
        AccountingProcessor::process_pending($owner_id);

        $paginator = JournalEntry::where('user_id', $owner_id)
            ->where('date', '>=', $from)
            ->where('date', '<=', $to)
            ->orderBy('date')
            ->orderBy('num')
            ->orderBy('id')
            ->with('lines.account:id,code,name')
            ->paginate(self::JOURNAL_PER_PAGE, ['*'], 'page', max(1, (int) $page));

        $models = [];

        foreach ($paginator->items() as $entry) {

            $lines = [];

            foreach ($entry->lines as $line) {
                $lines[] = [
                    'id'                    => $line->id,
                    'accounting_account_id' => $line->accounting_account_id,
                    'code'                  => is_null($line->account) ? null : $line->account->code,
                    'name'                  => is_null($line->account) ? null : $line->account->name,
                    'debit'                 => (float) $line->debit,
                    'credit'                => (float) $line->credit,
                    'role'                  => $line->role,
                    'cost_center_id'        => is_null($line->cost_center_id) ? null : (int) $line->cost_center_id,
                    'currency_id'           => $line->currency_id,
                    'currency_amount'       => is_null($line->currency_amount) ? null : (float) $line->currency_amount,
                    'exchange_rate'         => is_null($line->exchange_rate) ? null : (float) $line->exchange_rate,
                    'detail'                => $line->detail,
                ];
            }

            $models[] = [
                'id'                => $entry->id,
                'num'               => (int) $entry->num,
                'date'              => substr((string) $entry->date, 0, 10),
                'description'       => $entry->description,
                'status'            => $entry->status,
                'version'           => (int) $entry->version,
                'is_manual'         => (int) $entry->is_manual,
                'is_reversal'       => $entry->status === 'reversal',
                'reversed_entry_id' => $entry->reverses_entry_id,
                'reverses_entry_id' => $entry->reverses_entry_id,
                'source_type'       => $entry->source_type,
                'source_id'         => $entry->source_id,
                'lines'             => $lines,
            ];
        }

        return [
            'models'        => $models,
            'total'         => $paginator->total(),
            'per_page'      => $paginator->perPage(),
            'current_page'  => $paginator->currentPage(),
            'last_page'     => $paginator->lastPage(),
            'pending_count' => AccountingProcessor::pending_count($owner_id),
        ];
    }

    /**
     * Mayor de una cuenta imputable: saldo anterior y renglones del rango con saldo corrido.
     *
     * @param int $owner_id
     * @param int $account_id
     * @param string $from
     * @param string $to
     * @param int $page
     * @param int|null $cost_center_id  Centro de costo (mision centros-de-costo): id = solo ese centro, 0 = solo los
     *                                  renglones sin centro, null = todos (la respuesta de siempre).
     * @return array
     *
     * @throws \DomainException  Si la cuenta no existe o es una cuenta padre.
     */
    public static function ledger($owner_id, $account_id, $from, $to, $page = 1, $cost_center_id = null)
    {
        $account = AccountingAccount::where('user_id', $owner_id)->where('id', (int) $account_id)->first();

        if (is_null($account)) {
            throw new \DomainException('Elegí la cuenta del mayor.');
        }

        if (!(int) $account->is_postable) {
            throw new \DomainException('La cuenta '.$account->code.' '.$account->name.' agrupa otras cuentas: elegí una subcuenta.');
        }

        AccountingProcessor::process_pending($owner_id);

        $opening = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $owner_id)
            ->where('l.accounting_account_id', $account->id)
            ->where('e.date', '<', $from);

        $opening = self::filter_by_cost_center($opening, $cost_center_id)
            ->selectRaw('COALESCE(SUM(l.debit), 0) as debit, COALESCE(SUM(l.credit), 0) as credit')
            ->first();

        $opening_balance = round((float) $opening->debit - (float) $opening->credit, 2);

        $records = self::filter_by_cost_center(DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $owner_id)
            ->where('l.accounting_account_id', $account->id)
            ->where('e.date', '>=', $from)
            ->where('e.date', '<=', $to), $cost_center_id)
            ->orderBy('e.date')->orderBy('e.num')->orderBy('l.id')
            ->get(['l.id', 'e.id as entry_id', 'e.num', 'e.date', 'e.description', 'e.status', 'l.debit', 'l.credit']);

        $balance = $opening_balance;
        $all = [];

        foreach ($records as $record) {

            $balance = round($balance + (float) $record->debit - (float) $record->credit, 2);

            $all[] = [
                'id'          => $record->id,
                'entry_id'    => $record->entry_id,
                'num'         => (int) $record->num,
                'date'        => substr((string) $record->date, 0, 10),
                'description' => $record->description,
                'status'      => $record->status,
                'debit'       => (float) $record->debit,
                'credit'      => (float) $record->credit,
                'balance'     => $balance,
            ];
        }

        $page = max(1, (int) $page);
        $total = count($all);

        return [
            'account'         => ['id' => $account->id, 'code' => $account->code, 'name' => $account->name],
            'opening_balance' => $opening_balance,
            'closing_balance' => $balance,
            'models'          => array_slice($all, ($page - 1) * self::LEDGER_PER_PAGE, self::LEDGER_PER_PAGE),
            'total'           => $total,
            'per_page'        => self::LEDGER_PER_PAGE,
            'current_page'    => $page,
            'last_page'       => max(1, (int) ceil($total / self::LEDGER_PER_PAGE)),
            'pending_count'   => AccountingProcessor::pending_count($owner_id),
        ];
    }

    /**
     * Sumas y saldos del rango: una fila por cuenta con movimiento (los padres acumulan a sus
     * hijos), ordenadas por codigo, y los totales sobre las cuentas imputables.
     *
     * @param int $owner_id
     * @param string $from
     * @param string $to
     * @return array  models, totals{debit, credit}, balancea, pending_count.
     */
    public static function trial_balance($owner_id, $from, $to)
    {
        AccountingProcessor::process_pending($owner_id);

        $movements = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $owner_id)
            ->where('e.date', '>=', $from)
            ->where('e.date', '<=', $to);

        // Un rango que cruza el cierre de un ejercicio no duplica saldos: sin el asiento de cierre y, si el rango
        // incluye el dia anterior, sin el de apertura (b2).
        $movements = LedgerBalanceQuery::without_mirror_entries($movements, $from)
            ->groupBy('l.accounting_account_id')
            ->selectRaw('l.accounting_account_id as account_id, SUM(l.debit) as debit, SUM(l.credit) as credit')
            ->get()
            ->keyBy('account_id');

        $accounts = AccountingAccount::where('user_id', $owner_id)->get()->keyBy('id');

        // Acumula cada cuenta con movimiento en toda su cadena de padres.
        $sums = [];
        $total_debit = 0.0;
        $total_credit = 0.0;

        foreach ($movements as $account_id => $movement) {

            $debit = (float) $movement->debit;
            $credit = (float) $movement->credit;

            $total_debit += $debit;
            $total_credit += $credit;

            $current = isset($accounts[$account_id]) ? $accounts[$account_id] : null;
            $guard = 0;

            while (!is_null($current) && $guard++ < 20) {

                if (!isset($sums[$current->id])) {
                    $sums[$current->id] = ['debit' => 0.0, 'credit' => 0.0];
                }

                $sums[$current->id]['debit'] += $debit;
                $sums[$current->id]['credit'] += $credit;

                $current = (!is_null($current->parent_id) && isset($accounts[$current->parent_id])) ? $accounts[$current->parent_id] : null;
            }
        }

        $rows = [];

        foreach ($sums as $account_id => $sum) {

            $account = $accounts[$account_id];
            $net = round($sum['debit'] - $sum['credit'], 2);

            $rows[] = [
                'id'             => $account->id,
                'code'           => $account->code,
                'name'           => $account->name,
                'type'           => $account->type,
                'parent_id'      => $account->parent_id,
                'is_postable'    => (int) $account->is_postable,
                'debit'          => round($sum['debit'], 2),
                'credit'         => round($sum['credit'], 2),
                'saldo'          => $net,
                'debit_balance'  => $net > 0 ? $net : 0.0,
                'credit_balance' => $net < 0 ? abs($net) : 0.0,
            ];
        }

        usort($rows, function ($a, $b) {
            return strnatcmp($a['code'], $b['code']);
        });

        return [
            'models'        => $rows,
            'totals'        => ['debit' => round($total_debit, 2), 'credit' => round($total_credit, 2)],
            'balancea'      => abs(round($total_debit, 2) - round($total_credit, 2)) < 0.005,
            'pending_count' => AccountingProcessor::pending_count($owner_id),
        ];
    }

    /**
     * Documentos del dueño que no se pudieron contabilizar, con el motivo. Solo los eventos con su
     * dueño: nunca se mezclan los de otro comercio ni los que todavia no se atribuyeron.
     *
     * @param int $owner_id
     * @return \Illuminate\Support\Collection
     */
    public static function pending_errors($owner_id)
    {
        // Un renglon por documento: el ultimo error (no hay un evento mas nuevo del mismo documento).
        return DB::table('accounting_events as e')
            ->where('e.user_id', $owner_id)
            ->whereNull('e.processed_at')
            ->whereNotNull('e.error')
            ->whereNotExists(function ($newer) {
                $newer->select(DB::raw(1))->from('accounting_events as n')
                    ->whereColumn('n.source_type', 'e.source_type')
                    ->whereColumn('n.source_id', 'e.source_id')
                    ->whereColumn('n.id', '>', 'e.id');
            })
            ->orderBy('e.id')
            ->get(['e.id', 'e.source_type', 'e.source_id', 'e.reason', 'e.attempts', 'e.error', 'e.created_at', 'e.updated_at']);
    }

    /**
     * Acota una consulta de renglones (alias `l`) a un centro de costo. null no toca la consulta (el SQL de siempre).
     *
     * @param \Illuminate\Database\Query\Builder $query
     * @param int|null $cost_center_id  id = ese centro; 0 = renglones sin centro; null = todos.
     * @return \Illuminate\Database\Query\Builder
     */
    protected static function filter_by_cost_center($query, $cost_center_id)
    {
        if (is_null($cost_center_id)) {
            return $query;
        }

        if ((int) $cost_center_id === 0) {
            return $query->whereNull('l.cost_center_id');
        }

        return $query->where('l.cost_center_id', (int) $cost_center_id);
    }
}
