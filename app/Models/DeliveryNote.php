<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Remito (mision remitos-entregas, a3a): documento numerado por dueño que descuenta stock lo que
 * realmente se entrega. Puede ser de entrega de una venta (`type = 'delivery'`, con `sale_id`) o una
 * muestra sin valor comercial (`type = 'sample'`, sin venta, a un cliente o a un destinatario).
 * No se borra: se anula (`annulled_at`) y la mercaderia vuelve al stock.
 */
class DeliveryNote extends Model
{
    protected $guarded = [];

    /**
     * Carga completa del remito para las respuestas de la API.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    function scopeWithAll($query)
    {
        $query->with('items.article', 'client', 'sale', 'address');
    }

    /**
     * Renglones del remito.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function items()
    {
        return $this->hasMany(DeliveryNoteItem::class);
    }

    /**
     * Venta que se entrega (null en una muestra).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function sale()
    {
        return $this->belongsTo(Sale::class)->withTrashed();
    }

    /**
     * Cliente destinatario.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    /**
     * Deposito del que sale la mercaderia.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function address()
    {
        return $this->belongsTo(Address::class);
    }
}
