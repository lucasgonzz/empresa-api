<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\sale\DevolucionesDeLaVentaHelper;
use App\Http\Controllers\Helpers\sale\ListadoVentasHelper;
use App\Models\Client;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Devoluciones de una venta (grupo «Devoluciones» de la venta abierta). La lógica vive en
 * DevolucionesDeLaVentaHelper. Controlador aparte: DevolucionesController es la zona de ARCA / facturar a
 * terceros y SaleController ya está muy cargado.
 *
 * Extiende `Controller` (como todos los controladores reales); `CommonLaravel/__base_controller` es sólo la
 * plantilla para copiar.
 */
class DevolucionesDeVentaController extends Controller
{
    /**
     * Devoluciones de la venta con sus artículos, el total y si se facturaron en ARCA.
     *
     * Incluye ventas eliminadas (se pueden abrir desde el reporte). 404 si la venta no es del negocio.
     *
     * @param int $sale_id
     * @return \Illuminate\Http\JsonResponse {devoluciones: [...]} o 404
     */
    public function index($sale_id)
    {
        $sale = Sale::withTrashed()->where('user_id', $this->userId())->find($sale_id);

        if (is_null($sale)) {
            return response()->json(['message' => 'La venta no existe.'], 404);
        }

        return response()->json(['devoluciones' => DevolucionesDeLaVentaHelper::de_la_venta($sale)], 200);
    }

    /** Permiso del módulo de Devoluciones. */
    const PERMISO_DEVOLUCIONES = 'devolucion.store';

    /**
     * Cantidad o tabla liviana de devoluciones de un cliente (misión historial-devoluciones-cliente).
     *
     * @param \Illuminate\Http\Request $request Con `count_only=1` para devolver sólo la cantidad.
     * @param int $client_id
     * @return \Illuminate\Http\JsonResponse {cantidad} o {devoluciones: [...]}, 403 o 404
     */
    public function index_del_cliente(Request $request, $client_id)
    {
        $rechazo = $this->rechazo_del_cliente($client_id);

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        if ($request->boolean('count_only')) {
            return response()->json(['cantidad' => DevolucionesDeLaVentaHelper::cantidad_del_cliente($this->userId(), $client_id)], 200);
        }

        return response()->json(['devoluciones' => DevolucionesDeLaVentaHelper::lista_del_cliente($this->userId(), $client_id)], 200);
    }

    /**
     * Detalle de una devolución del cliente (tarjeta de la venta más su venta).
     *
     * @param int $client_id
     * @param int $return_id
     * @return \Illuminate\Http\JsonResponse {devolucion}, 403 o 404
     */
    public function show_del_cliente($client_id, $return_id)
    {
        $rechazo = $this->rechazo_del_cliente($client_id);

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        $devolucion = DevolucionesDeLaVentaHelper::detalle_del_cliente($this->userId(), $client_id, $return_id);

        if (is_null($devolucion)) {
            return response()->json(['message' => 'La devolución no existe.'], 404);
        }

        return response()->json(['devolucion' => $devolucion], 200);
    }

    /**
     * Venta original de una devolución del cliente, con el modelo del modal de ventas. La venta eliminada
     * sigue consultable; se aplican el alcance de sucursal/empleado y los días anteriores del listado de
     * ventas.
     *
     * @param int $client_id
     * @param int $return_id
     * @return \Illuminate\Http\JsonResponse {model}, 403 o 404
     */
    public function sale_del_cliente($client_id, $return_id)
    {
        $rechazo = $this->rechazo_del_cliente($client_id);

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        $sale_id = DevolucionesDeLaVentaHelper::venta_del_cliente($this->userId(), $client_id, $return_id);

        if (is_null($sale_id)) {
            return response()->json(['message' => 'La devolución no tiene una venta para abrir.'], 404);
        }

        $query = Sale::withTrashed()->where('sales.id', $sale_id);
        ListadoVentasHelper::aplicar_alcance($query);

        if (ListadoVentasHelper::solo_hoy_permitido()) {
            $query->whereDate('sales.created_at', Carbon::today()->toDateString());
        }

        if (!$query->exists()) {
            return response()->json(['message' => 'La venta no existe.'], 404);
        }

        return response()->json(['model' => $this->fullModel('Sale', $sale_id)], 200);
    }

    /**
     * Rechazo común de los GET por cliente: 403 sin permiso de Devoluciones y 404 si el cliente no es del
     * comercio.
     *
     * @param int $client_id
     * @return \Illuminate\Http\JsonResponse|null Null si puede seguir.
     */
    protected function rechazo_del_cliente($client_id)
    {
        if (!$this->tiene_permiso(self::PERMISO_DEVOLUCIONES)) {
            return response()->json(['message' => 'No tenés permiso para ver las devoluciones.'], 403);
        }

        if (!Client::where('user_id', $this->userId())->where('id', $client_id)->exists()) {
            return response()->json(['message' => 'El cliente no existe.'], 404);
        }

        return null;
    }

    /**
     * ¿El usuario autenticado tiene el permiso? El dueño y el acceso de administrador pueden todo. Se lee el
     * guard `web` primero (mismo criterio que VentasEliminadasController).
     *
     * @param string $slug
     * @return bool
     */
    protected function tiene_permiso($slug)
    {
        $usuario_web = Auth::guard('web')->user();
        $usuario = is_null($usuario_web) ? $this->user(false) : $usuario_web;

        if (is_null($usuario)) {
            return false;
        }

        if (is_null($usuario->owner_id) || $usuario->admin_access) {
            return true;
        }

        return $usuario->permissions->contains('slug', $slug);
    }
}
