<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261211 (bajas L7/L8 y K10) — el asistente no contesta con otra pregunta a un acuse, y no adivina a qué
 * va un «agregame».
 *
 * 🔴 LOS CASOS REALES:
 *  - L7 (San Cayetano, conversación 147-148): el dueño contestó «👌» y el asistente volvió con otra pregunta («No me quedó claro el pedido»).
 *  - L8 (San Blas, conversación 567-568): el dueño dijo «Buen dia» después de una cuenta y el asistente repitió el saldo.
 *  - K10: «Me podés agregar 1/2 de arena y 2 cemento y 2 calero» sin ninguna venta ni presupuesto en la charla: el asistente armó algo
 *    en vez de preguntar a qué.
 *
 * Lo que fija este archivo (con el modelo simulado, se lee el request):
 *  - CA24: un acuse o saludo (👌, «Buen dia») después de una respuesta sin pregunta y sin tarjetas vivas lleva la nota de cortesía; «dale» (que
 *    confirma) o una respuesta anterior que terminaba en «?» no la llevan;
 *  - CA25: un «agregame…» en una conversación sin venta ni presupuesto lleva la nota «sin decir a qué»; con una tarjeta de presupuesto
 *    viva no la lleva.
 *
 * Ningún test sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class L7_Cortesias_y_agregar_sin_contexto_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-l7',
            'services.deepseek.model'          => 'deepseek-general-l7',
            'services.deepseek.model_agil'     => 'deepseek-flash-l7',
            'services.deepseek.model_profundo' => 'deepseek-pro-l7',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio cortesías L7',
            'company_name' => 'Corralón L7',
            'email'        => 'cortesias-l7-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();
    }

    /**
     * Una conversación con las vueltas de antes contestadas, el pedido nuevo y el assistant pendiente.
     *
     * @param  array<int, array{0: string, 1: string}>  $antes  [pedido, respuesta]
     * @param  string  $pedido
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage, 2: \App\Models\AiMessage}  conversación, assistant pendiente y el último assistant de antes (o el pendiente)
     */
    protected function conversacion(array $antes, $pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        $ultimo_de_antes = null;

        foreach ($antes as $par) {
            AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $par[0], 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);
            $ultimo_de_antes = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => $par[1], 'estado' => 'listo', 'acciones_habilitadas' => true, 'canal' => AiMessage::CANAL_WHATSAPP]);
        }

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        return [$conversation, $assistant, $ultimo_de_antes];
    }

    /**
     * Corre el turno con un modelo que contesta `$respuesta` y devuelve el último mensaje de la persona tal como viajó (con las notas).
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant
     * @param  string  $respuesta
     * @return string
     */
    protected function lo_que_viaja_como_ultimo_mensaje($conversation, $assistant, $respuesta = 'Dale.')
    {
        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'lo-que-diga-el-proveedor',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => $respuesta]],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200),
            '*' => Http::response(['error' => 'host sin stub'], 500),
        ]);

        (new AsistenteIaService())->responder($conversation, $assistant);

        $cuerpo = null;

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $cuerpo = json_decode($par[0]->body(), true);
                break;
            }
        }

        $this->assertNotNull($cuerpo, 'El turno tiene que llamar al modelo.');

        $ultimo = $cuerpo['messages'][count($cuerpo['messages']) - 1];

        if (is_string($ultimo['content'])) {
            return $ultimo['content'];
        }

        $textos = [];

        foreach ($ultimo['content'] as $bloque) {
            if (isset($bloque['text'])) {
                $textos[] = $bloque['text'];
            }
        }

        return implode("\n", $textos);
    }

    /**
     * 🔴 CA24 — «👌» y «Buen dia» después de una respuesta sin pregunta y sin tarjetas vivas llevan la nota de cortesía.
     *
     * @test
     */
    public function ca24_un_acuse_o_un_saludo_lleva_la_nota_de_cortesia()
    {
        foreach (['👌', 'Buen dia'] as $pedido) {

            list($conversation, $assistant) = $this->conversacion([['¿Cuánto me debe Juan?', 'Juan te debe $ 5.000.']], $pedido);

            $viaja = $this->lo_que_viaja_como_ultimo_mensaje($conversation, $assistant);

            $this->assertStringContainsString('sólo saluda, agradece o hace un acuse', $viaja, 'Con «' . $pedido . '» tiene que viajar la nota de cortesía.');
            $this->assertStringContainsString('no repitas tu respuesta', $viaja);
        }
    }

    /**
     * CA24 (contraste, hoy ya pasa) — con «dale» (que confirma) o con la respuesta anterior terminando en pregunta no hay nota.
     *
     * @test
     */
    public function ca24_con_dale_o_con_una_pregunta_pendiente_no_hay_nota()
    {
        list($conversation, $assistant) = $this->conversacion([['¿Cuánto me debe Juan?', 'Juan te debe $ 5.000.']], 'dale');

        $this->assertStringNotContainsString('sólo saluda, agradece o hace un acuse', $this->lo_que_viaja_como_ultimo_mensaje($conversation, $assistant), '«dale» no es una cortesía.');

        list($conversation_b, $assistant_b) = $this->conversacion([['¿Cuánto me debe Juan?', 'Juan te debe $ 5.000. ¿Querés que le mande el recordatorio?']], '👌');

        $this->assertStringNotContainsString('sólo saluda, agradece o hace un acuse', $this->lo_que_viaja_como_ultimo_mensaje($conversation_b, $assistant_b), 'Si el asistente preguntó, el acuse contesta esa pregunta.');
    }

    /**
     * 🔴 CA25 — «agregame…» en una conversación sin venta ni presupuesto: la nota dice que no se sabe a qué va y manda a preguntar.
     *
     * @test
     */
    public function ca25_agregar_sin_contexto_lleva_la_nota()
    {
        foreach (['Me podés agregar 1/2 de arena y 2 cemento y 2 calero', 'agregame 2 cemento y 1 arena'] as $pedido) {

            list($conversation, $assistant) = $this->conversacion([], $pedido);

            $viaja = $this->lo_que_viaja_como_ultimo_mensaje($conversation, $assistant, '¿A qué presupuesto lo agrego, o es una venta nueva?');

            $this->assertStringContainsString('sin decir a qué', $viaja, 'Con «' . $pedido . '» tiene que viajar la nota.');
        }
    }

    /**
     * CA25 (contraste, hoy ya pasa) — con una tarjeta de presupuesto viva en la conversación no hay nota: se sabe a qué va.
     *
     * @test
     */
    public function ca25_con_un_presupuesto_en_curso_no_hay_nota()
    {
        list($conversation, $assistant, $anterior) = $this->conversacion([['armame un presupuesto de 3 cemento', 'Te dejé el presupuesto para confirmar.']], 'agregale 2 arena');

        AiMessageAction::create([
            'ai_conversation_id' => $conversation->id,
            'ai_message_id'      => $anterior->id,
            'user_id'            => $this->comercio->id,
            'auth_user_id'       => $this->comercio->id,
            'tipo'               => AiMessageAction::TIPO_PRESUPUESTO,
            'clave'              => 'presupuesto:l7',
            'estado'             => AiMessageAction::ESTADO_PROPUESTA,
            'datos'              => ['payload' => ['articles' => []]],
            'presentacion'       => ['titulo' => 'Presupuesto', 'renglones' => [], 'aviso' => null],
        ]);

        $this->assertStringNotContainsString('sin decir a qué', $this->lo_que_viaja_como_ultimo_mensaje($conversation, $assistant, 'Listo.'));
    }
}
