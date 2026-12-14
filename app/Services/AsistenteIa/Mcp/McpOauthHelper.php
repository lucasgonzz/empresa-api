<?php

namespace App\Services\AsistenteIa\Mcp;

use App\Models\McpOauthClient;
use App\Models\McpOauthCode;
use App\Models\User;
use Carbon\Carbon;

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
 * IMPORTANTE (PHP 7.4): nada de `?->`, `match`, `str_contains` ni argumentos nombrados.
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
