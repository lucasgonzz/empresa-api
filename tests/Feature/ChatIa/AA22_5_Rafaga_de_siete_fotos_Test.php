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
 * Misión asistente-diario-20261222 (AA4, CA8 y CA9) — una ráfaga de 7 fotos.
 *
 * El caso real (Ferre Total, chat 115): un proveedor mandó 7 fotos seguidas y el agente contestó «no puedo leer el
 * detalle de las imágenes». El modelo no sabía cuántas habían llegado ni cuántas veía.
 *
 * Contrato: el último turno del cliente dice cuántas fotos mandó y cuántas llegaron adjuntas (si faltan), y una
 * guarda de salida saca la oración «no puedo leer las imágenes» cuando hubo fotos.
 *
 * Molde: U270. Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class AA22_5_Rafaga_de_siete_fotos_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Bytes del archivo de imagen. */
    const BINARIO = 'JPEG-DE-PRUEBA-AA22-0123456789-0123456789-0123456789';

    /** La marca de una foto que no viaja como imagen (U270). */
    const MARCA = '[foto del cliente que no te llegó adjunta]';

    /** Respuesta real del caso. */
    const RESPUESTA_REAL = 'Gracias por mandar las ofertas. Las recibí, pero no puedo leer el detalle de las imágenes, así que no sé bien qué promociones son. Si querés, contame qué oferta te interesa.';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var WhatsappChat */
    protected $chat;

    /** @var array|null Lo que viajó al modelo. */
    protected $payload = null;

    /** @var string Lo que contesta el modelo. */
    protected $respuesta_del_modelo = 'Recibí tus fotos, ¿qué producto te interesa?';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        Storage::fake('local');

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp AA22-5',
            'company_name' => 'Ferretería AA22',
            'email'        => 'whatsapp-aa22-5-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        $this->config = WhatsappBotConfig::create([
            'user_id'            => $this->comercio->id,
            'kapso_api_key'      => 'kapso-aa22-5',
            'phone_number_id'    => '5491100000225',
            'webhook_secret'     => 'secreto-aa22-5',
            'is_active'          => true,
            'ai_enabled_default' => true,
            'ai_vision_enabled'  => false,
        ]);

        $this->chat = WhatsappChat::create([
            'user_id'                => $this->comercio->id,
            'phone'                  => '5493416022005',
            'ai_enabled'             => true,
            'unread_count'           => 0,
            'last_message_at'        => now(),
            'last_inbound_at'        => now(),
            'last_inbound_simulated' => 0,
        ]);

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payload = $request->data();

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->respuesta_del_modelo]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * CA8: visión prendida, texto y 7 fotos: viajan 6, una marca y la nota «7 ... adjuntas 6» una vez.
     *
     * @test
     */
    public function ca8_siete_fotos_con_vision_nota_seis_de_siete()
    {
        $this->prender_vision();
        $this->entrante_de_texto('Te mando las ofertas de la semana');
        $this->fotos(7);

        $this->generar();

        $this->assertSame(6, $this->imagenes(), 'El tope sigue en 6.');
        $this->assertSame(1, substr_count($this->mensajes_serializados(), self::MARCA));
        $this->assertSame(1, substr_count($this->ultimo_turno_del_cliente(), 'mandó 7 fotos seguidas y te llegaron adjuntas 6'), 'La nota con el conteo, una vez y en el último turno.');
    }

    /**
     * CA8: visión apagada: 0 imágenes, 7 marcas y la nota «no te llegó ninguna adjunta».
     *
     * @test
     */
    public function ca8_vision_apagada_nota_ninguna()
    {
        $this->entrante_de_texto('Te mando las ofertas de la semana');
        $this->fotos(7);

        $this->generar();

        $this->assertSame(0, $this->imagenes());
        $this->assertSame(7, substr_count($this->mensajes_serializados(), self::MARCA), 'La nota no puede repetir el literal de la marca.');
        $this->assertSame(1, substr_count($this->ultimo_turno_del_cliente(), 'mandó 7 fotos seguidas y no te llegó ninguna adjunta'));
    }

    /**
     * CA8 (negativo, pasa hoy): 2 fotos que viajan las dos no suman nota.
     *
     * @test
     */
    public function ca8_dos_fotos_sin_nota()
    {
        $this->prender_vision();
        $this->fotos(2);

        $this->generar();

        $this->assertSame(2, $this->imagenes());
        $this->assertStringNotContainsString('fotos seguidas', $this->mensajes_serializados());
    }

    /**
     * CA9: con fotos en la ráfaga, la oración «no puedo leer las imágenes» no sale.
     *
     * @test
     */
    public function ca9_guarda_quita_no_puedo_leer()
    {
        $this->prender_vision();
        $this->fotos(3);
        $this->respuesta_del_modelo = self::RESPUESTA_REAL;

        $this->assertSame('Gracias por mandar las ofertas. Si querés, contame qué oferta te interesa.', $this->generar());
    }

    /**
     * CA9 (negativo, pasa hoy): sin fotos en la ráfaga no se toca nada.
     *
     * @test
     */
    public function ca9_sin_fotos_no_toca()
    {
        $this->entrante_de_texto('¿Me podés decir cuánto sale el envío?');
        $this->respuesta_del_modelo = 'Todavía no puedo ver el envío. No puedo ver las fotos del depósito, lo consulto.';

        $this->assertSame($this->respuesta_del_modelo, $this->generar());
    }

    /**
     * CA9: si el texto entero era esa oración, sale el reemplazo.
     *
     * @test
     */
    public function ca9_texto_vacio_tiene_reemplazo()
    {
        $this->fotos(2);
        $this->respuesta_del_modelo = 'No puedo leer las imágenes.';

        $this->assertSame('Recibí las fotos. ¿Qué producto te interesa?', $this->generar());
    }

    // ---------------------------------------------------------------------

    /** @return void */
    protected function prender_vision()
    {
        $this->config->ai_vision_enabled = true;
        $this->config->save();
    }

    /**
     * @param  string  $texto
     * @return void
     */
    protected function entrante_de_texto($texto)
    {
        WhatsappChatMessage::create(['whatsapp_chat_id' => $this->chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $texto]);
    }

    /**
     * N fotos seguidas del cliente, con su archivo en el disco privado.
     *
     * @param  int  $cantidad
     * @return void
     */
    protected function fotos($cantidad)
    {
        for ($i = 1; $i <= $cantidad; $i++) {
            $path = 'whatsapp/' . $this->chat->id . '/wa_aa22_' . $i . '.jpg';

            Storage::disk('local')->put($path, self::BINARIO);

            WhatsappChatMessage::create([
                'whatsapp_chat_id' => $this->chat->id,
                'direction'        => 'in',
                'source'           => 'cliente',
                'body'             => 'oferta ' . $i,
                'media_type'       => 'image',
                'media_path'       => $path,
                'media_mime'       => 'image/jpeg',
                'media_size'       => strlen(self::BINARIO),
            ]);
        }
    }

    /** @return string La respuesta que queda para guardar. */
    protected function generar()
    {
        $respuesta = (new WhatsappBotAiService())->generate_response($this->chat, $this->config->fresh());

        $this->assertNotNull($this->payload, 'La llamada al modelo tiene que haber salido.');

        return (string) $respuesta;
    }

    /** @return int Bloques `image` que viajaron. */
    protected function imagenes()
    {
        $cantidad = 0;

        foreach ($this->payload['messages'] as $mensaje) {
            if (!is_array($mensaje['content'])) {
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

    /** @return string */
    protected function mensajes_serializados()
    {
        return (string) json_encode($this->payload['messages'], JSON_UNESCAPED_UNICODE);
    }

    /** @return string El último turno `user`, serializado. */
    protected function ultimo_turno_del_cliente()
    {
        $turno = '';

        foreach ($this->payload['messages'] as $mensaje) {
            if ($mensaje['role'] === 'user') {
                $turno = (string) json_encode($mensaje['content'], JSON_UNESCAPED_UNICODE);
            }
        }

        return $turno;
    }
}
