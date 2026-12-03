<?php

namespace App\Http\Controllers\Helpers\lotes;

use App\Models\Address;
use App\Models\ProviderOrder;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * Trazabilidad de un lote en ambos sentidos (mision lotes-formulas-remitos, a1): de donde vino
 * (compras, activacion, conciliaciones, devoluciones) y a donde fue (ventas, transferencias,
 * bajas, ajustes), leida de la firma `stock_movement_lots`.
 *
 * Cada fila: `tipo`, `fecha`, `amount` con signo, deposito, concepto y observaciones. Las de compra
 * suman `provider_order_id`, `provider_name` y `numero`; las de venta, `sale_id`, `client_name` y
 * `numero`; las de transferencia, deposito de origen y de destino.
 */
class TrazabilidadLoteHelper
{
    /**
     * Arma la trazabilidad de un lote.
     *
     * @param \App\Models\ArticleLot $lote
     * @return array  ['de_donde_vino' => [...], 'a_donde_fue' => [...]]
     */
    public static function de_lote($lote)
    {
        $filas = DB::table('stock_movement_lots as sml')
            ->leftJoin('stock_movements as sm', 'sm.id', '=', 'sml.stock_movement_id')
            ->leftJoin('concepto_stock_movements as csm', 'csm.id', '=', 'sm.concepto_stock_movement_id')
            ->where('sml.article_lot_id', $lote->id)
            ->orderBy('sml.id')
            ->select(
                'sml.id as firma_id',
                'sml.amount',
                'sml.motivo',
                'sml.address_id',
                'sml.created_at',
                'sm.id as stock_movement_id',
                'sm.sale_id',
                'sm.provider_order_id',
                'sm.deposit_movement_id',
                'sm.from_address_id',
                'sm.to_address_id',
                'sm.observations',
                'csm.name as concepto'
            )
            ->get();

        // Nombres ya resueltos (cada deposito, compra y venta se lee una sola vez).
        $cache = ['address' => [], 'compra' => [], 'venta' => []];

        $de_donde_vino = [];
        $a_donde_fue = [];

        foreach ($filas as $fila) {

            $item = self::armar_fila($fila, $cache);

            if ((float) $fila->amount >= 0) {
                $de_donde_vino[] = $item;
            } else {
                $a_donde_fue[] = $item;
            }
        }

        return ['de_donde_vino' => $de_donde_vino, 'a_donde_fue' => $a_donde_fue];
    }

    /**
     * Convierte una fila de firma en la fila de la respuesta.
     *
     * @param object $fila
     * @param array $cache  Por referencia.
     * @return array
     */
    protected static function armar_fila($fila, &$cache)
    {
        $entra = (float) $fila->amount >= 0;

        $item = [
            'tipo'              => self::tipo_de($fila, $entra),
            'fecha'             => $fila->created_at,
            'created_at'        => $fila->created_at,
            'amount'            => (float) $fila->amount,
            'address_id'        => $fila->address_id,
            'address_name'      => self::nombre_de_deposito($fila->address_id, $cache),
            'stock_movement_id' => $fila->stock_movement_id,
            'concepto'          => $fila->concepto,
            'observations'      => $fila->observations,
        ];

        if ($fila->provider_order_id) {

            $compra = self::compra($fila->provider_order_id, $cache);

            $item['provider_order_id'] = (int) $fila->provider_order_id;
            $item['provider_name'] = is_null($compra) || is_null($compra->provider) ? null : $compra->provider->name;
            $item['numero'] = is_null($compra) ? null : $compra->num;
        }

        if ($fila->sale_id) {

            $venta = self::venta($fila->sale_id, $cache);

            $item['sale_id'] = (int) $fila->sale_id;
            $item['client_name'] = is_null($venta) || is_null($venta->client) ? null : $venta->client->name;
            $item['numero'] = is_null($venta) ? null : $venta->num;
        }

        if ($fila->deposit_movement_id || self::es_transferencia($fila->concepto)) {
            $item['from_address_name'] = self::nombre_de_deposito($fila->from_address_id, $cache);
            $item['to_address_name'] = self::nombre_de_deposito($fila->to_address_id, $cache);
        }

        return $item;
    }

    /**
     * Tipo de la fila: activacion, conciliacion, compra, venta, transferencia, baja o ajuste (y sus
     * reversas: anulacion_compra, devolucion_venta).
     *
     * @param object $fila
     * @param bool $entra  true si suma al lote.
     * @return string
     */
    protected static function tipo_de($fila, $entra)
    {
        if ($fila->motivo == 'activacion') {
            return 'activacion';
        }

        if ($fila->motivo == 'conciliacion') {
            return 'conciliacion';
        }

        if ($fila->concepto == BajaDeLoteHelper::CONCEPTO) {
            return 'baja';
        }

        if ($fila->sale_id) {
            return $entra ? 'devolucion_venta' : 'venta';
        }

        if ($fila->provider_order_id) {
            return $entra ? 'compra' : 'anulacion_compra';
        }

        if ($fila->deposit_movement_id || self::es_transferencia($fila->concepto)) {
            return 'transferencia';
        }

        return 'ajuste';
    }

    /**
     * Si el concepto es una transferencia entre depositos.
     *
     * @param string|null $concepto
     * @return bool
     */
    protected static function es_transferencia($concepto)
    {
        return in_array($concepto, LoteStockHelper::CONCEPTOS_TRANSFERENCIA);
    }

    /**
     * Nombre del deposito (con cache).
     *
     * @param int|null $address_id
     * @param array $cache
     * @return string|null
     */
    protected static function nombre_de_deposito($address_id, &$cache)
    {
        if (is_null($address_id)) {
            return null;
        }

        if (!array_key_exists($address_id, $cache['address'])) {
            $address = Address::find($address_id);
            $cache['address'][$address_id] = is_null($address) ? null : $address->street;
        }

        return $cache['address'][$address_id];
    }

    /**
     * Compra con su proveedor (con cache).
     *
     * @param int $id
     * @param array $cache
     * @return \App\Models\ProviderOrder|null
     */
    protected static function compra($id, &$cache)
    {
        if (!array_key_exists($id, $cache['compra'])) {
            $cache['compra'][$id] = ProviderOrder::with('provider')->find($id);
        }

        return $cache['compra'][$id];
    }

    /**
     * Venta con su cliente (con cache).
     *
     * @param int $id
     * @param array $cache
     * @return \App\Models\Sale|null
     */
    protected static function venta($id, &$cache)
    {
        if (!array_key_exists($id, $cache['venta'])) {
            $cache['venta'][$id] = Sale::withTrashed()->with('client')->find($id);
        }

        return $cache['venta'][$id];
    }
}
