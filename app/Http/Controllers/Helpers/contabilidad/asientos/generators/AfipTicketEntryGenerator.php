<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de un COMPROBANTE autorizado por ARCA (mision contabilidad-nucleo, b1). Solo lectura.
 *
 * Factura: Ventas (debe) contra IVA debito fiscal (haber) por el IVA. Nota de credito: al reves. Va
 * fechado en la emision del comprobante, asi el saldo de IVA debito coincide con el libro de IVA. Se
 * ignora si la venta (o la nota de credito) madre es anterior a la activacion.
 */
class AfipTicketEntryGenerator
{
    /**
     * @param int $owner_id
     * @param int $id
     * @param object $settings
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    public static function build($owner_id, $id, $settings)
    {
        $ticket = DB::table('afip_tickets')->where('id', $id)->whereNull('deleted_at')->first();

        if (is_null($ticket) || $ticket->resultado !== 'A' || (float) $ticket->importe_iva <= 0) {
            return null;
        }

        $marks = is_array($settings->watermarks) ? $settings->watermarks : [];

        if (!is_null($ticket->nota_credito_id) && (int) $ticket->nota_credito_id > 0) {

            $parent = DB::table('current_acounts')->where('id', $ticket->nota_credito_id)->first();
            $parent_mark = isset($marks['current_acounts']) ? (int) $marks['current_acounts'] : 0;
            $is_credit_note = true;

        } elseif (!is_null($ticket->sale_id) && (int) $ticket->sale_id > 0) {

            $parent = DB::table('sales')->where('id', $ticket->sale_id)->first();
            $parent_mark = isset($marks['sales']) ? (int) $marks['sales'] : 0;
            $is_credit_note = false;

        } else {
            return null;
        }

        if (is_null($parent) || (int) $parent->user_id !== (int) $owner_id || (int) $parent->id <= $parent_mark) {
            return null;
        }

        $date = PaymentRowsResolver::date_of($ticket->afip_fecha_emision, $ticket->created_at);

        // El IVA del comprobante viene en la moneda del comprobante (ARCA se informa con MonCotiz 1): se
        // pasa a pesos con la cotizacion de la venta, o la registrada a la fecha de emision.
        if ($is_credit_note) {
            $origin_sale = !empty($ticket->sale_nota_credito_id) ? DB::table('sales')->where('id', $ticket->sale_nota_credito_id)->first() : null;
            $currency_id = is_null($origin_sale)
                ? DB::table('credit_accounts')->where('id', $parent->credit_account_id)->value('moneda_id')
                : $origin_sale->moneda_id;
            $document_rate = is_null($origin_sale) ? null : $origin_sale->valor_dolar;
        } else {
            $currency_id = $parent->moneda_id;
            $document_rate = $parent->valor_dolar;
        }

        $rate = PaymentRowsResolver::document_rate($currency_id, $document_rate, $owner_id, $date);

        if (is_null($rate)) {
            throw new \DomainException('El comprobante N° '.$ticket->id.' está en dólares y no hay una cotización del dólar registrada a su fecha');
        }

        $number = trim(
            (!empty($ticket->punto_venta) ? str_pad((string) $ticket->punto_venta, 4, '0', STR_PAD_LEFT).'-' : '')
            .str_pad((string) $ticket->cbte_numero, 8, '0', STR_PAD_LEFT)
        );
        $letter = !empty($ticket->cbte_letra) ? $ticket->cbte_letra : '';
        $name = $is_credit_note ? 'Nota de crédito' : 'Factura';

        $draft = new EntryDraft(
            $date,
            trim($name.' '.$letter).' N° '.$number
        );

        $iva = round((float) $ticket->importe_iva * $rate, 2);

        if ($is_credit_note) {
            $draft->add_line('vat_output', $iva, 0);
            $draft->add_line('sales', 0, $iva);
        } else {
            $draft->add_line('sales', $iva, 0);
            $draft->add_line('vat_output', 0, $iva);
        }

        return $draft;
    }
}
