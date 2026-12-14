<?php

namespace Tests\Feature\Mcp;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Misión mcp-chatgpt-oauth — ENDPOINT DE TOKEN (CA17 a CA21 del plan): canje del código con PKCE, refresh con rotación,
 * detección de reuso y política re-evaluada al renovar.
 *
 * 🔴 EL MODO DE FALLA QUE TAPA: tokens guardados en claro (un volcado de la base alcanzaría para entrar al MCP); un código que
 * se pueda canjear dos veces; un refresh robado que se use después del legítimo sin que se corte la familia; un refresh que
 * siga renovando cuando a la persona ya le sacaron el acceso; un PKCE que se pueda saltear.
 *
 * Motivo esperado del rojo ANTES de la implementación: `POST api/mcp/oauth/register` y `POST api/mcp/oauth/token` dan 404.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 *
 * @group mcp
 */
class Oauth_token_Test extends McpOauthTestCase
{
    /**
     * 🔴 CA17: el canje con PKCE correcto devuelve el par `cce_at_` / `cce_rt_` con `Cache-Control: no-store`; en la base sólo
     * hay hashes (ninguna columna lleva el texto de los tokens ni del código) y la conexión de la persona queda creada con
     * el permiso de Excel apagado.
     *
     * @test
     */
    public function test_canje_con_pkce_guarda_solo_hashes()
    {
        $codigo = $this->nuevo_codigo();

        $respuesta = $this->canjear($codigo['code'], $codigo['verifier'], $codigo['client_id']);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('token_type', 'Bearer');
        $respuesta->assertJsonPath('expires_in', 3600);
        $respuesta->assertJsonPath('scope', 'mcp');

        $access = (string) $respuesta->json('access_token');
        $refresh = (string) $respuesta->json('refresh_token');

        $this->assertMatchesRegularExpression('/^cce_at_[A-Za-z0-9_-]{43}$/', $access);
        $this->assertMatchesRegularExpression('/^cce_rt_[A-Za-z0-9_-]{43}$/', $refresh);
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));

        $fila = $this->traer('mcp_oauth_tokens', ['access_hash' => hash('sha256', $access)]);

        $this->assertCount(1, $fila, 'access_hash = sha256(access).');
        $this->assertSame(hash('sha256', $refresh), $fila[0]->refresh_hash);
        $this->assertEquals($this->dueno->id, $fila[0]->user_id);
        $this->assertEquals($this->dueno->id, $fila[0]->owner_id);
        $this->assertNull($fila[0]->revoked_at);

        // Ni los tokens ni el código aparecen en claro en ninguna columna de ninguna de las dos tablas.
        $volcado = json_encode($this->traer('mcp_oauth_tokens', ['user_id' => $this->dueno->id]))
            . json_encode($this->traer('mcp_oauth_codes', ['user_id' => $this->dueno->id]));

        $this->assertStringNotContainsString($access, $volcado);
        $this->assertStringNotContainsString($refresh, $volcado);
        $this->assertStringNotContainsString($codigo['code'], $volcado);

        $conexion = $this->traer('mcp_oauth_conexiones', ['user_id' => $this->dueno->id]);

        $this->assertCount(1, $conexion);
        $this->assertNotNull($conexion[0]->conectada_at);
        $this->assertEquals(0, $conexion[0]->puede_importar_excel, 'El permiso de Excel nace apagado.');
    }

    /**
     * 🔴 CA18: verifier incorrecto, redirect_uri distinto, resource distinto, código vencido (más de 5 minutos) y grant no
     * soportado se rechazan con el error OAuth que corresponde y sin emitir tokens.
     *
     * @test
     */
    public function test_verifier_redirect_resource_vencido_y_grant()
    {
        // Verifier incorrecto.
        $a = $this->nuevo_codigo();
        $this->canjear($a['code'], $this->pkce()['verifier'], $a['client_id'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // redirect_uri distinto del que se usó al pedir el código.
        $b = $this->nuevo_codigo();
        $this->canjear($b['code'], $b['verifier'], $b['client_id'], ['redirect_uri' => 'https://chatgpt.com/connector/oauth/otro'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // resource distinto del del código.
        $c = $this->nuevo_codigo();
        $this->canjear($c['code'], $c['verifier'], $c['client_id'], ['resource' => 'https://otra.test/api/mcp'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_target');

        // Código vencido: 5 minutos de vida, se prueba a los 301 segundos.
        $d = $this->nuevo_codigo();
        Carbon::setTestNow(Carbon::now()->addSeconds(301));
        $this->canjear($d['code'], $d['verifier'], $d['client_id'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        Carbon::setTestNow(null);

        // Un grant que el servidor no soporta.
        $this->pedir_token(['grant_type' => 'password', 'username' => self::DOC_DUENO, 'password' => self::CLAVE, 'client_id' => $a['client_id']])
            ->assertStatus(400)->assertJsonPath('error', 'unsupported_grant_type');

        $this->assertSame(0, $this->filas('mcp_oauth_tokens', ['user_id' => $this->dueno->id]), 'Ningún rechazo emitió tokens.');

        // Y cada rechazo trae la descripción y no se cachea.
        $e = $this->nuevo_codigo();
        $rechazo = $this->canjear($e['code'], $this->pkce()['verifier'], $e['client_id']);
        $this->assertNotEmpty($rechazo->json('error_description'));
        $this->assertStringContainsString('no-store', (string) $rechazo->headers->get('Cache-Control'));
    }

    /**
     * 🔴 CA19: canjear el MISMO código dos veces → el segundo da `invalid_grant` y revoca lo que se emitió con el primero: el
     * access del primer canje pasa a 401 en `api/mcp`.
     *
     * @test
     */
    public function test_reuso_de_codigo_revoca_la_familia()
    {
        $codigo = $this->nuevo_codigo();

        $primero = $this->canjear($codigo['code'], $codigo['verifier'], $codigo['client_id']);

        $primero->assertStatus(200);

        $access = (string) $primero->json('access_token');

        $this->ping_con($access)->assertStatus(200);

        $segundo = $this->canjear($codigo['code'], $codigo['verifier'], $codigo['client_id']);

        $segundo->assertStatus(400);
        $segundo->assertJsonPath('error', 'invalid_grant');

        $this->ping_con($access)->assertStatus(401);

        $this->assertSame(0, $this->filas('mcp_oauth_tokens', ['user_id' => $this->dueno->id, 'revoked_at' => null]), 'Toda la familia quedó revocada.');
    }

    /**
     * 🔴 CA20: el refresh devuelve un par NUEVO; el access viejo sigue hasta vencer pero el refresh viejo ya no sirve; reusar
     * el refresh viejo → `invalid_grant` y TODA la familia (incluido el par nuevo) queda revocada → 401 en `api/mcp`.
     *
     * @test
     */
    public function test_refresh_rota_y_el_reuso_revoca_la_familia()
    {
        $oauth = $this->token_oauth();

        $rotado = $this->renovar($oauth['refresh'], $oauth['client_id']);

        $rotado->assertStatus(200);
        $rotado->assertJsonPath('token_type', 'Bearer');
        $rotado->assertJsonPath('expires_in', 3600);
        $rotado->assertJsonPath('scope', 'mcp');

        $access_nuevo = (string) $rotado->json('access_token');
        $refresh_nuevo = (string) $rotado->json('refresh_token');

        $this->assertMatchesRegularExpression('/^cce_at_/', $access_nuevo);
        $this->assertMatchesRegularExpression('/^cce_rt_/', $refresh_nuevo);
        $this->assertNotSame($oauth['access'], $access_nuevo);
        $this->assertNotSame($oauth['refresh'], $refresh_nuevo);

        // El par nuevo hereda la familia del viejo.
        $this->assertSame(
            DB::table('mcp_oauth_tokens')->where('access_hash', hash('sha256', $oauth['access']))->value('family'),
            DB::table('mcp_oauth_tokens')->where('access_hash', hash('sha256', $access_nuevo))->value('family')
        );

        // El access viejo sigue hasta vencer; el nuevo anda.
        $this->ping_con($oauth['access'])->assertStatus(200);
        $this->ping_con($access_nuevo)->assertStatus(200);

        // Reusar el refresh ya rotado: se corta toda la familia.
        $this->renovar($oauth['refresh'], $oauth['client_id'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->ping_con($access_nuevo)->assertStatus(401);
        $this->ping_con($oauth['access'])->assertStatus(401);

        $this->renovar($refresh_nuevo, $oauth['client_id'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame(0, $this->filas('mcp_oauth_tokens', ['user_id' => $this->dueno->id, 'revoked_at' => null]));
    }

    /**
     * 🔴 CA21: el refresh re-chequea la política: si a la persona que conectó le sacaron el rol de administrador, o al dueño se
     * le sacó la extensión, → `invalid_grant` y NO se emite un par nuevo.
     *
     * @test
     */
    public function test_refresh_rechazado_si_la_politica_cae()
    {
        // Empleado administrador que conectó, y después deja de serlo.
        $empleado = $this->empleado_con_documento(1);

        $de_empleado = $this->token_oauth($empleado);

        $filas_antes = $this->filas('mcp_oauth_tokens', ['user_id' => $empleado->id]);

        DB::table('users')->where('id', $empleado->id)->update(['admin_access' => 0]);

        $this->renovar($de_empleado['refresh'], $de_empleado['client_id'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame($filas_antes, $this->filas('mcp_oauth_tokens', ['user_id' => $empleado->id]), 'Sin par nuevo.');

        // Dueño que conectó, y después se le saca la extensión del asistente.
        $de_dueno = $this->token_oauth();

        $filas_antes = $this->filas('mcp_oauth_tokens', ['user_id' => $this->dueno->id]);

        $this->dueno->extencions()->detach();

        $this->renovar($de_dueno['refresh'], $de_dueno['client_id'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame($filas_antes, $this->filas('mcp_oauth_tokens', ['user_id' => $this->dueno->id]), 'Sin par nuevo.');
    }
}
