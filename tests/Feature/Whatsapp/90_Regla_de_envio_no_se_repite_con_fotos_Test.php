<?php

namespace Tests\Feature\Whatsapp;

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
 * Misión asistente-diario-20261215-b (R11, D5) — la regla de envío (y la de venta) no se repite porque las fotos sueltas corran la ventana.
 *
 * 🔴 EL CASO REAL (Truvari, chat 81, mensajes 521 y 539): el agente pegó dos veces la regla de envío completa. J8 compara el bloque idéntico sólo
 * contra los últimos 10 salientes y CADA FOTO cuenta como un saliente: entre el 521 y el 538 hay 11 salientes (cuatro son fotos sueltas que siguen a
 * otro saliente), el bloque quedó undécimo y volvió a salir.
 *
 * Contrato: una foto suelta de la misma respuesta (media_type image, source ia, y el mensaje anterior también es saliente) no cuenta para la ventana,
 * en envío y en venta. Sólo en envío, además, el bloque idéntico mandado en las últimas 24 h en ese chat no se repite aunque haya más de 10 salientes
 * de texto; pasadas las 24 h sí vuelve a salir. En venta esa segunda condición queda apagada (el test 49 fija que vuelve a salir tras 10 salientes).
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test90_Regla_de_envio_no_se_repite_con_fotos_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Regla de envío del caso. */
    const REGLA_DE_ENVIO = 'Envío sin cargo en Córdoba capital con compras desde $80.000. A La Calera se suma el peaje.';

    /** Regla de venta del caso. */
    const REGLA_DE_VENTA = 'Vendemos por caja de 6 botellas; compra mínima de una caja.';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = '';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 90',
            'company_name' => 'Vinoteca 90',
            'email'        => 'whatsapp-90-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-90',
            'phone_number_id'          => '5491100000090',
            'webhook_secret'           => 'secreto-90',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
            'shipping_rule'            => self::REGLA_DE_ENVIO,
            'sales_rule'               => self::REGLA_DE_VENTA,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->texto_de_la_ia]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /** Chat nuevo. */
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

    /** Agrega un mensaje con la antigüedad dada (en minutos). */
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

    /** Una foto suelta del agente: saliente de la IA con imagen, a continuación de otro saliente. */
    protected function foto(WhatsappChat $chat, $pie, $hace_minutos)
    {
        $this->mensaje($chat, 'out', $pie, $hace_minutos, ['media_type' => 'image', 'media_url' => 'https://ejemplo.test/foto.jpg']);
    }

    /** Corre el job y devuelve la saliente más nueva. */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * Réplica de los mensajes 520 a 538 del chat 81: el bloque sale en el 521 y hay 11 salientes hasta el 537 (cuatro son fotos sueltas). Cierra con
     * el entrante 538 sin responder.
     *
     * @param  string  $bloque  El bloque que salió en el 521.
     * @param  string  $ultimo  Lo que escribió el cliente en el 538.
     */
    protected function chat_replica_del_81($bloque, $ultimo)
    {
        $chat = $this->chat();

        $this->mensaje($chat, 'in', 'hola hacen envios a la calera', 130);                         // 520
        $this->mensaje($chat, 'out', "Sí, hacemos envíos.\n\n" . $bloque, 129);                    // 521
        $this->mensaje($chat, 'in', 'aceptan credito', 120);                                       // 522
        $this->mensaje($chat, 'out', 'Aceptamos efectivo o transferencia.', 119);                  // 523
        $this->mensaje($chat, 'in', 'necesito cerveza', 110);                                      // 524
        $this->mensaje($chat, 'out', 'Te paso las opciones de cerveza.', 109);                     // 525
        $this->foto($chat, 'CERVEZA BITBURGER LATA 500ML — $ 22.000,00', 108);                     // 526
        $this->foto($chat, 'CERVEZA GROLSCH PACK X 24 LATA 473CC — $ 45.000,00', 107);            // 527
        $this->foto($chat, 'CERVEZA HEINEKEN PACK X 24 LATA 473CC — $ 65.000,00', 106);           // 528
        $this->mensaje($chat, 'in', 'CORONA?', 100);                                               // 529
        $this->mensaje($chat, 'out', 'Sí, tenemos Corona.', 99);                                   // 530
        $this->foto($chat, 'CERVEZA CORONA BOTELLA 710CC PACK X12 — $ 64.000,00', 98);            // 531
        $this->mensaje($chat, 'in', 'QUIERO EL PACK DE CORONA DE $75.000', 90);                    // 532
        $this->mensaje($chat, 'out', 'Perfecto, con gusto. ¿Me confirma su nombre?', 89);          // 533
        $this->mensaje($chat, 'in', 'ME HACEN FACTURA A?', 80);                                    // 534
        $this->mensaje($chat, 'out', 'Únicamente emitimos factura C.', 79);                        // 535
        $this->mensaje($chat, 'in', 'PUEDO PAGAR CON TARJETA DE CREDITO?', 70);                    // 536
        $this->mensaje($chat, 'out', 'Nuestros medios de pago son efectivo o transferencia.', 69); // 537
        $this->mensaje($chat, 'in', $ultimo, 0);                                                   // 538

        return $chat;
    }

    /**
     * 🔴 CA12 (envío y venta, réplica de 521–538) — Con 11 salientes desde el bloque (cuatro fotos sueltas), el bloque NO se repite: las fotos no
     * corren la ventana de 10. Vale para «Nuestra regla de envío:» y para «Nuestra regla de venta:».
     *
     * @group whatsapp
     * @test
     */
    public function test_ca12_las_fotos_no_corren_la_ventana()
    {
        // Envío.
        $chat = $this->chat_replica_del_81('Nuestra regla de envío:' . "\n" . self::REGLA_DE_ENVIO, 'hacen envios a la calera?');

        $this->texto_de_la_ia = "Es lo que te pasé antes.\n[CONSULTA:cotizar envío y total]";

        $cuerpo = (string) $this->correr_job($chat)->body;

        $this->assertSame(0, substr_count($cuerpo, 'Nuestra regla de envío:'), 'El bloque de envío ya salió: no se repite. Salió: «' . $cuerpo . '»');
        $this->assertSame('Es lo que te pasé antes.', $cuerpo);

        // Venta.
        $chat = $this->chat_replica_del_81('Nuestra regla de venta:' . "\n" . self::REGLA_DE_VENTA, 'como venden las cervezas?');

        $this->texto_de_la_ia = "Eso ya te lo pasé.\n[CONSULTA:regla de venta]";

        $cuerpo = (string) $this->correr_job($chat)->body;

        $this->assertSame(0, substr_count($cuerpo, 'Nuestra regla de venta:'), 'El bloque de venta ya salió: no se repite. Salió: «' . $cuerpo . '»');
        $this->assertSame('Eso ya te lo pasé.', $cuerpo);
    }

    /**
     * Chat donde el bloque idéntico salió hace `$minutos_del_bloque` y después hubo 12 intercambios de texto (24 mensajes: el bloque queda fuera de
     * los últimos 20 del historial y de los últimos 10 salientes). El entrante nuevo queda sin responder.
     *
     * @param  string  $bloque
     * @param  int  $minutos_del_bloque
     */
    protected function chat_con_el_bloque_de_hace($bloque, $minutos_del_bloque)
    {
        $chat = $this->chat();

        $this->mensaje($chat, 'in', '¿Hacen envíos?', $minutos_del_bloque + 5);
        $this->mensaje($chat, 'out', "Te paso la información.\n\n" . $bloque, $minutos_del_bloque);

        for ($i = 1; $i <= 12; $i++) {
            $this->mensaje($chat, 'in', 'Consulta número ' . $i . ' sobre otra cosa', 400 - $i * 10);
            $this->mensaje($chat, 'out', 'Respuesta número ' . $i . ' sobre otra cosa.', 395 - $i * 10);
        }

        $this->mensaje($chat, 'in', 'Che, ¿y el envío a Carlos Paz cómo es?', 0);

        return $chat;
    }

    /**
     * 🔴 CA12 (24 horas) — Envío: el bloque idéntico mandado hace 10 horas no se repite aunque haya 12 salientes de texto después; mandado hace 2 días,
     * sí vuelve a salir. Venta: con 12 salientes de texto el bloque vuelve a salir aunque sea de hace 10 horas (la segunda condición está apagada).
     *
     * @group whatsapp
     * @test
     */
    public function test_ca12_el_bloque_de_envio_no_se_repite_dentro_de_las_24_horas()
    {
        $bloque_de_envio = 'Nuestra regla de envío:' . "\n" . self::REGLA_DE_ENVIO;
        $bloque_de_venta = 'Nuestra regla de venta:' . "\n" . self::REGLA_DE_VENTA;

        // Envío, hace 10 horas: no se repite.
        $this->texto_de_la_ia = "Es lo que te pasé antes.\n[CONSULTA:cotizar envío y total]";

        $cuerpo = (string) $this->correr_job($this->chat_con_el_bloque_de_hace($bloque_de_envio, 600))->body;
        $this->assertSame(0, substr_count($cuerpo, 'Nuestra regla de envío:'), 'Hace 10 horas: no se repite. Salió: «' . $cuerpo . '»');

        // Envío, hace 2 días: vuelve a salir una vez.
        $cuerpo = (string) $this->correr_job($this->chat_con_el_bloque_de_hace($bloque_de_envio, 49 * 60))->body;
        $this->assertSame(1, substr_count($cuerpo, 'Nuestra regla de envío:'), 'Hace 2 días: vuelve a salir. Salió: «' . $cuerpo . '»');

        // Venta, hace 10 horas y con 12 salientes de texto: vuelve a salir (test 49).
        $this->texto_de_la_ia = "Eso ya te lo pasé.\n[CONSULTA:regla de venta]";

        $cuerpo = (string) $this->correr_job($this->chat_con_el_bloque_de_hace($bloque_de_venta, 600))->body;
        $this->assertSame(1, substr_count($cuerpo, 'Nuestra regla de venta:'), 'La venta no tiene la regla de las 24 horas. Salió: «' . $cuerpo . '»');
    }
}
