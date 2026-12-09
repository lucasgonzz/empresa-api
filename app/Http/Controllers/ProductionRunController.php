<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\formulas\CancelProductionRunHelper;
use App\Http\Controllers\Helpers\formulas\ProductionPlanHelper;
use App\Http\Controllers\Helpers\formulas\ProductionRunHelper;
use App\Http\Controllers\Helpers\formulas\ProductionRunSheetHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Pdf\ProductionRunPdf;
use App\Models\ProductionBatch;
use App\Models\Recipe;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Endpoints de las ordenes de produccion de un paso de "Formulas y produccion" (mision
 * formulas-produccion-lotes, a2a). Todos van bajo `auth:sanctum` +
 * `check_extencion_empresa:formulas_produccion`. La logica vive en
 * `App\Http\Controllers\Helpers\formulas\*`.
 *
 * Una orden es un `production_batches` con `is_production_run = 1`; Produccion V2 no la lista.
 */
class ProductionRunController extends Controller
{
    /**
     * Listado paginado (`page`, `per_page`) de ordenes del dueño, las mas nuevas primero.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse  ['models' => ordenes con producto y estado].
     */
    public function index(Request $request)
    {
        $ordenes = ProductionBatch::where('user_id', $this->userId())
            ->where('is_production_run', 1)
            ->with('article:id,name', 'production_batch_status', 'inputs.article:id,name', 'output_lot')
            ->orderBy('run_number', 'DESC')
            ->paginate((int) $request->input('per_page', 20));

        foreach ($ordenes->items() as $orden) {
            $orden->makeHidden(['amounts_by_status', 'amounts_by_provider']);
            $this->sumar_lotes_a_insumos($orden);
        }

        return response()->json(['models' => $ordenes], 200);
    }

    /**
     * Una orden con sus insumos consumidos y su lote.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model' => orden].
     */
    public function show($id)
    {
        $orden = $this->orden_del_dueno($id);

        if (is_null($orden)) {
            return response()->json(['message' => 'No encontramos la orden'], 404);
        }

        return response()->json(['model' => $this->orden_completa($orden->id)], 200);
    }

    /**
     * Vista previa: que insumos y lotes usaria la orden, a que costo y con que lote de producto.
     * No escribe nada.
     *
     * @param \Illuminate\Http\Request $request  recipe_id, amount, address_id, to_address_id,
     *        production_date, lot_code, expiration_date, obtained_amount, inputs.
     * @return \Illuminate\Http\JsonResponse  El plan de `ProductionRunHelper::plan`.
     */
    public function preview(Request $request)
    {
        $receta = $this->receta_del_dueno($request->recipe_id);

        if (is_null($receta)) {
            return response()->json(['message' => 'Elegí la fórmula que querés producir.'], 422);
        }

        return response()->json(ProductionRunHelper::plan($receta, $request->all(), $this->userId()), 200);
    }

    /**
     * Confirma la orden: 201 con la orden nueva; 200 con la misma orden si el `client_token` ya
     * se habia usado; 422 con `message` si algo impide producir.
     *
     * @param \Illuminate\Http\Request $request  Igual que `preview` mas `allow_missing_stock` y `client_token`.
     * @return \Illuminate\Http\JsonResponse  ['model' => orden].
     */
    public function store(Request $request)
    {
        $receta = $this->receta_del_dueno($request->recipe_id);

        if (is_null($receta)) {
            return response()->json(['message' => 'Elegí la fórmula que querés producir.'], 422);
        }

        try {
            list($orden, $creada) = ProductionRunHelper::confirm($receta, $request->all(), $this->userId());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['model' => $this->orden_completa($orden->id)], $creada ? 201 : 200);
    }

    /**
     * Anula la orden y devuelve los insumos a sus lotes.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model' => orden anulada]; 422 con `message` si no se puede.
     */
    public function cancel($id)
    {
        try {
            $orden = CancelProductionRunHelper::cancel($id, $this->userId());
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'No encontramos la orden'], 404);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['model' => $this->orden_completa($orden->id)], 200);
    }

    /**
     * Parte de produccion en PDF (ruta web `production-run/pdf/{id}`, tras `descarga.comercio`):
     * 403 sin la extension de formulas, 404 si no es una orden de un paso del dueño; `?day=1`
     * imprime las ordenes no anuladas de la misma fecha.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id  Id de la orden.
     * @return \Illuminate\Http\Response  El PDF, o el error.
     */
    public function pdf(Request $request, $id)
    {
        if (!UserHelper::hasExtencion('formulas_produccion')) {
            return response()->json(['message' => 'No tenés habilitado Fórmulas y producción'], 403);
        }

        $orden = $this->orden_del_dueno($id);

        if (is_null($orden)) {
            abort(404);
        }

        $partes = filter_var($request->input('day'), FILTER_VALIDATE_BOOLEAN)
            ? ProductionRunSheetHelper::sheets_of_day($orden)
            : [ProductionRunSheetHelper::sheet($orden)];

        $usuario = UserHelper::user();

        $pdf = new ProductionRunPdf($partes, is_null($usuario) ? '' : $usuario->company_name);

        return response($pdf->render(), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="parte-de-produccion.pdf"');
    }

    /**
     * Receta del dueño por id (null si no existe o es de otro comercio).
     *
     * @param int|null $id
     * @return \App\Models\Recipe|null
     */
    protected function receta_del_dueno($id)
    {
        if (empty($id)) {
            return null;
        }

        return Recipe::where('id', $id)->where('user_id', $this->userId())->first();
    }

    /**
     * Orden del dueño por id (solo ordenes de un paso).
     *
     * @param int $id
     * @return \App\Models\ProductionBatch|null
     */
    protected function orden_del_dueno($id)
    {
        return ProductionBatch::where('id', $id)
            ->where('user_id', $this->userId())
            ->where('is_production_run', 1)
            ->first();
    }

    /**
     * Orden con lo que muestra el detalle: producto, estado, insumos con su articulo y lote creado.
     *
     * @param int $id
     * @return \App\Models\ProductionBatch
     */
    protected function orden_completa($id)
    {
        $orden = $this->fullModel('ProductionBatch', $id);

        $orden->load('inputs.article', 'output_lot');

        $orden->makeHidden(['amounts_by_status', 'amounts_by_provider']);

        $this->sumar_lotes_a_insumos($orden);

        // a2b: los pedidos que cubre una orden planificada desde pedidos.
        $orden->setAttribute('sales', ProductionPlanHelper::sales_of_run($orden->id, $this->userId()));

        return $orden;
    }

    /**
     * Le agrega a cada insumo de la orden `lots` = [{code, expiration_date, amount}]: los lotes de
     * los que salio, leidos de la firma de su movimiento de stock (vacio si el insumo no usa lotes).
     *
     * @param \App\Models\ProductionBatch $orden  Con la relacion `inputs` cargada.
     * @return void
     */
    protected function sumar_lotes_a_insumos($orden)
    {
        foreach ($orden->inputs as $insumo) {

            $lotes = [];

            if (!is_null($insumo->stock_movement_id)) {

                $filas = \Illuminate\Support\Facades\DB::table('stock_movement_lots as sml')
                    ->join('article_lots as lote', 'lote.id', '=', 'sml.article_lot_id')
                    ->where('sml.stock_movement_id', $insumo->stock_movement_id)
                    ->where('sml.amount', '<', 0)
                    ->orderBy('sml.id')
                    ->select('lote.code', 'lote.expiration_date', 'sml.amount')
                    ->get();

                foreach ($filas as $fila) {
                    $lotes[] = ['code' => $fila->code, 'expiration_date' => $fila->expiration_date, 'amount' => abs((float) $fila->amount)];
                }
            }

            $insumo->setAttribute('lots', $lotes);
        }
    }
}
