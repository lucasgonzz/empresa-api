<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Unidad de negocio (mision unidades-de-negocio, c1). Agrupa sucursales, cajas y puntos de venta de un dueño; la
 * pertenencia vive en la columna `business_unit_id` de cada uno (null = sin unidad). Los clientes y los productos se
 * comparten entre unidades.
 */
class BusinessUnit extends Model
{
    protected $table = 'business_units';

    protected $guarded = [];

    /**
     * Sin relaciones que cargar (los ids de recursos los arma `BusinessUnitHelper`).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
