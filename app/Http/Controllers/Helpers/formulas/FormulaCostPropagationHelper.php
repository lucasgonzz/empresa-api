<?php

namespace App\Http\Controllers\Helpers\formulas;

use App\Models\Article;
use App\Models\Recipe;
use App\Models\User;
use App\Services\HistorialPreciosService;
use Illuminate\Support\Facades\DB;

/**
 * Recalculo automatico del costo de un producto cuando cambia el costo de un insumo (mision
 * produccion-desde-pedidos, a2b).
 *
 * Lo llama `HistorialPreciosService::ejecutar` al cerrar el scope exterior de cualquier operacion que
 * cambio costos (ficha, compra, importacion de Excel, masiva, motor en lote, cotizacion del dolar).
 * Solo toca formulas con `recipes.cost_follows_formula = 1`. Cada producto que cambia abre su propio
 * scope del historial (origen 'formula'), que al cerrar vuelve a propagar al nivel siguiente
 * (subrecetas). Dos topes cortan los ciclos: profundidad maxima y un conjunto de productos ya
 * recalculados en la misma cadena.
 */
class FormulaCostPropagationHelper
{
    /** Niveles maximos de subrecetas que se recalculan en cadena. */
    const MAX_DEPTH = 5;

    /**
     * Nivel de anidamiento actual (0 = no hay propagacion en curso).
     *
     * @var int
     */
    protected static $depth = 0;

    /**
     * Productos ya recalculados en la cadena en curso: [article_id => true].
     *
     * @var array
     */
    protected static $recalculated = [];

    /**
     * Recalcula el costo de los productos de las formulas (con la opcion prendida) que usan alguno de
     * los insumos cuyo costo cambio.
     *
     * @param int $owner_id  Dueño de los articulos.
     * @param array $article_ids  Insumos cuyo costo cambio.
     * @return void
     */
    public static function propagate($owner_id, $article_ids)
    {
        if (self::$depth >= self::MAX_DEPTH || empty($article_ids)) {
            return;
        }

        $ids = array_values(array_unique(array_map('intval', $article_ids)));

        // Formulas del dueño que siguen al costo y usan alguno de esos insumos en su ruta por defecto.
        $recipes = Recipe::where('user_id', $owner_id)
            ->where('cost_follows_formula', 1)
            ->whereIn('id', function ($query) use ($ids) {
                $query->select('recipe_routes.recipe_id')
                    ->from('recipe_routes')
                    ->join('article_recipe_route', 'article_recipe_route.recipe_route_id', '=', 'recipe_routes.id')
                    ->where('recipe_routes.is_default', 1)
                    ->whereNotNull('article_recipe_route.formula_unit')
                    ->whereIn('article_recipe_route.article_id', $ids);
            })
            ->orderBy('id')
            ->get();

        if ($recipes->isEmpty()) {
            return;
        }

        self::$depth++;

        try {
            $owner = User::find($owner_id);

            foreach ($recipes as $recipe) {
                self::recalculate_recipe($recipe, $owner);
            }
        } finally {
            self::$depth--;

            // Al salir de la propagacion mas externa la cadena termina: el conjunto se vacia.
            if (self::$depth === 0) {
                self::$recalculated = [];
            }
        }
    }

    /**
     * Recalcula el costo del producto de una formula si difiere del que tiene guardado.
     *
     * @param \App\Models\Recipe $recipe
     * @param \App\Models\User $owner
     * @return void
     */
    protected static function recalculate_recipe($recipe, $owner)
    {
        if (is_null($recipe->article_id) || isset(self::$recalculated[$recipe->article_id])) {
            return;
        }

        $article = Article::where('id', $recipe->article_id)->where('user_id', $owner->id)->first();

        if (is_null($article)) {
            return;
        }

        $cost = FormulaHelper::cost(FormulaHelper::parsed_from_recipe($recipe), $owner);

        // Sin cambio de costo no se escribe nada (ni historial).
        if (abs(round($cost['unit_cost'], 2) - (float) $article->cost) < 0.005) {
            return;
        }

        self::$recalculated[$article->id] = true;

        // Scope propio con origen 'formula': registra el cambio solo de costo y, al cerrar, propaga a las subrecetas.
        HistorialPreciosService::ejecutar([$article->id], null, 'formula', function () use ($recipe, $owner) {
            FormulaHelper::apply_unit_cost($recipe, $owner->id);
        }, ['record_cost_only_changes' => true]);
    }
}
