<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Models\AiConversation;
use App\Models\AiMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Misión asistente-diario-20261213 — M2 (CA5): la respuesta a la última pregunta del asistente sigue en
 * SU conversación.
 *
 * EL CASO REAL (informe del 13/12, conversaciones 608/609): el asistente terminó con «¿o querés que te
 * los busque yo?»; el dueño contestó 3 min 40 s después «Exactamente, eso sería espectacular… después,
 * por otra parte, con respecto a los stock…». El clasificador de tema dijo `nueva`, se partió el hilo y
 * el modelo nunca contestó la primera mitad (la lista de poca salida).
 *
 * La guarda es DETERMINISTA (sin llamar a la IA): el último mensaje con texto de la conversación es del
 * asistente, su última oración tiene «?», se escribió hace ≤ 15 minutos y el mensaje nuevo EMPIEZA con
 * una respuesta («exactamente», «sí», «dale»…). Los controles fijan cuándo NO aplica: ahí sigue
 * preguntándole al modelo (1 llamada) y el hilo se corta como siempre.
 *
 * 🔴 Ningún test sale a la red: Http::fake() va en el setUp y el modelo contesta siempre `nueva`.
 */
class M2_Respuesta_corta_sigue_la_conversacion_Test extends AsistenteWhatsappTestCase
{
    /** Una clave cualquiera: lo único que hace falta es que `hay_credenciales()` diga que sí. */
    const CLAVE_FALSA = 'clave-de-deepseek-para-los-tests-m2';

    /** El texto del informe, tal cual. */
    const TEXTO_DEL_CASO = 'Exactamente, eso sería espectacular. Después, por otra parte, con respecto a los stock quiero ver qué falta de CEM.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension();

        Queue::fake();

        config(['services.deepseek.api_key' => self::CLAVE_FALSA]);

        // El clasificador de tema (el único llamado al modelo de este archivo) siempre dice `nueva`.
        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'claude-modelo-fake',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => 'nueva']],
                'usage'       => ['input_tokens' => 220, 'output_tokens' => 2],
            ], 200),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Una conversación de WhatsApp con historia cuyo último mensaje es del asistente.
     *
     * @param  string  $ultimo_del_asistente  Lo último que dijo el asistente.
     * @param  int  $minutos  Hace cuántos minutos lo dijo.
     * @return AiConversation
     */
    protected function conversacion_con_ultimo_mensaje($ultimo_del_asistente, $minutos)
    {
        $momento = Carbon::now()->subMinutes($minutos);

        $conversacion = $this->conversacion_whatsapp($momento);

        $conversacion->titulo = 'Artículos de poca salida para armar ofertas';
        $conversacion->save();

        $pedido = $this->mensaje($conversacion, 'user', 'listo', ['contenido' => 'Pasame los artículos que menos se venden']);
        $respuesta = $this->mensaje($conversacion, 'assistant', 'listo', ['contenido' => $ultimo_del_asistente]);

        // Se envejecen los dos mensajes: lo que cuenta es CUÁNDO habló el asistente.
        DB::table('ai_messages')->where('id', $pedido->id)->update(['created_at' => $momento->copy()->subMinute()]);
        DB::table('ai_messages')->where('id', $respuesta->id)->update(['created_at' => $momento]);

        return $conversacion;
    }

    /**
     * CA5 (a): pregunta del asistente de hace 4 min + respuesta que arranca con «Exactamente» → MISMA
     * conversación y cero llamadas al modelo.
     *
     * @test
     */
    public function ca5_contestar_la_pregunta_del_asistente_sigue_en_la_misma_conversacion()
    {
        $vigente = $this->conversacion_con_ultimo_mensaje(
            'Tenés 12 artículos de poca salida. Si querés te armo una oferta con ellos. ¿O querés que te los busque yo?',
            4
        );

        $respuesta = $this->mandar(['texto' => self::TEXTO_DEL_CASO])->assertStatus(202);

        $this->assertEquals(
            (int) $vigente->id,
            (int) $respuesta->json('ai_conversation_id'),
            'La respuesta a la última pregunta del asistente tiene que quedar en su conversación.'
        );

        Http::assertNothingSent();
    }

    /**
     * CA5 (b): la misma respuesta pero la pregunta es de hace 20 min (fuera de la ventana de 15) → una
     * llamada al clasificador y conversación nueva.
     *
     * @test
     */
    public function ca5_con_la_pregunta_de_hace_veinte_minutos_corta_como_siempre()
    {
        $vigente = $this->conversacion_con_ultimo_mensaje(
            'Tenés 12 artículos de poca salida. ¿O querés que te los busque yo?',
            20
        );

        $respuesta = $this->mandar(['texto' => self::TEXTO_DEL_CASO])->assertStatus(202);

        $this->assertNotEquals((int) $vigente->id, (int) $respuesta->json('ai_conversation_id'));

        Http::assertSentCount(1);
    }

    /**
     * CA5 (c): el último mensaje del asistente NO termina en pregunta → una llamada y conversación nueva.
     *
     * @test
     */
    public function ca5_si_el_asistente_no_hizo_una_pregunta_corta_como_siempre()
    {
        $vigente = $this->conversacion_con_ultimo_mensaje(
            'Tenés 12 artículos de poca salida. Quedó la lista armada.',
            4
        );

        $respuesta = $this->mandar(['texto' => self::TEXTO_DEL_CASO])->assertStatus(202);

        $this->assertNotEquals((int) $vigente->id, (int) $respuesta->json('ai_conversation_id'));

        Http::assertSentCount(1);
    }

    /**
     * CA5 (d): un texto que NO empieza con una respuesta («Me decís el precio del tanque…») es un pedido
     * nuevo aunque haya una pregunta abierta → una llamada y conversación nueva.
     *
     * @test
     */
    public function ca5_un_pedido_que_no_empieza_con_una_respuesta_corta_como_siempre()
    {
        $vigente = $this->conversacion_con_ultimo_mensaje(
            'Tenés 12 artículos de poca salida. ¿O querés que te los busque yo?',
            4
        );

        $respuesta = $this->mandar(['texto' => 'Me decís el precio del tanque tricapa de 750 litros'])->assertStatus(202);

        $this->assertNotEquals((int) $vigente->id, (int) $respuesta->json('ai_conversation_id'));

        Http::assertSentCount(1);
    }
}
