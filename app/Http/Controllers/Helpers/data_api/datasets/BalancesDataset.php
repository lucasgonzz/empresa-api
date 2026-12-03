<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use Illuminate\Support\Facades\DB;

/**
 * Dataset `saldos`: el saldo de cada cliente y de cada proveedor por moneda. Sin fecha (foto de hoy).
 */
class BalancesDataset extends BaseDataset
{
    public function slug()
    {
        return 'saldos';
    }

    public function name()
    {
        return 'Saldos';
    }

    public function description()
    {
        return 'Una fila por cuenta (cliente o proveedor) y moneda con el saldo actual. Es una foto de hoy, sin fecha.';
    }

    public function date_column()
    {
        return null;
    }

    public function required_extension()
    {
        return null;
    }

    public function columns()
    {
        return [
            $this->col('cuenta_id', 'entero', 'Identificador de la cuenta.'),
            $this->col('tipo', 'texto', 'cliente o proveedor.'),
            $this->col('entidad_id', 'entero', 'Identificador del cliente o del proveedor.'),
            $this->col('nombre', 'texto', 'Nombre del cliente o del proveedor.'),
            $this->col('moneda_id', 'entero', 'Identificador de la moneda del saldo.'),
            $this->col('saldo', 'importe', 'Saldo actual. Positivo si te deben y negativo si debés.'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $owner_id = (int) $owner_id;

        $registros = DB::table('credit_accounts')
            ->leftJoin('clients', function ($join) use ($owner_id) {
                $join->on('clients.id', '=', 'credit_accounts.model_id')
                    ->where('credit_accounts.model_name', '=', 'client')
                    ->where('clients.user_id', '=', $owner_id);
            })
            ->leftJoin('providers', function ($join) use ($owner_id) {
                $join->on('providers.id', '=', 'credit_accounts.model_id')
                    ->where('credit_accounts.model_name', '=', 'provider')
                    ->where('providers.user_id', '=', $owner_id);
            })
            ->where('credit_accounts.user_id', $owner_id)
            ->whereIn('credit_accounts.model_name', ['client', 'provider'])
            ->where('credit_accounts.id', '>', (int) $cursor)
            ->orderBy('credit_accounts.id')
            ->limit($limit + 1)
            ->get([
                'credit_accounts.id as id', 'credit_accounts.model_name as tipo', 'credit_accounts.model_id as entidad_id',
                'clients.name as nombre_cliente', 'providers.name as nombre_proveedor',
                'credit_accounts.moneda_id as moneda_id', 'credit_accounts.saldo as saldo',
            ])->all();

        list($incluidos, $siguiente) = $this->cut_by_id($registros, $limit);

        $filas = [];

        foreach ($incluidos as $r) {
            $es_cliente = $r->tipo === 'client';

            $filas[] = [
                'cuenta_id'  => $r->id,
                'tipo'       => $es_cliente ? 'cliente' : 'proveedor',
                'entidad_id' => $r->entidad_id,
                'nombre'     => $es_cliente ? $r->nombre_cliente : $r->nombre_proveedor,
                'moneda_id'  => $r->moneda_id,
                'saldo'      => $this->number($r->saldo),
            ];
        }

        return ['rows' => $filas, 'next' => $siguiente];
    }
}
