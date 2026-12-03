<?php

namespace App\Http\Controllers\Helpers\contabilidad\cierre;

use App\Http\Controllers\Helpers\fixed_assets\FixedAssetDepreciationHelper;
use App\Http\Controllers\Helpers\fixed_assets\FixedAssetGate;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingProcessor;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingReportHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\OpeningBalanceHelper;
use App\Http\Controllers\Helpers\contabilidad\estados\LedgerBalanceQuery;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingPeriodLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ejercicios contables del dueño (mision contabilidad-libros-cierre, b2): listado, cambio de fechas, vista previa
 * del cierre y los chequeos que tienen que pasar antes de cerrar. El cierre y la reapertura en si viven en
 * `FiscalYearCloser`.
 */
class FiscalYearHelper
{
    /** Cantidad de renglones del historial que devuelve el listado. */
    const LOGS_LIMIT = 50;

    /** Duracion maxima de un ejercicio, en meses. */
    const MAX_MONTHS = 24;

    /**
     * Ejercicios del dueño (el primero se crea la primera vez) y los ultimos movimientos del historial.
     *
     * @param int $owner_id
     * @return array  models (ejercicios por fecha de inicio) y logs.
     */
    public static function list($owner_id)
    {
        $settings = OpeningBalanceHelper::ensure_activated($owner_id);

        // El primer ejercicio nace con la contabilidad: del dia de activacion al 31/12 de ese año. Bajo el candado de la
        // configuracion del dueño, asi dos pedidos simultaneos no crean dos.
        if (!AccountingFiscalYear::where('user_id', $owner_id)->exists()) {

            DB::transaction(function () use ($owner_id, $settings) {

                DB::table('accounting_settings')->where('id', $settings->id)->lockForUpdate()->first(['id']);

                if (AccountingFiscalYear::where('user_id', $owner_id)->exists()) {
                    return;
                }

                $start = Carbon::parse(substr((string) $settings->start_date, 0, 10));

                AccountingFiscalYear::create([
                    'user_id'    => $owner_id,
                    'start_date' => $start->format('Y-m-d'),
                    'end_date'   => $start->copy()->endOfYear()->format('Y-m-d'),
                    'status'     => 'open',
                ]);
            });
        }

        return [
            'models' => AccountingFiscalYear::where('user_id', $owner_id)->orderBy('start_date')->get(),
            'logs'   => AccountingPeriodLog::where('user_id', $owner_id)->orderBy('id', 'DESC')->limit(self::LOGS_LIMIT)->get(),
        ];
    }

    /**
     * Cambia las fechas de un ejercicio abierto. El inicio solo se edita en el primero; el fin tiene que ser
     * posterior al inicio y estar a no mas de 24 meses; si hay un ejercicio siguiente abierto se corre a empezar
     * el dia despues del nuevo fin.
     *
     * @param int $owner_id
     * @param int $id
     * @param string|null $start  'Y-m-d' (se ignora si no es el primer ejercicio).
     * @param string|null $end  'Y-m-d'
     * @return \App\Models\AccountingFiscalYear
     *
     * @throws \DomainException  404 si no existe; 422 si no se puede cambiar o las fechas no valen.
     */
    public static function update($owner_id, $id, $start, $end)
    {
        $year = self::own($owner_id, $id);

        if ($year->status !== 'open') {
            throw new \DomainException('El ejercicio está cerrado: reabrilo para cambiar sus fechas.', 422);
        }

        $is_first = !AccountingFiscalYear::where('user_id', $owner_id)->where('start_date', '<', $year->start_date)->exists();

        try {
            $new_start = ($is_first && !empty($start)) ? Carbon::parse(substr((string) $start, 0, 10)) : Carbon::parse(substr((string) $year->start_date, 0, 10));
            $new_end = !empty($end) ? Carbon::parse(substr((string) $end, 0, 10)) : Carbon::parse(substr((string) $year->end_date, 0, 10));
        } catch (\Throwable $e) {
            throw new \DomainException('Las fechas del ejercicio no son válidas.', 422);
        }

        if ($new_end->lte($new_start)) {
            throw new \DomainException('El ejercicio tiene que terminar después de empezar.', 422);
        }

        if ($new_end->gt($new_start->copy()->addMonths(self::MAX_MONTHS))) {
            throw new \DomainException('Un ejercicio no puede durar más de 24 meses.', 422);
        }

        $old_start = substr((string) $year->start_date, 0, 10);

        DB::transaction(function () use ($owner_id, $year, $new_start, $new_end, $old_start) {

            $year->start_date = $new_start->format('Y-m-d');
            $year->end_date = $new_end->format('Y-m-d');
            $year->save();

            // El ejercicio siguiente, si todavia esta abierto, arranca el dia despues del nuevo fin.
            $next = AccountingFiscalYear::where('user_id', $owner_id)->where('id', '!=', $year->id)->where('start_date', '>', $old_start)
                ->orderBy('start_date')->first();

            if (!is_null($next) && $next->status === 'open') {

                $duration = Carbon::parse(substr((string) $next->start_date, 0, 10))->diffInDays(Carbon::parse(substr((string) $next->end_date, 0, 10)));
                $next_start = $new_end->copy()->addDay();

                $next->start_date = $next_start->format('Y-m-d');
                $next->end_date = $next_start->copy()->addDays($duration)->format('Y-m-d');
                $next->save();
            }
        });

        return $year->fresh();
    }

    /**
     * Vista previa del cierre: los chequeos (con su mensaje), la revaluacion propuesta, las lineas de la
     * refundicion y el resultado. No escribe nada.
     *
     * @param int $owner_id
     * @param int $id
     * @return array  puede_cerrar, checks [{key, ok, message}], resultado, revaluacion, refundicion.
     *
     * @throws \DomainException  404 si el ejercicio no existe.
     */
    public static function preview($owner_id, $id)
    {
        $year = self::own($owner_id, $id);

        if ($year->status === 'closed') {

            return [
                'puede_cerrar' => false,
                'checks'       => [['key' => 'abierto', 'ok' => false, 'message' => 'El ejercicio ya está cerrado.']],
                'resultado'    => is_null($year->result_amount) ? 0.0 : (float) $year->result_amount,
                'revaluacion'  => [],
                'refundicion'  => [],
            ];
        }

        $end = substr((string) $year->end_date, 0, 10);
        $revaluation = FxRevaluationHelper::build($owner_id, $end);
        $refund = FiscalYearCloser::result_lines($owner_id, substr((string) $year->start_date, 0, 10), $end);

        $checks = self::checks($owner_id, $year, $revaluation);

        $puede = true;

        foreach ($checks as $check) {
            $puede = $puede && $check['ok'];
        }

        // El resultado a refundir incluye lo que la revaluacion le suma o le resta (diferencias de cambio).
        $result = round($refund['result'] + FxRevaluationHelper::result_effect($revaluation['lines']), 2);

        return [
            'puede_cerrar' => $puede,
            'checks'       => $checks,
            'resultado'    => $result,
            'revaluacion'  => $revaluation['rows'],
            'refundicion'  => $refund['summary'],
        ];
    }

    /**
     * Chequeos previos al cierre, en orden. Procesa los pendientes antes de mirar.
     *
     * @param int $owner_id
     * @param \App\Models\AccountingFiscalYear $year
     * @param array|null $revaluation  Revaluacion ya armada (si no, se arma).
     * @return array  [{key, ok, message}]
     */
    public static function checks($owner_id, $year, $revaluation = null)
    {
        AccountingProcessor::process_pending($owner_id);

        $start = substr((string) $year->start_date, 0, 10);
        $end = substr((string) $year->end_date, 0, 10);
        $end_text = Carbon::parse($end)->format('d/m/Y');

        $checks = [];

        // 1. El ejercicio ya termino.
        $finished = Carbon::now()->format('Y-m-d') > $end;

        $checks[] = [
            'key'     => 'fecha',
            'ok'      => $finished,
            'message' => $finished
                ? 'El ejercicio terminó el '.$end_text.'.'
                : 'El ejercicio termina el '.$end_text.': se puede cerrar desde el '.Carbon::parse($end)->addDay()->format('d/m/Y').'.',
        ];

        // 2. El ejercicio anterior (si hay uno) esta cerrado.
        $previous = AccountingFiscalYear::where('user_id', $owner_id)->where('end_date', '<', $start)->where('status', 'open')->orderBy('start_date')->first();

        $checks[] = [
            'key'     => 'anterior_cerrado',
            'ok'      => is_null($previous),
            'message' => is_null($previous)
                ? 'No hay ejercicios anteriores sin cerrar.'
                : 'Primero cerrá el ejercicio del '.Carbon::parse($previous->start_date)->format('d/m/Y').' al '.Carbon::parse($previous->end_date)->format('d/m/Y').'.',
        ];

        // 3. Ningun comprobante sin contabilizar.
        $pending = count(AccountingReportHelper::pending_errors($owner_id));

        $checks[] = [
            'key'     => 'pendientes',
            'ok'      => $pending === 0,
            'message' => $pending === 0
                ? 'No hay comprobantes sin contabilizar.'
                : 'Hay '.$pending.' comprobantes sin contabilizar. Resolvelos en Pendientes antes de cerrar.',
        ];

        // 4. Los asientos balancean (debe = haber).
        $totals = LedgerBalanceQuery::lines($owner_id, [])->where('e.date', '<=', $end)
            ->selectRaw('COALESCE(SUM(l.debit), 0) as debit, COALESCE(SUM(l.credit), 0) as credit')->first();
        $balances = abs(round((float) $totals->debit - (float) $totals->credit, 2)) < 0.005;

        $checks[] = [
            'key'     => 'balancea',
            'ok'      => $balances,
            'message' => $balances ? 'Las sumas y saldos balancean.' : 'Las sumas y saldos no balancean: revisá los asientos antes de cerrar.',
        ];

        // 5. Con saldos en moneda extranjera hace falta la cotizacion del dolar al ultimo dia.
        if (is_null($revaluation)) {
            $revaluation = FxRevaluationHelper::build($owner_id, $end);
        }

        $missing_rate = $revaluation['has_foreign_balances'] && is_null($revaluation['rate']);

        $checks[] = [
            'key'     => 'cotizacion',
            'ok'      => !$missing_rate,
            'message' => $missing_rate
                ? 'No hay cotización del dólar registrada al '.$end_text.'. Cargala antes de cerrar.'
                : ($revaluation['has_foreign_balances'] ? 'Hay cotización del dólar para revaluar los saldos en moneda extranjera.' : 'No hay saldos en moneda extranjera para revaluar.'),
        ];

        // 6. Bienes de uso (mision bienes-de-uso, d2): solo si el dueño tiene la extension (sin ella la lista de
        // chequeos queda identica a la de b2 y no se consulta ninguna tabla nueva).
        if (FixedAssetGate::owner_enabled($owner_id)) {

            $missing = FixedAssetDepreciationHelper::missing_until($owner_id, $end);

            // Ademas de las cuotas, toda corrida con fecha <= fin del ejercicio tiene que tener su asiento vigente
            // (una corrida anual cuya fecha paso sin cuotas nuevas no se pide sola).
            $without_entry = count(FixedAssetDepreciationHelper::runs_without_entry($owner_id, $end));

            if ($missing > 0) {
                $message = 'Faltan registrar amortizaciones de '.$missing.' bien(es) de uso hasta el '.$end_text.'. Usá «Amortizar hasta…» en Bienes de uso antes de cerrar.';
            } elseif ($without_entry > 0) {
                $message = 'Hay '.$without_entry.' corrida(s) de amortización de bienes de uso sin asiento hasta el '.$end_text.'. Usá «Amortizar hasta…» en Bienes de uso para generarlos antes de cerrar.';
            } else {
                $message = 'Las amortizaciones de bienes de uso están al día.';
            }

            $checks[] = [
                'key'     => 'amortizaciones',
                'ok'      => $missing === 0 && $without_entry === 0,
                'message' => $message,
            ];
        }

        return $checks;
    }

    /**
     * El ejercicio del dueño, o un error 404.
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\AccountingFiscalYear
     *
     * @throws \DomainException
     */
    public static function own($owner_id, $id)
    {
        $year = AccountingFiscalYear::where('user_id', $owner_id)->where('id', (int) $id)->first();

        if (is_null($year)) {
            throw new \DomainException('No encontramos el ejercicio.', 404);
        }

        return $year;
    }

    /**
     * Deja un renglon en el historial de periodos.
     *
     * @param int $owner_id
     * @param int|null $fiscal_year_id
     * @param string $action  'lock' | 'unlock' | 'close' | 'reopen'.
     * @param string|null $before  Cierre de fechas de antes.
     * @param string|null $after  Cierre de fechas de despues.
     * @param int|null $employee_id
     * @param string|null $detail
     * @return void
     */
    public static function log($owner_id, $fiscal_year_id, $action, $before, $after, $employee_id, $detail)
    {
        AccountingPeriodLog::create([
            'user_id'             => $owner_id,
            'fiscal_year_id'      => $fiscal_year_id,
            'action'              => $action,
            'locked_until_before' => $before,
            'locked_until_after'  => $after,
            'employee_id'         => $employee_id,
            'detail'              => is_null($detail) ? null : mb_substr($detail, 0, 255),
        ]);
    }
}
