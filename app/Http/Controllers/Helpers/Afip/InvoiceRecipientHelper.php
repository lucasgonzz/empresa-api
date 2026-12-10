<?php

namespace App\Http\Controllers\Helpers\Afip;

use App\Models\Client;
use App\Models\IvaCondition;

/**
 * Receptor fiscal de una factura: el cliente de la venta o, cuando se facturó a un tercero (misión
 * facturar-a-terceros), el tercero cuya FOTO guardó el comprobante.
 *
 * Es el único lugar que decide «a quién se le factura»: envuelve a `AfipSolicitarCaeHelper::get_doc_client()` y a
 * `CondicionIvaReceptorHelper` SIN modificarlos. Regla: el comprobante es a un tercero si y sólo si
 * `afip_tickets.receptor_doc_type` no es nulo. Sin tercero, todo devuelve exactamente lo que devolvían esas
 * clases antes (mismo array, mismo objeto), así que facturar al cliente queda idéntico.
 *
 * La foto vive en el ticket: `cuit_cliente` (número, sólo dígitos), `iva_cliente` (nombre de la condición),
 * `receptor_doc_type`, `receptor_name`, `receptor_address` y `billing_third_party_id`. Editar o borrar el tercero
 * de la lista no cambia lo ya emitido.
 */
class InvoiceRecipientHelper
{
    /**
     * Claves de la foto del receptor en `afip_tickets`.
     *
     * @var array
     */
    const SNAPSHOT_KEYS = [
        'billing_third_party_id', 'cuit_cliente', 'iva_cliente', 'receptor_doc_type', 'receptor_name', 'receptor_address',
    ];

    /**
     * Indica si el comprobante se emitió a un tercero.
     *
     * @param \App\Models\AfipTicket|null $afip_ticket
     * @return bool
     */
    public static function has_third_party($afip_ticket)
    {
        return !is_null($afip_ticket) && trim((string) $afip_ticket->receptor_doc_type) !== '';
    }

    /**
     * Foto del receptor que se guarda en el ticket al emitir una factura a un tercero.
     *
     * @param \App\Models\BillingThirdParty $third_party
     * @return array Claves `SNAPSHOT_KEYS`.
     */
    public static function snapshot_from_third_party($third_party)
    {
        // Nombre de la condición frente al IVA del tercero ('' si no se puede resolver).
        $iva_condition = IvaCondition::find($third_party->iva_condition_id);

        return [
            'billing_third_party_id' => $third_party->id,
            'cuit_cliente'           => preg_replace('/\D/', '', (string) $third_party->doc_number),
            'iva_cliente'            => is_null($iva_condition) ? '' : $iva_condition->name,
            'receptor_doc_type'      => (string) $third_party->doc_type,
            'receptor_name'          => $third_party->name,
            'receptor_address'       => $third_party->address,
        ];
    }

    /**
     * Foto del receptor de una factura ya emitida, para copiarla a su nota de crédito. Con una factura sin
     * tercero no se llama (se chequea con `has_third_party()`).
     *
     * @param \App\Models\AfipTicket $factura Ticket de la factura que se anula.
     * @return array Claves `SNAPSHOT_KEYS`.
     */
    public static function snapshot_from_invoice($factura)
    {
        $snapshot = [];

        foreach (self::SNAPSHOT_KEYS as $key) {
            $snapshot[$key] = $factura->{$key};
        }

        return $snapshot;
    }

    /**
     * Documento del receptor que viaja a ARCA (y con el que se compara lo que ARCA tiene registrado).
     *
     * @param \App\Models\AfipTicket|null $afip_ticket Ticket de la factura.
     * @param \App\Models\Sale $sale Venta del ticket.
     * @return array `['doc_client' => string, 'doc_type' => int|string]`; sin tercero, lo de `get_doc_client()`.
     */
    public static function document_for($afip_ticket, $sale)
    {
        if (!self::has_third_party($afip_ticket)) {
            return AfipSolicitarCaeHelper::get_doc_client($sale);
        }

        return [
            'doc_client' => preg_replace('/\D/', '', (string) $afip_ticket->cuit_cliente),
            'doc_type'   => (int) $afip_ticket->receptor_doc_type,
        ];
    }

    /**
     * Condición frente al IVA del receptor que viaja a ARCA para esta clase de comprobante.
     *
     * @param \App\Models\AfipTicket|null $afip_ticket Ticket de la factura.
     * @param \App\Models\Sale $sale Venta del ticket.
     * @param int|string|null $cbte_tipo Código de ARCA del comprobante que se emite (en una NC, el de la NC).
     * @return int Id de condición IVA del receptor; sin tercero, lo de `get_iva_receptor()`.
     */
    public static function iva_receptor_for($afip_ticket, $sale, $cbte_tipo)
    {
        if (!self::has_third_party($afip_ticket)) {
            return CondicionIvaReceptorHelper::get_iva_receptor($sale, $cbte_tipo);
        }

        return CondicionIvaReceptorHelper::conciliar_con_la_clase(
            CondicionIvaReceptorHelper::condicion_segun_el_nombre($afip_ticket->iva_cliente),
            $cbte_tipo
        );
    }

    /**
     * Cliente que imprimen los PDF en el bloque del receptor.
     *
     * Con tercero devuelve un `Client` EN MEMORIA (nunca se guarda) armado con la foto del ticket: nombre,
     * domicilio, `cuit` (80/86) o `dni` (96) y la condición IVA. Sin tercero devuelve `$sale->client` tal cual
     * (el mismo objeto de siempre, incluido null).
     *
     * @param \App\Models\AfipTicket|null $afip_ticket Ticket del comprobante que se imprime.
     * @param \App\Models\Sale|null $sale Venta (puede ser null en una nota de crédito que sólo tiene el ticket).
     * @return \App\Models\Client|null
     */
    public static function printable_client($afip_ticket, $sale)
    {
        if (!self::has_third_party($afip_ticket)) {
            return is_null($sale) ? null : $sale->client;
        }

        // Documento de la foto: va en `cuit` para CUIT y CUIL y en `dni` para DNI.
        $document = preg_replace('/\D/', '', (string) $afip_ticket->cuit_cliente);

        $client = new Client();
        $client->name = $afip_ticket->receptor_name;
        $client->address = $afip_ticket->receptor_address;

        if ((int) $afip_ticket->receptor_doc_type === 96) {
            $client->dni = $document;
        } else {
            $client->cuit = $document;
        }

        // Condición IVA: la del catálogo si existe, o una en memoria con el nombre de la foto.
        $iva_name = (string) $afip_ticket->iva_cliente;
        $iva_condition = $iva_name === '' ? null : IvaCondition::where('name', $iva_name)->first();

        if ($iva_name !== '' && is_null($iva_condition)) {
            $iva_condition = new IvaCondition(['name' => $iva_name]);
        }

        $client->setRelation('iva_condition', $iva_condition);

        return $client;
    }
}
