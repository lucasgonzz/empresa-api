<?php

namespace Tests\Feature\Mcp;

/**
 * Misión mcp-chatgpt-oauth — DESCUBRIMIENTO (CA1 a CA5 del plan): lo primero que hace ChatGPT con la dirección que le
 * pegó el comerciante es pedir el 401 de `api/mcp`, leer `resource_metadata` y bajar los metadatos del recurso
 * (RFC 9728) y del servidor de autorización (RFC 8414 / OIDC).
 *
 * 🔴 EL MODO DE FALLA QUE TAPA: un host equivocado en los metadatos (`http://localhost`, o sin el `/public` del hosting
 * compartido) que manda a ChatGPT a una URL que no existe; un 401 sin el header que lo guía; un PAT viejo de Claude al que
 * ahora se le ofrece un OAuth que va a rechazar; y el interruptor `mcp_oauth.enabled=false` que no apaga todo.
 *
 * Motivo esperado del rojo ANTES de la implementación: los `.well-known` dan 404 (no hay rutas), el 401 de `api/mcp` no trae
 * `WWW-Authenticate`, y el flujo de registro/token dan 404.
 *
 * VERDES HOY (invariantes que ya se cumplen y se protegen): `test_pat_inexistente_sigue_sin_header`.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 *
 * @group mcp
 */
class Oauth_descubrimiento_Test extends McpOauthTestCase
{
    /**
     * Asserts de los dos documentos de descubrimiento para una base.
     *
     * @param  string  $base  La base de la instalación (issuer).
     * @return void
     */
    protected function assert_metadatos($base)
    {
        foreach (['.well-known/oauth-protected-resource/api/mcp', '.well-known/oauth-protected-resource'] as $ruta) {
            $respuesta = $this->getJson($ruta);

            $respuesta->assertStatus(200);
            $respuesta->assertJsonPath('resource', $base . '/api/mcp');
            $respuesta->assertJsonPath('authorization_servers', [$base]);
            $respuesta->assertJsonPath('scopes_supported', ['mcp']);
            $respuesta->assertJsonPath('bearer_methods_supported', ['header']);

            $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'), $ruta);
            $this->assertStringNotContainsString('localhost', $respuesta->getContent(), $ruta);
            // JSON con barras sin escapar: la URL se lee tal cual.
            $this->assertStringNotContainsString('\\/', $respuesta->getContent(), $ruta);
        }

        foreach (['.well-known/oauth-authorization-server', '.well-known/openid-configuration'] as $ruta) {
            $respuesta = $this->getJson($ruta);

            $respuesta->assertStatus(200);
            $respuesta->assertJsonPath('issuer', $base);
            $respuesta->assertJsonPath('authorization_endpoint', $base . '/mcp/oauth/authorize');
            $respuesta->assertJsonPath('token_endpoint', $base . '/api/mcp/oauth/token');
            $respuesta->assertJsonPath('registration_endpoint', $base . '/api/mcp/oauth/register');
            $respuesta->assertJsonPath('response_types_supported', ['code']);
            $respuesta->assertJsonPath('grant_types_supported', ['authorization_code', 'refresh_token']);
            $respuesta->assertJsonPath('code_challenge_methods_supported', ['S256']);
            $respuesta->assertJsonPath('token_endpoint_auth_methods_supported', ['none']);
            $respuesta->assertJsonPath('scopes_supported', ['mcp']);
            $respuesta->assertJsonPath('authorization_response_iss_parameter_supported', true);

            $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'), $ruta);
            $this->assertStringNotContainsString('localhost', $respuesta->getContent(), $ruta);
            $this->assertStringNotContainsString('\\/', $respuesta->getContent(), $ruta);
        }
    }

    /**
     * 🔴 CA1: en un VPS (base sin `/public`) los cuatro documentos salen de la base del dueño, en las ubicaciones exactas
     * de las RFC.
     *
     * @test
     */
    public function test_metadatos_en_la_raiz_del_dominio_vps()
    {
        $this->assert_metadatos($this->base(true));
    }

    /**
     * 🔴 CA2: en hosting compartido (base con `/public`) los mismos cuatro documentos llevan `/public` en todo: nunca un host
     * sin `/public` ni `http://localhost`.
     *
     * @test
     */
    public function test_metadatos_con_public_en_hosting_compartido()
    {
        $this->assert_metadatos($this->base(false));
    }

    /**
     * 🔴 CA3: el 401 de `POST api/mcp` sin credencial anuncia dónde están los metadatos (header `WWW-Authenticate`), en las
     * dos formas de hosting; el cuerpo no cambia. (Un PAT inexistente se prueba aparte.)
     *
     * @test
     */
    public function test_401_sin_credencial_anuncia_resource_metadata()
    {
        foreach ([true, false] as $vps) {
            $base = $this->base($vps);

            $this->como_otro_cliente();

            $respuesta = $this->postJson('api/mcp', $this->mensaje('ping'));

            $respuesta->assertStatus(401);
            $respuesta->assertExactJson(['message' => 'Unauthenticated.']);

            $this->assertSame(
                'Bearer resource_metadata="' . $base . '/.well-known/oauth-protected-resource/api/mcp", scope="mcp"',
                $respuesta->headers->get('WWW-Authenticate'),
                'El 401 tiene que guiar al cliente al PRM (VPS=' . ($vps ? 'sí' : 'no') . ').'
            );
        }
    }

    /**
     * 🔴 CA3 (cola): un PAT inexistente (forma `id|texto`) conserva su 401 `token_no_valido` SIN `WWW-Authenticate`, para que
     * un Claude con clave vieja no intente un OAuth que se le va a rechazar. Invariante: hoy ya pasa.
     *
     * @test
     */
    public function test_pat_inexistente_sigue_sin_header()
    {
        $respuesta = $this->postJson('api/mcp', $this->mensaje('ping'), $this->headers('123456|x'));

        $respuesta->assertStatus(401);
        $respuesta->assertJsonPath('code', 'token_no_valido');
        $respuesta->assertHeaderMissing('WWW-Authenticate');
    }

    /**
     * 🔴 CA4: con `mcp_oauth.enabled=false` TODO el OAuth da 404 (descubrimiento, authorize, register, token y las tres de
     * administración), el 401 de `api/mcp` no trae header y un `cce_at_` que antes era válido da 401.
     *
     * @test
     */
    public function test_apagado_todo_da_404()
    {
        // Un access válido emitido con el OAuth prendido.
        $oauth = $this->token_oauth();

        $this->ping_con($oauth['access'])->assertStatus(200);

        config(['mcp_oauth.enabled' => false]);

        // El access de antes ya no sirve.
        $this->ping_con($oauth['access'])->assertStatus(401);

        // Y el 401 sin credencial no anuncia un OAuth que no existe.
        $this->como_otro_cliente();
        $sin_credencial = $this->postJson('api/mcp', $this->mensaje('ping'));
        $sin_credencial->assertStatus(401);
        $sin_credencial->assertHeaderMissing('WWW-Authenticate');

        foreach (self::WELL_KNOWN as $ruta) {
            $this->getJson($ruta)->assertStatus(404);
        }

        $this->get('mcp/oauth/authorize?' . http_build_query($this->pedido($oauth['client_id'], $this->pkce()['challenge'])))
            ->assertStatus(404);
        $this->postJson('api/mcp/oauth/register', ['redirect_uris' => [self::REDIRECT]])->assertStatus(404);
        $this->post('api/mcp/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $oauth['refresh'], 'client_id' => $oauth['client_id']])
            ->assertStatus(404);

        // Las tres de administración, con la cookie del dueño (lo último del test: el actingAs ensucia el guard).
        $this->como_otro_cliente();
        $this->actingAs($this->dueno, 'web');

        $this->getJson('api/mcp/conexion/chatgpt')->assertStatus(404);
        $this->putJson('api/mcp/conexion/chatgpt/permisos', ['puede_importar_excel' => true])->assertStatus(404);
        $this->deleteJson('api/mcp/conexion/chatgpt')->assertStatus(404);
    }

    /**
     * 🔴 CA5 (primera parte): la base es determinista y sale del dueño de ESTA instalación (`USER_ID`), no del primer
     * usuario ni del host del request. Con dos dueños en la base manda el de `USER_ID`; y la URL que muestra la tarjeta
     * (`url` de `GET api/mcp/conexion/chatgpt`) es exactamente el `resource` del PRM.
     *
     * @test
     */
    public function test_la_base_sale_del_owner_de_la_instalacion()
    {
        $otro = $this->otro_dueno_con_documento();

        \Illuminate\Support\Facades\DB::table('users')->where('id', $otro->id)->update(['api_url' => 'https://api-dos.comerciocity.com']);

        config(['app.USER_ID' => $otro->id]);

        $this->getJson('.well-known/oauth-protected-resource/api/mcp')
            ->assertStatus(200)
            ->assertJsonPath('resource', 'https://api-dos.comerciocity.com/api/mcp')
            ->assertJsonPath('authorization_servers', ['https://api-dos.comerciocity.com']);

        // Y con USER_ID = el primero, vuelve la base del primero.
        config(['app.USER_ID' => $this->dueno->id]);

        $prm = $this->getJson('.well-known/oauth-protected-resource/api/mcp');

        $prm->assertStatus(200);
        $prm->assertJsonPath('resource', self::BASE_VPS . '/api/mcp');

        // La tarjeta de la SPA muestra exactamente el recurso del PRM.
        $this->como_otro_cliente();
        $this->actingAs($this->dueno, 'web');

        $estado = $this->getJson('api/mcp/conexion/chatgpt');

        $estado->assertStatus(200);
        $this->assertSame($prm->json('resource'), $estado->json('url'));
    }

    /**
     * 🔴 CA5 (segunda parte): `MCP_OAUTH_BASE` (config `mcp_oauth.base`) es la escapatoria para un `api_url` mal cargado: si
     * está, manda sobre todo lo demás, en el PRM y en los metadatos del servidor.
     *
     * @test
     */
    public function test_la_variable_de_base_manda()
    {
        config(['mcp_oauth.base' => 'https://otra.test/public/']);

        $this->getJson('.well-known/oauth-protected-resource/api/mcp')
            ->assertStatus(200)
            ->assertJsonPath('resource', 'https://otra.test/public/api/mcp')
            ->assertJsonPath('authorization_servers', ['https://otra.test/public']);

        $this->getJson('.well-known/oauth-authorization-server')
            ->assertStatus(200)
            ->assertJsonPath('issuer', 'https://otra.test/public')
            ->assertJsonPath('token_endpoint', 'https://otra.test/public/api/mcp/oauth/token');
    }
}
