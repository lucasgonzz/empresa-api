<?php

namespace App\Http\Controllers\Helpers\import_dispatches;

use App\Http\Controllers\Helpers\article\precios\RecalculoDePreciosEnLote;
use App\Http\Controllers\Helpers\InventoryLinkageHelper;
use App\Http\Controllers\Helpers\providerOrder\NewProviderOrderHelper;
use App\Http\Controllers\Helpers\ProviderOrderHelper;
use App\Models\Article;
use App\Models\ArticleSurchage;
use App\Models\ImportDispatch;
use App\Models\ImportDispatchItem;
use App\Models\ImportDispatchSettlement;
use App\Models\ProviderOrder;
use App\Models\User;
use App\Services\HistorialPreciosService;
use Illuminate\Support\Facades\DB;

/**
 * Liquidacion de un despacho de importacion y su deshacer (mision importaciones-despachos, d3).
 *
 * Liquidar es "nacionalizar" la mercaderia: calcula el reparto, graba el costo puesto de cada renglon, actualiza el
 * costo de los articulos con la regla de compras (ultimo costo = FOB unitario en pesos, mas el gasto prorrateado como
 * recargos por tipo), hace entrar el stock (y el lote) con el costo puesto por el MISMO camino que una compra
 * (`NewProviderOrderHelper::save_stock_movement`, concepto "Compra a proveedor") y deja la fila de liquidacion, que es
 * la fuente del asiento. Todo en una transaccion con el despacho bloqueado. Deshacer devuelve el stock con el camino de
 * borrar una compra; el costo del articulo NO vuelve atras (misma regla que borrar una compra hoy).
 */
class ImportDispatchSettlementHelper
{
    /** Tipo de recargo del articulo (`article_surchages.tipo`) de cada tipo de gasto del despacho. */
    const SURCHARGE_TYPE = [
        'freight'        => 'transporte',
        'insurance'      => 'seguro',
        'duties'         => 'arancel_importacion',
        'statistics_fee' => 'arancel_importacion',
        'customs_broker' => 'arancel_importacion',
        'other'          => 'arancel_importacion',
    ];

    /**
     * Liquida un despacho.
     *
     * @param int $owner_id
     * @param int $id
     * @param string|null $settled_at  'Y-m-d' de la liquidacion; null = hoy.
     * @return \App\Models\ImportDispatch
     *
     * @throws \DomainException  404 si es ajeno; 422 si ya esta liquidado, falta un lote o falta un peso.
     */
    public static function settle($owner_id, $id, $settled_at = null)
    {
        // Existencia y tenencia antes de abrir la transaccion (404 unico).
        ImportDispatchHelper::own_dispatch($owner_id, $id);

        $settled_at = empty($settled_at) ? date('Y-m-d') : substr((string) $settled_at, 0, 10);

        $settlement_id = null;

        $dispatch = DB::transaction(function () use ($owner_id, $id, $settled_at, &$settlement_id) {

            // Candado del despacho: el doble clic espera y ve el estado ya liquidado.
            $dispatch = ImportDispatch::where('id', $id)->where('user_id', $owner_id)->lockForUpdate()->first();

            if ($dispatch->status === ImportDispatchHelper::STATUS_SETTLED) {
                throw new \DomainException('El despacho ya está liquidado.');
            }

            $items = ImportDispatchItem::where('import_dispatch_id', $dispatch->id)->where('user_id', $owner_id)->orderBy('id')->get();

            // Un articulo que maneja lotes necesita el codigo de lote del renglon.
            foreach ($items as $item) {

                $article = Article::where('id', $item->article_id)->where('user_id', $owner_id)->first();

                if (!is_null($article) && $article->usa_lotes && trim((string) $item->lot_code) === '') {
                    throw new \DomainException($article->name.' maneja lotes: cargá el lote del renglón.');
                }
            }

            $calculation = ImportDispatchHelper::calculate($owner_id, $dispatch);

            $order = ProviderOrder::where('id', $dispatch->provider_order_id)->where('user_id', $owner_id)->first();

            $owner = User::find($owner_id);

            // 1) Costo puesto de cada renglon.
            foreach ($items as $index => $item) {

                $item->allocated_cost = $calculation['rows'][$index]['allocated_cost'];
                $item->unit_cost = $calculation['rows'][$index]['unit_cost'];
                $item->save();
            }

            // 2) Costo y recargos de los articulos (regla de compras), DENTRO del scope del historial de precios: el scope
            // captura el costo de antes, asi al cerrarse detecta el cambio y recalcula los productos cuya formula sigue al
            // insumo (cost_follows_formula, a2b). Con el costo escrito antes de abrir el scope ese cambio no se veia.
            $cost_ids = [];

            foreach ($items as $item) {

                if ((int) $item->update_cost) {
                    $cost_ids[] = (int) $item->article_id;
                }
            }

            HistorialPreciosService::ejecutar($cost_ids, null, 'importacion_despacho', function () use ($owner_id, $dispatch, $items, $calculation, $order, $owner) {

                $price_ids = self::update_costs($owner_id, $dispatch, $items, $calculation, $order);

                // Los precios de venta se recalculan una sola vez, con el motor en lote.
                if (count($price_ids) > 0) {
                    RecalculoDePreciosEnLote::recalcular($price_ids, $owner);
                }
            });

            // 3) Stock (y lote) con el costo puesto, por el camino de la compra.
            self::enter_stock($owner_id, $order, $items);

            DB::table('provider_orders')->where('id', $order->id)->update(['update_stock' => 1, 'updated_at' => date('Y-m-d H:i:s')]);

            // 4) Estado y fila de liquidacion.
            $total_cost = 0.0;

            foreach ($calculation['rows'] as $row) {
                $total_cost += $row['total_cost'];
            }

            $settlement = ImportDispatchSettlement::create([
                'user_id'            => $owner_id,
                'import_dispatch_id' => $dispatch->id,
                'settled_at'         => $settled_at,
                'total_cost'         => round($total_cost, 2),
            ]);

            $settlement_id = $settlement->id;

            $dispatch->status = ImportDispatchHelper::STATUS_SETTLED;
            $dispatch->save();

            return $dispatch;
        });

        ImportDispatchHelper::notify($owner_id, 'import_dispatch_settlements', $settlement_id, 'created');

        return $dispatch->fresh();
    }

    /**
     * Deshace la liquidacion: devuelve el stock (y los lotes) de la compra, borra la fila de liquidacion y deja el
     * despacho en transito. El costo de los articulos no vuelve atras.
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\ImportDispatch
     *
     * @throws \DomainException  404 si es ajeno; 422 si no esta liquidado.
     */
    public static function undo($owner_id, $id)
    {
        ImportDispatchHelper::own_dispatch($owner_id, $id);

        $settlement_ids = [];

        $dispatch = DB::transaction(function () use ($owner_id, $id, &$settlement_ids) {

            $dispatch = ImportDispatch::where('id', $id)->where('user_id', $owner_id)->lockForUpdate()->first();

            if ($dispatch->status !== ImportDispatchHelper::STATUS_SETTLED) {
                throw new \DomainException('El despacho no está liquidado.');
            }

            $order = ProviderOrder::where('id', $dispatch->provider_order_id)->where('user_id', $owner_id)->first();

            // Mismo camino que borrar una compra: solo devuelve stock si la compra lo movio (`update_stock`).
            ProviderOrderHelper::resetArticlesStock($order);

            DB::table('provider_orders')->where('id', $order->id)->update(['update_stock' => 0, 'updated_at' => date('Y-m-d H:i:s')]);

            $settlement_ids = ImportDispatchSettlement::where('import_dispatch_id', $dispatch->id)->where('user_id', $owner_id)->pluck('id')->all();

            ImportDispatchSettlement::where('import_dispatch_id', $dispatch->id)->where('user_id', $owner_id)->delete();

            ImportDispatchItem::where('import_dispatch_id', $dispatch->id)->where('user_id', $owner_id)->update(['allocated_cost' => null, 'unit_cost' => null]);

            $dispatch->status = ImportDispatchHelper::STATUS_IN_TRANSIT;
            $dispatch->save();

            return $dispatch;
        });

        // El asiento de la liquidacion que ya no existe se contraasienta.
        foreach ($settlement_ids as $settlement_id) {
            ImportDispatchHelper::notify($owner_id, 'import_dispatch_settlements', $settlement_id, 'deleted');
        }

        return $dispatch->fresh();
    }

    /**
     * Actualiza el costo y los recargos de los articulos de los renglones con "actualizar costo".
     *
     * Costo = FOB unitario en pesos (ultimo costo, como una compra), `cost_in_dollars = 0`. Recargos: el gasto asignado
     * a cada renglon, por tipo y por unidad, pisando el recargo anterior del mismo tipo (como los costos extra de una
     * compra). Respeta el costo que manda una vinculacion de inventario.
     *
     * @param int $owner_id
     * @param \App\Models\ImportDispatch $dispatch
     * @param \Illuminate\Support\Collection $items
     * @param array $calculation  Resultado de `ImportDispatchHelper::calculate`.
     * @param \App\Models\ProviderOrder $order
     * @return array  Ids de los articulos cuyo precio hay que recalcular.
     */
    protected static function update_costs($owner_id, ImportDispatch $dispatch, $items, array $calculation, ProviderOrder $order)
    {
        $rate = $dispatch->moneda_id == 2 ? (float) $dispatch->exchange_rate : 1.0;

        $price_ids = [];

        foreach ($items as $index => $item) {

            if (!(int) $item->update_cost) {
                continue;
            }

            $article = Article::where('id', $item->article_id)->where('user_id', $owner_id)->first();

            // El costo de una copia vinculada lo manda la vinculacion, no una compra.
            if (is_null($article) || InventoryLinkageHelper::el_costo_lo_manda_la_vinculacion($article, $order)) {
                continue;
            }

            $article->cost = round((float) $item->fob_unit * $rate, 4);
            $article->cost_in_dollars = 0;
            $article->save();

            // Recargos por tipo de recargo (varios tipos de gasto comparten el de arancel).
            $by_surcharge = [];

            foreach ($calculation['rows'][$index]['allocated_by_type'] as $cost_type => $amount) {

                $surcharge_type = isset(self::SURCHARGE_TYPE[$cost_type]) ? self::SURCHARGE_TYPE[$cost_type] : 'arancel_importacion';

                $by_surcharge[$surcharge_type] = (isset($by_surcharge[$surcharge_type]) ? $by_surcharge[$surcharge_type] : 0) + $amount;
            }

            foreach ($by_surcharge as $surcharge_type => $amount) {

                if ($amount <= 0 || (float) $item->amount <= 0) {
                    continue;
                }

                $surcharge = ArticleSurchage::where('article_id', $article->id)->where('tipo', $surcharge_type)->first();

                if (is_null($surcharge)) {
                    $surcharge = new ArticleSurchage();
                    $surcharge->article_id = $article->id;
                    $surcharge->tipo = $surcharge_type;
                    $surcharge->luego_del_precio_final = 0;
                }

                // Recargo por monto fijo unitario, no por porcentaje.
                $surcharge->amount = round($amount / (float) $item->amount, 4);
                $surcharge->percentage = null;
                $surcharge->save();
            }

            $price_ids[] = (int) $article->id;
        }

        return $price_ids;
    }

    /**
     * Hace entrar el stock de cada renglon con el costo puesto, por el mismo camino de una compra a proveedor
     * (movimiento "Compra a proveedor" con la compra del despacho y, si el renglon trae lote, el lote con su costo).
     *
     * @param int $owner_id
     * @param \App\Models\ProviderOrder $order
     * @param \Illuminate\Support\Collection $items
     * @return void
     */
    protected static function enter_stock($owner_id, ProviderOrder $order, $items)
    {
        // `ya_se_actualizo_stock = false`: es una entrada nueva, no una edicion con delta.
        $helper = new NewProviderOrderHelper($order, [], false);

        foreach ($items as $item) {

            $article = Article::where('id', $item->article_id)->where('user_id', $owner_id)->first();

            if (is_null($article)) {
                continue;
            }

            $helper->save_stock_movement($article, [
                'id'    => $article->id,
                'pivot' => [
                    'amount'              => (float) $item->amount,
                    'received'            => (float) $item->amount,
                    'cost'                => (float) $item->unit_cost,
                    'discount'            => 0,
                    'lot_code'            => $item->lot_code,
                    'lot_expiration_date' => $item->lot_expiration_date,
                ],
            ]);
        }
    }
}
