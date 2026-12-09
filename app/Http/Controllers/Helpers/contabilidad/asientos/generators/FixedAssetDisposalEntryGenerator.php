<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de la BAJA o VENTA de un bien de uso (mision bienes-de-uso, d2). Solo lectura.
 *
 * Debe: Amortizaciones acumuladas (la suma de las cuotas del bien), Deudores por venta de bienes de uso (el
 * precio, si fue venta) y, si hubo perdida, Resultado por venta o baja. Haber: Bienes de uso (valor de origen) y,
 * si hubo ganancia, Resultado por venta o baja. Fechado en la fecha de baja. Devuelve null (el motor revierte lo
 * vigente) si el bien no existe, no esta dado de baja (anulacion de la baja o borrado) o la baja es anterior a la
 * activacion de la contabilidad.
 */
class FixedAssetDisposalEntryGenerator
{
    /**
     * Arma lo que se espera asentar para la baja del bien.
     *
     * @param int $owner_id
     * @param int $id  Id del bien.
     * @param object $settings  Configuracion contable del dueño.
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null  null = sin asiento.
     */
    public static function build($owner_id, $id, $settings)
    {
        $asset = DB::table('fixed_assets')->where('id', $id)->first();

        if (is_null($asset) || (int) $asset->user_id !== (int) $owner_id || empty($asset->disposed_at)) {
            return null;
        }

        $date = substr((string) $asset->disposed_at, 0, 10);

        if (!empty($settings->start_date) && $date < substr((string) $settings->start_date, 0, 10)) {
            return null;
        }

        $accumulated = round((float) DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset->id)->sum('amount'), 2);
        $origin = round((float) $asset->origin_value, 2);
        $is_sale = $asset->disposal_type === 'sale';
        $price = $is_sale ? round((float) $asset->disposal_price, 2) : 0.0;

        // Resultado = precio - valor de libro (negativo = perdida).
        $result = round($price - ($origin - $accumulated), 2);

        $category = $asset->fixed_asset_category_id;

        $draft = new EntryDraft($date, ($is_sale ? 'Venta' : 'Baja').' de bien de uso: '.$asset->name);

        $draft->add_line('accumulated_depreciation', $accumulated, 0, 'fixed_asset_category', $category);
        $draft->add_line('fixed_asset_sale_receivable', $price, 0);
        $draft->add_line('fixed_asset_disposal_result', $result < 0 ? abs($result) : 0, $result > 0 ? $result : 0);
        $draft->add_line('fixed_assets', 0, $origin, 'fixed_asset_category', $category);

        return $draft;
    }
}
