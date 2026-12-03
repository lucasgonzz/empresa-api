<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

use Illuminate\Support\Facades\DB;

/**
 * Normaliza las filas de medios de pago de un documento (venta, cobro, pago, gasto) para los
 * generadores de asientos (mision contabilidad-nucleo, b1), y trae utilidades de moneda y de fecha
 * que comparten.
 *
 * Cada fila queda como: ['amount' => float en pesos, 'caja_id' => int, 'kind' => cheque | retention |
 * cash | other, 'method' => nombre del medio].
 */
class PaymentRowsResolver
{
    /**
     * Filas de medios de pago de un documento.
     *
     * @param string $pivot_table  Tabla pivot.
     * @param string $foreign_key  Columna que apunta al documento.
     * @param int $document_id
     * @return array
     */
    public static function rows($pivot_table, $foreign_key, $document_id)
    {
        $records = DB::table($pivot_table.' as p')
            ->leftJoin('current_acount_payment_methods as m', 'm.id', '=', 'p.current_acount_payment_method_id')
            ->leftJoin('c_a_payment_method_types as t', 't.id', '=', 'm.c_a_payment_method_type_id')
            ->where('p.'.$foreign_key, $document_id)
            ->orderBy('p.id')
            ->get(['p.amount', 'p.amount_cotizado', 'p.caja_id', 'm.name as method_name', 't.slug as type_slug']);

        $rows = [];

        foreach ($records as $record) {

            // Si la fila trae el importe cotizado (otra moneda), es lo que impacto en pesos.
            $amount = (!is_null($record->amount_cotizado) && $record->amount_cotizado !== '' && (float) $record->amount_cotizado > 0)
                ? (float) $record->amount_cotizado
                : (float) $record->amount;

            if ($record->type_slug === 'cheque') {
                $kind = 'cheque';
            } elseif ($record->type_slug === 'retencion') {
                $kind = 'retention';
            } elseif (mb_strtolower((string) $record->method_name) === 'efectivo') {
                $kind = 'cash';
            } else {
                $kind = 'other';
            }

            $rows[] = [
                'amount'  => round($amount, 2),
                'caja_id' => (int) $record->caja_id,
                'kind'    => $kind,
                'method'  => (string) $record->method_name,
            ];
        }

        return $rows;
    }

    /**
     * Cotizacion para pasar a pesos un documento en otra moneda: la del propio documento si la trae
     * y, si no, el dolar del dueño. Devuelve null si no hay.
     *
     * @param int|null $currency_id
     * @param float|null $document_rate
     * @param int $owner_id
     * @return float|null  1.0 para pesos.
     */
    public static function exchange_rate($currency_id, $document_rate, $owner_id)
    {
        if (is_null($currency_id) || (int) $currency_id <= 1) {
            return 1.0;
        }

        if (!is_null($document_rate) && (float) $document_rate > 0) {
            return (float) $document_rate;
        }

        return null;
    }

    /**
     * Dolar cargado del dueño (para compras y gastos en dolares, que no guardan cotizacion).
     *
     * @param int $owner_id
     * @return float|null
     */
    public static function owner_dollar($owner_id)
    {
        $value = DB::table('users')->where('id', $owner_id)->value('dollar');

        return (!is_null($value) && (float) $value > 0) ? (float) $value : null;
    }

    /**
     * Fecha 'Y-m-d' de un valor de fecha o fecha-hora.
     *
     * @param string|null $value
     * @param string|null $fallback
     * @return string
     */
    public static function date_of($value, $fallback = null)
    {
        $value = (string) $value;

        if (strlen($value) >= 10) {
            return substr($value, 0, 10);
        }

        return is_null($fallback) ? date('Y-m-d') : self::date_of($fallback);
    }

    /**
     * Numero para mostrar de un documento: su `num` si tiene, si no el id.
     *
     * @param object $row
     * @return int
     */
    public static function number_of($row)
    {
        return (!empty($row->num)) ? (int) $row->num : (int) $row->id;
    }
}
