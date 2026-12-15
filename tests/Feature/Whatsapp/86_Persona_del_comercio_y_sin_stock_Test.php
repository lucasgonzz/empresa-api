<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Http\Controllers\Helpers\WhatsappTurnCatalogHelper;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261215-b (R4a, D1 mínimo) — la cabecera de la sección SIN STOCK no contradice a una persona del comercio.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 139, mensajes 713 a 733): la IA dijo «figura a $199,27 pero sin stock», una persona contestó «tenemos cuantos
 * necesitas» y el agente siguió diciendo «sin stock»: el mismo turno le mandaba la cabecera «están SIN STOCK: no los ofrezcas ni los sumes a un
 * pedido», que contradice la consigna «lo que dijo una persona vale». Causa medida; la solución es SÓLO consigna, sin detectar artículos ni regex
 * sobre «tenemos»: cuando en el historial que ya viaja escribió una persona del comercio, a esa cabecera se le suma la salvedad. Si no escribió
 * ninguna persona, el payload queda byte por byte como hoy.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test86_Persona_del_comercio_y_sin_stock_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** La salvedad que se suma a la cabecera de SIN STOCK cuando escribió una persona del comercio. */
    const SALVEDAD = 'salvo que una persona del comercio haya dicho en este chat que ESE producto hay: ahí vale lo que dijo la persona, tomalo como disponible y cotizalo';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var array Los cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads = [];

    /** @var Article Bulón de 3 1/2: el de la charla real, sin stock en el sistema. */
    protected $bulon_3_y_medio;

    /** @var Article Bulón de 3, con stock. */
    protected $bulon_3;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 86',
            'company_name' => 'Ferretería 86',
            'email'        => 'whatsapp-86-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-86',
            'phone_number_id'          => '5491100000086',
            'webhook_secret'           => 'secreto-86',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        $this->bulon_3_y_medio = $this->articulo('BULON CABEZA REDONDA 1/4 X 3 1/2', 199.27, 0);
        $this->bulon_3         = $this->articulo('BULON CABEZA REDONDA 1/4 X 3', 175.85, 10);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payloads[] = $request->data();

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => 'Perfecto, lo anoto.']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /** Crea un artículo activo del comercio con el stock dado. */
    protected function articulo($nombre, $precio, $stock)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => $precio,
            'stock'       => $stock,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ]);
    }

    /** Chat nuevo del comercio. */
    protected function chat()
    {
        return WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
    }

    /**
     * Agrega un mensaje al chat con la antigüedad dada (en minutos). `$extra` pisa las columnas (source, ai_catalog_article_ids...).
     * Una persona del comercio escribe con source `celular`.
     */
    protected function mensaje(WhatsappChat $chat, $direccion, $texto, $hace_minutos = 0, array $extra = [])
    {
        WhatsappChatMessage::create(array_merge([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $direccion === 'in' ? 'cliente' : 'ia',
            'body'             => $texto,
            'created_at'       => now()->subMinutes($hace_minutos),
            'updated_at'       => now()->subMinutes($hace_minutos),
        ], $extra));

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /** Un mensaje de una persona del comercio, escrito desde el celular. */
    protected function persona(WhatsappChat $chat, $texto, $hace_minutos)
    {
        $this->mensaje($chat, 'out', $texto, $hace_minutos, ['source' => 'celular']);
    }

    /** Corre el job del chat. */
    protected function correr_job(WhatsappChat $chat)
    {
        $this->payloads = [];

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $this->assertNotEmpty($this->payloads, 'El agente tenía que llamar al modelo.');
    }

    /** Todo lo que viajó al modelo en la primera llamada (los turnos) como un solo texto. */
    protected function texto_del_payload()
    {
        $texto = '';

        foreach ($this->payloads[0]['messages'] as $turno) {
            if (is_string($turno['content'])) {
                $texto .= $turno['content'] . "\n";
                continue;
            }

            foreach ((array) $turno['content'] as $bloque) {
                $texto .= (isset($bloque['text']) ? $bloque['text'] : '') . "\n";
            }
        }

        return $texto;
    }

    /**
     * Chat donde la IA ofreció los artículos dados con sus precios y el cliente ya preguntó. No agrega a la persona.
     *
     * @param  string  $texto_de_la_ia
     * @param  array   $articulos  Los artículos que el catálogo de ese turno recordó.
     * @param  int     $hace_minutos  Antigüedad de la respuesta de la IA.
     */
    protected function chat_con_oferta($texto_de_la_ia, array $articulos, $hace_minutos = 300)
    {
        $chat = $this->chat();

        $this->mensaje($chat, 'in', 'necesito bulones de cabeza redonda', $hace_minutos + 5);
        $this->mensaje($chat, 'out', $texto_de_la_ia, $hace_minutos, [
            'ai_catalog_article_ids' => array_map(function ($articulo) {
                return (int) $articulo->id;
            }, $articulos),
        ]);

        return $chat;
    }

    /** La oferta real: el de 3 con stock y el de 3 1/2 sin stock. */
    protected function texto_de_la_oferta_real()
    {
        return 'Tengo el de 3 a $175,85. El 1/4 x 3 1/2 cabeza redonda figura a $199,27 pero sin stock.';
    }

    /** Cierra el chat con el entrante que el job va a contestar. */
    protected function ultimo_del_cliente(WhatsappChat $chat)
    {
        $this->mensaje($chat, 'in', 'dale, mandame 10 del de 3 1/2', 0);
    }

    /**
     * 🔴 CA1 — La secuencia real 713 a 733: la IA dice «sin stock» del 3 1/2 ($199,27), una persona contesta «tenemos cuantos necesitas», la clienta
     * manda «10 UNIDADES con sus tuercas.» y vuelve a pedir. La cabecera de SIN STOCK del payload lleva la salvedad; el artículo sigue en esa sección
     * (no se detecta nada): la decisión es del modelo con la consigna.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca1_con_una_persona_en_el_chat_la_cabecera_lleva_la_salvedad()
    {
        $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
        $this->mensaje($chat, 'in', '10 UNIDADES con sus tuercas.', 285);
        $this->persona($chat, 'tenemos cuantos necesitas', 280);
        $this->mensaje($chat, 'in', 'dale, mandame 10 del de 3 1/2', 0);

        $this->correr_job($chat);
        $payload = $this->texto_del_payload();

        $cabecera = rtrim(WhatsappTurnCatalogHelper::SOLD_OUT_HEADER, '.') . '; ' . self::SALVEDAD . '.';

        $this->assertStringContainsString($cabecera . "\n- BULON CABEZA REDONDA 1/4 X 3 1/2 | Precio: \$199,27 | Stock: 0 |", $payload, 'La cabecera lleva la salvedad. Salió: ' . $payload);
        $this->assertSame(1, substr_count($payload, 'SIN STOCK'), 'La cabecera viaja una sola vez.');
    }

    /**
     * 🔴 CA2 — Sin ninguna persona del comercio en el historial el payload es el de siempre: la cabecera de SIN STOCK es la de develop, sin salvedad.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca2_sin_persona_la_cabecera_es_la_de_siempre()
    {
        $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
        $this->mensaje($chat, 'in', '10 UNIDADES con sus tuercas.', 285);
        $this->mensaje($chat, 'in', 'dale, mandame 10 del de 3 1/2', 0);

        $this->correr_job($chat);
        $payload = $this->texto_del_payload();

        $this->assertStringContainsString(WhatsappTurnCatalogHelper::SOLD_OUT_HEADER . "\n- BULON CABEZA REDONDA 1/4 X 3 1/2 | Precio: \$199,27 | Stock: 0 |", $payload, 'La cabecera de develop, byte por byte.');
        $this->assertStringNotContainsString('salvo que una persona', $payload);
    }
}
