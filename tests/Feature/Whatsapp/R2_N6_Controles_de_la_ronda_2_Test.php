<?php

namespace Tests\Feature\Whatsapp;

use App\Models\WhatsappChat;
use App\Services\WhatsappAgentScheduler;

/**
 * Misión asistente-diario-20261213-b, ronda 2 (revisión 1, punto N6): la guarda calla sólo cuando lo que dijo una PERSONA hace menos de
 * 60 minutos y la respuesta del agente hablan del MISMO artículo. Una frase que no afirma stock («hay que esperar», «tengo que
 * fijarme»), otro artículo, un comprobante de Ventas o el paso de la hora no callan al agente. PHP 7.4.
 *
 * Hereda el fixture del test N6 (los tests heredados se repiten con esta clase: es esperado).
 *
 * @group whatsapp
 * @group asistente-diario-20261213-b
 */
class R2_N6_Controles_de_la_ronda_2_Test extends N6_No_contradice_lo_que_escribio_el_comercio_Test
{
    /**
     * Un chat con los mensajes dados, del más viejo al más nuevo: [direccion, source, texto, segundos_atras, extra].
     *
     * @param  array  $mensajes
     * @return \App\Models\WhatsappChat
     */
    protected function chat_con(array $mensajes)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => 'test-' . uniqid(),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        foreach ($mensajes as $fila) {

            $this->mensaje($chat, $fila[0], $fila[1], $fila[2], $fila[3], isset($fila[4]) ? $fila[4] : []);
        }

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        return $chat;
    }

    /**
     * Corre el turno con la respuesta dada del modelo y devuelve cuántos salientes nuevos quedaron.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @param  string  $respuesta_del_modelo
     * @return int
     */
    protected function salientes_nuevos($chat, $respuesta_del_modelo)
    {
        $antes = $this->cantidad_de_salientes($chat);

        $this->texto_de_la_ia = $respuesta_del_modelo;

        $this->correr_job($chat);

        return $this->cantidad_de_salientes($chat) - $antes;
    }

    /**
     * @test
     */
    public function r2_una_frase_que_no_afirma_stock_no_calla_al_agente()
    {
        $chat = $this->chat_con([
            ['in', 'cliente', 'tienen de 3 1/2?', 1200],
            ['out', 'celular', 'Hola! Hay que esperar el envío hasta el lunes', 700],
            ['in', 'cliente', 'Genial! Cuánto salen?', 0],
        ]);

        $this->assertSame(1, $this->salientes_nuevos($chat, 'Ese modelo figura sin stock cargado ahora. Lo consulto con el equipo y te confirmo.'));
    }

    /**
     * @test
     */
    public function r2_lo_dicho_de_un_articulo_no_calla_la_respuesta_sobre_otro()
    {
        $chat = $this->chat_con([
            ['in', 'cliente', 'tenés tornillos de 3 1/2?', 1500],
            ['out', 'celular', 'Sí, tenemos. Sale $5.000 el de 3 1/2', 700],
            ['in', 'cliente', 'y el tornillo 8x1?', 0],
        ]);

        $this->assertSame(1, $this->salientes_nuevos($chat, 'El tornillo 8x1 no lo tenemos por ahora. ¿Querés que te ofrezca otro?'));
    }

    /**
     * @test
     */
    public function r2_tengo_que_fijarme_no_afirma_stock()
    {
        $chat = $this->chat_con([
            ['in', 'cliente', 'tienen de 3 1/2?', 1200],
            ['out', 'celular', 'Tengo que fijarme y te aviso', 700],
            ['in', 'cliente', 'Dale, avisame', 0],
        ]);

        $this->assertSame(1, $this->salientes_nuevos($chat, 'Te lo consulto y te confirmo.'));
    }

    /**
     * El caso real con el bulón: la persona dijo «tenemos cuantos necesitas» a la consulta por el bulón de 3 1/2 y el agente iba a decir
     * «sin stock… lo consulto con el equipo» sobre el mismo artículo: calla.
     *
     * @test
     */
    public function r2_el_caso_real_del_bulon_si_calla()
    {
        $chat = $this->chat_con([
            ['in', 'cliente', 'tienen bulón 1/4 x 3 1/2?', 2400],
            ['out', 'ia', 'Ese artículo figura sin stock cargado ahora. Lo consulto con el equipo y te confirmo.', 2300, ['ai_status' => 'enviado']],
            ['out', 'celular', 'tenemos cuantos necesitas', 1260],
            ['in', 'cliente', 'Genial! Cuánto salen?', 0],
        ]);

        $this->assertSame(0, $this->salientes_nuevos($chat, 'Figura a $199,27 pero sin stock cargado ahora. Lo consulto con el equipo y te confirmo.'));
    }

    /**
     * @test
     */
    public function r2_un_comprobante_de_ventas_no_cuenta_como_lo_que_dijo_el_comercio()
    {
        $chat = $this->chat_con([
            ['in', 'cliente', 'tienen de 3 1/2?', 600],
            ['out', 'ia', 'Ese artículo figura sin stock cargado ahora. Lo consulto con el equipo y te confirmo.', 500, ['ai_status' => 'enviado']],
            ['out', 'manual', 'tenemos cuantos necesitas', 300, ['media_type' => 'document']],
            ['in', 'cliente', 'Genial! Cuánto salen?', 0],
        ]);

        $this->assertSame(1, $this->salientes_nuevos($chat, self::RESPUESTA_QUE_CONTRADICE));
        $this->assertStringNotContainsString(self::DICHO_POR_EL_EMPLEADO, $this->ultimo_turno_del_cliente(), 'Tampoco hay nota.');
    }

    /**
     * @test
     */
    public function r2_pasados_60_minutos_ya_no_calla_ni_pone_nota()
    {
        $chat = $this->chat_con([
            ['in', 'cliente', 'tienen de 3 1/2?', 4300],
            ['out', 'ia', 'Ese artículo figura sin stock cargado ahora. Lo consulto con el equipo y te confirmo.', 4200, ['ai_status' => 'enviado']],
            ['out', 'celular', self::DICHO_POR_EL_EMPLEADO, 61 * 60],
            ['in', 'cliente', 'Genial! Cuánto salen?', 0],
        ]);

        $this->assertSame(1, $this->salientes_nuevos($chat, self::RESPUESTA_QUE_CONTRADICE));
        $this->assertStringNotContainsString(self::DICHO_POR_EL_EMPLEADO, $this->ultimo_turno_del_cliente());
    }
}
