<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Helpers\asistente_ia\IaAppHelper;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Las credenciales de máquina no son una segunda entrada a todo el ERP.
 * Sanctum autentica el token, pero no aplica sus habilidades automáticamente. Además prioriza
 * la cookie: por eso esta frontera mira el Bearer explícito aunque también haya sesión web.
 * No identifica scripts dentro de un navegador: con una cookie válida tienen los mismos
 * permisos que la interfaz; esta frontera delimita credenciales, no prueba presencia humana.
 */
class DelimitarAccesoPorToken
{
    public function handle(Request $request, Closure $next)
    {
        $bearer = $request->bearerToken();

        if (is_null($bearer) || trim((string) $bearer) === '') {
            return $next($request);
        }

        $ruta = $request->route();
        $con_sanctum = is_object($ruta) && in_array('auth:sanctum', $ruta->gatherMiddleware(), true);
        $token = PersonalAccessToken::findToken((string) $bearer);

        if (is_null($token)) {
            // Un webhook o admin-sync conserva su autenticación propia; no usa este token.
            return $con_sanctum ? $this->rechazo('token_no_valido', 401) : $next($request);
        }

        $habilidades = is_array($token->abilities) ? array_values($token->abilities) : [];

        /*
         * Una clave del MCP son exactamente `['mcp']` o, con el permiso «Puede importar Excel» prendido (misión
         * mcp-listas-excel), `['mcp','mcp:importar_excel']` en cualquier orden. Cualquier otra combinación (el permiso suelto,
         * mezclado con otra habilidad o con `*`) NO es una clave del MCP y cae al rechazo de más abajo: el permiso nuevo no abre
         * nada más que lo que ya abría `mcp`, y a eso sólo en el transporte exacto.
         */
        $es_clave_mcp = $habilidades === ['mcp']
            || (count($habilidades) === 2 && in_array('mcp', $habilidades, true) && in_array('mcp:importar_excel', $habilidades, true));

        if ($es_clave_mcp) {
            $acciones = [
                'App\\Http\\Controllers\\McpController@post' => 'POST',
                'App\\Http\\Controllers\\McpController@get' => 'GET',
                'App\\Http\\Controllers\\McpController@delete' => 'DELETE',
            ];
            $metodo = $request->isMethod('HEAD') ? 'GET' : strtoupper($request->method());
            $accion = is_object($ruta) ? $ruta->getActionName() : '';

            // La ruta resuelta debe ser el transporte exacto, no su prefijo ni un alias nuevo.
            if (is_object($ruta) && $ruta->uri() === 'api/mcp'
                && isset($acciones[$accion]) && $acciones[$accion] === $metodo) {
                return $next($request);
            }

            return $this->rechazo('fuera_del_mcp');
        }

        if ($habilidades === [IaAppHelper::HABILIDAD]) {
            return IaAppHelper::ruta_permitida($request)
                ? $next($request) : $this->rechazo('fuera_de_la_app');
        }

        // No convertir un token con '*', habilidades mezcladas o futuras en acceso general.
        return $con_sanctum ? $this->rechazo('token_no_autorizado') : $next($request);
    }

    private function rechazo($codigo, $estado = 403)
    {
        return response()->json([
            'code' => $codigo,
            'message' => 'Esta clave no está autorizada para esta operación. Usá la interfaz del sistema o el MCP de ComercioCity.',
        ], $estado, [], JSON_UNESCAPED_UNICODE);
    }
}
