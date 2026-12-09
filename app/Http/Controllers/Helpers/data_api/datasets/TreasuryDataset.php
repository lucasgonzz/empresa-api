<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use Illuminate\Support\Facades\DB;

/**
 * Dataset `tesoreria`: un movimiento de caja por fila. `movimiento_cajas` no guarda el dueño: se acota con las
 * cajas del dueño (`caja_id` IN sus cajas), por el indice de `caja_id`.
 */
class TreasuryDataset extends BaseDataset
{
    public function slug()
    {
        return 'tesoreria';
    }

    public function name()
    {
        return 'Tesorería';
    }

    public function description()
    {
        return 'Una fila por movimiento de caja: caja, concepto, ingreso, egreso y saldo, con la venta, el gasto o el movimiento de cuenta corriente que lo originó.';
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
            $this->col('movimiento_id', 'entero', 'Identificador del movimiento de caja.'),
            $this->col('fecha', 'fecha', 'Fecha y hora del movimiento.'),
            $this->col('caja_id', 'entero', 'Identificador de la caja.'),
            $this->col('caja', 'texto', 'Nombre de la caja.'),
            $this->col('moneda_id', 'entero', 'Identificador de la moneda de la caja.'),
            $this->col('concepto_id', 'entero', 'Identificador del concepto del movimiento.'),
            $this->col('concepto', 'texto', 'Nombre del concepto (Venta, Gasto, Retiro...).'),
            $this->col('ingreso', 'importe', 'Importe que entró a la caja.'),
            $this->col('egreso', 'importe', 'Importe que salió de la caja.'),
            $this->col('saldo', 'importe', 'Saldo de la caja después del movimiento.'),
            $this->col('venta_id', 'entero', 'Identificador de la venta que lo originó, si la hay.'),
            $this->col('gasto_id', 'entero', 'Identificador del gasto que lo originó, si lo hay.'),
            $this->col('movimiento_cc_id', 'entero', 'Identificador del movimiento de cuenta corriente que lo originó (un cobro, por ejemplo).'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $owner_id = (int) $owner_id;

        $cajas = [];

        foreach (DB::table('cajas')->where('user_id', $owner_id)->get(['id', 'name', 'moneda_id']) as $caja) {
            $cajas[$caja->id] = $caja;
        }

        if (!count($cajas)) {
            return ['rows' => [], 'next' => null];
        }

        $query = DB::table('movimiento_cajas')
            ->leftJoin('concepto_movimiento_cajas', function ($join) use ($owner_id) {
                // Los conceptos del sistema no tienen dueño; los propios, el del comercio.
                $join->on('concepto_movimiento_cajas.id', '=', 'movimiento_cajas.concepto_movimiento_caja_id')
                    ->where(function ($propio) use ($owner_id) {
                        $propio->whereNull('concepto_movimiento_cajas.user_id')->orWhere('concepto_movimiento_cajas.user_id', '=', $owner_id);
                    });
            })
            ->whereIn('movimiento_cajas.caja_id', array_keys($cajas))
            ->where('movimiento_cajas.id', '>', (int) $cursor);

        $this->apply_dates($query, 'movimiento_cajas.created_at', $filters);

        $registros = $query->orderBy('movimiento_cajas.id')->limit($limit + 1)->get([
            'movimiento_cajas.id as id', 'movimiento_cajas.created_at as fecha', 'movimiento_cajas.caja_id as caja_id',
            'movimiento_cajas.concepto_movimiento_caja_id as concepto_id', 'concepto_movimiento_cajas.name as concepto',
            'movimiento_cajas.ingreso as ingreso', 'movimiento_cajas.egreso as egreso', 'movimiento_cajas.saldo as saldo',
            'movimiento_cajas.sale_id as venta_id', 'movimiento_cajas.expense_id as gasto_id',
            'movimiento_cajas.current_acount_id as movimiento_cc_id',
        ])->all();

        list($incluidos, $siguiente) = $this->cut_by_id($registros, $limit);

        $filas = [];

        foreach ($incluidos as $r) {
            $caja = $cajas[$r->caja_id];

            $filas[] = [
                'movimiento_id'    => $r->id,
                'fecha'            => $r->fecha,
                'caja_id'          => $r->caja_id,
                'caja'             => $caja->name,
                'moneda_id'        => $caja->moneda_id,
                'concepto_id'      => $r->concepto_id,
                'concepto'         => $r->concepto,
                'ingreso'          => $this->number($r->ingreso),
                'egreso'           => $this->number($r->egreso),
                'saldo'            => $this->number($r->saldo),
                'venta_id'         => $r->venta_id,
                'gasto_id'         => $r->gasto_id,
                'movimiento_cc_id' => $r->movimiento_cc_id,
            ];
        }

        return ['rows' => $filas, 'next' => $siguiente];
    }
}
