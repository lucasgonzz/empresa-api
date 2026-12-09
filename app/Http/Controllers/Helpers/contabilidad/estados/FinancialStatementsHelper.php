<?php

namespace App\Http\Controllers\Helpers\contabilidad\estados;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingProcessor;
use App\Models\AccountingAccount;
use Carbon\Carbon;

/**
 * Estado de resultados y balance general (mision contabilidad-libros-cierre, b2). Se leen del mayor con la
 * consulta unica `LedgerBalanceQuery`: UNA SOLA FUENTE, asi las cifras cuadran con las sumas y saldos.
 *
 * Los saldos van con su signo NATURAL (los ingresos, el pasivo y el patrimonio, haber menos debe; los egresos y el
 * activo, debe menos haber) y cada rubro suma a sus hijos. Aparecen todas las cuentas con movimiento en el
 * periodo aunque su saldo sea cero (por ejemplo, "Resultado del ejercicio" despues de pasarlo a resultados no
 * asignados), con sus rubros padres.
 */
class FinancialStatementsHelper
{
    /**
     * Estado de resultados de un rango. El asiento de refundicion no cuenta (si no, un ejercicio cerrado
     * mostraria resultado cero).
     *
     * @param int $owner_id
     * @param string $from  'Y-m-d'
     * @param string $to  'Y-m-d'
     * @param bool $compare  Suma el mismo rango un año antes.
     * @param int|null $cost_center_id  Centro de costo (mision centros-de-costo): id = solo ese centro, 0 = sin centro,
     *                                  null = todo (la respuesta de siempre).
     * @param int|null $business_unit_id  Unidad de negocio (mision cuentas-por-unidad): id = solo esa unidad, 0 = sin unidad,
     *                                    null = todo (la respuesta de siempre).
     * @return array  desde, hasta, ingresos, egresos, resultado_bruto, resultado, comparativo.
     */
    public static function income_statement($owner_id, $from, $to, $compare = false, $cost_center_id = null, $business_unit_id = null)
    {
        AccountingProcessor::process_pending($owner_id);

        $body = self::income_body($owner_id, $from, $to, $cost_center_id, $business_unit_id);

        $body['comparativo'] = null;

        if ($compare) {

            $previous_from = Carbon::parse($from)->subYear()->format('Y-m-d');
            $previous_to = Carbon::parse($to)->subYear()->format('Y-m-d');

            $body['comparativo'] = self::income_body($owner_id, $previous_from, $previous_to, $cost_center_id, $business_unit_id);
        }

        return $body;
    }

    /**
     * Balance general a una fecha, acumulado desde el inicio. El resultado de los ejercicios que todavia no se
     * cerraron va como un renglon del patrimonio neto ("sin cerrar"); tras una refundicion vale cero.
     *
     * @param int $owner_id
     * @param string $date  'Y-m-d'
     * @param bool $compare  Suma el balance a la misma fecha un año antes.
     * @return array  fecha, activo, pasivo, patrimonio_neto, resultado_sin_cerrar, cuadra, diferencia, comparativo.
     */
    public static function balance_sheet($owner_id, $date, $compare = false)
    {
        AccountingProcessor::process_pending($owner_id);

        $body = self::balance_body($owner_id, $date);

        $body['comparativo'] = $compare ? self::balance_body($owner_id, Carbon::parse($date)->subYear()->format('Y-m-d')) : null;

        return $body;
    }

    /**
     * Cuerpo del estado de resultados de un rango.
     *
     * @param int $owner_id
     * @param string $from
     * @param string $to
     * @param int|null $cost_center_id  Filtro de centro de costo (null = todo).
     * @param int|null $business_unit_id  Filtro de unidad de negocio (null = todo).
     * @return array
     */
    protected static function income_body($owner_id, $from, $to, $cost_center_id = null, $business_unit_id = null)
    {
        $balances = LedgerBalanceQuery::balances_by_account(
            $owner_id,
            $from,
            $to,
            array_merge(LedgerBalanceQuery::NEUTRAL_TYPES, [LedgerBalanceQuery::RESULT_CLOSING_TYPE]),
            $cost_center_id,
            $business_unit_id
        );

        $accounts = AccountingAccount::where('user_id', $owner_id)->get()->keyBy('id');

        $income = self::section($accounts, $balances, ['income']);
        $expenses = self::section($accounts, $balances, ['expense']);

        // Resultado bruto: ventas menos costo de las mercaderias vendidas (las cuentas de esos dos roles).
        $sales = 0.0;
        $cost = 0.0;

        foreach (LedgerBalanceQuery::accounts_of_role($owner_id, 'sales') as $account_id) {
            $sales += self::natural_balance($accounts, $balances, $account_id);
        }

        foreach (LedgerBalanceQuery::accounts_of_role($owner_id, 'cogs') as $account_id) {
            $cost += self::natural_balance($accounts, $balances, $account_id);
        }

        return [
            'desde'           => $from,
            'hasta'           => $to,
            'ingresos'        => $income,
            'egresos'         => $expenses,
            'resultado_bruto' => round($sales - $cost, 2),
            'resultado'       => round($income['total'] - $expenses['total'], 2),
        ];
    }

    /**
     * Cuerpo del balance a una fecha.
     *
     * @param int $owner_id
     * @param string $date
     * @return array
     */
    protected static function balance_body($owner_id, $date)
    {
        $balances = LedgerBalanceQuery::balances_by_account($owner_id, null, $date);

        $accounts = AccountingAccount::where('user_id', $owner_id)->get()->keyBy('id');

        $assets = self::section($accounts, $balances, ['asset']);
        $liabilities = self::section($accounts, $balances, ['liability']);
        $equity = self::section($accounts, $balances, ['equity']);

        // Resultado todavia sin refundir: todas las lineas de ingresos y egresos hasta la fecha (haber menos debe).
        $unclosed = 0.0;

        foreach ($balances as $account_id => $balance) {

            if (isset($accounts[$account_id]) && in_array($accounts[$account_id]->type, ['income', 'expense'], true)) {
                $unclosed += $balance['credit'] - $balance['debit'];
            }
        }

        $unclosed = round($unclosed, 2);

        // El renglon virtual va dentro del patrimonio neto y suma a su total.
        if (abs($unclosed) >= 0.005) {

            $equity['cuentas'][] = [
                'id'       => null,
                'code'     => '',
                'name'     => 'Resultado del ejercicio (sin cerrar)',
                'balance'  => $unclosed,
                'virtual'  => true,
                'children' => [],
            ];

            $equity['total'] = round($equity['total'] + $unclosed, 2);
        }

        $difference = round($assets['total'] - ($liabilities['total'] + $equity['total']), 2);

        return [
            'fecha'                => $date,
            'activo'               => $assets,
            'pasivo'               => $liabilities,
            'patrimonio_neto'      => $equity,
            'resultado_sin_cerrar' => $unclosed,
            'cuadra'               => abs($difference) < 0.005,
            'diferencia'           => $difference,
        ];
    }

    /**
     * Seccion de un estado (por ejemplo el activo): el arbol de las cuentas de ciertos tipos que tuvieron
     * movimiento, con sus rubros padres, y el total.
     *
     * @param \Illuminate\Support\Collection $accounts  Plan de cuentas del dueño por id.
     * @param array $balances  Debe y haber por cuenta ('LedgerBalanceQuery::balances_by_account').
     * @param array $types  Tipos de cuenta de la seccion.
     * @return array  total, cuentas (nodos con code, name, balance y children).
     */
    protected static function section($accounts, array $balances, array $types)
    {
        // Cuentas con movimiento y todos sus padres del mismo grupo de tipos.
        $included = [];

        foreach ($balances as $account_id => $balance) {

            $current = isset($accounts[$account_id]) ? $accounts[$account_id] : null;
            $guard = 0;

            while (!is_null($current) && in_array($current->type, $types, true) && $guard++ < 20) {

                $included[$current->id] = true;

                $current = (!is_null($current->parent_id) && isset($accounts[$current->parent_id])) ? $accounts[$current->parent_id] : null;
            }
        }

        // Nodos con su propio saldo; despues se cuelgan de su padre.
        $nodes = [];

        foreach (array_keys($included) as $account_id) {

            $account = $accounts[$account_id];

            $nodes[$account_id] = [
                'id'       => (int) $account->id,
                'code'     => $account->code,
                'name'     => $account->name,
                'balance'  => self::natural_balance($accounts, $balances, $account_id),
                'children' => [],
            ];
        }

        $roots = [];

        foreach ($nodes as $account_id => $node) {

            $parent_id = $accounts[$account_id]->parent_id;

            if (!is_null($parent_id) && isset($nodes[$parent_id])) {
                $nodes[$parent_id]['children'][] = $account_id;
            } else {
                $roots[] = $account_id;
            }
        }

        $tree = [];
        $total = 0.0;

        foreach (self::sorted($roots, $nodes) as $root_id) {

            $built = self::build_node($root_id, $nodes);

            $total += $built['balance'];
            $tree[] = $built;
        }

        return ['total' => round($total, 2), 'cuentas' => $tree];
    }

    /**
     * Arma un nodo con sus hijos y su saldo acumulado (el propio mas el de los hijos).
     *
     * @param int $account_id
     * @param array $nodes
     * @return array
     */
    protected static function build_node($account_id, array $nodes)
    {
        $node = $nodes[$account_id];

        $children = [];
        $balance = $node['balance'];

        foreach (self::sorted($node['children'], $nodes) as $child_id) {

            $child = self::build_node($child_id, $nodes);

            $balance += $child['balance'];
            $children[] = $child;
        }

        $node['balance'] = round($balance, 2);
        $node['children'] = $children;

        return $node;
    }

    /**
     * Ids de cuenta ordenados por codigo (orden natural: 1.1.2 antes que 1.1.10).
     *
     * @param array $ids
     * @param array $nodes
     * @return array
     */
    protected static function sorted(array $ids, array $nodes)
    {
        usort($ids, function ($a, $b) use ($nodes) {
            return strnatcmp($nodes[$a]['code'], $nodes[$b]['code']);
        });

        return $ids;
    }

    /**
     * Saldo natural de una cuenta: ingresos, pasivo y patrimonio, haber menos debe; el resto, debe menos haber.
     *
     * @param \Illuminate\Support\Collection $accounts
     * @param array $balances
     * @param int $account_id
     * @return float
     */
    protected static function natural_balance($accounts, array $balances, $account_id)
    {
        if (!isset($balances[$account_id]) || !isset($accounts[$account_id])) {
            return 0.0;
        }

        $net = $balances[$account_id]['debit'] - $balances[$account_id]['credit'];

        return round(in_array($accounts[$account_id]->type, ['income', 'liability', 'equity'], true) ? -$net : $net, 2);
    }
}
