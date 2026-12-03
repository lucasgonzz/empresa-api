<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

use App\Models\AccountingSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Activacion de la contabilidad de un dueño (mision contabilidad-nucleo, b1): siembra el plan de
 * cuentas, fija las MARCAS DE AGUA (maximo id de cada tipo de documento: lo anterior no se
 * re-asienta) y graba el asiento de "Saldos iniciales" con lo que el comercio ya tenia (cajas,
 * deudores, cheques en cartera, mercaderias, proveedores y cheques propios pendientes) contra Capital.
 *
 * Se llama al asignar la extension y, de forma perezosa e idempotente, desde cualquier endpoint o
 * proceso contable que encuentre al dueño sin configuracion.
 */
class OpeningBalanceHelper
{
    /**
     * Tablas con marca de agua por id.
     *
     * @var array
     */
    const WATERMARK_TABLES = [
        'sales', 'afip_tickets', 'current_acounts', 'provider_orders', 'provider_order_afip_tickets',
        'expenses', 'movimiento_cajas', 'movimiento_entre_cajas',
    ];

    /**
     * Activa si todavia no esta activada.
     *
     * @param int $owner_id
     * @return \App\Models\AccountingSetting
     */
    public static function ensure_activated($owner_id)
    {
        $settings = AccountingSetting::where('user_id', $owner_id)->first();

        if (!is_null($settings)) {
            return $settings;
        }

        return self::activate($owner_id);
    }

    /**
     * Activa la contabilidad del dueño (idempotente: si ya esta activada, no hace nada).
     *
     * @param int $owner_id
     * @return \App\Models\AccountingSetting
     */
    public static function activate($owner_id)
    {
        return DB::transaction(function () use ($owner_id) {

            // Serializa activaciones simultaneas del mismo dueño.
            DB::table('users')->where('id', $owner_id)->lockForUpdate()->first(['id']);

            $existing = AccountingSetting::where('user_id', $owner_id)->first();

            if (!is_null($existing)) {
                return $existing;
            }

            ChartOfAccountsHelper::seed_if_missing($owner_id);

            $marks = [];

            foreach (self::WATERMARK_TABLES as $table) {
                $marks[$table] = (int) DB::table($table)->max('id');
            }

            $now = Carbon::now();

            $settings = AccountingSetting::create([
                'user_id'        => $owner_id,
                'start_date'     => $now->format('Y-m-d'),
                'activated_at'   => $now->format('Y-m-d H:i:s'),
                'watermarks'     => $marks,
                'last_entry_num' => 0,
            ]);

            self::create_opening_entry($owner_id, $settings, $now->format('Y-m-d'));

            return $settings;
        });
    }

    /**
     * Graba el asiento de saldos iniciales (si hay algo que asentar).
     *
     * @param int $owner_id
     * @param \App\Models\AccountingSetting $settings
     * @param string $date
     * @return void
     */
    protected static function create_opening_entry($owner_id, $settings, $date)
    {
        $draft = new EntryDraft($date, 'Saldos iniciales');
        $dollar = PaymentRowsResolver::owner_dollar($owner_id);

        // Cajas: cada una con su subcuenta; en dolares se pasan a pesos con el dolar cargado.
        $cajas = DB::table('cajas')->where('user_id', $owner_id)->get(['id', 'saldo', 'moneda_id']);

        foreach ($cajas as $caja) {

            $balance = (float) $caja->saldo;

            if ((int) $caja->moneda_id > 1) {
                $balance = is_null($dollar) ? 0.0 : $balance * $dollar;
            }

            if (abs($balance) < 0.005) {
                continue;
            }

            if ($balance > 0) {
                $draft->add_line('cash', $balance, 0, 'caja', $caja->id);
            } else {
                $draft->add_line('cash', 0, abs($balance), 'caja', $caja->id);
            }
        }

        // Deudores (cuentas corrientes de clientes en pesos).
        $receivables = (float) DB::table('credit_accounts')->where('model_name', 'client')->where('user_id', $owner_id)
            ->where(function ($q) {
                $q->whereNull('moneda_id')->orWhere('moneda_id', 1);
            })->sum('saldo');

        $draft->add_line('receivables', max($receivables, 0), abs(min($receivables, 0)));

        // Cheques recibidos en cartera.
        $checks = (float) DB::table('cheques')->where('user_id', $owner_id)->where('tipo', 'recibido')
            ->whereNull('estado_manual')
            ->where(function ($q) {
                $q->whereNull('endosado_a_provider_id')->orWhere('endosado_a_provider_id', 0);
            })
            ->whereNull('endosado_en_expense_id')
            ->sum('amount');

        $draft->add_line('checks_to_deposit', $checks, 0);

        // Mercaderias valuadas a costo.
        $inventory = (float) DB::table('articles')->where('user_id', $owner_id)->whereNull('deleted_at')
            ->selectRaw('COALESCE(SUM(GREATEST(stock, 0) * COALESCE(cost, 0)), 0) as total')->value('total');

        $draft->add_line('inventory', $inventory, 0);

        // Proveedores.
        $payables = (float) DB::table('credit_accounts')->where('model_name', 'provider')->where('user_id', $owner_id)
            ->where(function ($q) {
                $q->whereNull('moneda_id')->orWhere('moneda_id', 1);
            })->sum('saldo');

        $draft->add_line('payables', abs(min($payables, 0)), max($payables, 0));

        // Cheques propios pendientes de pago.
        $own_checks = (float) DB::table('cheques')->where('user_id', $owner_id)->where('tipo', 'emitido')
            ->whereNull('estado_manual')->whereNull('endosado_desde_cheque_id')->sum('amount');

        $draft->add_line('checks_payable', 0, $own_checks);

        if ($draft->is_empty()) {
            return;
        }

        // Capital cierra la diferencia.
        $difference = round($draft->total_debit() - $draft->total_credit(), 2);

        $draft->add_line('capital', $difference < 0 ? abs($difference) : 0, $difference > 0 ? $difference : 0);

        $lines = [];

        foreach ($draft->lines as $line) {
            $line['accounting_account_id'] = ChartOfAccountsHelper::account_for($owner_id, $line['role'], $line['reference_type'], $line['reference_id']);
            $lines[] = $line;
        }

        $employee_id = \Illuminate\Support\Facades\Auth::id();

        JournalEntryService::create_entry($owner_id, $settings, [
            'date'        => $date,
            'description' => 'Saldos iniciales',
            'is_manual'   => 1,
            'employee_id' => $employee_id ? $employee_id : null,
        ], $lines);
    }
}
