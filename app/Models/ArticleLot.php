<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lote de un articulo (mision lotes-formulas-remitos, a1).
 *
 * Una partida con codigo y vencimiento opcional. El saldo por deposito esta en
 * `article_lot_address` (relacion `addresses_balance`). `is_unidentified` = 1 marca el lote
 * especial "Sin identificar" del articulo.
 */
class ArticleLot extends Model
{
    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'is_unidentified' => 'integer',
    ];

    /**
     * Carga las relaciones que expone el lote en las respuestas de la API.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with('article:id,name,bar_code,provider_code', 'balances');
    }

    /**
     * Articulo al que pertenece el lote.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function article()
    {
        return $this->belongsTo(Article::class)->withTrashed();
    }

    /**
     * Saldos del lote por deposito.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function balances()
    {
        return $this->hasMany(ArticleLotAddress::class, 'article_lot_id');
    }

    /**
     * Compra que creo el lote (si vino de una compra).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function provider_order()
    {
        return $this->belongsTo(ProviderOrder::class);
    }

    /**
     * Orden de produccion que creo el lote (si el lote es de un producto fabricado).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function production_batch()
    {
        return $this->belongsTo(ProductionBatch::class);
    }
}
