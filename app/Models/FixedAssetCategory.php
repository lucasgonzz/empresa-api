<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Rubro de bienes de uso (mision bienes-de-uso, d2): Rodados, Maquinarias y equipos, etc. Puede tener cuentas
 * contables propias (filas de `accounting_account_roles` con referencia `fixed_asset_category`).
 */
class FixedAssetCategory extends Model
{
    protected $table = 'fixed_asset_categories';

    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'default_useful_life_months' => 'integer',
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
