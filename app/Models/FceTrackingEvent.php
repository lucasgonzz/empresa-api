<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Evento del historial de un seguimiento de FCE (mision fce-mipyme): una acción registrada por un usuario.
 */
class FceTrackingEvent extends Model
{
    protected $guarded = [];

    /**
     * Sin relaciones que cargar: el evento es una fila plana.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
