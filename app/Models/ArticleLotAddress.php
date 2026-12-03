<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Saldo de un lote en un deposito (tabla `article_lot_address`). `address_id` null = stock global.
 */
class ArticleLotAddress extends Model
{
    protected $table = 'article_lot_address';

    protected $guarded = [];

    /**
     * Sin relaciones que exponer; existe por convencion del proyecto.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query) {}

    /**
     * Lote al que pertenece el saldo.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function article_lot()
    {
        return $this->belongsTo(ArticleLot::class);
    }

    /**
     * Deposito del saldo (null si es stock global).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function address()
    {
        return $this->belongsTo(Address::class);
    }
}
