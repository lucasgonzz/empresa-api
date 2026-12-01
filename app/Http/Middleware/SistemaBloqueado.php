<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Helpers\MostradorHelper;
use App\Http\Controllers\Helpers\SistemaBloqueadoHelper;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Corta el uso del sistema cuando administración lo bloqueó (misión cobranza-sincronia-y-bloqueo, 30/11/2026).
 *
 * Va al FINAL del grupo `api` del Kernel, después de `BloqueoPorActualizacion` y con el mismo molde: necesita la
 * sesión que Sanctum ya estableció. En cada request con usuario mira si el dueño tiene `sistema_bloqueado`; si
 * lo tiene, cierra la sesión del lado servidor (`logout` + `invalidate`) y contesta el 403 `sistema_bloqueado`.
 * La request siguiente ya es 401. Corta tanto la sesión del dueño como la de sus empleados.
 *
 * No toca:
 *  - la sesión maestra (el humo del pipeline y el soporte entran a mirar),
 *  - la sesión de soporte (token firmado del admin),
 *  - las rutas `api/admin-sync/*` (el admin tiene que poder desbloquear),
 *  - las requests sin usuario (el login se corta en `AuthController`).
 *
 * El costo en el camino caliente es una lectura cacheada 10 segundos por dueño y por PDO crudo (no suma al query
 * log); sin la columna o con la base caída no bloquea nada.
 */
class SistemaBloqueado
{
    /**
     * @param \Illuminate\Http\Request $request
     * @param \Closure                 $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // El canal del admin nunca se corta, ni siquiera con una sesión abierta en el mismo navegador.
        if ($request->is('api/admin-sync/*')) {
            return $next($request);
        }

        $user = $this->usuario_de_la_sesion();

        if (is_null($user)) {
            return $next($request);
        }

        // El acceso maestro y el de soporte entran a mirar aunque el sistema esté bloqueado.
        if (MostradorHelper::es_sesion_maestra($request)
            || ($request->hasSession() && $request->session()->has('acceso_soporte_token_id'))) {
            return $next($request);
        }

        /** Dueño del comercio al que pertenece el usuario de la sesión. */
        $owner_id = SistemaBloqueadoHelper::owner_id_de($user);

        if (!SistemaBloqueadoHelper::esta_bloqueado($owner_id)) {
            return $next($request);
        }

        // Sesión cerrada del lado servidor: el SPA recibe la marca ahora y un 401 en la próxima request.
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
        }

        // Los guards guardan al usuario en memoria: se sueltan para que nada más de este proceso lo siga viendo.
        Auth::forgetGuards();

        return SistemaBloqueadoHelper::respuesta_marca($owner_id);
    }

    /**
     * El usuario de la sesión, resuelto por el guard de Sanctum (cookie o Bearer), o null.
     *
     * @return \App\Models\User|null
     */
    private function usuario_de_la_sesion()
    {
        try {
            return Auth::guard('sanctum')->user();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
