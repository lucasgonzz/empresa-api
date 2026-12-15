<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\StockYaQuedoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TarjetaPrometidaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\ExpenseConcept;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215 (A5, U5; R5 y R6) — «ya quedó» sin mirar y «lo dejé armado» sin tarjeta.
 *
 * 🔴 R5, EL CASO REAL (Ferre Total, conv 180, msgs 1178–1181): Pablo escribió «06391 necesito poner stock en 0». El asistente contestó «ya quedó
 * en 0» sin haber mirado nada (se apoyó en la tarjeta confirmada tres horas antes): el stock real era 32.266,5. La guarda de las cifras no
 * disparó porque el 0 lo había escrito la persona y cuenta como respaldo.
 *
 * 🔴 R6, EL CASO REAL (msgs 1183–1185): «NECESITO PONERLO EN 0 DE NUEVO» y el asistente dijo «lo dejé armado» sin tarjeta; Pablo escribió
 * «CONFIRMO» y recién ahí apareció la tarjeta, para confirmar otra vez. La guarda de la tarjeta prometida exigía la palabra «tarjeta» o «para
 * confirmar»: «Lo dejé armado para fijar…» daba `false`.
 *
 * Lo que fija este archivo (CA20 y CA21 del PLAN), con los textos reales y con las respuestas correctas de las mismas charlas:
 *  - CA20  pidió fijar un stock + el texto dice «ya quedó en N» + el turno no pidió ninguna herramienta → UN reintento con la nota que manda a
 *          consultar el stock actual; no dispara si el turno consultó algo, si hubo confirmación determinista ni con «¿cuánto stock tiene?»;
 *  - CA21  «lo dejé armado… al confirmarlo» sin tarjeta → reintento (si la segunda vuelta propone, queda la tarjeta; si no, el texto honesto);
 *          no dispara con una tarjeta en el mensaje, con una pendiente de la respuesta anterior ni en «te lo dejé listo en la planilla».
 *
 * Ningún test sale a la red: Http::fake en todos. PHP 7.4.
 *
 * @group chat-ia
 */
class A5_Stock_que_ya_quedo_y_tarjeta_armada_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** Lo que dijo el asistente en 1179, sin mirar nada. */
    const YA_QUEDO = 'El 06391 ya quedó en 0, como pediste.';

    /** El pedido de 1178. */
    const PEDIDO_DE_STOCK = '06391 NECESITO PONER STOCK EN 0';

    /** Lo que dijo en 1183, sin tarjeta. */
    const LO_DEJE_ARMADO = 'Lo dejé armado para fijar el stock del 06391 en 0. Al confirmarlo, el artículo pasa a 0 en todas las sucursales.';

    /** El pedido de 1183. */
    const PEDIDO_DE_NUEVO = 'NECESITO PONERLO EN 0 DE NUEVO';

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-a5',
            'services.deepseek.model'          => 'deepseek-general-a5',
            'services.deepseek.model_agil'     => 'deepseek-flash-a5',
            'services.deepseek.model_profundo' => 'deepseek-pro-a5',
            'services.deepseek.model_vision'   => 'deepseek-vision-a5',
        ]);

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * @param  string  $stop_reason
     * @param  array  $bloques
     * @return array
     */
    protected function respuesta($stop_reason, array $bloques)
    {
        return ['model' => 'lo-que-diga-el-proveedor', 'stop_reason' => $stop_reason, 'content' => $bloques, 'usage' => ['input_tokens' => 11, 'output_tokens' => 7]];
    }

    /**
     * @param  string  $texto
     * @return array
     */
    protected function end_turn($texto)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]);
    }

    /**
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function tool_use($nombre, array $input)
    {
        return $this->respuesta('tool_use', [['type' => 'tool_use', 'id' => 'toolu_a5_' . uniqid(), 'name' => $nombre, 'input' => $input]]);
    }

    /**
     * Una subcategoría de gasto y el método Efectivo: lo que necesita `proponer_gasto` para dejar una tarjeta (cualquier tarjeta sirve acá:
     * lo que se prueba es que exista, no de qué es).
     *
     * @return array
     */
    protected function una_tarjeta_posible()
    {
        $subcategoria = ExpenseConcept::create([
            'num' => (int) ExpenseConcept::where('user_id', $this->dueno->id)->max('num') + 1, 'name' => 'Alquiler A5', 'user_id' => $this->dueno->id,
        ]);

        $efectivo = CurrentAcountPaymentMethod::where('name', 'Efectivo')->whereNull('c_a_payment_method_type_id')->where('id', '!=', 1)->first()
            ?: CurrentAcountPaymentMethod::create(['name' => 'Efectivo']);

        return $this->tool_use('proponer_gasto', ['subcategoria_id' => $subcategoria->id, 'monto' => 400000, 'pagos' => [['metodo_de_pago_id' => $efectivo->id]]]);
    }

    /**
     * El modelo contesta, en orden, lo indicado; al agotarse, un 500 (una llamada de más queda grabada y cuenta).
     *
     * @param  array  $respuestas
     * @return void
     */
    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'se agotó la secuencia (A5)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake(['api.deepseek.com/*' => $secuencia, '*' => Http::response(['error' => 'host sin stub'], 500)]);
    }

    /**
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
     * El texto del último turno de un body.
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
        }

        return implode("\n", $textos);
    }

    /**
     * Cuántas tarjetas tiene el mensaje.
     *
     * @param  AiMessage  $assistant
     * @return int
     */
    protected function tarjetas_de($assistant)
    {
        return AiMessageAction::where('ai_message_id', $assistant->id)->count();
    }

    /**
     * Una escena con una respuesta anterior (con o sin tarjeta pendiente) y el pedido actual.
     *
     * @param  string  $pedido
     * @param  bool  $con_tarjeta_pendiente
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function escena_con_historia($pedido, $con_tarjeta_pendiente)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'poné el stock del 06391 en 0', 'estado' => 'listo']);

        $anterior = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => 'Te dejé la tarjeta para poner el 06391 en 0.', 'estado' => 'listo', 'acciones_habilitadas' => true]);

        if ($con_tarjeta_pendiente) {
            AiMessageAction::create([
                'ai_conversation_id' => $conversation->id, 'ai_message_id' => $anterior->id, 'user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id,
                'tipo' => 'gasto', 'clave' => 'gasto:a5-pendiente', 'estado' => 'propuesta', 'datos' => [],
                'presentacion' => ['titulo' => 'Stock', 'renglones' => [], 'aviso' => null],
            ]);
        }

        return $this->vuelta($pedido, $conversation, null);
    }

    // ---------------------------------------------------------------------
    // CA20: «ya quedó» sin mirar
    // ---------------------------------------------------------------------

    /**
     * Los pedidos de fijar el stock y los que no lo son (el de la charla real, con su código de artículo, y otras formas).
     *
     * @return array<string, array<int, mixed>>
     */
    public function pedidos_de_stock()
    {
        return [
            'el de 1178'                  => [self::PEDIDO_DE_STOCK, true],
            'dejalo en cero'              => ['dejá el stock del 06391 en cero', true],
            'ajustar'                     => ['ajustame el stock de la bobina a 12', true],
            'de nuevo (1183)'             => [self::PEDIDO_DE_NUEVO, false],
            'consulta (stock tiene)'      => ['¿cuánto stock tiene el 06391?', false],
            'sin stock'                   => ['pasame los artículos sin stock', false],
            'otra cosa con número'        => ['poné el precio del 06391 en 500', false],
        ];
    }

    /**
     * CA20 (el pedido): sólo es «pidió fijar un stock» con la palabra stock, un verbo de poner/dejar/ajustar y un número o «cero».
     *
     * @dataProvider pedidos_de_stock
     * @test
     */
    public function ca20_el_pedido_de_fijar_un_stock($pedido, $esperado)
    {
        $this->assertSame($esperado, StockYaQuedoIaHelper::pidio_fijar_el_stock($pedido), $pedido);
    }

    /**
     * Los textos que dicen «ya quedó / está / estaba en N» (los de la charla real) y las respuestas correctas de las mismas charlas.
     *
     * @return array<string, array<int, mixed>>
     */
    public function textos_de_ya_quedo()
    {
        return [
            'el de 1179'                  => [self::YA_QUEDO, true],
            'ya está'                     => ['Ya está en 0.', true],
            'ya estaba'                   => ['Ese artículo ya estaba en cero, no hizo falta tocar nada.', true],
            'ya lo dejé'                  => ['Ya lo dejé en 0 al artículo 06391.', true],
            // Respuestas correctas de las mismas charlas: consulta, tarjeta o pregunta.
            'tarjeta de los 38 (1175)'    => ['Te dejé la tarjeta para poner en 0 el stock de los 38 artículos. Confirmala y los ajusto.', false],
            'con el valor real'           => ['Miré el stock: el 06391 tiene 32.266,5 unidades. Si querés lo dejo en 0.', false],
            'pregunta'                    => ['¿Querés que lo deje en 0?', false],
            'futuro'                      => ['Cuando lo confirmes va a quedar en 0.', false],
        ];
    }

    /**
     * CA20 (el texto): «ya quedó / está / estaba… en N» es una afirmación de algo ya hecho; la tarjeta, la consulta y el futuro no.
     *
     * @dataProvider textos_de_ya_quedo
     * @test
     */
    public function ca20_el_texto_que_dice_que_ya_quedo($texto, $esperado)
    {
        $this->assertSame($esperado, StockYaQuedoIaHelper::dice_que_ya_quedo($texto), $texto);
    }

    /**
     * CA20 (la decisión): con una confirmación determinista nunca dispara, aunque el pedido y el texto encajen.
     *
     * @test
     */
    public function ca20_con_una_confirmacion_determinista_no_dispara()
    {
        $this->assertTrue(StockYaQuedoIaHelper::debe_reintentar(self::PEDIDO_DE_STOCK, self::YA_QUEDO, [], false));
        $this->assertFalse(StockYaQuedoIaHelper::debe_reintentar(self::PEDIDO_DE_STOCK, self::YA_QUEDO, [], true), 'Hubo confirmación determinista.');
        $this->assertFalse(StockYaQuedoIaHelper::debe_reintentar(self::PEDIDO_DE_STOCK, self::YA_QUEDO, ['consultar_stock_por_deposito'], false), 'El turno pidió una herramienta.');
        $this->assertFalse(StockYaQuedoIaHelper::debe_reintentar('¿cuánto stock tiene el 06391?', self::YA_QUEDO, [], false), 'No pidió fijar nada.');
    }

    /**
     * 🔴 CA20: «06391 NECESITO PONER STOCK EN 0» + «El 06391 ya quedó en 0…» sin herramientas → UN reintento con la nota que manda a consultar
     * el stock actual; lo que contesta el reintento es lo que lee la persona.
     *
     * @test
     */
    public function ca20_el_ya_quedo_sin_mirar_reintenta_con_la_nota()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::YA_QUEDO),
            $this->end_turn('No pude confirmar cómo está el stock ahora. ¿Querés que lo vuelva a revisar?'),
        ]);

        list($conversation, $assistant) = $this->vuelta(self::PEDIDO_DE_STOCK, null, null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(2, $bodies, 'El «ya quedó» y el único reintento.');
        $this->assertSame('No pude confirmar cómo está el stock ahora. ¿Querés que lo vuelva a revisar?', $texto);

        $nota = $this->ultimo_turno_como_texto($bodies[1]);

        $this->assertStringContainsString('stock actual', $nota);
        $this->assertStringContainsString('no consultaste', $nota);

        $mensajes = $bodies[1]['messages'];

        $this->assertSame(self::YA_QUEDO, $mensajes[count($mensajes) - 2]['content'], 'El texto de antes viaja como turno del asistente.');
    }

    /**
     * Si el reintento insiste con el mismo texto, queda como está: no se agrega ningún aviso (sólo reintenta).
     *
     * @test
     */
    public function ca20_si_el_reintento_insiste_el_texto_queda_como_esta()
    {
        $this->el_modelo_contesta([$this->end_turn(self::YA_QUEDO), $this->end_turn(self::YA_QUEDO)]);

        list($conversation, $assistant) = $this->vuelta(self::PEDIDO_DE_STOCK, null, null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados());
        $this->assertSame(self::YA_QUEDO, $texto, 'Sin avisos agregados.');
    }

    /**
     * 🔴 CA20 (lo que NO dispara): si el turno consultó algo, no hay reintento por esta guarda.
     *
     * @test
     */
    public function ca20_si_el_turno_consulto_algo_no_reintenta()
    {
        $this->el_modelo_contesta([
            $this->tool_use('consultar_stock_por_deposito', ['articulo' => '06391']),
            $this->end_turn(self::YA_QUEDO),
        ]);

        list($conversation, $assistant) = $this->vuelta(self::PEDIDO_DE_STOCK, null, null);

        (new AsistenteIaService())->responder($conversation, $assistant);

        foreach ($this->bodies_enviados() as $body) {
            $this->assertStringNotContainsString('no consultaste', $this->ultimo_turno_como_texto($body));
        }
    }

    /**
     * 🔴 CA20 (lo que NO dispara): «¿cuánto stock tiene?» con ese texto de respuesta no reintenta.
     *
     * @test
     */
    public function ca20_la_pregunta_de_cuanto_stock_tiene_no_reintenta()
    {
        $this->el_modelo_contesta([$this->end_turn(self::YA_QUEDO)]);

        list($conversation, $assistant) = $this->vuelta('¿cuánto stock tiene el 06391?', null, null);

        (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(1, $this->bodies_enviados());
    }

    // ---------------------------------------------------------------------
    // CA21: «lo dejé armado» sin tarjeta
    // ---------------------------------------------------------------------

    /**
     * Los textos que dicen «lo dejé armado» para confirmar y los que no.
     *
     * @return array<string, array<int, mixed>>
     */
    public function textos_de_lo_deje_armado()
    {
        return [
            'el de 1183'                 => [self::LO_DEJE_ARMADO, true],
            'te lo dejé listo, confirmalo' => ['Te lo dejé listo: confirmalo y el stock del 06391 pasa a 0.', true],
            'plural'                     => ['Ya los dejé armados. Cuando los confirmes quedan en 0.', true],
            'preparada'                  => ['La dejé preparada para fijar el stock en 0; al confirmarla se aplica.', true],
            // No lo afirman: falta una de las dos señales, o hay una negación.
            'en la planilla (CA21)'      => ['Te lo dejé listo en la planilla.', false],
            'sin confirmar'              => ['Lo dejé armado en el Excel que me pasaste.', false],
            'negación'                   => ['No lo dejé armado todavía: decime en qué depósito y al confirmarlo se aplica.', false],
            'sólo confirmar'             => ['Confirmalo cuando quieras.', false],
            'la de siempre (con la palabra)' => ['Te dejé la tarjeta para confirmar.', false],
        ];
    }

    /**
     * CA21 (el detector): exige LAS DOS señales —«lo/la dejé armado/listo/preparado» sin negación y, en el mismo texto, «al confirmarlo»,
     * «cuando lo confirmes» o «confirmalo»—. Los textos con la palabra «tarjeta» siguen yendo por el detector de siempre.
     *
     * @dataProvider textos_de_lo_deje_armado
     * @test
     */
    public function ca21_el_detector_de_lo_deje_armado($texto, $esperado)
    {
        $this->assertSame($esperado, TarjetaPrometidaIaHelper::dice_que_lo_dejo_armado($texto), $texto);
    }

    /**
     * 🔴 CA21: el texto real de 1183 sin acciones → reintento; si la segunda vuelta propone, queda la tarjeta y la persona lee el texto final.
     *
     * @test
     */
    public function ca21_lo_deje_armado_sin_tarjeta_reintenta_y_la_tarjeta_queda()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::LO_DEJE_ARMADO),
            $this->una_tarjeta_posible(),
            $this->end_turn('Ahí tenés la tarjeta para confirmar.'),
        ]);

        list($conversation, $assistant) = $this->vuelta(self::PEDIDO_DE_NUEVO, null, null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(3, $bodies, 'El texto sin tarjeta, el reintento con la herramienta y el texto final.');
        $this->assertSame('Ahí tenés la tarjeta para confirmar.', $texto);
        $this->assertSame(1, $this->tarjetas_de($assistant), 'El reintento dejó la tarjeta.');
        $this->assertStringContainsString('NO se creó ninguna', $this->ultimo_turno_como_texto($bodies[1]));
    }

    /**
     * 🔴 CA21: si el reintento tampoco arma la tarjeta, sale el texto honesto (la persona no lee «lo dejé armado»).
     *
     * @test
     */
    public function ca21_si_el_reintento_tampoco_la_arma_queda_el_texto_del_modelo()
    {
        $this->el_modelo_contesta([$this->end_turn(self::LO_DEJE_ARMADO), $this->end_turn(self::LO_DEJE_ARMADO)]);

        list($conversation, $assistant) = $this->vuelta(self::PEDIDO_DE_NUEVO, null, null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados());
        // Revisión 1: esta guarda NUNCA reemplaza el texto del modelo; sin tarjeta pendiente tampoco se agrega nada.
        $this->assertSame(self::LO_DEJE_ARMADO, $texto);
        $this->assertSame(0, $this->tarjetas_de($assistant));
    }

    /**
     * 🔴 CA21 (lo que NO dispara): con una tarjeta en el mensaje, el texto se deja y no hay reintento.
     *
     * @test
     */
    public function ca21_con_una_tarjeta_en_el_mensaje_no_reintenta()
    {
        $this->el_modelo_contesta([$this->una_tarjeta_posible(), $this->end_turn(self::LO_DEJE_ARMADO)]);

        list($conversation, $assistant) = $this->vuelta(self::PEDIDO_DE_NUEVO, null, null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'La herramienta y el texto: ningún reintento.');
        $this->assertSame(self::LO_DEJE_ARMADO, $texto);
    }

    /**
     * 🔴 CA21 (lo que NO dispara): con una tarjeta pendiente de la respuesta anterior el texto puede estar hablando de ésa: se deja.
     *
     * @test
     */
    public function ca21_con_una_tarjeta_pendiente_de_la_respuesta_anterior_no_reintenta()
    {
        $this->el_modelo_contesta([$this->end_turn(self::LO_DEJE_ARMADO)]);

        list($conversation, $assistant) = $this->escena_con_historia(self::PEDIDO_DE_NUEVO, true);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(1, $this->bodies_enviados());
        $this->assertSame(self::LO_DEJE_ARMADO, $texto);
    }

    /**
     * 🔴 CA21 (lo que NO dispara): «Te lo dejé listo en la planilla.» no habla de ninguna tarjeta.
     *
     * @test
     */
    public function ca21_dejar_algo_listo_en_la_planilla_no_reintenta()
    {
        $this->el_modelo_contesta([$this->end_turn('Te lo dejé listo en la planilla.')]);

        list($conversation, $assistant) = $this->vuelta('armame la planilla de precios', null, null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(1, $this->bodies_enviados());
        $this->assertSame('Te lo dejé listo en la planilla.', $texto);
    }
}
