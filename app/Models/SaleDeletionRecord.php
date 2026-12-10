<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Historial de bajas de ventas: una fila por cada eliminación, con el motivo ya resuelto como texto, quién la
 * hizo y, si la venta se restauró, cuándo y quién. Sobrevive a la restauración de la venta.
 */
class SaleDeletionRecord extends Model
{
    protected $guarded = [];

    /**
     * Columnas de fecha que se tratan como Carbon.
     *
     * @var array
     */
    protected $dates = ['deleted_at', 'restored_at'];

    /**
     * Sin relaciones que cargar; existe para que fullModel() funcione igual que con el resto de los modelos.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query) {}
}
