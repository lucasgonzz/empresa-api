<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use Illuminate\Support\Facades\DB;

/**
 * Dataset `cuentas_corrientes`: un movimiento de cuenta corriente por fila (de clientes y de proveedores).
 * Excluye los movimientos provisorios (todavia no son parte de la cuenta).
 */
class CurrentAccountsDataset extends BaseDataset
{
    public function slug()
    {
        return 'cuentas_corrientes';
    }

    public function name()
    {
        return 'Cuentas corrientes';
    }

    public function description()
    {
        return 'Una fila por movimiento de la cuenta corriente de un cliente o de un proveedor, con debe, haber y saldo. No incluye los movimientos provisorios.';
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
            $this->col('movimiento_id', 'entero', 'Identificador del movimiento.'),
            $this->col('fecha', 'fecha', 'Fecha y hora del movimiento.'),
            $this->col('tipo_cuenta', 'texto', 'cliente o proveedor.'),
            $this->col('cliente_id', 'entero', 'Identificador del cliente (si la cuenta es de un cliente).'),
            $this->col('proveedor_id', 'entero', 'Identificador del proveedor (si la cuenta es de un proveedor).'),
            $this->col('nombre', 'texto', 'Nombre del cliente o del proveedor.'),
            $this->col('detalle', 'texto', 'Detalle del movimiento.'),
            $this->col('debe', 'importe', 'Importe que aumenta la deuda.'),
            $this->col('haber', 'importe', 'Importe que la reduce (pagos, notas de crédito).'),
            $this->col('saldo', 'importe', 'Saldo de la cuenta después del movimiento.'),
            $this->col('estado', 'texto', 'Estado del movimiento (sin_pagar, pagandose, pagado...).'),
            $this->col('moneda_id', 'entero', 'Identificador de la moneda.'),
            $this->col('venta_id', 'entero', 'Identificador de la venta que lo originó, si la hay.'),
            $this->col('compra_id', 'entero', 'Identificador de la compra que lo originó, si la hay.'),
            $this->col('numero_recibo', 'texto', 'Número de recibo del pago.'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $owner_id = (int) $owner_id;

        $query = DB::table('current_acounts')
            ->leftJoin('clients', function ($join) {
                $join->on('clients.id', '=', 'current_acounts.client_id')->on('clients.user_id', '=', 'current_acounts.user_id');
            })
            ->leftJoin('providers', function ($join) {
                $join->on('providers.id', '=', 'current_acounts.provider_id')->on('providers.user_id', '=', 'current_acounts.user_id');
            })
            ->where('current_acounts.user_id', $owner_id)
            ->where(function ($provisorio) {
                $provisorio->whereNull('current_acounts.is_provisorio')->orWhere('current_acounts.is_provisorio', 0);
            })
            ->where('current_acounts.id', '>', (int) $cursor);

        $this->apply_dates($query, 'current_acounts.created_at', $filters);

        $registros = $query->orderBy('current_acounts.id')->limit($limit + 1)->get([
            'current_acounts.id as id', 'current_acounts.created_at as fecha', 'current_acounts.client_id as cliente_id',
            'current_acounts.provider_id as proveedor_id', 'clients.name as nombre_cliente', 'providers.name as nombre_proveedor',
            'current_acounts.detalle as detalle', 'current_acounts.debe as debe', 'current_acounts.haber as haber',
            'current_acounts.saldo as saldo', 'current_acounts.status as estado', 'current_acounts.moneda_id as moneda_id',
            'current_acounts.sale_id as venta_id', 'current_acounts.provider_order_id as compra_id',
            'current_acounts.num_receipt as numero_recibo',
        ])->all();

        list($incluidos, $siguiente) = $this->cut_by_id($registros, $limit);

        $filas = [];

        foreach ($incluidos as $r) {
            $tipo = !is_null($r->cliente_id) ? 'cliente' : (!is_null($r->proveedor_id) ? 'proveedor' : null);

            $filas[] = [
                'movimiento_id' => $r->id,
                'fecha'         => $r->fecha,
                'tipo_cuenta'   => $tipo,
                'cliente_id'    => $r->cliente_id,
                'proveedor_id'  => $r->proveedor_id,
                'nombre'        => $tipo === 'cliente' ? $r->nombre_cliente : $r->nombre_proveedor,
                'detalle'       => $r->detalle,
                'debe'          => $this->number($r->debe),
                'haber'         => $this->number($r->haber),
                'saldo'         => $this->number($r->saldo),
                'estado'        => $r->estado,
                'moneda_id'     => $r->moneda_id,
                'venta_id'      => $r->venta_id,
                'compra_id'     => $r->compra_id,
                'numero_recibo' => $r->numero_recibo,
            ];
        }

        return ['rows' => $filas, 'next' => $siguiente];
    }
}
