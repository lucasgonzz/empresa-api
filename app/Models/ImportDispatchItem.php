<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Renglon de un despacho de importacion (mision importaciones-despachos, d3): un insumo con su cantidad y su FOB
 * unitario en la moneda del despacho. El gasto asignado y el costo unitario puesto se graban al liquidar.
 */
class ImportDispatchItem extends Model
{
    protected $table = 'import_dispatch_items';

    protected $guarded = [];

    /**
     * Carga el articulo del renglon.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with('article');
    }

    /**
     * Articulo importado.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function article()
    {
        return $this->belongsTo(Article::class);
    }
}
