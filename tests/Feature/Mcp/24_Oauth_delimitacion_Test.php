<?php

namespace Tests\Feature\Mcp;

use Illuminate\Support\Facades\Route;

/**
 * Misión mcp-chatgpt-oauth — DELIMITACIÓN (CA25 del plan): el access de ChatGPT sirve SÓLO para el transporte `api/mcp`;
 * en cualquier otra ruta del grupo `api` (con o sin `auth:sanctum`) es 403 `fuera_del_mcp`, igual que la clave de Claude.
 *
 * Es el mismo conjunto de rutas de `5_Delimitacion_del_acceso_por_token_Test.php` más las nuevas de administración de
 * ChatGPT: si el token OAuth pudiera administrar su propia conexión, un token filtrado alcanzaría para cambiarse el permiso.
 *
 * 🔴 EL MODO DE FALLA QUE TAPA: que el token OAuth abra el ERP (artículos, conversaciones, planes), que se mueva por un prefijo
 * (`api/mcp/exportar`), un alias del controlador o una barra final, o que use los canales con autenticación propia.
 *
 * Motivo esperado del rojo ANTES de la implementación: no hay cómo obtener un access (`POST api/mcp/oauth/register` da 404).
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 *
 * @group mcp
 */
class Oauth_delimitacion_Test extends McpOauthTestCase
{
    /**
     * 🔴 CA25: el access OAuth da 403 `fuera_del_mcp` en todo lo que no es el transporte exacto; en `api/mcp` GET → 405 y
     * DELETE → 204 (la misma tabla de acciones que la clave de Claude).
     *
     * @test
     */
    public function test_el_token_oauth_no_sale_del_transporte()
    {
        $oauth = $this->token_oauth();

        // Rutas de prueba bajo el prefijo `api/mcp` y un alias del controlador: no amplían el canal.
        Route::middleware(['api', 'auth:sanctum'])->get('api/mcp/exportar', function () {
            return response()->json(['no_debe_ejecutarse' => true]);
        });
        Route::middleware(['api', 'auth:sanctum'])->get('api/alias-mcp', 'App\Http\Controllers\McpController@get');

        $fuera = [
            ['GET', 'api/article/1'],
            ['PUT', 'api/article-update-addresses'],
            ['GET', 'api/ai-conversations'],
            ['GET', 'api/plan-feature'],
            ['GET', 'api/mcp/conexion'],
            ['POST', 'api/mcp/conexion'],
            ['DELETE', 'api/mcp/conexion'],
            ['GET', 'api/mcp/conexion/'],
            ['GET', 'api/mcp/conexion/chatgpt'],
            ['PUT', 'api/mcp/conexion/chatgpt/permisos'],
            ['DELETE', 'api/mcp/conexion/chatgpt'],
            ['HEAD', 'api/ai-conversations'],
            ['GET', 'api/mcp/exportar'],
            ['GET', 'api/alias-mcp'],
            ['POST', 'api/admin-sync/ia-app/token'],
        ];

        foreach ($fuera as $ruta) {
            $this->como_otro_cliente();

            $respuesta = $this->json($ruta[0], $ruta[1], [], $this->headers_oauth($oauth['access']))->assertStatus(403);

            if ($ruta[0] !== 'HEAD') {
                $respuesta->assertJsonPath('code', 'fuera_del_mcp');
            }
        }

        // El transporte sí: ping, GET (405) y DELETE (204), como la clave de Claude.
        $this->como_otro_cliente();
        $this->postJson('api/mcp', $this->mensaje('ping'), $this->headers_oauth($oauth['access']))->assertStatus(200)->assertJsonPath('result', []);

        $this->como_otro_cliente();
        $this->getJson('api/mcp', $this->headers_oauth($oauth['access']))->assertStatus(405);

        $this->como_otro_cliente();
        $this->json('HEAD', 'api/mcp', [], $this->headers_oauth($oauth['access']))->assertStatus(405);

        $this->como_otro_cliente();
        $this->deleteJson('api/mcp', [], $this->headers_oauth($oauth['access']))->assertStatus(204);
    }
}
