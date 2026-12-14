<?php

namespace Tests\Feature\Mcp;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * Base de los tests de la misión mcp-chatgpt-oauth: ChatGPT se conecta al MCP de empresa por OAuth 2.1 (registro
 * dinámico, PKCE S256, refresh con rotación) con el login del propio sistema como pantalla de consentimiento.
 *
 * Extiende McpTestCase: el dueño de la suite (con la extensión `agentes_ia` y su clave de Claude) sale de ahí. Acá se
 * le suma el documento, la URL pública de la API (`users.api_url`) y la configuración de la instalación.
 *
 * 🔴 EL CONTRATO QUE FIJAN LOS TESTS (lo que el plan no nombra y el Programador tiene que respetar):
 *   - Campos del POST de consentimiento `mcp/oauth/authorize` (los mismos que el GET, reenviados como campos ocultos):
 *     `response_type`, `client_id`, `redirect_uri`, `code_challenge`, `code_challenge_method`, `state`, `scope`,
 *     `resource`; más `doc_number`, `password` y `decision` (`permitir` | `no_permitir`). Más el `_token` de CSRF.
 *   - Tablas: `mcp_oauth_clients`, `mcp_oauth_codes` (`code_hash`, `user_id`, `owner_id`), `mcp_oauth_tokens`
 *     (`access_hash`, `refresh_hash`, `family`, `user_id`, `revoked_at`), `mcp_oauth_conexiones` (`user_id`,
 *     `puede_importar_excel`, `conectada_at`, `ultimo_uso_at`).
 *   - El consentimiento no usa la sesión del login: la persona se identifica con `users.doc_number` + contraseña.
 *
 * 🔴 ENTRE REQUESTS DE UN MISMO TEST: `como_otro_cliente()` (= `forgetGuards()`). El guard `sanctum` guarda el usuario
 * entre requests del mismo proceso; sin eso, un test de "este token ya no entra" pasaría por el motivo equivocado
 * (la persona quedó cacheada del request anterior). Lo mismo después de un `actingAs()`.
 *
 * 🔴 LA CACHE: los helpers que autorizan la vacían antes (`Cache::flush()`), así el limitador de intentos del login
 * (5 por documento+IP) no se acumula entre las varias autorizaciones que arma un test. El test del límite
 * (21_…::test_clave_mala_documento_inexistente_y_limite) NO usa estos helpers.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
abstract class McpOauthTestCase extends McpTestCase
{
    /** Documento del dueño de la suite en el consentimiento. */
    const DOC_DUENO = '90111222';

    /** Documento del empleado con o sin `admin_access`. */
    const DOC_EMPLEADO = '90222333';

    /** Documento del dueño de OTRA instalación. */
    const DOC_OTRO_DUENO = '90333444';

    /** Contraseña de todas las personas de la suite (la de McpTestCase). */
    const CLAVE = 'secret';

    /** Base pública de la API del dueño (VPS: sin `/public`). */
    const BASE_VPS = 'https://api-prueba.comerciocity.com';

    /** Una de las dos redirecciones que usa ChatGPT. */
    const REDIRECT = 'https://chatgpt.com/connector_platform_oauth_redirect';

    /** El `state` que manda el cliente en los pedidos válidos. */
    const ESTADO = 'estado-abc-123';

    /**
     * Las cuatro URLs de descubrimiento: PRM de la ruta del MCP, PRM de la raíz, metadatos RFC 8414 y OIDC.
     *
     * @var array<int, string>
     */
    const WELL_KNOWN = [
        '.well-known/oauth-protected-resource/api/mcp',
        '.well-known/oauth-protected-resource',
        '.well-known/oauth-authorization-server',
        '.well-known/openid-configuration',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Cache limpia: sin intentos de login ni bloqueos cacheados de otro test.
        Cache::flush();

        DB::table('users')->where('id', $this->dueno->id)->update([
            'doc_number' => self::DOC_DUENO,
            'api_url'    => self::BASE_VPS,
        ]);

        $this->dueno->refresh();

        // La instalación: este dueño es el de la base; VPS (sin /public) salvo que el test diga otra cosa.
        config([
            'app.USER_ID'        => $this->dueno->id,
            'app.VPS'            => true,
            'app.APP_ENV'        => 'testing',
            'mcp_oauth.enabled'  => true,
            'mcp_oauth.base'     => '',
        ]);
    }

    protected function tearDown(): void
    {
        // Por si un test dejó la hora o el entorno movidos.
        Carbon::setTestNow(null);

        parent::tearDown();
    }

    /**
     * La base pública de la instalación según el hosting: VPS sin `/public`, hosting compartido con `/public`.
     *
     * @param  bool  $vps
     * @return string
     */
    protected function base($vps = true)
    {
        config(['app.VPS' => $vps]);

        return $vps ? self::BASE_VPS : self::BASE_VPS . '/public';
    }

    /**
     * La audiencia (resource) del MCP de la instalación.
     *
     * @param  bool  $vps
     * @return string
     */
    protected function recurso($vps = true)
    {
        return $this->base($vps) . '/api/mcp';
    }

    /**
     * Un empleado del dueño CON documento (para poder autorizar) y el `admin_access` pedido.
     *
     * @param  int  $admin_access
     * @param  string  $documento
     * @return \App\Models\User
     */
    protected function empleado_con_documento($admin_access = 0, $documento = self::DOC_EMPLEADO)
    {
        $empleado = $this->empleado($admin_access);

        DB::table('users')->where('id', $empleado->id)->update(['doc_number' => $documento]);

        return $empleado->refresh();
    }

    /**
     * Otro dueño (otra instalación) con documento, para los tests de aislamiento.
     *
     * @return \App\Models\User
     */
    protected function otro_dueno_con_documento()
    {
        $otro = $this->otro_dueno(true);

        DB::table('users')->where('id', $otro->id)->update(['doc_number' => self::DOC_OTRO_DUENO]);

        return $otro->refresh();
    }

    /**
     * El documento con el que la persona se identifica en el consentimiento.
     *
     * @param  \App\Models\User  $persona
     * @return string
     */
    protected function documento_de(User $persona)
    {
        return (string) DB::table('users')->where('id', $persona->id)->value('doc_number');
    }

    /**
     * Registra un cliente por DCR (como lo hace ChatGPT) y devuelve su `client_id`.
     *
     * @param  string  $redirect_uri
     * @return string
     */
    protected function registrar_cliente($redirect_uri = self::REDIRECT)
    {
        $respuesta = $this->postJson('api/mcp/oauth/register', [
            'client_name'                => 'ChatGPT',
            'redirect_uris'              => [$redirect_uri],
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => 'none',
        ]);

        $respuesta->assertStatus(201);

        $client_id = (string) $respuesta->json('client_id');

        $this->assertNotEquals('', $client_id, 'El registro tiene que devolver client_id: ' . $respuesta->getContent());

        return $client_id;
    }

    /**
     * Un par PKCE: verifier de 64 caracteres y su challenge S256 (base64url sin relleno del sha256).
     *
     * @return array{verifier: string, challenge: string}
     */
    protected function pkce()
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

        $this->assertSame(64, strlen($verifier));

        return [
            'verifier'  => $verifier,
            'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ];
    }

    /**
     * Los parámetros de un pedido de autorización VÁLIDO (los del GET y los campos ocultos del POST).
     *
     * @param  string  $client_id
     * @param  string  $challenge
     * @param  string  $redirect_uri
     * @return array<string, string>
     */
    protected function pedido($client_id, $challenge, $redirect_uri = self::REDIRECT)
    {
        return [
            'response_type'         => 'code',
            'client_id'             => $client_id,
            'redirect_uri'          => $redirect_uri,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
            'state'                 => self::ESTADO,
            'scope'                 => 'mcp',
            'resource'              => $this->recurso(true),
        ];
    }

    /**
     * El GET de la pantalla de consentimiento.
     *
     * @param  array  $pedido
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pantalla(array $pedido)
    {
        return $this->get('mcp/oauth/authorize?' . http_build_query($pedido));
    }

    /**
     * El POST del consentimiento: "Permitir" con las credenciales de la persona (o lo que se pase en `$extra`).
     *
     * 🔴 Vacía la cache antes (ver la nota de la clase) y manda un `_token` de CSRF con su sesión.
     *
     * @param  array  $pedido
     * @param  \App\Models\User|null  $persona
     * @param  string  $clave
     * @param  array  $extra  Pisa o suma campos (p. ej. `['decision' => 'no_permitir']`).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function consentir(array $pedido, User $persona = null, $clave = self::CLAVE, array $extra = [])
    {
        Cache::flush();

        $persona = is_null($persona) ? $this->dueno : $persona;

        $campos = array_merge($pedido, [
            '_token'     => 'token-csrf-de-prueba',
            'doc_number' => $this->documento_de($persona),
            'password'   => $clave,
            'decision'   => 'permitir',
        ], $extra);

        return $this->withSession(['_token' => 'token-csrf-de-prueba'])
            ->post('mcp/oauth/authorize', $campos);
    }

    /**
     * Los parámetros de la query de la redirección (302) de una respuesta.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return array<string, string>
     */
    protected function query_de_la_redireccion(TestResponse $respuesta)
    {
        $location = (string) $respuesta->headers->get('Location');

        $this->assertNotEquals('', $location, 'Tenía que redirigir (302 con Location): ' . $respuesta->getStatusCode());

        $partes = parse_url($location);

        $query = [];
        parse_str(isset($partes['query']) ? $partes['query'] : '', $query);

        return $query;
    }

    /**
     * Autoriza a la persona (flujo feliz) y devuelve el `code` de la redirección.
     *
     * @param  array  $pedido
     * @param  \App\Models\User|null  $persona
     * @return string
     */
    protected function obtener_codigo(array $pedido, User $persona = null)
    {
        $respuesta = $this->consentir($pedido, $persona);

        $respuesta->assertStatus(302);

        $query = $this->query_de_la_redireccion($respuesta);

        $this->assertArrayHasKey('code', $query, 'La redirección tenía que traer el code: ' . $respuesta->headers->get('Location'));

        return (string) $query['code'];
    }

    /**
     * POST al endpoint de token (form-urlencoded, como lo hace ChatGPT).
     *
     * @param  array  $campos
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_token(array $campos)
    {
        return $this->post('api/mcp/oauth/token', $campos, ['Accept' => 'application/json']);
    }

    /**
     * Canjea un código por el par de tokens.
     *
     * @param  string  $code
     * @param  string  $verifier
     * @param  string  $client_id
     * @param  array  $extra  Pisa o suma campos (p. ej. `['redirect_uri' => '…']`).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function canjear($code, $verifier, $client_id, array $extra = [])
    {
        return $this->pedir_token(array_merge([
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'code_verifier' => $verifier,
            'client_id'     => $client_id,
            'redirect_uri'  => self::REDIRECT,
        ], $extra));
    }

    /**
     * Renueva con el refresh token.
     *
     * @param  string  $refresh
     * @param  string  $client_id
     * @param  array  $extra
     * @return \Illuminate\Testing\TestResponse
     */
    protected function renovar($refresh, $client_id, array $extra = [])
    {
        return $this->pedir_token(array_merge([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id'     => $client_id,
        ], $extra));
    }

    /**
     * Un código ya emitido para la persona, con todo lo que hace falta para canjearlo.
     *
     * @param  \App\Models\User|null  $persona
     * @param  string|null  $client_id  null = registra un cliente nuevo.
     * @return array{code: string, verifier: string, client_id: string}
     */
    protected function nuevo_codigo(User $persona = null, $client_id = null)
    {
        $client_id = is_null($client_id) ? $this->registrar_cliente() : $client_id;

        $pkce = $this->pkce();

        $code = $this->obtener_codigo($this->pedido($client_id, $pkce['challenge']), $persona);

        return ['code' => $code, 'verifier' => $pkce['verifier'], 'client_id' => $client_id];
    }

    /**
     * El flujo completo (DCR → autorizar → canjear) para una persona; devuelve el par de tokens y lo necesario para seguir.
     *
     * @param  \App\Models\User|null  $persona  null = el dueño de la suite.
     * @return array{access: string, refresh: string, client_id: string, code: string, verifier: string, respuesta: \Illuminate\Testing\TestResponse}
     */
    protected function token_oauth(User $persona = null)
    {
        $codigo = $this->nuevo_codigo($persona);

        $respuesta = $this->canjear($codigo['code'], $codigo['verifier'], $codigo['client_id']);

        $respuesta->assertStatus(200);

        $this->assertNotEquals('', (string) $respuesta->json('access_token'), 'El canje tenía que devolver access_token: ' . $respuesta->getContent());

        $this->como_otro_cliente();

        return [
            'access'    => (string) $respuesta->json('access_token'),
            'refresh'   => (string) $respuesta->json('refresh_token'),
            'client_id' => $codigo['client_id'],
            'code'      => $codigo['code'],
            'verifier'  => $codigo['verifier'],
            'respuesta' => $respuesta,
        ];
    }

    /**
     * Los headers de un request MCP con el access token de OAuth.
     *
     * @param  string  $access
     * @param  array  $extra
     * @return array<string, string>
     */
    protected function headers_oauth($access, array $extra = [])
    {
        return $this->headers($access, null, $extra);
    }

    /**
     * Un `ping` por `api/mcp` con el access token (como otro cliente: sin el usuario cacheado del request anterior).
     *
     * @param  string  $access
     * @param  array  $extra_headers
     * @return \Illuminate\Testing\TestResponse
     */
    protected function ping_con($access, array $extra_headers = [])
    {
        $this->como_otro_cliente();

        return $this->postJson('api/mcp', $this->mensaje('ping'), $this->headers_oauth($access, $extra_headers));
    }

    /**
     * Cuántas filas tiene una tabla de OAuth con ese filtro (0 si la tabla todavía no existe: el motivo del rojo lo da el
     * status, no una excepción de SQL en un helper).
     *
     * @param  string  $tabla
     * @param  array  $donde
     * @return int
     */
    protected function filas($tabla, array $donde = [])
    {
        if (!Schema::hasTable($tabla)) {
            return 0;
        }

        return DB::table($tabla)->where($donde)->count();
    }

    /**
     * Todas las filas de una tabla de OAuth con ese filtro (vacío si la tabla no existe).
     *
     * @param  string  $tabla
     * @param  array  $donde
     * @return array<int, object>
     */
    protected function traer($tabla, array $donde = [])
    {
        if (!Schema::hasTable($tabla)) {
            return [];
        }

        return DB::table($tabla)->where($donde)->get()->all();
    }
}
