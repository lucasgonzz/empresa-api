<?php

namespace App\Http\Controllers\Helpers\lotes;

use App\Http\Controllers\Helpers\UserHelper;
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
 *
 * Con la extension `formulas_produccion` (mision formulas-produccion-lotes, a2a) suma dos tipos:
 * `produccion` (el lote del producto: orden, fecha e insumos con su lote, hacia atras) y
 * `consumo_produccion` (el lote del insumo: orden, producto y lote del producto, hacia adelante).
 * Sin la extension no se ejecuta ninguna consulta de produccion.
 *
 * Con remitos (mision remitos-entregas, a3a) suma tres tipos: `remito` (la mercaderia salio con un remito de
 * una venta: trae `delivery_note_id`, `delivery_note_num`, el cliente y la venta), `remito_muestra` (salio
 * como muestra a un cliente o a un destinatario) y `anulacion_remito` (volvio por la anulacion de un
 * remito). La consulta extra solo corre si alguna fila del lote es de uno de esos conceptos.
 */
class TrazabilidadLoteHelper
{
    /** Concepto de stock de un remito => tipo de la fila de trazabilidad. */
    const TIPOS_DE_REMITO = [
        'Remito'              => 'remito',
        'Remito de muestra'   => 'remito_muestra',
        'Anulacion de remito' => 'anulacion_remito',
    ];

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

        // Produccion: solo se consulta si el dueño tiene la extension de formulas.
        $produccion = self::produccion_de($filas, $lote);

        // Remitos: solo se consulta si alguna fila viene de un remito (sin remitos no hay SQL nueva).
        $remitos = self::remitos_de($filas);

        foreach ($filas as $fila) {

            $item = self::armar_fila($fila, $cache);

            if (isset($produccion[$fila->stock_movement_id])) {
                $item = array_merge($item, $produccion[$fila->stock_movement_id]);
            }

            if (isset($remitos[$fila->stock_movement_id])) {
                $item = array_merge($item, $remitos[$fila->stock_movement_id]);
            }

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

        // Remitos (a3a): van ANTES de la rama de la venta porque sus movimientos tambien llevan `sale_id`.
        if (isset(self::TIPOS_DE_REMITO[$fila->concepto])) {
            return self::TIPOS_DE_REMITO[$fila->concepto];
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

    /**
     * Datos del remito de las filas de firma que vienen de un remito, por id de movimiento de stock.
     * Hace UNA consulta sobre los renglones de remito y solo si alguna fila es de un concepto de
     * remito: un lote que nunca salio con un remito no ejecuta ninguna consulta.
     *
     * @param \Illuminate\Support\Collection $filas  Filas de firma del lote (con stock_movement_id y concepto).
     * @return array  stock_movement_id => ['delivery_note_id', 'delivery_note_num' y, en una muestra, 'client_name'].
     */
    protected static function remitos_de($filas)
    {
        $ids = [];

        foreach ($filas as $fila) {
            if (!is_null($fila->stock_movement_id) && isset(self::TIPOS_DE_REMITO[$fila->concepto])) {
                $ids[] = (int) $fila->stock_movement_id;
            }
        }

        if (empty($ids)) {
            return [];
        }

        $renglones = DB::table('delivery_note_items as i')
            ->join('delivery_notes as n', 'n.id', '=', 'i.delivery_note_id')
            ->leftJoin('clients as c', 'c.id', '=', 'n.client_id')
            ->where(function ($donde) use ($ids) {
                $donde->whereIn('i.stock_movement_id', $ids)->orWhereIn('i.annul_stock_movement_id', $ids);
            })
            ->get(['i.stock_movement_id', 'i.annul_stock_movement_id', 'n.id as note_id', 'n.num', 'n.type', 'n.recipient_name', 'c.name as client_name']);

        $resultado = [];

        foreach ($renglones as $renglon) {

            $datos = ['delivery_note_id' => (int) $renglon->note_id, 'delivery_note_num' => (int) $renglon->num];

            // Una muestra no tiene venta: el cliente (o el destinatario) sale del propio remito.
            if ($renglon->type === 'sample') {
                $datos['client_name'] = !is_null($renglon->client_name) ? $renglon->client_name : $renglon->recipient_name;
            }

            foreach ([$renglon->stock_movement_id, $renglon->annul_stock_movement_id] as $movimiento_id) {
                if (!is_null($movimiento_id)) {
                    $resultado[(int) $movimiento_id] = $datos;
                }
            }
        }

        return $resultado;
    }

    /**
     * Datos de produccion de las filas de firma que vienen de una orden de produccion de un paso,
     * por id de movimiento de stock. Hace dos consultas (insumos de ordenes y ordenes que dieron
     * de alta producto) sobre los movimientos ya leidos, y solo si el dueño tiene la extension.
     *
     * @param \Illuminate\Support\Collection $filas  Filas de firma del lote (con stock_movement_id).
     * @param \App\Models\ArticleLot $lote  Lote consultado.
     * @return array  stock_movement_id => campos a sumar a la fila (`tipo` y datos de la orden).
     */
    protected static function produccion_de($filas, $lote)
    {
        if (!UserHelper::hasExtencion('formulas_produccion', \App\Models\User::find($lote->user_id))) {
            return [];
        }

        $ids = [];

        foreach ($filas as $fila) {
            if (!is_null($fila->stock_movement_id)) {
                $ids[] = (int) $fila->stock_movement_id;
            }
        }

        if (empty($ids)) {
            return [];
        }

        $resultado = [];

        // Salidas: el lote fue insumo de una orden -> "a donde fue".
        $consumos = DB::table('production_batch_inputs as pbi')
            ->join('production_batches as pb', 'pb.id', '=', 'pbi.production_batch_id')
            ->leftJoin('articles as producto', 'producto.id', '=', 'pb.article_id')
            ->leftJoin('article_lots as lote_producto', 'lote_producto.production_batch_id', '=', 'pb.id')
            ->whereIn('pbi.stock_movement_id', $ids)
            ->select('pbi.stock_movement_id', 'pb.id as production_batch_id', 'pb.run_number', 'pb.production_date',
                'pb.lot_code', 'producto.name as product_name', 'lote_producto.code as product_lot_code')
            ->get();

        foreach ($consumos as $consumo) {
            $resultado[$consumo->stock_movement_id] = [
                'tipo'                => 'consumo_produccion',
                'production_batch_id' => (int) $consumo->production_batch_id,
                'run_number'          => (int) $consumo->run_number,
                'production_date'     => $consumo->production_date,
                'product_name'        => $consumo->product_name,
                'product_lot_code'    => is_null($consumo->product_lot_code) ? $consumo->lot_code : $consumo->product_lot_code,
            ];
        }

        // Entradas: el lote es producto de una orden -> "de donde vino".
        $ordenes = DB::table('production_batches')
            ->whereIn('output_stock_movement_id', $ids)
            ->select('id', 'run_number', 'production_date', 'output_stock_movement_id')
            ->get();

        foreach ($ordenes as $orden) {
            $resultado[$orden->output_stock_movement_id] = [
                'tipo'                => 'produccion',
                'production_batch_id' => (int) $orden->id,
                'run_number'          => (int) $orden->run_number,
                'production_date'     => $orden->production_date,
                'inputs'              => self::insumos_de_orden($orden->id),
            ];
        }

        return $resultado;
    }

    /**
     * Insumos que consumio una orden, uno por lote de insumo: articulo, codigo y vencimiento del
     * lote (null si el insumo no usa lotes) y cantidad.
     *
     * @param int $orden_id
     * @return array  [['article_id', 'article_name', 'lot_code', 'expiration_date', 'amount']]
     */
    protected static function insumos_de_orden($orden_id)
    {
        $insumos = [];

        $filas = DB::table('production_batch_inputs as pbi')
            ->join('articles', 'articles.id', '=', 'pbi.article_id')
            ->leftJoin('stock_movement_lots as sml', function ($join) {
                $join->on('sml.stock_movement_id', '=', 'pbi.stock_movement_id')->where('sml.amount', '<', 0);
            })
            ->leftJoin('article_lots as lote', 'lote.id', '=', 'sml.article_lot_id')
            ->where('pbi.production_batch_id', $orden_id)
            ->orderBy('pbi.id')
            ->orderBy('sml.id')
            ->select('pbi.article_id', 'articles.name as article_name', 'pbi.amount as input_amount',
                'lote.code as lot_code', 'lote.expiration_date', 'sml.amount as lot_amount')
            ->get();

        foreach ($filas as $fila) {
            $insumos[] = [
                'article_id'      => (int) $fila->article_id,
                'article_name'    => $fila->article_name,
                'lot_code'        => $fila->lot_code,
                'expiration_date' => $fila->expiration_date,
                'amount'          => is_null($fila->lot_amount) ? (float) $fila->input_amount : abs((float) $fila->lot_amount),
            ];
        }

        return $insumos;
    }
}
