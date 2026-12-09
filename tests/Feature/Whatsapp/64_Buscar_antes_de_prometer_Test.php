<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261209, unidad 64 (J6) — el agente de clientes busca ANTES de prometer «lo verifico y le confirmo».
 *
 * 🔴 EL CASO REAL (Truvari msj 461 y Ferre Total msj 518): el cliente pidió un producto que no estaba en el catálogo del turno y
 * el agente contestó «permítame verificarlo y en la brevedad le confirmo…». El agente no tiene herramientas: no hay un «después»
 * en el que verifique. La red de seguridad (`promises_consulta`) exigía «y TE confirmo», así que «le confirmo» ni siquiera dejaba
 * el chat marcado para que una persona lo retome.
 *
 * Contrato (CA13, CA14 del PLAN):
 *  - marca nueva `[BUSCAR:<producto>]` (hasta 3 por respuesta): el sistema busca cada término y vuelve a llamar al modelo con un
 *    bloque «Resultado de la búsqueda»; el mensaje que sale es el de la segunda llamada y nunca lleva `[BUSCAR`; si la segunda vuelve
 *    a pedir `[BUSCAR]` no hay tercera búsqueda;
 *  - una respuesta que promete consultar sin pedir búsqueda tiene UN reintento con nota; si sigue prometiendo, el chat queda con
 *    `follow_up = 'consulta'` y el texto termina con «Quedó anotado para confirmártelo por este chat.»;
 *  - `promises_consulta` reconoce «le confirmo» y «permítame verificarlo».
 *
 * Nada sale a la red: el modelo es un Http::fake con una secuencia de respuestas. PHP 7.4.
 */
class Test64_Buscar_antes_de_prometer_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Frase que el sistema agrega cuando el texto final sigue prometiendo y no lo dice. */
    const FRASE_DE_ANOTADO = 'Quedó anotado para confirmártelo por este chat.';

    /** La promesa de Truvari (msj 461). */
    const PROMESA = 'Respecto de la caja DV Cabernet Malbec, permítame verificarlo y en la brevedad le confirmo la disponibilidad.';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var array<int, string> Lo que contesta el modelo, llamada por llamada (la última se repite). */
    protected $respuestas = [];

    /** @var array<int, array> Los cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 64',
            'company_name' => 'Pileteria 64',
            'email'        => 'whatsapp-64-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-64',
            'phone_number_id'          => '5491100000064',
            'webhook_secret'           => 'secreto-64',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        // El artículo que la búsqueda tiene que encontrar (con vector: la consulta falsa [1,0,0] lo trae por cualquier término).
        $articulo = Article::create([
            'name'        => 'Limpiafondo rígido 8 ruedas Vulcano',
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 120000,
            'stock'       => 4,
            'slug'        => Str::slug('Limpiafondo rígido 8 ruedas Vulcano') . '-' . uniqid(),
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(['embedding' => json_encode([0.9, sqrt(1 - 0.81), 0.0])]);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $indice = count($this->payloads);

                $this->payloads[] = $request->data();

                $texto = $this->respuestas[min($indice, count($this->respuestas) - 1)];

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => $texto]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Chat nuevo con un mensaje entrante sin responder.
     *
     * @param  string  $texto
     * @return WhatsappChat
     */
    protected function chat_con($texto)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $texto]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        return $chat;
    }

    /**
     * Corre el job con las respuestas del modelo dadas y devuelve la respuesta guardada.
     *
     * @param  WhatsappChat  $chat
     * @param  array<int, string>  $respuestas
     * @return WhatsappChatMessage
     */
    protected function correr_job(WhatsappChat $chat, array $respuestas)
    {
        $this->respuestas = $respuestas;
        $this->payloads   = [];

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * Los mensajes (sin el `system`) de un cuerpo enviado al modelo, aplanados a texto.
     *
     * @param  array  $payload
     * @return string
     */
    protected function mensajes_como_texto(array $payload)
    {
        return json_encode($payload['messages'], JSON_UNESCAPED_UNICODE);
    }

    /**
     * 🔴 CA13: el modelo contesta «…no tengo el dato.\n[BUSCAR:limpiafondo rígido 8 ruedas]» → hay DOS llamadas; la segunda trae el
     * bloque «Resultado de la búsqueda» con «Limpiafondo rígido 8 ruedas Vulcano»; el mensaje enviado es el de la segunda llamada y
     * no tiene `[BUSCAR`; el prompt le enseñó la marca al modelo. Hoy la marca viaja al cliente y hay una sola llamada.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca13_buscar_vuelve_a_llamar_con_el_resultado_y_la_marca_no_llega_al_cliente()
    {
        $mensaje = $this->correr_job(
            $this->chat_con('Hola, ¿tienen el limpiafondo rígido de 8 ruedas?'),
            [
                "Del limpiafondo rígido de 8 ruedas no tengo el dato.\n[BUSCAR:limpiafondo rígido 8 ruedas]",
                'Sí, tenemos el Limpiafondo rígido 8 ruedas Vulcano, con stock.',
            ]
        );

        $this->assertNotFalse(strpos((string) $this->payloads[0]['system'], '[BUSCAR:'), 'El prompt le enseña la marca [BUSCAR:<producto>] al modelo.');

        $this->assertCount(2, $this->payloads, 'Una llamada para pedir la búsqueda y otra con el resultado.');

        $segunda = $this->mensajes_como_texto($this->payloads[1]);

        $this->assertFalse(strpos($this->mensajes_como_texto($this->payloads[0]), 'Resultado de la búsqueda'), 'La primera llamada no trae resultado de búsqueda.');
        $this->assertNotFalse(strpos($segunda, 'Resultado de la búsqueda'), 'La segunda trae el bloque «Resultado de la búsqueda».');
        $this->assertNotFalse(strpos($segunda, 'Limpiafondo rígido 8 ruedas Vulcano'), 'Y el artículo que encontró.');

        $this->assertSame('Sí, tenemos el Limpiafondo rígido 8 ruedas Vulcano, con stock.', $mensaje->body, 'El mensaje enviado es el de la segunda llamada.');
        $this->assertFalse(strpos((string) $mensaje->body, '[BUSCAR'), 'La marca nunca llega al cliente.');
    }

    /**
     * 🔴 CA13 (tope): si la segunda llamada vuelve a pedir `[BUSCAR]`, no hay tercera búsqueda: son dos llamadas y la marca se saca
     * del texto que sale. Hoy la marca viaja al cliente y hay una sola llamada.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca13_si_la_segunda_vuelve_a_pedir_buscar_no_hay_tercera_busqueda()
    {
        $mensaje = $this->correr_job(
            $this->chat_con('Hola, ¿tienen el limpiafondo rígido de 8 ruedas?'),
            [
                "No tengo el dato.\n[BUSCAR:limpiafondo rígido 8 ruedas]",
                "Sigo sin verlo.\n[BUSCAR:limpiafondo de 8 ruedas otra marca]",
            ]
        );

        $this->assertCount(2, $this->payloads, 'No hay una tercera llamada por una tercera búsqueda.');
        $this->assertFalse(strpos((string) $mensaje->body, '[BUSCAR'), 'La marca se saca del texto que sale. Salió: «' . $mensaje->body . '»');
        $this->assertSame('Sigo sin verlo.', $mensaje->body);
    }

    /**
     * 🔴 CA14 (reintento): el modelo promete «permítame verificarlo y en la brevedad le confirmo» sin pedir búsqueda → UN reintento con
     * nota; sale la segunda respuesta (con su `[CONSULTA:…]` ya sacado) y el chat queda con `follow_up = consulta`. Hoy no hay
     * reintento: la promesa sale tal cual y el chat no queda marcado.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca14_una_promesa_de_verificar_tiene_un_reintento_y_deja_el_chat_en_consulta()
    {
        $mensaje = $this->correr_job(
            $this->chat_con('Buenas, ¿tienen la caja DV Cabernet Malbec?'),
            [
                self::PROMESA,
                'No la encuentro cargada. ' . self::FRASE_DE_ANOTADO . "\n[CONSULTA:DV Cabernet Malbec]",
            ]
        );

        $this->assertCount(2, $this->payloads, 'Un reintento con nota, no más.');
        $this->assertSame('No la encuentro cargada. ' . self::FRASE_DE_ANOTADO, $mensaje->body, 'Sale la segunda respuesta, sin la marca.');
        $this->assertSame('consulta', $mensaje->ai_follow_up);
    }

    /**
     * 🔴 CA14 (promete de nuevo): si la segunda respuesta VUELVE a prometer sin marca, igual hay un solo reintento, el chat queda con
     * `follow_up = consulta` y el texto termina con «Quedó anotado para confirmártelo por este chat.». Hoy no se agrega nada.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca14_si_sigue_prometiendo_el_chat_queda_anotado_y_el_texto_lo_dice()
    {
        $mensaje = $this->correr_job(
            $this->chat_con('Buenas, ¿tienen la caja DV Cabernet Malbec?'),
            [self::PROMESA, 'Permítame verificarlo y le confirmo en breve.']
        );

        $this->assertCount(2, $this->payloads, 'Un solo reintento.');
        $this->assertSame('consulta', $mensaje->ai_follow_up, 'El chat queda para que una persona lo retome.');
        $this->assertSame(self::FRASE_DE_ANOTADO, mb_substr((string) $mensaje->body, -mb_strlen(self::FRASE_DE_ANOTADO)), 'El texto termina diciéndolo. Salió: «' . $mensaje->body . '»');
    }

    /**
     * 🔴 CA14 (detector): `promises_consulta` reconoce «le confirmo» y «permítame verificarlo»; y sigue sin marcar un ofrecimiento
     * condicional ni un agradecimiento. Hoy el patrón exige «y TE confirmo».
     *
     * @group whatsapp
     * @test
     */
    public function test_ca14_promises_consulta_reconoce_le_confirmo_y_permitame_verificarlo()
    {
        $metodo = new \ReflectionMethod(WhatsappBotAiService::class, 'promises_consulta');
        $metodo->setAccessible(true);

        $servicio = new WhatsappBotAiService();

        foreach ([
            self::PROMESA,
            'Permítame verificarlo y le confirmo en breve.',
            'Lo consulto y le confirmo.',
            'Déjeme consultarlo y les confirmo la disponibilidad.',
        ] as $promesa) {
            $this->assertTrue($metodo->invoke($servicio, $promesa), 'Tiene que prometer: ' . $promesa);
        }

        foreach ([
            'Si querés, lo consulto y te confirmo.',
            'De nada, cualquier cosa avisame.',
            'Tenemos stock y el precio es $120.000.',
        ] as $no_promete) {
            $this->assertFalse($metodo->invoke($servicio, $no_promete), 'No tiene que prometer: ' . $no_promete);
        }

        // Lo que ya reconocía (con «te») sigue igual.
        $this->assertTrue($metodo->invoke($servicio, 'Lo consulto y te confirmo.'));
    }
}
