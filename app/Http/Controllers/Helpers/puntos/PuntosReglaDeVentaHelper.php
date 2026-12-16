<?php

namespace App\Http\Controllers\Helpers\puntos;

use App\Models\CurrentAcount;
use App\Models\PuntosReglaDeVenta;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PuntosReglaDeVentaHelper
{
    public static function capturar($sale, $sistema = null)
    {
        $sistema = $sistema ?? PuntosConfigHelper::programa_activo($sale->user_id);

        if (!PuntosConfigHelper::filtra_por_medio($sistema)
            || !$sistema->filtro_medio_de_pago_desde || !$sale->created_at
            || Carbon::parse($sale->created_at)->lt(Carbon::parse($sistema->filtro_medio_de_pago_desde))) {
            return null;
        }

        $regla = self::regla_de($sale);

        if ($regla) {
            return $regla;
        }

        $medios = [];
        foreach (PuntosConfigHelper::medios_habilitados($sistema) as $id => $puntos) {
            $medios[] = ['current_acount_payment_method_id' => $id, 'puntos_por_tramo' => $puntos];
        }

        $regla = new PuntosReglaDeVenta([
            'user_id' => $sale->user_id,
            'sale_id' => $sale->id,
            'sistema_de_puntos_id' => $sistema->id,
            'puntos_cada' => $sistema->puntos_cada,
            'puntos_por_tramo' => $sistema->puntos_por_tramo,
            'medios' => $medios,
            'porciones' => self::porciones_de_venta($sale),
        ]);
        $regla->updateTimestamps();

        // Una captura concurrente conserva la primera regla. Los reprocesos nunca cambian su tasa.
        PuntosReglaDeVenta::query()->insertOrIgnore($regla->getAttributes());

        return self::regla_de($sale);
    }

    public static function registrar_cobro_al_vender($sale, $pago, $filas)
    {
        $sistema = PuntosConfigHelper::programa_activo($sale->user_id);

        if (!PuntosConfigHelper::uso_el_filtro($sistema)) {
            return;
        }

        $regla = self::regla_de($sale) ?? self::capturar($sale, $sistema);

        if (!$regla) {
            return;
        }

        $porciones = self::filtrar_por_origen($regla, 'venta');
        foreach ($filas as $fila) {
            $porciones[] = [
                'current_acount_payment_method_id' => (int) $fila['current_acount_payment_method_id'],
                'importe' => (float) ($fila['amount_cotizado'] ?? $fila['amount']),
                'origen' => 'cobro_al_vender',
            ];
        }

        $regla->fill(['porciones' => $porciones, 'cobro_current_acount_id' => $pago->id]);
        if ($regla->isDirty()) {
            $regla->save();
        }
    }

    public static function refrescar_porciones_de_la_venta($sale)
    {
        $sistema = PuntosConfigHelper::programa_activo($sale->user_id);
        if (!PuntosConfigHelper::uso_el_filtro($sistema)) {
            return;
        }

        $regla = self::regla_de($sale);
        if (!$regla) {
            return;
        }

        $regla->porciones = array_merge(self::porciones_de_venta($sale), self::filtrar_por_origen($regla, 'cobro_al_vender'));
        if ($regla->isDirty()) {
            $regla->save();
        }
    }

    public static function regla_de($sale)
    {
        return PuntosReglaDeVenta::where('sale_id', $sale->id)->where('user_id', $sale->user_id)->first();
    }

    public static function reglas_de($sale_ids, $user_id)
    {
        return PuntosReglaDeVenta::where('user_id', $user_id)->whereIn('sale_id', $sale_ids)->get()->keyBy('sale_id');
    }

    public static function cobros_vigentes($ids)
    {
        if (!count($ids)) {
            return [];
        }

        return array_fill_keys(CurrentAcount::whereIn('id', $ids)->whereNotNull('haber')->pluck('id')->all(), true);
    }

    private static function filtrar_por_origen($regla, $origen)
    {
        return array_values(array_filter($regla->porciones ?? [], function ($porcion) use ($origen) {
            return $porcion['origen'] === $origen;
        }));
    }

    private static function porciones_de_venta($sale)
    {
        // Se lee el reparto persistido, incluso si después se borró un medio del catálogo.
        $filas = DB::table('current_acount_payment_method_sale')
            ->where('sale_id', $sale->id)
            ->orderBy('id')
            ->get(['current_acount_payment_method_id', 'amount', 'amount_cotizado']);

        $porciones = [];
        foreach ($filas as $fila) {
            $importe = (float) ($fila->amount_cotizado ?? $fila->amount);
            if ($importe > 0) {
                $porciones[] = [
                    'current_acount_payment_method_id' => (int) $fila->current_acount_payment_method_id,
                    'importe' => $importe,
                    'origen' => 'venta',
                ];
            }
        }

        return $porciones;
    }
}
