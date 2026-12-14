<?php

namespace Tests\Feature\Mcp;

use App\Http\Controllers\Helpers\SistemaBloqueadoHelper;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Misión mcp-chatgpt-oauth — AUTORIZACIÓN Y CONSENTIMIENTO (CA8 a CA16 del plan).
 *
 * `GET mcp/oauth/authorize` muestra la pantalla («Conectar ChatGPT con tu sistema»); `POST mcp/oauth/authorize` decide:
 * pide número de documento y contraseña del sistema, aplica la política (dueño o administrador, extensión, prueba,
 * bloqueo) y redirige a ChatGPT con el `code` (o con `access_denied`).
 *
 * 🔴 EL MODO DE FALLA QUE TAPA: una pantalla que se pueda embeber (clickjacking) o que tenga `form-action` (Chrome lo aplica
 * a la redirección posterior y bloquea la vuelta a chatgpt.com); redirigir a una URL no registrada (open redirect); un
 * consentimiento que TOME LA SESIÓN del dueño (candado de sesión única: `users.session_id`/`last_activity`); un login que
 * revele si el documento existe (tiempo y mensaje) o que se pueda forzar por fuerza bruta; y que un empleado raso, un
 * sistema bloqueado o un dueño sin la extensión terminen emitiendo un código.
 *
 * Motivo esperado del rojo ANTES de la implementación: `GET|POST mcp/oauth/authorize` y `POST api/mcp/oauth/register`
 * dan 404 (no hay rutas).
 *
 * 🔴 El CSRF no se verifica bajo phpunit (Laravel lo saltea cuando `runningUnitTests`): el test del CSRF vencido saca la app
 * del entorno `testing` para que el middleware real corra.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 *
 * @group mcp
 */
class Oauth_autorizacion_Test extends McpOauthTestCase
{
    /** Texto del error de credencial (el mismo para documento inexistente y para contraseña mala). */
    const TEXTO_CREDENCIAL = 'El número de documento o la contraseña no son correctos.';

    /**
     * 🔴 CA8: la pantalla de un pedido válido sale con el título, el nombre del negocio, los campos y los botones, y con las
     * cabeceras que impiden embeberla; la CSP lleva `frame-ancestors 'none'` y NO `form-action`.
     *
     * @test
     */
    public function test_pantalla_con_cabeceras_de_seguridad()
    {
        $cliente = $this->registrar_cliente();

        $respuesta = $this->pantalla($this->pedido($cliente, $this->pkce()['challenge']));

        $respuesta->assertStatus(200);
        $respuesta->assertSee('Conectar ChatGPT con tu sistema');
        $respuesta->assertSee($this->dueno->company_name);
        $respuesta->assertSee('Número de documento');
        $respuesta->assertSee('Contraseña');
        $respuesta->assertSee('Permitir');
        $respuesta->assertSee('No permitir');

        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertSame('DENY', $respuesta->headers->get('X-Frame-Options'));

        $csp = (string) $respuesta->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString('form-action', $csp, 'form-action bloquearía la redirección de vuelta a chatgpt.com.');
    }

    /**
     * 🔴 CA9: los errores fatales (cliente inexistente, redirect no registrado, `response_type=token`) dan 400 con la vista de
     * aviso y NUNCA redirigen: no se le devuelve nada a una URL que no se pudo validar.
     *
     * @test
     */
    public function test_errores_fatales_no_redirigen()
    {
        $cliente = $this->registrar_cliente();
        $challenge = $this->pkce()['challenge'];

        $casos = [
            'cliente inexistente'    => array_merge($this->pedido($cliente, $challenge), ['client_id' => 'cce_c_' . str_repeat('0', 32)]),
            'redirect no registrado' => array_merge($this->pedido($cliente, $challenge), ['redirect_uri' => 'https://chatgpt.com/connector/oauth/otro']),
            'redirect ausente'       => array_diff_key($this->pedido($cliente, $challenge), ['redirect_uri' => 1]),
            'response_type=token'    => array_merge($this->pedido($cliente, $challenge), ['response_type' => 'token']),
        ];

        foreach ($casos as $nombre => $pedido) {
            $respuesta = $this->pantalla($pedido);

            $respuesta->assertStatus(400);
            $respuesta->assertHeaderMissing('Location');
            $respuesta->assertSee('Este pedido de conexión no es válido', true);
            $this->assertStringNotContainsString('Permitir', $respuesta->getContent(), $nombre . ': no hay botón para consentir un pedido roto.');
        }
    }

    /**
     * 🔴 CA10: los errores con redirect válido (PKCE ausente o débil, resource ajeno, scope inválido, state gigante) redirigen
     * a la `redirect_uri` registrada con `error`, el `state` (cuando aplica) y `iss=<base>`.
     *
     * @test
     */
    public function test_errores_con_redirect_llevan_state_e_iss()
    {
        $cliente = $this->registrar_cliente();
        $challenge = $this->pkce()['challenge'];
        $valido = $this->pedido($cliente, $challenge);

        $casos = [
            'sin code_challenge'    => [array_diff_key($valido, ['code_challenge' => 1]), 'invalid_request', true],
            'method plain'          => [array_merge($valido, ['code_challenge_method' => 'plain']), 'invalid_request', true],
            'challenge de 20'       => [array_merge($valido, ['code_challenge' => str_repeat('a', 20)]), 'invalid_request', true],
            'resource ajeno'        => [array_merge($valido, ['resource' => 'https://otra.test/api/mcp']), 'invalid_target', true],
            'scope admin'           => [array_merge($valido, ['scope' => 'admin']), 'invalid_scope', true],
            'state de 2049'         => [array_merge($valido, ['state' => str_repeat('s', 2049)]), 'invalid_request', false],
        ];

        foreach ($casos as $nombre => $caso) {
            list($pedido, $error, $con_state) = $caso;

            $respuesta = $this->pantalla($pedido);

            $respuesta->assertStatus(302);

            $location = (string) $respuesta->headers->get('Location');

            $this->assertStringStartsWith(self::REDIRECT . '?', $location, $nombre);

            $query = $this->query_de_la_redireccion($respuesta);

            $this->assertSame($error, $query['error'], $nombre . ': ' . $location);
            $this->assertSame(self::BASE_VPS, $query['iss'], $nombre . ': el issuer viaja en la redirección (RFC 9207).');

            if ($con_state) {
                $this->assertSame(self::ESTADO, $query['state'], $nombre);
            } else {
                $this->assertArrayNotHasKey('state', $query, $nombre . ': un state de 2049 caracteres no se devuelve.');
            }
        }
    }

    /**
     * 🔴 CA11: el dueño con credencial correcta y «Permitir» → 302 a ChatGPT con `code` de 64 hex, el mismo `state` e `iss`. En
     * la tabla queda SÓLO el hash del código, con la persona y el dueño; el consentimiento NO toma la sesión (ni el candado
     * de sesión única) ni deja al dueño logueado en el guard web.
     *
     * @test
     */
    public function test_el_dueno_autoriza_sin_tomar_la_sesion()
    {
        DB::table('users')->where('id', $this->dueno->id)->update(['session_id' => 'sesion-original', 'last_activity' => '2026-12-01 10:00:00']);

        $antes = DB::table('users')->where('id', $this->dueno->id)->first(['session_id', 'last_activity']);

        $cliente = $this->registrar_cliente();
        $pedido = $this->pedido($cliente, $this->pkce()['challenge']);

        $respuesta = $this->consentir($pedido);

        $respuesta->assertStatus(302);

        $query = $this->query_de_la_redireccion($respuesta);

        $this->assertStringStartsWith(self::REDIRECT . '?', (string) $respuesta->headers->get('Location'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $query['code']);
        $this->assertSame(self::ESTADO, $query['state']);
        $this->assertSame(self::BASE_VPS, $query['iss']);
        $this->assertArrayNotHasKey('error', $query);

        $this->assertSame(1, $this->filas('mcp_oauth_codes', ['code_hash' => hash('sha256', $query['code'])]), 'Se guarda sha256(code).');
        $this->assertSame(0, $this->filas('mcp_oauth_codes', ['code_hash' => $query['code']]), 'Nunca el código en claro.');

        $fila = $this->traer('mcp_oauth_codes', ['code_hash' => hash('sha256', $query['code'])])[0];

        $this->assertEquals($this->dueno->id, $fila->user_id);
        $this->assertEquals($this->dueno->id, $fila->owner_id);
        $this->assertSame($cliente, $fila->client_id);

        $despues = DB::table('users')->where('id', $this->dueno->id)->first(['session_id', 'last_activity']);

        $this->assertEquals($antes->session_id, $despues->session_id, 'No toma el candado de sesión única.');
        $this->assertEquals($antes->last_activity, $despues->last_activity);
        $this->assertFalse(Auth::guard('web')->check(), 'El consentimiento no inicia sesión.');
    }

    /**
     * 🔴 CA12: contraseña mala → 422 con el texto de credencial, sin código. Un documento inexistente da el MISMO 422 y corre
     * un `Hash::check` (no se distingue por tiempo). Al sexto intento con el mismo documento e IP → 429 «Esperá 15 minutos».
     *
     * 🔴 Este test NO usa los helpers que vacían la cache: el limitador cuenta intentos seguidos.
     *
     * @test
     */
    public function test_clave_mala_documento_inexistente_y_limite()
    {
        $cliente = $this->registrar_cliente();
        $pedido = $this->pedido($cliente, $this->pkce()['challenge']);

        $mala = function () use ($pedido) {
            return $this->withSession(['_token' => 'token-csrf-de-prueba'])->post('mcp/oauth/authorize', array_merge($pedido, [
                '_token'     => 'token-csrf-de-prueba',
                'doc_number' => self::DOC_DUENO,
                'password'   => 'contraseña-equivocada',
                'decision'   => 'permitir',
            ]));
        };

        // Intentos 1 a 5: 422 con el texto, sin código.
        for ($intento = 1; $intento <= 5; $intento++) {
            $respuesta = $mala();

            $respuesta->assertStatus(422);
            $respuesta->assertSee(self::TEXTO_CREDENCIAL);
            $respuesta->assertHeaderMissing('Location');
        }

        $this->assertSame(0, $this->filas('mcp_oauth_codes', ['user_id' => $this->dueno->id]), 'Una credencial mala no emite código.');

        // Sexto: bloqueado.
        $sexto = $mala();

        $sexto->assertStatus(429);
        $sexto->assertSee('Esperá 15 minutos');

        // Documento inexistente (otro documento = otro contador): mismo 422 y UN Hash::check aunque no haya usuario.
        Hash::spy();

        $inexistente = $this->withSession(['_token' => 'token-csrf-de-prueba'])->post('mcp/oauth/authorize', array_merge($pedido, [
            '_token'     => 'token-csrf-de-prueba',
            'doc_number' => '99999999',
            'password'   => 'cualquiera',
            'decision'   => 'permitir',
        ]));

        $inexistente->assertStatus(422);
        $inexistente->assertSee(self::TEXTO_CREDENCIAL);

        Hash::shouldHaveReceived('check')->once();
    }

    /**
     * 🔴 CA13: un empleado SIN `admin_access` con credencial correcta → 403 «Tu usuario no puede conectar el asistente…» y
     * sin código; el mismo empleado CON `admin_access=1` → 302 con `code`.
     *
     * @test
     */
    public function test_empleado_sin_y_con_admin_access()
    {
        $empleado = $this->empleado_con_documento(0);

        $cliente = $this->registrar_cliente();
        $pedido = $this->pedido($cliente, $this->pkce()['challenge']);

        $rechazado = $this->consentir($pedido, $empleado);

        $rechazado->assertStatus(403);
        $rechazado->assertSee('Tu usuario no puede conectar el asistente');
        $this->assertSame(0, $this->filas('mcp_oauth_codes', ['user_id' => $empleado->id]));

        DB::table('users')->where('id', $empleado->id)->update(['admin_access' => 1]);

        $admitido = $this->consentir($pedido, $empleado);

        $admitido->assertStatus(302);

        $query = $this->query_de_la_redireccion($admitido);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $query['code']);
        $this->assertSame(1, $this->filas('mcp_oauth_codes', ['user_id' => $empleado->id]));

        // El código es de la PERSONA (el empleado), con el dueño de la instalación como owner.
        $fila = $this->traer('mcp_oauth_codes', ['user_id' => $empleado->id])[0];

        $this->assertEquals($this->dueno->id, $fila->owner_id);
    }

    /**
     * 🔴 CA14: sin la extensión `agentes_ia` → 403 «Tu sistema no tiene el asistente de IA activo.»; sistema bloqueado → 403
     * con su motivo; una persona de OTRO dueño (con `USER_ID` = este dueño) → 422 de credencial (no se revela que existe).
     * Ninguno emite código.
     *
     * @test
     */
    public function test_sin_extension_bloqueado_u_otro_dueno()
    {
        $cliente = $this->registrar_cliente();
        $pedido = $this->pedido($cliente, $this->pkce()['challenge']);

        // Sistema bloqueado por administración.
        DB::table('users')->where('id', $this->dueno->id)->update(['sistema_bloqueado' => 1]);
        SistemaBloqueadoHelper::olvidar_cache($this->dueno->id);

        $bloqueado = $this->consentir($pedido);

        $bloqueado->assertStatus(403);
        $bloqueado->assertSee('Tu sistema fue bloqueado');

        DB::table('users')->where('id', $this->dueno->id)->update(['sistema_bloqueado' => 0]);
        SistemaBloqueadoHelper::olvidar_cache($this->dueno->id);

        // Sin la extensión del asistente.
        $this->dueno->extencions()->detach();

        $sin_extension = $this->consentir($pedido);

        $sin_extension->assertStatus(403);
        $sin_extension->assertSee('Tu sistema no tiene el asistente de IA activo.');

        $this->dar_extension($this->dueno);

        // Una persona de OTRA instalación: la credencial «no existe» para esta.
        $otro = $this->otro_dueno_con_documento();

        $ajeno = $this->consentir($pedido, $otro);

        $ajeno->assertStatus(422);
        $ajeno->assertSee(self::TEXTO_CREDENCIAL);

        $this->assertSame(0, $this->filas('mcp_oauth_codes', ['owner_id' => $this->dueno->id]), 'Ninguno emitió código.');
        $this->assertSame(0, $this->filas('mcp_oauth_codes', ['user_id' => $otro->id]));
    }

    /**
     * 🔴 CA15: «No permitir» → 302 con `error=access_denied`, `state` e `iss`, SIN pedir credenciales (no se hace ningún
     * `Hash::check`) y sin crear código.
     *
     * @test
     */
    public function test_no_permitir()
    {
        $cliente = $this->registrar_cliente();
        $pedido = $this->pedido($cliente, $this->pkce()['challenge']);

        Hash::spy();

        $respuesta = $this->withSession(['_token' => 'token-csrf-de-prueba'])->post('mcp/oauth/authorize', array_merge($pedido, [
            '_token'   => 'token-csrf-de-prueba',
            'decision' => 'no_permitir',
        ]));

        $respuesta->assertStatus(302);

        $query = $this->query_de_la_redireccion($respuesta);

        $this->assertStringStartsWith(self::REDIRECT . '?', (string) $respuesta->headers->get('Location'));
        $this->assertSame('access_denied', $query['error']);
        $this->assertSame(self::ESTADO, $query['state']);
        $this->assertSame(self::BASE_VPS, $query['iss']);
        $this->assertArrayNotHasKey('code', $query);

        Hash::shouldNotHaveReceived('check');

        $this->assertSame(0, $this->filas('mcp_oauth_codes', ['owner_id' => $this->dueno->id]));
    }

    /**
     * 🔴 CA16: un POST con el token CSRF vencido (la pantalla estuvo abierta mucho) da 419 con el aviso en español, no el
     * «Page Expired» de Laravel.
     *
     * Bajo phpunit Laravel saltea la verificación de CSRF; se saca la app del entorno `testing` sólo para este request.
     *
     * @test
     */
    public function test_csrf_vencido_muestra_aviso()
    {
        $cliente = $this->registrar_cliente();
        $pedido = $this->pedido($cliente, $this->pkce()['challenge']);

        $this->app['env'] = 'production';

        $respuesta = $this->withSession(['_token' => 'token-que-la-sesion-ya-no-tiene'])->post('mcp/oauth/authorize', array_merge($pedido, [
            '_token'     => 'otro-token-vencido',
            'doc_number' => self::DOC_DUENO,
            'password'   => self::CLAVE,
            'decision'   => 'permitir',
        ]));

        $respuesta->assertStatus(419);
        $respuesta->assertSee('La página estuvo abierta mucho tiempo');
        $this->assertStringNotContainsString('Page Expired', $respuesta->getContent());
        $this->assertSame(0, $this->filas('mcp_oauth_codes', ['owner_id' => $this->dueno->id]));
    }
}
