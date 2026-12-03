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
     */
    public static function build($owner_id, $id, $settings)
    {
        $movement = DB::table('current_acounts')->where('id', $id)->first();

        if (is_null($movement) || (int) $movement->user_id !== (int) $owner_id) {
            return null;
        }

        $is_client = !empty($movement->client_id);
        $is_provider = !empty($movement->provider_id);

        if (!$is_client && !$is_provider) {
            return null;
        }

        $date = PaymentRowsResolver::date_of($movement->created_at);

        switch ($movement->status) {

            case 'pago_from_client':
                return $is_client
                    ? self::client_collection($movement, $date, $owner_id)
                    : self::provider_payment($movement, $date);

            case 'nota_credito':
                return $is_client
                    ? self::client_credit_note($movement, $date, $owner_id)
                    : self::provider_credit_note($movement, $date);

            case 'saldo_inicial':
            case 'sin_pagar':
            case 'pagandose':
            case 'pagado':
                if (!empty($movement->sale_id) || !empty($movement->provider_order_id)) {
                    return null;
                }
                return self::debit_adjustment($movement, $date, $is_client);
        }

        return null;
    }

    /**
     * Cobro de un cliente.
     *
     * @param object $movement
     * @param string $date
     * @param int $owner_id
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    protected static function client_collection($movement, $date, $owner_id)
    {
        $total = round((float) $movement->haber, 2);

        if ($total == 0.0) {
            return null;
        }

        $draft = new EntryDraft($date, 'Cobro N° '.$movement->id);
        $paid = 0.0;

        foreach (PaymentRowsResolver::rows('current_acount_current_acount_payment_method', 'current_acount_id', $movement->id) as $row) {

            $paid += $row['amount'];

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
        }

        // Lo que los medios no explican queda como cobro a acreditar.
        if ($total - $paid > 0.005) {
            $draft->add_line('collections_in_transit', round($total - $paid, 2), 0);
        }

        $draft->add_line('receivables', 0, max($total, round($paid, 2)));

        return $draft;
    }

    /**
     * Pago a un proveedor.
     *
     * @param object $movement
     * @param string $date
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    protected static function provider_payment($movement, $date)
    {
        $total = round((float) $movement->haber, 2);

        if ($total == 0.0) {
            return null;
        }

        $draft = new EntryDraft($date, 'Pago a proveedor N° '.$movement->id);
        $cheques = DB::table('cheques')->where('current_acount_id', $movement->id)->orderBy('id')->get()->all();
        $paid = 0.0;

        foreach (PaymentRowsResolver::rows('current_acount_current_acount_payment_method', 'current_acount_id', $movement->id) as $row) {

            $paid += $row['amount'];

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

        if ($total - $paid > 0.005) {
            $draft->add_line('cash', 0, round($total - $paid, 2));
        }

        $draft->add_line('payables', max($total, round($paid, 2)), 0);

        return $draft;
    }

    /**
     * Nota de credito de un cliente (devolucion).
     *
     * @param object $movement
     * @param string $date
     * @param int $owner_id
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    protected static function client_credit_note($movement, $date, $owner_id)
    {
        $total = round((float) $movement->haber, 2);

        if ($total == 0.0) {
            return null;
        }

        $draft = new EntryDraft($date, 'Nota de crédito N° '.$movement->id);

        $draft->add_line('sales', $total, 0);
        $draft->add_line('receivables', 0, $total);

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
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    protected static function provider_credit_note($movement, $date)
    {
        $total = round((float) $movement->haber, 2);

        if ($total == 0.0) {
            return null;
        }

        $draft = new EntryDraft($date, 'Nota de crédito de proveedor N° '.$movement->id);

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
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    protected static function debit_adjustment($movement, $date, $is_client)
    {
        $amount = round((float) $movement->debe, 2);

        if ($amount == 0.0) {
            return null;
        }

        $draft = new EntryDraft($date, 'Nota de débito N° '.$movement->id);

        if ($is_client) {
            $draft->add_line('receivables', $amount, 0);
            $draft->add_line('current_account_adjustments', 0, $amount);
        } else {
            $draft->add_line('current_account_adjustments', $amount, 0);
            $draft->add_line('payables', 0, $amount);
        }

        return $draft;
    }
}
