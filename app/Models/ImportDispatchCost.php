<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Gasto de un despacho de importacion (mision importaciones-despachos, d3): flete, seguro, derechos, tasa de
 * estadistica, despachante u otro. El neto es costo; el IVA y las percepciones son credito fiscal.
 */
class ImportDispatchCost extends Model
{
    protected $table = 'import_dispatch_costs';

    protected $guarded = [];

    /**
     * Sin relaciones que cargar.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
