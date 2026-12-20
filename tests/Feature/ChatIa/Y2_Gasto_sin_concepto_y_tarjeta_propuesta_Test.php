<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\ExpenseConcept;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261220, Y2 — el gasto sin concepto y la tarjeta «confirmada» que era una propuesta.
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 210, mensajes 1241–1244). Pablo escribió en un solo mensaje:
 *
 *     CARGAR EN GASTOS $400.000 EN TRANSFERENCIA
 *     381000 DE SISTEMA TRASNFERENCIA
 *     3400000 EN EFECTIVO
 *      500.000 CUENTA CORRIENTE DE TRASCARTON
 *
 * El renglón de los $400.000 no dice de qué es el gasto; «SISTEMA» está en el renglón de al lado. El asistente
 * le puso «PAGO SISTEMA» (la sacó del renglón vecino) y escribió «Ya dejé confirmada una tarjeta»: la tarjeta
 * estaba en `propuesta` y después quedó `reemplazada`. Pablo tuvo que corregirla a ALQUILER.
 *
 * Lo que fija este archivo (CA7 y CA8 del PLAN):
 *
 *  - CA7: con un mensaje de varios renglones con monto, el renglón del gasto que no dice la subcategoría
 *    (y cuya subcategoría sólo aparece en OTRO renglón) no arma tarjeta: pregunta. Con el renglón que sí la
 *    dice, o con un solo renglón, arma;
 *  - CA8: «dejé confirmada una tarjeta» con la acción en `propuesta` se corrige a «dejé una tarjeta para
 *    confirmar»; con la acción realmente confirmada el texto no se toca.
 *
 * 🔴 Ningún test sale a la red: Http::fake con claves e ids de modelo inventados.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types, promoción de constructor,
 * readonly, enum ni #[...].
 *
 * @group chat-ia
 */
class Y2_Gasto_sin_concepto_y_tarjeta_propuesta_Test extends TestCase
{
    use DatabaseTransactions;

    /** El mensaje de Pablo (mensaje 1241), tal cual. */
    const MENSAJE_DE_PABLO = "CARGAR EN GASTOS \$400.000 EN TRANSFERENCIA \n381000 DE SISTEMA TRASNFERENCIA \n3400000 EN EFECTIVO \n 500.000 CUENTA CORRIENTE DE TRASCARTON";

    /** @var User */
    protected $comercio;

    /** @var ExpenseConcept */
    protected $pago_sistema;

    /** @var ExpenseConcept */
    protected $alquiler;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-y2',
            'services.deepseek.model'          => 'deepseek-general-y2',
            'services.deepseek.model_agil'     => 'deepseek-flash-y2',
            'services.deepseek.model_profundo' => 'deepseek-pro-y2',
            'services.deepseek.model_vision'   => 'deepseek-vision-y2',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio gasto sin concepto Y2',
            'company_name' => 'Ferreteria Y2',
            'email'        => 'gasto-y2-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        // Con tarjeta que espera el sí (el modo del caso real).
        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        $this->pago_sistema = $this->subcategoria('PAGO SISTEMA');
        $this->alquiler = $this->subcategoria('ALQUILER');
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Conversación con el último mensaje de la persona y el assistant pendiente.
     *
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
        ]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => $pedido,
            'estado'             => 'listo',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Subcategoría de gasto del comercio.
     *
     * @param  string  $nombre
     * @return ExpenseConcept
     */
    protected function subcategoria($nombre)
    {
        return ExpenseConcept::create([
            'num'     => (int) ExpenseConcept::where('user_id', $this->comercio->id)->max('num') + 1,
            'name'    => $nombre,
            'user_id' => $this->comercio->id,
        ]);
    }

    /**
     * El método de pago «Efectivo» del catálogo global.
     *
     * @return CurrentAcountPaymentMethod
     */
    protected function efectivo()
    {
        $metodo = CurrentAcountPaymentMethod::where('name', 'Efectivo')->whereNull('c_a_payment_method_type_id')->where('id', '!=', 1)->first();

        if (is_null($metodo)) {
            $metodo = CurrentAcountPaymentMethod::create(['name' => 'Efectivo']);
        }

        return $metodo;
    }

    /**
     * El input de proponer_gasto (sin caja: el comercio no tiene ninguna).
     *
     * @param  ExpenseConcept  $subcategoria
     * @param  float  $monto
     * @return array
     */
    protected function input_de_gasto(ExpenseConcept $subcategoria, $monto)
    {
        return [
            'subcategoria_id' => $subcategoria->id,
            'monto'           => $monto,
            'pagos'           => [['metodo_de_pago_id' => $this->efectivo()->id]],
        ];
    }

    /**
     * Llama a una herramienta por el mismo camino que el loop del servicio.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $herramienta
     * @param  array  $input
     * @return array
     */
    protected function herramienta($conversation, $assistant, $herramienta, array $input)
    {
        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_y2_' . uniqid(),
            'name'  => $herramienta,
            'input' => $input,
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], 'La herramienta devolvió una falla técnica: ' . $resultados[0]['content']);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * @param  string  $texto
     * @return array
     */
    protected function end_turn($texto)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $texto]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    /**
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function tool_use($nombre, array $input)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'tool_use',
            'content'     => [['type' => 'tool_use', 'id' => 'toolu_y2_' . uniqid(), 'name' => $nombre, 'input' => $input]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    /**
     * Secuencia que, al agotarse, contesta un 500 (una llamada de más queda grabada y se cuenta).
     *
     * @return \Illuminate\Http\Client\ResponseSequence
     */
    protected function secuencia()
    {
        return Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (Y2)']], 500));
    }

    /**
     * @param  AiMessage  $assistant
     * @return int
     */
    protected function tarjetas_de($assistant)
    {
        return AiMessageAction::where('ai_message_id', $assistant->id)->count();
    }

    // ---------------------------------------------------------------------
    // CA7 — el renglón sin concepto
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA7: el renglón de los $400.000 no dice de qué es el gasto; «SISTEMA» está en el renglón de al lado.
     * Con la subcategoría PAGO SISTEMA para $400.000 no se arma tarjeta: se pregunta la subcategoría.
     *
     * @test
     */
    public function renglon_sin_concepto_pregunta()
    {
        list($conversation, $assistant) = $this->conversacion(self::MENSAJE_DE_PABLO);

        $r = $this->herramienta($conversation, $assistant, 'proponer_gasto', $this->input_de_gasto($this->pago_sistema, 400000));

        $this->assertFalse($r['ok'], 'El renglón de $400.000 no dice de qué es: tenía que preguntar y no armar la tarjeta. ' . json_encode($r));
        $this->assertArrayHasKey('faltan', $r);
        $this->assertStringContainsString('qué subcategoría de gasto es', $r['faltan'][0]);
        $this->assertStringContainsString('400.000', $r['faltan'][0]);

        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'No se crea ninguna tarjeta.');
    }

    /**
     * CA7: el renglón de los $381.000 sí dice «SISTEMA»: con PAGO SISTEMA arma la tarjeta como siempre.
     *
     * @test
     */
    public function renglon_con_concepto_arma()
    {
        list($conversation, $assistant) = $this->conversacion(self::MENSAJE_DE_PABLO);

        $r = $this->herramienta($conversation, $assistant, 'proponer_gasto', $this->input_de_gasto($this->pago_sistema, 381000));

        $this->assertTrue($r['ok'], 'El renglón de $381.000 dice «SISTEMA»: la tarjeta se arma. ' . json_encode($r));
        $this->assertSame(1, $this->tarjetas_de($assistant));
    }

    /**
     * CA7: con un solo renglón no hay renglón vecino de donde sacar nada: «ACLARAR EN EL DE 400.000 QUE ES
     * ALQUILER» con ALQUILER arma la tarjeta.
     *
     * @test
     */
    public function un_solo_renglon_arma()
    {
        list($conversation, $assistant) = $this->conversacion('ACLARAR EN EL DE 400.000 QUE ES ALQUILER');

        $r = $this->herramienta($conversation, $assistant, 'proponer_gasto', $this->input_de_gasto($this->alquiler, 400000));

        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(1, $this->tarjetas_de($assistant));
    }

    /**
     * CA7 (item 7 del PLAN): la descripción de `proponer_gasto` termina con la regla de no sacar la
     * subcategoría de otro renglón.
     *
     * @test
     */
    public function la_descripcion_de_proponer_gasto_trae_la_regla()
    {
        $herramientas = (new AsistenteIaService())->build_tools(true, false, $this->comercio, true);

        $descripcion = null;

        foreach ($herramientas as $herramienta) {
            if ($herramienta['name'] === 'proponer_gasto') {
                $descripcion = $herramienta['description'];
            }
        }

        $this->assertNotNull($descripcion, 'proponer_gasto no está entre las herramientas.');
        $this->assertStringContainsString('Si la persona no dijo de qué es el gasto, preguntá la subcategoría: nunca la saques de otro renglón del mensaje.', $descripcion);
    }

    // ---------------------------------------------------------------------
    // CA8 — «confirmada» en una propuesta
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA8: el modelo deja la tarjeta (queda en `propuesta`) y escribe «Ya dejé confirmada una tarjeta». La
     * persona lee «dejé una tarjeta para confirmar»; la acción sigue en `propuesta`.
     *
     * @test
     */
    public function confirmada_en_una_propuesta_se_corrige()
    {
        Http::fake([
            'api.deepseek.com/*' => $this->secuencia()
                ->push($this->tool_use('proponer_gasto', $this->input_de_gasto($this->alquiler, 400000)), 200)
                ->push($this->end_turn('Ya dejé confirmada una tarjeta: gasto de $400.000 en ALQUILER.'), 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversation, $assistant) = $this->conversacion('cargame el alquiler de 400000 en efectivo');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame('Ya dejé una tarjeta para confirmar: gasto de $400.000 en ALQUILER.', $texto);

        $tarjeta = AiMessageAction::where('ai_message_id', $assistant->id)->first();

        $this->assertNotNull($tarjeta);
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->estado_guardado(), 'La tarjeta sigue esperando el sí.');
        $this->assertCount(2, Http::recorded(), 'La corrección es una sustitución: no gasta el reintento.');
    }

    /**
     * CA8: con la acción realmente confirmada (en directo el gasto se confirma en el turno) el texto no se toca.
     *
     * @test
     */
    public function confirmada_de_verdad_no_se_toca()
    {
        $this->comercio->agente_confianza = 'directo';
        $this->comercio->save();

        Http::fake([
            'api.deepseek.com/*' => $this->secuencia()
                ->push($this->tool_use('proponer_gasto', $this->input_de_gasto($this->alquiler, 400000)), 200)
                ->push($this->end_turn('Quedó confirmado el gasto de $400.000 en ALQUILER.'), 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversation, $assistant) = $this->conversacion('cargame el alquiler de 400000 en efectivo');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $tarjeta = AiMessageAction::where('ai_message_id', $assistant->id)->first();

        $this->assertNotNull($tarjeta);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $tarjeta->estado_guardado(), 'En directo el gasto se confirma en el turno.');
        $this->assertSame('Quedó confirmado el gasto de $400.000 en ALQUILER.', $texto);
    }
}
