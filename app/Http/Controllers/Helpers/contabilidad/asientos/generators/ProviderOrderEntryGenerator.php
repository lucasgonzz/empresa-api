<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use App\Http\Controllers\Helpers\cost_centers\CostCenterAllocationHelper;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de una COMPRA (mision contabilidad-nucleo, b1). Solo lectura.
 *
 * Mercaderias (debe) contra Proveedores (haber) por el total de la compra. Si la compra no genero
 * cuenta corriente, el haber va a "Movimientos de caja a imputar" para que el contador lo clasifique.
 * El IVA y las percepciones los saca de Mercaderias la factura de compra.
 */
class ProviderOrderEntryGenerator
{
    /**
     * @param int $owner_id
     * @param int $id
     * @param object $settings
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     *
     * @throws \DomainException  Si esta en dolares y no hay cotizacion.
     */
    public static function build($owner_id, $id, $settings)
    {
        $order = DB::table('provider_orders')->where('id', $id)->first();

        if (is_null($order) || (int) $order->user_id !== (int) $owner_id || (float) $order->total == 0.0) {
            return null;
        }

        $number = PaymentRowsResolver::number_of($order);

        // Importaciones (d3): la compra que genero un despacho se asienta en "Mercaderia en transito" (no en
        // Mercaderias, que recibe la liquidacion) y con la cotizacion del despacho. Una compra sin `import_dispatch_id`
        // sigue exactamente igual (mismo rol, misma cotizacion, mismo hash).
        $dispatch_rate = null;
        $inventory_role = 'inventory';

        if (isset($order->import_dispatch_id) && !empty($order->import_dispatch_id)) {

            $inventory_role = 'goods_in_transit';
            $dispatch_rate = DB::table('import_dispatches')->where('id', $order->import_dispatch_id)->value('exchange_rate');
        }

        $rate = PaymentRowsResolver::document_rate($order->moneda_id, $dispatch_rate, $owner_id, $order->created_at);

        if (is_null($rate)) {
            throw new \DomainException('La compra N° '.$number.' está en dólares y no hay una cotización del dólar registrada a su fecha');
        }

        $total = round((float) $order->total * $rate, 2);

        $draft = new EntryDraft(PaymentRowsResolver::date_of($order->created_at), 'Compra N° '.$number);

        $cost_center_parts = (isset($order->cost_center_allocated) && (int) $order->cost_center_allocated === 1)
            ? CostCenterAllocationHelper::split($total, CostCenterAllocationHelper::shares('provider_order', $order->id))
            : [];

        if (count($cost_center_parts) > 0) {

            // Centros de costo (d1): Mercaderias se abre por centro; Proveedores queda entera, sin centro.
            foreach ($cost_center_parts as $part) {
                $draft->add_line('inventory', $part['amount'], 0, null, null, $part['cost_center_id']);
            }

        } else {
            $draft->add_line($inventory_role, $total, 0);
        }
        if ((int) $order->generate_current_acount === 1) {

            // En moneda extranjera la linea referencia la cuenta corriente y guarda moneda y cotizacion:
            // con eso se valua la deuda viva al pagar (diferencias de cambio).
            $credit_account_id = ((int) $order->moneda_id > 1)
                ? DB::table('current_acounts')->where('provider_order_id', $order->id)->value('credit_account_id')
                : null;

            $draft->add_line('payables', 0, $total, $credit_account_id ? 'credit_account' : null, $credit_account_id ? $credit_account_id : null);

            if ((int) $order->moneda_id > 1) {
                $draft->with_currency_on_last_line((int) $order->moneda_id, $rate, (float) $order->total);
            }
        } else {
            $draft->add_line('cash_to_classify', 0, $total);
        }

        return $draft;
    }
}
