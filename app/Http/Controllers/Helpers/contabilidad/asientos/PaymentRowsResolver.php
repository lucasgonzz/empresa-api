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
     * Filas de medios de pago de un documento, con cada importe ya EN PESOS.
     *
     * Una fila en pesos vale su `amount`. Una fila en otra moneda vale `amount` por su cotizacion; si la
     * fila no la trae, se usa la del documento (`$fallback_rate`) y, en una fila que cruza a una cuenta en
     * pesos, el cotizado. La moneda de la fila es la suya si la tiene y, si no, la del documento.
     *
     * @param string $pivot_table  Tabla pivot.
     * @param string $foreign_key  Columna que apunta al documento.
     * @param int $document_id
     * @param int|null $document_currency  Moneda del documento (o de su cuenta corriente); null = pesos.
     * @param float|null $fallback_rate    Cotizacion del documento para las filas en otra moneda.
     * @return array  Filas con amount (pesos), caja_id, kind y method.
     *
     * @throws \DomainException  Si una fila en dolares no tiene con que convertirse.
     */
    public static function rows($pivot_table, $foreign_key, $document_id, $document_currency = null, $fallback_rate = null)
    {
        $document_currency = ((int) $document_currency > 0) ? (int) $document_currency : 1;

        $records = DB::table($pivot_table.' as p')
            ->leftJoin('current_acount_payment_methods as m', 'm.id', '=', 'p.current_acount_payment_method_id')
            ->leftJoin('c_a_payment_method_types as t', 't.id', '=', 'm.c_a_payment_method_type_id')
            ->where('p.'.$foreign_key, $document_id)
            ->orderBy('p.id')
            ->get(['p.amount', 'p.amount_cotizado', 'p.cotizacion', 'p.moneda_id', 'p.caja_id', 'm.name as method_name', 't.slug as type_slug']);

        $rows = [];

        foreach ($records as $record) {

            $row_currency = ((int) $record->moneda_id > 0) ? (int) $record->moneda_id : $document_currency;
            $amount = (float) $record->amount;

            if ($row_currency > 1) {

                if ((float) $record->cotizacion > 0) {
                    $amount = $amount * (float) $record->cotizacion;
                } elseif ($document_currency <= 1 && (float) $record->amount_cotizado > 0) {
                    $amount = (float) $record->amount_cotizado;
                } elseif (!is_null($fallback_rate) && $fallback_rate > 0) {
                    $amount = $amount * $fallback_rate;
                } else {
                    throw new \DomainException('Un medio de pago está en dólares y no tiene cotización');
                }
            }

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
     * Cotizacion del dolar del dueño registrada a una fecha: la ultima de `dolar_cotizacion_registros`
     * anterior o igual al momento del documento; si no hay ninguna anterior, la primera registrada. NUNCA
     * `users.dollar` (cambia todos los dias y haria cambiar el hash de asientos ya generados).
     *
     * @param int $owner_id
     * @param string $moment  'Y-m-d' (se toma el fin del dia) o 'Y-m-d H:i:s'.
     * @return float|null  null si el dueño nunca registro una cotizacion.
     */
    public static function rate_at($owner_id, $moment)
    {
        $moment = (string) $moment;

        if (strlen($moment) === 10) {
            $moment .= ' 23:59:59';
        }

        $base = DB::table('dolar_cotizacion_registros')->where('user_id', $owner_id)->where('valor_dolar', '>', 0);

        $value = (clone $base)->where('created_at', '<=', $moment)->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->value('valor_dolar');

        if (is_null($value)) {
            $value = $base->orderBy('created_at')->orderBy('id')->value('valor_dolar');
        }

        return is_null($value) ? null : (float) $value;
    }

    /**
     * Cotizacion para pasar a pesos un documento: 1 para pesos; la que el propio documento guarda si la
     * tiene; si no, la registrada a su fecha.
     *
     * @param int|null $currency_id
     * @param float|null $document_rate
     * @param int $owner_id
     * @param string $moment  Fecha o fecha-hora del documento.
     * @return float|null  null si no hay ninguna.
     */
    public static function document_rate($currency_id, $document_rate, $owner_id, $moment)
    {
        $rate = self::exchange_rate($currency_id, $document_rate, $owner_id);

        if (!is_null($rate)) {
            return $rate;
        }

        return self::rate_at($owner_id, $moment);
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
