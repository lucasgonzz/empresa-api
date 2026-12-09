<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\CotizacionEnvioGuardHelper;
use App\Services\WhatsappBotAiService;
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
     * 🔴 (a) El cliente pregunta «¿hacen envíos a La Calera?» y el modelo marca [CONSULTA:cotizar envío y total]: el
     * mensaje termina con el bloque literal, con el filtro prendido y apagado. Si el modelo NO marca ni el filtro
     * deriva, no hay bloque (comportamiento de develop).
     *
     * @group whatsapp
     * @test
     */
    public function test_si_el_cliente_pregunta_por_envio_el_mensaje_termina_con_la_regla_literal()
    {
        foreach ([false, true] as $flag) {
            $this->cargar_regla(self::REGLA, $flag);
            $this->texto_de_la_ia = "Claro, te paso nuestra regla de envío.\n[CONSULTA:cotizar envío y total]";

            $mensaje = $this->correr_job($this->chat_con(['¿Hacen envíos a La Calera?']));

            $this->assertSame('Claro, te paso nuestra regla de envío.' . "\n\n" . $this->bloque(), $mensaje->body, 'Flag ' . ($flag ? 'prendido' : 'apagado'));
            WhatsappChatMessage::query()->update(['ai_status' => null]);

            // Sin marca y sin derivación: sin bloque, aunque el cliente pregunte por envío.
            $this->texto_de_la_ia = 'Sí, hacemos envíos.';
            $mensaje = $this->correr_job($this->chat_con(['¿Hacen envíos a La Calera?']));
            $this->assertSame('Sí, hacemos envíos.', $mensaje->body, 'Sin marca ni derivación no hay bloque (flag ' . ($flag ? 'prendido' : 'apagado') . ').');
            WhatsappChatMessage::query()->update(['ai_status' => null]);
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

        $this->texto_de_la_ia = "Te paso la regla.\n[CONSULTA:cotizar envío y total]";
        $mensaje = $this->correr_job($this->chat_con(['¿Hacen envíos?', '¿Y llegan a La Calera?']));

        $this->assertSame(1, substr_count($mensaje->body, self::ENCABEZADO));
        $this->assertStringEndsWith($this->bloque(), $mensaje->body);
    }

    /**
     * 🔴 (d) Si el bloque ya salió en los últimos 10 mensajes salientes y el cliente no volvió a preguntar por
     * envío, no se repite; tampoco si vuelve a preguntar mientras siga entre los últimos 10 salientes.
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
        $this->texto_de_la_ia = "Es la que te pasé antes.\n[CONSULTA:cotizar envío y total]";
        $mensaje = $this->correr_job($chat);
        $this->assertSame('Es la que te pasé antes.', $mensaje->body, 'Ya salió en los últimos 10 salientes: no se repite aunque pregunte de nuevo.');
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

            // Sólo lo que develop deriva lleva el bloque; lo que develop deja pasar sale como siempre.
            $this->assertSame($esperado['body'] . ($esperado['derivo'] ? "\n\n" . $this->bloque() : ''), $mensaje->body, $texto_del_modelo);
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
        $this->texto_de_la_ia = "Te paso la regla.\n[CONSULTA:cotizar envío y total]";

        $mensaje = $this->correr_job($this->chat_con(['¿Cuánto cuesta el envío?']));

        $this->assertSame('Te paso la regla.' . "\n\n" . $this->bloque(), $mensaje->body, 'El bloque no se filtra aunque traiga importes.');
        $this->assertSame('consulta', $mensaje->ai_follow_up);
    }

    /**
     * 🔴 (i) La respuesta del modelo trae la marca [CONSULTA:cotizar envío y total] aunque el cliente no haya
     * preguntado por envío con palabras del detector: el sistema agrega el bloque (y la marca sale del texto).
     *
     * @group whatsapp
     * @test
     */
    public function test_la_marca_de_consulta_de_cotizar_envio_agrega_el_bloque()
    {
        $this->cargar_regla(self::REGLA);
        $this->texto_de_la_ia = "Eso lo confirma el equipo.\n[CONSULTA:cotizar envío y total]";

        $mensaje = $this->correr_job($this->chat_con(['¿Cuánto me sale llevar 10 cajas a Río Cuarto?']));

        $this->assertSame('Eso lo confirma el equipo.' . "\n\n" . $this->bloque(), $mensaje->body);
        $this->assertSame('consulta', $mensaje->ai_follow_up);
    }

    /**
     * 🔴 (ii) El filtro derivó una cotización: el sistema agrega el bloque aunque el cliente no haya usado palabras
     * de envío.
     *
     * @group whatsapp
     * @test
     */
    public function test_si_el_filtro_deriva_se_agrega_el_bloque()
    {
        $this->cargar_regla(self::REGLA);
        $this->texto_de_la_ia = 'El envío cuesta $7.000.';

        $mensaje = $this->correr_job($this->chat_con(['Quiero 2 Fernet para La Calera']));

        $this->assertSame(self::FRASE . "\n\n" . $this->bloque(), $mensaje->body);
        $this->assertSame('consulta', $mensaje->ai_follow_up);
    }

    /**
     * 🔴 (i)/(ii) con un [PEDIDO:…] armado: si el filtro derivó, el seguimiento queda 'pedido' con la nota «… · cotizar
     * envío y total» y el bloque va igual; si el modelo escribió además [CONSULTA:cotizar envío…] y el pedido ganó,
     * también; un pedido sin nada de envío no lleva bloque.
     *
     * @group whatsapp
     * @test
     */
    public function test_el_bloque_va_tambien_cuando_el_seguimiento_es_un_pedido()
    {
        $this->cargar_regla(self::REGLA);

        // Filtro derivó + pedido: la nota termina en «cotizar envío y total».
        $this->texto_de_la_ia = "Anoto 2 Fernet. El envío cuesta \$7.000.\n[PEDIDO:2 Fernet]";
        $mensaje = $this->correr_job($this->chat_con(['Quiero 2 Fernet para La Calera']));
        $this->assertSame('pedido', $mensaje->ai_follow_up);
        $this->assertStringEndsWith('cotizar envío y total', (string) $mensaje->ai_follow_up_note);
        $this->assertStringEndsWith($this->bloque(), $mensaje->body, 'Derivó con un pedido: lleva bloque.');

        // El modelo marcó pedido y consulta de envío; el pedido gana y la marca de envío no se pierde.
        WhatsappChatMessage::query()->update(['ai_status' => null]);
        $this->texto_de_la_ia = "Anoto 2 Fernet. El envío lo confirma el equipo.\n[PEDIDO:2 Fernet]\n[CONSULTA:cotizar envío y total]";
        $mensaje = $this->correr_job($this->chat_con(['Quiero 2 Fernet para Carlos Paz']));
        $this->assertSame('pedido', $mensaje->ai_follow_up);
        $this->assertStringEndsWith($this->bloque(), $mensaje->body, 'Pedido + consulta de envío: lleva bloque.');

        // Pedido sin nada de envío: sin bloque.
        WhatsappChatMessage::query()->update(['ai_status' => null]);
        $this->texto_de_la_ia = "Anoto 2 Fernet.\n[PEDIDO:2 Fernet]";
        $mensaje = $this->correr_job($this->chat_con(['Quiero 2 Fernet']));
        $this->assertSame('pedido', $mensaje->ai_follow_up);
        $this->assertSame('Anoto 2 Fernet.', $mensaje->body, 'Pedido sin envío: sin bloque.');
    }

    /**
     * 🔴 ENMIENDA 2 — Con regla cargada el prompt suma UNA línea (la constante PEDIR_MARCA del servicio) que le pide al
     * modelo terminar con [CONSULTA:cotizar envío y total] ante cualquier pregunta de envío; sin regla no la lleva.
     *
     * @group whatsapp
     * @test
     */
    public function test_con_regla_el_prompt_pide_la_marca_de_envio_y_sin_regla_no()
    {
        $linea = 'Si el cliente pregunta por envíos, zonas a las que llegan, entregas o su costo, aunque no pida un número, terminá con [CONSULTA:cotizar envío y total]: el sistema le pasa nuestra regla de envío.';
        $payloads = [];
        Http::fake([
            'api.anthropic.com/*' => function ($request) use (&$payloads) {
                $payloads[] = $request->data();

                return Http::response(['model' => 'x', 'content' => [['type' => 'text', 'text' => 'Hola.']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]], 200);
            },
            '*' => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
        ]);

        $this->cargar_regla(self::REGLA, false);
        $this->correr_job($this->chat_con(['Hola']));
        $con_regla = (string) $payloads[count($payloads) - 1]['system'];
        $this->assertStringContainsString($linea, $con_regla);
        $this->assertStringContainsString('Córdoba capital', $con_regla, 'La regla con importes SÍ va en el prompt (J5, misión asistente-diario-20261209).');

        WhatsappChatMessage::query()->update(['ai_status' => null]);
        foreach ([false, true] as $flag) {
            $this->cargar_regla(null, $flag);
            $this->correr_job($this->chat_con(['Hola']));
            $this->assertStringNotContainsString($linea, (string) $payloads[count($payloads) - 1]['system'], 'Sin regla el prompt es el de develop.');
            WhatsappChatMessage::query()->update(['ai_status' => null]);
        }
    }

    /**
     * 🔴 Con la regla cargada, la regla NO viaja al modelo: el prompt es el de develop con el flag (COTIZACION_RULE).
     *
     * @group whatsapp
     * @test
     */
    public function test_la_regla_no_viaja_al_prompt()
    {
        $this->cargar_regla(self::REGLA, false);
        $payloads = [];
        Http::fake([
            'api.anthropic.com/*' => function ($request) use (&$payloads) {
                $payloads[] = $request->data();

                return Http::response(['model' => 'x', 'content' => [['type' => 'text', 'text' => 'Hola.']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]], 200);
            },
            '*' => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
        ]);

        $this->correr_job($this->chat_con(['Hola']));

        $system = (string) $payloads[count($payloads) - 1]['system'];
        $constantes = (new \ReflectionClass(\App\Services\WhatsappBotAiService::class))->getConstants();
        $this->assertStringContainsString((string) $constantes['COTIZACION_RULE'], $system, 'COTIZACION_RULE de develop sigue en el prompt (ENMIENDA 2 suma una línea después).');
        $this->assertStringContainsString('Córdoba capital', $system, 'La regla con importes SÍ va en el prompt (J5, misión asistente-diario-20261209).');
        $this->assertStringNotContainsString('Regla de envío del negocio', $system);
    }

    /**
     * 🔴 J5 (misión asistente-diario-20261209) — una regla de envío SIN importes (no hay monto que informar) NO viaja al prompt: queda
     * como siempre (la regla se agrega después, literal, por el sistema). Es el contraste de las dos aserciones que pasaron a
     * «la regla con importes sí va»: sólo cambia cuando el texto trae un monto.
     *
     * @group whatsapp
     * @test
     */
    public function test_una_regla_sin_importes_no_viaja_al_prompt()
    {
        $regla_sin_importes = 'Hacemos envíos a todo Córdoba y el interior; el costo lo coordinamos con vos por mensaje.';

        $payloads = [];
        Http::fake([
            'api.anthropic.com/*' => function ($request) use (&$payloads) {
                $payloads[] = $request->data();

                return Http::response(['model' => 'x', 'content' => [['type' => 'text', 'text' => 'Hola.']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]], 200);
            },
            '*' => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
        ]);

        foreach ([false, true] as $flag) {
            $this->cargar_regla($regla_sin_importes, $flag);
            $this->correr_job($this->chat_con(['Hola']));

            $system = (string) $payloads[count($payloads) - 1]['system'];

            $this->assertStringNotContainsString('coordinamos con vos por mensaje', $system, 'Sin importes la regla no va en el prompt (flag ' . ($flag ? 'prendido' : 'apagado') . ').');
            $this->assertStringNotContainsString('Regla de envío del negocio', $system);

            WhatsappChatMessage::query()->update(['ai_status' => null]);
        }
    }

}
