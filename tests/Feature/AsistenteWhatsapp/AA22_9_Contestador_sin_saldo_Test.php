<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiTokenUsage;
use App\Models\Article;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Misión asistente-diario-20261222 (AA8, CA16 y CA17) — sin saldo, a un contestador automático no se le contesta.
 *
 * El caso real (mensajes 1379/1380): el contestador de otra empresa respondió a un aviso de pedido y recibió «Llegaste
 * al límite de tu plan». El admin ya entiende el silencio: POST 409 `conversacion_solo_sistema` y polling
 * `solo_sistema`.
 *
 * Todo por el endpoint real. Nada sale a la red ni a la cola. PHP 7.4.
 *
 * @group asistente-whatsapp
 */
class AA22_9_Contestador_sin_saldo_Test extends AsistenteWhatsappTestCase
{
    /** El texto real (mensaje 1379). */
    const CONTESTADOR = "Gracias por contactarte con Lookout Tecnología & Seguridad.\n\nNuestro horario de atención es de Lunes a Viernes de  8:00 a 18:00 hrs \n\nEn cuanto volvamos a estar disponibles, nos pondremos en contacto a la brevedad.\n\nMuchas gracias.";

    /** Lo que queda anotado en el panel (PLAN §2). */
    const NOTA = 'No se contestó: era una respuesta automática de otra empresa.';

    /** Marca del mensaje (PLAN §2). */
    const MARCA = 'respuesta_automatica_sin_contestar';

    protected function setUp(): void
    {
        parent::setUp();

        /* La ferretería de pruebas como dueña de la instancia: hace falta para la tarjeta del «sí». */
        $this->comercio = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
        $this->comercio->forceFill(['agente_confianza' => 'cauteloso'])->save();
        config(['app.USER_ID' => $this->comercio->id]);

        $this->dar_extension(self::SLUG_ASISTENTE);

        config(['services.deepseek.api_key' => 'clave-de-prueba-aa22-9']);
        Http::fake(['*' => Http::response(['error' => 'sin red en los tests'], 500)]);
        Queue::fake();
    }

    /**
     * CA16: sin saldo, el contestador no se contesta: 409 y la nota en el panel.
     *
     * @test
     */
    public function ca16_contestador_sin_saldo_se_calla()
    {
        $this->escena_con_aviso_y_sin_saldo();

        $wamid = 'wamid.aa22.ca16.' . uniqid();

        $this->mandar(['texto' => self::CONTESTADOR, 'whatsapp_message_id' => $wamid])
            ->assertStatus(409)
            ->assertJson(['code' => 'conversacion_solo_sistema']);

        $respuesta = $this->respuesta_de($wamid);

        $this->assertSame('listo', (string) $respuesta->estado);
        $this->assertSame(self::NOTA, (string) $respuesta->contenido);
        $this->assertSame(self::MARCA, (string) $respuesta->error_mensaje);

        Http::assertNothingSent();
        Queue::assertNotPushed(ResponderMensajeChatIaJob::class);
    }

    /**
     * CA16: el reintento con el mismo wamid y el polling (con y sin reserva) dicen lo mismo.
     *
     * @test
     */
    public function ca16_reintento_y_polling_solo_sistema()
    {
        $this->escena_con_aviso_y_sin_saldo();

        $wamid = 'wamid.aa22.ca16b.' . uniqid();
        $mensaje = ['texto' => self::CONTESTADOR, 'whatsapp_message_id' => $wamid];

        $this->mandar($mensaje)->assertStatus(409);
        $this->mandar($mensaje)->assertStatus(409)->assertJson(['code' => 'conversacion_solo_sistema']);

        $respuesta = $this->respuesta_de($wamid);
        $url = 'api/admin-sync/asistente/mensajes/' . $respuesta->id;
        $esperado = ['estado' => 'solo_sistema', 'contenido' => null, 'adjuntos' => []];

        $this->getJson($url, $this->headers())->assertStatus(200)->assertExactJson($esperado);
        $this->getJson($url, $this->headers() + ['X-Reservar-Entrega-Whatsapp' => '1'])->assertStatus(200)->assertExactJson($esperado);
    }

    /**
     * CA17 (negativo, pasa hoy): «gracias» o una sola señal reciben el texto del límite de siempre.
     *
     * @test
     */
    public function ca17_una_senal_da_el_limite()
    {
        $this->escena_con_aviso_y_sin_saldo();

        $textos = ['gracias', 'Nuestro horario de atención es de 9 a 18, cargalo en la configuración'];

        foreach ($textos as $i => $texto) {
            $wamid = 'wamid.aa22.ca17.' . $i . '.' . uniqid();

            $this->mandar(['texto' => $texto, 'whatsapp_message_id' => $wamid])->assertStatus(202);

            $this->assertStringStartsWith(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $this->respuesta_de($wamid)->contenido, $texto);
        }
    }

    /**
     * CA17 (negativo, pasa hoy): un «sí» a una tarjeta sigue confirmándola sin saldo.
     *
     * @test
     */
    public function ca17_si_con_tarjeta_sigue_A1()
    {
        $conversation = $this->conversacion_whatsapp(now()->subMinutes(2));
        $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Dame de alta la Manguera AA22 a 3500']);
        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_alta', ['entidad' => 'article', 'datos' => ['name' => 'Manguera AA22', 'price' => 3500]], $conversation, $assistant);
        $this->assertFalse($resultado['is_error'], $resultado['content']);

        $assistant->forceFill(['estado' => 'listo', 'contenido' => 'Armé el alta. ¿La confirmo?'])->save();
        $this->superar_el_tope();

        $wamid = 'wamid.aa22.ca17si.' . uniqid();
        $this->mandar(['texto' => 'Si', 'whatsapp_message_id' => $wamid])->assertStatus(202);

        $this->assertSame(1, Article::where('user_id', $this->comercio->id)->where('name', 'Manguera AA22')->count());
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::where('ai_conversation_id', $conversation->id)->firstOrFail()->estado_guardado());
    }

    /**
     * CA17 (negativo, pasa hoy): con saldo, el mismo texto va al modelo.
     *
     * @test
     */
    public function ca17_con_saldo_despacha()
    {
        $this->mandar(['texto' => self::CONTESTADOR, 'whatsapp_message_id' => 'wamid.aa22.saldo.' . uniqid()])->assertStatus(202);

        Queue::assertPushed(ResponderMensajeChatIaJob::class);
    }

    // ---------------------------------------------------------------------

    /** Un aviso de pedido como último mensaje del asistente y el tope superado. */
    protected function escena_con_aviso_y_sin_saldo()
    {
        $conversation = $this->conversacion_whatsapp(now()->subMinutes(2));
        $this->mensaje($conversation, 'assistant', 'listo', ['contenido' => 'Entró un pedido nuevo en la tienda: #71 por $48.000.']);
        $this->superar_el_tope();
    }

    /** Deja el tope mensual de tokens superado. */
    protected function superar_el_tope()
    {
        $this->comercio->plan_ia_tope_tokens_mensual = 1000;
        $this->comercio->save();

        AiTokenUsage::create([
            'user_id'                     => $this->comercio->id,
            'auth_user_id'                => $this->comercio->id,
            'proceso'                     => TopeDeTokensHelper::PROCESO_CHAT,
            'proveedor'                   => 'deepseek',
            'modelo'                      => 'deepseek-flash',
            'input_tokens'                => 5000,
            'output_tokens'               => 100,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);

        $this->assertTrue(TopeDeTokensHelper::estado(User::find($this->comercio->id))['supero'], 'Fixture: el tope tiene que estar superado.');
    }

    /**
     * @param  string  $wamid
     * @return AiMessage La respuesta del asistente de ese wamid.
     */
    protected function respuesta_de($wamid)
    {
        return AiMessage::where('whatsapp_message_id', $wamid)->where('rol', 'assistant')->firstOrFail();
    }
}
