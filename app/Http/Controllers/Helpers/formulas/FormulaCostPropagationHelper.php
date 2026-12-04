<?php

namespace App\Http\Controllers\Helpers\formulas;

use App\Http\Controllers\Helpers\UserHelper;
use App\Models\Article;
use App\Models\Recipe;
use App\Models\User;
use App\Services\HistorialPreciosService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Recalculo automatico del costo de un producto cuando cambia el costo de un insumo (mision
 * produccion-desde-pedidos, a2b).
 *
 * Lo llama `HistorialPreciosService::ejecutar` al cerrar el scope exterior de cualquier operacion que
 * cambio costos (ficha, compra, importacion de Excel, masiva, motor en lote, cotizacion del dolar).
 * Solo toca formulas con `recipes.cost_follows_formula = 1`. Cada producto que cambia abre su propio
 * scope del historial (origen 'formula'), que al cerrar vuelve a propagar al nivel siguiente
 * (subrecetas). Dos topes cortan los ciclos: profundidad maxima y la pila de productos que se
 * estan recalculando (un producto no se recalcula mientras uno de sus propios insumos lo esta
 * recalculando a el). Las formulas de un mismo nivel se recalculan en orden topologico (una receta
 * despues de las subrecetas que usa) y, como un producto SI puede recalcularse otra vez cuando una
 * subreceta suya cambia mas tarde por otra rama (diamante), el costo final no depende del orden de ids.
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
     * Productos que se estan recalculando ahora (la cadena de ancestros): [article_id => true].
     * Sirve para cortar los ciclos A <-> B.
     *
     * @var array
     */
    protected static $in_progress = [];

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

            foreach (self::in_topological_order($recipes) as $recipe) {

                // Una formula que falla no corta a las demas: se avisa en el log y se sigue.
                try {
                    self::recalculate_recipe($recipe, $owner);
                } catch (\Throwable $e) {
                    Log::error('No se pudo recalcular la formula '.$recipe->id.': '.$e->getMessage());
                }
            }
        } finally {
            self::$depth--;
        }
    }

    /**
     * Recalcula las formulas con costo automatico que usan insumos en dolares, al terminar una
     * corrida de recalculo por cambio de cotizacion (la del usuario o la de un proveedor). El costo de
     * esos insumos no cambia en la base (esta en dolares): cambia lo que valen en pesos, y por eso
     * el historial de precios no lo ve. Sin la extension no hace nada.
     *
     * @param int $owner_id  Dueño de la corrida.
     * @param string|null $origen  Origen de la corrida: 'dolar', 'proveedor' o 'configuracion_usuario' (el guardado del
     *        usuario que cambia el dolar junto con otro parametro sale con ese origen).
     * @return void
     */
    public static function propagate_after_dollar_run($owner_id, $origen)
    {
        if (!in_array($origen, ['dolar', 'proveedor', 'configuracion_usuario'], true)) {
            return;
        }

        $owner = User::find($owner_id);

        if (is_null($owner) || !UserHelper::hasExtencion('formulas_produccion', $owner)) {
            return;
        }

        // Insumos en dolares del dueño que usa alguna formula con costo automatico.
        $ids = DB::table('articles')
            ->where('user_id', $owner_id)
            ->where('cost_in_dollars', 1)
            ->whereIn('id', function ($query) use ($owner_id) {
                $query->select('article_recipe_route.article_id')
                    ->from('article_recipe_route')
                    ->join('recipe_routes', 'recipe_routes.id', '=', 'article_recipe_route.recipe_route_id')
                    ->join('recipes', 'recipes.id', '=', 'recipe_routes.recipe_id')
                    ->where('recipes.user_id', $owner_id)
                    ->where('recipes.cost_follows_formula', 1)
                    ->where('recipe_routes.is_default', 1)
                    ->whereNotNull('article_recipe_route.formula_unit');
            })
            ->pluck('id')
            ->all();

        self::propagate($owner_id, $ids);
    }

    /**
     * Ordena las formulas para que una se recalcule despues de las subrecetas que usa (si el producto
     * de otra formula del mismo nivel es insumo de esta). Con un ciclo, el resto sale en orden de id.
     *
     * @param \Illuminate\Support\Collection $recipes  Formulas afectadas.
     * @return array  Lista de recetas en orden de calculo.
     */
    protected static function in_topological_order($recipes)
    {
        $recipe_of_product = [];

        foreach ($recipes as $recipe) {
            $recipe_of_product[(int) $recipe->article_id] = (int) $recipe->id;
        }

        // De que recetas del nivel depende cada una: [recipe_id => [recipe_id, ...]].
        $depends_on = [];

        $rows = DB::table('article_recipe_route')
            ->join('recipe_routes', 'recipe_routes.id', '=', 'article_recipe_route.recipe_route_id')
            ->whereIn('recipe_routes.recipe_id', $recipes->pluck('id')->all())
            ->where('recipe_routes.is_default', 1)
            ->whereNotNull('article_recipe_route.formula_unit')
            ->get(['recipe_routes.recipe_id', 'article_recipe_route.article_id']);

        foreach ($rows as $row) {
            if (isset($recipe_of_product[(int) $row->article_id]) && $recipe_of_product[(int) $row->article_id] !== (int) $row->recipe_id) {
                $depends_on[(int) $row->recipe_id][] = $recipe_of_product[(int) $row->article_id];
            }
        }

        $pending = $recipes->keyBy('id')->all();

        $ordered = [];

        while (!empty($pending)) {

            $ready = null;

            foreach ($pending as $id => $recipe) {

                $blocked = false;

                foreach (isset($depends_on[$id]) ? $depends_on[$id] : [] as $dependency) {
                    if (isset($pending[$dependency])) {
                        $blocked = true;
                    }
                }

                if (!$blocked) {
                    $ready = $id;
                    break;
                }
            }

            // Ciclo: se toma la primera pendiente y se sigue.
            if (is_null($ready)) {
                reset($pending);
                $ready = key($pending);
            }

            $ordered[] = $pending[$ready];

            unset($pending[$ready]);
        }

        return $ordered;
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
        if (is_null($recipe->article_id) || isset(self::$in_progress[$recipe->article_id])) {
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

        self::$in_progress[$article->id] = true;

        try {
            // Scope propio con origen 'formula': registra el cambio solo de costo y, al cerrar, propaga a las subrecetas.
            HistorialPreciosService::ejecutar([$article->id], null, 'formula', function () use ($recipe, $owner) {
                FormulaHelper::apply_unit_cost($recipe, $owner->id);
            }, ['record_cost_only_changes' => true]);
        } finally {
            unset(self::$in_progress[$article->id]);
        }
    }
}
