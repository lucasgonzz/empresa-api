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
     * Costo neto de una venta. La firma de lotes se suma CON SIGNO (consumo negativo, vuelta positiva): lo
     * que una edicion o un renglon quitado devolvio al lote resta del consumo. Las devoluciones por nota de
     * credito NO entran aca: las costea `for_credit_note` con el lote al que volvio la mercaderia.
     *
     * @param int $sale_id
     * @param int $owner_id
     * @return float
     */
    public static function for_sale($sale_id, $owner_id)
    {
        $lines = self::lines('article_sale', 'sale_id', $sale_id, $owner_id);

        // consumo neto = -suma(amount); costo = -suma(amount x costo del lote).
        return self::combine($lines, self::lot_signature($sale_id, 'sale', -1));
    }

    /**
     * Costo de ventas de una venta que se entrega por remitos (mision remitos-entregas, a3a): el costo
     * sigue a la mercaderia, asi que solo cuenta lo REMITIDO (remitos no anulados). Por articulo toma el
     * costo unitario del renglon de la venta (el mismo de `for_sale`) por la cantidad remitida; la parte
     * que explica la firma de lotes (los movimientos del remito llevan el `sale_id`, asi que
     * `lot_signature` ya los ve) se costea con el costo del lote.
     *
     * @param int $sale_id
     * @param int $owner_id
     * @return float
     */
    public static function for_sale_by_delivery_notes($sale_id, $owner_id)
    {
        // Pedido y costo de los renglones, agregados por articulo.
        $per_article = [];

        foreach (self::lines('article_sale', 'sale_id', $sale_id, $owner_id) as $line) {

            $key = (int) $line->article_id;

            if (!isset($per_article[$key])) {
                $per_article[$key] = ['qty' => 0.0, 'cost' => 0.0];
            }

            $per_article[$key]['qty'] += (float) $line->amount;
            $per_article[$key]['cost'] += (float) $line->net_cost;
        }

        // Lo remitido (vigente) por articulo.
        $delivered = DB::table('delivery_note_items as i')
            ->join('delivery_notes as n', 'n.id', '=', 'i.delivery_note_id')
            ->where('n.sale_id', $sale_id)
            ->whereNull('n.annulled_at')
            ->selectRaw('i.article_id as article_id, SUM(i.amount) as amount')
            ->groupBy('i.article_id')
            ->pluck('amount', 'article_id')
            ->all();

        $lots = self::lot_signature($sale_id, 'sale', -1);

        $total = 0.0;

        foreach ($per_article as $article_id => $data) {

            $remitted = isset($delivered[$article_id]) ? min((float) $delivered[$article_id], $data['qty']) : 0.0;

            if ($remitted <= 0 || $data['qty'] <= 0) {
                continue;
            }

            $unit = $data['cost'] / $data['qty'];

            if (!isset($lots[$article_id]) || $lots[$article_id]['qty'] <= 0) {
                $total += $remitted * $unit;
                continue;
            }

            $covered = min($lots[$article_id]['qty'], $remitted);
            $lot_cost = $lots[$article_id]['cost'] * ($covered / $lots[$article_id]['qty']);

            $total += $lot_cost + ($remitted - $covered) * $unit;
        }

        return round($total, 2);
    }

    /**
     * Costo neto de las lineas de una nota de credito de cliente. Si el articulo usa lotes, la mercaderia
     * que volvio a un lote con costo se valua a ese costo; el resto, al del renglon.
     *
     * @param int $current_acount_id
     * @param int $owner_id
     * @return float
     */
    public static function for_credit_note($current_acount_id, $owner_id)
    {
        $lines = self::lines('article_current_acount', 'current_acount_id', $current_acount_id, $owner_id);

        return self::combine($lines, self::lot_signature($current_acount_id, 'credit_note', 1));
    }

    /**
     * Costo de los renglones, usando el costo de lote para la cantidad que la firma explica.
     *
     * @param \Illuminate\Support\Collection $lines  article_id, amount y net_cost de cada renglon.
     * @param array $lots  article_id => ['qty' => unidades netas con costo de lote, 'cost' => importe].
     * @return float
     */
    protected static function combine($lines, array $lots)
    {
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
     * Firma de lotes de un documento, por articulo, solo de lotes con costo.
     *
     * @param int $document_id
     * @param string $kind  'sale' (movimientos de la venta que no son devolucion) o 'credit_note'.
     * @param int $sign     -1 para consumo de venta (la firma de salida es negativa), 1 para devolucion.
     * @return array  article_id => ['qty' => unidades netas, 'cost' => importe].
     */
    protected static function lot_signature($document_id, $kind, $sign)
    {
        $query = DB::table('stock_movement_lots as l')
            ->join('stock_movements as s', 's.id', '=', 'l.stock_movement_id')
            ->join('article_lots as a', 'a.id', '=', 'l.article_lot_id')
            ->whereNotNull('a.cost');

        if ($kind === 'sale') {
            $query->where('s.sale_id', $document_id)->whereNull('s.nota_credito_id');
        } else {
            $query->where('s.nota_credito_id', $document_id);
        }

        $records = $query->get(['s.article_id', 'l.amount', 'a.cost']);

        $result = [];

        foreach ($records as $record) {

            $qty = $sign * (float) $record->amount;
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
