<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\Helpers\caja\CajaAperturaHelper;
use App\Http\Controllers\Helpers\caja\CajaCierreHelper;
use App\Http\Controllers\Helpers\caja\CajaLiquidacionHelper;
use App\Http\Controllers\Helpers\caja\CajaSucursalHelper;
use App\Http\Controllers\Helpers\caja\CajaVisibilidadHelper;
use App\Models\Caja;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CajaController extends Controller
{

    /**
     * Listado de cajas del comercio (dueño) con relaciones cargadas.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index() {
        $models = Caja::where('user_id', $this->userId())
                            ->orderBy('created_at', 'DESC')
                            ->withAll()
                            ->get();

        /*
         * Grupo 223 · Prompt 02: cada caja expone tres saldos en vez de uno.
         * `saldo_contable` es el saldo actual sin tocar (no se cambia esa fórmula). Los otros dos
         * se calculan con una sola query de agregación por caja (sin traer movimientos a memoria,
         * hay clientes con cajas de decenas de miles de movimientos).
         */
        // Usuario que pide (empleado o dueño): la visibilidad se mide sobre él, no sobre el dueño.
        $auth_user = $this->user(false);

        foreach ($models as $model) {

            // Marca ve_en_tesoreria / opera_en_vender / origen y, si es una caja ajena de un
            // empleado no administrador, anula los saldos: entonces ni se calculan (ahorra la
            // query de liquidez). El catálogo de cajas sigue completo: Vender, cheques y gastos
            // lo necesitan para elegir y mostrar nombres.
            if (!is_null($auth_user) && !CajaVisibilidadHelper::marcar($model, $auth_user)) {
                continue;
            }

            $model->saldo_contable = $model->saldo;

            $saldos_liquidez = CajaLiquidacionHelper::calcular_saldos_liquidez($model->id);

            $model->saldo_disponible = $saldos_liquidez['saldo_disponible'];
            $model->saldo_a_liquidar = $saldos_liquidez['saldo_a_liquidar'];
        }

        return response()->json(['models' => $models], 200);
    }

    /**
     * Grupo 223 · Prompt 02 — línea de tiempo de liquidaciones pendientes de una caja: ingresos
     * cuya `fecha_liquidacion_estimada` todavía no llegó, agrupados por día con el neto de cada uno.
     * Alimenta la línea de tiempo del prompt 03 y el flujo de caja del grupo 226.
     *
     * @param int $id Id de la caja.
     * @return \Illuminate\Http\JsonResponse
     */
    public function liquidaciones_pendientes($id) {

        // Ronda 2 (H2): la caja tiene que ser del dueño y, para un empleado, visible en Tesorería.
        $rechazo = CajaVisibilidadHelper::rechazo_de_caja_por_id($id, $this->userId(), $this->user(false));

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        /** Fecha de corte: solo ingresos que liquidan después de hoy. */
        $hoy = Carbon::today()->format('Y-m-d');

        $items = DB::table('movimiento_cajas')
                    ->where('caja_id', $id)
                    ->whereNotNull('ingreso')
                    ->whereNotNull('fecha_liquidacion_estimada')
                    ->whereDate('fecha_liquidacion_estimada', '>', $hoy)
                    ->selectRaw('fecha_liquidacion_estimada as fecha, SUM(COALESCE(monto_neto_estimado, ingreso)) as neto')
                    ->groupBy('fecha_liquidacion_estimada')
                    ->orderBy('fecha_liquidacion_estimada', 'ASC')
                    ->get();

        return response()->json(['models' => $items], 200);
    }

    /**
     * Crea la caja y persiste pivots: `users` (operación / vender) y `treasury_users` (visibilidad en tesorería).
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request) {
        $model = Caja::create([
            'num'                   => $this->num('cajas'),
            'name'                  => $request->name,
            'moneda_id'             => $request->moneda_id,
            'address_id'            => $request->address_id,
            'employee_id'            => $request->employee_id,
            'notas'                 => $request->notas,
            'recibe_transferencias_de_empleados' => $this->recibe_transferencias_del_pedido($request),
            'user_id'               => $this->userId(),
        ]);

        // GeneralHelper::attachModels($model, 'current_acount_payment_methods', $request->current_acount_payment_methods);

        GeneralHelper::attachModels($model, 'users', $request->input('users') ?? []);  // Sin la clave `users` el alta daba 500 (foreach sobre null).

        GeneralHelper::attachModels($model, 'treasury_users', $request->input('treasury_users') ?? []);

        // Sucursales adicionales donde se usa la caja (sólo si el pedido trae la clave `addresses`).
        $this->sincronizar_sucursales_adicionales($request, $model);
        
        $this->sendAddModelNotification('Caja', $model->id);
        return response()->json(['model' => $this->con_visibilidad($this->fullModel('Caja', $model->id))], 201);
    }  

    public function show($id) {

        // La caja tiene que ser del dueño de la cuenta: `fullModel` busca sólo por id y entregaba la de otro comercio.
        if (!Caja::where('id', $id)->where('user_id', $this->userId())->exists()) {
            return response()->json(['message' => 'La caja no existe en tu cuenta. Actualizá la pantalla y elegí otra.'], 404);
        }

        return response()->json(['model' => $this->con_visibilidad($this->fullModel('Caja', $id))], 200);
    }

    /**
     * Valor de `recibe_transferencias_de_empleados` para el alta: sólo el dueño, un administrador o una llamada sin
     * usuario pueden encenderlo; un empleado no administrador siempre crea la caja con la opción apagada.
     *
     * @param \Illuminate\Http\Request $request
     * @return bool
     */
    protected function recibe_transferencias_del_pedido(Request $request) {
        $auth_user = $this->user(false);

        if (!is_null($auth_user) && !CajaVisibilidadHelper::es_admin($auth_user)) {
            return false;
        }

        return filter_var($request->input('recibe_transferencias_de_empleados', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Suma a la caja devuelta los campos de visibilidad para el usuario autenticado, para que la fila
     * editada o creada no pierda la marca en el store de la SPA. Si el empleado no la ve en Tesorería,
     * sus saldos van en null (misma regla que el listado).
     *
     * @param \App\Models\Caja|null $caja Caja ya cargada con `withAll()`.
     * @return \App\Models\Caja|null La misma caja.
     */
    protected function con_visibilidad($caja) {
        $auth_user = $this->user(false);

        if (!is_null($caja) && !is_null($auth_user)) {
            CajaVisibilidadHelper::marcar($caja, $auth_user);
        }

        return $caja;
    }

    /**
     * Actualiza datos de la caja y sincroniza pivots, incluido `treasury_users` (lista vacía limpia la tabla pivot).
     *
     * @param \Illuminate\Http\Request $request
     * @param int|string $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request, $id) {

        // Ronda 2 (H2): caja del dueño y sólo dueño/administrador (si no, un empleado se anotaría en la lista de una caja ajena).
        $rechazo = $this->rechazo_de_edicion($id);

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        $model = Caja::find($id);
        $model->name                = $request->name;
        $model->notas               = $request->notas;
        $model->moneda_id           = $request->moneda_id;
        $model->address_id          = $request->address_id;
        $model->employee_id          = $request->employee_id;

        // Caja receptora de transferencias de empleados: sólo si el pedido trae la clave (una SPA vieja no la apaga).
        // Editar ya es sólo del dueño o un administrador (rechazo_de_edicion).
        if ($request->has('recibe_transferencias_de_empleados')) {
            $model->recibe_transferencias_de_empleados = filter_var($request->input('recibe_transferencias_de_empleados'), FILTER_VALIDATE_BOOLEAN);
        }

        $model->save();

        GeneralHelper::attachModels($model, 'current_acount_payment_methods', $request->current_acount_payment_methods);

        GeneralHelper::attachModels($model, 'users', $request->users);

        GeneralHelper::attachModels($model, 'treasury_users', $request->input('treasury_users') ?? []);

        // Sucursales adicionales donde se usa la caja (sólo si el pedido trae la clave `addresses`).
        $this->sincronizar_sucursales_adicionales($request, $model);
        
        $this->sendAddModelNotification('Caja', $model->id);
        return response()->json(['model' => $this->con_visibilidad($this->fullModel('Caja', $model->id))], 200);
    }

    /**
     * Rechazo común de update y destroy: 404 si la caja no es del dueño y 403 si el actor no es dueño ni administrador
     * (no existe un permiso caja.update / caja.delete en el catálogo: editar y borrar cajas es de la administración).
     *
     * @param int|string $id Id de la caja.
     * @return \Illuminate\Http\JsonResponse|null El rechazo, o null si puede seguir.
     */
    protected function rechazo_de_edicion($id) {

        $auth_user = $this->user(false);

        $rechazo = CajaVisibilidadHelper::rechazo_de_caja_por_id($id, $this->userId(), $auth_user);

        // La visibilidad no alcanza para editar: se mira el rol aunque la caja se vea.
        if (!is_null($rechazo) && $rechazo->getStatusCode() === 404) {
            return $rechazo;
        }

        if (!is_null($auth_user) && !CajaVisibilidadHelper::es_admin($auth_user)) {
            return response()->json(['message' => 'Sólo el dueño o un administrador puede editar o eliminar cajas. Pedile el cambio al dueño.'], 403);
        }

        return $rechazo;
    }

    function abrir_caja($caja_id) {

        $rechazo = CajaVisibilidadHelper::rechazo_de_caja_por_id($caja_id, $this->userId(), $this->user(false));

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        $helper = new CajaAperturaHelper($caja_id);
        $helper->abrir_caja();

        return response()->json(['model' => $this->fullModel('Caja', $caja_id)], 200);
    }

    function cerrar_caja($caja_id) {

        $rechazo = CajaVisibilidadHelper::rechazo_de_caja_por_id($caja_id, $this->userId(), $this->user(false));

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        $helper = new CajaCierreHelper($caja_id);
        $helper->cerrar_caja();

        return response()->json(['model' => $this->fullModel('Caja', $caja_id)], 200);
    }

    /**
     * Sincroniza las sucursales adicionales de la caja. Sólo toca el pivote si el pedido trae la
     * clave `addresses`; sin la clave (SPA vieja) queda como está. Si la caja pasó a "todas"
     * (`address_id` null) el pivote se vacía, porque ya no tiene sentido.
     *
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Caja $model Caja ya guardada.
     * @return void
     */
    protected function sincronizar_sucursales_adicionales(Request $request, Caja $model) {
        if (!$request->has('addresses') && !empty($model->address_id)) {
            return;
        }

        GeneralHelper::attachModels(
            $model,
            'addresses',
            CajaSucursalHelper::normalizar_sucursales_adicionales($request->input('addresses'), $model, $this->userId())
        );
    }

    public function destroy($id) {

        // Ronda 2 (H2): igual que update.
        $rechazo = $this->rechazo_de_edicion($id);

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        $model = Caja::find($id);
        ImageController::deleteModelImages($model);
        // El pivote de sucursales adicionales no tiene FK: se limpia a mano.
        $model->addresses()->detach();
        $model->delete();
        $this->sendDeleteModelNotification('Caja', $model->id);
        return response(null);
    }
}
