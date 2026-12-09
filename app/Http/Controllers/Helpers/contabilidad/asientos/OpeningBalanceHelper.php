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
        'expenses', 'movimiento_cajas', 'movimiento_entre_cajas', 'delivery_notes',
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
     * Activa la contabilidad del dueño (idempotente, si ya esta activada no hace nada).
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

            self::create_first_exchange_rate($owner_id, $now);

            self::create_opening_entry($owner_id, $settings, $now->format('Y-m-d'));

            return $settings;
        });
    }

    /**
     * Si el dueño nunca registro una cotizacion del dolar (el registro nace cuando el usuario cambia el
     * dolar) y tiene `users.dollar` cargado, crea el primer registro con ese valor a la fecha de
     * activacion: sin el, todo lo que este en dolares quedaria sin cotizacion. Solo corre con la
     * extension activa.
     *
     * @param int $owner_id
     * @param \Carbon\Carbon $now
     * @return void
     */
    protected static function create_first_exchange_rate($owner_id, $now)
    {
        if (DB::table('dolar_cotizacion_registros')->where('user_id', $owner_id)->exists()) {
            return;
        }

        $dollar = PaymentRowsResolver::owner_dollar($owner_id);

        if (is_null($dollar)) {
            return;
        }

        DB::table('dolar_cotizacion_registros')->insert([
            'user_id'     => $owner_id,
            'origen'      => 'activacion',
            'disparo'     => 'activacion',
            'valor_dolar' => $dollar,
            'created_at'  => $now->format('Y-m-d H:i:s'),
            'updated_at'  => $now->format('Y-m-d H:i:s'),
        ]);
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

        // Cuentas corrientes en moneda extranjera: en pesos con el dolar cargado a la fecha de activacion, con su
        // moneda, cotizacion y referencia a la cuenta (asi los cobros y pagos las valuan y las ajustan).
        if (!is_null($dollar)) {

            $foreign = DB::table('credit_accounts')->whereIn('model_name', ['client', 'provider'])->where('user_id', $owner_id)
                ->where('moneda_id', '>', 1)->get(['id', 'model_name', 'saldo', 'moneda_id']);

            foreach ($foreign as $account) {

                $balance = round((float) $account->saldo, 2);

                if (abs($balance) < 0.005) {
                    continue;
                }

                $pesos = round(abs($balance) * $dollar, 2);
                $is_client = $account->model_name === 'client';
                $on_debit = $is_client ? $balance > 0 : $balance < 0;

                $role = $is_client ? 'receivables' : 'payables';

                $draft->add_line($role, $on_debit ? $pesos : 0, $on_debit ? 0 : $pesos, 'credit_account', $account->id);
                $draft->with_currency_on_last_line($account->moneda_id, $dollar, abs($balance));
            }
        }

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
            // Generado por la activacion: no se edita ni se borra como un asiento manual.
            'source_type' => 'opening_balance',
            'is_manual'   => 0,
            'employee_id' => $employee_id ? $employee_id : null,
        ], $lines);
    }

    /**
     * Fija o cambia el cierre de periodo. Reabrir un periodo (bajar o quitar el cierre) es cosa del dueño.
     *
     * @param int $owner_id
     * @param int|null $employee_id  Quien lo cambia.
     * @param string|null $locked_until  'Y-m-d' o vacio para quitar el cierre.
     * @param bool $is_owner  Si quien lo cambia es el dueño.
     * @return \App\Models\AccountingSetting
     *
     * @throws \DomainException  422 si la fecha no es valida, 403 si un empleado intenta reabrir.
     */
    public static function update_lock($owner_id, $employee_id, $locked_until, $is_owner)
    {
        $settings = self::ensure_activated($owner_id);

        $new = null;

        if (!is_null($locked_until) && trim((string) $locked_until) !== '') {
            try {
                $new = Carbon::parse(substr((string) $locked_until, 0, 10))->format('Y-m-d');
            } catch (\Throwable $e) {
                throw new \DomainException('La fecha de cierre no es válida.', 422);
            }
        }

        $current = empty($settings->locked_until) ? null : substr((string) $settings->locked_until, 0, 10);

        $reopens = !is_null($current) && (is_null($new) || $new < $current);

        if ($reopens && !$is_owner) {
            throw new \DomainException('Solo el dueño puede reabrir un período cerrado.', 403);
        }

        // Un ejercicio cerrado no se reabre bajando fechas a mano: se reabre el ejercicio (con sus contraasientos).
        if ($reopens) {

            $closed = DB::table('accounting_fiscal_years')
                ->where('user_id', $owner_id)->where('status', 'closed')
                ->where('end_date', '>', is_null($new) ? '1900-01-01' : $new)
                ->orderBy('end_date', 'DESC')->first();

            if (!is_null($closed)) {
                throw new \DomainException('El ejercicio del '.Carbon::parse($closed->start_date)->format('d/m/Y').' al '.Carbon::parse($closed->end_date)->format('d/m/Y').' está cerrado. Para cambiar esas fechas, reabrí el ejercicio.', 422);
            }
        }

        // Historial: cada vez que el cierre de fechas se mueve queda una fila (quien, de que fecha a cual).
        if ($new !== $current) {
            DB::table('accounting_period_logs')->insert([
                'user_id' => $owner_id, 'action' => $reopens ? 'unlock' : 'lock', 'locked_until_before' => $current, 'locked_until_after' => $new,
                'employee_id' => $employee_id, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        DB::table('accounting_settings')->where('id', $settings->id)->update([
            'locked_until'          => $new,
            'locked_by_employee_id' => $employee_id,
            'updated_at'            => date('Y-m-d H:i:s'),
        ]);

        return $settings;
    }
}
