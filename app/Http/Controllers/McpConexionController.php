<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\asistente_ia\IaAppHelper;
use App\Http\Controllers\Helpers\asistente_ia\LinkDePdfIaHelper;
use App\Services\AsistenteIa\Mcp\McpOauthHelper;
use App\Services\AsistenteIa\Mcp\McpOauthInstalacionHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\TransientToken;

/**
 * La clave de conexión al servidor MCP (misión asistente-mcp, contrato 2 del plan, 22/9/2026):
 * lo que el modal de configuración del asistente usa para "Conectá tu asistente a Claude y a
 * otras apps".
 *
 *   GET    api/mcp/conexion  → el estado: si hay clave, desde cuándo, último uso, y la URL del servidor
 *   POST   api/mcp/conexion  → crea la clave (revocando la anterior) y la devuelve UNA sola vez
 *   DELETE api/mcp/conexion  → la revoca
 *   PUT    api/mcp/conexion/permisos → prende o apaga «Puede importar Excel» de la clave viva (misión mcp-listas-excel)
 *
 * Misión mcp-chatgpt-oauth (14/12/2026): la conexión de ChatGPT por OAuth se administra desde la misma pantalla, con tres rutas
 * propias que no tocan nada de lo de Claude (la lógica está en McpOauthHelper):
 *   GET    api/mcp/conexion/chatgpt           → la ficha de la conexión de la persona (estado, fechas, URL, permiso de Excel)
 *   PUT    api/mcp/conexion/chatgpt/permisos  → «Puede importar Excel» de la conexión con ChatGPT
 *   DELETE api/mcp/conexion/chatgpt           → desconecta (revoca todos los tokens de la persona)
 *
 * La clave es un token personal de Sanctum (`personal_access_tokens`) de la PERSONA, con nombre
 * `mcp` y la habilidad `mcp`, que es la que McpController exige. Es el primer createToken() del
 * repo: hasta hoy el SPA se autenticaba solo por cookie. La tabla existe desde 2019 en todas las
 * bases, así que no hay tarea manual de despliegue.
 *
 * 🔴 EL TOKEN VIAJA UNA SOLA VEZ, EN EL 201 DEL POST. Sanctum guarda el hash y el texto plano no
 * se puede recuperar: el GET nunca lo devuelve. Si el dueño lo perdió, genera otro (y el anterior
 * deja de servir en ese mismo POST: una persona tiene UNA clave viva, así "revocar" es una sola
 * cosa que hacer).
 *
 * 🔴 ESTAS TRES RUTAS SE USAN DESDE EL SISTEMA, NO DESDE UN CLIENTE MCP. Van en el mismo gate que
 * el chat (auth:sanctum + extensión + solo el dueño), y encima se exige que la sesión sea la del
 * SPA (cookie → TransientToken) y no un token: si un token `mcp` pudiera crear o revocar tokens,
 * una clave filtrada alcanzaría para fabricarse otra que sobreviva a la revocación. La clave se
 * administra sentado frente al sistema.
 *
 * `url` sale de LinkDePdfIaHelper::base_publica(): es la misma base pública (users.api_url
 * normalizada) que ya usan los links de PDF, y es lo único que un cliente de afuera puede
 * alcanzar.
 */
class McpConexionController extends Controller
{
    /** Nombre del token en personal_access_tokens. */
    const NOMBRE = 'mcp';

    /** La habilidad que McpController::HABILIDAD exige. */
    const HABILIDADES = ['mcp'];

    /**
     * El permiso «Puede importar Excel» (misión mcp-listas-excel, 10/12/2026): una HABILIDAD de Sanctum del token `mcp`, junto a `mcp`.
     * Vive en la columna `abilities` que ya existe (sin migración) y una clave nueva nace SIN ella: regenerar la clave apaga el permiso.
     */
    const HABILIDAD_IMPORTAR_EXCEL = 'mcp:importar_excel';

    /** Nombre con el que los ejemplos registran el servidor en cada cliente. */
    const NOMBRE_DEL_SERVIDOR = 'comerciocity';

    /** El header beta que la API de Anthropic pide para usar un conector MCP. */
    const ANTHROPIC_BETA = 'mcp-client-2025-11-20';

    /**
     * GET api/mcp/conexion → el estado de la clave de la persona.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return JsonResponse
     */
    public function estado(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_si_no_es_la_sesion_del_sistema($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $persona = UserHelper::user(false);
        $dueno = UserHelper::user(true);

        if (is_null($persona) || is_null($dueno)) {

            return response()->json(['message' => 'No se pudo resolver la persona o el dueño de la cuenta.'], 409);
        }

        $token = $this->token_vigente($persona);

        return response()->json([
            'activa'        => !is_null($token),
            'nombre'        => self::NOMBRE,
            'creada_at'     => is_null($token) || is_null($token->created_at) ? null : $token->created_at->toIso8601String(),
            'ultimo_uso_at' => is_null($token) || is_null($token->last_used_at) ? null : $token->last_used_at->toIso8601String(),
            'url'           => $this->url_del_servidor($dueno),
            'puede_importar_excel' => $this->puede_importar_excel($token),
        ], 200);
    }

    /**
     * PUT api/mcp/conexion/permisos → prende o apaga el permiso «Puede importar Excel» de la clave viva de la persona.
     *
     * Es el MISMO token (la clave que ya tiene la automatización no se rota): sólo cambian sus habilidades, de `["mcp"]` a
     * `["mcp","mcp:importar_excel"]` y vuelta. Sin clave viva no hay a quién dárselo (409): nada queda guardado para la próxima.
     * 🔴 Sólo desde el sistema (la misma guarda que crear y revocar): un token `mcp` no puede darse el permiso a sí mismo (403).
     *
     * @param  \Illuminate\Http\Request  $request  {puede_importar_excel: bool}
     * @return JsonResponse  El mismo JSON que estado().
     */
    public function permisos(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_si_no_es_la_sesion_del_sistema($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $persona = UserHelper::user(false);
        $dueno = UserHelper::user(true);

        if (is_null($persona) || is_null($dueno)) {

            return response()->json(['message' => 'No se pudo resolver la persona o el dueño de la cuenta.'], 409);
        }

        $token = $this->token_vigente($persona);

        if (is_null($token)) {

            return response()->json(['message' => 'No hay una clave de conexión: generala primero.'], 409, [], JSON_UNESCAPED_UNICODE);
        }

        // Booleano real: `(bool) "false"` en PHP es true, y el SPA puede mandar cualquiera de las dos formas.
        $prender = filter_var($request->input('puede_importar_excel', false), FILTER_VALIDATE_BOOLEAN);

        $token->abilities = $prender ? array_merge(self::HABILIDADES, [self::HABILIDAD_IMPORTAR_EXCEL]) : self::HABILIDADES;
        $token->save();

        return $this->estado($request);
    }

    /**
     * POST api/mcp/conexion → revoca la clave anterior de la persona y crea una nueva.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return JsonResponse
     */
    public function crear(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_si_no_es_la_sesion_del_sistema($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $persona = UserHelper::user(false);
        $dueno = UserHelper::user(true);

        if (is_null($persona) || is_null($dueno)) {

            return response()->json(['message' => 'No se pudo resolver la persona o el dueño de la cuenta.'], 409);
        }

        /*
         * Una clave viva por persona, EN ESTE ORDEN y en una transacción: primero nace la nueva y
         * después se borran las anteriores (todas las `mcp` menos la recién creada). Al revés —
         * borrar y después crear— si createToken() fallaba la persona quedaba sin ninguna clave y
         * con un 500 (hallazgo del verificador del contrato, 23/9/2026). Con la transacción, o
         * pasan las dos cosas o no pasa ninguna.
         */
        $nuevo = DB::transaction(function () use ($persona) {

            $creado = $persona->createToken(self::NOMBRE, self::HABILIDADES);

            $persona->tokens()
                    ->where('name', self::NOMBRE)
                    ->where('id', '<>', $creado->accessToken->id)
                    ->delete();

            return $creado;
        });

        $token = $nuevo->plainTextToken;
        $url = $this->url_del_servidor($dueno);

        $creada_at = is_null($nuevo->accessToken->created_at) ? null : $nuevo->accessToken->created_at->toIso8601String();

        return response()->json([
            'token'         => $token,
            'url'           => $url,
            'activa'        => true,
            'nombre'        => self::NOMBRE,
            'creada_at'     => $creada_at,
            'ultimo_uso_at' => null,
            'puede_importar_excel' => false,
            'ejemplos'      => $this->ejemplos($url, $token),
        ], 201, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * DELETE api/mcp/conexion → revoca la clave de la persona.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return JsonResponse
     */
    public function revocar(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_si_no_es_la_sesion_del_sistema($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $persona = UserHelper::user(false);
        $dueno = UserHelper::user(true);

        if (is_null($persona) || is_null($dueno)) {

            return response()->json(['message' => 'No se pudo resolver la persona o el dueño de la cuenta.'], 409);
        }

        $persona->tokens()->where('name', self::NOMBRE)->delete();

        return response()->json([
            'activa'        => false,
            'nombre'        => self::NOMBRE,
            'creada_at'     => null,
            'ultimo_uso_at' => null,
            'url'           => $this->url_del_servidor($dueno),
            'puede_importar_excel' => false,
        ], 200);
    }

    /**
     * La config lista para pegar en cada cliente, como strings ya formateados.
     *
     * - Claude Code: el comando `claude mcp add` con transporte http y el header.
     * - Claude Desktop: el bloque de claude_desktop_config.json vía mcp-remote. 🔴 El header va por
     *   variable de entorno (`env.AUTH_HEADER`) y no inline en `args`: mcp-remote tiene un bug
     *   conocido con espacios dentro de los args en Claude Desktop, y "Bearer <token>" tiene uno.
     *   Por eso el arg es `Authorization:${AUTH_HEADER}` sin espacio y el espacio vive adentro del
     *   valor de la variable.
     * - API de Anthropic: el fragmento del body con las DOS mitades —`mcp_servers` y el
     *   `mcp_toolset` en `tools`—, porque sin la segunda la API rechaza el request con un error de
     *   validación. 🔴 Es JSON PURO, sin ningún comentario adentro: lo que la persona copia se pega
     *   en un body y un `//` lo rompe hasta que alguien lo borre (hallazgo del verificador del
     *   contrato, 23/9/2026). El aviso del header beta que el request tiene que llevar va aparte,
     *   en `anthropic_api_nota`, que la SPA muestra si viene (agregado compatible).
     *
     * @param  string  $url
     * @param  string  $token
     * @return array<string, string>
     */
    protected function ejemplos($url, $token): array
    {
        $opciones = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        $claude_code = 'claude mcp add --transport http ' . self::NOMBRE_DEL_SERVIDOR . ' ' . $url
            . ' --header "Authorization: Bearer ' . $token . '"';

        // Comillas simples a propósito: `${AUTH_HEADER}` es literal para mcp-remote, no para PHP.
        $claude_desktop = json_encode([
            'mcpServers' => [
                self::NOMBRE_DEL_SERVIDOR => [
                    'command' => 'npx',
                    'args'    => ['-y', 'mcp-remote', $url, '--header', 'Authorization:${AUTH_HEADER}'],
                    'env'     => ['AUTH_HEADER' => 'Bearer ' . $token],
                ],
            ],
        ], $opciones);

        $anthropic_api = json_encode([
            'mcp_servers' => [
                [
                    'type'                => 'url',
                    'url'                 => $url,
                    'name'                => self::NOMBRE_DEL_SERVIDOR,
                    'authorization_token' => $token,
                ],
            ],
            'tools'       => [
                [
                    'type'            => 'mcp_toolset',
                    'mcp_server_name' => self::NOMBRE_DEL_SERVIDOR,
                ],
            ],
        ], $opciones);

        return [
            'claude_code'        => $claude_code,
            'claude_desktop'     => (string) $claude_desktop,
            'anthropic_api'      => (string) $anthropic_api,
            'anthropic_api_nota' => 'El request lleva el header anthropic-beta: ' . self::ANTHROPIC_BETA . '.',
        ];
    }

    /**
     * El token `mcp` más reciente de la persona, o null.
     *
     * @param  \App\Models\User  $persona
     * @return \Laravel\Sanctum\PersonalAccessToken|null
     */
    protected function token_vigente($persona)
    {
        return $persona->tokens()->where('name', self::NOMBRE)->orderBy('id', 'DESC')->first();
    }

    /**
     * true si el token trae la habilidad «Puede importar Excel» (leída de la lista, no con can(): `*` no cuenta).
     *
     * @param  \Laravel\Sanctum\PersonalAccessToken|null  $token
     * @return bool
     */
    protected function puede_importar_excel($token): bool
    {
        return !is_null($token)
            && is_array($token->abilities)
            && in_array(self::HABILIDAD_IMPORTAR_EXCEL, $token->abilities, true);
    }

    /**
     * La URL del servidor MCP de este negocio: la base pública de su API más /api/mcp.
     *
     * @param  \App\Models\User  $dueno
     * @return string
     */
    protected function url_del_servidor($dueno): string
    {
        return LinkDePdfIaHelper::base_publica($dueno->id) . '/api/mcp';
    }

    /**
     * 403 si quien entró lo hizo con un token y no con la sesión del sistema; null si puede
     * seguir. Ver el 🔴 del docblock de la clase. Se pregunta sobre $request->user() porque es el
     * modelo que tiene el access token colgado (UserHelper::user() hace un find nuevo, sin él).
     *
     * Misión app-ia-y-memoria (29/10/2026, contrato C5): también pasa un token de la app «ComercioCity
     * IA» (habilidad `ia-app`, sin `*`), porque la conexión se administra desde su configuración igual
     * que desde el modal del sistema. 🔴 NUNCA una clave `mcp`: una clave filtrada no puede fabricarse
     * otra que sobreviva a la revocación.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return JsonResponse|null
     */
    protected function rechazo_si_no_es_la_sesion_del_sistema(Request $request)
    {
        $autenticado = $request->user();

        $token_actual = is_null($autenticado) || !method_exists($autenticado, 'currentAccessToken')
            ? null
            : $autenticado->currentAccessToken();

        $es_de_la_app = IaAppHelper::es_token_de_la_app($token_actual)
            && !in_array('mcp', is_array($token_actual->abilities) ? $token_actual->abilities : [], true);

        if (!($token_actual instanceof TransientToken) && !$es_de_la_app) {

            return response()->json(
                ['message' => 'La clave de conexión se administra desde el sistema, no desde un cliente MCP.'],
                403,
                [],
                JSON_UNESCAPED_UNICODE
            );
        }

        return null;
    }

    /**
     * GET api/mcp/conexion/chatgpt → la ficha de la conexión de la persona con ChatGPT (misión mcp-chatgpt-oauth).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return JsonResponse  `{disponible, conectada, conectada_at, ultimo_uso_at, url, puede_importar_excel}`; 404 con el OAuth apagado.
     */
    public function estado_chatgpt(Request $request): JsonResponse
    {
        $persona_o_rechazo = $this->persona_para_chatgpt($request);

        if ($persona_o_rechazo instanceof JsonResponse) {

            return $persona_o_rechazo;
        }

        return response()->json(McpOauthHelper::ficha_de_administracion($persona_o_rechazo), 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * PUT api/mcp/conexion/chatgpt/permisos → prende o apaga «Puede importar Excel» de la conexión con ChatGPT.
     *
     * Sin conexión no hay a quién dárselo (409): nada queda guardado para la próxima. Sólo desde el sistema (la misma guarda
     * que la clave de Claude).
     *
     * @param  \Illuminate\Http\Request  $request  {puede_importar_excel: bool}
     * @return JsonResponse  La misma ficha que estado_chatgpt().
     */
    public function permisos_chatgpt(Request $request): JsonResponse
    {
        $persona_o_rechazo = $this->persona_para_chatgpt($request);

        if ($persona_o_rechazo instanceof JsonResponse) {

            return $persona_o_rechazo;
        }

        // Booleano real: `(bool) "false"` en PHP es true, y el SPA puede mandar cualquiera de las dos formas.
        $prender = filter_var($request->input('puede_importar_excel', false), FILTER_VALIDATE_BOOLEAN);

        if (!McpOauthHelper::cambiar_permiso_de_excel($persona_o_rechazo, $prender)) {

            return response()->json(['message' => 'ChatGPT no está conectado: conectalo primero.'], 409, [], JSON_UNESCAPED_UNICODE);
        }

        return response()->json(McpOauthHelper::ficha_de_administracion($persona_o_rechazo), 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * DELETE api/mcp/conexion/chatgpt → desconecta a la persona de ChatGPT (idempotente).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return JsonResponse  La ficha con `conectada: false`.
     */
    public function desconectar_chatgpt(Request $request): JsonResponse
    {
        $persona_o_rechazo = $this->persona_para_chatgpt($request);

        if ($persona_o_rechazo instanceof JsonResponse) {

            return $persona_o_rechazo;
        }

        McpOauthHelper::desconectar($persona_o_rechazo);

        return response()->json(McpOauthHelper::ficha_de_administracion($persona_o_rechazo), 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * La persona que administra la conexión con ChatGPT, o la respuesta que corta el pedido: 404 con el OAuth apagado, 403 si no
     * entró por el sistema (un token `mcp` o el propio token OAuth no administran su conexión) y 409 si no se resuelve la persona.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \App\Models\User|JsonResponse
     */
    protected function persona_para_chatgpt(Request $request)
    {
        if (!McpOauthInstalacionHelper::habilitado()) {

            return response()->json(['message' => 'No encontrado.'], 404);
        }

        $rechazo = $this->rechazo_si_no_es_la_sesion_del_sistema($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $persona = UserHelper::user(false);
        $dueno = UserHelper::user(true);

        if (is_null($persona) || is_null($dueno)) {

            return response()->json(['message' => 'No se pudo resolver la persona o el dueño de la cuenta.'], 409);
        }

        return $persona;
    }
}
