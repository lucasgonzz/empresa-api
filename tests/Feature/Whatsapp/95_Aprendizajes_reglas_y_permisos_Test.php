<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Http\Controllers\Helpers\asistente_ia\EsquemaDeDatosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PlanUsageDetailHelper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Misión aprendizajes-agente-wpp, GESTIÓN de las reglas (sólo el dueño), criterios CA9 a CA11 y CA13 (PLAN §6).
 *
 *  - CA9: el empleado no gestiona nada (403 `solo_dueno`); un dueño no ve ni toca lo de otro (404).
 *  - CA10: transiciones propuesta/activa/desactivada/rechazada, edición de texto e historial.
 *  - CA11: tope de 30 reglas activas.
 *  - CA13: las tres tablas nuevas están clasificadas en los catálogos del reset y de la IA, y el consumo
 *    tiene nombre en español.
 *
 * Contrato de la API que fija este archivo (PLAN §2.5):
 *   GET  whatsapp-agent-learnings                          -> { avisos_de_datos[], historial[], tope, activas_count, ... }
 *   PUT  whatsapp-agent-learnings/rules/{id}               {text}    -> 200 { model }
 *   PUT  whatsapp-agent-learnings/rules/{id}/status        {status}  -> 200 { model }
 *   POST whatsapp-agent-learnings/corrections/{id}/retry             -> 202
 *   PUT  whatsapp-agent-learnings/corrections/{id}/resolve-notice    -> 200
 * Errores con `code`: solo_dueno (403), transicion_invalida, texto_vacio, texto_largo, tope_de_reglas (422).
 *
 * Estado esperado en el commit de tests (antes de implementar): TODOS ROJOS (faltan las tablas, el
 * controlador y las rutas).
 */
class Aprendizajes_reglas_y_permisos_Test extends TestCase
{
    use DatabaseTransactions;
    use AprendizajesDelAgenteFixture;

    /** Prefijo de las rutas de gestión. */
    const BASE = 'api/whatsapp-agent-learnings';

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_aprendizajes();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------
    // CA9 — sólo el dueño gestiona
    // ------------------------------------------------------------------------------------------

    /**
     * CA9: el empleado E recibe 403 `solo_dueno` en el listado y en cada acción de gestión, y nada cambia.
     *
     * @group whatsapp
     * @test
     */
    public function test_empleado_no_gestiona()
    {
        $this->afirmar_tablas_de_aprendizajes();
        $regla = $this->crear_regla(['status' => 'propuesta']);
        $correccion = $this->crear_correccion(['classification' => 'dato', 'data_notice' => 'Precio desactualizado']);
        $this->como_empleado();

        $intentos = [
            'listado'          => $this->getJson(self::BASE),
            'editar texto'     => $this->putJson(self::BASE . '/rules/' . $regla, ['text' => 'Texto nuevo']),
            'cambiar estado'   => $this->putJson(self::BASE . '/rules/' . $regla . '/status', ['status' => 'activa']),
            'reintentar'       => $this->postJson(self::BASE . '/corrections/' . $correccion . '/retry'),
            'resolver aviso'   => $this->putJson(self::BASE . '/corrections/' . $correccion . '/resolve-notice'),
        ];

        foreach ($intentos as $nombre => $respuesta) {
            $respuesta->assertStatus(403);
            $this->assertSame('solo_dueno', $respuesta->json('code'), 'El empleado no puede: ' . $nombre . '.');
        }

        $this->assertSame('propuesta', $this->regla($regla)->status, 'La regla no cambió.');
        $this->assertNull($this->correccion($correccion)->data_notice_resolved_at, 'El aviso no se resolvió.');
    }

    /**
     * CA9: un dueño no ve ni toca lo de otro dueño (404 en cada acción) y su listado no trae nada ajeno,
     * pero sí lo propio.
     *
     * @group whatsapp
     * @test
     */
    public function test_otro_dueno_404_y_no_se_ve()
    {
        $this->afirmar_tablas_de_aprendizajes();
        $this->crear_regla(['text' => 'Regla propia de D visible.', 'status' => 'activa', 'decided_by_user_id' => $this->comercio->id, 'decided_at' => Carbon::now()]);
        $ajena = $this->crear_regla(['user_id' => $this->comercio_2->id, 'text' => 'Regla secreta de D2.', 'proposed_by_user_id' => null]);
        $correccion_ajena = $this->crear_correccion([
            'user_id'            => $this->comercio_2->id,
            'created_by_user_id' => $this->comercio_2->id,
            'whatsapp_chat_id'   => $this->chat_2->id,
            'classification'     => 'dato',
            'data_notice'        => 'Aviso secreto de D2',
        ]);
        $this->como_dueno();

        $this->putJson(self::BASE . '/rules/' . $ajena, ['text' => 'Intento de pisar'])->assertStatus(404);
        $this->putJson(self::BASE . '/rules/' . $ajena . '/status', ['status' => 'activa'])->assertStatus(404);
        $this->postJson(self::BASE . '/corrections/' . $correccion_ajena . '/retry')->assertStatus(404);
        $this->putJson(self::BASE . '/corrections/' . $correccion_ajena . '/resolve-notice')->assertStatus(404);

        $this->assertSame('propuesta', $this->regla($ajena)->status, 'La regla de D2 no cambió.');
        $this->assertSame('Regla secreta de D2.', $this->regla($ajena)->text);

        $listado = $this->getJson(self::BASE);
        $listado->assertStatus(200);
        $this->assertStringContainsString('Regla propia de D visible.', $listado->getContent(), 'Lo propio sí se ve.');
        $this->assertStringNotContainsString('Regla secreta de D2.', $listado->getContent());
        $this->assertStringNotContainsString('Aviso secreto de D2', $listado->getContent());
        $this->assertSame(1, (int) $listado->json('activas_count'), 'Sólo cuenta las activas de D.');
    }

    // ------------------------------------------------------------------------------------------
    // CA10 — transiciones e historial
    // ------------------------------------------------------------------------------------------

    /**
     * CA10: el dueño acepta, edita, desactiva, reactiva y rechaza; cada acción actualiza la regla y deja su
     * evento (con texto previo/nuevo en la edición). El GET devuelve el historial con acción, quién y cuándo,
     * lo más reciente primero.
     *
     * @group whatsapp
     * @test
     */
    public function test_transiciones_e_historial()
    {
        $r1 = $this->crear_regla(['text' => 'Regla uno original.']);
        $r2 = $this->crear_regla(['text' => 'Regla dos para rechazar.']);
        $this->como_dueno();

        // Aceptar.
        $aceptada = $this->putJson(self::BASE . '/rules/' . $r1 . '/status', ['status' => 'activa']);
        $aceptada->assertStatus(200);
        $this->assertSame('activa', $aceptada->json('model.status'));
        $regla = $this->regla($r1);
        $this->assertSame('activa', $regla->status);
        $this->assertSame((int) $this->comercio->id, (int) $regla->decided_by_user_id);
        $this->assertNotNull($regla->decided_at);

        // Editar el texto.
        $this->putJson(self::BASE . '/rules/' . $r1, ['text' => 'Regla uno editada.'])->assertStatus(200);
        $this->assertSame('Regla uno editada.', $this->regla($r1)->text);

        // Desactivar y reactivar.
        $this->putJson(self::BASE . '/rules/' . $r1 . '/status', ['status' => 'desactivada'])->assertStatus(200);
        $this->assertSame('desactivada', $this->regla($r1)->status);
        $this->putJson(self::BASE . '/rules/' . $r1 . '/status', ['status' => 'activa'])->assertStatus(200);
        $this->assertSame('activa', $this->regla($r1)->status);

        // Rechazar la otra.
        $this->putJson(self::BASE . '/rules/' . $r2 . '/status', ['status' => 'rechazada'])->assertStatus(200);
        $this->assertSame('rechazada', $this->regla($r2)->status);

        // Eventos de la regla 1, en orden, con el detalle de la edición.
        $eventos = $this->eventos_de($r1);
        $this->assertSame(['aceptada', 'editada', 'desactivada', 'reactivada'], $eventos->pluck('action')->all());
        $this->assertSame('Regla uno original.', $eventos[1]->previous_text);
        $this->assertSame('Regla uno editada.', $eventos[1]->new_text);
        $this->assertSame((int) $this->comercio->id, (int) $eventos[0]->actor_user_id);
        $this->assertSame(['rechazada'], $this->eventos_de($r2)->pluck('action')->all());

        // El historial del GET: acción, actor.name y created_at; el más reciente primero.
        $historial = $this->getJson(self::BASE)->json('historial');
        $this->assertSame(
            ['rechazada', 'reactivada', 'desactivada', 'editada', 'aceptada'],
            collect($historial)->pluck('action')->all(),
            'El historial va del más reciente al más viejo.'
        );
        $this->assertSame($this->comercio->name, $historial[0]['actor']['name']);
        $this->assertNotEmpty($historial[0]['created_at']);
    }

    /**
     * CA10: una transición que no existe (propuesta → desactivada, activa → rechazada) da 422
     * `transicion_invalida`; texto vacío 422 `texto_vacio`; más de 300 caracteres 422 `texto_largo`. Nada
     * cambia y no queda historial de los intentos fallidos.
     *
     * @group whatsapp
     * @test
     */
    public function test_transicion_invalida_y_textos()
    {
        $propuesta = $this->crear_regla(['text' => 'Regla en propuesta.']);
        $activa = $this->crear_regla(['text' => 'Regla activa.', 'status' => 'activa', 'decided_by_user_id' => $this->comercio->id, 'decided_at' => Carbon::now()]);
        $this->como_dueno();

        $invalida = $this->putJson(self::BASE . '/rules/' . $propuesta . '/status', ['status' => 'desactivada']);
        $invalida->assertStatus(422);
        $this->assertSame('transicion_invalida', $invalida->json('code'));
        $this->assertSame('propuesta', $this->regla($propuesta)->status);

        $otra_invalida = $this->putJson(self::BASE . '/rules/' . $activa . '/status', ['status' => 'rechazada']);
        $otra_invalida->assertStatus(422);
        $this->assertSame('transicion_invalida', $otra_invalida->json('code'));
        $this->assertSame('activa', $this->regla($activa)->status);

        $vacio = $this->putJson(self::BASE . '/rules/' . $activa, ['text' => '   ']);
        $vacio->assertStatus(422);
        $this->assertSame('texto_vacio', $vacio->json('code'));

        $largo = $this->putJson(self::BASE . '/rules/' . $activa, ['text' => str_repeat('a', 301)]);
        $largo->assertStatus(422);
        $this->assertSame('texto_largo', $largo->json('code'));

        // 300 justos sí entran.
        $this->putJson(self::BASE . '/rules/' . $activa, ['text' => str_repeat('b', 300)])->assertStatus(200);

        $this->assertSame('Regla en propuesta.', $this->regla($propuesta)->text);
        $this->assertCount(0, $this->eventos_de($propuesta), 'Los intentos fallidos no dejan historial.');
        $this->assertSame(['editada'], $this->eventos_de($activa)->pluck('action')->all(), 'Sólo la edición válida dejó evento.');
    }

    // ------------------------------------------------------------------------------------------
    // CA11 — tope de 30 reglas activas
    // ------------------------------------------------------------------------------------------

    /**
     * CA11: con 30 reglas activas, aceptar una propuesta da 422 `tope_de_reglas` y la propuesta sigue
     * propuesta. El GET informa `tope = 30` y `activas_count = 30`.
     *
     * @group whatsapp
     * @test
     */
    public function test_tope_de_30_activas()
    {
        $this->afirmar_tablas_de_aprendizajes();
        for ($i = 1; $i <= 30; $i++) {
            $this->crear_regla([
                'text'               => 'Regla activa número ' . $i . '.',
                'status'             => 'activa',
                'decided_by_user_id' => $this->comercio->id,
                'decided_at'         => Carbon::now()->subMinutes(60 - $i),
            ]);
        }
        $propuesta = $this->crear_regla(['text' => 'Regla que no entra.']);
        $this->como_dueno();

        $respuesta = $this->putJson(self::BASE . '/rules/' . $propuesta . '/status', ['status' => 'activa']);

        $respuesta->assertStatus(422);
        $this->assertSame('tope_de_reglas', $respuesta->json('code'));
        $this->assertSame('propuesta', $this->regla($propuesta)->status, 'La propuesta no se activó.');
        $this->assertCount(0, $this->eventos_de($propuesta));

        $listado = $this->getJson(self::BASE);
        $listado->assertStatus(200);
        $this->assertSame(30, (int) $listado->json('tope'));
        $this->assertSame(30, (int) $listado->json('activas_count'));
    }

    // ------------------------------------------------------------------------------------------
    // CA13 — catálogos y consumo
    // ------------------------------------------------------------------------------------------

    /**
     * CA13: las tres tablas existen y están clasificadas: la de correcciones se vacía en el reset, las otras
     * dos son configuración; ninguna queda «sin clasificar»; las tres están excluidas de la escritura del
     * asistente; y el consumo `whatsapp_aprendizaje` tiene nombre en español.
     *
     * @group whatsapp
     * @test
     */
    public function test_tablas_clasificadas_y_nombre_de_proceso()
    {
        // Control: sin las tablas, «ninguna sin clasificar» sería vacío.
        $this->afirmar_tablas_de_aprendizajes();

        $this->assertContains('whatsapp_agent_corrections', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, 'Las correcciones apuntan a chats que el reset vacía.');
        $this->assertContains('whatsapp_agent_rules', CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION);
        $this->assertContains('whatsapp_agent_rule_events', CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION);
        // Ninguna de las tres queda «sin clasificar». Se afirma sobre las NUESTRAS y no sobre el arreglo
        // entero: la base de testing es compartida entre misiones y puede traer tablas de otras ramas
        // todavía sin clasificar (hoy `CentrosDeCosto/11` ya falla en esa base por ese motivo, ajeno a esta misión).
        $propias = ['whatsapp_agent_corrections', 'whatsapp_agent_rules', 'whatsapp_agent_rule_events'];
        $this->assertSame([], array_values(array_intersect($propias, CatalogoDeTablasDelResetHelper::tablas_sin_clasificar())), 'Las tablas del aprendizaje tienen que estar clasificadas en el catálogo del reset.');

        foreach (['whatsapp_agent_corrections', 'whatsapp_agent_rules', 'whatsapp_agent_rule_events'] as $tabla) {
            $this->assertArrayHasKey($tabla, EsquemaDeDatosIaHelper::TABLAS_EXCLUIDAS, $tabla . ' tiene que estar excluida del esquema que lee el asistente.');
        }

        $this->assertSame('Aprendizajes del agente de WhatsApp', PlanUsageDetailHelper::nombre_de_proceso('whatsapp_aprendizaje'));
    }
}
