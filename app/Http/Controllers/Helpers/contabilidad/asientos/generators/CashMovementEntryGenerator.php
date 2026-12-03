<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use App\Models\MovimientoCaja;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de un MOVIMIENTO DE CAJA manual, sin documento de origen (mision contabilidad-nucleo, b1).
 * Solo lectura.
 *
 * Ingreso: la caja (debe) contra "Movimientos de caja a imputar" (haber); egreso, al reves. El pago a
 * vendedores va a Comisiones de vendedores. Los movimientos que nacen de una venta, un gasto, un
 * cobro, un pago o una transferencia NO generan asiento propio: los asienta el documento.
 */
class CashMovementEntryGenerator
{
    /**
     * @param int $owner_id
     * @param int $id
     * @param object $settings
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null
     */
    public static function build($owner_id, $id, $settings)
    {
        $movement = DB::table('movimiento_cajas')->where('id', $id)->first();

        if (is_null($movement)) {
            return null;
        }

        if (!empty($movement->sale_id) || !empty($movement->expense_id) || !empty($movement->current_acount_id) || !empty($movement->movimiento_entre_caja_id)) {
            return null;
        }

        if (in_array((int) $movement->concepto_movimiento_caja_id, [1, 2, 3, 4, 5, 7, 8, 9, 10], true)) {
            return null;
        }

        $caja = DB::table('cajas')->where('id', $movement->caja_id)->first();

        if (is_null($caja) || (int) $caja->user_id !== (int) $owner_id) {
            return null;
        }

        $income = round((float) $movement->ingreso, 2);
        $outcome = round((float) $movement->egreso, 2);

        if ($income == 0.0 && $outcome == 0.0) {
            return null;
        }

        $is_commission = (int) $movement->concepto_movimiento_caja_id === (int) MovimientoCaja::id_concepto_pago_a_vendedor();
        $counterpart = $is_commission ? 'sales_commissions' : 'cash_to_classify';

        $draft = new EntryDraft(PaymentRowsResolver::date_of($movement->created_at), 'Movimiento de caja N° '.$movement->id);

        $draft->add_line('cash', $income, 0, 'caja', $caja->id);
        $draft->add_line($counterpart, 0, $income);
        $draft->add_line($counterpart, $outcome, 0);
        $draft->add_line('cash', 0, $outcome, 'caja', $caja->id);

        return $draft;
    }
}
