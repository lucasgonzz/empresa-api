<?php

namespace Tests\Feature\Mcp;

use App\Http\Controllers\Helpers\asistente_ia\IaAppHelper;
use Illuminate\Support\Facades\DB;

/**
 * Misión mcp-chatgpt-oauth — ADMINISTRACIÓN DE LA CONEXIÓN CON CHATGPT (CA28 a CA31 del plan): el contrato JSON que
 * consume la tarjeta de ChatGPT del modal de configuración del asistente.
 *
 *   GET    api/mcp/conexion/chatgpt            → ficha {disponible, conectada, conectada_at, ultimo_uso_at, url, puede_importar_excel}
 *   PUT    api/mcp/conexion/chatgpt/permisos   → {puede_importar_excel: bool}; 409 si no hay conexión
 *   DELETE api/mcp/conexion/chatgpt            → desconecta (idempotente)
 *
 * 🔴 EL MODO DE FALLA QUE TAPA: «Desconectar» que deje tokens vivos (ChatGPT sigue leyendo datos del negocio); que corte a otra
 * persona del mismo dueño; que el permiso de Excel se pueda prender sin conexión (quedaría colgado para la próxima); que un
 * token de clave o el propio token OAuth administren la conexión; que un empleado raso la vea.
 *
 * Motivo esperado del rojo ANTES de la implementación: las tres rutas dan 404 y no hay cómo conectar (`register` da 404).
 *
 * VERDES HOY (invariante que se protege): `test_la_clave_de_claude_no_cambia`.
 *
 * 🔴 ACÁ SE ENTRA CON actingAs('web') para el sistema y con bearer para ChatGPT: entre uno y otro, `como_otro_cliente()`.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 *
 * @group mcp
 */
class Oauth_administracion_Test extends McpOauthTestCase
{
    /** Formato ISO 8601 con zona explícita (el que parsea la SPA con moment). */
    const ISO_8601_CON_ZONA = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/';

    /**
     * Entra al sistema como la persona (cookie del SPA), con el guard limpio.
     *
     * @param  \App\Models\User|null  $persona
     * @return void
     */
    protected function entrar_al_sistema($persona = null)
    {
        $this->como_otro_cliente();
        $this->actingAs(is_null($persona) ? $this->dueno : $persona, 'web');
    }

    /**
     * 🔴 CA28: sin conexión la ficha es exacta (`conectada:false`, fechas null, `url` = el recurso, permiso apagado); tras
     * un canje → `conectada:true` con `conectada_at` ISO y `ultimo_uso_at` null; tras un `tools/list` → `ultimo_uso_at`.
     *
     * @test
     */
    public function test_estado_sin_y_con_conexion()
    {
        $this->entrar_al_sistema();

        $this->getJson('api/mcp/conexion/chatgpt')
            ->assertStatus(200)
            ->assertExactJson([
                'disponible'           => true,
                'conectada'            => false,
                'conectada_at'         => null,
                'ultimo_uso_at'        => null,
                'url'                  => self::BASE_VPS . '/api/mcp',
                'puede_importar_excel' => false,
            ]);

        $oauth = $this->token_oauth();

        $this->entrar_al_sistema();

        $conectada = $this->getJson('api/mcp/conexion/chatgpt');

        $conectada->assertStatus(200);
        $conectada->assertJsonPath('disponible', true);
        $conectada->assertJsonPath('conectada', true);
        $conectada->assertJsonPath('puede_importar_excel', false);
        $conectada->assertJsonPath('url', self::BASE_VPS . '/api/mcp');
        $this->assertMatchesRegularExpression(self::ISO_8601_CON_ZONA, (string) $conectada->json('conectada_at'));
        $this->assertNull($conectada->json('ultimo_uso_at'), 'Todavía sin uso.');

        // Un uso del MCP deja la marca.
        $this->como_otro_cliente();
        $sesion = $this->inicializar($oauth['access']);

        $this->como_otro_cliente();
        $this->rpc('tools/list', [], 2, $oauth['access'], $sesion)->assertStatus(200);

        $this->entrar_al_sistema();

        $usada = $this->getJson('api/mcp/conexion/chatgpt');

        $usada->assertStatus(200);
        $this->assertMatchesRegularExpression(self::ISO_8601_CON_ZONA, (string) $usada->json('ultimo_uso_at'));
    }

    /**
     * 🔴 CA29: `PUT …/permisos` sin conexión → 409 con el mensaje; con conexión → 200 y la ficha con el valor nuevo (acepta
     * `"false"` como falso).
     *
     * @test
     */
    public function test_permisos_exige_conexion()
    {
        $this->entrar_al_sistema();

        $sin_conexion = $this->putJson('api/mcp/conexion/chatgpt/permisos', ['puede_importar_excel' => true]);

        $sin_conexion->assertStatus(409);
        $sin_conexion->assertJsonPath('message', 'ChatGPT no está conectado: conectalo primero.');
        $this->assertSame(0, $this->filas('mcp_oauth_conexiones', ['user_id' => $this->dueno->id, 'puede_importar_excel' => 1]), 'Nada queda colgado para la próxima.');

        $this->token_oauth();

        $this->entrar_al_sistema();

        $this->putJson('api/mcp/conexion/chatgpt/permisos', ['puede_importar_excel' => true])
            ->assertStatus(200)
            ->assertJsonPath('conectada', true)
            ->assertJsonPath('puede_importar_excel', true);

        $this->getJson('api/mcp/conexion/chatgpt')->assertJsonPath('puede_importar_excel', true);

        $this->putJson('api/mcp/conexion/chatgpt/permisos', ['puede_importar_excel' => 'false'])
            ->assertStatus(200)
            ->assertJsonPath('puede_importar_excel', false);
    }

    /**
     * 🔴 CA30: `DELETE` → 200 con `conectada:false` y el permiso apagado; TODOS los tokens de la persona quedan con `revoked_at`
     * (el access da 401, el refresh `invalid_grant`), un código emitido y no canjeado ya no canjea, y los tokens de OTRA persona
     * del mismo dueño siguen vivos. Es idempotente.
     *
     * @test
     */
    public function test_desconectar_revoca_solo_a_esa_persona()
    {
        $empleado = $this->empleado_con_documento(1);

        $del_empleado = $this->token_oauth($empleado);
        $del_dueno = $this->token_oauth();

        // Un código del dueño emitido y sin canjear.
        $pendiente = $this->nuevo_codigo();

        $this->entrar_al_sistema();

        $this->putJson('api/mcp/conexion/chatgpt/permisos', ['puede_importar_excel' => true])->assertStatus(200);

        $desconectada = $this->deleteJson('api/mcp/conexion/chatgpt');

        $desconectada->assertStatus(200);
        $desconectada->assertJsonPath('conectada', false);
        $desconectada->assertJsonPath('puede_importar_excel', false);
        $desconectada->assertJsonPath('conectada_at', null);

        $this->assertSame(0, $this->filas('mcp_oauth_tokens', ['user_id' => $this->dueno->id, 'revoked_at' => null]), 'Todos los tokens del dueño con revoked_at.');
        $this->assertGreaterThan(0, $this->filas('mcp_oauth_tokens', ['user_id' => $this->dueno->id]));

        $this->ping_con($del_dueno['access'])->assertStatus(401);

        $this->renovar($del_dueno['refresh'], $del_dueno['client_id'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->canjear($pendiente['code'], $pendiente['verifier'], $pendiente['client_id'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // El empleado (otra persona del mismo dueño) sigue conectado.
        $this->ping_con($del_empleado['access'])->assertStatus(200);
        $this->assertGreaterThan(0, $this->filas('mcp_oauth_tokens', ['user_id' => $empleado->id, 'revoked_at' => null]));

        // Idempotente: desconectar de nuevo da lo mismo.
        $this->entrar_al_sistema();

        $this->deleteJson('api/mcp/conexion/chatgpt')->assertStatus(200)->assertJsonPath('conectada', false);

        $this->getJson('api/mcp/conexion/chatgpt')->assertStatus(200)->assertJsonPath('conectada', false);
    }

    /**
     * 🔴 CA31: las tres rutas se administran SÓLO desde el sistema: con la clave PAT `mcp` → 403 `fuera_del_mcp`; con un token
     * `ia-app` → 200 (como `mcp/conexion`); un empleado sin `admin_access` con cookie → 403 (gate `solo_el_dueno_ia`).
     *
     * 🔴 La cláusula `ia-app` exige sumar las tres rutas a la lista de `IaAppHelper::ruta_permitida` (archivo que el plan no
     * lista en §3: ver «Pendientes» de la entrega de los tests).
     *
     * @test
     */
    public function test_administracion_solo_desde_el_sistema()
    {
        $this->token_oauth();

        // La clave de Claude no administra ChatGPT.
        foreach ([['GET', 'api/mcp/conexion/chatgpt', []], ['PUT', 'api/mcp/conexion/chatgpt/permisos', ['puede_importar_excel' => true]], ['DELETE', 'api/mcp/conexion/chatgpt', []]] as $ruta) {
            $this->como_otro_cliente();

            $this->json($ruta[0], $ruta[1], $ruta[2], $this->headers())
                ->assertStatus(403)->assertJsonPath('code', 'fuera_del_mcp');
        }

        // El token de la app del asistente sí (misma regla que `mcp/conexion`).
        $token_app = $this->dueno->createToken('ia-app:prueba', [IaAppHelper::HABILIDAD])->plainTextToken;

        $this->como_otro_cliente();

        $this->getJson('api/mcp/conexion/chatgpt', $this->headers($token_app))
            ->assertStatus(200)->assertJsonPath('conectada', true);

        // Un empleado sin admin_access, con la cookie del sistema, queda afuera.
        $raso = $this->empleado(0);

        $this->entrar_al_sistema($raso);

        $this->getJson('api/mcp/conexion/chatgpt')->assertStatus(403);
        $this->putJson('api/mcp/conexion/chatgpt/permisos', ['puede_importar_excel' => true])->assertStatus(403);
        $this->deleteJson('api/mcp/conexion/chatgpt')->assertStatus(403);
    }

    /**
     * 🔴 CA26 (cola): la clave de Claude no cambia: `GET api/mcp/conexion` devuelve las mismas claves de siempre (sin nada de
     * ChatGPT) y la clave PAT sigue hablando con `api/mcp`. Invariante: hoy ya pasa.
     *
     * @test
     */
    public function test_la_clave_de_claude_no_cambia()
    {
        $this->como_otro_cliente();
        $this->rpc('ping')->assertStatus(200);

        $this->entrar_al_sistema();

        $estado = $this->getJson('api/mcp/conexion');

        $estado->assertStatus(200);

        $claves = array_keys($estado->json());

        sort($claves);

        $this->assertSame(['activa', 'creada_at', 'nombre', 'puede_importar_excel', 'ultimo_uso_at', 'url'], $claves);
    }
}
