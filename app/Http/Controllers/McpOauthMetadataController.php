<?php

namespace App\Http\Controllers;

use App\Services\AsistenteIa\Mcp\McpOauthInstalacionHelper;
use Illuminate\Http\JsonResponse;

/**
 * Los documentos de descubrimiento OAuth del MCP de empresa (misión mcp-chatgpt-oauth, 14/12/2026): los
 * `/.well-known/…` que ChatGPT lee antes de conectarse. Se sirven desde `routes/web.php` y son públicos por diseño: no
 * llevan ningún dato privado, sólo las direcciones del servidor y el nombre del negocio.
 *
 * (Extiende `Controller`, como el resto de los controladores del MCP: `CommonLaravel\__base_controller` es sólo la plantilla.)
 *
 * Delgado a propósito: el contenido lo arma {@see McpOauthInstalacionHelper}. Con `mcp_oauth.enabled = false` dan 404.
 */
class McpOauthMetadataController extends Controller
{
    /**
     * `GET /.well-known/oauth-protected-resource[/api/mcp]`: metadatos del recurso protegido (RFC 9728).
     *
     * @return JsonResponse
     */
    public function recurso_json(): JsonResponse
    {
        if (!McpOauthInstalacionHelper::habilitado()) {

            return $this->no_encontrado();
        }

        return $this->publico(McpOauthInstalacionHelper::metadatos_del_recurso());
    }

    /**
     * `GET /.well-known/oauth-authorization-server` y `/.well-known/openid-configuration`: metadatos del servidor de
     * autorización (RFC 8414).
     *
     * @return JsonResponse
     */
    public function servidor_json(): JsonResponse
    {
        if (!McpOauthInstalacionHelper::habilitado()) {

            return $this->no_encontrado();
        }

        return $this->publico(McpOauthInstalacionHelper::metadatos_del_servidor());
    }

    /**
     * Un documento JSON sin cache y sin escapar las barras de las direcciones.
     *
     * @param  array<string, mixed>  $documento
     * @return JsonResponse
     */
    private function publico(array $documento): JsonResponse
    {
        return response()->json($documento, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * El 404 JSON de un OAuth apagado.
     *
     * @return JsonResponse
     */
    private function no_encontrado(): JsonResponse
    {
        return response()->json(['message' => 'No encontrado.'], 404);
    }
}
