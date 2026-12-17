<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageImagen;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\AsistenteWhatsapp\AsistenteWhatsappTestCase;

/**
 * Misión asistente-diario-20261217, unidad A2 (W2 y W3): la foto del listado sigue a la vista.
 *
 * Casos reales (conversaciones de WhatsApp de un negocio de bebidas):
 *  - W2: en medio de una carga por listado, el dueño dijo «Vamos con otro artículo». El clasificador de temas lo
 *    leyó como tema nuevo y abrió otro hilo; en el hilo nuevo el modelo ya no tenía la foto del listado y pidió que
 *    se la reenviaran.
 *  - W3: «Cual articulo sigue?» llegó 16 minutos y seis mensajes después de la foto. La foto sólo viaja hasta el
 *    cuarto mensaje del dueño; sin la transcripción a la vista, el modelo completó de memoria.
 *
 * Lo que se verifica es el comportamiento: en qué conversación cae el mensaje (endpoint de WhatsApp) y qué le llega
 * al modelo (el pedido HTTP simulado), sin depender de los helpers nuevos.
 *
 * CA10 (que sin mención a la foto nada viaja, ni la de otra persona, otro dueño u otro canal, ni con mención a las
 * cuatro horas) es de no regresión: hoy ya pasa y tiene que seguir pasando.
 *
 * @group w17
 */
class W17_2_Foto_del_listado_a_la_vista_Test extends AsistenteWhatsappTestCase
{
    /** Lo que «lee» el modelo con visión en los fakes (un listado de materiales, sin datos de nadie). */
    const LISTADO = "Renglón 1 | 12 | Malbec reserva 750 cc\nRenglón 2 | 6 | Torrontés 750 cc";

    /** @var string Lo que contesta el modelo del clasificador de temas. */
    protected $respuesta_del_clasificador = 'nueva';

    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension(self::SLUG_ASISTENTE);

        Queue::fake();
        Storage::fake('local');

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-w17-2',
            'services.deepseek.model'          => 'deepseek-general-w17',
            'services.deepseek.model_agil'     => 'deepseek-flash-w17',
            'services.deepseek.model_profundo' => 'deepseek-pro-w17',
        ]);

        User::where('id', $this->comercio->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'profundo']);

        $test = $this;

        // Un solo fake: cada pedido se reconoce por su forma (turno con herramientas, transcripción o clasificador).
        Http::fake([
            'api.deepseek.com/*' => function ($request) use ($test) {
                return $test->contestar($request);
            },
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Lo que contesta el modelo según quién pregunta. Público porque lo llama la closure del fake.
     *
     * @param  \Illuminate\Http\Client\Request  $request
     * @return \GuzzleHttp\Promise\PromiseInterface
     */
    public function contestar($request)
    {
        $cuerpo = $request->data();

        if (isset($cuerpo['tools'])) {
            $texto = 'Sigue el Malbec reserva.';
        } elseif (is_string($cuerpo['system'] ?? null) && strpos($cuerpo['system'], 'transcriptor de fotos') !== false) {
            $texto = 'FOTO 1: ' . self::LISTADO;
        } else {
            $texto = $this->respuesta_del_clasificador;
        }

        return Http::response([
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $texto]],
            'usage'       => ['input_tokens' => 40, 'output_tokens' => 9],
        ], 200);
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Una foto de verdad en el disco falso, colgada de un mensaje.
     *
     * @param  \App\Models\AiMessage  $mensaje
     * @return \App\Models\AiMessageImagen
     */
    protected function guardar_foto(AiMessage $mensaje)
    {
        $recurso = imagecreatetruecolor(30, 30);
        ob_start();
        imagepng($recurso);
        $binario = ob_get_clean();

        $path = 'asistente_imagenes/' . $mensaje->ai_conversation_id . '/' . $mensaje->id . '/1.webp';

        Storage::disk('local')->put($path, $binario);

        return AiMessageImagen::create([
            'ai_message_id' => $mensaje->id,
            'user_id'       => $this->comercio->id,
            'orden'         => 1,
            'path'          => $path,
            'mime'          => 'image/webp',
            'bytes'         => strlen($binario),
        ]);
    }

    /**
     * Fecha un mensaje (y sus fotos) hace tantos minutos.
     *
     * @param  \App\Models\AiMessage  $mensaje
     * @param  int  $minutos
     * @return void
     */
    protected function fechar($mensaje, $minutos)
    {
        $cuando = Carbon::now()->subMinutes($minutos);

        AiMessage::where('id', $mensaje->id)->update(['created_at' => $cuando, 'updated_at' => $cuando]);
        AiMessageImagen::where('ai_message_id', $mensaje->id)->update(['created_at' => $cuando, 'updated_at' => $cuando]);
    }

    /**
     * Una charla donde el dueño mandó una foto de un listado y, después, $mensajes_despues mensajes más (cada uno
     * con su respuesta), el último hace $minutos_desde_la_foto minutos de la foto menos nada: el mensaje con la
     * pregunta se agrega aparte, al final.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  int  $minutos_desde_la_foto  Hace cuántos minutos se mandó la foto.
     * @param  int  $mensajes_despues  Cuántos mensajes (con su respuesta) hubo después de la foto.
     * @return \App\Models\AiMessageImagen
     */
    protected function charla_con_foto($conversation, $minutos_desde_la_foto, $mensajes_despues)
    {
        $con_foto = $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Te paso este listado para cargar']);
        $foto = $this->guardar_foto($con_foto);
        $this->fechar($con_foto, $minutos_desde_la_foto);

        $respuesta = $this->mensaje($conversation, 'assistant', 'listo', ['contenido' => 'Listo, lo tengo.']);
        $this->fechar($respuesta, $minutos_desde_la_foto);

        for ($i = 1; $i <= $mensajes_despues; $i++) {
            $minutos = max(1, $minutos_desde_la_foto - $i);

            $user = $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Mensaje de la charla ' . $i]);
            $this->fechar($user, $minutos);

            $assistant = $this->mensaje($conversation, 'assistant', 'listo', ['contenido' => 'Anotado ' . $i . '.']);
            $this->fechar($assistant, $minutos);
        }

        return $foto;
    }

    /**
     * Agrega el mensaje de la pregunta y el assistant pendiente, y corre el turno del servicio.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $pregunta
     * @return string  El texto que contestó el modelo.
     */
    protected function turno_con($conversation, $pregunta)
    {
        $this->mensaje($conversation, 'user', 'listo', ['contenido' => $pregunta]);
        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        return (new AsistenteIaService())->responder($conversation, $assistant);
    }

    /**
     * Los cuerpos de los pedidos que salieron hacia el proveedor, en orden.
     *
     * @return array<int, array>
     */
    protected function cuerpos()
    {
        $cuerpos = [];

        foreach (Http::recorded() as $par) {
            $cuerpos[] = json_decode($par[0]->body(), true);
        }

        return $cuerpos;
    }

    /**
     * Los pedidos de TURNO (los que llevan herramientas).
     *
     * @return array<int, array>
     */
    protected function turnos_enviados()
    {
        return array_values(array_filter($this->cuerpos(), function ($cuerpo) {
            return isset($cuerpo['tools']);
        }));
    }

    /**
     * Cuántas lecturas de foto (llamadas de visión, sin herramientas y con el prompt del transcriptor) salieron.
     *
     * @return int
     */
    protected function lecturas_de_foto()
    {
        return count(array_filter($this->cuerpos(), function ($cuerpo) {
            return !isset($cuerpo['tools']) && is_string($cuerpo['system'] ?? null) && strpos($cuerpo['system'], 'transcriptor de fotos') !== false;
        }));
    }

    /**
     * Todo el texto que le llegó al modelo en el último pedido de turno (mensajes de la charla en texto plano).
     *
     * @return string
     */
    protected function texto_que_vio_el_modelo()
    {
        $turnos = $this->turnos_enviados();
        $this->assertNotEmpty($turnos, 'Tendría que haber salido un pedido de turno al modelo.');

        $ultimo = end($turnos);
        $texto  = '';

        foreach ($ultimo['messages'] as $mensaje) {
            if (is_string($mensaje['content'])) {
                $texto .= $mensaje['content'] . "\n";
                continue;
            }

            foreach ($mensaje['content'] as $bloque) {
                if (($bloque['type'] ?? '') === 'text') {
                    $texto .= $bloque['text'] . "\n";
                }
            }
        }

        return $texto;
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA7. Ocho minutos después del último mensaje, «Vamos con otro artículo» (y el «cuál sigue») quedan en la misma
     * conversación aunque el clasificador simulado conteste «nueva», y ni siquiera se lo llama. «Vamos con otro tema»
     * y «Necesito un presupuesto para…» siguen pasando por el clasificador y abren hilo.
     *
     * @test
     */
    public function ca7_vamos_con_otro_articulo_a_los_8_minutos_no_parte_el_hilo_ni_llama_al_clasificador()
    {
        $vigente = $this->conversacion_whatsapp(Carbon::now()->subMinutes(8));
        $vigente->titulo = 'Alta de vinos del listado';
        $vigente->save();

        $u = $this->mensaje($vigente, 'user', 'listo', ['contenido' => 'Cargá el primer renglón del listado']);
        $a = $this->mensaje($vigente, 'assistant', 'listo', ['contenido' => 'Listo, quedó cargado el Malbec reserva.']);
        $this->fechar($u, 9);
        $this->fechar($a, 8);

        $this->respuesta_del_clasificador = 'nueva';

        foreach (['Vamos con otro artículo', 'Pasemos con el siguiente artículo', 'Cual articulo sigue?'] as $frase) {
            $r = $this->mandar(['texto' => $frase, 'whatsapp_message_id' => 'wamid.w17.ca7.' . uniqid()])->assertStatus(202);

            $this->assertSame((int) $vigente->id, (int) $r->json('ai_conversation_id'), 'Tiene que seguir en el mismo hilo: ' . $frase);
        }

        Http::assertNothingSent();
    }

    /**
     * CA7 (las contracaras, no regresión). Lo que NO es «seguir con el listado» sigue pasando por el clasificador: un
     * tema distinto («otro tema», «otra cosa») o un pedido nuevo con todas las letras. Y a los 20 minutos de silencio
     * ni «otro artículo» alcanza para evitar la pregunta al clasificador.
     *
     * @test
     */
    public function ca7_otro_tema_o_un_pedido_nuevo_si_pasan_por_el_clasificador()
    {
        $this->respuesta_del_clasificador = 'nueva';

        foreach (['Vamos con otro tema', 'Pasemos a otra cosa', 'Necesito un presupuesto para el cliente nuevo'] as $i => $frase) {
            $vigente = $this->conversacion_whatsapp(Carbon::now()->subMinutes(8));
            $vigente->titulo = 'Alta de vinos del listado ' . $i;
            $vigente->save();

            $u = $this->mensaje($vigente, 'user', 'listo', ['contenido' => 'Cargá el primer renglón del listado']);
            $a = $this->mensaje($vigente, 'assistant', 'listo', ['contenido' => 'Listo, quedó cargado el Malbec reserva.']);
            $this->fechar($u, 9);
            $this->fechar($a, 8);

            $r = $this->mandar(['texto' => $frase, 'whatsapp_message_id' => 'wamid.w17.ca7b.' . $i . uniqid()])->assertStatus(202);

            $this->assertNotSame((int) $vigente->id, (int) $r->json('ai_conversation_id'), 'Pasa por el clasificador y abre otro hilo: ' . $frase);
        }

        // Veinte minutos de silencio: ya no alcanza con «otro artículo».
        $vieja = $this->conversacion_whatsapp(Carbon::now()->subMinutes(20));
        $vieja->titulo = 'Alta de vinos de ayer';
        $vieja->save();

        $u = $this->mensaje($vieja, 'user', 'listo', ['contenido' => 'Cargá el primer renglón del listado']);
        $a = $this->mensaje($vieja, 'assistant', 'listo', ['contenido' => 'Listo, quedó cargado el Malbec reserva.']);
        $this->fechar($u, 21);
        $this->fechar($a, 20);

        $r = $this->mandar(['texto' => 'Vamos con otro artículo', 'whatsapp_message_id' => 'wamid.w17.ca7c.' . uniqid()])->assertStatus(202);

        $this->assertNotSame((int) $vieja->id, (int) $r->json('ai_conversation_id'));
    }

    /**
     * CA8. La foto se mandó en una conversación; media hora después, en otra del mismo dueño, la misma persona y el
     * mismo canal, la persona escribe «Del listado que te pase en la imagen, cual es el que sigue?». El pedido al
     * modelo lleva la transcripción del listado y no se paga otra lectura de la foto (está en caché).
     *
     * @test
     */
    public function ca8_la_foto_de_la_conversacion_hermana_viaja_como_transcripcion_sin_volver_a_leerla()
    {
        // La conversación A: la foto, leída (y cacheada) en su turno.
        $a = $this->conversacion_whatsapp(Carbon::now()->subMinutes(30));
        $con_foto = $this->mensaje($a, 'user', 'listo', ['contenido' => 'Te paso este listado para cargar']);
        $this->guardar_foto($con_foto);
        $assistant_a = $this->mensaje($a, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        (new AsistenteIaService())->responder($a, $assistant_a);

        $assistant_a->update(['estado' => 'listo', 'contenido' => 'Listo, lo tengo.']);
        $this->fechar($con_foto, 30);
        $this->fechar($assistant_a, 30);
        AiConversation::where('id', $a->id)->update(['last_message_at' => Carbon::now()->subMinutes(30)]);

        $this->assertSame(1, $this->lecturas_de_foto(), 'La primera lectura se hizo en la conversación A.');

        // La conversación B: sin foto propia.
        $b = $this->conversacion_whatsapp(Carbon::now());

        $this->turno_con($b, 'Del listado que te pase en la imagen, cual es el que sigue?');

        $this->assertSame(1, $this->lecturas_de_foto(), 'No se vuelve a pagar la lectura: viaja el texto cacheado.');

        $visto = $this->texto_que_vio_el_modelo();

        $this->assertStringContainsString('Malbec reserva 750 cc', $visto, 'La transcripción del listado tiene que estar a la vista.');
        $this->assertMatchesRegularExpression('/cu[aá]l sigue.*rengl/isu', $visto, 'La nota aclara que sólo se nombran renglones de la transcripción.');
    }

    /**
     * CA9. Foto, cinco mensajes más del dueño y, 16 minutos después de la foto, «Cual articulo sigue?»: la
     * transcripción viaja (hoy la foto se corta al cuarto mensaje).
     *
     * @test
     */
    public function ca9_cual_articulo_sigue_con_seis_mensajes_y_16_minutos_de_distancia_lleva_la_transcripcion()
    {
        $conversation = $this->conversacion_whatsapp(Carbon::now());

        $this->charla_con_foto($conversation, 16, 5);

        $this->turno_con($conversation, 'Cual articulo sigue?');

        $this->assertStringContainsString('Malbec reserva 750 cc', $this->texto_que_vio_el_modelo());
    }

    /**
     * CA10 (no regresión). Sin mencionar la foto ni pedir «el que sigue», la foto vieja NO viaja: «¿cuánto vendí
     * hoy?» con la misma charla no lleva la transcripción ni paga una lectura.
     *
     * @test
     */
    public function ca10_sin_mencion_a_la_foto_no_viaja()
    {
        $conversation = $this->conversacion_whatsapp(Carbon::now());

        $this->charla_con_foto($conversation, 16, 5);

        $this->turno_con($conversation, '¿cuánto vendí hoy?');

        $this->assertSame(0, $this->lecturas_de_foto());
        $this->assertStringNotContainsString('Malbec reserva 750 cc', $this->texto_que_vio_el_modelo());
    }

    /**
     * CA10 (no regresión). Aun con mención, la foto de OTRA persona (un empleado), de OTRO dueño o de OTRO canal (el
     * panel) no se busca, ni tampoco la de hace cuatro horas.
     *
     * @test
     */
    public function ca10_la_foto_de_otra_persona_otro_dueno_otro_canal_o_de_hace_cuatro_horas_no_viaja()
    {
        $otro_dueno = $this->otro_dueno();

        $casos = [
            'otra persona' => ['user_id' => $this->comercio->id, 'auth_user_id' => $this->empleado->id, 'origen' => AiConversation::ORIGEN_WHATSAPP, 'minutos' => 30],
            'otro dueño'   => ['user_id' => $otro_dueno->id, 'auth_user_id' => $otro_dueno->id, 'origen' => AiConversation::ORIGEN_WHATSAPP, 'minutos' => 30],
            'otro canal'   => ['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id, 'origen' => 'usuario', 'minutos' => 30],
            'hace 4 horas' => ['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id, 'origen' => AiConversation::ORIGEN_WHATSAPP, 'minutos' => 240],
        ];

        foreach ($casos as $nombre => $caso) {
            $ajena = AiConversation::create([
                'user_id'         => $caso['user_id'],
                'auth_user_id'    => $caso['auth_user_id'],
                'origen'          => $caso['origen'],
                'last_message_at' => Carbon::now()->subMinutes($caso['minutos']),
            ]);

            $canal = $caso['origen'] === AiConversation::ORIGEN_WHATSAPP ? AiMessage::CANAL_WHATSAPP : AiMessage::CANAL_SISTEMA;

            $con_foto = $this->mensaje($ajena, 'user', 'listo', ['contenido' => 'Te paso este listado', 'canal' => $canal]);
            $this->guardar_foto($con_foto);
            $this->fechar($con_foto, $caso['minutos']);

            $propia = $this->conversacion_whatsapp(Carbon::now());

            $this->turno_con($propia, 'Del listado que te pase en la imagen, cual es el que sigue?');

            $this->assertStringNotContainsString('Malbec reserva 750 cc', $this->texto_que_vio_el_modelo(), 'No tiene que viajar: ' . $nombre);

            // La lectura de la foto ajena no se paga nunca.
            $this->assertSame(0, $this->lecturas_de_foto(), 'No se lee la foto de: ' . $nombre);
        }
    }
}
