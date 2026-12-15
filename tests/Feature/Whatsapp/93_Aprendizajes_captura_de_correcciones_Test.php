<?php

namespace Tests\Feature\Whatsapp;

use App\Models\WhatsappChatMessage;
use App\Models\WhatsappTemplate;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Misión aprendizajes-agente-wpp, ETAPA 1 (captura), criterios CA1 a CA4 (PLAN §6).
 *
 * Cada vez que alguien del negocio corrige al agente de WhatsApp, el sistema guarda el antes y el después:
 *  - CA1: editó el borrador y lo mandó (guarda el original en `ai_original_body` y crea una corrección);
 *  - CA2: descartó el borrador y después contestó a mano en ese chat (par borrador/respuesta);
 *  - CA3: contestó a mano con un borrador pendiente en pantalla (descarte implícito);
 *  - CA4: tocó «Corregir» en una respuesta que ya salió (para siempre / sólo este caso).
 *
 * Lo que fija además:
 *  - una falla del aprendizaje JAMÁS cambia el envío ni el descarte (ver 94, CA8);
 *  - al cliente final no se le manda nada con una corrección (CA4, cero requests a Kapso);
 *  - los otros caminos que descartan un borrador (entrante, sugerir, cambio de modo, adjunto, plantilla)
 *    NO capturan nada (CA3).
 *
 * La IA y Kapso están stubeadas por el fixture; el job de destilado corre sincrónico dentro del request.
 *
 * Estado esperado en el commit de tests (antes de implementar): TODOS ROJOS (falta la tabla
 * `whatsapp_agent_corrections`, la columna `whatsapp_chat_messages.ai_original_body` y la ruta
 * `POST whatsapp-chats/messages/{id}/correction`).
 */
class Aprendizajes_captura_de_correcciones_Test extends TestCase
{
    use DatabaseTransactions;
    use AprendizajesDelAgenteFixture;

    /** Borrador original que escribió el agente. */
    const TEXTO_A = 'Sí, tenemos taladro percutor.';

    /** Versión que deja la persona al editar. */
    const TEXTO_B = '¡Hola! Sí, tenemos el taladro percutor Bosch. ¿Te lo separo?';

    /** Segunda edición antes de enviar. */
    const TEXTO_B2 = '¡Hola! Tenemos el Bosch GSB 13 RE. ¿Te lo separo?';

    /** Respuesta manual de la persona después de descartar. */
    const TEXTO_H = 'Tenemos el Bosch GSB 13 RE, ¿te paso precio?';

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
    // CA1 — edición capturada
    // ------------------------------------------------------------------------------------------

    /**
     * CA1: E edita el borrador A → B y lo confirma. El mensaje queda `enviado` con body B y
     * `ai_original_body` A, y existe UNA corrección `edicion/siempre` con los dos textos, quién la hizo, el
     * mensaje del cliente y el id del mensaje.
     *
     * @group whatsapp
     * @test
     */
    public function test_edicion_guarda_original_y_final()
    {
        $borrador = $this->borrador(self::TEXTO_A);
        $this->como_empleado();

        $this->putJson('api/whatsapp-chats/messages/' . $borrador->id, ['body' => self::TEXTO_B])->assertStatus(200);
        $this->putJson('api/whatsapp-chats/messages/' . $borrador->id . '/confirm')->assertStatus(200);

        $mensaje = DB::table('whatsapp_chat_messages')->where('id', $borrador->id)->first();
        $this->assertSame('enviado', $mensaje->ai_status);
        $this->assertSame(self::TEXTO_B, $mensaje->body);
        $this->assertSame(self::TEXTO_A, $mensaje->ai_original_body, 'El texto original del agente se conserva la primera vez que una persona lo cambia.');

        $correccion = $this->correccion_unica();
        $this->assertSame('edicion', $correccion->kind);
        $this->assertSame('siempre', $correccion->scope);
        $this->assertSame(self::TEXTO_A, $correccion->agent_text);
        $this->assertSame(self::TEXTO_B, $correccion->human_text);
        $this->assertSame((int) $this->empleado->id, (int) $correccion->created_by_user_id);
        $this->assertSame((int) $this->comercio->id, (int) $correccion->user_id, 'La corrección es del negocio (dueño), no del empleado.');
        $this->assertSame($this->texto_del_cliente, $correccion->customer_text);
        $this->assertSame((int) $borrador->id, (int) $correccion->whatsapp_chat_message_id);
        $this->assertSame((int) $this->chat->id, (int) $correccion->whatsapp_chat_id);
    }

    /**
     * CA1: una segunda edición antes de enviar deja `ai_original_body` en A (el original del agente, no la
     * primera edición) y la corrección con el texto final B2.
     *
     * @group whatsapp
     * @test
     */
    public function test_segunda_edicion_conserva_el_original()
    {
        $borrador = $this->borrador(self::TEXTO_A);
        $this->como_empleado();

        $this->putJson('api/whatsapp-chats/messages/' . $borrador->id, ['body' => self::TEXTO_B])->assertStatus(200);
        $this->putJson('api/whatsapp-chats/messages/' . $borrador->id, ['body' => self::TEXTO_B2])->assertStatus(200);

        $intermedio = DB::table('whatsapp_chat_messages')->where('id', $borrador->id)->first();
        $this->assertSame(self::TEXTO_A, $intermedio->ai_original_body, 'La segunda edición no pisa el original.');

        $this->putJson('api/whatsapp-chats/messages/' . $borrador->id . '/confirm')->assertStatus(200);

        $correccion = $this->correccion_unica();
        $this->assertSame(self::TEXTO_A, $correccion->agent_text);
        $this->assertSame(self::TEXTO_B2, $correccion->human_text);
    }

    /**
     * CA1: pausar sin `body`, enviar sin editar, o «editar» a un texto que tras `trim` es igual al original,
     * no crean ninguna corrección ni llenan `ai_original_body`.
     *
     * @group whatsapp
     * @test
     */
    public function test_pausar_o_enviar_sin_editar_no_captura()
    {
        $this->afirmar_tablas_de_aprendizajes();
        $this->como_empleado();

        // Pausar sin body: sólo frena el auto-envío.
        $pausado = $this->borrador(self::TEXTO_A);
        $this->putJson('api/whatsapp-chats/messages/' . $pausado->id)->assertStatus(200);
        $this->assertNull(DB::table('whatsapp_chat_messages')->where('id', $pausado->id)->value('ai_original_body'));
        $this->putJson('api/whatsapp-chats/messages/' . $pausado->id . '/confirm')->assertStatus(200);

        // Enviar sin editar.
        $intacto = $this->borrador(self::TEXTO_A);
        $this->putJson('api/whatsapp-chats/messages/' . $intacto->id . '/confirm')->assertStatus(200);

        // «Editar» a lo mismo con espacios de más (el controller recorta con trim).
        $igual = $this->borrador(self::TEXTO_A);
        $this->putJson('api/whatsapp-chats/messages/' . $igual->id, ['body' => '  ' . self::TEXTO_A . '  '])->assertStatus(200);
        $this->assertNull(DB::table('whatsapp_chat_messages')->where('id', $igual->id)->value('ai_original_body'), 'Editar al mismo texto no es una corrección.');
        $this->putJson('api/whatsapp-chats/messages/' . $igual->id . '/confirm')->assertStatus(200);

        $this->assertCount(0, $this->correcciones(), 'Ninguno de los tres envíos corrigió al agente.');
    }

    // ------------------------------------------------------------------------------------------
    // CA2 — descarte explícito + respuesta manual
    // ------------------------------------------------------------------------------------------

    /**
     * CA2: E descarta el borrador A (DELETE) → corrección `descarte`, `esperando_respuesta`, sin respuesta
     * humana y sin llamar a la IA. Después contesta a mano H en el mismo chat (Kapso OK) → la corrección
     * toma `human_text = H` y queda destilada.
     *
     * @group whatsapp
     * @test
     */
    public function test_descarte_y_respuesta_manual_forman_el_par()
    {
        $borrador = $this->borrador(self::TEXTO_A);
        $this->como_empleado();

        $this->deleteJson('api/whatsapp-chats/messages/' . $borrador->id)->assertStatus(200);

        $esperando = $this->correccion_unica();
        $this->assertSame('descarte', $esperando->kind);
        $this->assertSame('esperando_respuesta', $esperando->status);
        $this->assertSame(self::TEXTO_A, $esperando->agent_text);
        $this->assertNull($esperando->human_text);
        $this->assertSame((int) $this->empleado->id, (int) $esperando->created_by_user_id);
        $this->assertSame(0, $this->llamadas_a_ia(), 'Sin respuesta humana todavía no hay nada que destilar.');

        $respuesta = $this->postJson('api/whatsapp-chats/' . $this->chat->id . '/messages', ['body' => self::TEXTO_H]);
        $respuesta->assertStatus(201);
        $this->assertTrue($respuesta->json('enviado'));

        $par = $this->correccion_unica();
        $this->assertSame((int) $esperando->id, (int) $par->id, 'Es la MISMA corrección, completada.');
        $this->assertSame(self::TEXTO_H, $par->human_text);
        $this->assertSame('destilada', $par->status, 'Con la IA stubeada el par queda destilado.');
        $this->assertGreaterThanOrEqual(1, $this->llamadas_a_ia());
    }

    /**
     * CA2: no vincula una respuesta cuyo envío falló (Kapso 500 → `enviado:false`), una respuesta en otro
     * chat, ni una hecha 25 h después del descarte.
     *
     * @group whatsapp
     * @test
     */
    public function test_respuesta_fallida_otro_chat_o_tardia_no_vincula()
    {
        $this->como_empleado();

        // (1) Kapso falla: el mensaje se guarda pero NO salió, así que no completa el par.
        $borrador = $this->borrador(self::TEXTO_A);
        $this->deleteJson('api/whatsapp-chats/messages/' . $borrador->id)->assertStatus(200);
        $this->status_kapso = 500;
        $fallida = $this->postJson('api/whatsapp-chats/' . $this->chat->id . '/messages', ['body' => self::TEXTO_H]);
        $fallida->assertStatus(201);
        $this->assertFalse($fallida->json('enviado'));
        $this->assertSame('esperando_respuesta', $this->correccion_unica()->status, 'Un envío fallido no cuenta como respuesta.');
        $this->assertNull($this->correccion_unica()->human_text);
        $this->status_kapso = 200;

        // (2) Respuesta en OTRO chat del mismo negocio: no la vincula.
        $otro_chat = $this->crear_chat($this->comercio, '5493416009399');
        $this->postJson('api/whatsapp-chats/' . $otro_chat->id . '/messages', ['body' => self::TEXTO_H])->assertStatus(201);
        $this->assertSame('esperando_respuesta', $this->correccion_unica()->status, 'Otro chat no completa el par.');
        $this->assertNull($this->correccion_unica()->human_text);

        // (3) Pasan 25 h: la ventana de vínculo (24 h) venció. El chat se reabre para poder escribir.
        Carbon::setTestNow(Carbon::now()->addHours(25));
        DB::table('whatsapp_chats')->where('id', $this->chat->id)->update(['last_inbound_at' => Carbon::now()]);
        $tardia = $this->postJson('api/whatsapp-chats/' . $this->chat->id . '/messages', ['body' => self::TEXTO_H]);
        $tardia->assertStatus(201);
        $this->assertTrue($tardia->json('enviado'));
        $this->assertNull($this->correccion_unica()->human_text, 'Una respuesta 25 h después ya no es la respuesta a ese borrador.');
        $this->assertSame(0, $this->llamadas_a_ia(), 'Nada se vinculó, nada se destiló.');
    }

    /**
     * CA2: un segundo descarte en el mismo chat cierra el anterior como `sin_respuesta`; el nuevo queda
     * `esperando_respuesta`.
     *
     * @group whatsapp
     * @test
     */
    public function test_segundo_descarte_cierra_el_anterior()
    {
        $this->como_empleado();

        $primero = $this->borrador('Primer borrador del agente.');
        $this->deleteJson('api/whatsapp-chats/messages/' . $primero->id)->assertStatus(200);

        $segundo = $this->borrador('Segundo borrador del agente.');
        $this->deleteJson('api/whatsapp-chats/messages/' . $segundo->id)->assertStatus(200);

        $filas = $this->correcciones();
        $this->assertCount(2, $filas);
        $this->assertSame('Primer borrador del agente.', $filas[0]->agent_text);
        $this->assertSame('sin_respuesta', $filas[0]->status);
        $this->assertSame('Segundo borrador del agente.', $filas[1]->agent_text);
        $this->assertSame('esperando_respuesta', $filas[1]->status);
    }

    // ------------------------------------------------------------------------------------------
    // CA3 — descarte implícito al contestar a mano
    // ------------------------------------------------------------------------------------------

    /**
     * CA3: con un borrador A pendiente, E manda H a mano (Kapso OK) → UNA corrección `descarte` con
     * `agent_text=A` y `human_text=H`, destilada; el borrador desaparece como siempre.
     *
     * @group whatsapp
     * @test
     */
    public function test_contestar_a_mano_con_borrador_pendiente_captura()
    {
        $borrador = $this->borrador(self::TEXTO_A);
        $this->como_empleado();

        $this->postJson('api/whatsapp-chats/' . $this->chat->id . '/messages', ['body' => self::TEXTO_H])->assertStatus(201);

        $this->assertNull(WhatsappChatMessage::find($borrador->id), 'El borrador se descarta igual que antes de la misión.');

        $correccion = $this->correccion_unica();
        $this->assertSame('descarte', $correccion->kind);
        $this->assertSame(self::TEXTO_A, $correccion->agent_text);
        $this->assertSame(self::TEXTO_H, $correccion->human_text);
        $this->assertSame((int) $this->empleado->id, (int) $correccion->created_by_user_id);
        $this->assertSame('destilada', $correccion->status);
    }

    /**
     * CA3: los demás caminos que descartan un borrador (entra un mensaje del cliente, «Sugerir respuesta»,
     * cambio de modo, adjunto y plantilla) NO capturan nada. En cada uno se afirma además que el borrador
     * SÍ se descartó, para que el 0 no sea vacío.
     *
     * @group whatsapp
     * @test
     */
    public function test_otros_descartes_no_capturan()
    {
        $this->afirmar_tablas_de_aprendizajes();
        Queue::fake();
        Storage::fake('local');
        $this->como_empleado();

        // (1) Entra un mensaje del cliente / eco del celular: ambos llaman a este helper.
        $viejo = $this->borrador('Borrador que descarta un entrante.');
        \App\Http\Controllers\Helpers\WhatsappChatHelper::discard_pending_ai_messages($this->chat);
        $this->assertNull(WhatsappChatMessage::find($viejo->id));

        // (2) «Sugerir respuesta»: reemplaza el borrador viejo por uno nuevo.
        $this->texto_ia = 'Borrador nuevo sugerido.';
        $viejo = $this->borrador('Borrador que reemplaza la sugerencia.');
        $this->postJson('api/whatsapp-chats/' . $this->chat->id . '/suggest')->assertStatus(200);
        $this->assertNull(WhatsappChatMessage::find($viejo->id), 'La sugerencia nueva reemplaza al borrador viejo.');

        // (3) Cambio de modo a manual.
        $this->borrador('Borrador que descarta el cambio de modo.');
        $this->putJson('api/whatsapp-chats/' . $this->chat->id . '/ai-mode', ['ai_mode' => 'manual'])->assertStatus(200);
        $this->assertSame(0, $this->borradores_pendientes());

        // (4) Adjunto (foto).
        $viejo = $this->borrador('Borrador que descarta una foto.');
        $this->post('api/whatsapp-chats/' . $this->chat->id . '/media', ['file' => UploadedFile::fake()->image('foto.jpg')]);
        $this->assertNull(WhatsappChatMessage::find($viejo->id), 'Mandar una foto descarta el borrador.');

        // (5) Plantilla.
        $plantilla = WhatsappTemplate::create([
            'user_id'            => $this->comercio->id,
            'name'               => 'Mensaje libre',
            'meta_template_name' => 'cc_cli_mensaje_libre',
            'category'           => 'utility',
            'language'           => 'es_AR',
            'body_preview'       => 'Hola {{1}}',
            'variables'          => ['Nombre'],
            'status'             => 'aprobada',
            'is_system'          => true,
        ]);
        $viejo = $this->borrador('Borrador que descarta una plantilla.');
        $this->postJson('api/whatsapp-chats/' . $this->chat->id . '/send-template', [
            'template_id' => $plantilla->id,
            'variables'   => ['Juan'],
        ]);
        $this->assertNull(WhatsappChatMessage::find($viejo->id), 'Mandar una plantilla descarta el borrador.');

        $this->assertCount(0, $this->correcciones(), 'Ninguno de estos descartes es una corrección.');
    }

    // ------------------------------------------------------------------------------------------
    // CA4 — botón «Corregir»
    // ------------------------------------------------------------------------------------------

    /**
     * CA4: «Corregir» una respuesta ya enviada, «para siempre» → 201 con la corrección `correccion/siempre`;
     * al terminar queda destilada; el mensaje no se toca y NO se llama a Kapso (al cliente no le llega nada).
     *
     * @group whatsapp
     * @test
     */
    public function test_corregir_para_siempre()
    {
        $enviado = $this->respuesta_enviada_del_agente('Sí, tenemos taladro percutor.');
        $this->como_empleado();
        $kapso_antes = $this->solicitudes_kapso;

        $respuesta = $this->postJson('api/whatsapp-chats/messages/' . $enviado->id . '/correction', [
            'text'  => 'Siempre ofrecé separar el producto',
            'scope' => 'siempre',
        ]);

        $respuesta->assertStatus(201);
        $this->assertSame('correccion', $respuesta->json('model.kind'));
        $this->assertSame('siempre', $respuesta->json('model.scope'));

        $correccion = $this->correccion_unica();
        $this->assertSame('correccion', $correccion->kind);
        $this->assertSame('siempre', $correccion->scope);
        $this->assertSame('Sí, tenemos taladro percutor.', $correccion->agent_text);
        $this->assertSame('Siempre ofrecé separar el producto', $correccion->human_text, 'Lo que escribió la persona es el «después».');
        $this->assertSame((int) $enviado->id, (int) $correccion->whatsapp_chat_message_id);
        $this->assertSame((int) $this->empleado->id, (int) $correccion->created_by_user_id);
        $this->assertSame('destilada', $correccion->status, 'Con la IA stubeada, «para siempre» termina destilada.');

        $this->assertSame($kapso_antes, $this->solicitudes_kapso, 'Corregir no le manda nada al cliente final.');
        $this->assertSame('Sí, tenemos taladro percutor.', WhatsappChatMessage::find($enviado->id)->body, 'El mensaje enviado no se toca.');
    }

    /**
     * CA4: «sólo este caso» → 201, `status=solo_este_caso`, CERO requests a la IA y cero reglas.
     *
     * @group whatsapp
     * @test
     */
    public function test_corregir_solo_este_caso_no_llama_a_la_ia()
    {
        $enviado = $this->respuesta_enviada_del_agente('Sí, tenemos taladro percutor.');
        $this->como_empleado();

        $this->postJson('api/whatsapp-chats/messages/' . $enviado->id . '/correction', [
            'text'  => 'Acá estuvo bien que no ofreciera nada',
            'scope' => 'caso',
        ])->assertStatus(201);

        $correccion = $this->correccion_unica();
        $this->assertSame('caso', $correccion->scope);
        $this->assertSame('solo_este_caso', $correccion->status);
        $this->assertSame(0, $this->llamadas_a_ia(), '«Sólo este caso» se guarda pero no genera aprendizaje: sin IA.');
        $this->assertCount(0, $this->reglas());
    }

    /**
     * CA4: validaciones. Texto vacío → 422 `texto_vacio`; alcance inválido → 422 `alcance_invalido`; un
     * borrador, un mensaje manual o un entrante → 422 `no_es_del_agente`; un mensaje de otro negocio → 404.
     * Ninguno deja una corrección guardada.
     *
     * @group whatsapp
     * @test
     */
    public function test_corregir_validaciones()
    {
        $this->afirmar_tablas_de_aprendizajes();
        $enviado = $this->respuesta_enviada_del_agente('Sí, tenemos taladro percutor.');
        $this->como_empleado();
        $ruta = function ($mensaje_id) {
            return 'api/whatsapp-chats/messages/' . $mensaje_id . '/correction';
        };

        // Texto vacío (o sólo espacios).
        $vacio = $this->postJson($ruta($enviado->id), ['text' => '   ', 'scope' => 'siempre']);
        $vacio->assertStatus(422);
        $this->assertSame('texto_vacio', $vacio->json('code'));

        // Alcance inválido.
        $alcance = $this->postJson($ruta($enviado->id), ['text' => 'Algo', 'scope' => 'otro']);
        $alcance->assertStatus(422);
        $this->assertSame('alcance_invalido', $alcance->json('code'));

        // Un borrador que todavía no salió no se puede «corregir».
        $borrador = $this->borrador('Borrador pendiente.');
        $a_confirmar = $this->postJson($ruta($borrador->id), ['text' => 'Algo', 'scope' => 'siempre']);
        $a_confirmar->assertStatus(422);
        $this->assertSame('no_es_del_agente', $a_confirmar->json('code'));

        // Un mensaje manual (lo escribió una persona).
        $manual = \App\Http\Controllers\Helpers\WhatsappChatHelper::store_outbound_manual_message($this->chat, 'Lo escribí yo', 'wamid.MANUAL', $this->empleado->id);
        $es_manual = $this->postJson($ruta($manual->id), ['text' => 'Algo', 'scope' => 'siempre']);
        $es_manual->assertStatus(422);
        $this->assertSame('no_es_del_agente', $es_manual->json('code'));

        // Un entrante del cliente.
        $entrante = WhatsappChatMessage::where('whatsapp_chat_id', $this->chat->id)->where('direction', 'in')->first();
        $es_entrante = $this->postJson($ruta($entrante->id), ['text' => 'Algo', 'scope' => 'siempre']);
        $es_entrante->assertStatus(422);
        $this->assertSame('no_es_del_agente', $es_entrante->json('code'));

        // Un mensaje de otro negocio (C2 es de D2): no existe para D.
        $ajeno = $this->respuesta_enviada_del_agente('Respuesta de otro negocio.', $this->chat_2);
        $this->postJson($ruta($ajeno->id), ['text' => 'Algo', 'scope' => 'siempre'])->assertStatus(404);

        $this->assertCount(0, $this->correcciones(), 'Ninguna validación fallida deja una corrección.');
        $this->assertCount(0, $this->correcciones($this->comercio_2->id));
    }
}
