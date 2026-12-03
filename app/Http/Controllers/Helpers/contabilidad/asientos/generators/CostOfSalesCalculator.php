<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\sale\CostoDeVentaHelper;
use Illuminate\Support\Facades\DB;

/**
 * Costo de la mercaderia de una venta o de una nota de credito (mision contabilidad-nucleo, b1).
 *
 * Usa la MISMA expresion que `ContabilidadRepository` (`CostoDeVentaHelper::expresion_costo_neto_de_linea`),
 * asi el costo asentado coincide con el reporte. En ventas, si el articulo usa lotes (a1) y el lote
 * consumido tiene costo, esa cantidad se costea con el del lote; el resto, con el costo del renglon.
 */
class CostOfSalesCalculator
{
    /**
     * Costo neto de una venta.
     *
     * @param int $sale_id
     * @param int $owner_id
     * @return float
     */
    public static function for_sale($sale_id, $owner_id)
    {
        $lines = self::lines('article_sale', 'sale_id', $sale_id, $owner_id);

        if (count($lines) === 0) {
            return 0.0;
        }

        $lots = self::lot_consumption($sale_id);

        // Agrupa los renglones por articulo.
        $per_article = [];

        foreach ($lines as $line) {

            $key = (int) $line->article_id;

            if (!isset($per_article[$key])) {
                $per_article[$key] = ['qty' => 0.0, 'cost' => 0.0];
            }

            $per_article[$key]['qty'] += (float) $line->amount;
            $per_article[$key]['cost'] += (float) $line->net_cost;
        }

        $total = 0.0;

        foreach ($per_article as $article_id => $data) {

            if (!isset($lots[$article_id]) || $lots[$article_id]['qty'] <= 0 || $data['qty'] <= 0) {
                $total += $data['cost'];
                continue;
            }

            $unit = $data['cost'] / $data['qty'];
            $covered = min($lots[$article_id]['qty'], $data['qty']);
            $lot_cost = $lots[$article_id]['cost'] * ($covered / $lots[$article_id]['qty']);

            $total += $lot_cost + ($data['qty'] - $covered) * $unit;
        }

        return round($total, 2);
    }

    /**
     * Costo neto de las lineas de una nota de credito de cliente.
     *
     * @param int $current_acount_id
     * @param int $owner_id
     * @return float
     */
    public static function for_credit_note($current_acount_id, $owner_id)
    {
        $total = 0.0;

        foreach (self::lines('article_current_acount', 'current_acount_id', $current_acount_id, $owner_id) as $line) {
            $total += (float) $line->net_cost;
        }

        return round($total, 2);
    }

    /**
     * Renglones de un pivot con su costo neto (misma formula que el reporte).
     *
     * @param string $table
     * @param string $foreign_key
     * @param int $document_id
     * @param int $owner_id
     * @return \Illuminate\Support\Collection
     */
    protected static function lines($table, $foreign_key, $document_id, $owner_id)
    {
        $query = DB::table($table)->where($table.'.'.$foreign_key, $document_id);

        $net_cost = CostoDeVentaHelper::expresion_costo_neto_de_linea(
            $query,
            $table,
            CostoDeVentaHelper::user_por_id($owner_id)
        );

        return $query->selectRaw($table.'.article_id as article_id, '.$table.'.amount as amount, COALESCE('.$net_cost.', 0) as net_cost')->get();
    }

    /**
     * Consumo por lote de una venta: article_id => ['qty' => unidades con costo de lote, 'cost' => importe].
     *
     * @param int $sale_id
     * @return array
     */
    protected static function lot_consumption($sale_id)
    {
        $records = DB::table('stock_movement_lots as l')
            ->join('stock_movements as s', 's.id', '=', 'l.stock_movement_id')
            ->join('article_lots as a', 'a.id', '=', 'l.article_lot_id')
            ->where('s.sale_id', $sale_id)
            ->whereNotNull('a.cost')
            ->get(['s.article_id', 'l.amount', 'a.cost']);

        $result = [];

        foreach ($records as $record) {

            $qty = abs((float) $record->amount);
            $key = (int) $record->article_id;

            if (!isset($result[$key])) {
                $result[$key] = ['qty' => 0.0, 'cost' => 0.0];
            }

            $result[$key]['qty'] += $qty;
            $result[$key]['cost'] += $qty * (float) $record->cost;
        }

        return $result;
    }
}
