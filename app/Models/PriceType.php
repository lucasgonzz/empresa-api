<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceType extends Model
{
    protected $guarded = [];

    // Las listas nuevas, también las que nacen fuera del ABM, arrancan con la opción apagada.
    protected $attributes = ['default_use_provider_margin' => false];

    protected $casts = ['default_use_provider_margin' => 'boolean'];

    protected $appends = ['supports_article_price_type_provider_margin'];

    /** Anuncia al formulario que esta API admite el margen del proveedor por lista y artículo. */
    public function getSupportsArticlePriceTypeProviderMarginAttribute(): bool
    {
        return true;
    }

    function scopeWithAll($q) {
        $q->with('categories', 'sub_categories', 'price_type_surchages');
    }

    function articles() {
        return $this->belongsToMany(Article::class);
    }

    function monedas() {
        return $this->belongsToMany(Moneda::class)->withPivot('percentage', 'final_price', 'setear_precio_final');
    }

    function categories() {
        return $this->belongsToMany(Category::class)->withPivot('percentage');
    }

    function sub_categories() {
        return $this->belongsToMany(SubCategory::class)->withPivot('percentage');
    }

    function price_type_surchages() {
        return $this->hasMany(PriceTypeSurchage::class)->orderBy('position', 'ASC');
    }
}
