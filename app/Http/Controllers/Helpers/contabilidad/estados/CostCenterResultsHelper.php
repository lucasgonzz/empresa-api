<?php

namespace App\Http\Controllers\Helpers\contabilidad\estados;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingProcessor;
use Illuminate\Support\Facades\DB;

/**
 * Resultados por centro de costo (misión centros-de-costo, d1), leídos del mayor.
 *
 * Usa las mismas exclusiones que el estado de resultados (asientos de cierre y apertura y la refundición), así
 * `total.resultado` es exactamente el `resultado` del estado de resultados del mismo rango. Ingresos = haber -
 * debe de las cuentas de ingresos; egresos = debe - haber de las de egresos; resultado = ingresos - egresos.
 * Una fila por centro con movimiento, más "Sin centro" (renglones sin centro) si lo hay.
 */
class CostCenterResultsHelper
{
    /**
     * Arma el informe de un rango.
     *
     * @param int $owner_id
     * @param string $from  'Y-m-d'
     * @param string $to    'Y-m-d'
     * @return array  desde, hasta, models, total.
     */
    public static function results($owner_id, $from, $to)
    {
        AccountingProcessor::process_pending($owner_id);

        $excluded = array_merge(LedgerBalanceQuery::NEUTRAL_TYPES, [LedgerBalanceQuery::RESULT_CLOSING_TYPE]);

        $rows = LedgerBalanceQuery::lines($owner_id, $excluded)
            ->join('accounting_accounts as a', 'a.id', '=', 'l.accounting_account_id')
            ->whereIn('a.type', ['income', 'expense'])
            ->where('e.date', '>=', $from)
            ->where('e.date', '<=', $to)
            ->groupBy('l.cost_center_id', 'a.type')
            ->selectRaw('l.cost_center_id as center_id, a.type as type, SUM(l.debit) as debit, SUM(l.credit) as credit')
            ->get();

        // centro (0 = sin centro) => ['ingresos' => x, 'egresos' => y]
        $by_center = [];

        foreach ($rows as $row) {

            $key = is_null($row->center_id) ? 0 : (int) $row->center_id;

            if (!isset($by_center[$key])) {
                $by_center[$key] = ['ingresos' => 0.0, 'egresos' => 0.0];
            }

            if ($row->type === 'income') {
                $by_center[$key]['ingresos'] += (float) $row->credit - (float) $row->debit;
            } else {
                $by_center[$key]['egresos'] += (float) $row->debit - (float) $row->credit;
            }
        }

        $centers = DB::table('cost_centers')->where('user_id', $owner_id)->get()->keyBy('id');

        $models = [];
        $total = ['ingresos' => 0.0, 'egresos' => 0.0];

        foreach ($by_center as $key => $values) {

            $income = round($values['ingresos'], 2);
            $expense = round($values['egresos'], 2);

            $models[] = [
                'cost_center_id' => $key === 0 ? null : $key,
                'code'           => $key === 0 ? null : (isset($centers[$key]) ? $centers[$key]->code : null),
                'name'           => $key === 0 ? 'Sin centro' : (isset($centers[$key]) ? $centers[$key]->name : 'Centro '.$key),
                'ingresos'       => $income,
                'egresos'        => $expense,
                'resultado'      => round($income - $expense, 2),
            ];

            $total['ingresos'] += $values['ingresos'];
            $total['egresos'] += $values['egresos'];
        }

        // Primero los centros por código y al final "Sin centro".
        usort($models, function ($a, $b) {

            if (is_null($a['cost_center_id']) !== is_null($b['cost_center_id'])) {
                return is_null($a['cost_center_id']) ? 1 : -1;
            }

            return strcmp((string) $a['code'], (string) $b['code']);
        });

        return [
            'desde'  => $from,
            'hasta'  => $to,
            'models' => $models,
            'total'  => [
                'ingresos'  => round($total['ingresos'], 2),
                'egresos'   => round($total['egresos'], 2),
                'resultado' => round($total['ingresos'] - $total['egresos'], 2),
            ],
        ];
    }
}
