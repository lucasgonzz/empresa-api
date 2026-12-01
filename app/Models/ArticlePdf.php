<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Plantilla de usuario para imprimir ofertas de artículos en PDF (layout media página A4).
 *
 * Columna `discount_id` (nullable, sin FK): descuento general (`discounts.id`) cuyo porcentaje usa el
 * recuadro "pagando en efectivo o transferencia"; NULL = usa las reglas por medio de pago.
 */
class ArticlePdf extends Model
{
    protected $guarded = [];

    /**
     * Relaciones y datos extra para respuestas `fullModel` (puede ampliarse).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
