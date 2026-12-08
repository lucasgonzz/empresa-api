<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de LIQUIDACION de un despacho de importacion (mision importaciones-despachos, d3). Solo lectura.
 *
 * Debe: Mercaderias por el costo total puesto. Haber: Mercaderia en transito. Con el asiento de la compra (FOB por el
 * tipo de cambio) y el de registro (gastos), la cuenta de transito queda en cero. Fechado en la fecha de liquidacion.
 * Devuelve null (el motor revierte lo vigente) si la liquidacion ya no existe (se deshizo), es de otro dueño, suma cero
 * o es anterior a la activacion de la contabilidad.
 */
class ImportDispatchSettlementEntryGenerator
{
    /**
     * Arma lo que se espera asentar para la liquidacion.
     *
     * @param int $owner_id
     * @param int $id  Id de la liquidacion.
     * @param object $settings  Configuracion contable del dueño.
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null  null = sin asiento.
     */
    public static function build($owner_id, $id, $settings)
    {
        $settlement = DB::table('import_dispatch_settlements')->where('id', $id)->first();

        if (is_null($settlement) || (int) $settlement->user_id !== (int) $owner_id) {
            return null;
        }

        $date = substr((string) $settlement->settled_at, 0, 10);

        if (!empty($settings->start_date) && $date < substr((string) $settings->start_date, 0, 10)) {
            return null;
        }

        $number = DB::table('import_dispatches')->where('id', $settlement->import_dispatch_id)->value('number');

        $total = round((float) $settlement->total_cost, 2);

        $draft = new EntryDraft($date, 'Liquidación del despacho de importación N° '.$number);

        $draft->add_line('inventory', $total, 0);
        $draft->add_line('goods_in_transit', 0, $total);

        return $draft;
    }
}
