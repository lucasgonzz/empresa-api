<?php

namespace Tests\Feature\Whatsapp;

use App\Models\AiTokenUsage;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * El proveedor y el modelo del bot de WhatsApp.
 *
 * 🔴 CAMBIO DE CONTRATO — 30/9/2026, misión `modelos-ia-por-cliente`, DECISIÓN DE LUCAS: "el
 * WhatsApp tiene su propio modelo, por defecto DeepSeek, separado del asistente".
 *
 * Lo que este archivo afirmaba ANTES (misión proveedores-ia-deepseek, 22/9/2026): el bot SEGUÍA al
 * proveedor del asistente del dueño (`users.agente_proveedor`) con el modelo GENERAL de ese
 * proveedor (`services.<proveedor>.model`, vía ProveedorIaHelper::modelo_general()). Con el dueño en
 * DeepSeek iba a `services.deepseek.model`; con el dueño en Anthropic iba a Anthropic aunque hubiera
 * clave de DeepSeek.
 *
 * Por qué cambió: Lucas pidió elegir desde el admin, por cliente, el modelo de cuatro tareas por
 * separado (asistente, WhatsApp a clientes, verificación de imágenes, importación de Excel), con
 * todo en DeepSeek por defecto. El bot ahora sigue a `users.ia_modelo_whatsapp` (ModelosIaHelper):
 * null = DeepSeek Flash (`services.deepseek.model_agil`), sin importar dónde esté el asistente.
 * Los tres primeros tests se reescribieron con ese contrato y se sumó uno que cubre, por el camino
 * nuevo, lo que cubría "el dueño en Anthropic": elegir Claude para el WhatsApp.
 *
 * Lo que NO cambió (los dos últimos tests, intactos): sin clave de DeepSeek el bot cae a Anthropic
 * con `services.anthropic.model`, el mismo modelo que usaba antes —así la producción sin
 * DEEPSEEK_API_KEY no cambia—; y sin clave de ningún proveedor no sale a la red.
 *
 * Siembra copiada de `5_Tokens_agente_Test`: esa suite ya documenta que una respuesta del agente
 * son DOS filas (la del proveedor y la del embedding del RAG en OpenAI); acá las aserciones filtran
 * por proceso, así que el RAG no molesta.
 *
 * 🔴 Ningún test sale a la red: Http::fake con los tres hosts y el `'*'` de red de seguridad.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types,
 * promoción de constructor, readonly, enum ni #[...].
 */
class Proveedor_del_bot_Test extends TestCase
{
    use DatabaseTransactions;

    /** La URL exacta del endpoint compatible con Anthropic de DeepSeek. */
    const URL_DEEPSEEK = 'https://api.deepseek.com/anthropic/v1/messages';

    /** La URL de siempre de Anthropic. */
    const URL_ANTHROPIC = 'https://api.anthropic.com/v1/messages';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var WhatsappChat */
    protected $chat;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca las claves reales del .env.testing: claves de prueba y modelos inventados.
        config([
            'services.anthropic.api_key' => 'clave-anthropic-de-prueba',
            'services.anthropic.model'   => 'claude-general-test',
            'services.anthropic.model_equilibrado' => 'claude-sonnet-test',
            'services.deepseek.api_key'  => 'clave-deepseek-de-prueba',
            'services.deepseek.model'    => 'deepseek-general-test',
            'services.deepseek.model_agil'     => 'deepseek-flash-test',
            'services.deepseek.model_profundo' => 'deepseek-pro-test',
            'services.openai.api_key'    => null,
        ]);
        // WhatsappChatUpdated es ShouldBroadcastNow: sin esto los tests pegan en Pusher de verdad.
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp P23',
            'company_name' => 'Ferreteria P23',
            'email'        => 'whatsapp-p23-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'         => $this->comercio->id,
            'kapso_api_key'   => 'kapso-p23',
            'phone_number_id' => '5491100000023',
            'webhook_secret'  => 'secreto-p23',
            'is_active'       => true,
        ]);

        $this->chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '5493416002323',
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $this->chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => '¿Tenés tornillos de 3 pulgadas?',
        ]);
    }

    /**
     * Stubs de red para los tres hosts. El `'*'` final evita que una request sin stub salga.
     *
     * @param  string  $texto  Lo que contestan los dos proveedores de chat.
     * @return void
     */
    protected function fakes_de_red($texto)
    {
        $respuesta = [
            'model'   => 'lo-que-diga-el-proveedor',
            'content' => [['type' => 'text', 'text' => $texto]],
            'usage'   => ['input_tokens' => 321, 'output_tokens' => 45],
        ];

        Http::fake([
            'api.openai.com/*' => Http::response([
                'model' => 'text-embedding-3-small',
                'data'  => [['embedding' => [1.0, 0.0, 0.0]]],
                'usage' => ['prompt_tokens' => 42, 'total_tokens' => 42],
            ], 200),
            'api.deepseek.com/*'  => Http::response($respuesta, 200),
            'api.anthropic.com/*' => Http::response($respuesta, 200),
            '*'                   => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Deja al dueño con el proveedor dado, guardado en la base (el bot lo lee por la config y
     * por el user_id del chat).
     *
     * @param  string  $proveedor
     * @param  string  $pensamiento
     * @return void
     */
    protected function dueno_en($proveedor, $pensamiento = 'agil')
    {
        $this->comercio->agente_proveedor = $proveedor;
        $this->comercio->agente_pensamiento = $pensamiento;
        $this->comercio->save();

        /* La config del bot ya puede tener cargada la relación `user`: se refresca para que vea el cambio. */
        $this->config = $this->config->fresh();
    }

    /**
     * El request de chat que salió (el que NO fue al embedding), decodificado: `[url, headers, body]`.
     *
     * @return array{0: string, 1: array, 2: array}
     */
    protected function el_request_de_chat()
    {
        $capturado = null;

        Http::assertSent(function ($request) use (&$capturado) {
            if (strpos($request->url(), 'api.openai.com') !== false) {

                return false;
            }

            $capturado = $request;

            return true;
        });

        $this->assertNotNull($capturado, 'Tendría que haber salido un request al proveedor de chat.');

        return [$capturado->url(), $capturado->headers(), json_decode($capturado->body(), true)];
    }

    /**
     * Filas de consumo del comercio del test, solo las del proceso dado.
     *
     * @param  string  $proceso
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function consumos($proceso)
    {
        return AiTokenUsage::where('user_id', $this->comercio->id)->where('proceso', $proceso)->orderBy('id')->get();
    }

    /**
     * Contrato nuevo (30/9/2026): sin elección propia (`ia_modelo_whatsapp` null) el bot va a DeepSeek
     * FLASH (`services.deepseek.model_agil`) con el thinking apagado. Antes iba al modelo GENERAL del
     * proveedor del asistente (ver el docblock de la clase).
     *
     * @group whatsapp
     * @test
     */
    public function la_respuesta_del_bot_sin_eleccion_propia_va_a_deepseek_flash_aunque_el_asistente_este_en_pro()
    {
        $this->fakes_de_red('Sí, tenemos tornillos.');
        /* El asistente en Pro a propósito: el bot tiene su propio modelo y no hereda la variante. */
        $this->dueno_en('deepseek', 'profundo');

        $texto = (new WhatsappBotAiService())->generate_response($this->chat, $this->config);

        $this->assertEquals('Sí, tenemos tornillos.', $texto);

        list($url, $headers, $body) = $this->el_request_de_chat();

        $this->assertEquals(self::URL_DEEPSEEK, $url);
        $this->assertEquals(['Bearer clave-deepseek-de-prueba'], $headers['Authorization'], 'La clave del header es la de DeepSeek.');
        $this->assertEquals(config('services.deepseek.model_agil'), $body['model'], 'Sin elección propia, el bot va a DeepSeek Flash, no al Pro del asistente.');
        $this->assertEquals('disabled', $body['thinking']['type'], 'Las respuestas del bot son cortas y baratas: el thinking va apagado.');
        $this->assertEquals(500, $body['max_tokens'], 'Con el thinking apagado el techo de salida es el de siempre.');

        $filas = $this->consumos('whatsapp_respuesta');

        $this->assertCount(1, $filas);
        $this->assertEquals('deepseek', $filas[0]->proveedor, 'El gasto se registra con el proveedor que contestó.');
        $this->assertEquals(config('services.deepseek.model_agil'), $filas[0]->modelo);
        $this->assertEquals(321, (int) $filas[0]->input_tokens);
        $this->assertEquals(45, (int) $filas[0]->output_tokens);
    }

    /**
     * `generate_summary()` no recibe la config: resuelve al dueño por el `user_id` del chat, y tiene
     * que llegar al mismo modelo que la respuesta (DeepSeek Flash sin elección propia).
     *
     * @group whatsapp
     * @test
     */
    public function el_resumen_sin_eleccion_propia_va_a_deepseek_flash()
    {
        $this->fakes_de_red('El cliente preguntó por tornillos.');
        $this->dueno_en('deepseek');

        $texto = (new WhatsappBotAiService())->generate_summary($this->chat);

        $this->assertEquals('El cliente preguntó por tornillos.', $texto);

        list($url, $headers, $body) = $this->el_request_de_chat();

        $this->assertEquals(self::URL_DEEPSEEK, $url);
        $this->assertEquals(['Bearer clave-deepseek-de-prueba'], $headers['Authorization']);
        $this->assertEquals(config('services.deepseek.model_agil'), $body['model']);
        $this->assertEquals('disabled', $body['thinking']['type']);

        $filas = $this->consumos('whatsapp_resumen');

        $this->assertCount(1, $filas);
        $this->assertEquals('deepseek', $filas[0]->proveedor);
        $this->assertEquals(config('services.deepseek.model_agil'), $filas[0]->modelo);
    }

    /**
     * Contrato nuevo (30/9/2026): el bot NO sigue al asistente. Con el asistente del dueño en Claude
     * y las dos claves cargadas, un bot sin elección propia igual va a DeepSeek Flash. Antes iba a
     * Anthropic con el modelo general (ver el docblock de la clase).
     *
     * @group whatsapp
     * @test
     */
    public function con_el_asistente_en_claude_el_bot_sin_eleccion_propia_igual_va_a_deepseek()
    {
        $this->fakes_de_red('Por DeepSeek.');
        $this->dueno_en('anthropic');

        $texto = (new WhatsappBotAiService())->generate_response($this->chat, $this->config);

        $this->assertEquals('Por DeepSeek.', $texto);

        list($url, $headers, $body) = $this->el_request_de_chat();

        $this->assertEquals(self::URL_DEEPSEEK, $url, 'El asistente en Claude no arrastra al bot: el bot tiene su propio modelo.');
        $this->assertEquals(['Bearer clave-deepseek-de-prueba'], $headers['Authorization']);
        $this->assertEquals(config('services.deepseek.model_agil'), $body['model']);
        $this->assertEquals('disabled', $body['thinking']['type']);

        $filas = $this->consumos('whatsapp_respuesta');

        $this->assertCount(1, $filas);
        $this->assertEquals('deepseek', $filas[0]->proveedor);

        /* El resumen, por el mismo camino. */
        $resumen = (new WhatsappBotAiService())->generate_summary($this->chat);

        $this->assertEquals('Por DeepSeek.', $resumen);

        $filas_resumen = $this->consumos('whatsapp_resumen');

        $this->assertCount(1, $filas_resumen);
        $this->assertEquals('deepseek', $filas_resumen[0]->proveedor);

        Http::assertNotSent(function ($request) {
            return strpos($request->url(), 'api.anthropic.com') !== false;
        });
    }

    /**
     * Lo que antes cubría "el dueño en Anthropic", por el camino nuevo: con el WhatsApp guardado en la opción
     * VIEJA `claude_sonnet` el bot corre DeepSeek Flash (la opción se normaliza al leer; misión
     * producto-sin-anthropic, 8/12/2026): URL de DeepSeek, `model_agil`, thinking apagado, y las filas dicen
     * `deepseek`. Nunca sale un pedido a Anthropic.
     *
     * @group whatsapp
     * @test
     */
    public function con_el_whatsapp_guardado_en_claude_sonnet_el_bot_corre_deepseek_flash()
    {
        $this->fakes_de_red('Por DeepSeek.');
        $this->dueno_en('anthropic');

        DB::table('users')->where('id', $this->comercio->id)->update(['ia_modelo_whatsapp' => 'claude_sonnet']);
        $this->config = $this->config->fresh();

        $texto = (new WhatsappBotAiService())->generate_response($this->chat, $this->config);

        $this->assertEquals('Por DeepSeek.', $texto);

        list($url, $headers, $body) = $this->el_request_de_chat();

        $this->assertEquals(self::URL_DEEPSEEK, $url);
        $this->assertEquals(['Bearer clave-deepseek-de-prueba'], $headers['Authorization']);
        $this->assertEquals(config('services.deepseek.model_agil'), $body['model'], 'claude_sonnet es DeepSeek Flash.');
        $this->assertEquals('disabled', $body['thinking']['type']);
        $this->assertEquals(500, $body['max_tokens']);

        $filas = $this->consumos('whatsapp_respuesta');

        $this->assertCount(1, $filas);
        $this->assertEquals('deepseek', $filas[0]->proveedor);
        $this->assertEquals(config('services.deepseek.model_agil'), $filas[0]->modelo);

        /* El resumen, por el mismo camino. */
        $resumen = (new WhatsappBotAiService())->generate_summary($this->chat);

        $this->assertEquals('Por DeepSeek.', $resumen);

        $filas_resumen = $this->consumos('whatsapp_resumen');

        $this->assertCount(1, $filas_resumen);
        $this->assertEquals('deepseek', $filas_resumen[0]->proveedor);
        $this->assertEquals(config('services.deepseek.model_agil'), $filas_resumen[0]->modelo);

        Http::assertNotSent(function ($request) {
            return strpos($request->url(), 'anthropic.com') !== false;
        });
    }

    /**
     * Sin la clave de DeepSeek (aunque haya una de Anthropic cargada) el bot NO cae a otro proveedor: queda sin
     * configurar y no sale ningún pedido.
     *
     * @group whatsapp
     * @test
     */
    public function sin_clave_de_deepseek_el_bot_queda_sin_configurar_y_no_llama_a_nadie()
    {
        config(['services.deepseek.api_key' => null]);

        $this->fakes_de_red('No tendría que llegar.');
        $this->dueno_en('deepseek');

        $resultado = (new WhatsappBotAiService())->generate_response_with_photo($this->chat, $this->config);

        $this->assertEquals('', $resultado['body']);
        $this->assertEquals('sin_configurar', $resultado['motivo']);

        Http::assertNothingSent();
        $this->assertCount(0, AiTokenUsage::where('user_id', $this->comercio->id)->get());
    }

    /**
     * Sin clave de ningún proveedor, ni la respuesta ni el resumen salen a la red.
     *
     * @group whatsapp
     * @test
     */
    public function sin_ninguna_clave_el_bot_no_sale_a_la_red()
    {
        config(['services.deepseek.api_key' => null, 'services.anthropic.api_key' => null]);
        Http::fake();

        $this->dueno_en('deepseek');

        $resultado = (new WhatsappBotAiService())->generate_response_with_photo($this->chat, $this->config);

        $this->assertEquals('', $resultado['body']);
        $this->assertEquals('sin_configurar', $resultado['motivo']);
        $this->assertEquals('', (new WhatsappBotAiService())->generate_summary($this->chat));

        Http::assertNothingSent();
        $this->assertCount(0, AiTokenUsage::where('user_id', $this->comercio->id)->get());
    }
}
