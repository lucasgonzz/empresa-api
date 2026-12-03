<?php

namespace App\Http\Controllers\Helpers\formulas;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Models\Article;
use App\Models\Recipe;
use App\Models\RecipeRoute;
use App\Models\RecipeRouteType;
use App\Models\User;
use App\Services\HistorialPreciosService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Formulas de produccion (mision formulas-produccion-lotes, a2a): guardar, leer y costear.
 *
 * Una formula es la `Recipe` del producto mas su ruta por defecto (`recipe_routes.is_default = 1`)
 * con sus insumos en `article_recipe_route`. Cada insumo guarda lo que escribio el usuario
 * (`formula_amount` + `formula_unit`, por tanda) y, para que Produccion V2 y el potencial de
 * armado sigan leyendo un numero coherente, `amount` = cantidad en unidad de stock por UNIDAD
 * producida. Los errores de negocio se lanzan como `InvalidArgumentException` (el controlador
 * los devuelve como 422).
 */
class FormulaHelper
{
    /**
     * Rendimiento efectivo de una tanda: lo que rinde menos la merma.
     *
     * @param float $yield_amount  Unidades del producto que rinde una tanda.
     * @param float $waste_percentage  Merma (%).
     * @return float
     */
    public static function effective_yield($yield_amount, $waste_percentage)
    {
        return (float) $yield_amount * (1 - (float) $waste_percentage / 100);
    }

    /**
     * Valida el body de una formula y arma sus lineas de insumo ya convertidas a unidad de stock.
     *
     * @param array $data  article_id, yield_amount, waste_percentage, fixed_cost_percentage, inputs.
     * @param int $user_id  Dueño.
     * @return array  ['article' => Article, 'yield_amount', 'waste_percentage', 'fixed_cost_percentage',
     *                 'lines' => [['article' => Article, 'unit_row' => object|null, 'formula_amount',
     *                 'formula_unit', 'stock_amount']]]
     * @throws \InvalidArgumentException  Con el texto que ve el usuario.
     */
    public static function parse($data, $user_id)
    {
        $producto = empty($data['article_id'])
            ? null
            : Article::where('id', $data['article_id'])->where('user_id', $user_id)->first();

        if (is_null($producto)) {
            throw new InvalidArgumentException('Elegí el producto de la fórmula.');
        }

        // Parametros de la tanda: rinde 1 por defecto, sin merma ni costos fijos.
        $rinde = isset($data['yield_amount']) && $data['yield_amount'] !== '' ? (float) $data['yield_amount'] : 1.0;
        $merma = isset($data['waste_percentage']) && $data['waste_percentage'] !== '' ? (float) $data['waste_percentage'] : 0.0;
        $fijos = isset($data['fixed_cost_percentage']) && $data['fixed_cost_percentage'] !== '' ? (float) $data['fixed_cost_percentage'] : 0.0;

        if ($rinde <= 0) {
            throw new InvalidArgumentException('El rendimiento de la fórmula tiene que ser mayor a 0.');
        }

        if ($merma < 0 || $merma >= 100) {
            throw new InvalidArgumentException('La merma tiene que estar entre 0 y 100 %.');
        }

        if ($fijos < 0) {
            throw new InvalidArgumentException('Los costos fijos no pueden ser negativos.');
        }

        if (empty($data['inputs']) || !is_array($data['inputs'])) {
            throw new InvalidArgumentException('Cargá al menos un insumo en la fórmula.');
        }

        // Unidades de medida ya leidas (id => fila).
        $unidades = [];

        // Insumos ya vistos, para no aceptar el mismo dos veces.
        $vistos = [];

        $lineas = [];

        foreach ($data['inputs'] as $insumo) {

            $article = empty($insumo['article_id'])
                ? null
                : Article::where('id', $insumo['article_id'])->where('user_id', $user_id)->first();

            if (is_null($article)) {
                throw new InvalidArgumentException('Hay un insumo que no existe. Revisá la lista de insumos.');
            }

            if ((int) $article->id === (int) $producto->id) {
                throw new InvalidArgumentException('El producto no puede ser insumo de su propia fórmula.');
            }

            if (isset($vistos[$article->id])) {
                throw new InvalidArgumentException($article->name.' está repetido en la fórmula.');
            }

            $vistos[$article->id] = true;

            $cantidad = isset($insumo['formula_amount']) ? (float) $insumo['formula_amount'] : 0.0;

            if ($cantidad <= 0) {
                throw new InvalidArgumentException('La cantidad de '.$article->name.' tiene que ser mayor a 0.');
            }

            $unidad_formula = isset($insumo['formula_unit']) && $insumo['formula_unit'] !== '' ? $insumo['formula_unit'] : FormulaUnitHelper::SAME;

            $unidad_id = (int) $article->unidad_medida_id;

            if (!array_key_exists($unidad_id, $unidades)) {
                $unidades[$unidad_id] = DB::table('unidad_medidas')->where('id', $unidad_id)->first();
            }

            $fila_de_unidad = $unidades[$unidad_id];

            $lineas[] = [
                'article'        => $article,
                'unit_row'       => $fila_de_unidad,
                'formula_amount' => $cantidad,
                'formula_unit'   => $unidad_formula,
                'stock_amount'   => FormulaUnitHelper::to_stock_units($cantidad, $unidad_formula, $fila_de_unidad, $article->medida, $article->name),
            ];
        }

        // a2b: opciones nuevas (null = no vinieron: al actualizar se conserva lo guardado).
        $sigue_al_costo = array_key_exists('cost_follows_formula', $data) ? (filter_var($data['cost_follows_formula'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : null;

        $margen_minimo = null;

        if (isset($data['min_margin_percentage']) && $data['min_margin_percentage'] !== '') {
            $margen_minimo = (float) $data['min_margin_percentage'];

            if ($margen_minimo < 0 || $margen_minimo >= 100) {
                throw new InvalidArgumentException('El margen mínimo tiene que estar entre 0 y 100 %.');
            }
        }

        return [
            'article'               => $producto,
            'yield_amount'          => $rinde,
            'waste_percentage'      => $merma,
            'fixed_cost_percentage' => $fijos,
            'cost_follows_formula'  => $sigue_al_costo,
            'min_margin_percentage' => $margen_minimo,
            'min_margin_sent'       => array_key_exists('min_margin_percentage', $data),
            'lines'                 => $lineas,
        ];
    }

    /**
     * Costo teorico de una formula ya parseada, por costo (no por precio de venta).
     *
     * materiales = suma de (cantidad en stock x costo por unidad de stock); con fijos =
     * materiales x (1 + fijos / 100); por unidad = con fijos / rendimiento efectivo.
     *
     * @param array $parsed  Resultado de `parse`.
     * @param \App\Models\User $owner  Dueño (cotizacion del dolar).
     * @return array  ['lines' => [...], 'materials_cost', 'cost_with_fixed', 'effective_yield', 'unit_cost'].
     */
    public static function cost($parsed, $owner)
    {
        $lineas = [];

        $materiales = 0.0;

        foreach ($parsed['lines'] as $linea) {

            $costo_por_unidad = InputCostHelper::unit_cost($linea['article'], $owner);

            $costo_de_linea = round($linea['stock_amount'] * $costo_por_unidad, 2);

            $materiales += $costo_de_linea;

            $lineas[] = [
                'article_id'     => (int) $linea['article']->id,
                'article_name'   => $linea['article']->name,
                'formula_amount' => (float) $linea['formula_amount'],
                'formula_unit'   => $linea['formula_unit'],
                'stock_unit'     => FormulaUnitHelper::etiqueta_de_stock($linea['unit_row'], $linea['article']->medida),
                'stock_amount'   => round($linea['stock_amount'], 6),
                // Equivalencia en la unidad base cuando el insumo se lleva por bulto ("4,75 kg"); null si no.
                'stock_equivalent' => FormulaUnitHelper::equivalencia($linea['stock_amount'], $linea['unit_row'], $linea['article']->medida),
                'unit_cost'      => round($costo_por_unidad, 4),
                'cost'           => $costo_de_linea,
            ];
        }

        $materiales = round($materiales, 2);

        $con_fijos = round($materiales * (1 + $parsed['fixed_cost_percentage'] / 100), 2);

        $rendimiento = self::effective_yield($parsed['yield_amount'], $parsed['waste_percentage']);

        return [
            'lines'           => $lineas,
            'materials_cost'  => $materiales,
            'cost_with_fixed' => $con_fijos,
            'effective_yield' => round($rendimiento, 4),
            'unit_cost'       => $rendimiento > 0 ? round($con_fijos / $rendimiento, 4) : 0.0,
        ];
    }

    /**
     * Ruta por defecto de una receta (la que guarda la formula).
     *
     * @param \App\Models\Recipe $recipe
     * @return \App\Models\RecipeRoute|null
     */
    public static function default_route($recipe)
    {
        return RecipeRoute::where('recipe_id', $recipe->id)->where('is_default', 1)->orderBy('id')->first();
    }

    /**
     * Guarda una formula nueva o actualiza la de `$recipe`, en una transaccion. Crea la ruta por
     * defecto si falta y reemplaza sus insumos conservando lo que Produccion V2 guarda por insumo
     * (estado, deposito y notas) cuando el insumo ya estaba.
     *
     * @param array $data  Body de la formula (ver `parse`).
     * @param int $user_id  Dueño.
     * @param object $controller  Controlador que pide el guardado (para el correlativo `num`).
     * @param \App\Models\Recipe|null $recipe  Receta a actualizar; null = crea una nueva.
     * @return \App\Models\Recipe
     * @throws \InvalidArgumentException  Si el body no es valido (nada se guarda).
     */
    public static function save($data, $user_id, $controller, $recipe = null)
    {
        // Primero se valida todo: un error no deja nada escrito.
        $parsed = self::parse($data, $user_id);

        $guardada = DB::transaction(function () use ($parsed, $user_id, $controller, $recipe) {

            $campos = [
                'name'                  => $parsed['article']->name,
                'article_id'            => $parsed['article']->id,
                'yield_amount'          => $parsed['yield_amount'],
                'waste_percentage'      => $parsed['waste_percentage'],
                'fixed_cost_percentage' => $parsed['fixed_cost_percentage'],
            ];

            // a2b: opciones de costo automatico y margen minimo; la receta V1 no pisa el costo con el precio.
            if (!is_null($parsed['cost_follows_formula'])) {
                $campos['cost_follows_formula'] = $parsed['cost_follows_formula'];
            }

            if ($parsed['cost_follows_formula'] === 1) {
                $campos['article_cost_from_recipe'] = 0;
            }

            if ($parsed['min_margin_sent'] || is_null($recipe)) {
                $campos['min_margin_percentage'] = $parsed['min_margin_percentage'];
            }

            if (is_null($recipe)) {
                $campos['num'] = $controller->num('recipes', $user_id);
                $campos['user_id'] = $user_id;
                $recipe = Recipe::create($campos);
            } else {
                $recipe->update($campos);
            }

            $ruta = self::default_route($recipe);

            if (is_null($ruta)) {
                $ruta = RecipeRoute::create([
                    'recipe_id'            => $recipe->id,
                    'recipe_route_type_id' => self::interno_type_id($user_id),
                    'is_default'           => 1,
                ]);
            }

            // Lo que V2 guardaba por insumo, para no perderlo al reemplazar la lista.
            $previos = [];

            foreach ($ruta->articles()->get() as $anterior) {
                $previos[$anterior->id] = $anterior->pivot;
            }

            $rendimiento = self::effective_yield($parsed['yield_amount'], $parsed['waste_percentage']);

            $sincronizar = [];

            foreach ($parsed['lines'] as $linea) {

                $id = $linea['article']->id;

                $sincronizar[$id] = [
                    // Por unidad producida y en unidad de stock: lo que lee V2 y el potencial de armado.
                    'amount'         => round($linea['stock_amount'] / $rendimiento, 4),
                    'formula_amount' => $linea['formula_amount'],
                    'formula_unit'   => $linea['formula_unit'],
                    'notes'                      => isset($previos[$id]) ? $previos[$id]->notes : null,
                    'order_production_status_id' => isset($previos[$id]) ? $previos[$id]->order_production_status_id : null,
                    'address_id'                 => isset($previos[$id]) ? $previos[$id]->address_id : null,
                ];
            }

            $ruta->formula_articles()->sync($sincronizar);

            return $recipe;
        });

        // Con la opcion prendida, el producto toma el costo de la formula en el acto (queda en el historial).
        if ((int) $guardada->fresh()->cost_follows_formula === 1) {

            $producto = $guardada->article_id;

            HistorialPreciosService::ejecutar([$producto], null, 'formula', function () use ($guardada, $user_id) {
                self::apply_unit_cost($guardada, $user_id);
            }, ['record_cost_only_changes' => true]);
        }

        return $guardada;
    }

    /**
     * Id del tipo de ruta "Interno" (null si el comercio no lo tiene sembrado).
     *
     * @param int $user_id
     * @return int|null
     */
    protected static function interno_type_id($user_id)
    {
        $tipo = RecipeRouteType::where('name', 'Interno')->orderBy('id')->first();

        return is_null($tipo) ? null : $tipo->id;
    }

    /**
     * Arma la formula "parseada" a partir de lo guardado (para costear una formula existente).
     *
     * Si el pivot de un insumo perdio `formula_amount` (lo reescribio Produccion V2), cae al
     * respaldo: `amount` (por unidad producida, en stock) x rendimiento efectivo, en "igual que el
     * insumo".
     *
     * @param \App\Models\Recipe $recipe
     * @return array  Misma forma que `parse`; 'lines' vacio si la receta no tiene ruta por defecto.
     */
    public static function parsed_from_recipe($recipe)
    {
        $producto = Article::find($recipe->article_id);

        $rinde = (float) $recipe->yield_amount > 0 ? (float) $recipe->yield_amount : 1.0;

        $merma = (float) $recipe->waste_percentage;

        $rendimiento = self::effective_yield($rinde, $merma);

        $ruta = self::default_route($recipe);

        $lineas = [];

        $unidades = [];

        if (!is_null($ruta)) {

            foreach ($ruta->formula_articles()->get() as $insumo) {

                $unidad_id = (int) $insumo->unidad_medida_id;

                if (!array_key_exists($unidad_id, $unidades)) {
                    $unidades[$unidad_id] = DB::table('unidad_medidas')->where('id', $unidad_id)->first();
                }

                if (!is_null($insumo->pivot->formula_amount) && !is_null($insumo->pivot->formula_unit)) {

                    $cantidad = (float) $insumo->pivot->formula_amount;
                    $unidad_formula = $insumo->pivot->formula_unit;

                    try {
                        $en_stock = FormulaUnitHelper::to_stock_units($cantidad, $unidad_formula, $unidades[$unidad_id], $insumo->medida, $insumo->name);
                    } catch (InvalidArgumentException $e) {
                        // La unidad o la medida del insumo cambio despues de guardar: respaldo por `amount`.
                        $en_stock = (float) $insumo->pivot->amount * $rendimiento;
                        $cantidad = $en_stock;
                        $unidad_formula = FormulaUnitHelper::SAME;
                    }
                } else {
                    $en_stock = (float) $insumo->pivot->amount * $rendimiento;
                    $cantidad = $en_stock;
                    $unidad_formula = FormulaUnitHelper::SAME;
                }

                $lineas[] = [
                    'article'        => $insumo,
                    'unit_row'       => $unidades[$unidad_id],
                    'formula_amount' => $cantidad,
                    'formula_unit'   => $unidad_formula,
                    'stock_amount'   => $en_stock,
                ];
            }
        }

        return [
            'article'               => $producto,
            'yield_amount'          => $rinde,
            'waste_percentage'      => $merma,
            'fixed_cost_percentage' => (float) $recipe->fixed_cost_percentage,
            'lines'                 => $lineas,
        ];
    }

    /**
     * Formulas del dueño (recetas con insumos cargados en unidades de formula) con su costo por
     * unidad, para el listado.
     *
     * @param int $user_id  Dueño.
     * @return array  Lista de recetas (arreglos) con 'article_name', 'inputs_count' y 'cost'.
     */
    public static function listar($user_id)
    {
        $owner = User::find($user_id);

        $modelos = [];

        $recetas = Recipe::where('user_id', $user_id)
            ->whereIn('id', function ($consulta) {
                $consulta->select('recipe_routes.recipe_id')
                    ->from('recipe_routes')
                    ->join('article_recipe_route', 'article_recipe_route.recipe_route_id', '=', 'recipe_routes.id')
                    ->where('recipe_routes.is_default', 1)
                    ->whereNotNull('article_recipe_route.formula_unit');
            })
            ->with('article')
            ->orderBy('created_at', 'DESC')
            ->get();

        foreach ($recetas as $receta) {

            $parsed = self::parsed_from_recipe($receta);

            $costo = self::cost($parsed, $owner);

            $item = $receta->toArray();
            $item['article_name'] = is_null($receta->article) ? $receta->name : $receta->article->name;
            $item['inputs_count'] = count($parsed['lines']);
            $item['cost'] = $costo;
            $item['unit_cost'] = $costo['unit_cost'];
            $item['margin'] = self::margin_of_recipe($receta, $costo, $owner);

            $modelos[] = $item;
        }

        return $modelos;
    }

    /**
     * "Usar como costo del articulo": copia el costo por unidad de la formula al costo del producto
     * y recalcula su precio final.
     *
     * @param \App\Models\Recipe $recipe
     * @param int $user_id  Dueño.
     * @return array  El costo calculado (ver `cost`).
     * @throws \InvalidArgumentException  Si la formula no tiene insumos o el producto no existe.
     */
    public static function use_cost($recipe, $user_id)
    {
        return self::apply_unit_cost($recipe, $user_id);
    }

    /**
     * Aplica el costo por unidad de la formula al costo del producto (redondeado a 2 decimales) y
     * recalcula su precio final. Lo usan "Usar como costo", el guardado de una formula con costo
     * automatico y el recalculo por cambio de un insumo (a2b).
     *
     * @param \App\Models\Recipe $recipe
     * @param int $user_id  Dueño.
     * @return array  El costo calculado (ver `cost`).
     * @throws \InvalidArgumentException  Si la formula no tiene insumos o el producto no existe.
     */
    public static function apply_unit_cost($recipe, $user_id)
    {
        $owner = User::find($user_id);

        $parsed = self::parsed_from_recipe($recipe);

        if (empty($parsed['lines']) || is_null($parsed['article'])) {
            throw new InvalidArgumentException('La fórmula no tiene insumos o su producto ya no existe.');
        }

        $costo = self::cost($parsed, $owner);

        $article = Article::where('id', $recipe->article_id)->where('user_id', $user_id)->first();

        if (is_null($article)) {
            throw new InvalidArgumentException('No encontramos el producto de la fórmula.');
        }

        $article->cost = round($costo['unit_cost'], 2);
        $article->save();

        ArticleHelper::setFinalPrice($article, $user_id);

        return $costo;
    }

    /**
     * Margen de una formula contra el precio de venta de su producto.
     *
     * @param \App\Models\Recipe $recipe
     * @param array $costo  Resultado de `cost` (se usa `unit_cost`).
     * @param \App\Models\User $owner
     * @return array  Ver `FormulaMarginHelper::margin`.
     */
    public static function margin_of_recipe($recipe, $costo, $owner)
    {
        $article = Article::where('id', $recipe->article_id)->where('user_id', $owner->id)->first();

        return FormulaMarginHelper::margin($costo['unit_cost'], $article, $owner, $recipe->min_margin_percentage);
    }

    /**
     * Insumos de una formula tal como los lee la pantalla de edicion: articulo, cantidad y unidad
     * de la formula, y la unidad de medida y el contenido del insumo (para mostrar "2,90 litro").
     *
     * @param \App\Models\Recipe $recipe
     * @return array  [['article_id', 'name', 'formula_amount', 'formula_unit', 'unidad_medida_id', 'medida']]
     */
    public static function inputs_of_recipe($recipe)
    {
        $insumos = [];

        foreach (self::parsed_from_recipe($recipe)['lines'] as $linea) {
            $insumos[] = [
                'article_id'       => (int) $linea['article']->id,
                'name'             => $linea['article']->name,
                'formula_amount'   => (float) $linea['formula_amount'],
                'formula_unit'     => $linea['formula_unit'],
                'unidad_medida_id' => $linea['article']->unidad_medida_id,
                'medida'           => $linea['article']->medida,
            ];
        }

        return $insumos;
    }
}
