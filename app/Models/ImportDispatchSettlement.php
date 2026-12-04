<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Liquidacion de un despacho de importacion (mision importaciones-despachos, d3): el momento en que la mercaderia se
 * nacionaliza y entra al stock con su costo puesto. Es la fuente del asiento "Mercaderias / Mercaderia en transito".
 */
class ImportDispatchSettlement extends Model
{
    protected $table = 'import_dispatch_settlements';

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
