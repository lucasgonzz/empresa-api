<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pedido (venta por remitos) que cubre una orden de produccion planificada, con la cantidad del
 * producto que le corresponde (produccion desde pedidos, a2b).
 */
class ProductionBatchSale extends Model
{
    protected $guarded = [];

    /**
     * Conversiones de tipo.
     *
     * @var array
     */
    protected $casts = [
        'amount' => 'float',
    ];

    /**
     * Sin relaciones que cargar: la lista de pedidos de una orden se arma con una consulta propia.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query) {}

    /**
     * Orden que cubre el pedido.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function production_batch()
    {
        return $this->belongsTo(ProductionBatch::class);
    }

    /**
     * Venta (pedido).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }
}
