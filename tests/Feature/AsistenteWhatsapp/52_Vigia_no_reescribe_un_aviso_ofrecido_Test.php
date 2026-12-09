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
 * Misión asistente-diario-20261209, ronda 2 (52, D9): un aviso que el admin ya leyó (GET de pendientes) no se reescribe, y «No, cargá otro gasto» no es un «No».
 */
class Test52_Vigia_no_reescribe_un_aviso_ofrecido_Test extends AsistenteWhatsappTestCase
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
     * 🔴 El admin ya LEYÓ el aviso de A (GET de pendientes) y todavía no lo marcó como enviado; después se cuelga B. El aviso ofrecido no
     * se toca (lo que se manda y lo que se sella es lo mismo) y B arma un aviso NUEVO que cita sólo B. Hoy reescribe el primero y B se pierde.
     *
     * @test
     */
    public function test_un_aviso_ya_ofrecido_no_se_reescribe_y_lo_que_cuelga_despues_arma_otro()
    {
        $conversation = $this->conversacion_whatsapp();

        $this->turno_colgado($conversation, 'Cargame el gasto A', 40);

        VigiaDeTurnosIaHelper::cerrar_colgados();

        $primero = $this->avisos_sin_enviar($conversation)[0];
        $texto_ofrecido = $primero->texto;

        // El admin consulta los avisos pendientes (GET) y recibe el texto de A.
        $pendientes = AvisosDelAsistenteHelper::pendientes($this->comercio);

        $this->assertNotFalse(strpos(json_encode($pendientes, JSON_UNESCAPED_UNICODE), 'Cargame el gasto A'), 'El GET ofreció el aviso de A.');

        $this->turno_colgado($conversation, 'Cargame el gasto B', 20);

        VigiaDeTurnosIaHelper::cerrar_colgados();

        $this->assertSame($texto_ofrecido, AiAvisoDelAsistente::find($primero->id)->texto, 'El aviso ofrecido no se reescribe.');

        $avisos = $this->avisos_sin_enviar($conversation);

        $this->assertCount(2, $avisos, 'B arma un aviso nuevo.');
        $this->assertNotFalse(strpos($avisos[1]->texto, '"Cargame el gasto B"'), 'Cita B: ' . $avisos[1]->texto);
        $this->assertFalse(strpos($avisos[1]->texto, 'Cargame el gasto A'), 'Y no repite A: ' . $avisos[1]->texto);
    }

    /**
     * 🔴 Un «No, cargá otro gasto de 500» que contesta a un aviso enviado es un pedido nuevo, no un «No»: si se cuelga, deja aviso citándolo.
     *
     * @test
     */
    public function test_un_no_seguido_de_otro_pedido_no_es_un_no()
    {
        $conversation = $this->conversacion_whatsapp();

        $this->turno_colgado($conversation, 'Cargame el gasto A', 60);

        VigiaDeTurnosIaHelper::cerrar_colgados();

        $this->enviar_el_aviso($this->avisos_sin_enviar($conversation)[0]);

        list(, $assistant) = $this->turno_colgado($conversation, 'No, cargá otro gasto de 500', 15);

        VigiaDeTurnosIaHelper::cerrar_colgados();

        $aviso = AiAvisoDelAsistente::where('ai_message_id', $assistant->id)->first();

        $this->assertNotNull($aviso, 'Es un pedido nuevo: hay que ofrecer retomarlo.');
        $this->assertNotFalse(strpos($aviso->texto, '"No, cargá otro gasto de 500"'), 'Cita lo que pidió: ' . $aviso->texto);
    }
}
