<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * La regla de puntos aplicada a una venta (misión masquito-puntos-por-metodo-de-pago).
 *
 * Una fila por venta, creada sólo cuando la venta nace con el filtro por medio de pago activo.
 * Congela el tramo (`puntos_cada`), la tasa general (`puntos_por_tramo`), los medios elegidos con
 * su tasa efectiva (`medios`) y el reparto de lo cobrado al emitir (`porciones`), para que una
 * tasa nueva rija sólo hacia adelante. Las reglas las arma PuntosReglaDeVentaHelper.
 */
class PuntosReglaDeVenta extends Model
{
    protected $guarded = [];

    /* El nombre derivado por Laravel no coincide con la tabla (plural en español). */
    protected $table = 'puntos_reglas_de_venta';

    /* `medios` y `porciones` se guardan como JSON en una columna de texto. */
    protected $casts = [
        'medios'    => 'array',
        'porciones' => 'array',
    ];

    /**
     * Sin relaciones que exponer; se declara vacío por la regla del repo para todo modelo nuevo.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return void
     */
    public function scopeWithAll($query) {}
}
