<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de una VENTA (mision contabilidad-nucleo, b1). Solo lectura.
 *
 * Universo = el del reporte: venta no borrada, terminada y que no sea una contenedora de
 * facturacion. Ventas (haber) por el total; el debe va a Deudores si la venta queda en cuenta
 * corriente o, si no, a cada medio de pago (caja, valores a depositar, cobros a acreditar). El costo
 * de ventas va contra Mercaderias. El IVA NO va aca: lo asienta la factura.
 */
class SaleEntryGenerator
{
    /**
     * Arma lo que se espera asentar para la venta.
     *
     * @param int $owner_id
     * @param int $id
     * @param object $settings  Configuracion contable del dueño.
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null  null = sin asiento.
     *
     * @throws \DomainException  Si el documento no se puede asentar (dolares sin cotizacion).
     */
    public static function build($owner_id, $id, $settings)
    {
        $sale = DB::table('sales')->where('id', $id)->whereNull('deleted_at')->first();

        if (is_null($sale) || (int) $sale->user_id !== (int) $owner_id) {
            return null;
        }

        if ((int) $sale->terminada !== 1 || (int) $sale->is_consolidacion_facturacion === 1) {
            return null;
        }

        $number = PaymentRowsResolver::number_of($sale);
        $draft = new EntryDraft(PaymentRowsResolver::date_of($sale->created_at), 'Venta N° '.$number);

        $rate = PaymentRowsResolver::exchange_rate($sale->moneda_id, $sale->valor_dolar, $owner_id);

        if (is_null($rate)) {
            throw new \DomainException('La venta N° '.$number.' está en dólares y no tiene cotización');
        }

        $currency_id = ((int) $sale->moneda_id > 1) ? (int) $sale->moneda_id : null;

        $total = round((float) $sale->total * $rate, 2);
        $has_current_account = !is_null($sale->client_id) && (int) $sale->client_id > 0
            && (int) $sale->save_current_acount === 1 && (int) $sale->omitir_en_cuenta_corriente !== 1;

        $debit_lines = [];

        if ($has_current_account) {
            $debit_lines[] = ['receivables', $total, null, null];
        } else {
            $paid = 0.0;

            foreach (PaymentRowsResolver::rows('current_acount_payment_method_sale', 'sale_id', $sale->id) as $row) {

                $amount = round($row['amount'] * $rate, 2);
                $paid += $amount;

                if ($row['kind'] === 'cheque') {
                    $debit_lines[] = ['checks_to_deposit', $amount, null, null];
                } elseif ($row['kind'] === 'retention') {
                    $debit_lines[] = ['withholdings_suffered', $amount, null, null];
                } elseif ($row['caja_id'] > 0) {
                    $debit_lines[] = ['cash', $amount, 'caja', $row['caja_id']];
                } elseif ($row['kind'] === 'cash') {
                    $debit_lines[] = ['cash', $amount, null, null];
                } else {
                    $debit_lines[] = ['collections_in_transit', $amount, null, null];
                }
            }

            // Lo que los medios de pago no cubren queda a cobrar.
            if ($total - $paid > 0.005) {
                $debit_lines[] = ['receivables', round($total - $paid, 2), null, null];
            }

            // Si los medios de pago superan el total (recargo de tarjeta), el excedente tambien es venta.
            if ($paid - $total > 0.05) {
                $total = round($paid, 2);
            }
        }

        $draft->add_line('sales', 0, $total);

        foreach ($debit_lines as $line) {
            $draft->add_line($line[0], $line[1], 0, $line[2], $line[3]);

            if (!is_null($currency_id) && $line[0] === 'receivables') {
                $draft->with_currency_on_last_line($currency_id, $rate, (float) $sale->total);
            }
        }

        if (!is_null($currency_id)) {
            // La linea de Ventas tambien guarda la moneda original.
            foreach ($draft->lines as $index => $line) {
                if ($line['role'] === 'sales') {
                    $draft->lines[$index]['currency_id'] = $currency_id;
                    $draft->lines[$index]['exchange_rate'] = $rate;
                    $draft->lines[$index]['currency_amount'] = EntryDraft::money($sale->total);
                }
            }
        }

        $cost = CostOfSalesCalculator::for_sale($sale->id, $owner_id);

        $draft->add_line('cogs', $cost, 0);
        $draft->add_line('inventory', 0, $cost);

        return $draft;
    }
}
