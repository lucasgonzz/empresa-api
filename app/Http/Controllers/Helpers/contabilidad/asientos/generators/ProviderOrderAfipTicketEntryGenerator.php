<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use App\Http\Controllers\Helpers\cost_centers\CostCenterAllocationHelper;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de una FACTURA DE COMPRA (mision contabilidad-nucleo, b1). Solo lectura.
 *
 * Saca de Mercaderias el IVA credito fiscal y las percepciones de IVA y de IIBB sufridas, fechado en
 * la emision de la factura (`issued_at`): asi coincide con el libro de IVA compras. Solo si la
 * compra todavia existe y no es anterior a la activacion.
 */
class ProviderOrderAfipTicketEntryGenerator
{
    /**
     * @param int $owner_id
     * @param int $id
     * @param object $settings
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    public static function build($owner_id, $id, $settings)
    {
        $ticket = DB::table('provider_order_afip_tickets')->where('id', $id)->first();

        if (is_null($ticket) || is_null($ticket->total_iva)) {
            return null;
        }

        $order = DB::table('provider_orders')->where('id', $ticket->provider_order_id)->first();

        if (is_null($order) || (int) $order->user_id !== (int) $owner_id) {
            return null;
        }

        $marks = is_array($settings->watermarks) ? $settings->watermarks : [];

        if ((int) $order->id <= (isset($marks['provider_orders']) ? (int) $marks['provider_orders'] : 0)) {
            return null;
        }

        $rate = PaymentRowsResolver::document_rate($order->moneda_id, null, $owner_id, PaymentRowsResolver::date_of($ticket->issued_at, $ticket->created_at));

        if (is_null($rate)) {
            throw new \DomainException('La factura de compra N° '.$ticket->id.' está en dólares y no hay una cotización del dólar registrada a su fecha');
        }

        $vat = round((float) $ticket->total_iva * $rate, 2);
        $vat_perception = round((float) $ticket->percepcion_iva * $rate, 2);
        $iibb_perception = round((float) $ticket->percepcion_iibb * $rate, 2);

        $draft = new EntryDraft(
            PaymentRowsResolver::date_of($ticket->issued_at, $ticket->created_at),
            'Factura de compra '.(!empty($ticket->code) ? $ticket->code : 'N° '.$ticket->id)
        );
        $draft->label = 'Factura de compra N° '.$ticket->id;

        $draft->add_line('vat_input', $vat, 0);
        $draft->add_line('vat_perceptions', $vat_perception, 0);
        $draft->add_line('iibb_perceptions', $iibb_perception, 0);

        $inventory_out = round($vat + $vat_perception + $iibb_perception, 2);

        $cost_center_parts = (isset($order->cost_center_allocated) && (int) $order->cost_center_allocated === 1)
            ? CostCenterAllocationHelper::split($inventory_out, CostCenterAllocationHelper::shares('provider_order', $order->id))
            : [];

        if (count($cost_center_parts) > 0) {

            // Centros de costo (d1): lo que sale de Mercaderias (IVA y percepciones) se abre con los mismos shares de la compra.
            foreach ($cost_center_parts as $part) {
                $draft->add_line('inventory', 0, $part['amount'], null, null, $part['cost_center_id']);
            }

        } else {
            $draft->add_line('inventory', 0, $vat + $vat_perception + $iibb_perception);
        }

        return $draft;
    }
}
