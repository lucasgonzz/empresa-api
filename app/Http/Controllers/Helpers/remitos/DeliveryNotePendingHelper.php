<?php

namespace App\Http\Controllers\Helpers\remitos;

use App\Models\Article;
use App\Models\Sale;
use App\Models\Service;
use App\Models\User;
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
     * Si el comercio remite tambien los servicios de las ventas (opcion del dueño
     * `users.delivery_notes_include_services`, apagada por defecto; mision soporte-t251-m88).
     *
     * @param int $owner_id  Dueño del comercio.
     * @return bool
     */
    public static function remite_servicios($owner_id)
    {
        return (bool) User::where('id', $owner_id)->value('delivery_notes_include_services');
    }

    /**
     * Pedido, remitido, acreditado y pendiente de los SERVICIOS de varias ventas (mision soporte-t251-m88).
     *
     * Independiente de la opcion del dueño: la usan la emision, la guarda de edicion y las lecturas. No toca
     * `calcular()` ni `items_de_venta()` (Produccion y la factura de remitos indexan sólo por articulo).
     *  - pedido    = suma de `sale_service.amount` por (venta, servicio); el precio es el ponderado
     *                (suma de cantidad x precio / suma de cantidad), el ya guardado en la venta.
     *  - remitido  = suma de `delivery_note_items.amount` con ese `service_id` de remitos NO anulados de la venta.
     *  - acreditado = el mayor entre lo devuelto que guarda la venta (`sale_service.returned_amount`) y lo
     *                asentado por las notas de credito (`current_acount_service`): una misma NC puede escribir en
     *                los dos lados y el mayor evita contarla dos veces.
     *  - pendiente = max(pedido - acreditado - remitido, 0).
     * Son tres consultas agrupadas mas una de nombres. Sólo lee.
     *
     * @param array $sale_ids
     * @return array  sale_id => lista de ['service_id', 'service_name', 'ordered', 'delivered', 'credited',
     *                'pending', 'price'], en el orden de `sale_service.id`.
     */
    public static function calcular_servicios($sale_ids)
    {
        if (empty($sale_ids)) {
            return [];
        }

        // Pedido de cada (venta, servicio), en el orden en que se cargo.
        $filas = DB::table('sale_service')
            ->whereIn('sale_id', $sale_ids)
            ->orderBy('id')
            ->get(['sale_id', 'service_id', 'amount', 'price', 'returned_amount']);

        if ($filas->isEmpty()) {
            return [];
        }

        // Lo ya remitido (remitos vigentes) por (venta, servicio).
        $entregado = [];

        foreach (DB::table('delivery_note_items as i')
            ->join('delivery_notes as n', 'n.id', '=', 'i.delivery_note_id')
            ->whereIn('n.sale_id', $sale_ids)
            ->whereNull('n.annulled_at')
            ->whereNotNull('i.service_id')
            ->get(['n.sale_id', 'i.service_id', 'i.amount']) as $fila) {

            $clave = $fila->sale_id.'#'.(int) $fila->service_id;
            $entregado[$clave] = (isset($entregado[$clave]) ? $entregado[$clave] : 0.0) + (float) $fila->amount;
        }

        // Lo acreditado por notas de credito de la venta que llevan servicios.
        $por_nota = [];

        foreach (DB::table('current_acount_service as s')
            ->join('current_acounts as c', 'c.id', '=', 's.current_acount_id')
            ->whereIn('c.sale_id', $sale_ids)
            ->where('c.status', 'nota_credito')
            ->whereNotNull('c.haber')
            ->get(['c.sale_id', 's.service_id', 's.amount']) as $fila) {

            $clave = $fila->sale_id.'#'.(int) $fila->service_id;
            $por_nota[$clave] = (isset($por_nota[$clave]) ? $por_nota[$clave] : 0.0) + (float) $fila->amount;
        }

        // Agrupa el pedido por (venta, servicio) preservando el orden de aparicion.
        $grupos = [];
        $service_ids = [];

        foreach ($filas as $fila) {

            $service_id = (int) $fila->service_id;

            if (!isset($grupos[$fila->sale_id][$service_id])) {
                $grupos[$fila->sale_id][$service_id] = ['ordered' => 0.0, 'importe' => 0.0, 'devuelto' => 0.0];
            }

            $grupos[$fila->sale_id][$service_id]['ordered'] += (float) $fila->amount;
            $grupos[$fila->sale_id][$service_id]['importe'] += (float) $fila->amount * (float) $fila->price;
            $grupos[$fila->sale_id][$service_id]['devuelto'] += (float) $fila->returned_amount;
            $service_ids[$service_id] = true;
        }

        // Nombres, una sola lectura.
        $nombres = Service::whereIn('id', array_keys($service_ids))->pluck('name', 'id')->all();

        $resultado = [];

        foreach ($grupos as $sale_id => $servicios) {

            $lista = [];

            foreach ($servicios as $service_id => $servicio) {

                $clave = $sale_id.'#'.$service_id;
                $pedido = round($servicio['ordered'], 2);
                $remitido = isset($entregado[$clave]) ? round($entregado[$clave], 2) : 0.0;
                $acreditado = max(round($servicio['devuelto'], 2), isset($por_nota[$clave]) ? round($por_nota[$clave], 2) : 0.0);

                $lista[] = [
                    'service_id'   => $service_id,
                    'service_name' => isset($nombres[$service_id]) ? $nombres[$service_id] : null,
                    'ordered'      => $pedido,
                    'delivered'    => $remitido,
                    'credited'     => $acreditado,
                    'pending'      => max(round($pedido - $acreditado - $remitido, 2), 0.0),
                    // Precio unitario ponderado por cantidad: el que ya tiene la venta, nada nuevo.
                    'price'        => $servicio['ordered'] > 0 ? round($servicio['importe'] / $servicio['ordered'], 2) : 0.0,
                ];
            }

            $resultado[$sale_id] = $lista;
        }

        return $resultado;
    }

    /**
     * Servicios de una venta con su pedido, remitido, acreditado y pendiente.
     *
     * @param int $sale_id
     * @return array  Misma forma que cada lista de `calcular_servicios` (vacio si la venta no tiene servicios).
     */
    public static function servicios_de_venta($sale_id)
    {
        $por_venta = self::calcular_servicios([$sale_id]);

        return isset($por_venta[$sale_id]) ? $por_venta[$sale_id] : [];
    }

    /**
     * Ventas por remitos del dueño que todavia tienen algo por remitir.
     *
     * @param int $owner_id
     * @param bool $con_servicios  false (por defecto): sólo articulos, salida identica a la de siempre (Produccion
     *                             la llama asi). true: suma los servicios pendientes de cada venta (clave
     *                             `services`) y los cuenta en `ordered_amount` y `pending_amount`.
     * @return array  Lista de ['sale_id', 'num', 'client_id', 'client_name', 'created_at',
     *                'ordered_amount', 'pending_amount', 'items' => [articulos con pendiente]] y, con
     *                `$con_servicios`, 'services' => [['service_id', 'service_name', 'pending']].
     */
    public static function ventas_pendientes($owner_id, $con_servicios = false)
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

        // Servicios de las ventas (sólo si se piden: la salida por defecto no los consulta).
        $servicios_por_venta = $con_servicios ? self::calcular_servicios($ventas->pluck('id')->all()) : [];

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

            // Servicios pendientes de la venta: entran en los totales y se listan aparte.
            $servicios_pendientes = [];

            if ($con_servicios && isset($servicios_por_venta[$venta->id])) {

                foreach ($servicios_por_venta[$venta->id] as $servicio) {

                    $total_pedido += $servicio['ordered'];

                    if ($servicio['pending'] > 0) {
                        $total_pendiente += $servicio['pending'];
                        $servicios_pendientes[] = [
                            'service_id'   => $servicio['service_id'],
                            'service_name' => $servicio['service_name'],
                            'pending'      => $servicio['pending'],
                        ];
                    }
                }
            }

            if ($total_pendiente <= 0) {
                continue;
            }

            $fila_de_venta = [
                'sale_id'        => (int) $venta->id,
                'num'            => $venta->num,
                'client_id'      => $venta->client_id,
                'client_name'    => is_null($venta->client) ? null : $venta->client->name,
                'created_at'     => $venta->created_at,
                'ordered_amount' => round($total_pedido, 2),
                'pending_amount' => round($total_pendiente, 2),
                'items'          => $pendientes,
            ];

            if ($con_servicios) {
                $fila_de_venta['services'] = $servicios_pendientes;
            }

            $resultado[] = $fila_de_venta;
        }

        return $resultado;
    }
}
