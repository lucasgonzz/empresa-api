<?php

namespace App\Http\Controllers\Helpers\PdfDocument;

use App\Models\User;

/**
 * Precio unitario con el descuento del renglón en los PDF (misión soporte-t205-m77).
 *
 * Reúne en un solo lugar (1) la decisión por negocio: ¿el dueño prendió la opción
 * `users.pdf_unit_price_with_line_discount`?, y (2) la fórmula: unitario de hoy menos el porcentaje de
 * descuento del propio renglón. Sin estado: la opción se lee en cada llamada, nunca se cachea por proceso.
 */
class LineDiscountUnitPriceHelper
{
    /**
     * ¿El negocio dueño del documento prendió la opción?
     *
     * @param  int|string|null  $user_id  Usuario dueño del documento (si es empleado se sube a su dueño).
     * @return bool  false si la opción está apagada, si el usuario no existe o si algo falla.
     */
    public static function enabled_for_user($user_id): bool
    {
        try {
            // Usuario del documento; si es empleado, se resuelve su dueño (la opción vive en la fila del dueño).
            $business_user = User::find($user_id);
            if (!is_null($business_user) && !is_null($business_user->owner_id)) {
                $business_user = User::find($business_user->owner_id);
            }

            return !is_null($business_user) && (bool) $business_user->pdf_unit_price_with_line_discount;
        } catch (\Throwable $e) {
            // El PDF lo abre el cliente final: un dato raro nunca lo convierte en un 500.
            report($e);
            return false;
        }
    }

    /**
     * Aplica el descuento porcentual del renglón al unitario que la celda muestra hoy.
     *
     * Precio de 2 decimales por porcentaje de 2 decimales tiene a lo sumo 4 decimales exactos: el
     * `round(..., 4)` saca el ruido del float y el formateador de la celda decide cuántos mostrar.
     * Sin descuento (null, vacío, no numérico o cero) devuelve el unitario tal cual, sin redondear,
     * para que la celda salga igual que hoy.
     *
     * @param  mixed  $unit_price           Unitario de hoy (número o string decimal del pivot).
     * @param  mixed  $discount_percentage  Porcentaje de descuento del renglón (pivot->discount | pivot->bonus).
     * @return float
     */
    public static function apply($unit_price, $discount_percentage): float
    {
        // Unitario de hoy como float.
        $unit_price = (float) $unit_price;

        // Sin descuento numérico o con descuento cero: la celda no cambia.
        if (is_null($discount_percentage) || $discount_percentage === '' || !is_numeric($discount_percentage)) {
            return $unit_price;
        }
        $discount_percentage = (float) $discount_percentage;
        if ($discount_percentage == 0.0) {
            return $unit_price;
        }

        return round($unit_price - $unit_price * $discount_percentage / 100, 4);
    }
}
