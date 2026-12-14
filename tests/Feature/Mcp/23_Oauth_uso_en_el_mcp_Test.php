<?php

namespace Tests\Feature\Mcp;

use App\Http\Controllers\Helpers\SistemaBloqueadoHelper;
use App\Models\AiConversation;
use App\Models\Article;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Misión mcp-chatgpt-oauth — USO DEL ACCESS TOKEN EN `api/mcp` (CA22 a CA24 y CA27 del plan).
 *
 * Con el access `cce_at_` de ChatGPT el servidor MCP funciona igual que con la clave de Claude: mismas herramientas, mismo
 * alcance por dueño, conversación de la persona. Lo que cambia es la frontera: audiencia, vencimiento, revocación, Origin
 * y la política que se revisa en CADA uso.
 *
 * 🔴 EL MODO DE FALLA QUE TAPA: un token vencido/revocado/de otra base que siga sirviendo; un Origin ajeno (DNS-rebinding);
 * un empleado al que le sacaron el rol y sigue entrando; un permiso de Excel de Claude que se herede en ChatGPT (o al revés);
 * y un token OAuth que, sin la persona resuelta, deje la conversación a nombre de nadie.
 *
 * Motivo esperado del rojo ANTES de la implementación: no hay cómo obtener un access (`POST api/mcp/oauth/register` da 404).
 *
 * 🔴 Entre requests con tokens distintos: `como_otro_cliente()` (los helpers `ping_con` ya lo hacen). Para la cookie del
 * dueño (permiso de Excel) se usa `actingAs()` y se limpia el guard antes del siguiente request con bearer.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 *
 * @group mcp
 */
class Oauth_uso_en_el_mcp_Test extends McpOauthTestCase
{
    /**
     * Nombres de las tools de un `tools/list` con ese access o clave.
     *
     * @param  string  $token
     * @param  string  $sesion
     * @return array<int, string>
     */
    protected function nombres_de_tools($token, $sesion)
    {
        $this->como_otro_cliente();

        $respuesta = $this->rpc('tools/list', [], 2, $token, $sesion);

        $respuesta->assertStatus(200);

        $nombres = array_column($respuesta->json('result.tools'), 'name');

        sort($nombres);

        return $nombres;
    }

    /**
     * 🔴 CA22: con el access de una persona (un empleado administrador) `initialize` da 200 con `Mcp-Session-Id`; `tools/list` es
     * el MISMO conjunto que ve la clave de Claude sin permiso (sin `importar_articulos_excel`); `tools/call` de una lectura da
     * 200 con `result`; la conversación creada es de la PERSONA (`auth_user_id`) y del dueño (`user_id`), con origen MCP.
     *
     * @test
     */
    public function test_initialize_tools_list_y_tools_call()
    {
        Article::create(['name' => 'Tornillo OAuth propio', 'user_id' => $this->dueno->id]);

        $empleado = $this->empleado_con_documento(1);

        $oauth = $this->token_oauth($empleado);

        $sesion = $this->inicializar($oauth['access']);

        $nombres_oauth = $this->nombres_de_tools($oauth['access'], $sesion);

        $this->assertNotContains('importar_articulos_excel', $nombres_oauth, 'Sin el permiso la tool de importar ni se ofrece.');
        $this->assertContains('consultar_stock_de_articulos', $nombres_oauth);

        // Las mismas que ve la clave de Claude del dueño sin permiso.
        $this->como_otro_cliente();
        $sesion_clave = $this->inicializar($this->token);

        $this->assertSame($this->nombres_de_tools($this->token, $sesion_clave), $nombres_oauth, 'ChatGPT ve las mismas herramientas que Claude.');

        $this->como_otro_cliente();

        $llamada = $this->tool('consultar_stock_de_articulos', ['busqueda' => 'Tornillo OAuth'], $sesion, 3, $oauth['access']);

        $llamada->assertStatus(200);

        $this->assertNotNull($llamada->json('result'), $llamada->getContent());
        $this->assertFalse((bool) $llamada->json('result.isError'));
        $this->assertStringContainsString('Tornillo OAuth propio', (string) $llamada->json('result.content.0.text'));

        $conversacion = $this->conversacion_de($sesion);

        $this->assertEquals($empleado->id, $conversacion->auth_user_id, 'La conversación es de la persona que autorizó.');
        $this->assertEquals($this->dueno->id, $conversacion->user_id, 'Y del dueño del negocio.');
        $this->assertSame(AiConversation::ORIGEN_MCP, $conversacion->origen);
    }

    /**
     * 🔴 CA23: Origin ajeno → 403 `origen_no_permitido`, Origin de chatgpt.com → 200; luego token vencido (+3601 s), token con
     * `resource` de otra base y token revocado → 401 `token_no_valido` con `WWW-Authenticate` que incluye
     * `error="invalid_token"`.
     *
     * @test
     */
    public function test_vencido_revocado_otra_audiencia_y_origen()
    {
        // Origin.
        $oauth = $this->token_oauth();

        $ajeno = $this->ping_con($oauth['access'], ['Origin' => 'https://evil.test']);

        $ajeno->assertStatus(403);
        $ajeno->assertJsonPath('code', 'origen_no_permitido');

        $this->ping_con($oauth['access'], ['Origin' => 'https://chatgpt.com'])->assertStatus(200);
        $this->ping_con($oauth['access'])->assertStatus(200);

        // Vencido: el access dura una hora.
        Carbon::setTestNow(Carbon::now()->addSeconds(3601));

        $vencido = $this->ping_con($oauth['access']);

        $vencido->assertStatus(401);
        $vencido->assertJsonPath('code', 'token_no_valido');
        $this->assertStringContainsString('error="invalid_token"', (string) $vencido->headers->get('WWW-Authenticate'));
        $this->assertStringContainsString('resource_metadata="' . self::BASE_VPS . '/.well-known/oauth-protected-resource/api/mcp"', (string) $vencido->headers->get('WWW-Authenticate'));

        Carbon::setTestNow(null);

        // Otra audiencia: el token se emitió para la base anterior.
        config(['mcp_oauth.base' => 'https://otra.test/public']);

        $otra = $this->ping_con($oauth['access']);

        $otra->assertStatus(401);
        $otra->assertJsonPath('code', 'token_no_valido');
        $this->assertStringContainsString('error="invalid_token"', (string) $otra->headers->get('WWW-Authenticate'));

        config(['mcp_oauth.base' => '']);

        $this->ping_con($oauth['access'])->assertStatus(200);

        // Revocado.
        DB::table('mcp_oauth_tokens')->where('user_id', $this->dueno->id)->update(['revoked_at' => Carbon::now()]);

        $revocado = $this->ping_con($oauth['access']);

        $revocado->assertStatus(401);
        $revocado->assertJsonPath('code', 'token_no_valido');
        $this->assertStringContainsString('error="invalid_token"', (string) $revocado->headers->get('WWW-Authenticate'));
    }

    /**
     * 🔴 CA24: la política se revisa en cada uso. A un empleado al que le sacan `admin_access` → 401 (lo rechaza el propio
     * `autenticar()`); con el sistema bloqueado → 403 `sistema_bloqueado` (middleware existente); sin la extensión → 403 (gate
     * de extensión).
     *
     * @test
     */
    public function test_la_politica_se_revisa_en_cada_uso()
    {
        // Empleado administrador al que después le sacan el rol.
        $empleado = $this->empleado_con_documento(1);

        $de_empleado = $this->token_oauth($empleado);

        $this->ping_con($de_empleado['access'])->assertStatus(200);

        DB::table('users')->where('id', $empleado->id)->update(['admin_access' => 0]);

        $this->ping_con($de_empleado['access'])->assertStatus(401);

        // Dueño: sistema bloqueado.
        $de_dueno = $this->token_oauth();

        $this->ping_con($de_dueno['access'])->assertStatus(200);

        DB::table('users')->where('id', $this->dueno->id)->update(['sistema_bloqueado' => 1]);
        SistemaBloqueadoHelper::olvidar_cache($this->dueno->id);

        $bloqueado = $this->ping_con($de_dueno['access']);

        $bloqueado->assertStatus(403);
        $bloqueado->assertJsonPath('error', 'sistema_bloqueado');

        DB::table('users')->where('id', $this->dueno->id)->update(['sistema_bloqueado' => 0]);
        SistemaBloqueadoHelper::olvidar_cache($this->dueno->id);

        $this->ping_con($de_dueno['access'])->assertStatus(200);

        // Dueño sin la extensión del asistente.
        $this->dueno->extencions()->detach();

        $this->ping_con($de_dueno['access'])->assertStatus(403);
    }

    /**
     * 🔴 CA27: el permiso «Puede importar Excel» de ChatGPT vive en SU conexión y no se mezcla con el de Claude. Prendido por
     * `PUT api/mcp/conexion/chatgpt/permisos` (cookie del dueño), `tools/list` con el access incluye
     * `importar_articulos_excel`; apagado, no la incluye y llamarla da -32602 con «Conexiones → ChatGPT». El permiso de la
     * clave de Claude no cambia.
     *
     * @test
     */
    public function test_permiso_de_excel_por_conexion()
    {
        $oauth = $this->token_oauth();

        $sesion = $this->inicializar($oauth['access']);

        $this->assertNotContains('importar_articulos_excel', $this->nombres_de_tools($oauth['access'], $sesion));

        // Apagado: llamarla igual da el error que nombra dónde se prende.
        $this->como_otro_cliente();

        $rechazada = $this->tool('importar_articulos_excel', ['archivo_base64' => base64_encode('x'), 'proveedor' => 'Bulonera'], $sesion, 4, $oauth['access']);

        $this->assertSame(-32602, $rechazada->json('error.code'), $rechazada->getContent());
        $this->assertStringContainsString('Conexiones → ChatGPT', (string) $rechazada->json('error.message'));

        // El dueño lo prende desde el sistema (cookie).
        $this->como_otro_cliente();
        $this->actingAs($this->dueno, 'web');

        $this->putJson('api/mcp/conexion/chatgpt/permisos', ['puede_importar_excel' => true])
            ->assertStatus(200)
            ->assertJsonPath('puede_importar_excel', true);

        $this->assertContains('importar_articulos_excel', $this->nombres_de_tools($oauth['access'], $sesion), 'Con el permiso prendido la tool aparece.');

        // El permiso de la clave de Claude NO cambió: sigue sin la tool.
        $sesion_clave = $this->inicializar($this->token);

        $this->assertNotContains('importar_articulos_excel', $this->nombres_de_tools($this->token, $sesion_clave), 'Prender ChatGPT no prende a Claude.');

        // Y se apaga de nuevo.
        $this->como_otro_cliente();
        $this->actingAs($this->dueno, 'web');

        $this->putJson('api/mcp/conexion/chatgpt/permisos', ['puede_importar_excel' => false])
            ->assertStatus(200)
            ->assertJsonPath('puede_importar_excel', false);

        $this->assertNotContains('importar_articulos_excel', $this->nombres_de_tools($oauth['access'], $sesion));
    }
}
