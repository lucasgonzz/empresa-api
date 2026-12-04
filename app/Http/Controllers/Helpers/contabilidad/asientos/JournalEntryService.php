<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

use App\Http\Controllers\Helpers\contabilidad\asientos\generators\AfipTicketEntryGenerator;
use App\Http\Controllers\Helpers\contabilidad\asientos\generators\CashMovementEntryGenerator;
use App\Http\Controllers\Helpers\contabilidad\asientos\generators\CashTransferEntryGenerator;
use App\Http\Controllers\Helpers\contabilidad\asientos\generators\ChequeEntryGenerator;
use App\Http\Controllers\Helpers\contabilidad\asientos\generators\CreditAccountFxEntryGenerator;
use App\Http\Controllers\Helpers\contabilidad\asientos\generators\CurrentAcountEntryGenerator;
use App\Http\Controllers\Helpers\contabilidad\asientos\generators\DeliveryNoteEntryGenerator;
use App\Http\Controllers\Helpers\contabilidad\asientos\generators\ExpenseEntryGenerator;
use App\Http\Controllers\Helpers\contabilidad\asientos\generators\ProviderOrderAfipTicketEntryGenerator;
use App\Http\Controllers\Helpers\contabilidad\asientos\generators\ProviderOrderEntryGenerator;
use App\Http\Controllers\Helpers\contabilidad\asientos\generators\SaleEntryGenerator;
use App\Models\AccountingSetting;
use App\Models\JournalEntry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sincroniza el asiento de UN documento con su estado actual (mision contabilidad-nucleo, b1).
 *
 * Es idempotente: pide al generador del tipo lo que se espera asentar, lo compara por hash con el
 * asiento vigente y solo escribe si cambio. Si el documento ya no genera asiento (borrado, fuera de
 * universo) o cambio, revierte el vigente con un contraasiento (`reversal`) y, si corresponde, crea
 * la version siguiente. Todo bajo el candado de la fila de configuracion del dueño, que serializa la
 * numeracion y el procesamiento.
 */
class JournalEntryService
{
    /**
     * Generador de cada tipo de documento (nombre de tabla).
     *
     * @var array
     */
    const GENERATORS = [
        'sales'                       => SaleEntryGenerator::class,
        'afip_tickets'                => AfipTicketEntryGenerator::class,
        'current_acounts'             => CurrentAcountEntryGenerator::class,
        'provider_orders'             => ProviderOrderEntryGenerator::class,
        'provider_order_afip_tickets' => ProviderOrderAfipTicketEntryGenerator::class,
        'expenses'                    => ExpenseEntryGenerator::class,
        'cheques'                     => ChequeEntryGenerator::class,
        'movimiento_cajas'            => CashMovementEntryGenerator::class,
        'movimiento_entre_cajas'      => CashTransferEntryGenerator::class,
        'delivery_notes'              => DeliveryNoteEntryGenerator::class,
        'fixed_asset_depreciation_runs' => \App\Http\Controllers\Helpers\contabilidad\asientos\generators\FixedAssetDepreciationEntryGenerator::class,
        'fixed_assets'                => \App\Http\Controllers\Helpers\contabilidad\asientos\generators\FixedAssetDisposalEntryGenerator::class,
        // Mermas de las transferencias entre unidades (mision transferencias-entre-unidades, c2): solo la merma asienta.
        'deposit_movement_differences' => \App\Http\Controllers\Helpers\contabilidad\asientos\generators\DepositMovementDifferenceEntryGenerator::class,
        'import_dispatches'           => \App\Http\Controllers\Helpers\contabilidad\asientos\generators\ImportDispatchEntryGenerator::class,
        'import_dispatch_settlements' => \App\Http\Controllers\Helpers\contabilidad\asientos\generators\ImportDispatchSettlementEntryGenerator::class,
    ];

    /**
     * Tolerancia de redondeo: una diferencia de hasta 5 centavos se asienta como diferencia de
     * redondeo; mas que eso es un error visible.
     */
    const ROUNDING_TOLERANCE = 0.05;

    /**
     * Sincroniza el asiento de un documento.
     *
     * @param int $owner_id
     * @param string $type  Nombre de la tabla del documento.
     * @param int $id
     * @return void
     *
     * @throws \DomainException  Con el motivo legible si el documento no se puede asentar.
     */
    public static function sync($owner_id, $type, $id)
    {
        if (!isset(self::GENERATORS[$type]) && $type !== 'credit_account_fx') {
            throw new \DomainException('Tipo de documento contable desconocido: '.$type);
        }

        ChartOfAccountsHelper::forget_memo();

        DB::transaction(function () use ($owner_id, $type, $id) {

            $settings = AccountingSetting::where('user_id', $owner_id)->lockForUpdate()->first();

            if (is_null($settings)) {
                throw new \DomainException('La contabilidad todavía no está activada para este comercio.');
            }

            // El "documento" credit_account_fx es la cuenta corriente: se revisan sus ajustes de cambio.
            if ($type === 'credit_account_fx') {
                self::adjust_account($owner_id, $id, $settings);
                return;
            }

            $draft = self::build_draft($owner_id, $type, $id, $settings);

            self::apply($owner_id, $type, $id, $settings, $draft);

            // Despues de cualquier documento de una cuenta en moneda extranjera se revisa el ajuste de la cuenta.
            self::adjust_foreign_accounts($owner_id, $type, $id, $settings);
        });
    }

    /**
     * Revisa el ajuste por diferencia de cambio de cada cuenta corriente en moneda extranjera que el
     * documento toca (por los renglones de sus asientos, incluidos los revertidos).
     *
     * @param int $owner_id
     * @param string $type
     * @param int $id
     * @param \App\Models\AccountingSetting $settings
     * @return void
     */
    protected static function adjust_foreign_accounts($owner_id, $type, $id, $settings)
    {
        $accounts = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $owner_id)
            ->where('e.source_type', $type)
            ->where('e.source_id', $id)
            ->where('l.reference_type', 'credit_account')
            ->distinct()
            ->pluck('l.reference_id')
            ->all();

        foreach ($accounts as $account_id) {
            self::adjust_account($owner_id, $account_id, $settings);
        }
    }

    /**
     * Deja los ajustes de cambio de UNA cuenta corriente como los pide el generador: un asiento por cada
     * cierre en cero (su clave), y revierte los que ya no corresponden.
     *
     * @param int $owner_id
     * @param int $account_id
     * @param \App\Models\AccountingSetting $settings
     * @return void
     */
    protected static function adjust_account($owner_id, $account_id, $settings)
    {
        $drafts = CreditAccountFxEntryGenerator::build_all($owner_id, $account_id, $settings);

        foreach ($drafts as $key => $draft) {
            self::apply($owner_id, 'credit_account_fx', $account_id, $settings, $draft, $key);
        }

        // Ajustes vigentes de cierres que dejaron de existir.
        $stale = DB::table('journal_entries')
            ->where('user_id', $owner_id)->where('source_type', 'credit_account_fx')->where('source_id', $account_id)
            ->where('status', 'active')->whereNotNull('source_key')
            ->pluck('source_key')->unique()->all();

        foreach ($stale as $key) {
            if (!isset($drafts[$key])) {
                self::apply($owner_id, 'credit_account_fx', $account_id, $settings, null, $key);
            }
        }
    }

    /**
     * Borrador esperado del documento, o null si no corresponde asiento (incluye lo anterior a la
     * marca de agua de la activacion).
     *
     * @param int $owner_id
     * @param string $type
     * @param int $id
     * @param \App\Models\AccountingSetting $settings
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    protected static function build_draft($owner_id, $type, $id, $settings)
    {
        $marks = is_array($settings->watermarks) ? $settings->watermarks : [];

        if (isset($marks[$type]) && (int) $id <= (int) $marks[$type]) {
            return null;
        }

        $generator = self::GENERATORS[$type];

        return $generator::build($owner_id, $id, $settings);
    }

    /**
     * Deja el asiento vigente del documento igual al borrador.
     *
     * @param int $owner_id
     * @param string $type
     * @param int $id
     * @param \App\Models\AccountingSetting $settings
     * @param \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null $draft
     * @return void
     */
    protected static function apply($owner_id, $type, $id, $settings, $draft, $key = null)
    {
        $active = self::scope_key(JournalEntry::where('user_id', $owner_id)
            ->where('source_type', $type)
            ->where('source_id', $id), $key)
            ->where('status', 'active')
            ->orderBy('id')
            ->get();

        if (is_null($draft) || $draft->is_empty()) {
            foreach ($active as $entry) {
                self::reverse($entry, $settings);
            }
            return;
        }

        self::balance($draft, $type, $id);

        $hash = $draft->hash();

        if (count($active) === 1 && $active[0]->hash === $hash) {
            return;
        }

        $version = 1 + (int) self::scope_key(JournalEntry::where('user_id', $owner_id)->where('source_type', $type)->where('source_id', $id), $key)->max('version');

        // Resuelve las cuentas ANTES de tocar nada (puede crear subcuentas o fallar).
        $lines = self::resolve_lines($owner_id, $draft);

        foreach ($active as $entry) {
            self::reverse($entry, $settings);
        }

        $date = $draft->date;
        $description = $draft->description;
        $first_open = self::first_open_date($settings);

        if (!is_null($first_open) && $date < $first_open) {
            $description = 'Ajuste de '.$draft->description.' del '.Carbon::parse($date)->format('d/m/Y');
            $date = $first_open;
        }

        /*
         * Cuentas por unidad (mision cuentas-por-unidad, c3): con `multiempresa` el asiento lleva la unidad de su documento.
         * Va FUERA del hash (`EntryDraft` no se toca): no se regenera ningun asiento existente al prender la extension. Sin
         * la extension no se agrega la clave ni se consulta nada de unidades.
         */
        $header = [
            'date'        => $date,
            'description' => $description,
            'source_type' => $type,
            'source_id'   => $id,
            'source_key'  => $key,
            'version'     => $version,
            'status'      => 'active',
            'hash'        => $hash,
            'is_manual'   => 0,
        ];

        if (\App\Http\Controllers\Helpers\business_units\MultiempresaGate::owner_enabled($owner_id)) {

            $unidad_id = \App\Http\Controllers\Helpers\business_units\UnidadDeAsientoResolver::resolver($owner_id, $type, $id);

            if (!is_null($unidad_id)) {
                $header['business_unit_id'] = $unidad_id;
            }
        }

        self::create_entry($owner_id, $settings, $header, $lines);
    }

    /**
     * Acota una consulta de asientos a una clave de fuente (null = los que no tienen clave).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string|null $key
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected static function scope_key($query, $key)
    {
        return is_null($key) ? $query->whereNull('source_key') : $query->where('source_key', $key);
    }

    /**
     * Primer dia abierto (el siguiente al cierre), o null si no hay periodo cerrado.
     *
     * @param \App\Models\AccountingSetting $settings
     * @return string|null  'Y-m-d'
     */
    public static function first_open_date($settings)
    {
        if (empty($settings->locked_until)) {
            return null;
        }

        return Carbon::parse(substr((string) $settings->locked_until, 0, 10))->addDay()->format('Y-m-d');
    }

    /**
     * Verifica que el borrador balancee: agrega una linea de redondeo si la diferencia es de hasta
     * 5 centavos y, si es mayor, falla con un mensaje legible.
     *
     * @param \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft $draft
     * @param string $type
     * @param int $id
     * @return void
     *
     * @throws \DomainException
     */
    protected static function balance($draft, $type, $id)
    {
        $difference = round($draft->total_debit() - $draft->total_credit(), 2);

        if (abs($difference) < 0.005) {
            return;
        }

        if (abs($difference) > self::ROUNDING_TOLERANCE) {
            throw new \DomainException(
                'El asiento de '.$draft->label.' no balancea por '.number_format(abs($difference), 2, ',', '.')
                .': debe '.number_format($draft->total_debit(), 2, ',', '.').' y haber '.number_format($draft->total_credit(), 2, ',', '.')
            );
        }

        if ($difference > 0) {
            $draft->add_line('rounding_difference', 0, $difference);
        } else {
            $draft->add_line('rounding_difference', abs($difference), 0);
        }
    }

    /**
     * Traduce los renglones por rol a renglones por cuenta.
     *
     * @param int $owner_id
     * @param \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft $draft
     * @return array
     */
    protected static function resolve_lines($owner_id, $draft)
    {
        $lines = [];

        foreach ($draft->lines as $line) {
            $line['accounting_account_id'] = ChartOfAccountsHelper::account_for($owner_id, $line['role'], $line['reference_type'], $line['reference_id']);
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Revierte un asiento: crea su contraasiento (renglones invertidos) y lo marca `reversed`. Es publico
     * porque la reapertura de un ejercicio (b2) anula con el los asientos del cierre; no cambia su comportamiento.
     *
     * @param \App\Models\JournalEntry $entry
     * @param \App\Models\AccountingSetting $settings
     * @return void
     */
    public static function reverse($entry, $settings)
    {
        $date = substr((string) $entry->date, 0, 10);
        $description = 'Contraasiento de '.$entry->description;
        $first_open = self::first_open_date($settings);

        if (!is_null($first_open) && $date < $first_open) {
            $date = $first_open;
        }

        $lines = [];

        foreach (DB::table('journal_entry_lines')->where('journal_entry_id', $entry->id)->orderBy('id')->get() as $line) {
            $lines[] = [
                'accounting_account_id' => $line->accounting_account_id,
                'role'                  => $line->role,
                'reference_type'        => $line->reference_type,
                'reference_id'          => $line->reference_id,
                'cost_center_id'        => $line->cost_center_id,
                'debit'                 => (float) $line->credit,
                'credit'                => (float) $line->debit,
                'currency_id'           => $line->currency_id,
                'exchange_rate'         => $line->exchange_rate,
                'currency_amount'       => $line->currency_amount,
                'detail'                => $line->detail,
            ];
        }

        $header = [
            'date'              => $date,
            'description'       => $description,
            'source_type'       => $entry->source_type,
            'source_id'         => $entry->source_id,
            'source_key'        => $entry->source_key,
            'version'           => $entry->version,
            'status'            => 'reversal',
            'reverses_entry_id' => $entry->id,
            'hash'              => null,
            'is_manual'         => $entry->is_manual,
        ];

        // Cuentas por unidad (c3): el contraasiento copia la unidad del original (sin la clave si el original no tiene).
        if (!is_null($entry->business_unit_id)) {
            $header['business_unit_id'] = (int) $entry->business_unit_id;
        }

        self::create_entry($entry->user_id, $settings, $header, $lines);

        DB::table('journal_entries')->where('id', $entry->id)->update(['status' => 'reversed', 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * Graba un asiento con su numero correlativo y sus renglones. Quien llama ya tiene bloqueada la
     * fila de configuracion.
     *
     * @param int $owner_id
     * @param \App\Models\AccountingSetting $settings  Se actualiza `last_entry_num` en memoria.
     * @param array $header  date, description, source_type, source_id, version, status, hash, is_manual...
     * @param array $lines   Renglones con accounting_account_id, debit y credit (y opcionales).
     * @return \App\Models\JournalEntry
     */
    public static function create_entry($owner_id, $settings, array $header, array $lines)
    {
        $num = (int) DB::table('accounting_settings')->where('id', $settings->id)->value('last_entry_num') + 1;

        DB::table('accounting_settings')->where('id', $settings->id)->update(['last_entry_num' => $num]);

        $entry = JournalEntry::create(array_merge([
            'user_id'     => $owner_id,
            'num'         => $num,
            'version'     => 1,
            'status'      => 'active',
            'is_manual'   => 0,
            'employee_id' => null,
        ], $header));

        self::insert_lines($entry->id, $lines);

        return $entry;
    }

    /**
     * Inserta los renglones de un asiento.
     *
     * @param int $entry_id
     * @param array $lines
     * @return void
     */
    public static function insert_lines($entry_id, array $lines)
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];

        foreach ($lines as $line) {
            $rows[] = [
                'journal_entry_id'      => $entry_id,
                'accounting_account_id' => $line['accounting_account_id'],
                'debit'                 => EntryDraft::money($line['debit']),
                'credit'                => EntryDraft::money($line['credit']),
                'role'                  => isset($line['role']) ? $line['role'] : null,
                'reference_type'        => isset($line['reference_type']) ? $line['reference_type'] : null,
                'reference_id'          => isset($line['reference_id']) ? $line['reference_id'] : null,
                'cost_center_id'        => isset($line['cost_center_id']) ? $line['cost_center_id'] : null,
                'currency_id'           => isset($line['currency_id']) ? $line['currency_id'] : null,
                'exchange_rate'         => isset($line['exchange_rate']) ? $line['exchange_rate'] : null,
                'currency_amount'       => isset($line['currency_amount']) ? $line['currency_amount'] : null,
                'detail'                => isset($line['detail']) ? $line['detail'] : null,
                'created_at'            => $now,
                'updated_at'            => $now,
            ];
        }

        DB::table('journal_entry_lines')->insert($rows);
    }
}
