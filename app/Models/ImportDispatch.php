<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Despacho de importacion (mision importaciones-despachos, d3): cabecera con el proveedor del exterior, la moneda, el
 * tipo de cambio y el metodo de reparto de los gastos. Genera una compra al proveedor (`provider_order_id`) y, al
 * liquidarse, hace entrar el stock con el costo puesto.
 */
class ImportDispatch extends Model
{
    protected $table = 'import_dispatches';

    protected $guarded = [];

    /**
     * Carga lo que muestra el detalle: renglones, gastos, proveedor y liquidacion vigente.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with(['items.article', 'costs', 'provider', 'settlement']);
    }

    /**
     * Renglones del despacho.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function items()
    {
        return $this->hasMany(ImportDispatchItem::class, 'import_dispatch_id')->orderBy('id');
    }

    /**
     * Gastos del despacho.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function costs()
    {
        return $this->hasMany(ImportDispatchCost::class, 'import_dispatch_id')->orderBy('id');
    }

    /**
     * Proveedor del exterior.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function provider()
    {
        return $this->belongsTo(Provider::class);
    }

    /**
     * Liquidacion vigente (una fila viva por despacho liquidado).
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function settlement()
    {
        return $this->hasOne(ImportDispatchSettlement::class, 'import_dispatch_id');
    }
}
