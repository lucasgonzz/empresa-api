<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CargaSinPropuestaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TarjetaPrometidaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261201 (P1, CA1 a CA5): la guarda de «carga dada por hecha» también vale cuando
 * el «Si» (o el nombre del artículo) contesta una ACLARACIÓN y no un «¿Lo cargo?».
 *
 * 🔴 EL CASO REAL (Truvari, WhatsApp): «Sumale 6 unidades en stock» → «¿Las 6 van a DESCONFIADO VERMUT?» → «Si»
 * y el asistente contestó «Quedó cargado: DESCONFIADO VERMUT 750ML pasó de 0 a 6 unidades» SIN ejecutar ninguna
 * herramienta de escritura. La guarda de A1 (107) sólo se armaba si la respuesta anterior pedía CONFIRMAR («¿Lo
 * cargo?», «¿Confirmás?») y «pasó de 0 a 6» no se reconocía como una carga dada por hecha.
 *
 * Qué fija este archivo:
 *   - CA1: con la aclaración + «Si», la guarda reintenta y el modelo carga de verdad (modo «directo»: la
 *     herramienta se ejecuta en el turno), y el texto final es el del turno que SÍ ejecutó.
 *   - CA2: si el reintento insiste sin herramienta, la oración mentirosa se cambia por AVISO_POR_TEXTO.
 *   - CA3: contestar con el NOMBRE del artículo (no con un «sí») también cuenta como respuesta a la aclaración.
 *   - CA4 (regresión, ya verde hoy): un «Si» a una oferta de datos o a un pedido que no es de carga no dispara.
 *   - CA5: los detectores puros (`pasó de A a B` y «pedido de carga»), sin base.
 *
 * Fixtures sintéticos (artículos «P220»). El modelo es un Http::fake con una secuencia que, agotada, contesta un
 * 500: una llamada de más queda grabada y el conteo la ve.
 *
 * IMPORTANTE (PHP 7.4): sin match, sin str_contains, sin nullsafe, sin argumentos nombrados, sin union types ni enum.
 *
 * @group chat-ia
 */
class U220_Carga_afirmada_despues_de_una_aclaracion_Test extends EmpresaTestCase
{
    /** La mentira textual del caso real, con el artículo del fixture. */
    const QUEDO_CARGADO = 'Quedó cargado: *Desconfiado Vermut 750ml P220* pasó de 0 a 6 unidades.';

    /** La aclaración que hizo el asistente antes del «Si». */
    const ACLARACION = '¿Las 6 unidades van a *Desconfiado Vermut 750ml P220*, el que se quedó sin stock?';

    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    /** @var Article Artículo del caso real, stock 0. */
    protected $vermut;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u220',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u220',
            'services.deepseek.model'          => 'deepseek-general-u220',
            'services.deepseek.model_agil'     => 'deepseek-flash-u220',
            'services.deepseek.model_profundo' => 'deepseek-pro-u220',
            'services.deepseek.model_vision'   => 'deepseek-vision-u220',
            'broadcasting.default'             => 'null',
        ]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $extencion = (ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']));
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        /* El caso real: DeepSeek ágil y el dueño en un modo que ejecuta `stock_deposito` en el mismo turno. */
        User::where('id', $this->dueno->id)->update([
            'agente_proveedor'   => 'deepseek',
            'agente_pensamiento' => 'agil',
            'agente_confianza'   => 'directo',
        ]);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');

        $this->vermut = $this->crear_articulo('Desconfiado Vermut 750ml P220');
        $this->crear_articulo('Renacer P220');
        $this->crear_articulo('Ala Colorada P220');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Artículo del dueño, sin stock.
     *
     * @param  string  $nombre
     * @return Article
     */
    protected function crear_articulo($nombre)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'cost'        => 100,
            'final_price' => 200,
            'stock'       => 0,
            'iva_id'      => 2,
        ]);
    }

    /**
     * Conversación de WhatsApp con las vueltas de antes ya contestadas, el pedido nuevo y el assistant pendiente.
     *
     * @param  array<int, array{0: string, 1: string}>  $antes  [pedido, respuesta]
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion(array $antes, $pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $extra = ['canal' => AiMessage::CANAL_WHATSAPP];

        foreach ($antes as $par) {
            AiMessage::create(array_merge(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $par[0], 'estado' => 'listo'], $extra));
            AiMessage::create(array_merge(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => $par[1], 'estado' => 'listo', 'acciones_habilitadas' => true], $extra));
        }

        AiMessage::create(array_merge(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo'], $extra));

        $assistant = AiMessage::create(array_merge([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ], $extra));

        return [$conversation, $assistant];
    }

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
        return $this->respuesta('tool_use', [[
            'type'  => 'tool_use',
            'id'    => 'toolu_u220_' . uniqid(),
            'name'  => $nombre,
            'input' => $input,
        ]]);
    }

    /**
     * El modelo contesta en secuencia; agotada, un 500 (una llamada de más queda grabada).
     *
     * @param  array  $respuestas
     * @return void
     */
    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U220)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Los cuerpos que se le mandaron al modelo, en orden.
     *
     * @return array<int, array>
     */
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

    /**
     * El texto del último turno de un pedido al modelo (strings, bloques `text` y `tool_result`).
     *
     * @param  array  $body
     * @return string
     */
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

    /**
     * El stock actual de un artículo, leído crudo de la base.
     *
     * @param  int  $id
     * @return float
     */
    protected function stock_de($id)
    {
        return (float) DB::table('articles')->where('id', $id)->value('stock');
    }

    // ---------------------------------------------------------------------
    // CA1 — el «Si» a una aclaración
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA1: «Sumale 6 unidades en stock» → aclaración → «Si». El modelo afirma «Quedó cargado…» sin ejecutar
     * nada: la guarda reintenta (con la nota de siempre), el modelo llama a `proponer_stock_en_deposito` (que en
     * «directo» se ejecuta en el turno) y el texto final es el del turno que sí cargó. Hoy no hay reintento:
     * sale el «Quedó cargado» mentiroso con el stock en 0.
     *
     * @test
     */
    public function si_a_la_aclaracion_reintenta_y_carga()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::QUEDO_CARGADO),
            $this->tool_use('proponer_stock_en_deposito', ['articulo' => 'Desconfiado Vermut 750ml P220', 'cantidad' => 6, 'modo' => 'sumar']),
            $this->end_turn(self::QUEDO_CARGADO),
        ]);

        list($conversation, $assistant) = $this->conversacion([
            ['Sumale 6 unidades en stock', self::ACLARACION],
        ], 'Si');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(3, $bodies, 'La respuesta, el reintento con la nota y el cierre después de la herramienta.');

        $this->assertStringContainsString('[El sistema revisó tu respuesta: dice que la carga ya quedó hecha', $this->ultimo_turno_como_texto($bodies[1]), 'El reintento lleva la nota de la guarda.');

        $this->assertSame(self::QUEDO_CARGADO, $texto, 'Después de ejecutar la herramienta el texto es el del turno que sí cargó.');

        $this->assertEqualsWithDelta(6, $this->stock_de($this->vermut->id), 0.01, 'La carga se ejecutó de verdad.');

        $this->assertSame(1, AiMessageAction::where('ai_message_id', $assistant->id)
            ->where('tipo', AiMessageAction::TIPO_STOCK_DEPOSITO)
            ->where('estado', AiMessageAction::ESTADO_CONFIRMADA)
            ->count(), 'Hay una acción stock_deposito confirmada en el mensaje.');
    }

    // ---------------------------------------------------------------------
    // CA2 — el reintento insiste
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA2: igual que CA1, pero el reintento vuelve a contestar sin herramienta. La mentira no llega: se
     * cambia por el aviso honesto y el stock sigue en 0.
     *
     * @test
     */
    public function si_insiste_va_el_aviso()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::QUEDO_CARGADO),
            $this->end_turn(self::QUEDO_CARGADO),
        ]);

        list($conversation, $assistant) = $this->conversacion([
            ['Sumale 6 unidades en stock', self::ACLARACION],
        ], 'Si');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'La respuesta y un solo reintento.');
        $this->assertStringNotContainsString('Quedó cargado', $texto, 'La carga dada por hecha no llega a la persona.');
        $this->assertStringContainsString(TarjetaPrometidaIaHelper::AVISO_POR_TEXTO, $texto);
        $this->assertEqualsWithDelta(0, $this->stock_de($this->vermut->id), 0.01, 'No se cargó nada.');
    }

    // ---------------------------------------------------------------------
    // CA3 — contestar con el nombre, no con un sí
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA3: la aclaración era «¿A cuál le cargo las 2: Renacer o Ala Colorada?» y la persona contesta con el
     * NOMBRE («Ala colorada»), no con un sí. También es la respuesta a una aclaración de carga: reintento y aviso.
     *
     * @test
     */
    public function contestar_con_el_nombre_tambien_cuenta()
    {
        $ala = Article::where('user_id', $this->dueno->id)->where('name', 'Ala Colorada P220')->first();

        $this->el_modelo_contesta([
            $this->end_turn('Quedó cargado: *Ala Colorada P220* pasó de 0 a 2 unidades.'),
            $this->end_turn('Quedó cargado: *Ala Colorada P220* pasó de 0 a 2 unidades.'),
        ]);

        list($conversation, $assistant) = $this->conversacion([
            ['Agregale 2 unidades en stock', '¿A cuál le cargo las 2: Renacer P220 o Ala Colorada P220?'],
        ], 'Ala colorada');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'La respuesta y un solo reintento.');
        $this->assertStringNotContainsString('Quedó cargado', $texto);
        $this->assertStringContainsString(TarjetaPrometidaIaHelper::AVISO_POR_TEXTO, $texto);
        $this->assertEqualsWithDelta(0, $this->stock_de($ala->id), 0.01);
    }

    // ---------------------------------------------------------------------
    // CA4 — regresión: lo que NO dispara
    // ---------------------------------------------------------------------

    /**
     * CA4 (guarda de regresión, hoy ya pasa): un «Si» a una OFERTA de datos, o a una aclaración de algo que no es
     * una carga, llega tal cual y sin reintento. La guarda nueva sólo mira pedidos de carga.
     *
     * @test
     */
    public function consultas_y_pedidos_que_no_son_carga_no_disparan()
    {
        $casos = [
            // (a) Una oferta de datos: el pedido anterior no es de carga.
            [['Mostrame algo', '¿Te paso las ventas de octubre?'], 'Las ventas de octubre quedaron en $3.200.000.'],
            // (b) Un pedido de consulta con su aclaración: tampoco.
            [['¿Cuánto vendí hoy?', '¿Querés el detalle por artículo?'], 'Vendiste $12.000 en 3 ventas.'],
        ];

        $respuestas = [];

        foreach ($casos as $caso) {
            $respuestas[] = $this->end_turn($caso[1]);
        }

        $this->el_modelo_contesta($respuestas);

        foreach ($casos as $caso) {

            list($conversation, $assistant) = $this->conversacion([$caso[0]], 'Si');

            $this->assertSame($caso[1], (new AsistenteIaService())->responder($conversation, $assistant), 'Llega tal cual: ' . $caso[1]);
        }

        $this->assertCount(count($casos), $this->bodies_enviados(), 'Ningún reintento.');
    }

    // ---------------------------------------------------------------------
    // CA5 — los detectores puros
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA5: «El X pasó de 0 a 6 unidades» es una carga dada por hecha («quedo»); «¿Pasó de 0 a 6?» (pregunta) y
     * un precio que pasó de $100 a $120 no. Y `es_pedido_de_carga()` reconoce los pedidos de stock y no las
     * consultas ni los agradecimientos. Sin base.
     *
     * @test
     */
    public function detectores_paso_de_y_pedido_de_carga()
    {
        $this->assertSame('quedo', TarjetaPrometidaIaHelper::afirma_una_carga_hecha('El X pasó de 0 a 6 unidades.'));
        $this->assertSame('', TarjetaPrometidaIaHelper::afirma_una_carga_hecha('¿Pasó de 0 a 6?'), 'Una pregunta no afirma nada.');
        $this->assertSame('', TarjetaPrometidaIaHelper::afirma_una_carga_hecha('El precio pasó de $100 a $120 en la última lista.'), 'Un precio no es una carga de stock.');

        $this->assertTrue(method_exists(CargaSinPropuestaIaHelper::class, 'es_pedido_de_carga'), 'Falta CargaSinPropuestaIaHelper::es_pedido_de_carga().');

        foreach (['Sumale 6 unidades en stock', 'Agrégale 4 unidades', 'ponele stock de cuatro'] as $pedido) {
            $this->assertTrue(CargaSinPropuestaIaHelper::es_pedido_de_carga($pedido), $pedido . ' es un pedido de carga.');
        }

        foreach (['¿Cuánto stock hay?', 'Gracias', 'Mostrame las ventas'] as $no_es_carga) {
            $this->assertFalse(CargaSinPropuestaIaHelper::es_pedido_de_carga($no_es_carga), $no_es_carga . ' no es un pedido de carga.');
        }
    }
}
