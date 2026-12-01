<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CifrasDeArticulosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261130, ronda R2 (decisión de Lucas p18): la guardia de cifras de artículos corre en TODOS
 * los canales (panel del sistema, ia.comerciocity.com y WhatsApp) y verifica también los PRECIOS SUELTOS de artículos
 * (un «sale $46.023» sin stock al lado), sin tocar montos que no son de artículos (ventas, deudas, totales).
 *
 * 🔴 EL CASO REAL (Pescamayorista, conversación 37, WhatsApp): «hay *10 unidades* … a $18.856 de venta»
 * de un artículo con 2 unidades y $31.282, sin consulta. Acá el modelo es un Http::fake con una secuencia
 * de respuestas (agotada, contesta 500: una llamada de más queda grabada y el conteo la ve). Artículo
 * sintético: «Bolso Zeta ZT-QB109», stock 2, precio 31282,35.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U219_Cifras_verificadas_en_todos_los_canales_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;


    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u219',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u219',
            'services.deepseek.model'          => 'deepseek-general-u219',
            'services.deepseek.model_agil'     => 'deepseek-flash-u219',
            'services.deepseek.model_profundo' => 'deepseek-pro-u219',
            'services.deepseek.model_vision'   => 'deepseek-vision-u219',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio cifras U219',
            'company_name' => 'Mayorista U219',
            'email'        => 'cifras-u219-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

    }

    // ---------------------------------------------------------------------
    // Utilidades (mismo molde que 107_Veracidad_del_turno_Test)
    // ---------------------------------------------------------------------

    /**
     * Conversación de WhatsApp con el pedido y el mensaje del asistente pendiente.
     *
     * @param  string  $pedido
     * @param  string|null  $canal  null = el panel del sistema.
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido, $canal = AiMessage::CANAL_WHATSAPP)
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
        ]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo'] + (is_null($canal) ? [] : ['canal' => $canal]));

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ] + (is_null($canal) ? [] : ['canal' => $canal]));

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

    protected function consulta_del_bolso()
    {
        return $this->respuesta('tool_use', [[
            'type'  => 'tool_use',
            'id'    => 'toolu_u219_' . uniqid(),
            'name'  => 'consultar_stock_de_articulos',
            'input' => ['busqueda' => 'ZT-QB109'],
        ]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U219)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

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

    // ---------------------------------------------------------------------
    // Utilidades propias de U219
    // ---------------------------------------------------------------------

    /**
     * Crea un artículo del comercio con nombre, stock y precio de venta.
     *
     * @param  string  $nombre
     * @param  int|float  $stock
     * @param  int|float  $precio
     * @return void
     */
    protected function articulo($nombre, $stock, $precio)
    {
        Article::create(['name' => $nombre, 'user_id' => $this->comercio->id, 'status' => 'active', 'price' => $precio, 'final_price' => $precio, 'cost' => 500, 'stock' => $stock, 'iva_id' => 2]);
    }

    /**
     * Una consulta de stock de la búsqueda dada.
     *
     * @param  string  $busqueda
     * @return array
     */
    protected function consulta($busqueda)
    {
        return $this->respuesta('tool_use', [[
            'type' => 'tool_use', 'id' => 'toolu_u219_' . uniqid(), 'name' => 'consultar_stock_de_articulos', 'input' => ['busqueda' => $busqueda],
        ]]);
    }

    /**
     * El modelo contesta sin consultar nada y el texto es de la persona: debe llegar tal cual, en una sola llamada.
     *
     * @param  string  $respuesta
     * @param  string|null  $canal
     * @return void
     */
    protected function afirmar_intacto_sin_reintento($respuesta, $canal)
    {
        $this->el_modelo_contesta([$this->end_turn($respuesta)]);

        list($conversation, $assistant) = $this->conversacion('¿Cómo estamos?', $canal);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(1, $this->bodies_enviados(), 'Un monto que no es de un artículo no se reintenta.');
        $this->assertSame($respuesta, $texto);
    }

    /**
     * El modelo insiste con una cifra sin consulta: un solo reintento (2 llamadas) y el aviso en lugar de la cifra.
     *
     * @param  string  $respuesta
     * @param  string|null  $canal
     * @param  string  $cifra  La que no puede llegar a la persona.
     * @return void
     */
    protected function afirmar_aviso_tras_un_solo_reintento($respuesta, $canal, $cifra)
    {
        $this->el_modelo_contesta([$this->end_turn($respuesta), $this->end_turn($respuesta), $this->end_turn($respuesta)]);

        list($conversation, $assistant) = $this->conversacion('Decime del Bolso Zeta', $canal);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'Un solo reintento por turno, sin bucles.');
        $this->assertStringContainsString(CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR, $texto);
        $this->assertStringNotContainsString($cifra, $texto);
    }

    // ---------------------------------------------------------------------
    // R2.1 y R2.6: el panel
    // ---------------------------------------------------------------------

    /**
     * 🔴 R2.1: «Hay 10 unidades» sin consulta en el panel: se reintenta una vez y, si persiste, va el aviso.
     *
     * @test
     */
    public function en_el_panel_un_stock_sin_consulta_se_reintenta_y_se_cambia_por_el_aviso()
    {
        $this->afirmar_aviso_tras_un_solo_reintento('Hay 10 unidades del Bolso Zeta ZT-QB109 en el depósito.', null, '10 unidades');
    }

    /**
     * 🔴 R2.1: en ia.comerciocity.com (canal app) también.
     *
     * @test
     */
    public function en_la_app_un_stock_sin_consulta_se_reintenta_y_se_cambia_por_el_aviso()
    {
        $this->afirmar_aviso_tras_un_solo_reintento('Hay 10 unidades del Bolso Zeta ZT-QB109 en el depósito.', AiMessage::CANAL_APP, '10 unidades');
    }

    /**
     * 🔴 R2.1: si el reintento consulta y corrige, llega el dato verificado (3 llamadas) sin aviso.
     *
     * @test
     */
    public function en_el_panel_el_reintento_que_consulta_deja_el_dato_verificado()
    {
        $this->articulo('Bolso Zeta ZT-QB109', 2, 31282.35);

        $this->el_modelo_contesta([
            $this->end_turn('Hay 10 unidades del Bolso Zeta ZT-QB109.'),
            $this->consulta('ZT-QB109'),
            $this->end_turn('Tenés 2 unidades del Bolso Zeta ZT-QB109.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('¿Cuántos Bolso Zeta tengo?', null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame('Tenés 2 unidades del Bolso Zeta ZT-QB109.', $texto);
        $this->assertCount(3, $this->bodies_enviados());
    }

    // ---------------------------------------------------------------------
    // R2.2: lo que sí salió de la herramienta
    // ---------------------------------------------------------------------

    /**
     * 🔴 R2.2: en el panel, la cifra que devolvió la consulta del turno llega intacta, sin reintento.
     *
     * @test
     */
    public function en_el_panel_la_cifra_de_la_consulta_llega_intacta()
    {
        $this->articulo('Bolso Zeta ZT-QB109', 2, 31282);

        $this->el_modelo_contesta([$this->consulta('ZT-QB109'), $this->end_turn('Tenés 2 unidades del Bolso Zeta ZT-QB109, a $31.282 de venta.')]);

        list($conversation, $assistant) = $this->conversacion('¿Cuántos Bolso Zeta tengo?', null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame('Tenés 2 unidades del Bolso Zeta ZT-QB109, a $31.282 de venta.', $texto);
        $this->assertCount(2, $this->bodies_enviados(), 'La consulta y la respuesta: sin reintento.');
    }

    /**
     * 🔴 R2.2: un total que suma los stocks consultados (como U218) también en el panel.
     *
     * @test
     */
    public function en_el_panel_un_total_de_stocks_consultados_llega_intacto()
    {
        $this->articulo('Bolso Caster Pechera', 2, 1000);
        $this->articulo('Bolso Caster Chico', 2, 1000);
        $this->articulo('Bolso Caster Grande', 2, 1000);

        $this->el_modelo_contesta([$this->consulta('Caster'), $this->end_turn('Tenés 6 unidades entre los tres bolsos Caster.')]);

        list($conversation, $assistant) = $this->conversacion('¿Cuántos Caster tengo en total?', null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame('Tenés 6 unidades entre los tres bolsos Caster.', $texto);
        $this->assertCount(2, $this->bodies_enviados());
    }

    // ---------------------------------------------------------------------
    // R2.3: precios sueltos
    // ---------------------------------------------------------------------

    /**
     * 🔴 R3.2 (cambia el R2.3: decisión de Lucas 1/12): «El Bolso Zeta sale $46.023» suelto y sin consulta llega intacto, sin reintento.
     *
     * @test
     */
    public function un_precio_suelto_sin_consulta_llega_intacto_en_whatsapp()
    {
        $this->afirmar_intacto_sin_reintento('El Bolso Zeta ZT-QB109 sale $46.023.', AiMessage::CANAL_WHATSAPP);
    }

    /**
     * 🔴 R3.2: lo mismo en el panel del sistema.
     *
     * @test
     */
    public function un_precio_suelto_sin_consulta_llega_intacto_en_el_panel()
    {
        $this->afirmar_intacto_sin_reintento('El Bolso Zeta ZT-QB109 sale $46.023.', null);
    }

    /**
     * 🔴 R3.3: «en efectivo» no saltea el stock: reintento y aviso en lugar de la cifra, en el panel.
     *
     * @test
     */
    public function un_stock_con_en_efectivo_sin_consulta_se_reintenta_y_se_cambia_por_el_aviso()
    {
        $this->afirmar_aviso_tras_un_solo_reintento('Hay 10 unidades del bolso, a $18.856 en efectivo.', null, '10 unidades');
    }

    /**
     * 🔴 R3.3: «la caja de 6 … hay 10 unidades» tampoco saltea el stock (WhatsApp).
     *
     * @test
     */
    public function un_stock_en_la_caja_de_6_sin_consulta_se_reintenta_y_se_cambia_por_el_aviso()
    {
        $this->afirmar_aviso_tras_un_solo_reintento('En la caja de 6 hay 10 unidades a $18.856.', AiMessage::CANAL_WHATSAPP, '10 unidades');
    }

    /**
     * 🔴 R2.3: si la consulta devolvió ese precio, el texto llega intacto (panel y WhatsApp).
     *
     * @test
     */
    public function un_precio_suelto_que_devolvio_la_consulta_llega_intacto_en_el_panel()
    {
        $this->afirmar_precio_consultado_intacto(null);
    }

    /**
     * 🔴 R2.3: lo mismo en WhatsApp.
     *
     * @test
     */
    public function un_precio_suelto_que_devolvio_la_consulta_llega_intacto_en_whatsapp()
    {
        $this->afirmar_precio_consultado_intacto(AiMessage::CANAL_WHATSAPP);
    }

    /**
     * El bolso consultado cuesta $46.023: «sale $46.023» llega intacto, en 2 llamadas.
     *
     * @param  string|null  $canal
     * @return void
     */
    protected function afirmar_precio_consultado_intacto($canal)
    {
        $this->articulo('Bolso Zeta ZT-QB109', 2, 46023);

        $this->el_modelo_contesta([$this->consulta('ZT-QB109'), $this->end_turn('El Bolso Zeta ZT-QB109 sale $46.023.')]);

        list($conversation, $assistant) = $this->conversacion('¿Cuánto sale el Bolso Zeta?', $canal);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame('El Bolso Zeta ZT-QB109 sale $46.023.', $texto);
        $this->assertCount(2, $this->bodies_enviados());
    }

    // ---------------------------------------------------------------------
    // R2.4: derivados
    // ---------------------------------------------------------------------

    /**
     * 🔴 R2.4: $63.000 la caja de 6 consultada: la botella a $10.500 se deriva, no se reintenta.
     *
     * @test
     */
    public function el_precio_por_botella_derivado_de_la_caja_consultada_llega_intacto()
    {
        $this->articulo('Vino Zeta caja x 6', 3, 63000);

        $this->el_modelo_contesta([$this->consulta('Vino Zeta'), $this->end_turn('La botella sale $10.500.')]);

        list($conversation, $assistant) = $this->conversacion('¿Cuánto sale la botella de Vino Zeta?', null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame('La botella sale $10.500.', $texto);
        $this->assertCount(2, $this->bodies_enviados());
    }

    // ---------------------------------------------------------------------
    // R2.5: montos que no son de artículos
    // ---------------------------------------------------------------------

    /**
     * 🔴 R2.5: ventas, deudas y totales de comprobantes, sin consulta de artículos, no se tocan en ningún canal.
     *
     * @test
     */
    public function los_montos_ajenos_a_los_articulos_no_se_tocan_ni_se_reintentan_en_el_panel()
    {
        $this->afirmar_intacto_sin_reintento('Hoy vendiste $3.811.087 en total.', null);
    }

    /**
     * 🔴 R2.5: una deuda en la cuenta corriente, en WhatsApp.
     *
     * @test
     */
    public function una_deuda_no_se_toca_ni_se_reintenta_en_whatsapp()
    {
        $this->afirmar_intacto_sin_reintento('Te deben $112.666 en la cuenta corriente.', AiMessage::CANAL_WHATSAPP);
    }

    /**
     * 🔴 R2.5: el total de un comprobante, en el panel.
     *
     * @test
     */
    public function el_total_de_una_venta_no_se_toca_ni_se_reintenta_en_el_panel()
    {
        $this->afirmar_intacto_sin_reintento('El total de la venta N° 1234 es $55.000.', null);
    }
}
