<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Renglón de la distribución de un gasto o una compra entre centros de costo (misión centros-de-costo, d1).
 */
class CostCenterAllocation extends Model
{
    protected $guarded = [];

    /**
     * Carga completa para las respuestas de la API (sin relaciones).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query) {}
}
