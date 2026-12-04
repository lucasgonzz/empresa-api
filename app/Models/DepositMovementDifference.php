<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Bitacora de diferencias de una transferencia entre unidades (c2): cada faltante, merma, devolucion, llegada tardia o
 * sobrante, con la cantidad y el costo unitario. La merma es la fuente del asiento contable.
 */
class DepositMovementDifference extends Model
{
    protected $guarded = [];

    /**
     * Sin relaciones que cargar de entrada.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }

    /**
     * Renglon al que corresponde.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function line()
    {
        return $this->belongsTo(DepositMovementLine::class, 'deposit_movement_line_id');
    }
}
