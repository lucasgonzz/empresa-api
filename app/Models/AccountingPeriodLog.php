<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Renglon del historial de cierres y reaperturas de periodo (mision contabilidad-libros-cierre, b2): accion
 * (`lock`, `unlock`, `close`, `reopen`), cierre de fechas de antes y de despues, quien y un detalle.
 */
class AccountingPeriodLog extends Model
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
