<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Evento de la bandeja contable (mision contabilidad-nucleo, b1): "este documento cambio, hay que
 * revisar su asiento". Lo escriben los observers y lo consume `AccountingProcessor`.
 */
class AccountingEvent extends Model
{
    protected $guarded = [];

    /**
     * Sin relaciones que cargar.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
