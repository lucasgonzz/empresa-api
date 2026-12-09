<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use Illuminate\Support\Facades\DB;

/**
 * Dataset `compras`: una fila por compra (pedido a proveedor).
 */
class PurchasesDataset extends BaseDataset
{
    public function slug()
    {
        return 'compras';
    }

    public function name()
    {
        return 'Compras';
    }

    public function description()
    {
        return 'Una fila por compra a proveedores: fecha, proveedor, estado, importes y datos del comprobante.';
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
            $this->col('compra_id', 'entero', 'Identificador de la compra.'),
            $this->col('numero', 'entero', 'Número de la compra.'),
            $this->col('fecha', 'fecha', 'Fecha y hora en que se cargó la compra.'),
            $this->col('proveedor_id', 'entero', 'Identificador del proveedor.'),
            $this->col('proveedor', 'texto', 'Nombre del proveedor.'),
            $this->col('estado_id', 'entero', 'Identificador del estado de la compra.'),
            $this->col('moneda_id', 'entero', 'Identificador de la moneda de la compra.'),
            $this->col('subtotal', 'importe', 'Subtotal de la compra.'),
            $this->col('total_iva', 'importe', 'IVA de la compra.'),
            $this->col('descuento', 'importe', 'Descuento total de la compra.'),
            $this->col('total', 'importe', 'Total de la compra.'),
            $this->col('comprobante_numero', 'texto', 'Número del comprobante del proveedor.'),
            $this->col('comprobante_fecha', 'fecha', 'Fecha de emisión del comprobante del proveedor.'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $query = DB::table('provider_orders')
            ->leftJoin('providers', function ($join) {
                // El proveedor solo se muestra si es del mismo dueño que la compra.
                $join->on('providers.id', '=', 'provider_orders.provider_id')->on('providers.user_id', '=', 'provider_orders.user_id');
            })
            ->where('provider_orders.user_id', (int) $owner_id)
            ->where('provider_orders.id', '>', (int) $cursor);

        $this->apply_dates($query, 'provider_orders.created_at', $filters);

        $registros = $query->orderBy('provider_orders.id')->limit($limit + 1)->get([
            'provider_orders.id as id', 'provider_orders.num as numero', 'provider_orders.created_at as fecha',
            'provider_orders.provider_id as proveedor_id', 'providers.name as proveedor',
            'provider_orders.provider_order_status_id as estado_id', 'provider_orders.moneda_id as moneda_id',
            'provider_orders.sub_total as subtotal', 'provider_orders.total_iva as total_iva',
            'provider_orders.total_descuento as descuento', 'provider_orders.total as total',
            'provider_orders.numero_comprobante as comprobante_numero',
            'provider_orders.fecha_emision_comprobante as comprobante_fecha',
        ])->all();

        list($incluidos, $siguiente) = $this->cut_by_id($registros, $limit);

        $filas = [];

        foreach ($incluidos as $r) {
            $filas[] = [
                'compra_id'          => $r->id,
                'numero'             => $r->numero,
                'fecha'              => $r->fecha,
                'proveedor_id'       => $r->proveedor_id,
                'proveedor'          => $r->proveedor,
                'estado_id'          => $r->estado_id,
                'moneda_id'          => $r->moneda_id,
                'subtotal'           => $r->subtotal,
                'total_iva'          => $r->total_iva,
                'descuento'          => $r->descuento,
                'total'              => $r->total,
                'comprobante_numero' => $r->comprobante_numero,
                'comprobante_fecha'  => $r->comprobante_fecha,
            ];
        }

        return ['rows' => $filas, 'next' => $siguiente];
    }
}
