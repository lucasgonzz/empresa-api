<?php

namespace App\Http\Controllers\Helpers\fixed_assets;

use Carbon\Carbon;

/**
 * Calculo lineal de la amortizacion de un bien de uso (mision bienes-de-uso, d2). Puro: no toca la base.
 *
 * Convencion (plan §2.1-3): se amortiza el mes de alta COMPLETO y NO el mes de baja. Cuota mensual =
 * round((origen - residual) / vida, 2); el ULTIMO mes de la vida util lleva la diferencia para que el total sea
 * exacto. Terminada la vida util no hay mas cuotas.
 *
 * `$asset` es un `FixedAsset` o cualquier objeto con `acquired_at`, `origin_value`, `useful_life_months`,
 * `residual_value` y `disposed_at`.
 */
class FixedAssetDepreciationCalculator
{
    /**
     * Cuota mensual lineal.
     *
     * @param float|string $origin_value
     * @param float|string $residual_value
     * @param int|string $useful_life_months
     * @return float  0 si la vida util no es valida.
     */
    public static function monthly_amount($origin_value, $residual_value, $useful_life_months)
    {
        $life = (int) $useful_life_months;

        if ($life < 1) {
            return 0.0;
        }

        return round(((float) $origin_value - (float) $residual_value) / $life, 2);
    }

    /**
     * Cronograma completo del bien: periodo 'AAAA-MM' => importe, desde el mes de alta, cortado por la vida util
     * y por la baja.
     *
     * @param object $asset
     * @return array
     */
    public static function schedule($asset)
    {
        $life = (int) $asset->useful_life_months;

        if ($life < 1) {
            return [];
        }

        $monthly = self::monthly_amount($asset->origin_value, $asset->residual_value, $life);
        $total = round((float) $asset->origin_value - (float) $asset->residual_value, 2);
        $first = Carbon::createFromFormat('Y-m-d', substr((string) $asset->acquired_at, 0, 7).'-01')->startOfDay();

        // El mes de baja no se amortiza: se corta en el primer periodo >= mes de baja.
        $disposed_period = empty($asset->disposed_at) ? null : substr((string) $asset->disposed_at, 0, 7);

        $result = [];

        for ($i = 0; $i < $life; $i++) {

            $period = $first->copy()->addMonthsNoOverflow($i)->format('Y-m');

            if (!is_null($disposed_period) && $period >= $disposed_period) {
                break;
            }

            $result[$period] = ($i === $life - 1) ? round($total - $monthly * ($life - 1), 2) : $monthly;
        }

        return $result;
    }

    /**
     * Amortizacion acumulada hasta un mes (inclusive).
     *
     * @param object $asset
     * @param string $period  'AAAA-MM'.
     * @return float
     */
    public static function accumulated_until($asset, $period)
    {
        $sum = 0.0;

        foreach (self::schedule($asset) as $key => $amount) {

            if ($key <= $period) {
                $sum += $amount;
            }
        }

        return round($sum, 2);
    }
}
