<?php

namespace App\Http\Controllers\Helpers\remitos;

use App\Models\Article;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * Pedido, remitido y pendiente de remitir de las ventas por remitos (mision remitos-entregas, a3a).
 *
 * El pendiente se calcula por (venta, articulo, variante): pedido = suma de `article_sale.amount`
 * de esas filas; remitido = suma de `delivery_note_items.amount` de los remitos NO anulados de la
 * venta; pendiente = pedido - remitido. No usa `article_sale.delivered_amount` (lo pisa la edicion de
 * la venta y prende `en_acopio`) ni referencia `article_sale.id` (cambia en cada edicion).
 * Solo lee.
 */
class DeliveryNotePendingHelper
{
    /**
     * Clave de un (articulo, variante): la variante null, 0 y '' cuentan como "sin variante".
     *
     * @param int $article_id
     * @param int|string|null $article_variant_id
     * @return string
     */
    public static function key($article_id, $article_variant_id)
    {
        return (int) $article_id.'|'.(int) $article_variant_id;
    }

    /**
     * Renglones de una venta con pedido, remitido y pendiente, mas el precio ponderado.
     *
     * @param int $sale_id
     * @return array  Lista de ['article_id', 'article_name', 'article_variant_id', 'ordered',
     *                'delivered', 'pending', 'usa_lotes', 'price'], en el orden de la venta.
     */
    public static function items_de_venta($sale_id)
    {
        $por_venta = self::calcular([$sale_id]);

        return isset($por_venta[$sale_id]) ? $por_venta[$sale_id] : [];
    }

    /**
     * Pedido, remitido y pendiente de varias ventas con dos consultas agrupadas.
     *
     * @param array $sale_ids
     * @return array  sale_id => lista de renglones (misma forma que `items_de_venta`).
     */
    public static function calcular($sale_ids)
    {
        if (empty($sale_ids)) {
            return [];
        }

        // Pedido y precio de cada (venta, articulo, variante), en el orden en que se cargo.
        $filas = DB::table('article_sale')
            ->whereIn('sale_id', $sale_ids)
            ->orderBy('id')
            ->get(['sale_id', 'article_id', 'article_variant_id', 'amount', 'price']);

        // Lo ya remitido (remitos vigentes) por (venta, articulo, variante).
        $remitido = DB::table('delivery_note_items as i')
            ->join('delivery_notes as n', 'n.id', '=', 'i.delivery_note_id')
            ->whereIn('n.sale_id', $sale_ids)
            ->whereNull('n.annulled_at')
            ->get(['n.sale_id', 'i.article_id', 'i.article_variant_id', 'i.amount', 'i.stock_movement_id']);

        // Libro de stock de las ventas: lo acreditado por nota de credito y lo que sigue afuera del stock
        // (remitos vigentes, NC y anulaciones, con signo; mas abajo se suman los renglones sin movimiento). Una NC sobre un remito vigente baja lo que
        // sigue afuera Y cuenta como acreditada: el pendiente las resta una sola vez cada una.
        $acreditado = [];
        $afuera = [];

        foreach (DB::table('stock_movements as m')
            ->leftJoin('concepto_stock_movements as c', 'c.id', '=', 'm.concepto_stock_movement_id')
            ->whereIn('m.sale_id', $sale_ids)
            ->whereNotNull('m.article_id')
            ->get(['m.sale_id', 'm.article_id', 'm.article_variant_id', 'm.amount', 'c.name as concepto']) as $fila) {

            $clave = $fila->sale_id.'#'.self::key($fila->article_id, $fila->article_variant_id);

            $afuera[$clave] = (isset($afuera[$clave]) ? $afuera[$clave] : 0.0) - (float) $fila->amount;

            if ($fila->concepto === 'Nota de credito') {
                $acreditado[$clave] = (isset($acreditado[$clave]) ? $acreditado[$clave] : 0.0) + (float) $fila->amount;
            }
        }

        $entregado = [];

        foreach ($remitido as $fila) {

            $clave = $fila->sale_id.'#'.self::key($fila->article_id, $fila->article_variant_id);

            $entregado[$clave] = (isset($entregado[$clave]) ? $entregado[$clave] : 0.0) + (float) $fila->amount;

            // Renglon vigente que no genero movimiento (el articulo no llevaba stock): sigue "afuera"
            // aunque el libro no lo vea.
            if (is_null($fila->stock_movement_id)) {
                $afuera[$clave] = (isset($afuera[$clave]) ? $afuera[$clave] : 0.0) + (float) $fila->amount;
            }
        }

        // Agrupa el pedido preservando el orden de aparicion.
        $grupos = [];
        $article_ids = [];

        foreach ($filas as $fila) {

            $clave = self::key($fila->article_id, $fila->article_variant_id);

            if (!isset($grupos[$fila->sale_id][$clave])) {
                $grupos[$fila->sale_id][$clave] = [
                    'article_id'         => (int) $fila->article_id,
                    'article_variant_id' => (int) $fila->article_variant_id > 0 ? (int) $fila->article_variant_id : null,
                    'ordered'            => 0.0,
                    'importe'            => 0.0,
                ];
            }

            $grupos[$fila->sale_id][$clave]['ordered'] += (float) $fila->amount;
            $grupos[$fila->sale_id][$clave]['importe'] += (float) $fila->amount * (float) $fila->price;
            $article_ids[(int) $fila->article_id] = true;
        }

        // Nombre y si usa lotes, una sola lectura (con los articulos borrados incluidos).
        $articulos = [];

        if (!empty($article_ids)) {
            foreach (Article::withTrashed()->whereIn('id', array_keys($article_ids))->get(['id', 'name', 'usa_lotes']) as $articulo) {
                $articulos[(int) $articulo->id] = $articulo;
            }
        }

        $resultado = [];

        foreach ($grupos as $sale_id => $renglones) {

            $lista = [];

            foreach ($renglones as $clave => $renglon) {

                $articulo = isset($articulos[$renglon['article_id']]) ? $articulos[$renglon['article_id']] : null;
                $remitido_aca = isset($entregado[$sale_id.'#'.$clave]) ? round($entregado[$sale_id.'#'.$clave], 2) : 0.0;
                $pedido = round($renglon['ordered'], 2);
                $acreditado_aca = isset($acreditado[$sale_id.'#'.$clave]) ? max(round($acreditado[$sale_id.'#'.$clave], 2), 0.0) : 0.0;

                $lista[] = [
                    'article_id'         => $renglon['article_id'],
                    'article_name'       => is_null($articulo) ? null : $articulo->name,
                    'article_variant_id' => $renglon['article_variant_id'],
                    'ordered'            => $pedido,
                    'delivered'          => $remitido_aca,
                    'credited'           => $acreditado_aca,
                    // Pendiente = pedido - acreditado por NC - lo que sigue afuera (minimo 0). Afuera = -suma de los
                    // movimientos de la venta + los renglones vigentes que no generaron movimiento (sin stock).
                    'pending'            => max(round($pedido - $acreditado_aca - (isset($afuera[$sale_id.'#'.$clave]) ? max(round($afuera[$sale_id.'#'.$clave], 2), 0.0) : 0.0), 2), 0.0),
                    'usa_lotes'          => !is_null($articulo) && (int) $articulo->usa_lotes === 1,
                    // Precio unitario ponderado por cantidad (varias filas con distinto precio).
                    'price'              => $renglon['ordered'] > 0 ? round($renglon['importe'] / $renglon['ordered'], 2) : 0.0,
                ];
            }

            $resultado[$sale_id] = $lista;
        }

        return $resultado;
    }

    /**
     * Ventas por remitos del dueño que todavia tienen algo por remitir.
     *
     * @param int $owner_id
     * @return array  Lista de ['sale_id', 'num', 'client_id', 'client_name', 'created_at',
     *                'ordered_amount', 'pending_amount', 'items' => [articulos con pendiente]].
     */
    public static function ventas_pendientes($owner_id)
    {
        $ventas = Sale::where('user_id', $owner_id)
            ->where('uses_delivery_notes', 1)
            ->with('client:id,name')
            ->orderBy('id', 'DESC')
            ->get(['id', 'num', 'client_id', 'created_at']);

        if ($ventas->isEmpty()) {
            return [];
        }

        $calculado = self::calcular($ventas->pluck('id')->all());

        $resultado = [];

        foreach ($ventas as $venta) {

            $renglones = isset($calculado[$venta->id]) ? $calculado[$venta->id] : [];

            $pendientes = [];
            $total_pedido = 0.0;
            $total_pendiente = 0.0;

            foreach ($renglones as $renglon) {

                $total_pedido += $renglon['ordered'];

                if ($renglon['pending'] > 0) {
                    $total_pendiente += $renglon['pending'];
                    $pendientes[] = [
                        'article_id'         => $renglon['article_id'],
                        'article_name'       => $renglon['article_name'],
                        'article_variant_id' => $renglon['article_variant_id'],
                        'pending'            => $renglon['pending'],
                    ];
                }
            }

            if ($total_pendiente <= 0) {
                continue;
            }

            $resultado[] = [
                'sale_id'        => (int) $venta->id,
                'num'            => $venta->num,
                'client_id'      => $venta->client_id,
                'client_name'    => is_null($venta->client) ? null : $venta->client->name,
                'created_at'     => $venta->created_at,
                'ordered_amount' => round($total_pedido, 2),
                'pending_amount' => round($total_pendiente, 2),
                'items'          => $pendientes,
            ];
        }

        return $resultado;
    }
}
