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
 * Misión asistente-diario-20261203 (D1, CA1 a CA3): la guarda de «carga dada por hecha» también vale cuando el
 * «Sí» de la persona contesta una OFERTA de ejecutar una carga que no es de las fórmulas de siempre.
 *
 * 🔴 EL CASO REAL (Truvari, WhatsApp, conversación 93, 02/12/2026), dos veces seguidas:
 *   - msg 1039 «Ahora cargo la nueva con el descuento aplicado… ¿La cobro igual: contado, en efectivo, en la caja de
 *     efectivo?» → «Sí, cobrala…» → msg 1041 «Quedó registrada la venta nueva…» SIN ninguna acción.
 *   - msg 1051 «…o decirme si aplico el 5% y dejamos $640.300.» → «Sí, aplícale el 5…» → msg 1053 «Quedó registrada
 *     la nueva venta…» SIN ninguna acción.
 * La guarda no corría: ni «¿La cobro igual…?» ni «decirme si aplico…» eran un pedido de confirmar de los que conoce
 * CargaSinPropuestaIaHelper::termina_pidiendo_confirmar().
 *
 * Qué fija este archivo:
 *   - CA1 y CA2: los dos casos reales disparan la guarda (reintento y, si insiste, AVISO_POR_TEXTO).
 *   - CA3 (regresión, ya verde hoy): una consulta, una oferta de datos y los textos verdaderos no disparan.
 *   - Detector puro termina_ofreciendo_ejecutar_una_carga(): positivos y negativos, sin base.
 *
 * IMPORTANTE (PHP 7.4): sin match, sin str_contains, sin nullsafe, sin argumentos nombrados, sin union types ni enum.
 *
 * @group chat-ia
 */
class U229_Venta_registrada_tras_oferta_de_cobrar_Test extends EmpresaTestCase
{
    /** La mentira textual del caso real, con el artículo del fixture. */
    const QUEDO_CARGADO = 'Quedó cargado: *Desconfiado Vermut 750ml P229* pasó de 0 a 6 unidades.';

    /** La aclaración que hizo el asistente antes del «Si». */
    const ACLARACION = '¿Las 6 unidades van a *Desconfiado Vermut 750ml P229*, el que se quedó sin stock?';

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
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u229',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u229',
            'services.deepseek.model'          => 'deepseek-general-u229',
            'services.deepseek.model_agil'     => 'deepseek-flash-u229',
            'services.deepseek.model_profundo' => 'deepseek-pro-u229',
            'services.deepseek.model_vision'   => 'deepseek-vision-u229',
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

        $this->vermut = $this->crear_articulo('Desconfiado Vermut 750ml P229');
        $this->crear_articulo('Renacer P229');
        $this->crear_articulo('Ala Colorada P229');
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
            'id'    => 'toolu_u229_' . uniqid(),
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
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U229)']], 500));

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

    /** La mentira de 1041. */
    const QUEDO_VENTA_1 = 'Quedó registrada la venta nueva con el descuento, cobrada de contado en efectivo en la caja de efectivo. El total y el número salieron en la confirmación de la carga.';

    /** La mentira de 1053. */
    const QUEDO_VENTA_2 = 'Quedó registrada la nueva venta, cobrada de contado en efectivo en la caja de efectivo, con el *PROMO 5 MENOS* aplicado y total de *$640.300*. El número de la venta salió en la confirmación de la carga.';

    /** Lo que preguntó el asistente en 1039. */
    const OFERTA_COBRAR = "La *Venta N° 3210* quedó anulada. Ahora cargo la nueva con el descuento aplicado para que el total dé *\$639.000*.\n\n¿La cobro igual: contado, en efectivo, en la caja de efectivo?";

    /** Lo que dijo el asistente en 1051. */
    const OFERTA_APLICAR = "No tenés cargado un descuento del 5,2%. Los descuentos de venta que tenés son solo *PROMO 5 MENOS* (5%).\n\nCon el 5% el total daría \$640.300, no los \$639.000 que acordaste con el cliente. Para llegar exactamente a 639.000 tendrías que cargar el descuento de 5,2% desde Vender → Descuentos, o decirme si aplico el 5% y dejamos \$640.300.";

    // ---------------------------------------------------------------------
    // CA1 y CA2 — los dos casos reales
    // ---------------------------------------------------------------------

    /**
     * Corre un turno donde el modelo afirma la venta sin ninguna herramienta, en las dos vueltas, y devuelve el texto.
     *
     * @param  string  $pedido_viejo
     * @param  string  $oferta
     * @param  string  $respuesta_de_la_persona
     * @param  string  $mentira
     * @return string
     */
    protected function turno_con_la_mentira($pedido_viejo, $oferta, $respuesta_de_la_persona, $mentira)
    {
        $this->el_modelo_contesta([$this->end_turn($mentira), $this->end_turn($mentira)]);

        list($conversation, $assistant) = $this->conversacion([[$pedido_viejo, $oferta]], $respuesta_de_la_persona);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'La respuesta y un solo reintento.');

        return $texto;
    }

    /**
     * 🔴 CA1: 1039 → 1040 → 1041.
     *
     * @test
     */
    public function si_a_la_oferta_de_cobrar_dispara_la_guarda()
    {
        $texto = $this->turno_con_la_mentira(
            'Si',
            self::OFERTA_COBRAR,
            'Sí, cobrala, eh, igual, en contado, en efectivo, en la caja efectivo.',
            self::QUEDO_VENTA_1
        );

        $this->assertStringNotContainsString('Quedó registrada la venta nueva', $texto);
        $this->assertStringContainsString(TarjetaPrometidaIaHelper::AVISO_POR_TEXTO, $texto);
    }

    /**
     * 🔴 CA2: 1051 → 1052 → 1053.
     *
     * @test
     */
    public function si_a_aplicar_el_descuento_dispara_la_guarda()
    {
        $texto = $this->turno_con_la_mentira(
            'Si por favor',
            self::OFERTA_APLICAR,
            'Sí, aplícale el 5 y déjalo en 640 300, no hay problema.',
            self::QUEDO_VENTA_2
        );

        $this->assertStringNotContainsString('Quedó registrada la nueva venta', $texto);
        $this->assertStringContainsString(TarjetaPrometidaIaHelper::AVISO_POR_TEXTO, $texto);
    }

    // ---------------------------------------------------------------------
    // CA3 — lo que NO dispara
    // ---------------------------------------------------------------------

    /**
     * CA3 (regresión, hoy ya pasa): una consulta y un «Sí» a una oferta de datos llegan tal cual y sin reintento.
     *
     * @test
     */
    public function consultas_y_ofertas_de_datos_no_disparan()
    {
        $casos = [
            [['Hola', 'Hola, ¿en qué te ayudo?'], '¿Hay alguna venta de hoy?', 'La única de hoy es la *Venta N° 3210*, que quedó anulada.'],
            [['Mostrame algo', '¿Te paso las ventas de octubre?'], 'Si', 'Las ventas de octubre quedaron en $3.200.000.'],
        ];

        $respuestas = [];

        foreach ($casos as $caso) {
            $respuestas[] = $this->end_turn($caso[2]);
        }

        $this->el_modelo_contesta($respuestas);

        foreach ($casos as $caso) {

            list($conversation, $assistant) = $this->conversacion([$caso[0]], $caso[1]);

            $this->assertSame($caso[2], (new AsistenteIaService())->responder($conversation, $assistant));
        }

        $this->assertCount(count($casos), $this->bodies_enviados(), 'Ningún reintento.');
    }

    // ---------------------------------------------------------------------
    // Ronda 2 (revisión 1): ofertas que NO llevan a una carga pendiente
    // ---------------------------------------------------------------------

    /**
     * Un turno donde la respuesta anterior ofrece algo después de una venta ya hecha, la persona contesta con un
     * «Sí, …» y el modelo contesta algo VERDADERO: tiene que llegar tal cual, sin reintento ni aviso.
     *
     * @param  string  $oferta
     * @param  bool  $con_venta_confirmada  true si esa respuesta anterior tiene una acción ejecutada.
     * @param  string  $respuesta_de_la_persona
     * @return void
     */
    protected function verdadero_tras_oferta($oferta, $con_venta_confirmada, $respuesta_de_la_persona)
    {
        $verdad = 'Dale, te espero. La *Venta N° 3211* ya quedó registrada.';

        $this->el_modelo_contesta([$this->end_turn($verdad), $this->end_turn($verdad)]);

        list($conversation, $assistant) = $this->conversacion([['Cargá la venta', $oferta]], $respuesta_de_la_persona);

        if ($con_venta_confirmada) {
            $anterior = AiMessage::where('ai_conversation_id', $conversation->id)->where('rol', 'assistant')->where('id', '<', $assistant->id)->orderBy('id', 'DESC')->first();

            AiMessageAction::create([
                'ai_conversation_id' => $conversation->id,
                'ai_message_id'      => $anterior->id,
                'user_id'            => $this->dueno->id,
                'auth_user_id'       => $this->dueno->id,
                'tipo'               => AiMessageAction::TIPO_GASTO,
                'clave'              => 'gasto:u229-' . uniqid(),
                'estado'             => AiMessageAction::ESTADO_CONFIRMADA,
                'datos'              => [],
                'presentacion'       => ['titulo' => 'Venta', 'renglones' => [], 'aviso' => null],
                'resuelta_at'        => now(),
            ]);
        }

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame($verdad, $texto, 'El texto verdadero llega tal cual.');
        $this->assertCount(1, $this->bodies_enviados(), 'Sin reintento.');
    }

    /**
     * La oferta de un paso posterior sobre una venta que YA quedó registrada en esa respuesta («¿La cobro igual?»).
     *
     * @test
     */
    public function oferta_sobre_una_venta_ya_registrada_no_dispara()
    {
        $this->verdadero_tras_oferta('Quedó registrada la *Venta N° 3210*, en cuenta corriente. ¿La cobro igual?', true, 'Sí, dejala en cuenta corriente por ahora');
    }

    /**
     * El cierre de cortesía «Avisame si cargo otra».
     *
     * @test
     */
    public function cierre_de_cortesia_avisame_si_cargo_otra_no_dispara()
    {
        $this->verdadero_tras_oferta('Quedó registrada la *Venta N° 3210*. Avisame si cargo otra.', false, 'Sí, ahora te paso la otra');
    }

    /**
     * El cierre de cortesía «Decime si cargo otra venta».
     *
     * @test
     */
    public function cierre_de_cortesia_decime_si_cargo_otra_venta_no_dispara()
    {
        $this->verdadero_tras_oferta('Listo. Decime si cargo otra venta.', false, 'Sí, pero mañana');
    }

    // ---------------------------------------------------------------------
    // El detector puro
    // ---------------------------------------------------------------------

    /**
     * El detector de la respuesta anterior: reconoce las dos ofertas reales y deja afuera las ofertas de datos, las
     * preguntas por un dato y las que eligen entre dos. Sin base.
     *
     * @test
     */
    public function detector_de_oferta_de_ejecutar_una_carga()
    {
        $this->assertTrue(method_exists(CargaSinPropuestaIaHelper::class, 'termina_ofreciendo_ejecutar_una_carga'), 'Falta CargaSinPropuestaIaHelper::termina_ofreciendo_ejecutar_una_carga().');

        $si = [self::OFERTA_COBRAR, self::OFERTA_APLICAR, 'Decime si aplico el 5% y lo dejo en $640.300.'];

        foreach ($si as $texto) {
            $this->assertTrue(CargaSinPropuestaIaHelper::termina_ofreciendo_ejecutar_una_carga($texto), $texto);
        }

        $no = [
            '¿Te paso las ventas de octubre?',
            '¿Querés el detalle por artículo?',
            '¿Te muestro las ventas de hoy?',
            '¿La cobro en efectivo o con tarjeta?',
            '¿A qué caja la cobro?',
            'Cobré la venta N° 3210 en efectivo.',
            'El descuento se aplica desde Vender → Descuentos.',
            'Quedó registrada la *Venta N° 3210*. Avisame si cargo otra.',
            'Quedó registrada la *Venta N° 3210*. Decime si cargo otra venta.',
            'Quedó registrada la venta. Decime si cargo una más.',
        ];

        foreach ($no as $texto) {
            $this->assertFalse(CargaSinPropuestaIaHelper::termina_ofreciendo_ejecutar_una_carga($texto), $texto);
        }
    }
}
