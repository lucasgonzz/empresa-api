<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Events\ChatIaMensajeActualizado;
use App\Http\Controllers\Helpers\asistente_ia\AvisosDelAsistenteHelper;
use App\Http\Controllers\Helpers\asistente_ia\VigiaDeTurnosIaHelper;
use App\Models\AiAvisoDelAsistente;
use App\Models\AiMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Misión asistente-diario-20261209, unidad 51 (D9, arrastre del 03/12) — el vigía agrupa los avisos y no retoma un «No».
 *
 * 🔴 EL CASO REAL (03/12): el worker se cayó y cinco turnos del dueño quedaron colgados. El vigía dejó CINCO avisos («No te pude
 * contestar "…". ¿Lo retomo?»), uno por turno, y el dueño recibió cinco mensajes seguidos. Después contestó «No» al primero, ese
 * «No» también se colgó y el vigía le ofreció retomar el «No».
 *
 * Contrato (CA19, CA20 del PLAN):
 *  - una conversación con varios turnos colgados deja UN aviso sin enviar que cita todos
 *    («No te pude contestar 3 mensajes: "A", "B" y "C" … ¿Los retomo?»); una segunda corrida no lo cambia ni crea otro; con un solo
 *    turno colgado el texto es el de siempre (test 26);
 *  - si el pedido del turno colgado es la RESPUESTA a un aviso ya enviado: un «No» no deja aviso; otra respuesta («Sí») deja un
 *    aviso que cita el pedido ORIGINAL del aviso y no el «Sí».
 *
 * PHP 7.4: sin match, sin ?-> y sin str_contains.
 */
class Test51_Vigia_agrupa_y_no_retoma_un_no_Test extends AsistenteWhatsappTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension(self::SLUG_ASISTENTE);

        Event::fake([ChatIaMensajeActualizado::class]);

        AvisosDelAsistenteHelper::anunciar($this->comercio->id, '1', 'https://ferretotal.comerciocity.com');
    }

    /**
     * Un pedido del dueño y su assistant `pendiente` en la conversación dada, creados hace `$minutos`.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $texto
     * @param  int  $minutos
     * @return array{0: AiMessage, 1: AiMessage}
     */
    protected function turno_colgado($conversation, $texto, $minutos)
    {
        $pedido = $this->mensaje($conversation, 'user', 'listo', ['contenido' => $texto]);

        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        DB::table('ai_messages')->whereIn('id', [$pedido->id, $assistant->id])->update(['created_at' => Carbon::now()->subMinutes($minutos)]);

        return [$pedido->fresh(), $assistant->fresh()];
    }

    /**
     * Los avisos de turno sin terminar de la conversación que todavía no salieron.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @return \Illuminate\Support\Collection
     */
    protected function avisos_sin_enviar($conversation)
    {
        return AiAvisoDelAsistente::where('ai_conversation_id', $conversation->id)
            ->where('tipo', AiAvisoDelAsistente::TIPO_TURNO_SIN_TERMINAR)
            ->whereNull('avisado_por_whatsapp_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Cierra el aviso de un turno como lo hace el camino de avisos del admin: lo sella como enviado y deja el texto en la
     * conversación como un mensaje del asistente `listo` (lo que ve el dueño en WhatsApp).
     *
     * @param  AiAvisoDelAsistente  $aviso
     * @return void
     */
    protected function enviar_el_aviso(AiAvisoDelAsistente $aviso)
    {
        $aviso->avisado_por_whatsapp_at = Carbon::now()->subMinutes(30);
        $aviso->save();

        $this->mensaje(\App\Models\AiConversation::find($aviso->ai_conversation_id), 'assistant', 'listo', ['contenido' => $aviso->texto]);
    }

    /**
     * 🔴 CA19: tres turnos colgados de la MISMA conversación («A», «B» y «C») dejan UN solo aviso sin enviar que cita las tres y
     * termina con «¿Los retomo?»; una segunda corrida no crea otro ni cambia el texto. Hoy deja tres avisos (uno por turno).
     *
     * @test
     */
    public function test_ca19_tres_turnos_colgados_dejan_un_solo_aviso_que_cita_las_tres()
    {
        $conversation = $this->conversacion_whatsapp();

        $this->turno_colgado($conversation, 'Cargame el gasto A', 40);
        $this->turno_colgado($conversation, 'Cargame el gasto B', 30);
        $this->turno_colgado($conversation, 'Cargame el gasto C', 20);

        $this->artisan('asistente:vigilar-turnos')->assertExitCode(0);

        $avisos = $this->avisos_sin_enviar($conversation);

        $this->assertCount(1, $avisos, 'Un solo aviso para los tres turnos. Hay: ' . json_encode($avisos->pluck('texto')->all(), JSON_UNESCAPED_UNICODE));

        $texto = $avisos[0]->texto;

        $this->assertNotFalse(strpos($texto, 'No te pude contestar 3 mensajes'), 'Dice cuántos son. Salió: ' . $texto);

        $pos_a = strpos($texto, '"Cargame el gasto A"');
        $pos_b = strpos($texto, '"Cargame el gasto B"');
        $pos_c = strpos($texto, '"Cargame el gasto C"');

        $this->assertNotFalse($pos_a, 'Cita A. Salió: ' . $texto);
        $this->assertNotFalse($pos_b, 'Cita B. Salió: ' . $texto);
        $this->assertNotFalse($pos_c, 'Cita C. Salió: ' . $texto);
        $this->assertTrue($pos_a < $pos_b && $pos_b < $pos_c, 'En el orden en que se pidieron. Salió: ' . $texto);
        $this->assertSame('¿Los retomo?', mb_substr($texto, -12), 'Termina preguntando por los tres. Salió: ' . $texto);

        // Una segunda corrida (nada nuevo para cerrar) no crea otro aviso ni cambia el texto.
        $this->assertSame(0, VigiaDeTurnosIaHelper::cerrar_colgados());

        $de_nuevo = $this->avisos_sin_enviar($conversation);

        $this->assertCount(1, $de_nuevo);
        $this->assertSame($texto, $de_nuevo[0]->texto);

        // Con UN solo turno colgado el texto es el de siempre (el del test 26).
        $otra = $this->conversacion_whatsapp();

        list($pedido) = $this->turno_colgado($otra, 'Hola. Cargame un gasto de 207.500 con la referencia cuota red signar', 15);

        VigiaDeTurnosIaHelper::cerrar_colgados();

        $solo = $this->avisos_sin_enviar($otra);

        $this->assertCount(1, $solo);
        $this->assertSame(
            'No te pude contestar "Hola. Cargame un gasto de 207.500 con la referencia cuota…" (' . Carbon::parse($pedido->created_at)->format('d/m H:i') . '). ¿Lo retomo?',
            $solo[0]->texto
        );
    }

    /**
     * 🔴 CA20 (un «No»): el aviso de «No te pude contestar "A"… ¿Lo retomo?» ya salió y quedó en la conversación; el dueño contestó
     * «No» y ese turno se colgó → el vigía lo cierra (queda en `error`) pero NO deja aviso para ese turno. Hoy ofrece retomar el
     * «No».
     *
     * @test
     */
    public function test_ca20_un_no_a_un_aviso_no_deja_otro_aviso()
    {
        $conversation = $this->conversacion_whatsapp();

        $this->turno_colgado($conversation, 'Cargame el gasto A', 60);

        VigiaDeTurnosIaHelper::cerrar_colgados();

        $primero = $this->avisos_sin_enviar($conversation);

        $this->assertCount(1, $primero);

        $this->enviar_el_aviso($primero[0]);

        // El dueño contesta «No» y ese turno también se cuelga.
        list($no, $assistant_del_no) = $this->turno_colgado($conversation, 'No', 15);

        VigiaDeTurnosIaHelper::cerrar_colgados();

        $this->assertSame('error', $assistant_del_no->fresh()->estado, 'El turno colgado se cierra igual.');
        $this->assertSame(0, AiAvisoDelAsistente::where('ai_message_id', $assistant_del_no->id)->count(), 'Pero no se le ofrece retomar un «No».');
        $this->assertCount(0, $this->avisos_sin_enviar($conversation), 'Ningún aviso nuevo en la conversación.');
    }

    /**
     * 🔴 CA20 (un «Sí»): con el mismo aviso enviado, el dueño contestó «Sí» y ese turno se colgó → el aviso nuevo cita el pedido
     * ORIGINAL («A»), no el «Sí». Hoy cita «Sí».
     *
     * @test
     */
    public function test_ca20_un_si_a_un_aviso_cita_el_pedido_original_y_no_el_si()
    {
        $conversation = $this->conversacion_whatsapp();

        $this->turno_colgado($conversation, 'Cargame el gasto A', 60);

        VigiaDeTurnosIaHelper::cerrar_colgados();

        $primero = $this->avisos_sin_enviar($conversation);

        $this->assertCount(1, $primero);

        $this->enviar_el_aviso($primero[0]);

        list(, $assistant_del_si) = $this->turno_colgado($conversation, 'Sí', 15);

        VigiaDeTurnosIaHelper::cerrar_colgados();

        $aviso = AiAvisoDelAsistente::where('ai_message_id', $assistant_del_si->id)->first();

        $this->assertNotNull($aviso, 'Un «Sí» que se cuelga sí deja aviso: hay que volver a intentarlo.');
        $this->assertNotFalse(strpos($aviso->texto, '"Cargame el gasto A"'), 'Cita el pedido original. Salió: ' . $aviso->texto);
        $this->assertFalse(strpos($aviso->texto, '"Sí"'), 'No cita el «Sí». Salió: ' . $aviso->texto);
    }
}
