<?php

namespace App\Http\Controllers\Helpers\fixed_assets;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingEventRecorder;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cuotas de amortizacion y corridas de bienes de uso (mision bienes-de-uso, d2).
 *
 * - Cada cuota es una fila `fixed_asset_depreciations` unica por (bien, periodo): correr dos veces el mismo mes
 *   crea una sola. La garantia real son el `lockForUpdate` del bien y el unico de la tabla.
 * - Las cuotas se agrupan en una CORRIDA (`fixed_asset_depreciation_runs`, unica por (dueño, periodo)): es el
 *   documento contable (un asiento por corrida). Frecuencia mensual: corrida del mismo mes; anual: corrida del
 *   mes de cierre del ejercicio que contiene el periodo (si no hay ejercicio, diciembre).
 * - Nunca se amortiza el mes en curso ni uno futuro.
 */
class FixedAssetDepreciationHelper
{
    /**
     * Frecuencia de los asientos del dueño.
     *
     * @param int $owner_id
     * @return string  'monthly' | 'annual'.
     */
    public static function frequency($owner_id)
    {
        $value = DB::table('users')->where('id', $owner_id)->value('fixed_asset_entry_frequency');

        return $value === 'annual' ? 'annual' : 'monthly';
    }

    /**
     * Ultimo mes que se puede amortizar: el anterior al actual.
     *
     * @return string  'AAAA-MM'.
     */
    public static function last_allowed_period()
    {
        return Carbon::now()->startOfMonth()->subMonth()->format('Y-m');
    }

    /**
     * Valida un periodo pedido.
     *
     * @param string $period  'AAAA-MM'.
     * @return void
     *
     * @throws \DomainException  422 si no es un periodo o es del mes en curso o futuro.
     */
    public static function assert_period_allowed($period)
    {
        $last = self::last_allowed_period();

        if (!is_string($period) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) || $period > $last) {
            throw new \DomainException('Solo se puede amortizar hasta el mes anterior al actual ('.Carbon::createFromFormat('Y-m-d', $last.'-01')->format('m/Y').').', 422);
        }
    }

    /**
     * Crea las cuotas que faltan de TODOS los bienes del dueño hasta un periodo (desde el alta de cada uno).
     *
     * @param int $owner_id
     * @param string $period  'AAAA-MM' (ya validado).
     * @return int  Cuotas creadas.
     */
    public static function depreciate_until($owner_id, $period)
    {
        $frequency = self::frequency($owner_id);
        $created = 0;
        $run_ids = [];

        $ids = DB::table('fixed_assets')->where('user_id', $owner_id)->orderBy('id')->pluck('id')->all();

        foreach ($ids as $asset_id) {
            $created += self::depreciate_asset($owner_id, $asset_id, $period, $frequency, $run_ids);
        }

        self::notify_runs($owner_id, $run_ids);

        return $created;
    }

    /**
     * Crea las cuotas que faltan de UN bien hasta un periodo, bajo el candado de su fila.
     *
     * @param int $owner_id
     * @param int $asset_id
     * @param string $period  'AAAA-MM'.
     * @param string $frequency  'monthly' | 'annual'.
     * @param array $run_ids  Se le agregan los ids de las corridas tocadas (por referencia).
     * @return int  Cuotas creadas.
     */
    public static function depreciate_asset($owner_id, $asset_id, $period, $frequency, array &$run_ids)
    {
        $created = 0;

        DB::transaction(function () use ($owner_id, $asset_id, $period, $frequency, &$run_ids, &$created) {

            $asset = DB::table('fixed_assets')->where('id', $asset_id)->lockForUpdate()->first();

            if (is_null($asset)) {
                return;
            }

            $existing = DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset_id)->pluck('period')->all();
            $now = Carbon::now()->format('Y-m-d H:i:s');

            foreach (FixedAssetDepreciationCalculator::schedule($asset) as $cuota_period => $amount) {

                if ($cuota_period > $period || in_array($cuota_period, $existing, true)) {
                    continue;
                }

                $run_id = self::run_for($owner_id, $cuota_period, $frequency);

                DB::table('fixed_asset_depreciations')->insert([
                    'user_id'                         => $owner_id,
                    'fixed_asset_id'                  => $asset_id,
                    'fixed_asset_depreciation_run_id' => $run_id,
                    'period'                          => $cuota_period,
                    'amount'                          => $amount,
                    'created_at'                      => $now,
                    'updated_at'                      => $now,
                ]);

                $run_ids[$run_id] = $run_id;
                $created++;
            }
        });

        return $created;
    }

    /**
     * Corrida donde cae la cuota de un periodo (la crea si falta).
     *
     * @param int $owner_id
     * @param string $period  Periodo de la cuota.
     * @param string $frequency  'monthly' | 'annual'.
     * @return int  Id de la corrida.
     */
    public static function run_for($owner_id, $period, $frequency)
    {
        $run_period = $period;
        $entry_date = Carbon::createFromFormat('Y-m-d', $period.'-01')->endOfMonth()->format('Y-m-d');

        if ($frequency === 'annual') {

            $first_day = $period.'-01';

            $year = DB::table('accounting_fiscal_years')
                ->where('user_id', $owner_id)
                ->where('start_date', '<=', $first_day)
                ->where('end_date', '>=', $first_day)
                ->orderBy('start_date')
                ->first();

            if (is_null($year)) {
                $run_period = substr($period, 0, 4).'-12';
                $entry_date = substr($period, 0, 4).'-12-31';
            } else {
                $entry_date = substr((string) $year->end_date, 0, 10);
                $run_period = substr($entry_date, 0, 7);
            }
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');

        DB::table('fixed_asset_depreciation_runs')->insertOrIgnore([[
            'user_id'    => $owner_id,
            'period'     => $run_period,
            'entry_date' => $entry_date,
            'frequency'  => $frequency,
            'created_at' => $now,
            'updated_at' => $now,
        ]]);

        return (int) DB::table('fixed_asset_depreciation_runs')->where('user_id', $owner_id)->where('period', $run_period)->value('id');
    }

    /**
     * Avisa al motor contable que las corridas cambiaron (solo si el dueño tiene contabilidad).
     *
     * @param int $owner_id
     * @param array $run_ids
     * @return void
     */
    public static function notify_runs($owner_id, array $run_ids)
    {
        if (count($run_ids) === 0 || !AccountingGate::owner_enabled($owner_id)) {
            return;
        }

        foreach ($run_ids as $run_id) {
            AccountingEventRecorder::record('fixed_asset_depreciation_runs', $run_id, $owner_id, 'updated');
        }
    }

    /**
     * Ids de las corridas que ya deberian tener asiento y no lo tienen: fecha ya llegada y <= al tope, no anterior a
     * la activacion de la contabilidad y con alguna cuota de un mes >= al de la activacion (las demas no generan
     * asiento nunca). Vacio si el dueño no usa contabilidad.
     *
     * @param int $owner_id
     * @param string $until_date  'Y-m-d' tope de la fecha de la corrida (se limita a hoy).
     * @return array  Enteros.
     */
    public static function runs_without_entry($owner_id, $until_date)
    {
        if (!AccountingGate::owner_enabled($owner_id)) {
            return [];
        }

        $settings = DB::table('accounting_settings')->where('user_id', $owner_id)->first();

        if (is_null($settings) || empty($settings->start_date)) {
            return [];
        }

        $start = substr((string) $settings->start_date, 0, 10);
        $limit = min($until_date, Carbon::now()->format('Y-m-d'));

        $ids = DB::table('fixed_asset_depreciation_runs as r')
            ->where('r.user_id', $owner_id)
            ->where('r.entry_date', '>=', $start)
            ->where('r.entry_date', '<=', $limit)
            ->whereExists(function ($sub) use ($start) {
                $sub->select(DB::raw(1))->from('fixed_asset_depreciations as d')
                    ->whereColumn('d.fixed_asset_depreciation_run_id', 'r.id')
                    ->where('d.period', '>=', substr($start, 0, 7));
            })
            ->whereNotExists(function ($sub) use ($owner_id) {
                $sub->select(DB::raw(1))->from('journal_entries as e')
                    ->where('e.user_id', $owner_id)
                    ->where('e.source_type', 'fixed_asset_depreciation_runs')
                    ->whereColumn('e.source_id', 'r.id')
                    ->where('e.status', 'active');
            })
            ->pluck('r.id')
            ->all();

        return array_map('intval', $ids);
    }

    /**
     * Vuelve a pedir al motor contable el asiento de las corridas cuya fecha ya paso y no lo tienen (una corrida
     * anual no se pide sola cuando llega su fecha). Lo llama el comando de amortizacion.
     *
     * @param int $owner_id
     * @return int  Corridas reencoladas.
     */
    public static function renotify_runs_without_entry($owner_id)
    {
        $ids = self::runs_without_entry($owner_id, Carbon::now()->format('Y-m-d'));

        self::notify_runs($owner_id, array_combine($ids, $ids) ?: []);

        return count($ids);
    }

    /**
     * Avisa al motor contable que cambio la baja de un bien (solo si el dueño tiene contabilidad).
     *
     * @param int $owner_id
     * @param int $asset_id
     * @return void
     */
    public static function notify_disposal($owner_id, $asset_id)
    {
        if (AccountingGate::owner_enabled($owner_id)) {
            AccountingEventRecorder::record('fixed_assets', $asset_id, $owner_id, 'updated');
        }
    }

    /**
     * Ultimo mes completamente cerrado por el cierre de fechas de la contabilidad.
     *
     * @param int $owner_id
     * @return string|null  'AAAA-MM', o null si no hay contabilidad o no hay cierre.
     */
    public static function closed_limit_period($owner_id)
    {
        if (!AccountingGate::owner_enabled($owner_id)) {
            return null;
        }

        $locked = DB::table('accounting_settings')->where('user_id', $owner_id)->value('locked_until');

        if (empty($locked)) {
            return null;
        }

        $day = Carbon::parse(substr((string) $locked, 0, 10));

        if ($day->format('Y-m-d') === $day->copy()->endOfMonth()->format('Y-m-d')) {
            return $day->format('Y-m');
        }

        return $day->copy()->startOfMonth()->subMonth()->format('Y-m');
    }

    /**
     * Cuenta los bienes que tienen cuotas sin registrar hasta el fin de un ejercicio (para el cierre).
     *
     * @param int $owner_id
     * @param string $end_date  'Y-m-d' de cierre del ejercicio.
     * @return int
     */
    public static function missing_until($owner_id, $end_date)
    {
        $end_period = substr($end_date, 0, 7);
        $count = 0;

        $assets = DB::table('fixed_assets')->where('user_id', $owner_id)->where('acquired_at', '<=', $end_date)->get();

        foreach ($assets as $asset) {

            $existing = DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset->id)->pluck('period')->all();

            foreach (FixedAssetDepreciationCalculator::schedule($asset) as $period => $amount) {

                if ($period <= $end_period && !in_array($period, $existing, true)) {
                    $count++;
                    break;
                }
            }
        }

        return $count;
    }

    /**
     * Recalcula las cuotas de un bien despues de cambiar sus datos economicos: las borra y las recrea hasta el
     * ultimo periodo que tenia, conservando la corrida de cada periodo que ya existia.
     *
     * @param int $owner_id
     * @param int $asset_id
     * @return array  Ids de las corridas tocadas (las de antes y las de despues).
     */
    public static function recalculate($owner_id, $asset_id)
    {
        $run_ids = [];

        DB::transaction(function () use ($owner_id, $asset_id, &$run_ids) {

            $asset = DB::table('fixed_assets')->where('id', $asset_id)->lockForUpdate()->first();
            $old = DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset_id)->pluck('fixed_asset_depreciation_run_id', 'period')->all();

            if (is_null($asset) || count($old) === 0) {
                return;
            }

            $last = max(array_keys($old));
            $frequency = self::frequency($owner_id);
            $now = Carbon::now()->format('Y-m-d H:i:s');

            foreach ($old as $old_run) {
                $run_ids[(int) $old_run] = (int) $old_run;
            }

            DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset_id)->delete();

            foreach (FixedAssetDepreciationCalculator::schedule($asset) as $period => $amount) {

                if ($period > $last) {
                    continue;
                }

                $run_id = isset($old[$period]) ? (int) $old[$period] : self::run_for($owner_id, $period, $frequency);

                DB::table('fixed_asset_depreciations')->insert([
                    'user_id'                         => $owner_id,
                    'fixed_asset_id'                  => $asset_id,
                    'fixed_asset_depreciation_run_id' => $run_id,
                    'period'                          => $period,
                    'amount'                          => $amount,
                    'created_at'                      => $now,
                    'updated_at'                      => $now,
                ]);

                $run_ids[$run_id] = $run_id;
            }
        });

        return $run_ids;
    }
}
