<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use App\Http\Controllers\Helpers\cost_centers\CostCenterAllocationHelper;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de un GASTO (mision contabilidad-nucleo, b1). Solo lectura.
 *
 * Debe: la subcuenta del concepto de gasto por el neto y el IVA credito fiscal por el IVA. Haber: un
 * renglon por cada medio de pago del gasto (caja, cheque propio a pagar, cheque endosado de la
 * cartera). Sin medios de pago, todo a Caja. Si no balancea, el servicio lo informa como error
 * visible (o agrega una diferencia de redondeo de hasta 5 centavos).
 */
class ExpenseEntryGenerator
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
        $expense = DB::table('expenses')->where('id', $id)->first();

        if (is_null($expense) || (int) $expense->user_id !== (int) $owner_id) {
            return null;
        }

        $number = PaymentRowsResolver::number_of($expense);
        $rate = PaymentRowsResolver::document_rate($expense->moneda_id, null, $owner_id, $expense->created_at);

        if (is_null($rate)) {
            throw new \DomainException('El gasto N° '.$number.' está en dólares y no hay una cotización del dólar registrada a su fecha');
        }

        $amount = round((float) $expense->amount * $rate, 2);
        $vat = round((float) $expense->importe_iva * $rate, 2);

        if ($amount == 0.0) {
            return null;
        }

        $draft = new EntryDraft(PaymentRowsResolver::date_of($expense->created_at), 'Gasto N° '.$number);

        // Centros de costo (d1): la guarda es la bandera de la fila que ya se leyo; sin ella no se consulta nada.
        $concept_type = (!is_null($expense->expense_concept_id) && (int) $expense->expense_concept_id > 0) ? 'expense_concept' : null;
        $concept_id = is_null($concept_type) ? null : $expense->expense_concept_id;

        $cost_center_parts = (isset($expense->cost_center_allocated) && (int) $expense->cost_center_allocated === 1)
            ? CostCenterAllocationHelper::split($amount - $vat, CostCenterAllocationHelper::shares('expense', $expense->id))
            : [];

        if (count($cost_center_parts) > 0) {

            // El neto del gasto se abre en una linea por centro; el IVA y los medios de pago quedan sin centro.
            foreach ($cost_center_parts as $part) {
                $draft->add_line('expenses', $part['amount'], 0, $concept_type, $concept_id, $part['cost_center_id']);
            }

        } elseif (!is_null($concept_type)) {
            $draft->add_line('expenses', $amount - $vat, 0, 'expense_concept', $expense->expense_concept_id);
        } else {
            $draft->add_line('expenses', $amount - $vat, 0);
        }

        $draft->add_line('vat_input', $vat, 0);

        $rows = PaymentRowsResolver::rows('expense_current_acount_payment_method', 'expense_id', $expense->id, $expense->moneda_id, $rate);

        if (count($rows) === 0) {
            $draft->add_line('cash', 0, $amount);
            return $draft;
        }

        // Cheques del gasto, en orden: el propio va a "a pagar", el endosado sale de la cartera.
        $cheques = DB::table('cheques')->where('expense_id', $expense->id)->orderBy('id')->get()->all();

        foreach ($rows as $row) {

            // La fila ya viene en pesos.
            $value = $row['amount'];

            if ($row['kind'] === 'cheque') {

                $cheque = array_shift($cheques);
                $endorsed = !is_null($cheque) && !is_null($cheque->endosado_desde_cheque_id);

                $draft->add_line($endorsed ? 'checks_to_deposit' : 'checks_payable', 0, $value);

            } elseif ($row['caja_id'] > 0) {
                $draft->add_line('cash', 0, $value, 'caja', $row['caja_id']);
            } else {
                $draft->add_line('cash', 0, $value);
            }
        }

        return $draft;
    }
}
