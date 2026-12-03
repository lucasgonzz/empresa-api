<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de un movimiento de CUENTA CORRIENTE que no es la deuda de una venta ni de una compra
 * (mision contabilidad-nucleo, b1). Solo lectura.
 *
 * - Cobro de cliente: cada medio de pago (caja, valores a depositar, retenciones, cobros a acreditar)
 *   contra Deudores.
 * - Pago a proveedor: Proveedores contra cada medio de pago (caja, cheque propio a pagar, cheque
 *   endosado de la cartera).
 * - Nota de credito de cliente: Ventas contra Deudores, y Mercaderias contra costo de ventas por lo
 *   devuelto. De proveedor: Proveedores contra Mercaderias.
 * - Nota de debito o saldo sin documento: contra "Resultados no asignados".
 */
class CurrentAcountEntryGenerator
{
    /**
     * @param int $owner_id
     * @param int $id
     * @param object $settings
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     *
     * @throws \DomainException  Si el movimiento esta en dolares y no hay cotizacion.
     */
    public static function build($owner_id, $id, $settings)
    {
        $movement = DB::table('current_acounts')->where('id', $id)->first();

        if (is_null($movement) || (int) $movement->user_id !== (int) $owner_id) {
            return null;
        }

        $is_client = !empty($movement->client_id);
        $is_provider = !empty($movement->provider_id);

        // Una nota de credito de venta puede no tener cliente (devolucion de mostrador).
        if (!$is_client && !$is_provider && $movement->status !== 'nota_credito') {
            return null;
        }

        $date = PaymentRowsResolver::date_of($movement->created_at);

        switch ($movement->status) {

            case 'pago_from_client':
                return $is_client
                    ? self::collection($movement, $date, $owner_id, true)
                    : self::collection($movement, $date, $owner_id, false);

            case 'nota_credito':
                return $is_provider
                    ? self::provider_credit_note($movement, $date, $owner_id)
                    : self::client_credit_note($movement, $date, $owner_id);

            case 'saldo_inicial':
            case 'sin_pagar':
            case 'pagandose':
            case 'pagado':
                if (!empty($movement->sale_id) || !empty($movement->provider_order_id)) {
                    return null;
                }
                return self::debit_adjustment($movement, $date, $is_client, $owner_id);
        }

        return null;
    }

    /**
     * Moneda de la cuenta corriente del movimiento (1 = pesos).
     *
     * @param object $movement
     * @return int
     */
    protected static function account_currency($movement)
    {
        $currency = empty($movement->credit_account_id) ? null : DB::table('credit_accounts')->where('id', $movement->credit_account_id)->value('moneda_id');

        return ((int) $currency > 0) ? (int) $currency : 1;
    }

    /**
     * Cotizacion para pasar a pesos un movimiento de una cuenta en otra moneda: la de la venta de origen
     * si la hay y, si no, la registrada a la fecha del movimiento.
     *
     * @param object $movement
     * @param int $currency
     * @param int $owner_id
     * @param string $label  Para el mensaje de error.
     * @param bool $strict   false = devuelve null en vez de fallar (los medios de pago pueden traer la suya).
     * @return float|null
     *
     * @throws \DomainException
     */
    protected static function rate_of($movement, $currency, $owner_id, $label, $strict = true)
    {
        if ($currency <= 1) {
            return 1.0;
        }

        $sale_rate = empty($movement->sale_id) ? null : DB::table('sales')->where('id', $movement->sale_id)->value('valor_dolar');

        $rate = PaymentRowsResolver::document_rate($currency, $sale_rate, $owner_id, $movement->created_at);

        if (is_null($rate) && $strict) {
            throw new \DomainException($label.' está en dólares y no hay una cotización del dólar registrada a su fecha');
        }

        return $rate;
    }

    /**
     * Cobro de un cliente o pago a un proveedor: cada medio de pago (ya en pesos) contra la cuenta.
     *
     * @param object $movement
     * @param string $date
     * @param int $owner_id
     * @param bool $is_client  true = cobro (debe a los medios), false = pago (haber a los medios).
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    protected static function collection($movement, $date, $owner_id, $is_client)
    {
        $haber = round((float) $movement->haber, 2);

        if ($haber == 0.0) {
            return null;
        }

        $label = ($is_client ? 'El cobro N° ' : 'El pago N° ').$movement->id;
        $currency = self::account_currency($movement);
        $rate = self::rate_of($movement, $currency, $owner_id, $label, false);

        $rows = PaymentRowsResolver::rows('current_acount_current_acount_payment_method', 'current_acount_id', $movement->id, $currency, $rate);

        $draft = new EntryDraft($date, ($is_client ? 'Cobro N° ' : 'Pago a proveedor N° ').$movement->id);
        $cheques = $is_client ? [] : DB::table('cheques')->where('current_acount_id', $movement->id)->orderBy('id')->get()->all();

        $paid = 0.0;

        foreach ($rows as $row) {

            $paid += $row['amount'];

            if ($is_client) {
                if ($row['kind'] === 'cheque') {
                    $draft->add_line('checks_to_deposit', $row['amount'], 0);
                } elseif ($row['kind'] === 'retention') {
                    $draft->add_line('withholdings_suffered', $row['amount'], 0);
                } elseif ($row['caja_id'] > 0) {
                    $draft->add_line('cash', $row['amount'], 0, 'caja', $row['caja_id']);
                } elseif ($row['kind'] === 'cash') {
                    $draft->add_line('cash', $row['amount'], 0);
                } else {
                    $draft->add_line('collections_in_transit', $row['amount'], 0);
                }
            } else {
                if ($row['kind'] === 'cheque') {
                    $cheque = array_shift($cheques);
                    $endorsed = !is_null($cheque) && !is_null($cheque->endosado_desde_cheque_id);
                    $draft->add_line($endorsed ? 'checks_to_deposit' : 'checks_payable', 0, $row['amount']);
                } elseif ($row['kind'] === 'retention') {
                    $draft->add_line('cash_to_classify', 0, $row['amount']);
                } elseif ($row['caja_id'] > 0) {
                    $draft->add_line('cash', 0, $row['amount'], 'caja', $row['caja_id']);
                } else {
                    $draft->add_line('cash', 0, $row['amount']);
                }
            }
        }

        // Lo que se cancela de la cuenta: en pesos, el haber; en otra moneda, lo que realmente entro o
        // salio (si no hay medios, el haber a la cotizacion).
        if ($currency > 1) {
            if (count($rows) === 0 && is_null($rate)) {
                throw new \DomainException($label.' está en dólares y no hay una cotización del dólar registrada a su fecha');
            }

            $total = count($rows) > 0 ? round($paid, 2) : round($haber * $rate, 2);
        } else {
            $total = max($haber, round($paid, 2));
        }

        // Lo que los medios no explican (cuenta en pesos).
        if ($currency <= 1 && $haber - $paid > 0.005) {
            if ($is_client) {
                $draft->add_line('collections_in_transit', round($haber - $paid, 2), 0);
            } else {
                $draft->add_line('cash', 0, round($haber - $paid, 2));
            }
        }

        if ($currency > 1 && count($rows) === 0) {
            $draft->add_line($is_client ? 'collections_in_transit' : 'cash', $is_client ? $total : 0, $is_client ? 0 : $total);
        }

        if ($is_client) {
            $draft->add_line('receivables', 0, $total);
        } else {
            $draft->add_line('payables', $total, 0);
        }

        if ($currency > 1) {
            // Cotizacion efectiva: la de los medios de pago cuando el movimiento no tiene otra.
            $draft->with_currency_on_last_line($currency, is_null($rate) ? round($total / $haber, 6) : $rate, $haber);
        }

        return $draft;
    }

    /**
     * Nota de credito de venta (devolucion): Ventas contra Deudores (o, sin cliente, contra "Movimientos
     * de caja a imputar") y Mercaderias contra costo de ventas por lo devuelto. El IVA lo asienta el
     * comprobante de la nota.
     *
     * @param object $movement
     * @param string $date
     * @param int $owner_id
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    protected static function client_credit_note($movement, $date, $owner_id)
    {
        $haber = round((float) $movement->haber, 2);

        if ($haber == 0.0) {
            return null;
        }

        $currency = self::account_currency($movement);
        $rate = self::rate_of($movement, $currency, $owner_id, 'La nota de crédito N° '.$movement->id);
        $total = round($haber * $rate, 2);

        $draft = new EntryDraft($date, 'Nota de crédito N° '.$movement->id);

        $draft->add_line('sales', $total, 0);
        $draft->add_line(empty($movement->client_id) ? 'cash_to_classify' : 'receivables', 0, $total);

        if ($currency > 1) {
            $draft->with_currency_on_last_line($currency, $rate, $haber);
        }

        $cost = CostOfSalesCalculator::for_credit_note($movement->id, $owner_id);

        $draft->add_line('inventory', $cost, 0);
        $draft->add_line('cogs', 0, $cost);

        return $draft;
    }

    /**
     * Nota de credito de un proveedor (sin desglose de IVA: queda entera contra Mercaderias).
     *
     * @param object $movement
     * @param string $date
     * @param int $owner_id
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    protected static function provider_credit_note($movement, $date, $owner_id)
    {
        $haber = round((float) $movement->haber, 2);

        if ($haber == 0.0) {
            return null;
        }

        $currency = self::account_currency($movement);
        $rate = self::rate_of($movement, $currency, $owner_id, 'La nota de crédito de proveedor N° '.$movement->id);
        $total = round($haber * $rate, 2);

        $draft = new EntryDraft($date, 'Nota de crédito de proveedor N° '.$movement->id);

        $draft->add_line('payables', $total, 0);

        if ($currency > 1) {
            $draft->with_currency_on_last_line($currency, $rate, $haber);
        }

        $draft->add_line('inventory', 0, $total);

        return $draft;
    }

    /**
     * Nota de debito o saldo inicial sin comprobante: contra "Resultados no asignados".
     *
     * @param object $movement
     * @param string $date
     * @param bool $is_client
     * @param int $owner_id
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    protected static function debit_adjustment($movement, $date, $is_client, $owner_id)
    {
        $debe = round((float) $movement->debe, 2);

        if ($debe == 0.0) {
            return null;
        }

        $currency = self::account_currency($movement);
        $rate = self::rate_of($movement, $currency, $owner_id, 'La nota de débito N° '.$movement->id);
        $amount = round($debe * $rate, 2);

        $draft = new EntryDraft($date, 'Nota de débito N° '.$movement->id);

        if ($is_client) {
            $draft->add_line('receivables', $amount, 0);
            if ($currency > 1) {
                $draft->with_currency_on_last_line($currency, $rate, $debe);
            }
            $draft->add_line('current_account_adjustments', 0, $amount);
        } else {
            $draft->add_line('current_account_adjustments', $amount, 0);
            $draft->add_line('payables', 0, $amount);
            if ($currency > 1) {
                $draft->with_currency_on_last_line($currency, $rate, $debe);
            }
        }

        return $draft;
    }
}
