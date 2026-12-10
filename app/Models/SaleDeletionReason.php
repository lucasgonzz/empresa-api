<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Motivo de eliminación de ventas de un negocio («Se cargó mal», «El cliente se arrepintió», los que cree el
 * dueño). Soft delete: un motivo borrado de la lista sigue nombrando a las ventas que ya se eliminaron con él.
 */
class SaleDeletionReason extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    /**
     * Sin relaciones que cargar; existe para que fullModel() funcione igual que con el resto de los modelos.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query) {}
}
