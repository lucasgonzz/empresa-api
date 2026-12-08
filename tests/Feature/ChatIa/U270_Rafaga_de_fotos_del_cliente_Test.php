<?php

namespace Tests\Feature\ChatIa;

use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261208, unidad U270 (I6, media) — el agente de clientes ante una RÁFAGA de fotos.
 *
 * 🔴 EL CASO REAL (Ferre Total): un cliente mandó seis fotos seguidas de lo que buscaba. El agente (que sólo ve las 3 más recientes:
 * `VISION_IMAGE_LIMIT = 3`) contestó «no puedo leer imágenes» o habló de una foto que no le había llegado. Las demás viajaban como
 * el texto «[Imagen recibida]», sin decir que eran fotos que el modelo no estaba viendo.
 *
 * Contrato (CA12 del PLAN):
 *  - las fotos de la ráfaga final sin responder (mensajes `in` seguidos hasta el primer `out`) viajan todas hasta 6;
 *    fuera de la ráfaga sigue el tope de 3 de hoy (tope efectivo = max(3, min(6, fotos de la ráfaga)));
 *  - una foto del cliente que NO viaja como imagen (visión apagada, fuera del tope, archivo ilegible) lleva, después de su texto, la
 *    marca `[foto del cliente que no te llegó adjunta]` (el `body` guardado no cambia);
 *  - el system prompt le dice qué hacer con esa marca: nunca decir que no puede leer imágenes.
 *
 * Todo mira el payload que efectivamente viaja a Anthropic (el stub lo captura), como `13_Vision_del_agente_Test`. Un solo
 * `Http::fake()` por método (en Laravel 8 los stubs se acumulan y gana el primero que matchee), con el `'*'` último.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group whatsapp
 */
class U270_Rafaga_de_fotos_del_cliente_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Teléfono del cliente final. */
    const PHONE = '5493416017270';

    /** Bytes del archivo de imagen guardado en el disco privado. */
    const BINARIO = 'JPEG-DE-PRUEBA-U270-0123456789-0123456789-0123456789';

    /** La marca que lleva una foto que el modelo no recibe como imagen. */
    const MARCA = '[foto del cliente que no te llegó adjunta]';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var WhatsappChat */
    protected $chat;

    /** Payload que viajó a Anthropic (lo captura el stub). */
    protected $payload_anthropic = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => null]);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        Storage::fake('local');

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp U270',
            'company_name' => 'Ferreteria U270',
            'email'        => 'whatsapp-u270-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        $this->config = WhatsappBotConfig::create([
            'user_id'            => $this->comercio->id,
            'kapso_api_key'      => 'kapso-u270',
            'phone_number_id'    => '5491100000270',
            'webhook_secret'     => 'secreto-u270',
            'is_active'          => true,
            'ai_enabled_default' => true,
            'agent_personality'  => 'Sos el vendedor de la ferretería del barrio, tuteás y sos breve.',
            // Apagado de fábrica: cada test que necesita la visión la prende.
            'ai_vision_enabled'  => false,
        ]);

        $this->chat = WhatsappChat::create([
            'user_id'                => $this->comercio->id,
            'phone'                  => self::PHONE,
            'ai_enabled'             => true,
            'unread_count'           => 0,
            'last_message_at'        => now(),
            'last_inbound_at'        => now(),
            'last_inbound_simulated' => 0,
        ]);
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Stubs de las APIs externas, capturando lo que viaja a Anthropic (un solo `Http::fake()`, con el `'*'` último).
     *
     * @return void
     */
    protected function fakes_de_red()
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.anthropic.com/*' => function ($request) {
                $this->payload_anthropic = $request->data();

                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => 'Recibí tus fotos, ¿qué producto te interesa?']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            'api.kapso.ai/*' => Http::response(['messages' => [['id' => 'wamid.U270']]], 200),
            '*'              => Http::response([], 200),
        ]);
    }

    /**
     * Prende el interruptor de visión del dueño.
     *
     * @return void
     */
    protected function prender_vision()
    {
        $this->config->ai_vision_enabled = true;
        $this->config->save();
    }

    /**
     * Mensaje entrante con foto (con su archivo en el disco privado).
     *
     * @param  string  $body  Epígrafe de la foto.
     * @param  string  $sufijo  Distingue el archivo de cada mensaje.
     * @return WhatsappChatMessage
     */
    protected function entrante_con_foto($body, $sufijo)
    {
        $path = 'whatsapp/' . $this->chat->id . '/wa_u270_' . $sufijo . '.jpg';

        Storage::disk('local')->put($path, self::BINARIO);

        return WhatsappChatMessage::create([
            'whatsapp_chat_id' => $this->chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => $body,
            'media_type'       => 'image',
            'media_path'       => $path,
            'media_mime'       => 'image/jpeg',
            'media_size'       => strlen(self::BINARIO),
        ]);
    }

    /**
     * Una respuesta del comercio: corta la ráfaga (lo que sigue es una ráfaga nueva) y deja lo de antes como historia ya respondida.
     *
     * @param  string  $texto
     * @return WhatsappChatMessage
     */
    protected function respuesta_del_comercio($texto)
    {
        return WhatsappChatMessage::create([
            'whatsapp_chat_id' => $this->chat->id,
            'direction'        => 'out',
            'source'           => 'manual',
            'body'             => $texto,
        ]);
    }

    /**
     * Dispara la generación de la respuesta con la config vigente.
     *
     * @return string
     */
    protected function generar()
    {
        config(['services.anthropic.api_key' => 'clave-de-prueba']);

        return (new WhatsappBotAiService())->generate_response($this->chat, $this->config->fresh());
    }

    /**
     * Cuántos bloques de tipo `image` viajaron, sin importar en qué turno quedaron.
     *
     * @return int
     */
    protected function cantidad_de_bloques_de_imagen()
    {
        $cantidad = 0;

        $mensajes = isset($this->payload_anthropic['messages']) ? $this->payload_anthropic['messages'] : [];

        foreach ($mensajes as $mensaje) {

            if (!isset($mensaje['content']) || !is_array($mensaje['content'])) {
                continue;
            }

            foreach ($mensaje['content'] as $bloque) {
                if (isset($bloque['type']) && $bloque['type'] === 'image') {
                    $cantidad++;
                }
            }
        }

        return $cantidad;
    }

    /**
     * Los MENSAJES que viajaron, serializados (sin el system prompt: la marca también figura en la regla del prompt y no cuenta).
     *
     * @return string
     */
    protected function mensajes_serializados()
    {
        return (string) json_encode(isset($this->payload_anthropic['messages']) ? $this->payload_anthropic['messages'] : [], JSON_UNESCAPED_UNICODE);
    }

    /**
     * El payload entero serializado (system + mensajes).
     *
     * @return string
     */
    protected function payload_serializado()
    {
        return (string) json_encode($this->payload_anthropic, JSON_UNESCAPED_UNICODE);
    }

    // ---------------------------------------------------------------------
    // CA12
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA12: seis fotos seguidas del cliente sin responder, con la visión prendida → las seis viajan como imagen (hoy viajan 3).
     *
     * @test
     */
    public function test_rafaga_de_6()
    {
        $this->fakes_de_red();
        $this->prender_vision();

        for ($i = 1; $i <= 6; $i++) {
            $this->entrante_con_foto('ráfaga foto ' . $i, 'a' . $i);
        }

        $this->generar();

        $this->assertNotNull($this->payload_anthropic, 'La llamada a Anthropic tiene que haber salido.');
        $this->assertSame(6, $this->cantidad_de_bloques_de_imagen(), 'Una ráfaga de 6 viaja entera.');
        $this->assertStringNotContainsString(self::MARCA, $this->mensajes_serializados(), 'Ninguna quedó sin viajar: ninguna lleva la marca.');
    }

    /**
     * 🔴 CA12: ocho fotos seguidas → tope de 6 imágenes; las 2 más VIEJAS viajan con su texto y la marca
     * `[foto del cliente que no te llegó adjunta]`, y el `body` guardado no cambia.
     *
     * @test
     */
    public function test_rafaga_de_8_tope_6_y_marcas()
    {
        $this->fakes_de_red();
        $this->prender_vision();

        $mensajes = [];

        for ($i = 1; $i <= 8; $i++) {
            $mensajes[$i] = $this->entrante_con_foto('ráfaga foto ' . $i, 'b' . $i);
        }

        $this->generar();

        $this->assertNotNull($this->payload_anthropic);
        $this->assertSame(6, $this->cantidad_de_bloques_de_imagen(), 'El tope de la ráfaga es 6.');

        $serializado = $this->mensajes_serializados();

        $this->assertSame(2, substr_count($serializado, self::MARCA), 'Las 2 fotos que no viajaron como imagen llevan la marca.');

        // Las marcas son de las 2 más viejas: las dos aparecen antes del texto de la tercera.
        $this->assertLessThan(strpos($serializado, 'ráfaga foto 3'), strrpos($serializado, self::MARCA), 'La marca es de las fotos 1 y 2 (las más viejas).');
        $this->assertGreaterThan(strpos($serializado, 'ráfaga foto 1'), strpos($serializado, self::MARCA), 'Y va después de su texto.');

        $this->assertSame('ráfaga foto 1', $mensajes[1]->fresh()->body, 'El body guardado no cambia.');
    }

    /**
     * CA12, guarda (pasa hoy y tiene que seguir pasando): FUERA de la ráfaga sigue el tope de 3 — tres fotos viejas ya respondidas y una
     * ráfaga de 2 viajan como 3 imágenes (las 2 de la ráfaga + 1 vieja).
     *
     * @test
     */
    public function test_fuera_de_la_rafaga_sigue_el_3()
    {
        $this->fakes_de_red();
        $this->prender_vision();

        $this->entrante_con_foto('vieja foto 1', 'c1');
        $this->entrante_con_foto('vieja foto 2', 'c2');
        $this->entrante_con_foto('vieja foto 3', 'c3');
        $this->respuesta_del_comercio('Ya te las miro.');
        $this->entrante_con_foto('nueva foto 1', 'c4');
        $this->entrante_con_foto('nueva foto 2', 'c5');

        $this->generar();

        $this->assertNotNull($this->payload_anthropic);
        $this->assertSame(3, $this->cantidad_de_bloques_de_imagen(), 'Tope 3 fuera de la ráfaga: las 2 de la ráfaga + 1 vieja.');
    }

    /**
     * 🔴 CA12: con la visión APAGADA seis fotos seguidas no viajan como imagen (0 bloques), las seis llevan la marca y el system prompt
     * del agente le dice que nunca diga que no puede leer imágenes.
     *
     * @test
     */
    public function test_vision_apagada_marca_y_prompt()
    {
        $this->fakes_de_red();

        for ($i = 1; $i <= 6; $i++) {
            $this->entrante_con_foto('ráfaga foto ' . $i, 'd' . $i);
        }

        $this->generar();

        $this->assertNotNull($this->payload_anthropic, 'La llamada a Anthropic tiene que haber salido.');
        $this->assertSame(0, $this->cantidad_de_bloques_de_imagen(), 'Con la visión apagada no viaja ni un bloque de imagen.');
        $this->assertSame(6, substr_count($this->mensajes_serializados(), self::MARCA), 'Las seis fotos llevan la marca.');
        $this->assertStringContainsString('ráfaga foto 6', $this->mensajes_serializados(), 'El texto de cada foto sigue llegando.');

        $this->assertStringContainsString('nunca digas que no podés leer imágenes', $this->payload_serializado(), 'El system prompt explica la marca.');
    }
}
