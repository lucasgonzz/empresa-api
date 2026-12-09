<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Recipe extends Model
{
    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas de rendimiento de la formula (formulas y produccion).
     *
     * @var array
     */
    protected $casts = [
        'yield_amount'          => 'float',
        'waste_percentage'      => 'float',
        'fixed_cost_percentage' => 'float',
        'cost_follows_formula'  => 'integer',
        'min_margin_percentage' => 'float',
    ];

    function scopeWithAll($query) {
        $query->with('article.images', 'articles.addresses', 'recipe_routes.articles.images', 'recipe_routes.recipe_route_type');
    }

    function article() {
        return $this->belongsTo('App\Models\Article');
    }

    function articles() {
        return $this->belongsToMany('App\Models\Article')->withPivot('amount', 'notes', 'order_production_status_id', 'address_id');
    }

    function recipe_routes() {
        return $this->hasMany(RecipeRoute::class);
    }
}
