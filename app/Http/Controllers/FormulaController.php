<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\formulas\FormulaHelper;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Endpoints de las formulas de "Formulas y produccion" (mision formulas-produccion-lotes, a2a).
 * Todos van bajo `auth:sanctum` + `check_extencion_empresa:formulas_produccion`. La logica vive en
 * `App\Http\Controllers\Helpers\formulas\*`; el controlador solo traduce request y respuesta.
 *
 * Una formula es la receta del producto con su ruta por defecto: el `id` que devuelven y reciben
 * estos endpoints es el de la receta (`recipes.id`).
 */
class FormulaController extends Controller
{
    /**
     * Listado de formulas con su costo por unidad.
     *
     * @return \Illuminate\Http\JsonResponse  ['models' => [receta + article_name + inputs_count + cost]].
     */
    public function index()
    {
        return response()->json(['models' => FormulaHelper::listar($this->userId())], 200);
    }

    /**
     * Una formula con su costo teorico.
     *
     * @param int $id  Id de la receta.
     * @return \Illuminate\Http\JsonResponse  ['model' => receta, 'cost' => costo].
     */
    public function show($id)
    {
        $receta = $this->receta_del_dueno($id);

        if (is_null($receta)) {
            return response()->json(['message' => 'No encontramos la fórmula'], 404);
        }

        return response()->json($this->respuesta_de($receta), 200);
    }

    /**
     * Crea una formula (receta + ruta por defecto + insumos). Los errores de negocio salen como 422.
     *
     * @param \Illuminate\Http\Request $request  article_id, yield_amount, waste_percentage,
     *        fixed_cost_percentage, inputs [{article_id, formula_amount, formula_unit}].
     * @return \Illuminate\Http\JsonResponse  201 ['model' => receta, 'cost' => costo].
     */
    public function store(Request $request)
    {
        try {
            $receta = FormulaHelper::save($request->all(), $this->userId(), $this);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->respuesta_de($receta), 201);
    }

    /**
     * Actualiza una formula existente.
     *
     * @param \Illuminate\Http\Request $request  Mismo body que `store`.
     * @param int $id  Id de la receta.
     * @return \Illuminate\Http\JsonResponse  200 ['model' => receta, 'cost' => costo].
     */
    public function update(Request $request, $id)
    {
        $receta = $this->receta_del_dueno($id);

        if (is_null($receta)) {
            return response()->json(['message' => 'No encontramos la fórmula'], 404);
        }

        try {
            $receta = FormulaHelper::save($request->all(), $this->userId(), $this, $receta);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->respuesta_de($receta), 200);
    }

    /**
     * Costo teorico de una formula que todavia no se guardo (misma entrada que `store`, no escribe).
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse  ['cost' => costo].
     */
    public function preview_cost(Request $request)
    {
        try {
            $parsed = FormulaHelper::parse($request->all(), $this->userId());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['cost' => FormulaHelper::cost($parsed, User::find($this->userId()))], 200);
    }

    /**
     * "Usar como costo del articulo": copia el costo por unidad de la formula al costo del producto
     * y recalcula su precio final.
     *
     * @param int $id  Id de la receta.
     * @return \Illuminate\Http\JsonResponse  ['cost' => costo usado].
     */
    public function use_cost($id)
    {
        $receta = $this->receta_del_dueno($id);

        if (is_null($receta)) {
            return response()->json(['message' => 'No encontramos la fórmula'], 404);
        }

        try {
            $costo = FormulaHelper::use_cost($receta, $this->userId());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['cost' => $costo], 200);
    }

    /**
     * Receta del dueño por id (null si no existe o es de otro comercio).
     *
     * @param int $id
     * @return \App\Models\Recipe|null
     */
    protected function receta_del_dueno($id)
    {
        return Recipe::where('id', $id)->where('user_id', $this->userId())->first();
    }

    /**
     * Respuesta de show / store / update: la receta completa y su costo teorico.
     *
     * @param \App\Models\Recipe $receta
     * @return array  ['model' => receta con todo, 'cost' => costo, 'margin' => margen contra el precio].
     */
    protected function respuesta_de($receta)
    {
        $owner = User::find($this->userId());

        $costo = FormulaHelper::cost(FormulaHelper::parsed_from_recipe($receta), $owner);

        $modelo = $this->fullModel('Recipe', $receta->id);

        // Insumos con unidad de la formula y de stock, que lee la pantalla de edicion.
        $modelo->setAttribute('inputs', FormulaHelper::inputs_of_recipe($receta));

        // a2b: margen contra el precio de venta del producto.
        return ['model' => $modelo, 'cost' => $costo, 'margin' => FormulaHelper::margin_of_recipe($receta, $costo, $owner)];
    }
}
