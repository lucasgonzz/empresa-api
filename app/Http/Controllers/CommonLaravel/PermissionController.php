<?php

namespace App\Http\Controllers\CommonLaravel;

use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\AssignedClientsScopeHelper;
use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\PermissionEmpresa;
use Illuminate\Http\Request;

class PermissionController extends Controller
{
    function index() {
        // El orden (grupos de arriba hacia abajo y, dentro de cada uno, entrar -> crear -> editar ->
        // eliminar) lo fija el catalogo: sin esto salia por id, distinto en cada base.
        $permisos = PermissionEmpresa::all();

        // Misión soporte-t241-m78: «Ver sólo los clientes asignados» se ofrece únicamente si el dueño prendió la
        // opción del negocio. Apagada, la pantalla de Empleados queda idéntica a la de siempre. Un empleado que
        // ya lo tenga lo conserva: la SPA guarda la relación del empleado, no este catálogo.
        $owner = UserHelper::user(true);
        $option_enabled = $owner && (int) \Illuminate\Support\Facades\DB::table('users')
                                        ->where('id', $owner->id)
                                        ->value(AssignedClientsScopeHelper::OPTION_COLUMN) === 1;

        if (!$option_enabled) {
            $permisos = $permisos->reject(function ($permiso) {
                return $permiso->slug === AssignedClientsScopeHelper::PERMISSION_SLUG;
            })->values();
        }

        $models = PermisosCatalogoHelper::conPalabrasClave(PermisosCatalogoHelper::ordenar($permisos));
        return response()->json(['models' => $models], 200);
    }
}
