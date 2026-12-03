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

        if ($currency > 1) {

            if (count($rows) === 0 && is_null($rate)) {
                throw new \DomainException($label.' está en dólares y no hay una cotización del dólar registrada a su fecha');
            }

            // Pesos que realmente entraron o salieron (sin medios de pago, el haber a la cotizacion).
            $paid_pesos = count($rows) > 0 ? round($paid, 2) : round($haber * $rate, 2);

            if (count($rows) === 0) {
                $draft->add_line($is_client ? 'collections_in_transit' : 'cash', $is_client ? $paid_pesos : 0, $is_client ? 0 : $paid_pesos);
            }

            // La deuda se cancela al valor promedio en pesos de la deuda viva de esa cuenta corriente.
            $role = $is_client ? 'receivables' : 'payables';
            $settled = self::settled_value($owner_id, $role, $movement, $haber, $paid_pesos);

            if ($is_client) {
                $draft->add_line('receivables', 0, $settled, 'credit_account', $movement->credit_account_id);
            } else {
                $draft->add_line('payables', $settled, 0, 'credit_account', $movement->credit_account_id);
            }

            $draft->with_currency_on_last_line($currency, round($settled / $haber, 6), $haber);

            self::add_exchange_difference($draft, $is_client ? $paid_pesos - $settled : $settled - $paid_pesos);

            return $draft;
        }

        $total = max($haber, round($paid, 2));

        // Lo que los medios no explican (cuenta en pesos).
        if ($haber - $paid > 0.005) {
            if ($is_client) {
                $draft->add_line('collections_in_transit', round($haber - $paid, 2), 0);
            } else {
                $draft->add_line('cash', 0, round($haber - $paid, 2));
            }
        }

        if ($is_client) {
            $draft->add_line('receivables', 0, $total);
        } else {
            $draft->add_line('payables', $total, 0);
        }

        return $draft;
    }

    /**
     * Valor en pesos con que se cancela una cuenta corriente en moneda extranjera: el valor promedio de la
     * deuda viva de esa cuenta (saldo en pesos / saldo en moneda, de los renglones que ya guardan moneda y
     * cotizacion) por lo que se cancela. Solo cuentan los asientos generados ANTES del primero de este
     * documento, asi regenerarlo no cambia el resultado. Sin deuda viva con que promediar, se cancela por
     * lo que entro (no hay diferencia).
     *
     * @param int $owner_id
     * @param string $role  receivables | payables.
     * @param object $movement  Movimiento que cancela (su cuenta y su id).
     * @param float $currency_amount  Importe que se cancela, en la moneda de la cuenta.
     * @param float $fallback  Valor en pesos si no hay deuda viva.
     * @return float
     */
    protected static function settled_value($owner_id, $role, $movement, $currency_amount, $fallback)
    {
        if (empty($movement->credit_account_id)) {
            return round($fallback, 2);
        }

        $own_first = DB::table('journal_entries')
            ->where('user_id', $owner_id)->where('source_type', 'current_acounts')->where('source_id', $movement->id)->min('id');

        $query = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $owner_id)
            ->where('l.role', $role)
            ->where('l.reference_type', 'credit_account')
            ->where('l.reference_id', $movement->credit_account_id)
            ->whereNotNull('l.currency_amount');

        if (!is_null($own_first)) {
            $query->where('e.id', '<', $own_first);
        }

        $sums = $query->selectRaw('COALESCE(SUM(l.debit), 0) as debit, COALESCE(SUM(l.credit), 0) as credit, COALESCE(SUM(CASE WHEN l.debit > 0 THEN l.currency_amount ELSE -l.currency_amount END), 0) as currency')->first();

        $sign = $role === 'receivables' ? 1 : -1;
        $pesos_balance = $sign * ((float) $sums->debit - (float) $sums->credit);
        $currency_balance = $sign * (float) $sums->currency;

        if ($currency_balance <= 0.005 || $pesos_balance <= 0) {
            return round($fallback, 2);
        }

        return round($currency_amount * ($pesos_balance / $currency_balance), 2);
    }

    /**
     * Agrega la linea de "Diferencias de cambio": ganancia (positiva) al haber, perdida (negativa) al debe.
     *
     * @param \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft $draft
     * @param float $gain
     * @return void
     */
    protected static function add_exchange_difference($draft, $gain)
    {
        $gain = round($gain, 2);

        if ($gain > 0) {
            $draft->add_line('exchange_difference', 0, $gain);
        } elseif ($gain < 0) {
            $draft->add_line('exchange_difference', abs($gain), 0);
        }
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

        if ($currency > 1) {

            // La deuda se cancela al valor promedio de la cuenta; la diferencia va a "Diferencias de cambio".
            $settled = self::settled_value($owner_id, 'receivables', $movement, $haber, $total);

            $draft->add_line('receivables', 0, $settled, 'credit_account', $movement->credit_account_id);
            $draft->with_currency_on_last_line($currency, round($settled / $haber, 6), $haber);

            self::add_exchange_difference($draft, $total - $settled);
        } else {
            $draft->add_line(empty($movement->client_id) ? 'cash_to_classify' : 'receivables', 0, $total);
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

        if ($currency > 1) {

            $settled = self::settled_value($owner_id, 'payables', $movement, $haber, $total);

            $draft->add_line('payables', $settled, 0, 'credit_account', $movement->credit_account_id);
            $draft->with_currency_on_last_line($currency, round($settled / $haber, 6), $haber);
            $draft->add_line('inventory', 0, $total);

            self::add_exchange_difference($draft, $settled - $total);

            return $draft;
        }

        $draft->add_line('payables', $total, 0);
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
            $draft->add_line('receivables', $amount, 0, $currency > 1 ? 'credit_account' : null, $currency > 1 ? $movement->credit_account_id : null);
            if ($currency > 1) {
                $draft->with_currency_on_last_line($currency, $rate, $debe);
            }
            $draft->add_line('current_account_adjustments', 0, $amount);
        } else {
            $draft->add_line('current_account_adjustments', $amount, 0);
            $draft->add_line('payables', 0, $amount, $currency > 1 ? 'credit_account' : null, $currency > 1 ? $movement->credit_account_id : null);
            if ($currency > 1) {
                $draft->with_currency_on_last_line($currency, $rate, $debe);
            }
        }

        return $draft;
    }
}
