<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use Illuminate\Support\Facades\DB;

/**
 * Dataset `ventas`: una fila por venta (cabecera), sin las borradas.
 *
 * El comprobante de ARCA sale del ULTIMO comprobante de la venta que no es nota de credito; el cliente solo si es
 * del mismo dueño. No expone observaciones ocultas, CAE ni el SOAP crudo.
 */
class SalesDataset extends BaseDataset
{
    public function slug()
    {
        return 'ventas';
    }

    public function name()
    {
        return 'Ventas';
    }

    public function description()
    {
        return 'Una fila por venta: fecha, cliente, totales, costo, ganancia y el último comprobante de ARCA. No incluye las ventas borradas.';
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
            $this->col('venta_id', 'entero', 'Identificador de la venta.'),
            $this->col('numero', 'entero', 'Número de la venta.'),
            $this->col('fecha', 'fecha', 'Fecha y hora en que se hizo la venta.'),
            $this->col('cliente_id', 'entero', 'Identificador del cliente (vacío si es consumidor final).'),
            $this->col('cliente', 'texto', 'Nombre del cliente.'),
            $this->col('cliente_cuit', 'texto', 'CUIT del cliente.'),
            $this->col('empleado_id', 'entero', 'Identificador del empleado que cargó la venta.'),
            $this->col('vendedor_id', 'entero', 'Identificador del vendedor.'),
            $this->col('moneda_id', 'entero', 'Identificador de la moneda de la venta.'),
            $this->col('cotizacion_dolar', 'cantidad', 'Cotización del dólar aplicada a la venta.'),
            $this->col('subtotal', 'importe', 'Subtotal de la venta antes de descuentos generales.'),
            $this->col('descuento_porcentaje', 'importe', 'Descuento general de la venta, en porcentaje.'),
            $this->col('total', 'importe', 'Total de la venta.'),
            $this->col('costo_total', 'importe', 'Costo total de los artículos vendidos.'),
            $this->col('ganancia', 'importe', 'Ganancia de la venta.'),
            $this->col('total_facturado', 'importe', 'Importe facturado con comprobante de ARCA.'),
            $this->col('terminada', 'booleano', '1 si la venta está terminada, 0 si sigue abierta.'),
            $this->col('comprobante_letra', 'texto', 'Letra del último comprobante de ARCA de la venta.'),
            $this->col('punto_venta', 'entero', 'Punto de venta del comprobante.'),
            $this->col('comprobante_numero', 'texto', 'Número del comprobante.'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $query = DB::table('sales')
            ->leftJoin('clients', function ($join) {
                // El cliente solo se muestra si es del mismo dueño que la venta.
                $join->on('clients.id', '=', 'sales.client_id')->on('clients.user_id', '=', 'sales.user_id');
            })
            ->where('sales.user_id', (int) $owner_id)
            ->whereNull('sales.deleted_at')
            ->where('sales.id', '>', (int) $cursor);

        $this->apply_dates($query, 'sales.created_at', $filters);

        $registros = $query->orderBy('sales.id')->limit($limit + 1)->get([
            'sales.id as id', 'sales.num as numero', 'sales.created_at as fecha', 'sales.client_id as cliente_id',
            'clients.name as cliente', 'clients.cuit as cliente_cuit', 'sales.employee_id as empleado_id',
            'sales.seller_id as vendedor_id', 'sales.moneda_id as moneda_id', 'sales.valor_dolar as cotizacion_dolar',
            'sales.sub_total as subtotal', 'sales.descuento as descuento_porcentaje', 'sales.total as total',
            'sales.total_cost as costo_total', 'sales.ganancia as ganancia', 'sales.total_facturado as total_facturado',
            'sales.terminada as terminada',
        ])->all();

        list($incluidos, $siguiente) = $this->cut_by_id($registros, $limit);

        $comprobantes = $this->latest_vouchers(array_map(function ($registro) {
            return $registro->id;
        }, $incluidos));

        $filas = [];

        foreach ($incluidos as $r) {
            $c = isset($comprobantes[$r->id]) ? $comprobantes[$r->id] : null;

            $filas[] = [
                'venta_id'             => $r->id,
                'numero'               => $r->numero,
                'fecha'                => $r->fecha,
                'cliente_id'           => $r->cliente_id,
                'cliente'              => $r->cliente,
                'cliente_cuit'         => $r->cliente_cuit,
                'empleado_id'          => $r->empleado_id,
                'vendedor_id'          => $r->vendedor_id,
                'moneda_id'            => $r->moneda_id,
                'cotizacion_dolar'     => $r->cotizacion_dolar,
                'subtotal'             => $r->subtotal,
                'descuento_porcentaje' => $r->descuento_porcentaje,
                'total'                => $r->total,
                'costo_total'          => $r->costo_total,
                'ganancia'             => $r->ganancia,
                'total_facturado'      => $r->total_facturado,
                'terminada'            => $r->terminada,
                'comprobante_letra'    => is_null($c) ? null : $c->cbte_letra,
                'punto_venta'          => is_null($c) ? null : $c->punto_venta,
                'comprobante_numero'   => is_null($c) ? null : $c->cbte_numero,
            ];
        }

        return ['rows' => $filas, 'next' => $siguiente];
    }

    /**
     * El ultimo comprobante (el de mayor id) que no es nota de credito de cada venta de la pagina.
     *
     * @param array $venta_ids
     * @return array  venta_id => comprobante (solo letra, punto de venta y numero).
     */
    protected function latest_vouchers(array $venta_ids)
    {
        if (!count($venta_ids)) {
            return [];
        }

        $comprobantes = [];

        $filas = DB::table('afip_tickets')
            ->whereIn('sale_id', $venta_ids)
            ->whereNull('nota_credito_id')
            ->orderBy('id')
            ->get(['id', 'sale_id', 'cbte_letra', 'punto_venta', 'cbte_numero']);

        // Ordenados por id ascendente: el ultimo que se asigna es el de mayor id.
        foreach ($filas as $fila) {
            $comprobantes[$fila->sale_id] = $fila;
        }

        return $comprobantes;
    }
}
