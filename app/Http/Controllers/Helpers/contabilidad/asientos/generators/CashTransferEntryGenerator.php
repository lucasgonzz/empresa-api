<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de un MOVIMIENTO ENTRE CAJAS (mision contabilidad-nucleo, b1). Solo lectura.
 *
 * Caja destino (debe) contra caja origen (haber). Los dos movimientos de caja que deja la
 * transferencia no generan otro asiento.
 */
class CashTransferEntryGenerator
{
    /**
     * @param int $owner_id
     * @param int $id
     * @param object $settings
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    public static function build($owner_id, $id, $settings)
    {
        $transfer = DB::table('movimiento_entre_cajas')->where('id', $id)->first();

        if (is_null($transfer) || (int) $transfer->user_id !== (int) $owner_id || (float) $transfer->amount == 0.0) {
            return null;
        }

        $amount = round((float) $transfer->amount, 2);

        $draft = new EntryDraft(PaymentRowsResolver::date_of($transfer->created_at), 'Movimiento entre cajas N° '.PaymentRowsResolver::number_of($transfer));

        $draft->add_line('cash', $amount, 0, 'caja', $transfer->to_caja_id);
        $draft->add_line('cash', 0, $amount, 'caja', $transfer->from_caja_id);

        return $draft;
    }
}
