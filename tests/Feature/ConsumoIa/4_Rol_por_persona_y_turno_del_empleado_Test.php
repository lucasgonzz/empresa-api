<?php

namespace Tests\Feature\ConsumoIa;

use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiConversation;
use App\Models\AiTokenUsage;
use Carbon\Carbon;
use Tests\Feature\AsistenteWhatsapp\TareasDelAsistenteConModeloTestCase;

/**
 * Misión asistente-empleados (3/12/2026), segunda enmienda — CA17 y CA18: los tokens que gasta un
 * empleado con el asistente quedan a SU nombre, y `consumo-ia` informa el rol de cada persona.
 *
 * El pedido de Lucas: "que vaya quedando registro de los tokens que consuman los empleados… poder ver
 * cuántos tokens gastó cada negocio y cuánto gastó cada usuario de ese negocio". Casi todo ya existe
 * (empresa registra `auth_user_id` y `consumo-ia` ya manda `personas` y `personas_modelos`); lo que se
 * fija acá es:
 *
 *  - CA17: el turno de un empleado por WhatsApp graba `ai_token_usages` con `user_id` = dueño y
 *    `auth_user_id` = el empleado (y el del dueño sigue a su nombre). No se asume: se mide.
 *  - CA18: cada fila de `personas[]` y `personas_modelos[]` suma `rol` (`dueno` | `empleado` | null),
 *    y todo lo que ya existía queda igual.
 *
 * 🔴 Ningún test sale a la red: el modelo está doblado con Http::fake (base del archivo).
 *
 * ESTADO ESPERADO ANTES DE IMPLEMENTAR: en rojo los de CA17 del empleado (404 de la ruta nueva) y los de
 * CA18 (falta `rol`); en verde `test_el_turno_del_dueno_sigue_a_su_nombre` (comportamiento preexistente).
 *
 * IMPORTANTE: código compatible con PHP 7.4 (el de empresa-api).
 *
 * @group consumo-ia
 * @group asistente-empleados
 */
class Rol_por_persona_y_turno_del_empleado_Test extends TareasDelAsistenteConModeloTestCase
{
    /** Ruta del consumo que el admin espeja. */
    const RUTA_CONSUMO = 'api/admin-sync/consumo-ia';

    /** Ruta nueva del turno del empleado. */
    const RUTA_EMPLEADO = 'api/admin-sync/asistente/empleados/mensajes';

    /** Las claves de `dias[]`, tal como están hoy. */
    const CLAVES_DE_DIAS = [
        'fecha', 'proceso', 'proveedor', 'modelo', 'llamadas',
        'input_tokens', 'output_tokens',
        'cache_creation_input_tokens', 'cache_read_input_tokens',
    ];

    /** Las claves de `personas[]` que ya existían (el `rol` se SUMA, no reemplaza ninguna). */
    const CLAVES_DE_PERSONAS = [
        'fecha', 'auth_user_id', 'nombre', 'llamadas',
        'input_tokens', 'output_tokens',
        'cache_creation_input_tokens', 'cache_read_input_tokens',
    ];

    /** Las claves de `personas_modelos[]` que ya existían. */
    const CLAVES_DE_PERSONAS_MODELOS = [
        'fecha', 'auth_user_id', 'nombre', 'proveedor', 'modelo', 'llamadas',
        'input_tokens', 'output_tokens',
        'cache_creation_input_tokens', 'cache_read_input_tokens',
    ];

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // CA17 — el turno del empleado se registra a su nombre
    // ---------------------------------------------------------------------

    /**
     * Corre un turno completo (POST real + job real + modelo doblado) y devuelve las filas de consumo
     * de la conversación.
     *
     * @param  string  $ruta  Ruta del POST.
     * @param  array  $cuerpo  Campos propios del request.
     * @return array{0: \Illuminate\Testing\TestResponse, 1: \Illuminate\Database\Eloquent\Collection}
     */
    protected function turno_y_consumo($ruta, array $cuerpo)
    {
        $this->modelo_contesta('Dale, te cuento.');

        $respuesta = $this->postJson($ruta, array_merge([
            'texto'               => 'Hola, ¿cómo vengo hoy?',
            'tipo'                => 'texto',
            'whatsapp_message_id' => 'wamid.CONSUMO' . uniqid(),
        ], $cuerpo), $this->headers())->assertStatus(202);

        (new ResponderMensajeChatIaJob((int) $respuesta->json('ai_message_id')))->handle();

        $filas = AiTokenUsage::where('ai_conversation_id', (int) $respuesta->json('ai_conversation_id'))
            ->orderBy('id')
            ->get();

        return [$respuesta, $filas];
    }

    /**
     * CA17 — el turno del empleado graba sus filas de consumo con `user_id` = el dueño (el negocio
     * paga) y `auth_user_id` = el empleado (quien gastó). Es lo que el admin después muestra en
     * "Por persona".
     *
     * @test
     */
    public function test_el_turno_del_empleado_graba_su_auth_user_id()
    {
        list($respuesta, $filas) = $this->turno_y_consumo(self::RUTA_EMPLEADO, ['empresa_user_id' => $this->empleado->id]);

        $this->assertGreaterThanOrEqual(1, count($filas), 'El turno dejó al menos la fila del chat.');

        $procesos = [];

        foreach ($filas as $fila) {
            $procesos[] = $fila->proceso;

            $this->assertSame((int) $this->comercio->id, (int) $fila->user_id, 'El negocio que paga es el del dueño (proceso ' . $fila->proceso . ').');
            $this->assertSame((int) $this->empleado->id, (int) $fila->auth_user_id, 'Quien gastó es el empleado (proceso ' . $fila->proceso . ').');
        }

        $this->assertContains('chat_mensaje', $procesos, 'La respuesta del turno es el proceso `chat_mensaje`.');

        // Y la conversación del turno es la del empleado (sin eso, lo anterior sería de casualidad).
        $conversacion = AiConversation::find($respuesta->json('ai_conversation_id'));

        $this->assertSame((int) $this->empleado->id, (int) $conversacion->auth_user_id);
    }

    /**
     * CA17 — el mismo turno por la ruta del dueño sigue grabando `auth_user_id` = el dueño.
     *
     * COMPORTAMIENTO PREEXISTENTE: en verde antes de implementar.
     *
     * @test
     */
    public function test_el_turno_del_dueno_sigue_a_su_nombre()
    {
        list($respuesta, $filas) = $this->turno_y_consumo('api/admin-sync/asistente/mensajes', []);

        $this->assertGreaterThanOrEqual(1, count($filas));

        foreach ($filas as $fila) {
            $this->assertSame((int) $this->comercio->id, (int) $fila->user_id);
            $this->assertSame((int) $this->comercio->id, (int) $fila->auth_user_id, 'El dueño gasta a su nombre (proceso ' . $fila->proceso . ').');
        }
    }

    // ---------------------------------------------------------------------
    // CA18 — consumo-ia informa el rol
    // ---------------------------------------------------------------------

    /**
     * Graba una fila de consumo de hoy.
     *
     * @param  array  $datos
     * @return \App\Models\AiTokenUsage
     */
    protected function consumo(array $datos)
    {
        $momento = Carbon::parse('2026-12-03 10:00:00');

        return AiTokenUsage::create(array_merge([
            'user_id'                     => $this->comercio->id,
            'auth_user_id'                => null,
            'proceso'                     => 'chat_mensaje',
            'proveedor'                   => 'anthropic',
            'modelo'                      => 'claude-modelo-a',
            'input_tokens'                => 0,
            'output_tokens'               => 0,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => $momento,
            'updated_at'                  => $momento,
        ], $datos));
    }

    /**
     * El consumo de hoy de tres personas: el dueño (100 + 50), el empleado (30 + 10) y la fila sin
     * persona (5 de entrada).
     *
     * @return void
     */
    protected function sembrar_tres_personas()
    {
        $this->consumo(['auth_user_id' => $this->comercio->id, 'input_tokens' => 100, 'output_tokens' => 50]);
        $this->consumo(['auth_user_id' => $this->empleado->id, 'input_tokens' => 30, 'output_tokens' => 10]);
        $this->consumo(['proceso' => 'embeddings_busqueda', 'proveedor' => 'openai', 'modelo' => 'text-embedding-3-small', 'input_tokens' => 5]);
    }

    /**
     * Busca la fila de una persona en `personas[]` o `personas_modelos[]`.
     *
     * @param  array  $filas
     * @param  int|null  $auth_user_id
     * @return array|null
     */
    protected function fila_de($filas, $auth_user_id)
    {
        foreach ($filas as $fila) {
            if ((is_null($auth_user_id) && is_null($fila['auth_user_id'])) || (!is_null($auth_user_id) && (int) $fila['auth_user_id'] === (int) $auth_user_id)) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * CA18 — cada fila de `personas[]` y de `personas_modelos[]` trae `rol`: `dueno` si la persona es
     * el dueño del payload, `empleado` si es otra persona, y null para el consumo sin persona (los
     * procesos automáticos).
     *
     * @test
     */
    public function test_consumo_ia_informa_el_rol_de_cada_persona()
    {
        $this->sembrar_tres_personas();

        $json = $this->getJson(self::RUTA_CONSUMO . '?desde=2026-12-03&hasta=2026-12-03', $this->headers())
            ->assertStatus(200)
            ->json();

        foreach (['personas', 'personas_modelos'] as $bloque) {
            $this->assertCount(3, $json[$bloque], $bloque . ': una fila por persona.');

            $dueno = $this->fila_de($json[$bloque], $this->comercio->id);
            $empleado = $this->fila_de($json[$bloque], $this->empleado->id);
            $automatico = $this->fila_de($json[$bloque], null);

            $this->assertNotNull($dueno, $bloque . ': falta la fila del dueño.');
            $this->assertNotNull($empleado, $bloque . ': falta la fila del empleado.');
            $this->assertNotNull($automatico, $bloque . ': falta la fila sin persona.');

            $this->assertArrayHasKey('rol', $dueno, $bloque . ': el dueño trae `rol`.');
            $this->assertArrayHasKey('rol', $empleado, $bloque . ': el empleado trae `rol`.');
            $this->assertArrayHasKey('rol', $automatico, $bloque . ': el automático trae `rol` (null).');

            $this->assertSame('dueno', $dueno['rol'], $bloque . ': el dueño.');
            $this->assertSame('empleado', $empleado['rol'], $bloque . ': el empleado.');
            $this->assertNull($automatico['rol'], $bloque . ': sin persona, el rol es null.');
        }
    }

    /**
     * CA18 — el shape que ya existía no cambia: `dias`, `personas`, `personas_modelos` y
     * `configuracion` siguen ahí, cada fila conserva TODAS sus claves de antes (en el mismo orden;
     * `rol` se suma, no reemplaza) y los contadores valen lo mismo (el empleado: 30 de entrada).
     *
     * Un admin viejo lee estas claves por su nombre: si alguna cambiara, perdería consumo en silencio.
     *
     * @test
     */
    public function test_el_shape_existente_no_cambia()
    {
        $this->sembrar_tres_personas();

        $json = $this->getJson(self::RUTA_CONSUMO . '?desde=2026-12-03&hasta=2026-12-03', $this->headers())
            ->assertStatus(200)
            ->json();

        // Las claves de primer nivel de siempre siguen.
        foreach (['dias', 'personas', 'personas_modelos', 'configuracion'] as $clave) {
            $this->assertArrayHasKey($clave, $json, 'La clave `' . $clave . '` sigue en la respuesta.');
        }

        // `dias[]` no tiene rol: queda EXACTAMENTE igual.
        $this->assertSame(self::CLAVES_DE_DIAS, array_keys($json['dias'][0]));

        // Las dos listas por persona conservan sus claves de antes, en orden, al principio de la fila.
        $this->assertSame(
            self::CLAVES_DE_PERSONAS,
            array_slice(array_keys($json['personas'][0]), 0, count(self::CLAVES_DE_PERSONAS)),
            '`personas[]` conserva sus claves y suma `rol` después.'
        );

        $this->assertSame(
            self::CLAVES_DE_PERSONAS_MODELOS,
            array_slice(array_keys($json['personas_modelos'][0]), 0, count(self::CLAVES_DE_PERSONAS_MODELOS)),
            '`personas_modelos[]` conserva sus claves y suma `rol` después.'
        );

        // Y lo ÚNICO nuevo es `rol`.
        $this->assertSame(
            array_merge(self::CLAVES_DE_PERSONAS, ['rol']),
            array_keys($json['personas'][0]),
            'La única clave nueva de `personas[]` es `rol`.'
        );

        // Los contadores del empleado no cambian.
        $empleado = $this->fila_de($json['personas'], $this->empleado->id);

        $this->assertSame(30, (int) $empleado['input_tokens']);
        $this->assertSame(10, (int) $empleado['output_tokens']);
        $this->assertSame(1, (int) $empleado['llamadas']);
        $this->assertSame('Empleado whatsapp', $empleado['nombre']);
    }
}
