<?php

namespace App\Http\Controllers\Helpers\contabilidad\cierre;

use App\Http\Controllers\Helpers\contabilidad\asientos\ChartOfAccountsHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use App\Http\Controllers\Helpers\contabilidad\estados\LedgerBalanceQuery;
use Illuminate\Support\Facades\DB;

/**
 * Revaluacion de los saldos en moneda extranjera al cierre del ejercicio (mision contabilidad-libros-cierre, b2;
 * lo que b1 dejo diferido). Solo lectura: arma las lineas del asiento `fx_revaluation` y quien cierra el
 * ejercicio lo graba.
 *
 * Lleva a pesos, a la cotizacion del dolar registrada al ultimo dia del ejercicio, dos tipos de saldo contra
 * "Diferencias de cambio": (a) las cuentas corrientes de clientes y proveedores en moneda extranjera (la deuda
 * en dolares no cambia, solo su valor en pesos: la linea lleva `currency_amount` en cero) y (b) las cajas en
 * moneda extranjera (su saldo operativo en dolares contra lo que valen hoy en pesos los asientos).
 *
 * Las sumas usan la consulta unica `LedgerBalanceQuery` (sin cierre ni apertura) y los ajustes que ya hizo b1
 * (`credit_account_fx`) cuentan: la revaluacion parte de los pesos que el mayor realmente tiene.
 */
class FxRevaluationHelper
{
    /** Diferencia minima en pesos que justifica una linea de revaluacion. */
    const MIN_DIFFERENCE = 0.01;

    /**
     * Arma la revaluacion al fin del ejercicio.
     *
     * @param int $owner_id
     * @param string $date  Ultimo dia del ejercicio ('Y-m-d').
     * @return array  rate (cotizacion o null), has_foreign_balances (bool), lines (renglones por cuenta contable),
     *                rows (resumen para la vista previa: tipo, nombre, saldo en moneda, pesos antes y despues, diferencia).
     */
    public static function build($owner_id, $date)
    {
        $rate = PaymentRowsResolver::rate_at($owner_id, $date);

        $found = array_merge(self::credit_accounts($owner_id, $date), self::boxes($owner_id, $date));

        $has_foreign = false;
        $lines = [];
        $rows = [];

        foreach ($found as $item) {

            if (abs($item['currency_balance']) >= 0.005) {
                $has_foreign = true;
            }

            // Sin cotizacion no se puede valuar: quien cierra rechaza el cierre antes de grabar nada.
            if (is_null($rate)) {
                continue;
            }

            $target = round($item['currency_balance'] * $rate, 2);
            $difference = round($target - $item['pesos_balance'], 2);

            if (abs($difference) < self::MIN_DIFFERENCE) {
                continue;
            }

            $account_id = ChartOfAccountsHelper::account_for($owner_id, $item['role'], $item['reference_type'], $item['reference_id']);
            $exchange_difference_id = ChartOfAccountsHelper::account_for($owner_id, 'exchange_difference');

            // Positivo = el saldo vale mas en pesos: la cuenta sube (debe) y la diferencia es ganancia (haber).
            $line = [
                'accounting_account_id' => $account_id,
                'role'                  => $item['role'],
                'reference_type'        => $item['reference_type'],
                'reference_id'          => $item['reference_id'],
                'debit'                 => $difference > 0 ? $difference : 0.0,
                'credit'                => $difference < 0 ? abs($difference) : 0.0,
                'detail'                => 'Revaluación de '.$item['name'].' a '.number_format($rate, 2, ',', '.'),
            ];

            // Las cuentas corrientes guardan la moneda: la linea no cambia los dolares, solo su valor en pesos.
            if (!is_null($item['currency_id'])) {
                $line['currency_id'] = $item['currency_id'];
                $line['exchange_rate'] = $rate;
                $line['currency_amount'] = 0;
            }

            $lines[] = $line;
            $lines[] = [
                'accounting_account_id' => $exchange_difference_id,
                'role'                  => 'exchange_difference',
                'reference_type'        => null,
                'reference_id'          => null,
                'debit'                 => $difference < 0 ? abs($difference) : 0.0,
                'credit'                => $difference > 0 ? $difference : 0.0,
                'detail'                => 'Diferencia de cambio de '.$item['name'],
            ];

            $rows[] = [
                'tipo'             => $item['kind'],
                'nombre'           => $item['name'],
                'saldo_en_moneda'  => round($item['currency_balance'], 2),
                'pesos_antes'      => round($item['pesos_balance'], 2),
                'pesos_despues'    => $target,
                'diferencia'       => $difference,
            ];
        }

        return ['rate' => $rate, 'has_foreign_balances' => $has_foreign, 'lines' => $lines, 'rows' => $rows];
    }

    /**
     * Efecto de las lineas de la revaluacion sobre el resultado del ejercicio (haber menos debe de las cuentas de
     * ingresos y egresos, o sea la ganancia o perdida por diferencia de cambio).
     *
     * @param array $lines  Lineas de `build()`.
     * @return float
     */
    public static function result_effect(array $lines)
    {
        if (count($lines) === 0) {
            return 0.0;
        }

        $ids = array_unique(array_map(function ($line) {
            return (int) $line['accounting_account_id'];
        }, $lines));

        $result_ids = DB::table('accounting_accounts')->whereIn('id', $ids)->whereIn('type', ['income', 'expense'])->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        $effect = 0.0;

        foreach ($lines as $line) {

            if (in_array((int) $line['accounting_account_id'], $result_ids, true)) {
                $effect += (float) $line['credit'] - (float) $line['debit'];
            }
        }

        return round($effect, 2);
    }

    /**
     * Cuentas corrientes de clientes y proveedores en moneda extranjera con su saldo en moneda y en pesos.
     *
     * @param int $owner_id
     * @param string $date
     * @return array
     */
    protected static function credit_accounts($owner_id, $date)
    {
        $items = [];

        $accounts = DB::table('credit_accounts')
            ->where('user_id', $owner_id)
            ->where('moneda_id', '>', 1)
            ->whereIn('model_name', ['client', 'provider'])
            ->orderBy('id')
            ->get();

        foreach ($accounts as $account) {

            $is_client = $account->model_name === 'client';
            $role = $is_client ? 'receivables' : 'payables';

            // Debe menos haber en pesos y, en moneda, el importe con el signo del lado en que cayo cada renglon.
            $sum = LedgerBalanceQuery::lines($owner_id)
                ->where('l.role', $role)
                ->where('l.reference_type', 'credit_account')
                ->where('l.reference_id', $account->id)
                ->where('e.date', '<=', $date)
                ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as pesos, COALESCE(SUM(CASE WHEN l.currency_amount IS NULL THEN 0 WHEN l.debit > 0 THEN l.currency_amount ELSE -l.currency_amount END), 0) as currency')
                ->first();

            $name = DB::table($is_client ? 'clients' : 'providers')->where('id', $account->model_id)->value('name');

            $items[] = [
                'kind'             => $is_client ? 'cuenta_corriente_cliente' : 'cuenta_corriente_proveedor',
                'name'             => (is_null($name) ? 'cuenta corriente N° '.$account->id : $name).' (cuenta corriente en moneda extranjera)',
                'role'             => $role,
                'reference_type'   => 'credit_account',
                'reference_id'     => (int) $account->id,
                'currency_id'      => (int) $account->moneda_id,
                'currency_balance' => round((float) $sum->currency, 2),
                'pesos_balance'    => round((float) $sum->pesos, 2),
            ];
        }

        return $items;
    }

    /**
     * Cajas en moneda extranjera: su saldo operativo (el del ultimo movimiento hasta el cierre) y lo que valen
     * hoy en pesos los asientos.
     *
     * @param int $owner_id
     * @param string $date
     * @return array
     */
    protected static function boxes($owner_id, $date)
    {
        $items = [];

        $boxes = DB::table('cajas')->where('user_id', $owner_id)->where('moneda_id', '>', 1)->orderBy('id')->get();

        foreach ($boxes as $box) {

            $last = DB::table('movimiento_cajas')
                ->where('caja_id', $box->id)
                ->where('created_at', '<=', $date.' 23:59:59')
                ->orderBy('created_at', 'DESC')
                ->orderBy('id', 'DESC')
                ->first(['saldo']);

            $pesos = LedgerBalanceQuery::lines($owner_id)
                ->where('l.role', 'cash')
                ->where('l.reference_type', 'caja')
                ->where('l.reference_id', $box->id)
                ->where('e.date', '<=', $date)
                ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as pesos')
                ->value('pesos');

            $items[] = [
                'kind'             => 'caja',
                'name'             => 'la caja '.$box->name.' (en moneda extranjera)',
                'role'             => 'cash',
                'reference_type'   => 'caja',
                'reference_id'     => (int) $box->id,
                'currency_id'      => null,
                'currency_balance' => is_null($last) ? 0.0 : round((float) $last->saldo, 2),
                'pesos_balance'    => round((float) $pesos, 2),
            ];
        }

        return $items;
    }
}
