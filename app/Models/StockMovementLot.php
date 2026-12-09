<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Firma por lote de un movimiento de stock (tabla `stock_movement_lots`): cuanto se movio de cada
 * lote, con signo, y en que deposito. `motivo` = 'activacion' | 'conciliacion' | null (movimiento).
 */
class StockMovementLot extends Model
{
    protected $table = 'stock_movement_lots';

    protected $guarded = [];

    /**
     * Sin relaciones que exponer; existe por convencion del proyecto.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query) {}

    /**
     * Movimiento de stock al que pertenece la fila.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function stock_movement()
    {
        return $this->belongsTo(StockMovement::class);
    }

    /**
     * Lote tocado.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function article_lot()
    {
        return $this->belongsTo(ArticleLot::class);
    }
}
