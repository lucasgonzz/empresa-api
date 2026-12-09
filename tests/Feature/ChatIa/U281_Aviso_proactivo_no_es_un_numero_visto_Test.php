<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CifrasDeArticulosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261209, ronda 2 (U281, J2a): un aviso proactivo del sistema (pedido N° de la tienda, stock 0, tarea) que quedó en la conversación NO cuenta como «un número que la persona ya vio del asistente».
 *
 * @group chat-ia
 */
class U281_Aviso_proactivo_no_es_un_numero_visto_Test extends TestCase
{
    use DatabaseTransactions;

    /** El texto real de Pesca (mensaje 773). */
    const TEXTO_DE_PESCA = 'El dato que te di antes estaba mal: el valor del stock a precio de venta es $152.196.857,64. Se mantiene lo demás: 20 están en stock negativo.';

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u274',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u274',
            'services.deepseek.model'          => 'deepseek-general-u274',
            'services.deepseek.model_agil'     => 'deepseek-flash-u274',
            'services.deepseek.model_profundo' => 'deepseek-pro-u274',
            'services.deepseek.model_vision'   => 'deepseek-vision-u274',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio corrección U281',
            'company_name' => 'Pesca U281',
            'email'        => 'correccion-u274-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();
    }

    /**
     * El proveedor simulado contesta SIEMPRE ese texto (cualquier reintento recibe lo mismo).
     *
     * @param  string  $texto
     * @return void
     */
    protected function el_modelo_contesta_siempre($texto)
    {
        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'lo-que-diga-el-proveedor',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => $texto]],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Una conversación por WhatsApp con los mensajes previos que se pasen (pares [rol, texto], todos 'listo') y el pedido actual
     * con su assistant pendiente.
     *
     * @param  string  $pedido
     * @param  array  $previos
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido, array $previos = [])
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        foreach ($previos as $par) {
            AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => $par[0], 'contenido' => $par[1], 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);
        }

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => false,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * 🔴 El único mensaje anterior del asistente es un aviso proactivo con número (lleva el wamid con el que salió): en el primer dato
     * real de la charla la «corrección» sigue sobrando. Hoy cuenta como número visto y la deja pasar.
     *
     * @test
     */
    public function test_un_aviso_proactivo_no_cuenta_como_numero_visto()
    {
        $this->el_modelo_contesta_siempre(self::TEXTO_DE_PESCA);

        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => '🛒 Pedido N° 55 de la tienda por $12.000', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP, 'whatsapp_message_id' => 'wamid.AVISO55']);
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => '¿Cuánto vale el stock a precio de venta? Me dijeron 152.196.857,64 y 20 en negativo.', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => false, 'canal' => AiMessage::CANAL_WHATSAPP]);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(0, strpos($texto, 'El valor del stock a precio de venta es'), 'Sin número visto del asistente no hay corrección. Salió: ' . $texto);
        $this->assertFalse(strpos($texto, 'estaba mal'), 'Salió: ' . $texto);
    }

    /**
     * Contraste: una respuesta real del asistente lleva el wamid del entrante que contestó (lo comparte con la fila del dueño): sí cuenta
     * como número visto y la corrección legítima llega.
     *
     * @test
     */
    public function test_una_respuesta_con_el_wamid_del_entrante_si_cuenta_como_numero_visto()
    {
        $corregido = 'Son más que los 463 que te dije antes: ese dato anterior estaba mal, el número verificado es 599.';

        $this->el_modelo_contesta_siempre($corregido);

        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => '¿Cuántos tienen stock en cero?', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP, 'whatsapp_message_id' => 'wamid.ENTRANTE1']);
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => 'Hay 463 artículos con stock en cero.', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP, 'whatsapp_message_id' => 'wamid.ENTRANTE1']);
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'El Excel trae 599, ¿cuál es?', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP, 'whatsapp_message_id' => 'wamid.ENTRANTE2']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => false, 'canal' => AiMessage::CANAL_WHATSAPP, 'whatsapp_message_id' => 'wamid.ENTRANTE2']);

        $this->assertSame($corregido, (new AsistenteIaService())->responder($conversation, $assistant));
    }
}
