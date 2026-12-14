<?php

namespace App\Services\AsistenteIa\Mcp;

use App\Http\Controllers\Helpers\ActualizacionDelSistemaHelper;
use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\SistemaBloqueadoHelper;
use App\Http\Controllers\Helpers\asistente_ia\LinkDePdfIaHelper;
use App\Models\User;

/**
 * La instalación vista desde OAuth (misión mcp-chatgpt-oauth, 14/12/2026): de quién es esta base, cuál es su dirección
 * pública, cuáles son los documentos de descubrimiento y quién puede conectar o seguir usando ChatGPT.
 *
 * 🔴 TODO SE CALCULA DE FORMA DETERMINISTA, NUNCA CON `url()` NI CON EL HOST DEL REQUEST. Con el hosting compartido
 * Laravel cuelga de `<host>/public` y `url()` cambia según cómo llegue el pedido; los metadatos con un host o un
 * `/public` equivocado mandan a ChatGPT a una dirección que no existe. La base sale de `config('mcp_oauth.base')` (la
 * escapatoria) o de `users.api_url` del dueño de ESTA instalación.
 *
 * Una instalación = un dueño (`config('app.USER_ID')`): es el `issuer` y la audiencia de los tokens.
 */
class McpOauthInstalacionHelper
{
    /** Slug de la extensión que habilita el módulo del asistente de IA. */
    const EXTENSION = 'agentes_ia';

    /** Ruta del servidor MCP debajo de la base: es el «recurso» protegido y la audiencia de los tokens. */
    const RUTA_DEL_MCP = '/api/mcp';

    /**
     * Si el OAuth está prendido (`config('mcp_oauth.enabled')`). Apagado, todo da 404 y los tokens ya emitidos no sirven.
     *
     * @return bool
     */
    public static function habilitado()
    {
        return (bool) config('mcp_oauth.enabled', true);
    }

    /**
     * El id del dueño de la instalación: `USER_ID` si es un dueño (sin `owner_id`); si no, el único dueño de la base; si hay
     * varios o ninguno, null.
     *
     * @return int|null
     */
    public static function owner_id()
    {
        $configurado = (int) config('app.USER_ID');

        if ($configurado > 0 && User::where('id', $configurado)->whereNull('owner_id')->exists()) {

            return $configurado;
        }

        $duenos = User::whereNull('owner_id')->limit(2)->pluck('id')->all();

        return count($duenos) === 1 ? (int) $duenos[0] : null;
    }

    /**
     * El dueño de la instalación (modelo) o null.
     *
     * @return \App\Models\User|null
     */
    public static function owner()
    {
        $owner_id = self::owner_id();

        return is_null($owner_id) ? null : User::find($owner_id);
    }

    /**
     * La base pública de la instalación, sin barra final: hosting compartido `https://api-x.comerciocity.com/public`, VPS
     * `https://api-x.comerciocity.com`.
     *
     * @return string
     */
    public static function base()
    {
        $forzada = rtrim(trim((string) config('mcp_oauth.base', '')), '/');

        if ($forzada !== '') {

            return $forzada;
        }

        $owner_id = self::owner_id();

        $base = is_null($owner_id) ? ApiUrlHelper::public_base() : LinkDePdfIaHelper::base_publica($owner_id);

        return rtrim(trim((string) $base), '/');
    }

    /**
     * El issuer del servidor de autorización (es la base).
     *
     * @return string
     */
    public static function issuer()
    {
        return self::base();
    }

    /**
     * La dirección del servidor MCP: es la que muestra la tarjeta y la audiencia (`resource`) de los tokens.
     *
     * @return string
     */
    public static function recurso()
    {
        return self::base() . self::RUTA_DEL_MCP;
    }

    /**
     * La dirección del documento de metadatos del recurso, la que se anuncia en el `WWW-Authenticate` del 401.
     *
     * @return string
     */
    public static function url_prm()
    {
        return self::base() . '/.well-known/oauth-protected-resource' . self::RUTA_DEL_MCP;
    }

    /**
     * El valor del header `WWW-Authenticate` que guía al cliente al documento de metadatos.
     *
     * @param  bool  $token_invalido  true suma `error="invalid_token"` (había un access token y no sirvió).
     * @return string
     */
    public static function www_authenticate($token_invalido = false)
    {
        $valor = 'Bearer resource_metadata="' . self::url_prm() . '", scope="' . self::scope() . '"';

        return $token_invalido ? $valor . ', error="invalid_token"' : $valor;
    }

    /**
     * El único scope que otorga el servidor.
     *
     * @return string
     */
    public static function scope()
    {
        return (string) config('mcp_oauth.scope', 'mcp');
    }

    /**
     * El nombre del negocio de la instalación (para la pantalla de consentimiento y los metadatos).
     *
     * @return string  `company_name` del dueño o «tu sistema».
     */
    public static function nombre_del_negocio()
    {
        $owner = self::owner();

        $nombre = is_null($owner) ? '' : trim((string) $owner->company_name);

        return $nombre === '' ? 'tu sistema' : $nombre;
    }

    /**
     * Metadatos del recurso protegido (RFC 9728).
     *
     * @return array<string, mixed>
     */
    public static function metadatos_del_recurso()
    {
        return [
            'resource'                 => self::recurso(),
            'authorization_servers'    => [self::issuer()],
            'scopes_supported'         => [self::scope()],
            'bearer_methods_supported' => ['header'],
            'resource_name'            => 'ComercioCity — ' . self::nombre_del_negocio(),
        ];
    }

    /**
     * Metadatos del servidor de autorización (RFC 8414 y OpenID discovery).
     *
     * @return array<string, mixed>
     */
    public static function metadatos_del_servidor()
    {
        $base = self::issuer();

        return [
            'issuer'                                         => $base,
            'authorization_endpoint'                         => $base . '/mcp/oauth/authorize',
            'token_endpoint'                                 => $base . '/api/mcp/oauth/token',
            'registration_endpoint'                          => $base . '/api/mcp/oauth/register',
            'response_types_supported'                       => ['code'],
            'grant_types_supported'                          => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported'               => ['S256'],
            'token_endpoint_auth_methods_supported'          => ['none'],
            'scopes_supported'                               => [self::scope()],
            'authorization_response_iss_parameter_supported' => true,
        ];
    }

    /**
     * El dueño del negocio al que pertenece una persona (ella misma si es dueña).
     *
     * @param  \App\Models\User  $persona
     * @return int
     */
    public static function owner_id_de(User $persona)
    {
        return (int) (empty($persona->owner_id) ? $persona->id : $persona->owner_id);
    }

    /**
     * Si la persona es de ESTA instalación (su dueño es el de la base). Sin dueño resuelto (varios dueños y sin `USER_ID`)
     * no se puede acotar y se acepta a cualquiera.
     *
     * @param  \App\Models\User  $persona
     * @return bool
     */
    public static function es_de_la_instalacion(User $persona)
    {
        $owner_id = self::owner_id();

        return is_null($owner_id) || self::owner_id_de($persona) === $owner_id;
    }

    /**
     * Por qué NO se le puede dar acceso a la persona en cada uso del access token: no es de la instalación o no es el dueño
     * ni administradora. Las extensiones, el bloqueo, la prueba vencida y la actualización los cortan los middlewares que ya
     * corren en el grupo `api` (ven a la persona en el guard `sanctum`).
     *
     * @param  \App\Models\User  $persona
     * @return string|null  null si puede seguir; si no, el motivo en una frase.
     */
    public static function motivo_de_rechazo_en_uso(User $persona)
    {
        if (!self::es_de_la_instalacion($persona)) {

            return 'Tu usuario no pertenece a este sistema.';
        }

        if (!empty($persona->owner_id) && !(bool) $persona->admin_access) {

            return 'Tu usuario no puede conectar el asistente. Pedile al dueño que te dé acceso de administrador.';
        }

        return null;
    }

    /**
     * Por qué NO se puede conectar (o renovar la conexión de) la persona: la política completa. Se evalúa al consentir y al
     * renovar con el refresh token.
     *
     * Orden: instalación y rol (los de uso), extensión del asistente, prueba vencida, sistema bloqueado, actualización en curso.
     *
     * @param  \App\Models\User  $persona
     * @return string|null  null si puede; si no, el motivo en una frase (para mostrar a quien ya probó su contraseña).
     */
    public static function motivo_de_rechazo(User $persona)
    {
        $rechazo = self::rechazo_clasificado($persona);

        return is_null($rechazo) ? null : $rechazo['motivo'];
    }

    /**
     * Lo mismo que {@see motivo_de_rechazo()} pero diciendo si el motivo es TRANSITORIO (se levanta solo o lo levanta
     * administración: prueba vencida, sistema bloqueado, actualización en curso) o PERMANENTE (la persona ya no es de la
     * instalación, ya no es dueña ni administradora, o el sistema no tiene la extensión). Con un motivo transitorio el refresh
     * token no se consume ni se revoca la familia: ChatGPT puede reintentar más tarde sin que el comerciante reconecte.
     *
     * @param  \App\Models\User  $persona
     * @return array{motivo: string, transitorio: bool}|null
     */
    public static function rechazo_clasificado(User $persona)
    {
        $en_uso = self::motivo_de_rechazo_en_uso($persona);

        if (!is_null($en_uso)) {

            return ['motivo' => $en_uso, 'transitorio' => false];
        }

        $dueno = User::find(self::owner_id_de($persona));

        if (is_null($dueno) || !collect($dueno->extencions)->contains('slug', self::EXTENSION)) {

            return ['motivo' => 'Tu sistema no tiene el asistente de IA activo.', 'transitorio' => false];
        }

        if (PruebaHelper::vencida_para($persona)) {

            return ['motivo' => 'La prueba gratuita de tu sistema venció.', 'transitorio' => true];
        }

        if (SistemaBloqueadoHelper::bloquea_el_ingreso($persona)) {

            return ['motivo' => SistemaBloqueadoHelper::MENSAJE, 'transitorio' => true];
        }

        if (ActualizacionDelSistemaHelper::bloquea_el_ingreso($persona)) {

            return ['motivo' => ActualizacionDelSistemaHelper::MENSAJE_ACTUALIZANDO, 'transitorio' => true];
        }

        return null;
    }

    /**
     * Normaliza un número de documento escrito en un formulario: pasa los caracteres de ancho completo a ASCII, y deja sólo
     * letras y dígitos ASCII (fuera espacios de cualquier tipo —incluido el NBSP—, puntos y guiones). Sirve para armar la clave
     * del límite de intentos: la base compara con collation unicode_ci y trata «９０１» igual que «901», así que el contador
     * tiene que hacer lo mismo.
     *
     * @param  string  $documento
     * @return string
     */
    public static function normalizar_documento($documento)
    {
        $ascii = mb_convert_kana((string) $documento, 'a', 'UTF-8');

        return (string) preg_replace('/[^0-9A-Za-z]/', '', $ascii);
    }
}
