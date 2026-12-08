<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Renglon de una transferencia entre unidades (mision transferencias-entre-unidades, c2): lo enviado de un articulo (y
 * variante y lote) con su costo unitario, lo recibido y lo que falta resolver. Lo "en camino" es la suma de estos renglones.
 */
class DepositMovementLine extends Model
{
    protected $guarded = [];

    /**
     * Sin relaciones que cargar de entrada (el detalle lo arma `UnitTransferHelper`).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }

    /**
     * Transferencia a la que pertenece.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function deposit_movement()
    {
        return $this->belongsTo(DepositMovement::class);
    }

    /**
     * Bitacora de diferencias del renglon.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function differences()
    {
        return $this->hasMany(DepositMovementDifference::class, 'deposit_movement_line_id');
    }
}
