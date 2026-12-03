<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de una CORRIDA de amortizacion de bienes de uso (mision bienes-de-uso, d2). Solo lectura.
 *
 * Un asiento por corrida, con un renglon al debe (Amortizaciones de bienes de uso) y uno al haber
 * (Amortizaciones acumuladas) por rubro, referenciados al rubro para que use las cuentas propias del rubro si las
 * tiene. Devuelve null (el motor revierte lo vigente) si la corrida no existe o suma cero, si su fecha es anterior
 * a la activacion de la contabilidad (la amortizacion previa va en los saldos iniciales: este tipo no tiene marca
 * de agua, se filtra aca) o si su fecha todavia no llego (corrida anual sin cerrar el ejercicio). Como esa corrida no
 * se vuelve a pedir sola, la conciliacion nocturna y el comando `bienes-uso:amortizar` la reencolan cuando pasa.
 */
class FixedAssetDepreciationEntryGenerator
{
    /**
     * Arma lo que se espera asentar para la corrida.
     *
     * @param int $owner_id
     * @param int $id  Id de la corrida.
     * @param object $settings  Configuracion contable del dueño.
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null  null = sin asiento.
     */
    public static function build($owner_id, $id, $settings)
    {
        $run = DB::table('fixed_asset_depreciation_runs')->where('id', $id)->first();

        if (is_null($run) || (int) $run->user_id !== (int) $owner_id) {
            return null;
        }

        $date = substr((string) $run->entry_date, 0, 10);

        if (!empty($settings->start_date) && $date < substr((string) $settings->start_date, 0, 10)) {
            return null;
        }

        if ($date > Carbon::now()->format('Y-m-d')) {
            return null;
        }

        $query = DB::table('fixed_asset_depreciations as d')
            ->join('fixed_assets as a', 'a.id', '=', 'd.fixed_asset_id')
            ->where('d.fixed_asset_depreciation_run_id', $run->id);

        // Una corrida anual puede traer cuotas de antes de la activacion (la amortizacion previa va en los saldos
        // iniciales): solo suman las cuotas cuyo mes es >= al mes de inicio de la contabilidad (por cuota, no por
        // la fecha de la corrida).
        if (!empty($settings->start_date)) {
            $query->where('d.period', '>=', substr((string) $settings->start_date, 0, 7));
        }

        $rows = $query
            ->groupBy('a.fixed_asset_category_id')
            ->orderBy('a.fixed_asset_category_id')
            ->selectRaw('a.fixed_asset_category_id as category_id, SUM(d.amount) as total')
            ->get();

        $draft = new EntryDraft($date, 'Amortización de bienes de uso '.Carbon::parse($date)->format('m/Y'));

        foreach ($rows as $row) {

            $amount = round((float) $row->total, 2);

            if ($amount <= 0) {
                continue;
            }

            $draft->add_line('depreciation_expense', $amount, 0, 'fixed_asset_category', $row->category_id);
            $draft->add_line('accumulated_depreciation', 0, $amount, 'fixed_asset_category', $row->category_id);
        }

        return $draft;
    }
}
