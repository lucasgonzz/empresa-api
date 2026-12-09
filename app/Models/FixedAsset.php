<?php

namespace App\Models;

use App\Http\Controllers\Helpers\fixed_assets\FixedAssetDepreciationCalculator;
use Illuminate\Database\Eloquent\Model;

/**
 * Bien de uso (mision bienes-de-uso, d2): maquina, freezer, rodado... con su amortizacion lineal. Las fechas
 * quedan como texto 'Y-m-d' (no se castean) para que el calculo y los tests lean lo mismo que la base.
 */
class FixedAsset extends Model
{
    protected $table = 'fixed_assets';

    protected $guarded = [];

    /**
     * Atributos calculados que viajan en el JSON.
     *
     * @var array
     */
    protected $appends = ['monthly_amount'];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'origin_value'       => 'float',
        'residual_value'     => 'float',
        'disposal_price'     => 'float',
        'useful_life_months' => 'integer',
    ];

    /**
     * Cuota mensual lineal del bien.
     *
     * @return float
     */
    public function getMonthlyAmountAttribute()
    {
        return FixedAssetDepreciationCalculator::monthly_amount($this->origin_value, $this->residual_value, $this->useful_life_months);
    }

    /**
     * Carga completa para las respuestas de la API.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with('category');
    }

    /**
     * Rubro del bien.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function category()
    {
        return $this->belongsTo(FixedAssetCategory::class, 'fixed_asset_category_id');
    }
}
