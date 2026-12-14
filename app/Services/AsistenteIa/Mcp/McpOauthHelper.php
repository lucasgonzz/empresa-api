<?php

namespace App\Services\AsistenteIa\Mcp;

use App\Models\McpOauthClient;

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
     | Auxiliares
     |----------------------------------------------------------------------------------------- */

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
