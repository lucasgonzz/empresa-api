<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use Illuminate\Support\Facades\DB;

/**
 * Asiento del cambio de estado de un CHEQUE (mision contabilidad-nucleo, b1). Solo lectura.
 *
 * - Recibido cobrado: la caja/banco elegida (`cheques.caja_id`) contra Valores a depositar.
 * - Recibido rechazado: Deudores contra Valores a depositar.
 * - Emitido propio pagado: Cheques diferidos a pagar contra la caja.
 * - Emitido propio rechazado por el proveedor: se cancela el cheque a pagar contra "Resultados no
 *   asignados" (la deuda vuelve por la nota de debito de la cuenta corriente).
 * El alta del cheque y su endoso los asienta el cobro o el pago que los trajo. Se rige por la fecha del
 * cobro o del rechazo (no por una marca de id): solo cuenta lo posterior a la activacion.
 */
class ChequeEntryGenerator
{
    /**
     * @param int $owner_id
     * @param int $id
     * @param object $settings
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    public static function build($owner_id, $id, $settings)
    {
        $cheque = DB::table('cheques')->where('id', $id)->first();

        if (is_null($cheque) || (int) $cheque->user_id !== (int) $owner_id || empty($cheque->estado_manual)) {
            return null;
        }

        $paid = $cheque->estado_manual === 'cobrado';
        $event_at = $paid ? $cheque->cobrado_en : $cheque->rechazado_en;

        if (empty($event_at) || (string) $event_at < (string) $settings->activated_at) {
            return null;
        }

        $amount = round((float) $cheque->amount, 2);
        $draft = new EntryDraft(PaymentRowsResolver::date_of($event_at), 'Cheque N° '.$cheque->numero);
        $caja_id = (int) $cheque->caja_id;

        if ($cheque->tipo === 'recibido') {

            if ($paid) {
                if ($caja_id > 0) {
                    $draft->add_line('cash', $amount, 0, 'caja', $caja_id);
                } else {
                    $draft->add_line('cash', $amount, 0);
                }
                $draft->add_line('checks_to_deposit', 0, $amount);
            } else {
                $draft->add_line('receivables', $amount, 0);
                $draft->add_line('checks_to_deposit', 0, $amount);
            }

            return $draft;
        }

        // Un cheque emitido que es la copia de un endoso no mueve plata nuestra al pagarse.
        if (!is_null($cheque->endosado_desde_cheque_id)) {
            return null;
        }

        $draft->add_line('checks_payable', $amount, 0);

        if ($paid) {
            if ($caja_id > 0) {
                $draft->add_line('cash', 0, $amount, 'caja', $caja_id);
            } else {
                $draft->add_line('cash', 0, $amount);
            }
        } else {
            $draft->add_line('current_account_adjustments', 0, $amount);
        }

        return $draft;
    }
}
