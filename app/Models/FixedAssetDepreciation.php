<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cuota de amortizacion de un bien de uso en un mes (mision bienes-de-uso, d2).
 */
class FixedAssetDepreciation extends Model
{
    protected $table = 'fixed_asset_depreciations';

    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'amount' => 'float',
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
