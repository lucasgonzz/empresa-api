<?php

namespace App\Http\Controllers\Helpers\contabilidad\estados;

use Illuminate\Support\Facades\DB;

/**
 * Consulta unica sobre los renglones del mayor (mision contabilidad-libros-cierre, b2).
 *
 * Todo numero contable nuevo (libros de IVA, posicion de IVA, estado de resultados, balance, revaluacion y
 * cierre de ejercicio) se calcula con ESTA consulta, para que las exclusiones sean las mismas en todas partes
 * y las cifras cuadren entre si. Suma TODOS los renglones (asientos vigentes, anulados y contraasientos: se
 * netean solos), igual que el diario, el mayor y las sumas y saldos de b1.
 *
 * Exclusiones canonicas:
 *  - `NEUTRAL_TYPES`: el asiento de cierre y el de apertura se espejan y se anulan entre si; se EXCLUYEN de
 *    balance, estado de resultados, posicion de IVA, cuadre de libros, revaluacion y del ajuste de cambio de
 *    b1. El diario y el mayor si los muestran.
 *  - `RESULT_CLOSING_TYPE`: la refundicion de resultados se excluye SOLO del estado de resultados (en el
 *    balance si cuenta: es lo que lleva el resultado a "Resultado del ejercicio").
 */
class LedgerBalanceQuery
{
    /**
     * Tipos de asiento que se espejan y no cambian ningun saldo real (cierre y apertura de ejercicio).
     *
     * @var array
     */
    const NEUTRAL_TYPES = ['fiscal_year_closing', 'fiscal_year_opening'];

    /**
     * Tipo de asiento de la refundicion de ingresos y egresos contra "Resultado del ejercicio".
     *
     * @var string
     */
    const RESULT_CLOSING_TYPE = 'fiscal_year_result';

    /**
     * Consulta base sobre los renglones del dueño: `journal_entry_lines as l` unido a `journal_entries as e`.
     *
     * @param int $owner_id
     * @param array $excluded_types  Tipos de asiento (`source_type`) que no cuentan. Por defecto, los neutros.
     * @return \Illuminate\Database\Query\Builder
     */
    public static function lines($owner_id, array $excluded_types = self::NEUTRAL_TYPES)
    {
        $query = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $owner_id);

        return self::without_types($query, $excluded_types);
    }

    /**
     * Saca de una consulta (con el alias `e` de los asientos) los asientos de ciertos tipos. Los asientos sin
     * `source_type` (manuales) siempre cuentan: un NOT IN a secas los dejaria afuera por el NULL.
     *
     * @param \Illuminate\Database\Query\Builder $query
     * @param array $excluded_types
     * @return \Illuminate\Database\Query\Builder
     */
    public static function without_types($query, array $excluded_types)
    {
        if (count($excluded_types) === 0) {
            return $query;
        }

        return $query->where(function ($sub) use ($excluded_types) {
            $sub->whereNull('e.source_type')->orWhereNotIn('e.source_type', $excluded_types);
        });
    }

    /**
     * Saca de una consulta de sumas y saldos (alias `e` de los asientos) el asiento de cierre y el de apertura de
     * ejercicio para que un rango que cruza el cierre no duplique los saldos patrimoniales: el de cierre se saca
     * siempre y el de apertura solo si el rango incluye el dia anterior a su fecha (es decir, el cierre al que
     * espeja). Un rango que EMPIEZA en la apertura la conserva y la muestra como saldo inicial.
     *
     * @param \Illuminate\Database\Query\Builder $query
     * @param string $from  Primer dia del rango ('Y-m-d').
     * @return \Illuminate\Database\Query\Builder
     */
    public static function without_mirror_entries($query, $from)
    {
        return $query
            ->where(function ($sub) {
                $sub->whereNull('e.source_type')->orWhere('e.source_type', '<>', 'fiscal_year_closing');
            })
            ->where(function ($sub) use ($from) {
                $sub->whereNull('e.source_type')->orWhere('e.source_type', '<>', 'fiscal_year_opening')->orWhere('e.date', '<=', $from);
            });
    }

    /**
     * Debe y haber acumulados por cuenta en un rango de fechas de asiento.
     *
     * @param int $owner_id
     * @param string|null $from  'Y-m-d' (null = desde siempre).
     * @param string|null $to  'Y-m-d' (null = hasta siempre).
     * @param array $excluded_types
     * @param int|null $cost_center_id  Centro de costo (mision centros-de-costo): id = solo ese centro, 0 = solo los
     *                                  renglones sin centro, null = todos (el SQL de siempre).
     * @param int|null $business_unit_id  Unidad de negocio (mision cuentas-por-unidad): id = solo los asientos de esa unidad,
     *                                    0 = solo los sin unidad, null = todos (el SQL de siempre).
     * @return array  id de cuenta => ['debit' => float, 'credit' => float].
     */
    public static function balances_by_account($owner_id, $from, $to, array $excluded_types = self::NEUTRAL_TYPES, $cost_center_id = null, $business_unit_id = null)
    {
        $query = self::lines($owner_id, $excluded_types);

        if (!is_null($business_unit_id)) {
            if ((int) $business_unit_id === 0) {
                $query->whereNull('e.business_unit_id');
            } else {
                $query->where('e.business_unit_id', (int) $business_unit_id);
            }
        }

        if (!is_null($cost_center_id)) {
            if ((int) $cost_center_id === 0) {
                $query->whereNull('l.cost_center_id');
            } else {
                $query->where('l.cost_center_id', (int) $cost_center_id);
            }
        }

        if (!is_null($from)) {
            $query->where('e.date', '>=', $from);
        }

        if (!is_null($to)) {
            $query->where('e.date', '<=', $to);
        }

        $rows = $query->groupBy('l.accounting_account_id')
            ->selectRaw('l.accounting_account_id as account_id, SUM(l.debit) as debit, SUM(l.credit) as credit')
            ->get();

        $balances = [];

        foreach ($rows as $row) {
            $balances[(int) $row->account_id] = ['debit' => round((float) $row->debit, 2), 'credit' => round((float) $row->credit, 2)];
        }

        return $balances;
    }

    /**
     * Debe menos haber de una cuenta en un rango (con las exclusiones canonicas).
     *
     * @param int $owner_id
     * @param int $account_id
     * @param string|null $from
     * @param string|null $to
     * @param array $excluded_types
     * @return float  Positivo = saldo deudor.
     */
    public static function net_of_account($owner_id, $account_id, $from, $to, array $excluded_types = self::NEUTRAL_TYPES)
    {
        $query = self::lines($owner_id, $excluded_types)->where('l.accounting_account_id', $account_id);

        if (!is_null($from)) {
            $query->where('e.date', '>=', $from);
        }

        if (!is_null($to)) {
            $query->where('e.date', '<=', $to);
        }

        $row = $query->selectRaw('COALESCE(SUM(l.debit), 0) as debit, COALESCE(SUM(l.credit), 0) as credit')->first();

        return round((float) $row->debit - (float) $row->credit, 2);
    }

    /**
     * Ids de las cuentas a las que van uno o varios roles (sin referencia). Un rol puede tener mas de una
     * cuenta si el dueño lo cambio: se devuelven todas las filas de rol.
     *
     * @param int $owner_id
     * @param string $role
     * @return array  Ids de cuenta.
     */
    public static function accounts_of_role($owner_id, $role)
    {
        return DB::table('accounting_account_roles')
            ->where('user_id', $owner_id)
            ->where('role', $role)
            ->whereNull('reference_type')
            ->pluck('accounting_account_id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();
    }
}
