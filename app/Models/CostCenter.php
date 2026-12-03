<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Centro de costo del dueño (misión centros-de-costo, d1).
 */
class CostCenter extends Model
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
