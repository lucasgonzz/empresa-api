<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use Illuminate\Support\Facades\DB;

/**
 * Dataset `compras_renglones`: un renglon por articulo de cada compra, con su lote y vencimiento si lo tiene.
 *
 * Se pagina por COMPRA completa; los renglones se traen con UNA consulta por `provider_order_id` (indexado).
 */
class PurchaseLinesDataset extends BaseDataset
{
    public function slug()
    {
        return 'compras_renglones';
    }

    public function name()
    {
        return 'Renglones de compras';
    }

    public function description()
    {
        return 'Una fila por artículo de cada compra: cantidades pedida, recibida y facturada, costo, descuento, IVA y lote con su vencimiento.';
    }

    public function date_column()
    {
        return 'fecha';
    }

    public function required_extension()
    {
        return null;
    }

    public function columns()
    {
        return [
            $this->col('renglon_id', 'entero', 'Identificador del renglón.'),
            $this->col('compra_id', 'entero', 'Identificador de la compra a la que pertenece.'),
            $this->col('fecha', 'fecha', 'Fecha y hora de la compra.'),
            $this->col('proveedor_id', 'entero', 'Identificador del proveedor de la compra.'),
            $this->col('articulo_id', 'entero', 'Identificador del artículo.'),
            $this->col('codigo', 'texto', 'Código de barras del artículo.'),
            $this->col('nombre', 'texto', 'Nombre del artículo.'),
            $this->col('cantidad', 'cantidad', 'Cantidad comprada.'),
            $this->col('cantidad_pedida', 'cantidad', 'Cantidad que se pidió al proveedor.'),
            $this->col('recibida', 'cantidad', 'Cantidad recibida.'),
            $this->col('costo_unitario', 'importe', 'Costo unitario de la compra.'),
            $this->col('descuento_porcentaje', 'importe', 'Descuento del renglón, en porcentaje.'),
            $this->col('iva_id', 'entero', 'Identificador de la alícuota de IVA.'),
            $this->col('lote', 'texto', 'Código del lote (vacío si el artículo no usa lotes).'),
            $this->col('lote_vencimiento', 'fecha', 'Fecha de vencimiento del lote.'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $owner_id = (int) $owner_id;

        $query = DB::table('provider_orders')
            ->where('provider_orders.user_id', $owner_id)
            ->where('provider_orders.id', '>', (int) $cursor);

        $this->apply_dates($query, 'provider_orders.created_at', $filters);

        $compras = $query->orderBy('provider_orders.id')->limit($limit + 1)->get([
            'provider_orders.id as id', 'provider_orders.created_at as fecha', 'provider_orders.provider_id as proveedor_id',
        ])->all();

        if (!count($compras)) {
            return ['rows' => [], 'next' => null];
        }

        $cabeceras = [];

        foreach ($compras as $compra) {
            $cabeceras[$compra->id] = $compra;
        }

        $renglones = DB::table('article_provider_order')
            ->leftJoin('articles', function ($join) use ($owner_id) {
                $join->on('articles.id', '=', 'article_provider_order.article_id')->where('articles.user_id', '=', $owner_id);
            })
            ->whereIn('article_provider_order.provider_order_id', array_keys($cabeceras))
            ->orderBy('article_provider_order.id')
            ->get([
                'article_provider_order.id as id', 'article_provider_order.provider_order_id as compra_id',
                'article_provider_order.article_id as articulo_id', 'articles.bar_code as codigo', 'articles.name as nombre',
                'article_provider_order.amount as cantidad', 'article_provider_order.amount_pedida as cantidad_pedida',
                'article_provider_order.received as recibida', 'article_provider_order.cost as costo_unitario',
                'article_provider_order.discount as descuento', 'article_provider_order.iva_id as iva_id',
                'article_provider_order.lot_code as lote', 'article_provider_order.lot_expiration_date as lote_vencimiento',
            ]);

        $filas_por_documento = [];

        foreach ($renglones as $r) {
            $filas_por_documento[$r->compra_id][] = [
                'renglon_id'           => $r->id,
                'compra_id'            => $r->compra_id,
                'fecha'                => $cabeceras[$r->compra_id]->fecha,
                'proveedor_id'         => $cabeceras[$r->compra_id]->proveedor_id,
                'articulo_id'          => $r->articulo_id,
                'codigo'               => $r->codigo,
                'nombre'               => $r->nombre,
                'cantidad'             => $r->cantidad,
                'cantidad_pedida'      => $r->cantidad_pedida,
                'recibida'             => $r->recibida,
                'costo_unitario'       => $r->costo_unitario,
                'descuento_porcentaje' => $this->number($r->descuento),
                'iva_id'               => $r->iva_id,
                'lote'                 => $r->lote,
                'lote_vencimiento'     => $r->lote_vencimiento,
            ];
        }

        return $this->cut_by_document($compras, $filas_por_documento, $limit);
    }
}
