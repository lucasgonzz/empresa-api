<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\estados\LedgerBalanceQuery;
use Illuminate\Support\Facades\DB;

/**
 * Ajuste por diferencia de cambio de UNA cuenta corriente en moneda extranjera (mision
 * contabilidad-nucleo, b1, ronda 4). Solo lectura.
 *
 * Deudores (clientes) o Proveedores (proveedores) llevan, por cada documento de la cuenta, el importe en
 * pesos y en moneda con referencia a la cuenta corriente. Cuando el saldo en moneda de la cuenta es CERO,
 * el saldo en pesos tiene que ser cero: lo que sobre o falte se asienta contra "Diferencias de cambio".
 * Hay UN ajuste por cada punto en que el saldo en moneda llega a cero, fechado en ese cierre; los
 * movimientos posteriores no lo cambian. Si la cuenta nunca llego a cero no se ajusta (queda para la
 * revaluacion de cierre de b2).
 *
 * Se calcula sobre los renglones de los demas asientos (nunca sobre sus propios ajustes), asi es
 * idempotente y se regenera por hash cuando cambia algun documento, sin depender del orden en que se
 * asentaron.
 */
class CreditAccountFxEntryGenerator
{
    /**
     * Ajustes de la cuenta: uno por cada punto en que el saldo en moneda llega a cero.
     *
     * Se recorren cronologicamente (fecha del asiento y, dentro del dia, el primer asiento de cada documento) los renglones vigentes de la cuenta, sin los
     * ajustes. En cada cierre de un asiento con saldo acumulado en moneda cero, el ajuste es el saldo en
     * pesos acumulado desde el cero anterior (o el inicio): se fecha en ese cierre y su clave es
     * "tipo:id" del documento que cerro, estable aunque lleguen movimientos posteriores. Un ajuste solo
     * cambia si cambia algo anterior a su punto.
     *
     * @param int $owner_id
     * @param int $id  Id de la cuenta corriente (credit_accounts.id).
     * @param object $settings
     * @return array  clave => EntryDraft (vacio si no hay cuenta en moneda extranjera o ningun ajuste).
     */
    public static function build_all($owner_id, $id, $settings)
    {
        $account = DB::table('credit_accounts')->where('id', $id)->first();

        if (is_null($account) || (int) $account->user_id !== (int) $owner_id || (int) $account->moneda_id <= 1) {
            return [];
        }

        if (!in_array($account->model_name, ['client', 'provider'], true)) {
            return [];
        }

        $is_client = $account->model_name === 'client';
        $role = $is_client ? 'receivables' : 'payables';

        // Renglones de la cuenta en orden cronologico, sin los ajustes.
        $query = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $owner_id)
            ->where('l.role', $role)
            ->where('l.reference_type', 'credit_account')
            ->where('l.reference_id', $account->id)
            ->whereNotNull('l.currency_amount');

        // Sin los propios ajustes ni el asiento de cierre y apertura de ejercicio (b2): estos llevan la cuenta a cero
        // en moneda sin que haya habido un cobro o un pago, y dispararian un ajuste falso. La lista de tipos
        // neutros vive en un solo lugar, la consulta unica del mayor.
        $records = LedgerBalanceQuery::without_types($query, array_merge(['credit_account_fx'], LedgerBalanceQuery::NEUTRAL_TYPES))
            // Solo asientos VIGENTES: los revertidos y sus contraasientos se anulan entre si y un cero de una
            // version anterior no tiene que sobrevivir a una edicion o a un borrado.
            ->where('e.status', 'active')
            // Dentro del dia, por el PRIMER asiento de cada documento (estable aunque se edite): la clave del
            // cierre no salta entre documentos del mismo dia.
            ->orderBy('e.date')
            ->orderByRaw('COALESCE((SELECT MIN(x.id) FROM journal_entries x WHERE x.user_id = e.user_id AND x.source_type <=> e.source_type AND x.source_id <=> e.source_id AND x.source_key IS NULL), e.id)')
            ->orderBy('e.id')->orderBy('l.id')
            ->get(['e.id as entry_id', 'e.date', 'e.source_type', 'e.source_id', 'l.debit', 'l.credit', 'l.currency_amount']);

        $sign = $is_client ? 1 : -1;
        $currency_balance = 0.0;
        $pesos_balance = 0.0;
        $last_zero_pesos = 0.0;
        $points = [];
        $count = count($records);

        foreach ($records as $index => $record) {

            $currency_balance += $sign * ((float) $record->debit > 0 ? (float) $record->currency_amount : -(float) $record->currency_amount);
            $pesos_balance += $sign * ((float) $record->debit - (float) $record->credit);

            $closes_entry = ($index === $count - 1) || ((int) $records[$index + 1]->entry_id !== (int) $record->entry_id);

            if (!$closes_entry || abs($currency_balance) >= 0.005) {
                continue;
            }

            $segment = round($pesos_balance - $last_zero_pesos, 2);
            $last_zero_pesos = $pesos_balance;

            // Clave estable: el documento que cerro la cuenta (los repetidos suman y quedan con la ultima fecha).
            $key = (is_null($record->source_type) ? 'manual' : $record->source_type).':'.(is_null($record->source_id) ? 0 : $record->source_id);

            if (!isset($points[$key])) {
                $points[$key] = ['segment' => 0.0, 'date' => null];
            }

            $points[$key]['segment'] += $segment;
            $points[$key]['date'] = substr((string) $record->date, 0, 10);
        }

        $drafts = [];

        foreach ($points as $key => $point) {

            $amount = round($point['segment'], 2);

            if (abs($amount) < 0.005) {
                continue;
            }

            $drafts[$key] = self::draft($account, $is_client, $amount, $point['date']);
        }

        return $drafts;
    }

    /**
     * Borrador del ajuste de un cierre: lleva a cero el saldo en pesos que sobra (cliente, saldo deudor;
     * proveedor, saldo acreedor) contra "Diferencias de cambio".
     *
     * @param object $account
     * @param bool $is_client
     * @param float $pesos_balance  Saldo en pesos del tramo (positivo = sobra deuda).
     * @param string $date
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft
     */
    protected static function draft($account, $is_client, $pesos_balance, $date)
    {
        $draft = new EntryDraft($date, 'Ajuste por diferencia de cambio (cuenta corriente N° '.$account->id.')');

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
