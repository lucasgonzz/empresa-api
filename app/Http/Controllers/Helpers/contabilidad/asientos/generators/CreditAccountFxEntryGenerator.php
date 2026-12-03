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
 * El ajuste se fecha en el ULTIMO momento en que el saldo en moneda llego a cero y no cambia por los
 * movimientos posteriores. Si nunca llego a cero no se ajusta (queda para la revaluacion de cierre de b2).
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

        // Renglones de la cuenta en orden cronologico (fecha del asiento y despues su id), sin los ajustes.
        $records = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $owner_id)
            ->where('l.role', $role)
            ->where('l.reference_type', 'credit_account')
            ->where('l.reference_id', $account->id)
            ->whereNotNull('l.currency_amount')
            ->whereRaw("(e.source_type IS NULL OR e.source_type <> 'credit_account_fx')")
            ->orderBy('e.date')->orderBy('e.id')->orderBy('l.id')
            ->get(['e.id as entry_id', 'e.date', 'l.debit', 'l.credit', 'l.currency_amount']);

        $sign = $is_client ? 1 : -1;

        // ULTIMO punto (al cierre de un asiento) en que el saldo acumulado en moneda quedo en cero: el
        // ajuste es el saldo en pesos de ese punto y se fecha ahi. Lo posterior no lo cambia.
        $currency_balance = 0.0;
        $pesos_balance = 0.0;
        $point_pesos = null;
        $point_date = null;
        $count = count($records);

        foreach ($records as $index => $record) {

            $currency_balance += $sign * ((float) $record->debit > 0 ? (float) $record->currency_amount : -(float) $record->currency_amount);
            $pesos_balance += $sign * ((float) $record->debit - (float) $record->credit);

            $closes_entry = ($index === $count - 1) || ((int) $records[$index + 1]->entry_id !== (int) $record->entry_id);

            if ($closes_entry && abs($currency_balance) < 0.005) {
                $point_pesos = round($pesos_balance, 2);
                $point_date = substr((string) $record->date, 0, 10);
            }
        }

        if (is_null($point_pesos) || abs($point_pesos) < 0.005) {
            return null;
        }

        $pesos_balance = $point_pesos;

        $draft = new EntryDraft($point_date, 'Ajuste por diferencia de cambio (cuenta corriente N° '.$account->id.')');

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
