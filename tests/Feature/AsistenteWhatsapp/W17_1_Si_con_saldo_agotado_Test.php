<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\ConfirmacionDeterministaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiConversation;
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
 * Misión asistente-diario-20261217, unidad A1 (W5): el «sí» escrito confirma la tarjeta aunque el saldo de IA
 * esté agotado.
 *
 * Caso real: el negocio superó su tope, el asistente había dejado una tarjeta de alta propuesta hacía dos minutos
 * y el dueño contestó «Si». El corte por tope contestaba el texto de límite sin mirar la tarjeta: el «sí» no
 * ejecutaba nada (el botón Confirmar del panel sí funcionaba con el saldo agotado; el «sí» escrito era el único
 * camino cortado).
 *
 * Los tests miran el comportamiento: el endpoint de WhatsApp del admin y el del panel, el estado de la tarjeta, el
 * artículo en la base y lo que sale hacia el modelo (nada). No dependen de los métodos internos nuevos.
 *
 * CA3 (sin tarjeta o con algo que no es un sí simple) y CA6 (tarjetas que gastan IA) son de no regresión: hoy ya
 * pasan y tienen que seguir pasando.
 *
 * @group w17
 */
class W17_1_Si_con_saldo_agotado_Test extends AsistenteWhatsappTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Se usa la ferretería de pruebas (ya tiene categorías, listas, depósitos e IVA) como dueño de la instancia:
         * un comercio vacío no puede dar de alta un artículo. La del padre queda sin uso y se revierte con la
         * transacción.
         */
        $this->comercio = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
        $this->comercio->forceFill(['agente_confianza' => 'cauteloso'])->save();
        config(['app.USER_ID' => $this->comercio->id]);

        $this->dar_extension(self::SLUG_ASISTENTE);

        // Nada sale a la red: cualquier llamada a un proveedor de IA es un fallo del test.
        config(['services.deepseek.api_key' => 'clave-de-prueba-w17-1']);
        Http::fake(['*' => Http::response(['error' => 'sin red en los tests'], 500)]);
        Queue::fake();
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Deja el tope mensual de tokens superado.
     *
     * @return void
     */
    protected function superar_el_tope_mensual()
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
    }

    /**
     * Deja el tope diario de interacciones superado: una respuesta del agente de hoy contra un tope de una.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $respuesta  La respuesta del agente a la que se le cuelga el consumo.
     * @return void
     */
    protected function superar_el_tope_diario($conversation, $respuesta)
    {
        $this->comercio->plan_ia_tope_interacciones_diarias = 1;
        $this->comercio->save();

        AiTokenUsage::create([
            'user_id'                     => $this->comercio->id,
            'auth_user_id'                => $this->comercio->id,
            'proceso'                     => TopeDeTokensHelper::PROCESO_CHAT,
            'proveedor'                   => 'deepseek',
            'modelo'                      => 'deepseek-flash',
            'input_tokens'                => 10,
            'output_tokens'               => 10,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'ai_conversation_id'          => $conversation->id,
            'referencia_id'               => $respuesta->id,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);
    }

    /**
     * La escena del caso real: una conversación de WhatsApp con una tarjeta de alta propuesta hace dos minutos por
     * el asistente (armada con la herramienta de verdad, no a mano).
     *
     * @param  string  $nombre
     * @param  string  $origen
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessageAction, 2: \App\Models\AiMessage}
     */
    protected function escena_con_alta_propuesta($nombre = 'Manguera de jardin W17', $origen = AiConversation::ORIGEN_WHATSAPP)
    {
        $conversation = AiConversation::create([
            'user_id'         => $this->comercio->id,
            'auth_user_id'    => $this->comercio->id,
            'origen'          => $origen,
            'last_message_at' => now()->subMinutes(2),
        ]);

        $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Dame de alta la ' . $nombre . ' a 3500']);

        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_alta', [
            'entidad' => 'article',
            'datos'   => ['name' => $nombre, 'price' => 3500],
        ], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], $resultado['content']);

        $assistant->forceFill(['estado' => 'listo', 'contenido' => 'Armé el alta de ' . $nombre . ' a $ 3.500. ¿La confirmo?'])->save();

        $tarjeta = AiMessageAction::where('ai_conversation_id', $conversation->id)->firstOrFail();
        $tarjeta->forceFill(['created_at' => now()->subMinutes(2)])->save();

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->estado);

        return [$conversation, $tarjeta, $assistant];
    }

    /**
     * La última respuesta del asistente en el canal de WhatsApp.
     *
     * @return \App\Models\AiMessage|null
     */
    protected function ultima_respuesta_de_whatsapp()
    {
        return AiMessage::where('rol', 'assistant')
            ->where('canal', AiMessage::CANAL_WHATSAPP)
            ->orderBy('id', 'DESC')
            ->first();
    }

    /**
     * Cuántos artículos con ese nombre tiene el negocio.
     *
     * @param  string  $nombre
     * @return int
     */
    protected function articulos_llamados($nombre)
    {
        return Article::where('user_id', $this->comercio->id)->where('name', $nombre)->count();
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * Control del fixture (no regresión). Sin ningún tope, el mismo «Si» sobre la misma tarjeta la confirma por el
     * camino determinista de siempre: demuestra que la escena de los otros tests es una tarjeta confirmable de
     * verdad y que lo que falta en ellos es sólo el corte por tope.
     *
     * @test
     */
    public function control_sin_tope_el_si_confirma_la_misma_tarjeta()
    {
        list($conversation, $tarjeta) = $this->escena_con_alta_propuesta('Manguera control W17');

        $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Si']);
        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        $confirmacion = ConfirmacionDeterministaIaHelper::quizas_confirmar($conversation, $assistant);

        $this->assertNotNull($confirmacion);
        $this->assertSame(1, $this->articulos_llamados('Manguera control W17'));
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $tarjeta->fresh()->estado_guardado());
    }

    /**
     * CA1. Tope mensual superado, tarjeta de alta propuesta hace 2 minutos, «Si»: el artículo se crea, la tarjeta
     * queda confirmada, el mensaje sale `listo` con el resultado y el texto del límite, sin llamar a la IA ni
     * despachar un job.
     *
     * @test
     */
    public function ca1_el_si_con_el_tope_mensual_superado_crea_el_articulo_y_avisa_del_limite()
    {
        list($conversation, $tarjeta) = $this->escena_con_alta_propuesta('Manguera de jardin W17');
        $this->superar_el_tope_mensual();

        $this->mandar(['texto' => 'Si', 'whatsapp_message_id' => 'wamid.w17.ca1.' . uniqid()])->assertStatus(202);

        $this->assertSame(1, $this->articulos_llamados('Manguera de jardin W17'), 'El «sí» tiene que crear el artículo.');
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $tarjeta->fresh()->estado_guardado());

        $respuesta = $this->ultima_respuesta_de_whatsapp();

        $this->assertSame('listo', (string) $respuesta->estado);
        $this->assertStringContainsString('Manguera de jardin W17', (string) $respuesta->contenido, 'Dice qué quedó hecho.');
        $this->assertStringEndsWith(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $respuesta->contenido, 'Y, al final, el texto del límite.');

        Http::assertNothingSent();
        Queue::assertNotPushed(ResponderMensajeChatIaJob::class);
    }

    /**
     * CA2. Lo mismo con el tope diario de interacciones: el mensaje termina con MENSAJE_LIMITE_DIARIO.
     *
     * @test
     */
    public function ca2_el_si_con_el_tope_diario_superado_termina_con_el_limite_diario()
    {
        list($conversation, $tarjeta, $assistant) = $this->escena_con_alta_propuesta('Pico de loro W17');
        $this->superar_el_tope_diario($conversation, $assistant);

        $this->mandar(['texto' => 'Dale', 'whatsapp_message_id' => 'wamid.w17.ca2.' . uniqid()])->assertStatus(202);

        $this->assertSame(1, $this->articulos_llamados('Pico de loro W17'));
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $tarjeta->fresh()->estado_guardado());

        $respuesta = $this->ultima_respuesta_de_whatsapp();

        $this->assertSame('listo', (string) $respuesta->estado);
        $this->assertStringEndsWith(TopeDeTokensHelper::MENSAJE_LIMITE_DIARIO, (string) $respuesta->contenido);

        Http::assertNothingSent();
        Queue::assertNotPushed(ResponderMensajeChatIaJob::class);
    }

    /**
     * CA3 (no regresión). Con tope y sin tarjeta, o con una pregunta, o con un «sí pero…» que cambia la carga: la
     * respuesta es EXACTAMENTE el texto del límite y la tarjeta sigue propuesta. Las frases parecidas a un «sí» no
     * pueden confirmar nada.
     *
     * @test
     */
    public function ca3_sin_tarjeta_o_sin_un_si_simple_contesta_solo_el_limite_y_no_ejecuta()
    {
        // Sin tarjeta: un hilo vigente con una charla cualquiera.
        $sin_tarjeta = $this->conversacion_whatsapp(now()->subMinutes(2));
        $this->mensaje($sin_tarjeta, 'user', 'listo', ['contenido' => 'Hola']);
        $this->mensaje($sin_tarjeta, 'assistant', 'listo', ['contenido' => 'Hola, ¿qué necesitás?']);
        $this->superar_el_tope_mensual();

        $this->mandar(['texto' => 'Si', 'whatsapp_message_id' => 'wamid.w17.ca3a.' . uniqid()])->assertStatus(202);

        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $this->ultima_respuesta_de_whatsapp()->contenido);

        // Con tarjeta, pero lo que llega no es un sí simple.
        $frases = ['Me decis el costo de la manguera', 'sí pero cambiale el costo', 'No, mejor no', 'Si vendo 3 cuánto me queda'];

        foreach ($frases as $i => $frase) {
            list($conversation, $tarjeta) = $this->escena_con_alta_propuesta('Manguera frase ' . $i . ' W17');

            $this->mandar(['texto' => $frase, 'whatsapp_message_id' => 'wamid.w17.ca3b.' . $i . '.' . uniqid()])->assertStatus(202);

            $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $this->ultima_respuesta_de_whatsapp()->contenido, 'Frase: ' . $frase);
            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->fresh()->estado, 'La tarjeta no se toca con: ' . $frase);
            $this->assertSame(0, $this->articulos_llamados('Manguera frase ' . $i . ' W17'), 'No se creó nada con: ' . $frase);
        }

        Http::assertNothingSent();
        Queue::assertNotPushed(ResponderMensajeChatIaJob::class);
    }

    /**
     * CA4. El admin reintenta el mismo mensaje (mismo wamid): no se crea un segundo artículo ni se duplica la
     * respuesta.
     *
     * @test
     */
    public function ca4_el_reintento_con_el_mismo_wamid_no_crea_un_segundo_articulo()
    {
        list($conversation, $tarjeta) = $this->escena_con_alta_propuesta('Candado de bronce W17');
        $this->superar_el_tope_mensual();

        $wamid = 'wamid.w17.ca4.' . uniqid();

        $this->mandar(['texto' => 'Si', 'whatsapp_message_id' => $wamid])->assertStatus(202);
        $this->mandar(['texto' => 'Si', 'whatsapp_message_id' => $wamid])->assertStatus(202);

        $this->assertSame(1, $this->articulos_llamados('Candado de bronce W17'), 'El reintento no duplica el alta.');
        $this->assertSame(1, AiMessage::where('whatsapp_message_id', $wamid)->where('rol', 'assistant')->count());
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $tarjeta->fresh()->estado_guardado());
    }

    /**
     * CA5. Panel: el «dale» escrito con el tope superado ejecuta la tarjeta y responde 201, también en un hilo de
     * origen WhatsApp.
     *
     * @test
     */
    public function ca5_el_dale_escrito_en_el_panel_con_el_tope_superado_ejecuta_la_tarjeta()
    {
        foreach (['usuario', AiConversation::ORIGEN_WHATSAPP] as $i => $origen) {
            $nombre = 'Cinta metrica panel ' . $i . ' W17';

            list($conversation, $tarjeta) = $this->escena_con_alta_propuesta($nombre, $origen);

            if ($i === 0) {
                $this->superar_el_tope_mensual();
            }

            $respuesta = $this->actingAs($this->comercio, 'sanctum')
                ->postJson('api/ai-conversations/' . $conversation->id . '/messages', ['contenido' => 'dale']);

            $respuesta->assertStatus(201);

            $this->assertSame(1, $this->articulos_llamados($nombre), 'Origen ' . $origen . ': se crea el artículo.');
            $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $tarjeta->fresh()->estado_guardado());

            $contenido = (string) AiMessage::find($respuesta->json('assistant_message.id'))->contenido;

            $this->assertStringContainsString($nombre, $contenido);
            $this->assertStringEndsWith(TopeDeTokensHelper::MENSAJE_LIMITE, $contenido);
        }

        Http::assertNothingSent();
        Queue::assertNotPushed(ResponderMensajeChatIaJob::class);
    }

    /**
     * CA6 (no regresión). Las tarjetas que gastan IA (imágenes de artículos, compra con factura) no se ejecutan con
     * el saldo agotado: el «sí» sólo recibe el texto del límite y la tarjeta sigue propuesta.
     *
     * @test
     */
    public function ca6_una_tarjeta_que_gasta_ia_no_se_ejecuta_con_el_tope_superado()
    {
        foreach ([AiMessageAction::TIPO_IMAGENES_ARTICULOS, AiMessageAction::TIPO_COMPRA_CON_FACTURA] as $tipo) {
            $conversation = $this->conversacion_whatsapp(now()->subMinutes(2));
            $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Buscá las fotos']);
            $propuso = $this->mensaje($conversation, 'assistant', 'listo', ['contenido' => '¿Lo hago?']);

            $tarjeta = AiMessageAction::create([
                'ai_conversation_id' => $conversation->id,
                'ai_message_id'      => $propuso->id,
                'user_id'            => $this->comercio->id,
                'auth_user_id'       => $this->comercio->id,
                'tipo'               => $tipo,
                'clave'              => $tipo . ':w17',
                'estado'             => AiMessageAction::ESTADO_PROPUESTA,
                'datos'              => ['items' => []],
                'presentacion'       => ['titulo' => 'Tarjeta', 'renglones' => [], 'aviso' => null],
            ]);
        }

        $this->superar_el_tope_mensual();

        $this->mandar(['texto' => 'Si', 'whatsapp_message_id' => 'wamid.w17.ca6.' . uniqid()])->assertStatus(202);

        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $this->ultima_respuesta_de_whatsapp()->contenido);
        $this->assertSame(0, AiMessageAction::where('user_id', $this->comercio->id)->where('estado', '!=', AiMessageAction::ESTADO_PROPUESTA)->count());

        Http::assertNothingSent();
    }
}
