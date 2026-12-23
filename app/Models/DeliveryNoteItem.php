<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Renglon de un remito (mision remitos-entregas, a3a): articulo y cantidad entregada, con la foto
 * del precio de la venta, la foto del costo al emitir y los movimientos de stock que descontaron y
 * devolvieron la mercaderia.
 */
class DeliveryNoteItem extends Model
{
    protected $guarded = [];

    /**
     * Un renglon se carga siempre junto con su remito: no hay nada que expandir.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    function scopeWithAll($query)
    {
    }

    /**
     * Remito al que pertenece.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function delivery_note()
    {
        return $this->belongsTo(DeliveryNote::class);
    }

    /**
     * Articulo entregado.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function article()
    {
        return $this->belongsTo(Article::class)->withTrashed();
    }

    /**
     * Servicio de la venta que se entrega en este renglon (misión soporte-t251-m88). Es null en los renglones de
     * articulo; en los de servicio el articulo es el que queda en null. No mueve stock.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function service()
    {
        return $this->belongsTo(Service::class);
    }
}
