<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\CotizacionEnvioGuardHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261128-envio, cambio de mecanismo — la regla de envío la agrega el SISTEMA, literal,
 * cuando el CLIENTE pregunta por envío; el modelo no habla de costos y el filtro es el de develop (sin modo regla).
 *
 * El bloque se agrega DESPUÉS del filtro: «Nuestra regla de envío:\n<regla tal cual>», separado por una línea en
 * blanco del texto del modelo.
 *
 * PHP 7.4.
 */
class Regla_de_envio_la_agrega_el_sistema_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Frase fija que el filtro agrega cuando deriva. */
    const FRASE = 'El costo de envío y el total final los confirma el equipo en breve.';

    /** Regla de Truvari en tres renglones. */
    const REGLA = "Envío sin cargo en Córdoba capital con compras desde \$80.000.\nEn Córdoba capital, para compras de menos de \$80.000, el envío cuesta \$7.000.\nA La Calera, Villa Allende y Carlos Paz se suma el peaje.";

    /** Encabezado fijo del bloque que agrega el sistema. */
    const ENCABEZADO = 'Nuestra regla de envío:';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = 'Claro, te paso la información.';

    /**
     * Dueño con la extensión de agentes, config con el filtro apagado y la IA falsa.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp F46',
            'company_name' => 'Ferreteria F46',
            'email'        => 'whatsapp-f46-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f46',
            'phone_number_id'          => '5491100000046',
            'webhook_secret'           => 'secreto-f46',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.anthropic.com/*' => function ($request) {
                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->texto_de_la_ia]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Carga la regla (null = sin regla) y el flag.
     *
     * @param  string|null  $regla
     * @param  bool  $flag
     * @return void
     */
    protected function cargar_regla($regla, $flag = false)
    {
        $this->config->shipping_rule            = $regla;
        $this->config->derivar_cotizacion_envio = $flag;
        $this->config->save();
    }

    /**
     * Chat nuevo con una lista de mensajes entrantes sin responder.
     *
     * @param  array<int, string>  $textos
     * @return \App\Models\WhatsappChat
     */
    protected function chat_con($textos)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        foreach ($textos as $texto) {
            $this->mensaje($chat, 'in', $texto);
        }

        return $chat;
    }

    /**
     * Agrega un mensaje al chat y bumpea el token de debounce.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @param  string  $direccion  'in' | 'out'
     * @param  string  $texto
     * @return void
     */
    protected function mensaje(WhatsappChat $chat, $direccion, $texto)
    {
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $direccion === 'in' ? 'cliente' : 'ia',
            'body'             => $texto,
        ]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * Corre el job y devuelve la respuesta guardada (la saliente más nueva).
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return \App\Models\WhatsappChatMessage
     */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where('direction', 'out')
            ->orderBy('id', 'DESC')
            ->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * El bloque que agrega el sistema.
     *
     * @return string
     */
    protected function bloque()
    {
        return self::ENCABEZADO . "\n" . self::REGLA;
    }

    /**
     * 🔴 (a) El cliente pregunta «¿hacen envíos a La Calera?» con la regla cargada: el mensaje termina con el bloque
     * literal, con el filtro prendido y apagado.
     *
     * @group whatsapp
     * @test
     */
    public function test_si_el_cliente_pregunta_por_envio_el_mensaje_termina_con_la_regla_literal()
    {
        foreach ([false, true] as $flag) {
            $this->cargar_regla(self::REGLA, $flag);
            $this->texto_de_la_ia = 'Claro, te paso nuestra regla de envío.';

            $mensaje = $this->correr_job($this->chat_con(['¿Hacen envíos a La Calera?']));

            $this->assertSame('Claro, te paso nuestra regla de envío.' . "\n\n" . $this->bloque(), $mensaje->body, 'Flag ' . ($flag ? 'prendido' : 'apagado'));
        }
    }

    /**
     * 🔴 Otras formas de preguntar por envío también agregan el bloque.
     *
     * @group whatsapp
     * @test
     */
    public function test_otras_formas_de_preguntar_por_envio()
    {
        $this->cargar_regla(self::REGLA);

        foreach (['¿Me lo traen a casa?', '¿Mandan a domicilio?', 'cuánto sale mandar a Villa Allende', '¿Tienen delivery?', '¿Cobran peaje?', '¿Hay flete a Carlos Paz?'] as $pregunta) {
            $mensaje = $this->correr_job($this->chat_con([$pregunta]));

            $this->assertStringEndsWith($this->bloque(), $mensaje->body, $pregunta);
        }
    }

    /**
     * 🔴 (b) El cliente no pregunta por envío: sin bloque.
     *
     * @group whatsapp
     * @test
     */
    public function test_si_no_pregunta_por_envio_no_hay_bloque()
    {
        $this->cargar_regla(self::REGLA);
        $this->texto_de_la_ia = 'Sí, tenemos stock.';

        $mensaje = $this->correr_job($this->chat_con(['¿Tienen Fernet Branca de 750?', 'Quiero llevar 2']));

        $this->assertSame('Sí, tenemos stock.', $mensaje->body);
    }

    /**
     * 🔴 (c) Sin regla cargada: sin bloque y todo como develop (el filtro con el flag sigue derivando).
     *
     * @group whatsapp
     * @test
     */
    public function test_sin_regla_no_hay_bloque_y_todo_como_develop()
    {
        $this->cargar_regla(null, false);
        $this->texto_de_la_ia = 'El envío cuesta $7.000.';
        $mensaje = $this->correr_job($this->chat_con(['¿Hacen envíos a La Calera?']));
        $this->assertSame('El envío cuesta $7.000.', $mensaje->body, 'Sin regla y sin flag, el texto sale tal cual.');

        $this->cargar_regla('   ', true);
        $mensaje = $this->correr_job($this->chat_con(['¿Hacen envíos a La Calera?']));
        $this->assertSame(self::FRASE, $mensaje->body, 'Sin regla y con flag, el filtro deriva como siempre.');
        $this->assertStringNotContainsString(self::ENCABEZADO, $mensaje->body);
    }

    /**
     * 🔴 (d) Dos preguntas por envío en el mismo turno agregan UN solo bloque.
     *
     * @group whatsapp
     * @test
     */
    public function test_dos_preguntas_en_el_mismo_turno_no_duplican_el_bloque()
    {
        $this->cargar_regla(self::REGLA);

        $mensaje = $this->correr_job($this->chat_con(['¿Hacen envíos?', '¿Y llegan a La Calera?']));

        $this->assertSame(1, substr_count($mensaje->body, self::ENCABEZADO));
        $this->assertStringEndsWith($this->bloque(), $mensaje->body);
    }

    /**
     * 🔴 (d) Si el bloque ya salió en los últimos 10 mensajes salientes y el cliente no volvió a preguntar por
     * envío, no se repite; si vuelve a preguntar, sí.
     *
     * @group whatsapp
     * @test
     */
    public function test_no_se_repite_si_ya_salio_y_el_cliente_no_volvio_a_preguntar()
    {
        $this->cargar_regla(self::REGLA);

        $chat = $this->chat_con(['¿Hacen envíos?']);
        $this->mensaje($chat, 'out', 'Te paso la información.' . "\n\n" . $this->bloque());
        $this->mensaje($chat, 'in', 'Gracias, ¿tienen Malbec?');

        $this->texto_de_la_ia = 'Sí, tenemos Malbec.';
        $mensaje = $this->correr_job($chat);
        $this->assertSame('Sí, tenemos Malbec.', $mensaje->body, 'Ya salió y no volvió a preguntar: sin bloque.');

        // La respuesta anterior quedó 'a_confirmar' (el job se omite si hay una esperando): se la da por enviada.
        WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->update(['ai_status' => null]);

        $this->mensaje($chat, 'in', 'Y el envío a Carlos Paz, ¿cómo es?');
        $this->texto_de_la_ia = 'Te paso la regla otra vez.';
        $mensaje = $this->correr_job($chat);
        $this->assertStringEndsWith($this->bloque(), $mensaje->body, 'Volvió a preguntar: el bloque va de nuevo.');
    }

    /**
     * 🔴 (e) El modelo habla de un precio de producto con la regla cargada: pasa intacto.
     *
     * @group whatsapp
     * @test
     */
    public function test_un_precio_de_producto_pasa_intacto_con_la_regla_cargada()
    {
        $this->cargar_regla(self::REGLA);
        $this->texto_de_la_ia = 'El Fernet Branca 750 cuesta $17.000.';

        $mensaje = $this->correr_job($this->chat_con(['¿Cuánto sale el Fernet Branca 750?']));

        $this->assertSame('El Fernet Branca 750 cuesta $17.000.', $mensaje->body);
    }

    /**
     * 🔴 (f) Lo que el modelo diga sobre envío se comporta igual que en develop con el flag: lo que develop deriva
     * se deriva, lo que develop deja pasar pasa (el bloque del sistema va después).
     *
     * @group whatsapp
     * @test
     */
    public function test_lo_que_dice_el_modelo_se_filtra_como_en_develop()
    {
        $this->cargar_regla(self::REGLA, false);

        foreach (['El traslado va de regalo.', 'A Villa Allende es sin cargo.', 'El envío sin cargo desde $80.000.', 'Hacemos envíos a toda la provincia.'] as $texto_del_modelo) {
            $esperado = CotizacionEnvioGuardHelper::revisar($texto_del_modelo, []);

            $this->texto_de_la_ia = $texto_del_modelo;
            $mensaje              = $this->correr_job($this->chat_con(['¿Hacen envíos a La Calera?']));

            $this->assertSame($esperado['body'] . "\n\n" . $this->bloque(), $mensaje->body, $texto_del_modelo);
            $this->assertSame($esperado['derivo'], $mensaje->ai_follow_up === 'consulta', $texto_del_modelo . ' (consulta abierta)');
        }
    }

    /**
     * 🔴 Con la regla cargada, la regla del dueño no se filtra aunque tenga importes: se agrega después del filtro.
     *
     * @group whatsapp
     * @test
     */
    public function test_el_bloque_no_pasa_por_el_filtro()
    {
        $this->cargar_regla(self::REGLA, true);
        $this->texto_de_la_ia = 'Te paso la regla.';

        $mensaje = $this->correr_job($this->chat_con(['¿Cuánto cuesta el envío?']));

        $this->assertSame('Te paso la regla.' . "\n\n" . $this->bloque(), $mensaje->body);
        $this->assertNull($mensaje->ai_follow_up, 'Nada se derivó: el bloque no se filtra.');
    }

    /**
     * 🔴 El detector del helper: preguntas por envío sí, charla de compra no.
     *
     * @group whatsapp
     * @test
     */
    public function test_el_detector_del_helper()
    {
        foreach (['¿hacen envíos?', 'me lo traen?', 'mandan a Córdoba', 'cuánto sale mandar', 'a domicilio?', 'tienen delivery', 'costo de envío', 'cobran peaje'] as $texto) {
            $this->assertTrue(CotizacionEnvioGuardHelper::pregunta_por_envio($texto), $texto);
        }

        foreach (['quiero llevar 2 botellas', '¿tienen Malbec?', 'hola, buen día', ''] as $texto) {
            $this->assertFalse(CotizacionEnvioGuardHelper::pregunta_por_envio($texto), $texto);
        }
    }
}
