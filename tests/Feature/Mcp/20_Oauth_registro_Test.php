<?php

namespace Tests\Feature\Mcp;

/**
 * Misión mcp-chatgpt-oauth — REGISTRO DINÁMICO DE CLIENTES (CA6 y CA7 del plan, RFC 7591).
 *
 * ChatGPT se registra solo en `POST api/mcp/oauth/register`. Sólo se aceptan las dos redirecciones reales de ChatGPT
 * (host `chatgpt.com`, https, sin puerto raro, sin query ni fragmento, path de la allowlist) y un cliente público
 * (`token_endpoint_auth_method: none`). Todo lo demás se rechaza SIN guardar nada.
 *
 * 🔴 EL MODO DE FALLA QUE TAPA: un cliente que registre una redirección propia (robo del código de autorización), uno que
 * pida un secreto o `client_credentials` (el servidor no los soporta) y un rechazo que igual deje basura en la tabla.
 *
 * Motivo esperado del rojo ANTES de la implementación: `POST api/mcp/oauth/register` da 404 (la ruta no existe).
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 *
 * @group mcp
 */
class Oauth_registro_Test extends McpOauthTestCase
{
    /**
     * 🔴 CA6: el DCR válido da 201 con un `client_id` `cce_c_` + 32 hex, cliente público; vale para las dos redirecciones
     * de ChatGPT, y las filas quedan en la tabla.
     *
     * @test
     */
    public function test_registra_los_dos_redirects_de_chatgpt()
    {
        foreach ([self::REDIRECT, 'https://chatgpt.com/connector/oauth/abc_DEF-1'] as $redirect) {
            $respuesta = $this->postJson('api/mcp/oauth/register', [
                'client_name'   => 'ChatGPT',
                'redirect_uris' => [$redirect],
            ]);

            $respuesta->assertStatus(201);

            $this->assertMatchesRegularExpression('/^cce_c_[0-9a-f]{32}$/', (string) $respuesta->json('client_id'), $respuesta->getContent());
            $respuesta->assertJsonPath('token_endpoint_auth_method', 'none');
            $respuesta->assertJsonPath('redirect_uris', [$redirect]);
            $respuesta->assertJsonPath('client_name', 'ChatGPT');
            $this->assertNotNull($respuesta->json('client_id_issued_at'));
            $this->assertContains('authorization_code', $respuesta->json('grant_types'));
            $this->assertSame(['code'], $respuesta->json('response_types'));

            // Nunca un secreto: es un cliente público.
            $this->assertArrayNotHasKey('client_secret', $respuesta->json());

            $this->assertSame(1, $this->filas('mcp_oauth_clients', ['client_id' => $respuesta->json('client_id')]));
        }
    }

    /**
     * Los pedidos de registro inválidos: [cuerpo, error esperado].
     *
     * @return array<string, array>
     */
    public static function registros_invalidos()
    {
        $ok = 'https://chatgpt.com/connector_platform_oauth_redirect';

        return [
            'http en vez de https'      => [['redirect_uris' => ['http://chatgpt.com/connector_platform_oauth_redirect']], 'invalid_redirect_uri'],
            'puerto 8443'               => [['redirect_uris' => ['https://chatgpt.com:8443/connector_platform_oauth_redirect']], 'invalid_redirect_uri'],
            'otro host'                 => [['redirect_uris' => ['https://evil.com/connector_platform_oauth_redirect']], 'invalid_redirect_uri'],
            'path fuera de la lista'    => [['redirect_uris' => ['https://chatgpt.com/otro']], 'invalid_redirect_uri'],
            'con query'                 => [['redirect_uris' => [$ok . '?x=1']], 'invalid_redirect_uri'],
            'con fragmento'             => [['redirect_uris' => [$ok . '#a']], 'invalid_redirect_uri'],
            'localhost'                 => [['redirect_uris' => ['http://localhost:3000/callback']], 'invalid_redirect_uri'],
            'cero redirecciones'        => [['redirect_uris' => []], 'invalid_redirect_uri'],
            'seis redirecciones'        => [['redirect_uris' => [$ok, 'https://chatgpt.com/connector/oauth/a1', 'https://chatgpt.com/connector/oauth/a2', 'https://chatgpt.com/connector/oauth/a3', 'https://chatgpt.com/connector/oauth/a4', 'https://chatgpt.com/connector/oauth/a5']], 'invalid_redirect_uri'],
            'cliente con secreto'       => [['redirect_uris' => [$ok], 'token_endpoint_auth_method' => 'client_secret_basic'], 'invalid_client_metadata'],
            'client_credentials'        => [['redirect_uris' => [$ok], 'grant_types' => ['client_credentials']], 'invalid_client_metadata'],
        ];
    }

    /**
     * 🔴 CA7: cada pedido inválido da 400 con su código de error y NO deja nada en `mcp_oauth_clients`.
     *
     * @dataProvider registros_invalidos
     * @param  array  $cuerpo
     * @param  string  $error
     * @test
     */
    public function test_rechaza_redirects_y_metodos_invalidos(array $cuerpo, $error)
    {
        $antes = $this->filas('mcp_oauth_clients');

        $respuesta = $this->postJson('api/mcp/oauth/register', array_merge(['client_name' => 'ChatGPT'], $cuerpo));

        $respuesta->assertStatus(400);
        $respuesta->assertJsonPath('error', $error);
        $this->assertNotEmpty($respuesta->json('error_description'));

        $this->assertSame($antes, $this->filas('mcp_oauth_clients'), 'Un registro rechazado no deja filas.');
    }
}
