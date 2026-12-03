<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Models\JournalEntry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Alta, edicion y baja de ASIENTOS MANUALES (mision contabilidad-nucleo, b1).
 *
 * Reglas: al menos 2 renglones, cada uno con debe XOR haber mayor a cero, cuentas imputables y
 * activas del dueño, suma del debe = suma del haber y fecha posterior al cierre de periodo. Los
 * asientos automaticos no se tocan desde aca. Todo error es un `\DomainException` con un mensaje
 * pensado para mostrarse tal cual (el controlador lo devuelve como 422).
 */
class ManualJournalEntryHelper
{
    /** Mensaje cuando se intenta tocar un asiento que genero un comprobante. */
    const MESSAGE_AUTOMATIC = 'Los asientos automáticos se corrigen desde el comprobante que los generó.';

    /**
     * Un asiento del dueño (manual o automatico), o null.
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\JournalEntry|null
     */
    public static function find($owner_id, $id)
    {
        return JournalEntry::where('user_id', $owner_id)->where('id', $id)->first();
    }

    /**
     * Crea un asiento manual.
     *
     * @param int $owner_id
     * @param int|null $employee_id  Quien lo carga.
     * @param array $data            date, description, lines[{accounting_account_id, debit, credit}].
     * @return \App\Models\JournalEntry
     *
     * @throws \DomainException
     */
    public static function create($owner_id, $employee_id, array $data)
    {
        $settings = OpeningBalanceHelper::ensure_activated($owner_id);

        $date = self::valid_date($data);

        self::assert_open($settings, $date);

        $lines = self::valid_lines($owner_id, $data);

        return DB::transaction(function () use ($owner_id, $employee_id, $date, $data, $lines) {

            $settings = AccountingSetting::where('user_id', $owner_id)->lockForUpdate()->first();

            return JournalEntryService::create_entry($owner_id, $settings, [
                'date'        => $date,
                'description' => self::description($data),
                'is_manual'   => 1,
                'employee_id' => $employee_id,
            ], $lines);
        });
    }

    /**
     * Edita un asiento manual (reemplaza fecha, descripcion y renglones).
     *
     * @param int $owner_id
     * @param int $id
     * @param array $data
     * @return \App\Models\JournalEntry
     *
     * @throws \DomainException
     */
    public static function update($owner_id, $id, array $data)
    {
        $entry = self::manual_entry($owner_id, $id);
        $settings = OpeningBalanceHelper::ensure_activated($owner_id);

        // Ni la fecha vieja ni la nueva pueden caer en un periodo cerrado.
        self::assert_open($settings, substr((string) $entry->date, 0, 10));

        $date = self::valid_date($data);

        self::assert_open($settings, $date);

        $lines = self::valid_lines($owner_id, $data);

        DB::transaction(function () use ($entry, $date, $data, $lines) {

            DB::table('journal_entries')->where('id', $entry->id)->update([
                'date'        => $date,
                'description' => self::description($data),
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);

            DB::table('journal_entry_lines')->where('journal_entry_id', $entry->id)->delete();

            JournalEntryService::insert_lines($entry->id, $lines);
        });

        return JournalEntry::find($entry->id);
    }

    /**
     * Borra un asiento manual con sus renglones.
     *
     * @param int $owner_id
     * @param int $id
     * @return void
     *
     * @throws \DomainException
     */
    public static function delete($owner_id, $id)
    {
        $entry = self::manual_entry($owner_id, $id);
        $settings = OpeningBalanceHelper::ensure_activated($owner_id);

        self::assert_open($settings, substr((string) $entry->date, 0, 10));

        DB::transaction(function () use ($entry) {
            DB::table('journal_entry_lines')->where('journal_entry_id', $entry->id)->delete();
            DB::table('journal_entries')->where('id', $entry->id)->delete();
        });
    }

    /**
     * El asiento manual del dueño, o un error.
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\JournalEntry
     *
     * @throws \DomainException
     */
    protected static function manual_entry($owner_id, $id)
    {
        $entry = JournalEntry::where('user_id', $owner_id)->where('id', $id)->first();

        if (is_null($entry)) {
            throw new \DomainException('No encontramos el asiento.');
        }

        if (!(int) $entry->is_manual) {
            throw new \DomainException(self::MESSAGE_AUTOMATIC);
        }

        return $entry;
    }

    /**
     * Fecha valida 'Y-m-d' del pedido.
     *
     * @param array $data
     * @return string
     *
     * @throws \DomainException
     */
    protected static function valid_date(array $data)
    {
        $raw = isset($data['date']) ? (string) $data['date'] : '';

        try {
            return Carbon::parse(substr($raw, 0, 10))->format('Y-m-d');
        } catch (\Throwable $e) {
            throw new \DomainException('La fecha del asiento no es válida.');
        }
    }

    /**
     * Descripcion del asiento (por defecto "Asiento manual").
     *
     * @param array $data
     * @return string
     */
    protected static function description(array $data)
    {
        $text = isset($data['description']) ? trim((string) $data['description']) : '';

        return mb_substr($text === '' ? 'Asiento manual' : $text, 0, 255);
    }

    /**
     * Falla si la fecha cae en un periodo cerrado.
     *
     * @param \App\Models\AccountingSetting $settings
     * @param string $date
     * @return void
     *
     * @throws \DomainException
     */
    protected static function assert_open($settings, $date)
    {
        if (empty($settings->locked_until)) {
            return;
        }

        $locked = substr((string) $settings->locked_until, 0, 10);

        if ($date <= $locked) {
            throw new \DomainException('El período está cerrado hasta el '.Carbon::parse($locked)->format('d/m/Y').'. Usá una fecha posterior.');
        }
    }

    /**
     * Valida los renglones y los devuelve listos para grabar.
     *
     * @param int $owner_id
     * @param array $data
     * @return array
     *
     * @throws \DomainException
     */
    protected static function valid_lines($owner_id, array $data)
    {
        $raw = isset($data['lines']) && is_array($data['lines']) ? $data['lines'] : [];

        if (count($raw) < 2) {
            throw new \DomainException('El asiento necesita al menos dos renglones.');
        }

        $lines = [];
        $debit_total = 0.0;
        $credit_total = 0.0;

        foreach ($raw as $line) {

            $debit = EntryDraft::money(isset($line['debit']) ? $line['debit'] : 0);
            $credit = EntryDraft::money(isset($line['credit']) ? $line['credit'] : 0);

            if ($debit < 0 || $credit < 0) {
                throw new \DomainException('Los importes no pueden ser negativos.');
            }

            if (($debit > 0) === ($credit > 0)) {
                throw new \DomainException('Cada renglón tiene que llevar un importe, o al debe o al haber (no los dos).');
            }

            $account = AccountingAccount::where('user_id', $owner_id)
                ->where('id', isset($line['accounting_account_id']) ? (int) $line['accounting_account_id'] : 0)
                ->first();

            if (is_null($account)) {
                throw new \DomainException('Elegí una cuenta del plan de cuentas en cada renglón.');
            }

            if (!(int) $account->is_postable) {
                throw new \DomainException('La cuenta '.$account->code.' '.$account->name.' agrupa otras cuentas: elegí una subcuenta.');
            }

            if (!(int) $account->is_active) {
                throw new \DomainException('La cuenta '.$account->code.' '.$account->name.' está desactivada.');
            }

            $debit_total += $debit;
            $credit_total += $credit;

            $lines[] = [
                'accounting_account_id' => $account->id,
                'debit'                 => $debit,
                'credit'                => $credit,
                'detail'                => isset($line['detail']) ? mb_substr((string) $line['detail'], 0, 255) : null,
            ];
        }

        if (abs(round($debit_total, 2) - round($credit_total, 2)) >= 0.005) {
            throw new \DomainException(
                'El asiento no balancea: debe '.number_format($debit_total, 2, ',', '.').' y haber '.number_format($credit_total, 2, ',', '.')
            );
        }

        return $lines;
    }
}
