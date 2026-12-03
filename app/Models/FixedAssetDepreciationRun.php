<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Corrida de amortizacion (mision bienes-de-uso, d2): agrupa las cuotas que se asientan juntas (un asiento por
 * corrida). Unica por (dueño, periodo).
 */
class FixedAssetDepreciationRun extends Model
{
    protected $table = 'fixed_asset_depreciation_runs';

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
