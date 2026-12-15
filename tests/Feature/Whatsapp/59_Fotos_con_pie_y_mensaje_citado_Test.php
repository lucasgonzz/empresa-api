<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261205, unidad U5 (problema F4, media) — el agente de clientes manda cada foto con su pie y
 * entiende cuando el cliente responde a una foto.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 112, 04/12/2026): el agente mandó cuatro fotos de cajas de herramientas. La primera
 * llevaba el texto como epígrafe; las otras tres salían MUDAS (`send_image(..., '')`) y su fila saliente quedaba con
 * `body ''`, que `build_messages_payload()` saltea: para el agente esas fotos no existían. El cliente contestó «este
 * cuál es?» citando una de las fotos (el «Responder» de WhatsApp) y el agente no supo a cuál se refería: el webhook no
 * leía `message.context.id` y no había dónde guardarlo.
 *
 * Contrato (PLAN §2, U5):
 *  - con 2 a 4 fotos, cada foto lleva su pie «NOMBRE — $ precio» (precio con el formato del catálogo del agente,
 *    `12.345,00`; sin precio, sólo el nombre): la primera, el texto del agente y debajo su pie; las otras, su pie solo.
 *    La fila saliente de cada foto extra guarda ese pie como `body` (así entra al historial del agente y la burbuja del
 *    chat muestra lo que vio el cliente). Con UNA sola foto nada cambia;
 *  - el webhook guarda `message.context.id` en `whatsapp_chat_messages.reply_to_wa_message_id` (columna nueva, string 128,
 *    nullable, sin FK) y el pedido al modelo antepone «[Responde a la foto que mandaste: <pie>]» (o «[Responde a tu
 *    mensaje: "…"]», o «[Responde a un mensaje anterior que no está en este historial]» si el wamid no se encuentra).
 *
 * Todo sin red real: el proveedor de IA, los embeddings y Kapso van con `Http::fake`. Molde: `40_Fotos_y_alternativas…` y
 * `35_Reacciones_al_agente…`.
 *
 * @group whatsapp
 */
class Fotos_con_pie_y_mensaje_citado_Test extends TestCase
{
    use DatabaseTransactions;

    /** Slug de la extensión que gatea los endpoints del módulo. */
    const SLUG = 'agentes_ia';

    /** Teléfono de un cliente final real. */
    const PHONE = '5493416040159';

    /** Otro cliente final (el chat sin cita). */
    const PHONE_B = '5493416040160';

    /** Secreto del webhook con el que se firman los payloads. */
    const SECRET = 'secreto-webhook-u5';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /**
     * Respuestas que va devolviendo el proveedor de IA, una por llamada (la última se repite).
     *
     * @var array<int,string>
     */
    protected $respuestas_de_la_ia = ['Respuesta del agente.'];

    /**
     * Cuerpos de los requests que viajaron al proveedor de IA, en orden.
     *
     * @var array<int,array>
     */
    protected $payloads_ia = [];

    /**
     * Cuerpos de los requests que viajaron a Kapso, en orden.
     *
     * @var array<int,array>
     */
    protected $payloads_kapso = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key' => null,
            'services.openai.api_key'    => 'clave-openai-de-prueba',
            'broadcasting.default'       => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio fotos con pie',
            'company_name' => 'Ferreteria fotos con pie',
            'email'        => 'fotos-con-pie-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        // Agente prendido y SIN demora de respuesta pendiente: el test corre el job a mano; con `ai_reply_delay_seconds`
        // el webhook sólo encola (Queue::fake) y no genera la respuesta adentro del request.
        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-u5',
            'phone_number_id'          => '5491100000059',
            'webhook_secret'           => self::SECRET,
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_reply_delay_seconds'   => 60,
            'ai_confirm_delay_seconds' => 120,
        ]);

        $extencion = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (! $extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => self::SLUG, 'name' => 'WhatsApp']);
        }

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');
    }

    // ── Utilidades (mismo molde que 40_Fotos_y_alternativas_del_agente_Test) ─────────────────────

    /**
     * Fake de TODAS las APIs externas, guardando los payloads de IA y de Kapso. Los embeddings de consulta son [1,0,0].
     *
     * @return void
     */
    protected function fakes_de_red()
    {
        $this->payloads_ia    = [];
        $this->payloads_kapso = [];

        Http::fake([
            'api.openai.com/*' => Http::response([
                'model' => 'text-embedding-3-small',
                'data'  => [['embedding' => [1.0, 0.0, 0.0]]],
                'usage' => ['prompt_tokens' => 7, 'total_tokens' => 7],
            ], 200),
            'api.deepseek.com/*' => function ($request) {
                $indice = count($this->payloads_ia);
                $this->payloads_ia[] = $request->data();

                $texto = $this->respuestas_de_la_ia[min($indice, count($this->respuestas_de_la_ia) - 1)];

                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => $texto]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            'api.kapso.ai/*' => function ($request) {
                $this->payloads_kapso[] = $request->data();

                return Http::response(['messages' => [['id' => 'wamid.U5-' . count($this->payloads_kapso)]]], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Crea un artículo del catálogo con su vector (coseno 0.05 contra la consulta [1,0,0]).
     *
     * @param  string  $nombre
     * @param  array  $extra
     * @return Article
     */
    protected function crear_articulo_u5($nombre, array $extra = [])
    {
        $article = Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 1000,
            'stock'       => 5,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
            'bar_code'    => null,
        ], $extra));

        DB::table('articles')->where('id', $article->id)->update(['embedding' => json_encode([0.05, sqrt(1 - 0.05 * 0.05), 0.0])]);

        return $article;
    }

    /**
     * Las cuatro cajas Wadfow SIN código de barras y CON imagen (13", 16", 19" y 24"; precio 20.000 + 100 por pulgada).
     *
     * @return array<int,Article>
     */
    protected function cajas_wadfow()
    {
        $cajas = [];

        foreach ([13, 16, 19, 24] as $pulgadas) {
            $caja = $this->crear_articulo_u5('CAJA DE HERRAMIENTAS WADFOW ' . $pulgadas . '"', ['final_price' => 20000 + $pulgadas * 100]);
            $caja->images()->create(['hosting_url' => 'https://img.test/wadfow' . $pulgadas . '.webp', 'first' => 0]);
            $cajas[] = $caja;
        }

        return $cajas;
    }

    /**
     * El pie de una caja tal como lo ve el cliente: «NOMBRE — $ precio» con el formato del catálogo del agente.
     *
     * @param  Article  $caja
     * @return string
     */
    protected function pie_de(Article $caja)
    {
        return $caja->name . ' — $ ' . number_format((float) $caja->final_price, 2, ',', '.');
    }

    /**
     * Chat real con un entrante sin responder (el job lo contesta).
     *
     * @param  string  $mensaje
     * @param  string  $telefono
     * @return WhatsappChat
     */
    protected function chat_con_entrante($mensaje, $telefono = self::PHONE)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => $telefono,
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        $this->entrante($chat, $mensaje);

        return $chat;
    }

    /**
     * Agrega un entrante del cliente y deja vigente el token del debounce.
     *
     * @param  WhatsappChat  $chat
     * @param  string  $mensaje
     * @return void
     */
    protected function entrante(WhatsappChat $chat, $mensaje)
    {
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => $mensaje,
        ]);

        $chat->update(['last_inbound_at' => now()]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * Corre el job que genera la respuesta, igual que lo haría la cola.
     *
     * @param  WhatsappChat  $chat
     * @return void
     */
    protected function correr_job(WhatsappChat $chat)
    {
        config(['services.deepseek.api_key' => 'clave-de-prueba']);

        $token = (int) WhatsappChat::find($chat->id)->ai_schedule_token;

        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));
    }

    /**
     * La última respuesta saliente del agente.
     *
     * @param  WhatsappChat  $chat
     * @return WhatsappChatMessage|null
     */
    protected function ultima_saliente(WhatsappChat $chat)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderByDesc('id')->first();
    }

    /**
     * Manda la respuesta pendiente por el camino de producción.
     *
     * @param  WhatsappChat  $chat
     * @return string
     */
    protected function enviar_pendiente(WhatsappChat $chat)
    {
        $mensaje = $this->ultima_saliente($chat);
        $this->assertNotNull($mensaje, 'Tendría que haber una respuesta pendiente para enviar.');

        return WhatsappChatHelper::send_pending_ai_message($mensaje, WhatsappChat::find($chat->id), $this->config->fresh());
    }

    /**
     * Requests de imagen que salieron a Kapso, en orden.
     *
     * @return array<int,array>
     */
    protected function imagenes_a_kapso()
    {
        $imagenes = [];

        foreach ($this->payloads_kapso as $payload) {
            if (isset($payload['type']) && $payload['type'] === 'image') {
                $imagenes[] = $payload;
            }
        }

        return $imagenes;
    }

    /**
     * Aplana un valor a texto plano (todos sus strings), para comparar sin depender del escapado JSON de las comillas.
     *
     * @param  mixed  $valor
     * @return string
     */
    protected function aplanar($valor)
    {
        if (is_array($valor)) {
            $partes = [];

            foreach ($valor as $hijo) {
                $partes[] = $this->aplanar($hijo);
            }

            return implode("\n", $partes);
        }

        return is_scalar($valor) ? (string) $valor : '';
    }

    /**
     * Postea un entrante de texto firmado como Kapso, con o sin cita (`message.context.id`, la forma de Meta Cloud API).
     *
     * @param  string  $texto
     * @param  string  $wamid  Id del mensaje entrante.
     * @param  string|null  $cita  wamid del mensaje que el cliente está respondiendo; null = sin cita.
     * @param  string  $desde  Teléfono del cliente.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function postear_entrante($texto, $wamid, $cita = null, $desde = self::PHONE)
    {
        $mensaje = ['id' => $wamid, 'from' => $desde, 'timestamp' => '1764900000', 'type' => 'text', 'text' => ['body' => $texto]];

        if (! is_null($cita)) {
            $mensaje['context'] = ['from' => '5491100000059', 'id' => $cita];
        }

        $payload = [
            'message'      => $mensaje,
            'conversation' => ['phone_number' => '+' . $desde, 'phone_number_id' => '5491100000059'],
        ];

        return $this->postJson('api/whatsapp-bot/webhook', $payload, [
            'X-Webhook-Event'   => 'whatsapp.message.received',
            'X-Kapso-Signature' => hash_hmac('sha256', json_encode($payload), self::SECRET),
        ]);
    }

    /**
     * Arma la charla previa a la cita: el cliente pidió las fotos y el agente se las mandó (el texto y una fila por foto,
     * con el pie como cuerpo y el wamid con el que Kapso la aceptó).
     *
     * @param  WhatsappChat  $chat
     * @param  array<int,Article>  $cajas
     * @return array<int,string>  wamid de cada foto, en el orden de las cajas.
     */
    protected function charla_con_las_fotos_enviadas(WhatsappChat $chat, array $cajas)
    {
        $wamids = [];

        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id, 'direction' => 'out', 'source' => 'ia', 'body' => 'Te paso las fotos.',
            'wa_message_id' => 'wamid.U5-TEXTO', 'delivery_status' => 'entregado', 'ai_status' => 'enviado',
        ]);

        foreach ($cajas as $indice => $caja) {
            $wamids[$indice] = 'wamid.U5-FOTO-' . $caja->id;

            WhatsappChatMessage::create([
                'whatsapp_chat_id' => $chat->id, 'direction' => 'out', 'source' => 'ia', 'body' => $this->pie_de($caja),
                'media_type' => 'image', 'media_url' => 'https://img.test/wadfow' . (13 + $indice * 3) . '.webp',
                'wa_message_id' => $wamids[$indice], 'delivery_status' => 'entregado', 'ai_status' => 'enviado',
            ]);
        }

        return $wamids;
    }

    // ── CA15 y CA16: las fotos con su pie ────────────────────────────────────────────────────────

    /**
     * 🔴 CA15 (el caso real): respuesta con las cuatro fotos en un chat real → cuatro imágenes a Kapso; la primera lleva el
     * texto y debajo el pie de la caja de 13; las otras tres, su pie «NOMBRE — $ precio» (precio con dos decimales); y las
     * tres filas salientes extra guardan ese pie como `body` (entran al historial del agente).
     *
     * @test
     */
    public function cuatro_fotos_con_pie()
    {
        Queue::fake();
        $this->fakes_de_red();

        $cajas = $this->cajas_wadfow();

        $this->respuestas_de_la_ia = [
            'Tengo cajas de herramientas Wadfow de 13, 16, 19 y 24 pulgadas.',
            "Te paso las fotos.\n[FOTO:art" . $cajas[0]->id . "]\n[FOTO:art" . $cajas[1]->id . "]\n[FOTO:art" . $cajas[2]->id . "]\n[FOTO:art" . $cajas[3]->id . ']',
        ];

        $chat = $this->chat_con_entrante('Hola, tenés cajas de herramientas?');
        $this->correr_job($chat);
        $this->enviar_pendiente($chat);

        $this->entrante($chat, '¿me pasás la foto?');
        $this->correr_job($chat);
        $this->enviar_pendiente($chat);

        $imagenes = $this->imagenes_a_kapso();

        $this->assertCount(4, $imagenes, 'Salen cuatro imágenes a Kapso.');

        $pies = [];

        foreach ($cajas as $caja) {
            $pies[] = $this->pie_de($caja);
        }

        $this->assertSame("Te paso las fotos.\n\n" . $pies[0], isset($imagenes[0]['image']['caption']) ? $imagenes[0]['image']['caption'] : '', 'La primera foto: el texto y debajo su pie.');

        foreach ([1, 2, 3] as $i) {
            $this->assertSame($pies[$i], isset($imagenes[$i]['image']['caption']) ? $imagenes[$i]['image']['caption'] : '', 'La foto ' . ($i + 1) . ' lleva su pie.');
        }

        // Las tres filas extra guardan su pie: es lo que ve el agente en el historial y la burbuja del chat.
        $filas = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where('direction', 'out')
            ->where('media_type', 'image')
            ->orderBy('id')
            ->get();

        $this->assertCount(4, $filas);

        foreach ([1, 2, 3] as $i) {
            $this->assertSame($pies[$i], (string) $filas[$i]->body, 'La fila de la foto ' . ($i + 1) . ' guarda su pie como cuerpo.');
        }
    }

    /**
     * CA16 (guardián: verde hoy y después): con UNA sola foto el caption es el texto entero del agente, sin ningún pie
     * agregado.
     *
     * @test
     */
    public function una_foto_queda_como_hoy()
    {
        Queue::fake();
        $this->fakes_de_red();

        $cajas = $this->cajas_wadfow();

        $this->respuestas_de_la_ia = ["Te paso la foto.\n[FOTO:art" . $cajas[0]->id . ']'];

        $chat = $this->chat_con_entrante('Hola, pasame la foto de la caja de 13');
        $this->correr_job($chat);
        $this->enviar_pendiente($chat);

        $imagenes = $this->imagenes_a_kapso();

        $this->assertCount(1, $imagenes, 'Sale una sola imagen.');
        $this->assertSame('Te paso la foto.', $imagenes[0]['image']['caption'], 'Una foto sola: el texto entero, sin pie.');
    }

    // ── CA17 y CA18: el mensaje citado ───────────────────────────────────────────────────────────

    /**
     * 🔴 CA17 (el caso real): el cliente responde a la foto de la caja de 19 («este cual es?»). El webhook guarda el wamid
     * citado en `reply_to_wa_message_id` y el pedido al modelo trae «[Responde a la foto que mandaste: <pie 19>] este cual
     * es?», para que sepa de qué foto habla.
     *
     * @test
     */
    public function la_cita_llega_al_modelo()
    {
        Queue::fake();
        $this->fakes_de_red();

        $cajas = $this->cajas_wadfow();

        $chat = $this->chat_con_entrante('Pasame las fotos de las cajas');
        $wamids = $this->charla_con_las_fotos_enviadas($chat, $cajas);

        $this->postear_entrante('este cual es?', 'wamid.U5-IN-CITA', $wamids[2])->assertStatus(200);

        $entrante = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('wa_message_id', 'wamid.U5-IN-CITA')->first();

        $this->assertNotNull($entrante, 'El webhook guardó el entrante.');
        $this->assertSame($wamids[2], $entrante->reply_to_wa_message_id, 'Guarda el wamid del mensaje que el cliente está respondiendo.');

        $this->respuestas_de_la_ia = ['Es la caja de 19 pulgadas.'];
        $this->correr_job($chat);

        $this->assertNotEmpty($this->payloads_ia, 'El agente le preguntó al modelo.');

        $pedido = $this->aplanar($this->payloads_ia[count($this->payloads_ia) - 1]['messages']);

        $this->assertStringContainsString('[Responde a la foto que mandaste: ' . $this->pie_de($cajas[2]) . '] este cual es?', $pedido);
    }

    /**
     * CA18: la cita a un wamid que no está en el chat se dice («[Responde a un mensaje anterior que no está en este
     * historial]»); un entrante SIN `context` llega al modelo exactamente como hoy (sin ningún «[Responde a…]»).
     *
     * @test
     */
    public function cita_desconocida_y_sin_cita()
    {
        Queue::fake();
        $this->fakes_de_red();

        // Con cita a un mensaje que el chat no tiene.
        $chat_a = $this->chat_con_entrante('Hola', self::PHONE);

        $this->postear_entrante('y este?', 'wamid.U5-IN-DESCONOCIDA', 'wamid.U5-NO-EXISTE', self::PHONE)->assertStatus(200);
        $this->correr_job($chat_a);

        $this->assertCount(1, $this->payloads_ia);

        $pedido_a = $this->aplanar($this->payloads_ia[0]['messages']);

        $this->assertStringContainsString('[Responde a un mensaje anterior que no está en este historial] y este?', $pedido_a);

        // Sin cita: el contenido es el de siempre.
        $chat_b = $this->chat_con_entrante('Hola', self::PHONE_B);

        $this->postear_entrante('y este?', 'wamid.U5-IN-SIN-CITA', null, self::PHONE_B)->assertStatus(200);
        $this->correr_job($chat_b);

        $this->assertCount(2, $this->payloads_ia);

        $pedido_b = $this->aplanar($this->payloads_ia[1]['messages']);

        $this->assertStringContainsString('y este?', $pedido_b);
        $this->assertStringNotContainsString('[Responde a', $pedido_b, 'Sin `context` el mensaje llega sin ninguna cita.');

        $fila = WhatsappChatMessage::where('wa_message_id', 'wamid.U5-IN-SIN-CITA')->first();

        $this->assertNotNull($fila);
        $this->assertNull($fila->reply_to_wa_message_id);
    }

    // ── CA19: la migración ───────────────────────────────────────────────────────────────────────

    /**
     * CA19: la migración crea `whatsapp_chat_messages.reply_to_wa_message_id` (string de 128, nullable, sin default).
     *
     * @test
     */
    public function la_columna_existe()
    {
        $this->assertTrue(Schema::hasColumn('whatsapp_chat_messages', 'reply_to_wa_message_id'), 'Falta la columna reply_to_wa_message_id (corré las migraciones en la base de testing).');

        $columna = DB::select("SHOW COLUMNS FROM whatsapp_chat_messages LIKE 'reply_to_wa_message_id'");

        $this->assertCount(1, $columna);
        $this->assertSame('YES', $columna[0]->Null, 'Nullable: los mensajes de antes no tienen cita.');
        $this->assertSame('varchar(191)', strtolower($columna[0]->Type), 'Ensanchada a 191 por la misión wamid-largo-chat-whatsapp.');
    }
}
