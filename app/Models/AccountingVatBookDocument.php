<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Datos fiscales de un comprobante del libro IVA compras (mision contabilidad-libros-cierre, b2): lo que el
 * usuario completa (tipo, punto de venta, numero, documento y denominacion del vendedor, desglose de un gasto)
 * o la marca de "no va al libro". Una fila por comprobante de origen (`source_type` + `source_id`).
 */
class AccountingVatBookDocument extends Model
{
    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'excluded' => 'integer',
    ];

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
