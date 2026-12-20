<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\Helpers\caja\CajaVisibilidadHelper;
use App\Http\Controllers\Helpers\caja\DeleteCajaCompensacionHelper;
use App\Http\Controllers\Helpers\PruebaHitosHelper;
use App\Http\Controllers\Helpers\ChequeHelper;
use App\Http\Controllers\Helpers\currentAcount\CurrentAcountCajaHelper;
use App\Http\Controllers\Helpers\expense\ExpenseCajaHelper;
use App\Http\Controllers\Helpers\expense\ExpenseHelper;
use App\Http\Controllers\Helpers\cost_centers\CostCenterAllocationHelper;
use App\Models\Expense;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExpenseController extends Controller
{

    public function index($from_date = null, $until_date = null) {
        $models = $this->gastosDelRango($from_date, $until_date)->withAll()->get();
        return response()->json(['models' => $models], 200);
    }

    private function gastosDelRango($from_date, $until_date)
    {
        $models = Expense::where('expenses.user_id', $this->userId())
            ->orderBy('expenses.created_at', 'DESC');
        if (!is_null($from_date)) {
            if (!is_null($until_date)) {
                $models->whereDate('expenses.created_at', '>=', $from_date)
                    ->whereDate('expenses.created_at', '<=', $until_date);
            } else {
                $models->whereDate('expenses.created_at', $from_date);
            }
        }

        // Un empleado no ve los gastos con alguna caja que no ve en Tesorería (cubre listado y exportación).
        return CajaVisibilidadHelper::acotar_gastos_a_tesoreria($models, $this->userId(), $this->user(false));
    }

    /**
     * Busca el gasto en la cuenta del dueño y verifica que el actor vea todas sus cajas.
     * Los rechazos son respuestas (404 si no existe en la cuenta) o la excepción 403 de caja no visible.
     *
     * @param int $id Id del gasto.
     * @return \App\Models\Expense|\Illuminate\Http\JsonResponse El gasto, o la respuesta de rechazo.
     */
    private function gasto_de_la_cuenta($id)
    {
        $model = Expense::where('user_id', $this->userId())->where('id', $id)->first();

        if (is_null($model)) {
            return response()->json(['message' => 'El gasto no existe en tu cuenta.'], 404);
        }

        CajaVisibilidadHelper::validar_cajas_de_tesoreria(CajaVisibilidadHelper::caja_ids_de_gasto($model), $this->userId(), $this->user(false), true);

        return $model;
    }

    /**
     * Ids de caja de las filas de métodos de pago del payload de un gasto.
     *
     * @param mixed $filas `payment_methods` del request.
     * @return array
     */
    private function caja_ids_del_payload($filas)
    {
        $ids = [];

        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (is_array($fila) && !empty($fila['caja_id'])) {
                $ids[] = $fila['caja_id'];
            }
        }

        return $ids;
    }

    public function exportData(Request $request)
    {
        $persona = $this->user(false);
        abort_unless($persona && (
            empty($persona->owner_id) || $persona->admin_access || $persona->permissions->contains('slug', 'expense.index')
        ), 403);

        $fechas = $request->validate([
            'from_date' => 'required|date_format:Y-m-d',
            'until_date' => 'required|date_format:Y-m-d|after_or_equal:from_date',
        ]);

        $models = $this->datosDeExportacion($fechas['from_date'], $fechas['until_date']);

        return response()->json(['models' => $models]);
    }

    private function datosDeExportacion($desde, $hasta)
    {
        // Con READ COMMITTED, una sola consulta mantiene juntos los montos del gasto y sus pagos.
        $filas = $this->gastosDelRango($desde, $hasta)
            ->select('expenses.id', 'expenses.num', 'expenses.expense_concept_id',
                'expenses.amount', 'expenses.moneda_id', 'expenses.importe_iva', 'expenses.observations',
                'expenses.current_acount_payment_method_id', 'conceptos.name as concepto',
                'categorias.name as categoria', 'metodo_legacy.name as metodo_legacy',
                'pagos.id as pago_id', 'pagos.current_acount_payment_method_id as pago_metodo_id',
                'pagos.moneda_id as pago_moneda_id', 'pagos.amount as pago_importe', 'metodos.name as pago_metodo')
            ->selectRaw('DATE(expenses.created_at) as fecha_gasto')
            ->selectRaw('COALESCE(expenses.expense_category_id, conceptos.expense_category_id) as categoria_id')
            ->leftJoin('expense_concepts as conceptos', function ($join) {
                $join->on('conceptos.id', '=', 'expenses.expense_concept_id')
                    ->on('conceptos.user_id', '=', 'expenses.user_id');
            })
            ->leftJoin('expense_categories as categorias', function ($join) {
                $join->on('categorias.id', '=', DB::raw('COALESCE(expenses.expense_category_id, conceptos.expense_category_id)'))
                    ->on('categorias.user_id', '=', 'expenses.user_id');
            })
            ->leftJoin('current_acount_payment_methods as metodo_legacy', 'metodo_legacy.id', '=', 'expenses.current_acount_payment_method_id')
            ->leftJoin('expense_current_acount_payment_method as pagos', 'pagos.expense_id', '=', 'expenses.id')
            // El método puede haberse borrado y el pago seguir guardado en el pivot.
            ->leftJoin('current_acount_payment_methods as metodos', 'metodos.id', '=', 'pagos.current_acount_payment_method_id')
            ->orderBy('pagos.id')
            ->toBase()
            ->get();

        $gastos = [];
        foreach ($filas as $fila) {
            $id = $fila->id;
            $pago = $fila->pago_id === null ? null : [
                'expense_id' => $id,
                'current_acount_payment_method_id' => $fila->pago_metodo_id,
                'moneda_id' => $fila->pago_moneda_id,
                'amount' => $fila->pago_importe,
                'name' => $fila->pago_metodo,
            ];
            if (!isset($gastos[$id])) {
                unset($fila->pago_id, $fila->pago_metodo_id, $fila->pago_moneda_id, $fila->pago_importe, $fila->pago_metodo);
                $fila->pagos_exportacion = [];
                $gastos[$id] = $fila;
            }
            if ($pago !== null) {
                $gastos[$id]->pagos_exportacion[] = $pago;
            }
        }

        return array_values($gastos);
    }

    public function store(Request $request) {

        // Permiso de operación del empleado (H1): primero, antes de validar cajas o escribir.
        CajaVisibilidadHelper::exigir_permiso_de_operacion($this->user(false), 'expense.store', 'crear gastos');

        // Cajas de la cuenta y visibles en Tesorería para el actor: va PRIMERO, antes de cualquier otra
        // prevalidación, para que un 422 de apertura no revele datos de una caja ajena.
        CajaVisibilidadHelper::validar_cajas_de_tesoreria($this->caja_ids_del_payload($request->payment_methods), $this->userId(), $this->user(false));

        // Centros de costo (d1): con la clave `cost_center_allocations` el alta/edición corre dentro de una
        // transacción que valida y guarda la distribución (sin la clave este bloque no ejecuta nada).
        if (CostCenterAllocationHelper::applies($request)) {
            return CostCenterAllocationHelper::run_wrapped($request, 'expense', $this->userId(), function () use ($request) {
                return $this->store($request);
            });
        }

        /*
         * El alta en sí (transacción, desglose de métodos de pago, movimientos de caja) vive en
         * ExpenseHelper::crear() desde la misión agenda-tareas-calendario (14/9/2026), porque la
         * Agenda también da de alta gastos y el helper viejo lo hacía armando un Request falso
         * contra este método. Acá queda lo que es del HTTP: normalizar la moneda, prevalidar las
         * cajas para responder 422 sin escribir nada, y armar la respuesta. El payload y las
         * respuestas de `POST api/expense` no cambiaron.
         */
        $moneda_id = ExpenseHelper::normalizar_moneda_id($request->moneda_id);

        /*
         * Prevalidación de las cajas destino, ANTES de escribir nada. Es la misma que hace
         * CurrentAcountController::pago() desde el 21/8/2026, y la razón es idéntica: el alta de un
         * gasto crea el gasto, adjunta el desglose y recién después genera un movimiento de caja por
         * cada método de pago. Si la segunda caja nunca tuvo apertura, el flujo se cortaba ahí con el
         * gasto ya creado, el desglose ya adjunto y el egreso de la primera caja ya impactado: el
         * usuario veía un 500, reintentaba, y terminaba con el gasto duplicado.
         *
         * Reportado el 29/8/2026 sobre un gasto en pesos con una fila de efectivo en pesos y otra de
         * efectivo en dólares. El hotfix de agosto tapó este mismo agujero solo en cuenta corriente;
         * acá se cierra el camino del gasto, que había quedado como estaba.
         *
         * Este prechequeo detecta cajas nunca abiertas; el alta vuelve a validar el turno
         * vigente bajo lock dentro de la transacción y también rechaza las cajas cerradas.
         */
        $cajas_sin_apertura = CurrentAcountCajaHelper::cajas_sin_apertura_en_payload($request->payment_methods);

        if (count($cajas_sin_apertura)) {

            return response()->json([
                'message' => 'Las siguientes cajas nunca se abrieron: '.implode(', ', $cajas_sin_apertura).'. Hay que abrirlas para poder registrar el gasto.',
            ], 422);
        }

        /*
         * Los endosos de la fila de pago (misión cheques-endoso-y-bancos, 21/9/2026): una fila de
         * tipo cheque con `cheque_id` endosa ese cheque recibido en el gasto en vez de crear uno
         * nuevo. Misma razón que las cajas: el cheque se marca adentro de la transacción de
         * ExpenseHelper::crear(), y una fila que no se puede endosar tiene que frenar acá, con un
         * 422 que nombre el cheque, y no con un 500 desde adentro del alta.
         */
        $problemas_de_endoso = ChequeHelper::problemas_de_endoso_en_payload($request->payment_methods, $this->userId());

        if (count($problemas_de_endoso)) {

            return response()->json([
                'message' => implode('. ', $problemas_de_endoso).'.',
            ], 422);
        }

        $data = $request->only([
            'expense_concept_id',
            'amount',
            'importe_iva',
            'observations',
            'created_at',
            'payment_methods',
        ]);

        $data['moneda_id'] = $moneda_id;

        // El correlativo va como closure para que num() corra ADENTRO de la transacción del helper
        // y su lockForUpdate se sostenga hasta el commit (ver el docblock de ExpenseHelper::crear()).
        $model = ExpenseHelper::crear($data, $this->userId(), function () {
            return $this->num('expenses');
        });

        // Hito de la prueba gratuita (C2, misión prueba-experiencia-empresa): cero costo fuera de una prueba.
        PruebaHitosHelper::emitir('prueba.gasto', ['id' => (int) $model->id]);

        return response()->json(['model' => $this->fullModel('Expense', $model->id)], 201);
    }  

    public function show($id) 
    {
        $model = $this->gasto_de_la_cuenta($id);
        if ($model instanceof \Illuminate\Http\JsonResponse) {
            return $model;
        }

        /*
         * Antes pedía la relación `payment_methods`, que Expense no tiene: daba 500 para todos. El desglose
         * real es `current_acount_payment_methods` (con pivot); se expone también bajo la clave
         * `payment_methods` porque así lo lee la SPA (store/expense.js setModel, que usa `pm.pivot`).
         */
        $model->load('current_acount_payment_methods');
        $model->setRelation('payment_methods', $model->current_acount_payment_methods);
        return response()->json(['model' => $model], 200);
    }

    public function update(Request $request, $id) {

        CajaVisibilidadHelper::exigir_permiso_de_operacion($this->user(false), 'expense.update', 'editar gastos');

        // Existe en la cuenta y el actor ve todas sus cajas: antes de tocar nada (ni centros de costo).
        $gasto = $this->gasto_de_la_cuenta($id);
        if ($gasto instanceof \Illuminate\Http\JsonResponse) {
            return $gasto;
        }

        // Centros de costo (d1): con la clave `cost_center_allocations` el alta/edición corre dentro de una
        // transacción que valida y guarda la distribución (sin la clave este bloque no ejecuta nada).
        if (CostCenterAllocationHelper::applies($request)) {
            return CostCenterAllocationHelper::run_wrapped($request, 'expense', $this->userId(), function () use ($request, $id) {
                return $this->update($request, $id);
            }, $id);
        }
        return DB::transaction(function () use ($request, $id) {
            $model = Expense::find($id);
            $model->expense_concept_id                    = $request->expense_concept_id;
            $model->amount                                = $request->amount;
            $model->importe_iva                           = $request->importe_iva;
            $model->observations                          = $request->observations;
            $model->caja_id                               = 0;
            $model->created_at                            = $request->created_at;
            $model->save();

            /*
             * Tanda correctivos 2408, ítem 5: hasta hoy la edición de un gasto solo tocaba la
             * fila de expenses. El desglose por método de pago (pivot) y el movimiento de caja
             * quedaban con el monto viejo: el estado de resultados mostraba el monto nuevo y el
             * flujo/saldo de caja, el viejo.
             *
             * La SPA edita el gasto sin re-mandar el desglose (la tabla de métodos de pago del
             * form es de solo lectura), así que: (1) se reparte el monto nuevo entre los métodos
             * ya adjuntos en proporción a lo que cada uno pagaba, y (2) se sincronizan los
             * movimientos de caja del gasto con ese desglose y se recalculan los saldos. El
             * detalle de las dos operaciones vive en ExpenseCajaHelper.
             */
            ExpenseCajaHelper::escalar_desglose_por_nuevo_monto($model);

            ExpenseCajaHelper::editar_movimiento_caja($model);

            return response()->json(['model' => $this->fullModel('Expense', $model->id)], 200);
        });
    }

    public function destroy(Request $request, $id) {
        CajaVisibilidadHelper::exigir_permiso_de_operacion($this->user(false), 'expense.delete', 'eliminar gastos');

        // Existe en la cuenta y el actor ve todas sus cajas: antes de compensar o borrar.
        $model = $this->gasto_de_la_cuenta($id);
        if ($model instanceof \Illuminate\Http\JsonResponse) {
            return $model;
        }

        /** Flag enviado desde el modal de confirmación en SPA: compensar movimientos de caja al eliminar. */
        $compensar_caja = $request->boolean('compensar_caja');
        /** Helper compartido con ventas y cuenta corriente para validar cajas y generar movimientos inversos. */
        $helper_caja_compensacion = new DeleteCajaCompensacionHelper();
        if ($compensar_caja) {
            $model->loadMissing('current_acount_payment_methods', 'expense_concept');
            $cajas_cerradas = $helper_caja_compensacion->verificar_cajas_abiertas($model->current_acount_payment_methods);
            if (count($cajas_cerradas)) {
                return response()->json([
                    'message' => 'Las siguientes cajas están cerradas: '.implode(', ', $cajas_cerradas).'. Debe abrirlas para poder eliminar el gasto y compensar caja.',
                ], 422);
            }
        }

        /*
         * 🔴 Los cheques del gasto (misión cheque-endoso-deshacer-al-borrar-pago, 9/10/2026): el
         * recibido que el gasto endosó vuelve a la cartera y la copia emitida o el cheque nuevo se
         * borran. Hasta entonces el borrado no los tocaba: el recibido quedaba endosado en un gasto
         * que ya no existía. Si alguno ya se pagó o se rechazó, el gasto no se borra (422) y no se
         * toca nada: por eso esta mirada va ANTES de compensar la caja y de borrar las imágenes. Se
         * repite adentro de la transacción, con las filas bloqueadas, por si en el medio alguien
         * marcó el cheque.
         */
        $problemas_de_cheques = ChequeHelper::problemas_para_borrar_el_movimiento($model, $this->userId());

        if (count($problemas_de_cheques)) {
            return response()->json(['message' => ChequeHelper::mensaje_de_borrado_frenado($model, $problemas_de_cheques)], 422);
        }

        /*
         * La compensación de caja, los cheques y la baja, juntos en una transacción (hasta el
         * 9/10/2026 no había ninguna): un corte a mitad ya no deja la caja compensada con el gasto
         * vivo, ni el cheque devuelto a la cartera con el gasto que lo endosó todavía en pie.
         */
        DB::beginTransaction();

        try {

            $problemas_de_cheques = ChequeHelper::deshacer_cheques_del_movimiento($model, $this->userId());

            if (count($problemas_de_cheques)) {

                DB::rollBack();

                return response()->json(['message' => ChequeHelper::mensaje_de_borrado_frenado($model, $problemas_de_cheques)], 422);
            }

            if ($compensar_caja) {
                $notas_eliminacion = 'Eliminación de gasto';
                if (! is_null($model->expense_concept)) {
                    $notas_eliminacion .= ' — '.$model->expense_concept->name;
                }
                $helper_caja_compensacion->crear_movimientos_compensacion(
                    $model->current_acount_payment_methods,
                    DeleteCajaCompensacionHelper::MODEL_TYPE_EXPENSE,
                    null,
                    $notas_eliminacion
                );
            }

            $model->delete();

            DB::commit();

        } catch (\Throwable $e) {

            DB::rollBack();

            throw $e;
        }

        // Las imágenes, recién con la baja confirmada: un archivo borrado no vuelve con un rollback.
        ImageController::deleteModelImages($model);

        $this->sendDeleteModelNotification('Expense', $model->id);
        return response(null);
    }
}
