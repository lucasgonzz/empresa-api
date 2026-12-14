<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Helpers\asistente_ia\IaAppHelper;
use App\Services\AsistenteIa\Mcp\McpOauthHelper;
use App\Services\AsistenteIa\Mcp\McpOauthInstalacionHelper;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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

        // Misión mcp-chatgpt-oauth: el access token de ChatGPT (OAuth) tiene su propia rama, ANTES de buscar un token de Sanctum.
        if (strpos((string) $bearer, McpOauthHelper::PREFIJO_ACCESS) === 0) {
            return $this->atender_token_oauth($request, $next, (string) $bearer);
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

    /**
     * La rama del access token OAuth de ChatGPT (misión mcp-chatgpt-oauth, 14/12/2026).
     *
     * Tiene que ser lo MÁS ESTRECHO posible, igual que la clave de Claude:
     *  1. Sólo el transporte exacto `api/mcp` (POST, GET o DELETE de McpController, HEAD cuenta como GET). Cualquier otra ruta
     *     del grupo `api`, tenga o no `auth:sanctum`, es 403 `fuera_del_mcp`: un token filtrado no abre el ERP ni administra su
     *     propia conexión.
     *  2. Si el OAuth está apagado o el token no sirve (inexistente, vencido, revocado, de otra dirección, de una persona que ya
     *     no puede) → 401 `token_no_valido` con `WWW-Authenticate` que manda a ChatGPT a re-autorizar.
     *  3. Si el request trae `Origin` y no es de la lista (`mcp_oauth.allowed_origins`) → 403 `origen_no_permitido` (protección
     *     contra DNS rebinding de la spec MCP; ChatGPT llama de servidor a servidor, sin Origin o con el suyo).
     *  4. Si todo cierra: la persona queda autenticada en el guard `sanctum` con el token OAuth como access token. Desde ahí
     *     `auth:sanctum`, la extensión, el gate del dueño, la prueba vencida, el bloqueo y la actualización corren solos.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  string  $bearer  El access token en claro (empieza con el prefijo de OAuth).
     * @return mixed
     */
    private function atender_token_oauth(Request $request, Closure $next, $bearer)
    {
        $acciones = [
            'App\\Http\\Controllers\\McpController@post' => 'POST',
            'App\\Http\\Controllers\\McpController@get' => 'GET',
            'App\\Http\\Controllers\\McpController@delete' => 'DELETE',
        ];
        $metodo = $request->isMethod('HEAD') ? 'GET' : strtoupper($request->method());
        $ruta = $request->route();
        $accion = is_object($ruta) ? $ruta->getActionName() : '';

        if (!(is_object($ruta) && $ruta->uri() === 'api/mcp' && isset($acciones[$accion]) && $acciones[$accion] === $metodo)) {
            return $this->rechazo('fuera_del_mcp');
        }

        $autenticado = McpOauthHelper::autenticar($bearer);

        if (is_null($autenticado)) {
            return $this->rechazo('token_no_valido', 401)
                ->header('WWW-Authenticate', McpOauthInstalacionHelper::www_authenticate(true));
        }

        $origen = $request->headers->get('Origin');

        if (!is_null($origen) && !in_array(rtrim((string) $origen, '/'), (array) config('mcp_oauth.allowed_origins', []), true)) {
            return $this->rechazo('origen_no_permitido');
        }

        $persona = $autenticado['persona']->withAccessToken($autenticado['token']);

        Auth::guard('sanctum')->setUser($persona);

        return $next($request);
    }

    private function rechazo($codigo, $estado = 403)
    {
        return response()->json([
            'code' => $codigo,
            'message' => 'Esta clave no está autorizada para esta operación. Usá la interfaz del sistema o el MCP de ComercioCity.',
        ], $estado, [], JSON_UNESCAPED_UNICODE);
    }
}
