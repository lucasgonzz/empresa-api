<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\import_dispatches\ImportDispatchAllocationCalculator;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de REGISTRO de los gastos de un despacho de importacion (mision importaciones-despachos, d3). Solo lectura.
 *
 * Debe: Mercaderia en transito por los gastos que son costo (el neto y, si la cuenta no recupera IVA, el IVA), IVA
 * credito fiscal de importacion (si la cuenta lo recupera) y las percepciones de IVA, de Ganancias y de IIBB (siempre
 * credito). Haber: Movimientos de caja a imputar, porque los gastos NO generan deuda en una cuenta corriente: el pago
 * al despachante o a la aduana se registra como egreso de caja a imputar y lo netea. Fechado en la fecha del despacho.
 *
 * La compra al proveedor (FOB) la asienta `ProviderOrderEntryGenerator` en la misma cuenta de transito; la liquidacion
 * la pasa a Mercaderias. Devuelve null (el motor revierte lo vigente) si el despacho no existe, es de otro dueño, no
 * tiene gastos o es anterior a la activacion de la contabilidad.
 */
class ImportDispatchEntryGenerator
{
    /**
     * Arma lo que se espera asentar para el registro del despacho.
     *
     * @param int $owner_id
     * @param int $id  Id del despacho.
     * @param object $settings  Configuracion contable del dueño.
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null  null = sin asiento.
     */
    public static function build($owner_id, $id, $settings)
    {
        $dispatch = DB::table('import_dispatches')->where('id', $id)->first();

        if (is_null($dispatch) || (int) $dispatch->user_id !== (int) $owner_id) {
            return null;
        }

        $date = substr((string) $dispatch->dispatch_date, 0, 10);

        if (!empty($settings->start_date) && $date < substr((string) $settings->start_date, 0, 10)) {
            return null;
        }

        $costs = DB::table('import_dispatch_costs')->where('import_dispatch_id', $dispatch->id)->where('user_id', $owner_id)->orderBy('id')->get()->map(function ($row) {
            return (array) $row;
        })->all();

        if (count($costs) === 0) {
            return null;
        }

        // Una cuenta que NO recupera IVA lleva el IVA al costo y no genera credito de IVA de importacion.
        $vat_is_cost = !ArticlePricesHelper::el_iva_participa_del_precio(User::find($owner_id));

        $summary = ImportDispatchAllocationCalculator::summarize_costs(
            ['moneda_id' => $dispatch->moneda_id, 'exchange_rate' => $dispatch->exchange_rate],
            $costs,
            $vat_is_cost
        );

        $credits = $summary['credits'];

        $draft = new EntryDraft($date, 'Gastos del despacho de importación N° '.$dispatch->number);

        $draft->add_line('goods_in_transit', $summary['cost_to_allocate'], 0);
        $draft->add_line('import_vat', $credits['vat'], 0);
        $draft->add_line('import_vat_perceptions', $credits['vat_perception'], 0);
        $draft->add_line('income_tax_perceptions', $credits['income_tax_perception'], 0);
        $draft->add_line('import_iibb_perceptions', $credits['iibb_perception'], 0);

        // Contrapartida: el pago de los gastos se registra como egreso de caja a imputar.
        $total = $summary['cost_to_allocate'] + $credits['vat'] + $credits['vat_perception'] + $credits['income_tax_perception'] + $credits['iibb_perception'];

        $draft->add_line('cash_to_classify', 0, round($total, 2));

        return $draft;
    }
}
