<?php

namespace App\Http\Controllers\Helpers\cost_centers;

use Illuminate\Support\Facades\DB;

/**
 * Informe operativo "Imputaciones por centro" (misión centros-de-costo, d1): sale de las imputaciones, NUNCA
 * del mayor, así que funciona sin contabilidad. Una fila por centro y moneda con movimiento; la fecha del
 * documento es su `created_at`. Los importes están en la moneda del documento.
 */
class CostCenterReportHelper
{
    /**
     * Arma el informe de un rango.
     *
     * @param int $owner_id
     * @param string $from  'Y-m-d'
     * @param string $to    'Y-m-d'
     * @return array  desde, hasta, models, totales_por_moneda.
     */
    public static function report($owner_id, $from, $to)
    {
        // [centro][moneda] => ['gastos' => x, 'compras' => y]
        $acc = [];

        $expenses = DB::table('expenses')
            ->where('user_id', $owner_id)
            ->where('cost_center_allocated', 1)
            ->where('created_at', '>=', $from.' 00:00:00')
            ->where('created_at', '<=', $to.' 23:59:59')
            ->get(['id', 'amount', 'importe_iva', 'moneda_id']);

        $expense_shares = CostCenterAllocationHelper::shares_for_many('expense', $expenses->pluck('id')->all());

        foreach ($expenses as $expense) {
            self::accumulate($acc, 'expense', $expense, 'gastos', isset($expense_shares[$expense->id]) ? $expense_shares[$expense->id] : []);
        }

        $orders = DB::table('provider_orders')
            ->where('user_id', $owner_id)
            ->where('cost_center_allocated', 1)
            ->where('created_at', '>=', $from.' 00:00:00')
            ->where('created_at', '<=', $to.' 23:59:59')
            ->get(['id', 'total', 'moneda_id']);

        $order_shares = CostCenterAllocationHelper::shares_for_many('provider_order', $orders->pluck('id')->all());

        foreach ($orders as $order) {
            self::accumulate($acc, 'provider_order', $order, 'compras', isset($order_shares[$order->id]) ? $order_shares[$order->id] : []);
        }

        $centers = DB::table('cost_centers')->where('user_id', $owner_id)->get()->keyBy('id');

        $models = [];
        $totals = [];

        foreach ($acc as $center_id => $by_currency) {

            foreach ($by_currency as $currency_id => $values) {

                $expenses_total = round($values['gastos'], 2);
                $orders_total = round($values['compras'], 2);

                $models[] = [
                    'cost_center_id' => (int) $center_id,
                    'code'           => isset($centers[$center_id]) ? $centers[$center_id]->code : null,
                    'name'           => isset($centers[$center_id]) ? $centers[$center_id]->name : null,
                    'moneda_id'      => (int) $currency_id,
                    'gastos'         => $expenses_total,
                    'compras'        => $orders_total,
                    'total'          => round($expenses_total + $orders_total, 2),
                ];

                if (!isset($totals[$currency_id])) {
                    $totals[$currency_id] = ['gastos' => 0.0, 'compras' => 0.0, 'total' => 0.0];
                }

                $totals[$currency_id]['gastos'] = round($totals[$currency_id]['gastos'] + $expenses_total, 2);
                $totals[$currency_id]['compras'] = round($totals[$currency_id]['compras'] + $orders_total, 2);
                $totals[$currency_id]['total'] = round($totals[$currency_id]['total'] + $expenses_total + $orders_total, 2);
            }
        }

        usort($models, function ($a, $b) {
            return strcmp((string) $a['code'].'|'.$a['moneda_id'], (string) $b['code'].'|'.$b['moneda_id']);
        });

        return [
            'desde'              => $from,
            'hasta'              => $to,
            'models'             => $models,
            'totales_por_moneda' => (object) $totals,
        ];
    }

    /**
     * Suma al acumulado lo que le toca a cada centro de un documento.
     *
     * @param array $acc  Acumulado (por referencia).
     * @param string $type  expense | provider_order
     * @param object $document
     * @param string $column  'gastos' | 'compras'
     * @param array $shares  Participaciones del documento (ya leídas en lote).
     * @return void
     */
    protected static function accumulate(array &$acc, $type, $document, $column, array $shares)
    {
        $currency_id = (int) $document->moneda_id > 0 ? (int) $document->moneda_id : 1;

        $parts = CostCenterAllocationHelper::split(
            CostCenterAllocationHelper::base_of($type, $document),
            $shares
        );

        foreach ($parts as $part) {

            if (!isset($acc[$part['cost_center_id']][$currency_id])) {
                $acc[$part['cost_center_id']][$currency_id] = ['gastos' => 0.0, 'compras' => 0.0];
            }

            $acc[$part['cost_center_id']][$currency_id][$column] += $part['amount'];
        }
    }
}
