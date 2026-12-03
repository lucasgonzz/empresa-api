<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use Illuminate\Support\Facades\DB;

/**
 * Ajuste por diferencia de cambio de UNA cuenta corriente en moneda extranjera (mision
 * contabilidad-nucleo, b1, ronda 4). Solo lectura.
 *
 * Deudores (clientes) o Proveedores (proveedores) llevan, por cada documento de la cuenta, el importe en
 * pesos y en moneda con referencia a la cuenta corriente. Cuando el saldo en moneda de la cuenta es CERO,
 * el saldo en pesos tiene que ser cero: lo que sobre o falte se asienta contra "Diferencias de cambio".
 * Si el saldo en moneda no es cero no se ajusta (queda para la revaluacion de cierre de b2).
 *
 * Se calcula sobre los renglones de los demas asientos (nunca sobre sus propios ajustes), asi es
 * idempotente y se regenera por hash cuando cambia algun documento, sin depender del orden en que se
 * asentaron.
 */
class CreditAccountFxEntryGenerator
{
    /**
     * @param int $owner_id
     * @param int $id  Id de la cuenta corriente (credit_accounts.id).
     * @param object $settings
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null  null = sin ajuste.
     */
    public static function build($owner_id, $id, $settings)
    {
        $account = DB::table('credit_accounts')->where('id', $id)->first();

        if (is_null($account) || (int) $account->user_id !== (int) $owner_id || (int) $account->moneda_id <= 1) {
            return null;
        }

        if (!in_array($account->model_name, ['client', 'provider'], true)) {
            return null;
        }

        $is_client = $account->model_name === 'client';
        $role = $is_client ? 'receivables' : 'payables';

        $sums = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $owner_id)
            ->where('l.role', $role)
            ->where('l.reference_type', 'credit_account')
            ->where('l.reference_id', $account->id)
            ->whereNotNull('l.currency_amount')
            ->whereRaw("(e.source_type IS NULL OR e.source_type <> 'credit_account_fx')")
            ->selectRaw('COALESCE(SUM(l.debit), 0) as debit, COALESCE(SUM(l.credit), 0) as credit, COALESCE(SUM(CASE WHEN l.debit > 0 THEN l.currency_amount ELSE -l.currency_amount END), 0) as currency, MAX(e.date) as last_date')
            ->first();

        $sign = $is_client ? 1 : -1;
        $currency_balance = $sign * (float) $sums->currency;
        $pesos_balance = round($sign * ((float) $sums->debit - (float) $sums->credit), 2);

        if (abs($currency_balance) > 0.005 || abs($pesos_balance) < 0.005 || empty($sums->last_date)) {
            return null;
        }

        $draft = new EntryDraft(substr((string) $sums->last_date, 0, 10), 'Ajuste por diferencia de cambio (cuenta corriente N° '.$account->id.')');

        // Saldo deudor que sobra (cliente) o acreedor que sobra (proveedor): se lleva a cero.
        if ($is_client) {
            if ($pesos_balance > 0) {
                $draft->add_line('receivables', 0, $pesos_balance, 'credit_account', $account->id);
                $draft->with_currency_on_last_line($account->moneda_id, 0, 0);
                $draft->add_line('exchange_difference', $pesos_balance, 0);
            } else {
                $draft->add_line('receivables', abs($pesos_balance), 0, 'credit_account', $account->id);
                $draft->with_currency_on_last_line($account->moneda_id, 0, 0);
                $draft->add_line('exchange_difference', 0, abs($pesos_balance));
            }
        } else {
            if ($pesos_balance > 0) {
                $draft->add_line('payables', $pesos_balance, 0, 'credit_account', $account->id);
                $draft->with_currency_on_last_line($account->moneda_id, 0, 0);
                $draft->add_line('exchange_difference', 0, $pesos_balance);
            } else {
                $draft->add_line('payables', 0, abs($pesos_balance), 'credit_account', $account->id);
                $draft->with_currency_on_last_line($account->moneda_id, 0, 0);
                $draft->add_line('exchange_difference', abs($pesos_balance), 0);
            }
        }

        return $draft;
    }
}
