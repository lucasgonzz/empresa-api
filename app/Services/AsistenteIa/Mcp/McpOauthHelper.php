<?php

namespace App\Services\AsistenteIa\Mcp;

use App\Models\McpOauthClient;
use App\Models\McpOauthCode;
use App\Models\McpOauthConexion;
use App\Models\McpOauthToken;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Servidor de autorización OAuth 2.1 mínimo con el que ChatGPT se conecta al MCP de empresa (misión mcp-chatgpt-oauth,
 * 14/12/2026). Es el port del `McpOauthService` del admin (misión dots-openclaw), adaptado a empresa: un solo perfil (scope
 * `mcp`), la persona se identifica con documento y contraseña del sistema y la instalación es de un solo dueño.
 *
 * Reúne toda la lógica que los controladores sólo cablean: registro dinámico de clientes (DCR), validación del pedido de
 * autorización, emisión y canje del código (PKCE S256), emisión y rotación de tokens, verificación del bearer y administración
 * de la conexión.
 *
 * 🔴 Reglas de seguridad que este archivo hace cumplir:
 *  - Códigos y tokens se guardan SÓLO como sha256; en claro existen únicamente en la respuesta que los entrega.
 *  - PKCE S256 es obligatorio; la comparación del desafío usa `hash_equals`.
 *  - El `redirect_uri` tiene que ser idéntico a uno registrado, y los registrables son https, del host de ChatGPT, de las
 *    rutas que documenta OpenAI, sin fragmento ni query.
 *  - El código es de un solo uso (el canje lo marca con un UPDATE atómico) y vence a los 300 s; reusarlo revoca los tokens
 *    que emitió.
 *  - El refresh token rota; reusar uno viejo revoca toda la familia.
 *  - Los tokens van atados a una audiencia (`resource`) y la política se vuelve a chequear en cada renovación y en cada uso.
 *  - Los logs nunca llevan códigos, tokens ni contraseñas.
 *
 * IMPORTANTE (PHP 7.4 estricto): sin nullsafe, sin match, sin str_contains ni argumentos nombrados.
 */
class McpOauthHelper
{
    /** Prefijo de los tokens de acceso. 🔴 Nunca con `|`: `PersonalAccessToken::findToken()` parte por ese carácter. */
    const PREFIJO_ACCESS = 'cce_at_';

    /** Prefijo de los refresh tokens. */
    const PREFIJO_REFRESH = 'cce_rt_';

    /** Prefijo de los identificadores de cliente. */
    const PREFIJO_CLIENTE = 'cce_c_';

    /** Scope que ChatGPT pide para recibir refresh tokens: se acepta y se descarta. */
    const SCOPE_OFFLINE = 'offline_access';

    /** Largo máximo del `state` que se acepta (y se devuelve completo) en la autorización. */
    const MAX_STATE = 2048;

    /** Tope de `redirect_uris` por registro. */
    const MAX_REDIRECTS = 5;

    /** Segundos mínimos entre dos actualizaciones de `last_used_at` de un token. */
    const SEGUNDOS_ENTRE_USOS = 60;

    /* ------------------------------------------------------------------------------------------
     | Registro dinámico de clientes (DCR)
     |----------------------------------------------------------------------------------------- */

    /**
     * Registra un cliente (RFC 7591). Valida los redirects contra `config/mcp_oauth.php` y guarda una fila.
     *
     * @param  array<string, mixed>  $entrada  Cuerpo JSON del registro (`redirect_uris`, `client_name`, …).
     * @return array{ok: bool, cliente?: array<string, mixed>, error?: string, descripcion?: string}
     */
    public static function registrar_cliente(array $entrada)
    {
        $uris = isset($entrada['redirect_uris']) ? $entrada['redirect_uris'] : null;

        if (!is_array($uris) || count($uris) < 1 || count($uris) > self::MAX_REDIRECTS) {

            return self::falla_de_registro('invalid_redirect_uri', 'redirect_uris tiene que traer entre 1 y ' . self::MAX_REDIRECTS . ' direcciones.');
        }

        // Cada dirección, validada una por una: una sola mala rechaza todo el registro.
        $limpias = [];

        foreach ($uris as $uri) {

            if (!is_string($uri) || !self::redirect_permitido($uri)) {

                return self::falla_de_registro('invalid_redirect_uri', 'Redirect no permitido: tiene que ser https, de ChatGPT y sin fragmento.');
            }

            $limpias[] = $uri;
        }

        $limpias = array_values(array_unique($limpias));

        // Método de autenticación: sólo cliente público (PKCE reemplaza al secreto).
        if (isset($entrada['token_endpoint_auth_method']) && $entrada['token_endpoint_auth_method'] !== 'none') {

            return self::falla_de_registro('invalid_client_metadata', 'Sólo se admite token_endpoint_auth_method "none" (cliente público con PKCE).');
        }

        // Grants y tipos de respuesta: si vienen, tienen que ser un subconjunto de lo que el servidor soporta.
        $grants = self::subconjunto($entrada, 'grant_types', ['authorization_code', 'refresh_token'], ['authorization_code', 'refresh_token']);
        $tipos = self::subconjunto($entrada, 'response_types', ['code'], ['code']);

        if (is_null($grants) || is_null($tipos)) {

            return self::falla_de_registro('invalid_client_metadata', 'grant_types o response_types fuera de lo que soporta el servidor.');
        }

        $cliente = McpOauthClient::create([
            'client_id'     => self::PREFIJO_CLIENTE . bin2hex(random_bytes(16)),
            'client_name'   => self::nombre_de_cliente(isset($entrada['client_name']) ? $entrada['client_name'] : null),
            'redirect_uris' => $limpias,
            'grant_types'   => implode(' ', $grants),
        ]);

        return [
            'ok'      => true,
            'cliente' => [
                'client_id'                  => $cliente->client_id,
                'client_id_issued_at'        => $cliente->created_at->getTimestamp(),
                'client_name'                => $cliente->client_name,
                'redirect_uris'              => $limpias,
                'grant_types'                => $grants,
                'response_types'             => $tipos,
                'token_endpoint_auth_method' => 'none',
            ],
        ];
    }

    /**
     * Si un `redirect_uri` se puede registrar: https, host exacto de la lista, puerto estándar, sin credenciales, sin query ni
     * fragmento, y con un path de los permitidos.
     *
     * @param  string  $uri  Dirección a evaluar.
     * @return bool
     */
    public static function redirect_permitido($uri)
    {
        // Largo razonable y nada de espacios ni caracteres de control.
        if ($uri === '' || strlen($uri) > 500 || preg_match('/[\x00-\x20\x7f]/', $uri) === 1) {

            return false;
        }

        // Fragmento o query (aunque estén vacíos) fuera.
        if (strpos($uri, '#') !== false || strpos($uri, '?') !== false) {

            return false;
        }

        $partes = parse_url($uri);

        if ($partes === false || !isset($partes['scheme'], $partes['host'], $partes['path'])) {

            return false;
        }

        if (strtolower($partes['scheme']) !== 'https' || isset($partes['user']) || isset($partes['pass'])) {

            return false;
        }

        if (isset($partes['port']) && (int) $partes['port'] !== 443) {

            return false;
        }

        $hosts = array_map('strtolower', (array) config('mcp_oauth.redirect_hosts', []));

        if (!in_array(strtolower($partes['host']), $hosts, true)) {

            return false;
        }

        foreach ((array) config('mcp_oauth.redirect_paths', []) as $patron) {

            if (preg_match($patron, $partes['path']) === 1) {

                return true;
            }
        }

        return false;
    }

    /* ------------------------------------------------------------------------------------------
     | Autorización
     |----------------------------------------------------------------------------------------- */

    /**
     * Valida un pedido de autorización (el GET que muestra la pantalla y el POST que la envía; el POST se revalida entero,
     * nada de lo que viene del navegador se da por bueno).
     *
     * El resultado separa dos clases de error:
     *  - `fatal` (texto): el pedido no permite redirigir con seguridad (`response_type`, cliente o `redirect_uri` malos). Se
     *    muestra en la página con 400 y NUNCA se redirige.
     *  - `error` (`error` + `descripcion`): con cliente y redirect válidos, se vuelve al redirect con el error.
     *
     * @param  array<string, mixed>  $entrada  Parámetros del pedido (query o formulario).
     * @return array{fatal: string|null, error: array<string, string>|null, cliente: McpOauthClient|null, parametros: array<string, string>}
     */
    public static function validar_pedido_autorizacion(array $entrada)
    {
        $parametros = [
            'response_type'         => self::texto($entrada, 'response_type'),
            'client_id'             => self::texto($entrada, 'client_id'),
            'redirect_uri'          => self::texto($entrada, 'redirect_uri', 500),
            'state'                 => self::state_del_pedido($entrada),
            'code_challenge'        => self::texto($entrada, 'code_challenge'),
            'code_challenge_method' => self::texto($entrada, 'code_challenge_method'),
            'scope'                 => self::texto($entrada, 'scope'),
            'resource'              => self::texto($entrada, 'resource', 500),
        ];

        $resultado = ['fatal' => null, 'error' => null, 'cliente' => null, 'parametros' => $parametros];

        if ($parametros['response_type'] !== 'code') {

            $resultado['fatal'] = 'El pedido no es válido: response_type tiene que ser "code".';

            return $resultado;
        }

        $cliente = $parametros['client_id'] === '' ? null : McpOauthClient::where('client_id', $parametros['client_id'])->first();

        if (is_null($cliente) || !hash_equals((string) $cliente->client_id, $parametros['client_id'])) {

            $resultado['fatal'] = 'El pedido no es válido: no conocemos a esa aplicación.';

            return $resultado;
        }

        $resultado['cliente'] = $cliente;

        // `redirect_uri` obligatorio e idéntico a uno registrado (si falta no se infiere: no hay a dónde volver con seguridad).
        $registrados = (array) $cliente->redirect_uris;

        if ($parametros['redirect_uri'] === '' || !in_array($parametros['redirect_uri'], $registrados, true)) {

            $resultado['fatal'] = 'El pedido no es válido: la dirección de retorno no coincide con la registrada.';

            return $resultado;
        }

        $resultado['parametros'] = $parametros;

        // A partir de acá los errores vuelven al redirect (con state e iss).
        // `state` demasiado largo: se rechaza (nunca se recorta, el cliente lo compara con el suyo) y no se devuelve.
        if (self::state_excede($entrada)) {

            $resultado['error'] = ['error' => 'invalid_request', 'descripcion' => 'El parámetro state supera los ' . self::MAX_STATE . ' caracteres.'];

            return $resultado;
        }

        $desafio = $parametros['code_challenge'];

        if ($desafio === '' || $parametros['code_challenge_method'] !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43,128}$/', $desafio) !== 1) {

            $resultado['error'] = ['error' => 'invalid_request', 'descripcion' => 'Se requiere PKCE con code_challenge_method=S256.'];

            return $resultado;
        }

        if (!self::resource_coincide($entrada, McpOauthInstalacionHelper::recurso())) {

            $resultado['error'] = ['error' => 'invalid_target', 'descripcion' => 'El parámetro resource no es el de este servidor.'];

            return $resultado;
        }

        if (is_null(self::normalizar_scope($parametros['scope']))) {

            $resultado['error'] = ['error' => 'invalid_scope', 'descripcion' => 'Scope no soportado.'];

            return $resultado;
        }

        // Sin `resource` se infiere el del servidor: el formulario lo reenvía resuelto y el POST revalida contra el mismo.
        $resultado['parametros']['resource'] = McpOauthInstalacionHelper::recurso();

        return $resultado;
    }

    /**
     * La URL de redirección de vuelta al cliente con los parámetros dados, más el `iss` (RFC 9207).
     *
     * @param  string  $redirect_uri  Redirect ya validado (sin query).
     * @param  array<string, mixed>  $parametros  Parámetros a agregar (`code` o `error`, y `state` si hay).
     * @return string
     */
    public static function url_de_retorno($redirect_uri, array $parametros)
    {
        $parametros['iss'] = McpOauthInstalacionHelper::issuer();

        return $redirect_uri . '?' . http_build_query($parametros, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Emite un código de autorización para un pedido ya validado y devuelve el código EN CLARO (64 hex). En la base queda sólo
     * su sha256.
     *
     * @param  McpOauthClient  $cliente  Cliente que pidió la autorización.
     * @param  \App\Models\User  $persona  Persona que dijo «Permitir».
     * @param  array<string, string>  $parametros  Parámetros del pedido ya validado.
     * @return string
     */
    public static function emitir_codigo(McpOauthClient $cliente, User $persona, array $parametros)
    {
        $codigo = bin2hex(random_bytes(32));

        McpOauthCode::create([
            'code_hash'      => hash('sha256', $codigo),
            'client_id'      => $cliente->client_id,
            'user_id'        => $persona->id,
            'owner_id'       => McpOauthInstalacionHelper::owner_id_de($persona),
            'redirect_uri'   => $parametros['redirect_uri'],
            'code_challenge' => $parametros['code_challenge'],
            'scope'          => McpOauthInstalacionHelper::scope(),
            'resource'       => McpOauthInstalacionHelper::recurso(),
            'expires_at'     => Carbon::now()->addSeconds((int) config('mcp_oauth.ttl_code_seg', 300)),
        ]);

        $cliente->forceFill(['last_used_at' => Carbon::now()])->save();

        return $codigo;
    }

    /* ------------------------------------------------------------------------------------------
     | Token
     |----------------------------------------------------------------------------------------- */

    /**
     * Atiende `POST /api/mcp/oauth/token` para los dos grants.
     *
     * @param  array<string, mixed>  $entrada  Cuerpo del pedido (form o JSON).
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function atender_token(array $entrada)
    {
        $grant = self::texto($entrada, 'grant_type');

        // Un cliente sólo puede usar los grants con los que se registró.
        if ($grant === 'authorization_code' || $grant === 'refresh_token') {

            $cliente = McpOauthClient::where('client_id', self::texto($entrada, 'client_id'))->first();

            if (!is_null($cliente) && !in_array($grant, $cliente->grants_permitidos(), true)) {

                return self::error_de_token('unauthorized_client', 'El cliente no está registrado para el grant ' . $grant . '.');
            }
        }

        if ($grant === 'authorization_code') {

            return self::canjear_codigo($entrada);
        }

        if ($grant === 'refresh_token') {

            return self::renovar($entrada);
        }

        return self::error_de_token('unsupported_grant_type', 'Sólo se admite authorization_code y refresh_token.');
    }

    /**
     * Canjea un código de autorización por el par de tokens.
     *
     * Orden de chequeos: forma de los parámetros, código existente, reuso (revoca lo emitido), cliente, vencimiento; recién ahí
     * se consume el código (UPDATE atómico) y se verifican `redirect_uri`, PKCE, `resource` y la política de la persona.
     *
     * @param  array<string, mixed>  $entrada  Cuerpo del pedido.
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function canjear_codigo(array $entrada)
    {
        $code = self::texto($entrada, 'code', 200);
        $client_id = self::texto($entrada, 'client_id');
        $redirect_uri = self::texto($entrada, 'redirect_uri', 500);
        $verifier = self::texto($entrada, 'code_verifier');

        if ($code === '' || $client_id === '' || $redirect_uri === '' || $verifier === '') {

            return self::error_de_token('invalid_request', 'Faltan code, client_id, redirect_uri o code_verifier.');
        }

        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1) {

            return self::error_de_token('invalid_request', 'code_verifier con formato inválido.');
        }

        $fila = McpOauthCode::where('code_hash', hash('sha256', $code))->first();

        if (is_null($fila) || !hash_equals((string) $fila->code_hash, hash('sha256', $code))) {

            return self::error_de_token('invalid_grant', 'Código inválido.');
        }

        // Reuso de un código ya canjeado (o anulado al desconectar): se deniega y se revoca todo lo que emitió.
        if (!is_null($fila->used_at)) {

            return self::reuso_de_codigo($fila);
        }

        if (!hash_equals((string) $fila->client_id, $client_id)) {

            return self::error_de_token('invalid_grant', 'El código no es de ese cliente.');
        }

        if (Carbon::now()->greaterThan($fila->expires_at)) {

            return self::error_de_token('invalid_grant', 'El código venció.');
        }

        // Consumo atómico: si dos canjes llegan a la vez, sólo uno gana el UPDATE.
        $consumidos = McpOauthCode::where('id', $fila->id)->whereNull('used_at')->update(['used_at' => Carbon::now()]);

        if ($consumidos !== 1) {

            return self::reuso_de_codigo($fila);
        }

        if (!hash_equals((string) $fila->redirect_uri, $redirect_uri)) {

            return self::error_de_token('invalid_grant', 'redirect_uri distinto del del pedido de autorización.');
        }

        $desafio_calculado = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        if (!hash_equals((string) $fila->code_challenge, $desafio_calculado)) {

            return self::error_de_token('invalid_grant', 'code_verifier no coincide con el desafío PKCE.');
        }

        // La audiencia del código es la de ESTA instalación hoy (si cambió la dirección pública, el código ya no sirve).
        if (!self::resource_coincide($entrada, (string) $fila->resource) || !self::es_la_audiencia_actual((string) $fila->resource)) {

            return self::error_de_token('invalid_target', 'El parámetro resource no es el de este servidor.');
        }

        $persona = User::find($fila->user_id);

        if (is_null($persona) || McpOauthInstalacionHelper::owner_id_de($persona) !== (int) $fila->owner_id
            || !is_null(McpOauthInstalacionHelper::motivo_de_rechazo($persona))) {

            return self::error_de_token('invalid_grant', 'El usuario ya no puede usar el asistente desde ChatGPT.');
        }

        $cliente = McpOauthClient::where('client_id', $fila->client_id)->first();

        if (!is_null($cliente)) {

            $cliente->forceFill(['last_used_at' => Carbon::now()])->save();
        }

        // Antes de emitir: si la persona no tenía ningún token vivo, esta es una conexión nueva (fecha de conexión).
        $tenia_tokens_vivos = self::tiene_tokens_vivos($persona->id);

        $par = self::emitir_par($fila->client_id, $persona, (string) $fila->scope, (string) $fila->resource, bin2hex(random_bytes(16)), (int) $fila->id);

        self::registrar_conexion($persona, !$tenia_tokens_vivos);

        self::limpiar_lo_vencido();

        return ['status' => 200, 'body' => $par];
    }

    /**
     * Respuesta a un código reusado: revoca los tokens que emitió ese código y devuelve `invalid_grant`.
     *
     * @param  McpOauthCode  $fila  Código ya usado.
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function reuso_de_codigo(McpOauthCode $fila)
    {
        $familias = McpOauthToken::where('code_id', $fila->id)->pluck('family')->unique()->all();

        if (count($familias) > 0) {

            McpOauthToken::whereIn('family', $familias)->whereNull('revoked_at')->update(['revoked_at' => Carbon::now()]);
        }

        Log::warning('mcp oauth: código reusado client=' . $fila->client_id . ' user=' . $fila->user_id);

        return self::error_de_token('invalid_grant', 'El código ya se usó.');
    }

    /**
     * Cambia un refresh token por un par nuevo (rotación). Reusar uno ya rotado revoca toda la familia.
     *
     * La política de la persona se vuelve a chequear entera: si ya no puede, el refresh no sirve y se corta la familia.
     *
     * @param  array<string, mixed>  $entrada  Cuerpo del pedido.
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function renovar(array $entrada)
    {
        $refresh = self::texto($entrada, 'refresh_token', 200);
        $client_id = self::texto($entrada, 'client_id');

        if ($refresh === '' || $client_id === '') {

            return self::error_de_token('invalid_request', 'Faltan refresh_token o client_id.');
        }

        $hash = hash('sha256', $refresh);

        $fila = McpOauthToken::where('refresh_hash', $hash)->first();

        if (is_null($fila) || !hash_equals((string) $fila->refresh_hash, $hash) || !hash_equals((string) $fila->client_id, $client_id)) {

            return self::error_de_token('invalid_grant', 'Refresh token inválido.');
        }

        // Ya rotado o revocado: si alguien lo vuelve a presentar se trata como robo y cae toda la familia.
        if (!is_null($fila->revoked_at) || !is_null($fila->refresh_used_at)) {

            self::revocar_familia($fila->family);

            Log::warning('mcp oauth: refresh reusado client=' . $fila->client_id . ' user=' . $fila->user_id);

            return self::error_de_token('invalid_grant', 'El refresh token ya no sirve.');
        }

        if (is_null($fila->refresh_expires_at) || Carbon::now()->greaterThan($fila->refresh_expires_at)) {

            return self::error_de_token('invalid_grant', 'El refresh token venció.');
        }

        if (!self::resource_coincide($entrada, (string) $fila->resource) || !self::es_la_audiencia_actual((string) $fila->resource)) {

            return self::error_de_token('invalid_target', 'El parámetro resource no es el de este servidor.');
        }

        $persona = User::find($fila->user_id);

        $rechazo = is_null($persona) ? null : McpOauthInstalacionHelper::rechazo_clasificado($persona);

        // Motivo TRANSITORIO (actualización en curso, sistema bloqueado, prueba vencida): no se consume el refresh ni se revoca la
        // familia. Se responde 503 `temporarily_unavailable` con Retry-After (no `invalid_grant`, que un cliente OAuth toma como
        // «la autorización murió» y obliga al comerciante a reconectar). Sólo el 503 no es un código del RFC 6749 §5.2, pero es la
        // forma estándar de pedir un reintento en el endpoint de token y los clientes lo reintentan.
        if (!is_null($rechazo) && $rechazo['transitorio']
            && McpOauthInstalacionHelper::owner_id_de($persona) === (int) $fila->owner_id) {

            return ['status' => 503, 'body' => ['error' => 'temporarily_unavailable', 'error_description' => $rechazo['motivo']]];
        }

        // Motivo PERMANENTE (persona borrada o de otro dueño, ya no es dueña ni administradora, sin la extensión): se corta la familia.
        if (is_null($persona) || McpOauthInstalacionHelper::owner_id_de($persona) !== (int) $fila->owner_id || !is_null($rechazo)) {

            self::revocar_familia($fila->family);

            return self::error_de_token('invalid_grant', 'El usuario ya no puede usar el asistente desde ChatGPT.');
        }

        // Rotación atómica: el refresh viejo queda marcado como usado en el mismo UPDATE que lo reclama. El access del par viejo
        // NO se revoca: sigue sirviendo hasta vencer (la respuesta de la renovación puede perderse en el camino).
        $rotados = McpOauthToken::where('id', $fila->id)->whereNull('refresh_used_at')->whereNull('revoked_at')
            ->update(['refresh_used_at' => Carbon::now()]);

        if ($rotados !== 1) {

            self::revocar_familia($fila->family);

            return self::error_de_token('invalid_grant', 'El refresh token ya no sirve.');
        }

        $par = self::emitir_par($fila->client_id, $persona, (string) $fila->scope, (string) $fila->resource, (string) $fila->family, is_null($fila->code_id) ? null : (int) $fila->code_id);

        self::limpiar_lo_vencido();

        return ['status' => 200, 'body' => $par];
    }

    /**
     * Crea y guarda un par access + refresh y arma la respuesta del endpoint de token (con los tokens en claro, que es la
     * única vez que existen fuera de quien los recibe).
     *
     * @param  string  $client_id  Cliente dueño del par.
     * @param  \App\Models\User  $persona  Persona que autorizó.
     * @param  string  $scope  Scope otorgado.
     * @param  string  $resource  Audiencia.
     * @param  string  $familia  Familia de refresh.
     * @param  int|null  $code_id  Código con el que nació la familia.
     * @return array<string, mixed>
     */
    private static function emitir_par($client_id, User $persona, $scope, $resource, $familia, $code_id)
    {
        $access = self::PREFIJO_ACCESS . self::aleatorio_url();
        $refresh = self::PREFIJO_REFRESH . self::aleatorio_url();
        $ttl = (int) config('mcp_oauth.ttl_access_seg', 3600);
        $ahora = Carbon::now();

        McpOauthToken::create([
            'access_hash'        => hash('sha256', $access),
            'refresh_hash'       => hash('sha256', $refresh),
            'family'             => $familia,
            'code_id'            => $code_id,
            'client_id'          => $client_id,
            'user_id'            => $persona->id,
            'owner_id'           => McpOauthInstalacionHelper::owner_id_de($persona),
            'scope'              => $scope,
            'resource'           => $resource,
            'access_expires_at'  => $ahora->copy()->addSeconds($ttl),
            'refresh_expires_at' => $ahora->copy()->addDays((int) config('mcp_oauth.ttl_refresh_dias', 30)),
        ]);

        return [
            'access_token'  => $access,
            'token_type'    => 'Bearer',
            'expires_in'    => $ttl,
            'refresh_token' => $refresh,
            'scope'         => $scope,
        ];
    }

    /**
     * Revoca todos los tokens todavía no revocados de una familia.
     *
     * @param  string  $familia
     * @return void
     */
    private static function revocar_familia($familia)
    {
        McpOauthToken::where('family', $familia)->whereNull('revoked_at')->update(['revoked_at' => Carbon::now()]);
    }

    /**
     * Si la audiencia guardada en un código o token es la de esta instalación hoy (si cambió la dirección pública, los tokens
     * viejos dejan de servir y hay que reconectar).
     *
     * @param  string  $audiencia
     * @return bool
     */
    private static function es_la_audiencia_actual($audiencia)
    {
        return hash_equals(McpOauthInstalacionHelper::recurso(), rtrim($audiencia, '/'));
    }

    /**
     * Si la persona tiene algún token vivo: sin revocar y con el refresh sin vencer.
     *
     * @param  int  $user_id
     * @return bool
     */
    private static function tiene_tokens_vivos($user_id)
    {
        // Sólo cuentan los tokens de la dirección actual: si cambió la base pública, los viejos ya no sirven (hay que reconectar).
        return McpOauthToken::where('user_id', $user_id)->whereNull('revoked_at')->where('refresh_expires_at', '>', Carbon::now())
            ->where('resource', McpOauthInstalacionHelper::recurso())->exists();
    }

    /**
     * Crea o actualiza la conexión de la persona al canjear un código. El permiso de Excel de una conexión que ya existía no se
     * toca (ChatGPT vuelve a autorizar solo y no tiene que apagarse en silencio).
     *
     * @param  \App\Models\User  $persona
     * @param  bool  $es_nueva  true si antes no tenía ningún token vivo: se renueva la fecha de conexión.
     * @return void
     */
    private static function registrar_conexion(User $persona, $es_nueva)
    {
        $conexion = McpOauthConexion::where('user_id', $persona->id)->first();

        if (is_null($conexion)) {

            McpOauthConexion::create([
                'user_id'              => $persona->id,
                'owner_id'             => McpOauthInstalacionHelper::owner_id_de($persona),
                'puede_importar_excel' => false,
                'conectada_at'         => Carbon::now(),
            ]);

            return;
        }

        if ($es_nueva || is_null($conexion->conectada_at)) {

            $conexion->forceFill(['conectada_at' => Carbon::now(), 'owner_id' => McpOauthInstalacionHelper::owner_id_de($persona)])->save();
        }
    }

    /**
     * Limpieza oportunista en cada canje: borra los códigos vencidos hace más de un día y los tokens cuyo refresh venció hace
     * más de 7 días (máximo 500 filas de cada uno por vez). No borra nada que todavía sirva para detectar un reuso.
     *
     * @return void
     */
    private static function limpiar_lo_vencido()
    {
        $codigos = McpOauthCode::where('expires_at', '<', Carbon::now()->subDay())->limit(500)->pluck('id')->all();

        if (count($codigos) > 0) {

            McpOauthCode::whereIn('id', $codigos)->delete();
        }

        $tokens = McpOauthToken::where('refresh_expires_at', '<', Carbon::now()->subDays(7))->limit(500)->pluck('id')->all();

        if (count($tokens) > 0) {

            McpOauthToken::whereIn('id', $tokens)->delete();
        }
    }

    /* ------------------------------------------------------------------------------------------
     | Bearer
     |----------------------------------------------------------------------------------------- */

    /**
     * Resuelve un bearer a su token y su persona, o null si no sirve.
     *
     * Sirve si: el OAuth está prendido, tiene el prefijo, el hash existe, no está revocado ni vencido, su audiencia es la de esta
     * instalación hoy, la persona existe y es del dueño del token, y sigue siendo el dueño o administradora. (El bloqueo del
     * sistema, la prueba vencida, la actualización y la extensión los cortan en el uso los middlewares del grupo `api`, que ven
     * a la persona en el guard `sanctum`.) Actualiza `last_used_at` del token y `ultimo_uso_at` de la conexión a lo sumo una vez
     * por minuto.
     *
     * @param  string  $bearer  El token en claro que llegó en `Authorization: Bearer`.
     * @return array{token: McpOauthToken, persona: \App\Models\User}|null
     */
    public static function autenticar($bearer)
    {
        if (!McpOauthInstalacionHelper::habilitado()) {

            return null;
        }

        if (strpos($bearer, self::PREFIJO_ACCESS) !== 0 || strlen($bearer) > 200) {

            return null;
        }

        $hash = hash('sha256', $bearer);

        $token = McpOauthToken::where('access_hash', $hash)->first();

        if (is_null($token) || !hash_equals((string) $token->access_hash, $hash)) {

            return null;
        }

        if (!is_null($token->revoked_at) || Carbon::now()->greaterThan($token->access_expires_at)) {

            return null;
        }

        if (!self::es_la_audiencia_actual((string) $token->resource)) {

            return null;
        }

        $persona = User::find($token->user_id);

        if (is_null($persona) || McpOauthInstalacionHelper::owner_id_de($persona) !== (int) $token->owner_id) {

            return null;
        }

        if (!is_null(McpOauthInstalacionHelper::motivo_de_rechazo_en_uso($persona))) {

            return null;
        }

        // Las marcas de uso, a lo sumo una vez por minuto (no escribir en cada llamada).
        if (is_null($token->last_used_at) || $token->last_used_at->diffInSeconds(Carbon::now(), false) >= self::SEGUNDOS_ENTRE_USOS) {

            McpOauthToken::where('id', $token->id)->update(['last_used_at' => Carbon::now()]);

            McpOauthConexion::where('user_id', $persona->id)->update(['ultimo_uso_at' => Carbon::now()]);
        }

        return ['token' => $token, 'persona' => $persona];
    }

    /**
     * El permiso «Puede importar Excel» de la conexión de la persona con ChatGPT (apagado si no hay conexión).
     *
     * @param  int  $user_id
     * @return bool
     */
    public static function puede_importar_excel($user_id)
    {
        $conexion = McpOauthConexion::where('user_id', $user_id)->first();

        return !is_null($conexion) && (bool) $conexion->puede_importar_excel;
    }

    /* ------------------------------------------------------------------------------------------
     | Administración de la conexión (tarjeta de ChatGPT del modal de configuración del asistente)
     |----------------------------------------------------------------------------------------- */

    /**
     * La ficha de la conexión de la persona con ChatGPT: el JSON que consume la tarjeta del SPA.
     *
     * `conectada` = tiene algún token sin revocar con el refresh sin vencer. Sin conexión, las fechas y el permiso de Excel
     * salen en null / false (nada queda colgado para la próxima conexión).
     *
     * @param  \App\Models\User  $persona
     * @return array{disponible: bool, conectada: bool, conectada_at: string|null, ultimo_uso_at: string|null, url: string, puede_importar_excel: bool}
     */
    public static function ficha_de_administracion(User $persona)
    {
        $conectada = self::tiene_tokens_vivos($persona->id);

        $conexion = $conectada ? McpOauthConexion::where('user_id', $persona->id)->first() : null;

        return [
            'disponible'           => true,
            'conectada'            => $conectada,
            'conectada_at'         => is_null($conexion) || is_null($conexion->conectada_at) ? null : $conexion->conectada_at->toIso8601String(),
            'ultimo_uso_at'        => is_null($conexion) || is_null($conexion->ultimo_uso_at) ? null : $conexion->ultimo_uso_at->toIso8601String(),
            'url'                  => McpOauthInstalacionHelper::recurso(),
            'puede_importar_excel' => !is_null($conexion) && (bool) $conexion->puede_importar_excel,
        ];
    }

    /**
     * Prende o apaga el permiso «Puede importar Excel» de la conexión de la persona.
     *
     * @param  \App\Models\User  $persona
     * @param  bool  $prender
     * @return bool  false si ChatGPT no está conectado (no hay a quién dárselo: nada queda guardado).
     */
    public static function cambiar_permiso_de_excel(User $persona, $prender)
    {
        if (!self::tiene_tokens_vivos($persona->id)) {

            return false;
        }

        $conexion = McpOauthConexion::where('user_id', $persona->id)->first();

        if (is_null($conexion)) {

            $conexion = McpOauthConexion::create([
                'user_id'              => $persona->id,
                'owner_id'             => McpOauthInstalacionHelper::owner_id_de($persona),
                'puede_importar_excel' => false,
                'conectada_at'         => Carbon::now(),
            ]);
        }

        $conexion->forceFill(['puede_importar_excel' => (bool) $prender])->save();

        return true;
    }

    /**
     * Desconecta a la persona de ChatGPT: revoca todos sus tokens vivos, anula sus códigos sin canjear y apaga el permiso de
     * Excel. Los tokens de OTRA persona del mismo dueño no se tocan. Es idempotente.
     *
     * @param  \App\Models\User  $persona
     * @return void
     */
    public static function desconectar(User $persona)
    {
        $ahora = Carbon::now();

        McpOauthToken::where('user_id', $persona->id)->whereNull('revoked_at')->update(['revoked_at' => $ahora]);

        McpOauthCode::where('user_id', $persona->id)->whereNull('used_at')->update(['used_at' => $ahora]);

        McpOauthConexion::where('user_id', $persona->id)->update([
            'puede_importar_excel' => false,
            'conectada_at'         => null,
            'ultimo_uso_at'        => null,
        ]);
    }

    /* ------------------------------------------------------------------------------------------
     | Auxiliares
     |----------------------------------------------------------------------------------------- */

    /**
     * Un texto escalar del arreglo de entrada (string vacío si falta o no es escalar), recortado a un largo.
     *
     * @param  array<string, mixed>  $entrada  Parámetros.
     * @param  string  $clave  Nombre del parámetro.
     * @param  int  $largo  Tope de caracteres.
     * @return string
     */
    private static function texto(array $entrada, $clave, $largo = 300)
    {
        if (!isset($entrada[$clave]) || !is_scalar($entrada[$clave]) || is_bool($entrada[$clave])) {

            return '';
        }

        return substr((string) $entrada[$clave], 0, $largo);
    }

    /**
     * El `state` del pedido, completo: vacío si falta, no es texto o supera {@see MAX_STATE} (en ese caso
     * `validar_pedido_autorizacion()` rechaza el pedido; jamás se devuelve recortado).
     *
     * @param  array<string, mixed>  $entrada  Parámetros del pedido.
     * @return string
     */
    private static function state_del_pedido(array $entrada)
    {
        if (!isset($entrada['state']) || !is_string($entrada['state']) || strlen($entrada['state']) > self::MAX_STATE) {

            return '';
        }

        return $entrada['state'];
    }

    /**
     * Si el pedido trae un `state` de texto más largo que {@see MAX_STATE}.
     *
     * @param  array<string, mixed>  $entrada  Parámetros del pedido.
     * @return bool
     */
    private static function state_excede(array $entrada)
    {
        return isset($entrada['state']) && is_string($entrada['state']) && strlen($entrada['state']) > self::MAX_STATE;
    }

    /**
     * Si el `resource` del pedido (cuando viene) es la audiencia dada. Ausente o vacío vale.
     *
     * @param  array<string, mixed>  $entrada  Pedido (o cuerpo del canje).
     * @param  string  $audiencia  La audiencia esperada.
     * @return bool
     */
    private static function resource_coincide(array $entrada, $audiencia)
    {
        if (!array_key_exists('resource', $entrada) || is_null($entrada['resource']) || $entrada['resource'] === '') {

            return true;
        }

        return is_string($entrada['resource']) && hash_equals(rtrim((string) $audiencia, '/'), rtrim($entrada['resource'], '/'));
    }

    /**
     * Normaliza el scope pedido: el único que otorga el servidor es `mcp`. Ausente = `mcp`; `offline_access` se acepta y se
     * descarta (ChatGPT lo pide para recibir refresh tokens, que acá se emiten siempre); cualquier otro es inválido.
     *
     * @param  string  $pedido  Scope del pedido (separado por espacios).
     * @return string|null  El scope otorgado, o null si pide algo que el servidor no otorga.
     */
    private static function normalizar_scope($pedido)
    {
        $propio = McpOauthInstalacionHelper::scope();

        foreach (preg_split('/\s+/', trim((string) $pedido), -1, PREG_SPLIT_NO_EMPTY) as $scope) {

            if (!in_array($scope, [$propio, self::SCOPE_OFFLINE], true)) {

                return null;
            }
        }

        return $propio;
    }

    /**
     * 32 bytes aleatorios en base64url sin relleno (43 caracteres).
     *
     * @return string
     */
    private static function aleatorio_url()
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Un error del endpoint de token.
     *
     * @param  string  $error  Código OAuth.
     * @param  string  $descripcion  Descripción en castellano.
     * @return array{status: int, body: array<string, string>}
     */
    private static function error_de_token($error, $descripcion)
    {
        return ['status' => 400, 'body' => ['error' => $error, 'error_description' => $descripcion]];
    }

    /**
     * Un error de registro (DCR).
     *
     * @param  string  $error  `invalid_redirect_uri` o `invalid_client_metadata`.
     * @param  string  $descripcion  Descripción en castellano.
     * @return array{ok: bool, error: string, descripcion: string}
     */
    private static function falla_de_registro($error, $descripcion)
    {
        return ['ok' => false, 'error' => $error, 'descripcion' => $descripcion];
    }

    /**
     * Lista de valores de un campo del registro, si es un subconjunto de los permitidos.
     *
     * @param  array<string, mixed>  $entrada  Cuerpo del registro.
     * @param  string  $clave  Campo (`grant_types`, `response_types`).
     * @param  array<int, string>  $permitidos  Valores aceptables.
     * @param  array<int, string>  $defecto  Valor si el campo no viene.
     * @return array<int, string>|null  null si trae algo fuera de lo permitido.
     */
    private static function subconjunto(array $entrada, $clave, array $permitidos, array $defecto)
    {
        if (!isset($entrada[$clave])) {

            return $defecto;
        }

        if (!is_array($entrada[$clave]) || count($entrada[$clave]) === 0) {

            return null;
        }

        foreach ($entrada[$clave] as $valor) {

            if (!is_string($valor) || !in_array($valor, $permitidos, true)) {

                return null;
            }
        }

        return array_values(array_unique($entrada[$clave]));
    }

    /**
     * Nombre de cliente apto para mostrar: sin caracteres de control, recortado a 120, o null.
     *
     * @param  mixed  $valor  Lo que mandó el cliente.
     * @return string|null
     */
    private static function nombre_de_cliente($valor)
    {
        if (!is_string($valor)) {

            return null;
        }

        $limpio = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $valor));

        return $limpio === '' ? null : mb_substr($limpio, 0, 120);
    }
}
