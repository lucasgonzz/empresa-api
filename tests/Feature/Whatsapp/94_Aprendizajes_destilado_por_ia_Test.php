<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappAgentLearningHelper;
use App\Models\WhatsappChatMessage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Misión aprendizajes-agente-wpp, ETAPA 2 (destilado por IA), criterios CA5 a CA8 (PLAN §6).
 *
 * Una corrección «para siempre» pasa por la IA, que la clasifica en estilo | politica | dato | puntual:
 *  - CA5: estilo/política crea una regla `propuesta` y registra el consumo de tokens;
 *  - CA6: si la IA dice que es la misma regla que una existente del MISMO dueño, se agrupa (contador);
 *  - CA7: dato → aviso «corregí este dato en el sistema»; puntual → no pasa nada;
 *  - CA8: si la IA falla, el envío igual sale y la corrección queda para reintentar.
 *
 * Todas las correcciones entran por el camino real (botón «Corregir» o edición + confirmar), nunca
 * armadas a mano, salvo el reintento y el aviso de dato que se consultan por la pantalla del dueño.
 *
 * Estado esperado en el commit de tests (antes de implementar): TODOS ROJOS (falta la tabla de
 * correcciones, la ruta de corrección y el destilado).
 */
class Aprendizajes_destilado_por_ia_Test extends TestCase
{
    use DatabaseTransactions;
    use AprendizajesDelAgenteFixture;

    /** Regla que la IA redacta en los tests de estilo. */
    const REGLA = 'Ofrecé separar el producto cuando el cliente confirma interés.';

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

    /**
     * Camino real de una corrección: E toca «Corregir» (para siempre) en una respuesta ya enviada.
     *
     * @param  string  $texto_del_agente  Lo que dijo el agente.
     * @param  string  $correccion  Lo que escribió la persona.
     * @param  \App\Models\WhatsappChat|null  $chat  Por defecto C.
     * @return int  Id de la corrección creada (la última del dueño del chat).
     */
    protected function corregir_para_siempre($texto_del_agente = 'Sí, tenemos taladro percutor.', $correccion = 'Siempre ofrecé separar el producto', $chat = null)
    {
        $mensaje = $this->respuesta_enviada_del_agente($texto_del_agente, $chat);
        $this->como_empleado();

        $this->postJson('api/whatsapp-chats/messages/' . $mensaje->id . '/correction', [
            'text'  => $correccion,
            'scope' => 'siempre',
        ])->assertStatus(201);

        return (int) $this->correcciones()->last()->id;
    }

    /**
     * Camino real de una edición: E cambia el borrador y lo confirma. Devuelve la respuesta del `confirm`.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function editar_y_enviar()
    {
        $borrador = $this->borrador('Sí, tenemos taladro percutor.');
        $this->como_empleado();

        $this->putJson('api/whatsapp-chats/messages/' . $borrador->id, ['body' => '¡Hola! Sí, tenemos el taladro percutor Bosch. ¿Te lo separo?'])->assertStatus(200);

        return $this->putJson('api/whatsapp-chats/messages/' . $borrador->id . '/confirm');
    }

    // ------------------------------------------------------------------------------------------
    // CA5 — estilo / política crea una propuesta
    // ------------------------------------------------------------------------------------------

    /**
     * CA5: la IA dice «estilo» → regla `propuesta` (1 vez, propuesta por E, con su corrección de origen),
     * evento `propuesta` con E de actor, la corrección queda destilada y enlazada, hay una fila de consumo
     * `whatsapp_aprendizaje` del dueño, y el pedido a la IA lleva el antes y el después.
     *
     * @group whatsapp
     * @test
     */
    public function test_estilo_crea_regla_propuesta_y_registra_consumo()
    {
        $this->ia_clasifica('estilo', self::REGLA);

        $correccion_id = $this->corregir_para_siempre('Sí, tenemos taladro percutor.', 'Siempre ofrecé separar el producto');

        $reglas = $this->reglas();
        $this->assertCount(1, $reglas, 'Una corrección de estilo propone UNA regla.');
        $regla = $reglas->first();
        $this->assertSame(self::REGLA, $regla->text);
        $this->assertSame('propuesta', $regla->status);
        $this->assertSame('estilo', $regla->classification);
        $this->assertSame(1, (int) $regla->times_corrected);
        $this->assertSame((int) $this->empleado->id, (int) $regla->proposed_by_user_id);
        $this->assertSame($correccion_id, (int) $regla->source_correction_id);
        $this->assertSame((int) $this->comercio->id, (int) $regla->user_id);

        $eventos = $this->eventos_de($regla->id);
        $this->assertCount(1, $eventos);
        $this->assertSame('propuesta', $eventos[0]->action);
        $this->assertSame((int) $this->empleado->id, (int) $eventos[0]->actor_user_id);

        $correccion = $this->correccion($correccion_id);
        $this->assertSame('destilada', $correccion->status);
        $this->assertSame('estilo', $correccion->classification);
        $this->assertSame((int) $regla->id, (int) $correccion->whatsapp_agent_rule_id);

        $consumo = DB::table('ai_token_usages')
            ->where('proceso', 'whatsapp_aprendizaje')
            ->where('referencia_id', $correccion_id)
            ->get();
        $this->assertCount(1, $consumo, 'El destilado registra su consumo de tokens.');
        $this->assertSame((int) $this->comercio->id, (int) $consumo[0]->user_id, 'El consumo se imputa al dueño, no al empleado.');

        $pedido = $this->ultimo_pedido_a_la_ia();
        $this->assertStringContainsString('Sí, tenemos taladro percutor.', $pedido, 'La IA tiene que ver lo que dijo el agente.');
        $this->assertStringContainsString('Siempre ofrecé separar el producto', $pedido, 'La IA tiene que ver lo que escribió la persona.');
    }

    // ------------------------------------------------------------------------------------------
    // CA6 — agrupación
    // ------------------------------------------------------------------------------------------

    /**
     * CA6: con una regla R del dueño (activa o propuesta) y la IA devolviendo `misma_regla_id = R` NO se crea
     * una regla nueva: R suma 1, conserva su estado, deja un evento `agrupada` y la corrección apunta a R.
     * El texto de la candidata viaja en el pedido a la IA.
     *
     * @group whatsapp
     * @test
     */
    public function test_misma_regla_agrupa_y_suma()
    {
        foreach (['activa', 'propuesta'] as $estado) {
            $existente = $this->crear_regla(['text' => 'Regla existente ' . $estado . ' sobre separar productos.', 'status' => $estado]);
            $this->ia_clasifica('estilo', 'Otra redacción de la misma idea.', $existente);

            $correccion_id = $this->corregir_para_siempre();

            $regla = $this->regla($existente);
            $this->assertSame(2, (int) $regla->times_corrected, 'Se agrupó: «lo corregiste 2 veces» (estado ' . $estado . ').');
            $this->assertSame($estado, $regla->status, 'Agrupar no cambia el estado de la regla.');
            $this->assertSame('Regla existente ' . $estado . ' sobre separar productos.', $regla->text, 'Agrupar no pisa el texto.');

            $acciones = $this->eventos_de($existente)->pluck('action')->all();
            $this->assertContains('agrupada', $acciones);

            $this->assertSame($existente, (int) $this->correccion($correccion_id)->whatsapp_agent_rule_id);
            $this->assertStringContainsString('Regla existente ' . $estado . ' sobre separar productos.', $this->ultimo_pedido_a_la_ia(), 'Las candidatas viajan en el pedido.');
        }

        $this->assertCount(2, $this->reglas(), 'Sólo las dos reglas que ya estaban: nunca se creó una nueva.');
    }

    /**
     * CA6: si `misma_regla_id` es de una regla de OTRO dueño o no existe, no se agrupa: se crea una regla
     * nueva del dueño y la ajena queda intacta.
     *
     * @group whatsapp
     * @test
     */
    public function test_id_ajeno_no_agrupa()
    {
        $ajena = $this->crear_regla(['user_id' => $this->comercio_2->id, 'text' => 'Regla de otro negocio.', 'proposed_by_user_id' => null]);

        foreach ([$ajena, 99999999] as $id_no_valido) {
            $this->ia_clasifica('estilo', self::REGLA . ' ' . $id_no_valido, $id_no_valido);
            $this->corregir_para_siempre();
        }

        $propias = $this->reglas();
        $this->assertCount(2, $propias, 'Cada corrección con un id no válido crea su propia regla nueva.');
        $this->assertSame('propuesta', $propias[0]->status);

        $ajena_despues = $this->regla($ajena);
        $this->assertSame(1, (int) $ajena_despues->times_corrected, 'La regla de D2 no se toca.');
        $this->assertCount(0, $this->eventos_de($ajena), 'Ni se le agrega historial.');
        $this->assertStringNotContainsString('Regla de otro negocio.', $this->ultimo_pedido_a_la_ia(), 'Las candidatas son sólo del mismo dueño.');
    }

    // ------------------------------------------------------------------------------------------
    // CA7 — dato y puntual
    // ------------------------------------------------------------------------------------------

    /**
     * CA7: un «dato» no crea regla: queda el aviso en la corrección, aparece en `avisos_de_datos` del GET
     * del dueño y desaparece con `resolve-notice`.
     *
     * @group whatsapp
     * @test
     */
    public function test_dato_genera_aviso_y_se_resuelve()
    {
        $this->ia_clasifica('dato', '', null, 'El precio del taladro está desactualizado');

        $correccion_id = $this->corregir_para_siempre('El taladro sale $90.000.', 'El precio ya no es ese');

        $this->assertCount(0, $this->reglas(), 'Un dato no se vuelve regla.');
        $correccion = $this->correccion($correccion_id);
        $this->assertSame('dato', $correccion->classification);
        $this->assertSame('El precio del taladro está desactualizado', $correccion->data_notice);

        $this->como_dueno();
        $lista = $this->getJson('api/whatsapp-agent-learnings');
        $lista->assertStatus(200);
        $ids = collect($lista->json('avisos_de_datos'))->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
        $this->assertContains($correccion_id, $ids, 'El aviso aparece en la pantalla de Aprendizajes.');

        $this->putJson('api/whatsapp-agent-learnings/corrections/' . $correccion_id . '/resolve-notice')->assertStatus(200);

        $despues = collect($this->getJson('api/whatsapp-agent-learnings')->json('avisos_de_datos'))->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
        $this->assertNotContains($correccion_id, $despues, 'Resuelto, el aviso deja de aparecer.');
        $this->assertNotNull($this->correccion($correccion_id)->data_notice_resolved_at);
    }

    /**
     * CA7: «puntual» no crea regla ni aviso; la corrección queda destilada con esa clasificación.
     *
     * @group whatsapp
     * @test
     */
    public function test_puntual_no_genera_regla()
    {
        $this->ia_clasifica('puntual');

        $correccion_id = $this->corregir_para_siempre();

        $this->assertCount(0, $this->reglas());
        $correccion = $this->correccion($correccion_id);
        $this->assertSame('destilada', $correccion->status);
        $this->assertSame('puntual', $correccion->classification);
        $this->assertNull($correccion->data_notice);
    }

    // ------------------------------------------------------------------------------------------
    // CA8 — tolerancia a fallos y reintento
    // ------------------------------------------------------------------------------------------

    /**
     * CA8: DeepSeek devuelve 500. El `confirm` responde 200 y el mensaje queda enviado igual; la corrección
     * queda en `error` (1 intento, motivo no vacío) y sin reglas. Cuando la IA vuelve, el dueño reintenta
     * (202) y la corrección termina destilada con su regla.
     *
     * @group whatsapp
     * @test
     */
    public function test_falla_de_ia_no_frena_el_envio_y_se_reintenta()
    {
        $this->status_ia = 500;

        $confirmado = $this->editar_y_enviar();

        $confirmado->assertStatus(200);
        $enviado = WhatsappChatMessage::where('whatsapp_chat_id', $this->chat->id)->where('source', 'ia')->first();
        $this->assertSame('enviado', $enviado->ai_status, 'Una falla del aprendizaje nunca frena el envío.');

        $correccion = $this->correccion_unica();
        $this->assertSame('error', $correccion->status);
        $this->assertSame(1, (int) $correccion->distill_attempts);
        $this->assertNotEmpty($correccion->distill_error);
        $this->assertCount(0, $this->reglas());

        // La IA vuelve y el dueño reintenta.
        $this->ia_clasifica('estilo', self::REGLA);
        $this->como_dueno();
        $this->postJson('api/whatsapp-agent-learnings/corrections/' . $correccion->id . '/retry')->assertStatus(202);

        $reintentada = $this->correccion($correccion->id);
        $this->assertSame('destilada', $reintentada->status);
        $this->assertSame(2, (int) $reintentada->distill_attempts);
        $this->assertCount(1, $this->reglas());
        $this->assertSame((int) $this->reglas()->first()->id, (int) $reintentada->whatsapp_agent_rule_id);
    }

    /**
     * CA8: la IA responde algo que no es el JSON del contrato → `error` con motivo, sin reglas, y el envío
     * sigue en 200.
     *
     * @group whatsapp
     * @test
     */
    public function test_respuesta_no_json_queda_en_error()
    {
        $this->texto_ia = 'No sé qué decirte, che, me parece que estuvo bien.';

        $confirmado = $this->editar_y_enviar();

        $confirmado->assertStatus(200);
        $correccion = $this->correccion_unica();
        $this->assertSame('error', $correccion->status);
        $this->assertNotEmpty($correccion->distill_error);
        $this->assertCount(0, $this->reglas());
    }

    /**
     * CA8: con el saldo de IA agotado la corrección queda en `error` con motivo `saldo_agotado` y NO se
     * llama a la IA (ni siquiera una vez).
     *
     * @group whatsapp
     * @test
     */
    public function test_saldo_agotado_no_llama()
    {
        $this->agotar_el_saldo_de_ia();

        $confirmado = $this->editar_y_enviar();

        $confirmado->assertStatus(200);
        $correccion = $this->correccion_unica();
        $this->assertSame('error', $correccion->status);
        $this->assertSame('saldo_agotado', $correccion->distill_error);
        $this->assertSame(0, $this->llamadas_a_ia(), 'Sin saldo no se gasta ni una llamada.');
    }

    /**
     * CA8: reintentar una corrección que ya está `destilada` → 422 `no_reintentable`, sin tocar nada.
     *
     * @group whatsapp
     * @test
     */
    public function test_reintento_de_destilada_422()
    {
        $this->ia_clasifica('puntual');
        $correccion_id = $this->corregir_para_siempre();
        $this->assertSame('destilada', $this->correccion($correccion_id)->status);
        $llamadas = $this->llamadas_a_ia();

        $this->como_dueno();
        $respuesta = $this->postJson('api/whatsapp-agent-learnings/corrections/' . $correccion_id . '/retry');

        $respuesta->assertStatus(422);
        $this->assertSame('no_reintentable', $respuesta->json('code'));
        $this->assertSame($llamadas, $this->llamadas_a_ia(), 'No se vuelve a llamar a la IA.');
    }

    /**
     * CA8: sin las tablas del aprendizaje (API nueva con la migración todavía sin correr) el envío responde
     * igual y el mensaje sale. Se esconde la tabla de correcciones y se resetea la guarda memoizada.
     *
     * @group whatsapp
     * @test
     */
    public function test_sin_tablas_el_envio_sigue()
    {
        // Control: sin la migración nueva no hay nada que esconder, y este test no prueba nada.
        $this->afirmar_tablas_de_aprendizajes();
        $this->assertTrue(class_exists(WhatsappAgentLearningHelper::class), 'Falta el helper WhatsappAgentLearningHelper.');

        $this->sin_la_tabla('whatsapp_agent_corrections', function () {
            // El rollback de `sin_la_tabla` borró el escenario: se arma de nuevo.
            $this->preparar_aprendizajes();
            WhatsappAgentLearningHelper::reset_cache();

            $confirmado = $this->editar_y_enviar();

            $confirmado->assertStatus(200);
            $enviado = WhatsappChatMessage::where('whatsapp_chat_id', $this->chat->id)->where('source', 'ia')->first();
            $this->assertSame('enviado', $enviado->ai_status, 'Sin la tabla, el envío sale igual.');
            $this->assertSame(0, $this->llamadas_a_ia(), 'Y no se intenta destilar nada.');
        });
    }
}
