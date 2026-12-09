<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de un REMITO (mision remitos-entregas, a3a). Solo lectura.
 *
 * Solo la MUESTRA tiene asiento propio: Muestras sin cargo (debe) contra Mercaderias (haber) por lo que
 * costaba lo que salio (cantidad x costo unitario de cada renglon, la foto que dejo el remito al
 * emitirse), fechado en el remito. La entrega de una venta NO es un documento contable propio: su
 * costo lo asienta la venta (`SaleEntryGenerator` lo calcula por lo remitido). Un remito anulado o de
 * costo cero devuelve null y el motor revierte el asiento vigente con un contraasiento.
 */
class DeliveryNoteEntryGenerator
{
    /**
     * Arma lo que se espera asentar para el remito.
     *
     * @param int $owner_id
     * @param int $id
     * @param object $settings  Configuracion contable del dueño.
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null  null = sin asiento.
     */
    public static function build($owner_id, $id, $settings)
    {
        $note = DB::table('delivery_notes')->where('id', $id)->first();

        if (is_null($note) || (int) $note->user_id !== (int) $owner_id) {
            return null;
        }

        if ($note->type !== 'sample' || !is_null($note->annulled_at)) {
            return null;
        }

        $cost = round((float) DB::table('delivery_note_items')
            ->where('delivery_note_id', $note->id)
            ->selectRaw('COALESCE(SUM(amount * COALESCE(unit_cost, 0)), 0) as cost')
            ->value('cost'), 2);

        if ($cost <= 0) {
            return null;
        }

        $draft = new EntryDraft(PaymentRowsResolver::date_of($note->created_at), 'Remito de muestra N° '.PaymentRowsResolver::number_of($note));

        $draft->add_line('samples', $cost, 0);
        $draft->add_line('inventory', 0, $cost);

        return $draft;
    }
}
