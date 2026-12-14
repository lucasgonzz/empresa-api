<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261211 (L2) — «Ponele el 25, no el 20» sobre el artículo que se acaba de tocar.
 *
 * 🔴 EL CASO REAL (Truvari, conversación 148, mensajes 1162-1171). El dueño le pidió costo 57.250 al «WHISKY JACK DANIELS GENTLEMAN
 * 750» (edición confirmada), preguntó por el margen («Tiene *20 %* de margen…») y dijo «Ponele el 25, no el 20.». El asistente
 * contestó «No pude cambiarlo: el proceso no llegó a ejecutarse. Puede deberse a que la memoria se cortó…» sin llamar a ninguna
 * herramienta; con «Poné 25% de margen.» anduvo. El texto lo escribió el modelo, no el código.
 *
 * Lo que fija este archivo:
 *  - CA8: un pedido corto y elíptico («Ponele el 25, no el 20.») sobre un artículo con una edición reciente lleva en el último
 *    mensaje de la persona una nota con el artículo (nombre e id), el campo y el valor; con otra palabra («Ponele 25 al Rutini»)
 *    o sin edición reciente no hay nota;
 *  - CA9: si igual el modelo se excusa con una falla técnica sin haber llamado a ninguna herramienta, la guarda `falla_inventada`
 *    reintenta con la nota «no falló nada» y la persona lee la segunda vuelta; si el turno sí pidió herramientas, no dispara.
 *
 * El modelo es un Http::fake: ningún test sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class L2_Correccion_corta_del_articulo_Test extends EmpresaTestCase
{
    /** El texto que escribió el modelo en el caso real. */
    const FALLA_INVENTADA = 'No pude cambiarlo: el proceso no llegó a ejecutarse. Puede deberse a que la memoria se cortó. Decime «poné 25 % de margen» y lo hago en el acto.';

    /** @var \App\Models\User */
    protected $dueno;

    /** @var \App\Models\Article */
    protected $whisky;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-l2',
            'services.deepseek.model'          => 'deepseek-general-l2',
            'services.deepseek.model_agil'     => 'deepseek-flash-l2',
            'services.deepseek.model_profundo' => 'deepseek-pro-l2',
            'broadcasting.default'             => 'null',
        ]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'resuelto']);
        $this->dueno = User::find($this->dueno->id);

        $this->actingAs($this->dueno, 'web');

        $this->whisky = Article::create([
            'name'            => 'WHISKY JACK DANIELS GENTLEMAN 750',
            'user_id'         => $this->dueno->id,
            'status'          => 'active',
            'cost'            => 57250,
            'percentage_gain' => 20,
            'final_price'     => 68700,
            'stock'           => 10,
            'iva_id'          => 2,
        ]);
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * La conversación del caso real: edición confirmada del whisky, consulta de margen y el pedido corto; el assistant del turno
     * queda pendiente. `$con_edicion = false` arma lo mismo sin la edición (nadie tocó el artículo).
     *
     * @param  string  $pedido
     * @param  bool  $con_edicion
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function conversacion($pedido, $con_edicion = true)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $this->mensaje($conversation, 'user', 'quiero que le pongas de costo 57 250 al whisky jack daniels gentleman');
        $edito = $this->mensaje($conversation, 'assistant', 'Listo: el costo quedó en $ 57.250.');

        if ($con_edicion) {

            AiMessageAction::create([
                'ai_conversation_id' => $conversation->id,
                'ai_message_id'      => $edito->id,
                'user_id'            => $this->dueno->id,
                'auth_user_id'       => $this->dueno->id,
                'tipo'               => AiMessageAction::TIPO_EDICION,
                'clave'              => 'edicion:article:' . $this->whisky->id,
                'estado'             => AiMessageAction::ESTADO_CONFIRMADA,
                'datos'              => ['entidad' => 'article', 'registro_id' => $this->whisky->id, 'cambios' => ['cost' => 57250]],
                'presentacion'       => ['titulo' => 'Cambiar WHISKY JACK DANIELS GENTLEMAN 750', 'renglones' => [], 'aviso' => null],
            ]);
        }

        $this->mensaje($conversation, 'user', '¿Cuál es el margen?');
        $this->mensaje($conversation, 'assistant', 'Tiene *20 %* de margen.');
        $this->mensaje($conversation, 'user', $pedido);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /** Un mensaje ya terminado de la conversación. */
    protected function mensaje(AiConversation $conversation, $rol, $contenido)
    {
        return AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => $rol,
            'contenido'            => $contenido,
            'estado'               => 'listo',
            'acciones_habilitadas' => $rol === 'assistant',
        ]);
    }

    /** Una respuesta del modelo simulado. */
    protected function respuesta($stop_reason, array $bloques)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => $stop_reason,
            'content'     => $bloques,
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    protected function end_turn($texto)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]);
    }

    protected function tool_use($nombre, array $input)
    {
        return $this->respuesta('tool_use', [['type' => 'tool_use', 'id' => 'toolu_l2_' . uniqid(), 'name' => $nombre, 'input' => $input]]);
    }

    /** El modelo contesta las respuestas dadas, en orden; agotadas, un 500 (una llamada de más queda grabada). */
    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (L2)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /** Los cuerpos que se le mandaron al modelo. */
    protected function bodies_enviados()
    {
        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $bodies[] = json_decode($par[0]->body(), true);
            }
        }

        return $bodies;
    }

    /** El último mensaje de un cuerpo como texto (strings y bloques `text` / `tool_result`). */
    protected function ultimo_turno_como_texto(array $body)
    {
        $ultimo = $body['messages'][count($body['messages']) - 1];

        if (is_string($ultimo['content'])) {
            return $ultimo['content'];
        }

        $textos = [];

        foreach ($ultimo['content'] as $bloque) {
            if (($bloque['type'] ?? '') === 'text') {
                $textos[] = $bloque['text'];
            }

            if (($bloque['type'] ?? '') === 'tool_result') {
                $textos[] = is_string($bloque['content']) ? $bloque['content'] : json_encode($bloque['content']);
            }
        }

        return implode("\n", $textos);
    }

    // ---------------------------------------------------------------------
    // CA8 — la nota con el artículo recién tocado
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA8 — «Ponele el 25, no el 20.» después de la edición del whisky: el PRIMER request al modelo lleva, en el último mensaje
     * de la persona, la nota con el nombre del artículo, su id, «margen» y «25».
     *
     * @test
     */
    public function ca8_la_correccion_corta_lleva_la_nota_con_el_articulo_recien_tocado()
    {
        $this->el_modelo_contesta([$this->end_turn('El margen actual es del 20 %.')]);

        list($conversation, $assistant) = $this->conversacion('Ponele el 25, no el 20.');

        (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertNotEmpty($bodies);

        $ultimo = $this->ultimo_turno_como_texto($bodies[0]);

        $this->assertStringContainsString('Ponele el 25, no el 20.', $ultimo);
        $this->assertStringContainsString('corrección corta', $ultimo);
        $this->assertStringContainsString('WHISKY JACK DANIELS GENTLEMAN 750', $ultimo);
        $this->assertStringContainsString('id ' . $this->whisky->id, $ultimo);
        $this->assertStringContainsString('margen', $ultimo);
        $this->assertStringContainsString('25', $ultimo);
        $this->assertStringContainsString('proponer_edicion', $ultimo);
    }

    /**
     * CA8 (contraste) — «Ponele 25 al Rutini» nombra otra cosa y sin una edición reciente del artículo no hay a qué apuntar: en
     * los dos casos el pedido viaja sin la nota. Se exige primero el caso que sí lleva nota para que no pase por no existir.
     *
     * @test
     */
    public function ca8_con_otra_palabra_o_sin_edicion_reciente_no_hay_nota()
    {
        $this->el_modelo_contesta([$this->end_turn('El margen actual es del 20 %.'), $this->end_turn('El margen actual es del 20 %.'), $this->end_turn('El margen actual es del 20 %.')]);

        list($conversation, $assistant) = $this->conversacion('Ponele el 25, no el 20.');
        (new AsistenteIaService())->responder($conversation, $assistant);

        list($conversation_b, $assistant_b) = $this->conversacion('Ponele 25 al Rutini');
        (new AsistenteIaService())->responder($conversation_b, $assistant_b);

        list($conversation_c, $assistant_c) = $this->conversacion('Ponele el 25, no el 20.', false);
        (new AsistenteIaService())->responder($conversation_c, $assistant_c);

        $bodies = $this->bodies_enviados();

        $this->assertGreaterThanOrEqual(3, count($bodies));
        $this->assertStringContainsString('corrección corta', $this->ultimo_turno_como_texto($bodies[0]), 'Primero: el caso real sí lleva nota.');
        $this->assertStringNotContainsString('corrección corta', $this->ultimo_turno_como_texto($bodies[1]), 'Con otra palabra no hay nota.');
        $this->assertStringNotContainsString('corrección corta', $this->ultimo_turno_como_texto($bodies[2]), 'Sin edición reciente no hay nota.');
    }

    // ---------------------------------------------------------------------
    // CA9 — la falla inventada
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA9 — El modelo se excusa con «el proceso no llegó a ejecutarse… la memoria se cortó» sin haber llamado a ninguna
     * herramienta: hay un segundo request con la nota «no falló nada» y la persona lee la segunda vuelta.
     *
     * @test
     */
    public function ca9_la_falla_inventada_sin_herramientas_reintenta_y_no_llega()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::FALLA_INVENTADA),
            $this->tool_use('proponer_edicion', ['entidad' => 'article', 'registro' => $this->whisky->id, 'cambios' => ['percentage_gain' => 25]]),
            $this->end_turn('Te dejé la tarjeta para confirmar: margen del whisky en 25 %.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('Ponele el 25, no el 20.');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertGreaterThanOrEqual(2, count($bodies), 'Hay un segundo request.');
        $this->assertStringContainsString('no falló nada', $this->ultimo_turno_como_texto($bodies[1]));
        $this->assertStringNotContainsString('no llegó a ejecutarse', $texto);
        $this->assertSame('Te dejé la tarjeta para confirmar: margen del whisky en 25 %.', $texto);
    }

    /**
     * CA9 (contraste) — Si en el turno se pidió alguna herramienta, la guarda no dispara: ninguna vuelta lleva la nota.
     *
     * @test
     */
    public function ca9_si_el_turno_pidio_una_herramienta_la_guarda_no_dispara()
    {
        $this->el_modelo_contesta([
            $this->tool_use('proponer_edicion', ['entidad' => 'article', 'registro' => $this->whisky->id, 'cambios' => ['percentage_gain' => 25]]),
            $this->end_turn(self::FALLA_INVENTADA),
        ]);

        list($conversation, $assistant) = $this->conversacion('Ponele el 25, no el 20.');

        (new AsistenteIaService())->responder($conversation, $assistant);

        foreach ($this->bodies_enviados() as $body) {
            $this->assertStringNotContainsString('no falló nada', $this->ultimo_turno_como_texto($body));
        }
    }
}
