<?php

namespace App\Http\Controllers;

use App\Services\AsistenteIa\Mcp\McpOauthHelper;
use App\Services\AsistenteIa\Mcp\McpOauthInstalacionHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Servidor de autorización OAuth 2.1 del MCP de empresa para ChatGPT (misión mcp-chatgpt-oauth, 14/12/2026): registro
 * dinámico, pantalla de consentimiento (con documento y contraseña del sistema) y endpoint de token.
 *
 * Delgado a propósito: la validación, los códigos y los tokens están en {@see McpOauthHelper}. Acá sólo se resuelve lo HTTP.
 * Con `mcp_oauth.enabled = false` todo da 404. (Extiende `Controller`, como el resto de los controladores del MCP.)
 */
class McpOauthController extends Controller
{
    /**
     * `POST /api/mcp/oauth/register`: registro dinámico de un cliente (DCR).
     *
     * @param  \Illuminate\Http\Request  $request  Cuerpo JSON `{redirect_uris, client_name?, …}`.
     * @return JsonResponse  201 con el cliente, o 400 `{error, error_description}`.
     */
    public function registrar(Request $request): JsonResponse
    {
        if (!McpOauthInstalacionHelper::habilitado()) {

            return response()->json(['message' => 'No encontrado.'], 404);
        }

        $entrada = $request->isJson() ? $request->json()->all() : $request->request->all();

        $resultado = McpOauthHelper::registrar_cliente(is_array($entrada) ? $entrada : []);

        if (!$resultado['ok']) {

            return response()->json(
                ['error' => $resultado['error'], 'error_description' => $resultado['descripcion']],
                400,
                ['Cache-Control' => 'no-store'],
                JSON_UNESCAPED_UNICODE
            );
        }

        return response()->json($resultado['cliente'], 201, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
