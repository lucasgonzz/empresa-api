<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Insumo consumido por una orden de produccion simple (extension `formulas_produccion`): lo que
 * dice la formula, la cantidad exacta y la que se descontó del stock, el costo real y el
 * movimiento de stock que lo descontó (de ahi sale a que lotes fue).
 */
class ProductionBatchInput extends Model
{
    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas numericas.
     *
     * @var array
     */
    protected $casts = [
        'formula_amount' => 'float',
        'exact_amount'   => 'float',
        'amount'         => 'float',
        'cost'           => 'float',
    ];

    /**
     * Carga las relaciones que expone el insumo en las respuestas de la API.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with('article:id,name,bar_code,provider_code');
    }

    /**
     * Orden a la que pertenece el insumo.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function production_batch()
    {
        return $this->belongsTo(ProductionBatch::class);
    }

    /**
     * Articulo consumido.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function article()
    {
        return $this->belongsTo(Article::class)->withTrashed();
    }

    /**
     * Movimiento de stock con el que se descontó el insumo.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function stock_movement()
    {
        return $this->belongsTo(StockMovement::class);
    }
}
