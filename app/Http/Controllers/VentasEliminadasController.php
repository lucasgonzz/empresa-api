<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\RangoFechasReporteHelper;
use App\Http\Controllers\Helpers\sale\VentasEliminadasHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Reporte de ventas eliminadas (Reportes → Estado de Resultados): resumen del período, lista con motivo y
 * quién, y la venta abierta en modo lectura. La lógica vive en VentasEliminadasHelper.
 *
 * Extiende `Controller` (como todos los controladores reales); `CommonLaravel/__base_controller` es sólo la
 * plantilla para copiar.
 */
class VentasEliminadasController extends Controller
{
    /** Permiso para ver ventas (el mismo que abre la pantalla de Ventas). */
    const PERMISO_VER_VENTAS = 'sale.index';

    /**
     * Resumen y lista de las ventas eliminadas del período.
     *
     * @param \Illuminate\Http\Request $request Con `desde` y `hasta` (Y-m-d).
     * @return \Illuminate\Http\JsonResponse {cantidad, total_pesos, total_dolares, ventas}, 403 o 422
     */
    public function index(Request $request)
    {
        if (!$this->tiene_permiso(self::PERMISO_VER_VENTAS)) {
            return $this->sin_permiso();
        }

        $rango_invalido = RangoFechasReporteHelper::validar($request->query('desde'), $request->query('hasta'));

        if (!is_null($rango_invalido)) {
            return $rango_invalido;
        }

        return response()->json(
            VentasEliminadasHelper::resumen_y_lista($this->userId(), $request->query('desde'), $request->query('hasta')),
            200
        );
    }

    /**
     * Una venta eliminada con todo lo de una venta abierta (artículos, pagos, historial de bajas).
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse {model}, 403 o 404 si no es una venta eliminada del negocio
     */
    public function show($id)
    {
        if (!$this->tiene_permiso(self::PERMISO_VER_VENTAS)) {
            return $this->sin_permiso();
        }

        $venta_id = VentasEliminadasHelper::venta_eliminada($this->userId(), $id);

        if (is_null($venta_id)) {
            return response()->json(['message' => 'La venta no existe o no fue eliminada.'], 404);
        }

        return response()->json(['model' => $this->fullModel('Sale', $venta_id)], 200);
    }

    /**
     * Respuesta 403 de quien no puede ver ventas.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function sin_permiso()
    {
        return response()->json(['message' => 'No tenés permiso para ver las ventas.'], 403);
    }

    /**
     * Usuario que hace el pedido: el del guard `web` si lo hay y, si no, el de la sesión de siempre.
     *
     * Sanctum resuelve primero el guard `web` (así arma su propio usuario), de modo que en producción los dos
     * coinciden. Se mira `web` primero porque el guard de Sanctum guarda al usuario en memoria: en un proceso
     * que sirve varios pedidos seguidos (la suite de tests, un worker de larga vida) un cambio de usuario no se
     * vería y el permiso se evaluaría contra el anterior.
     *
     * @return \App\Models\User|null
     */
    protected function usuario_logueado()
    {
        $usuario_web = Auth::guard('web')->user();

        return is_null($usuario_web) ? $this->user(false) : $usuario_web;
    }

    /**
     * ¿El usuario autenticado tiene el permiso? El dueño y el acceso de administrador pueden todo.
     *
     * @param string $slug
     * @return bool
     */
    protected function tiene_permiso($slug)
    {
        $usuario = $this->usuario_logueado();

        if (is_null($usuario)) {
            return false;
        }

        if (is_null($usuario->owner_id) || $usuario->admin_access) {
            return true;
        }

        return $usuario->permissions->contains('slug', $slug);
    }
}
