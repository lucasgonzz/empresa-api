<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\FormatoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaPresupuestoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaVentaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\VentaConDatosInventadosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261214, P7 — el precio de cada renglón que el asistente le dice a la persona es el de la tarjeta.
 *
 * 🔴 EL CASO REAL (San Cayetano, informe 13/12, conversación 86, mensajes 231–232): «siete chapas de 3,50 m acanalada
 * calibre 27». El presupuesto N° 9741 salió bien (7 × $ 60.436 = $ 423.052), pero el texto dijo «a $604,36 por chapa
 * ($60.436, y a $3,50 es 0). Total $423.052»: el precio unitario mal y la medida del nombre («3,50 m») tomada por un precio.
 *
 * Causa medida en el código: `PropuestaPresupuestoIaHelper::proponer()` le devuelve al modelo sólo «Presupuesto para … ·
 * 1 artículo · $ 423.052», sin el precio unitario ni el subtotal de cada renglón (la tarjeta sí los tiene, pero la ve la
 * persona, no el modelo): el modelo tuvo que reconstruir el unitario. Y la guarda de veracidad de ventas
 * (`VentaConDatosInventadosIaHelper`) sólo mira el TOTAL y sólo tarjetas de venta.
 *
 * Lo que protege este archivo (CA9–CA11 de .mision/PLAN.md §6):
 *  - CA9 (P7-A): `proponer_presupuesto` y `proponer_venta` le devuelven al modelo `renglones` con el texto, la cantidad, el
 *    precio unitario y el subtotal YA formateados, y la `nota_de_importes` que dice que una medida del nombre no es un
 *    precio. El `resumen` no cambia.
 *  - CA10 (P7-B): `VentaConDatosInventadosIaHelper::afirma_otro_precio_unitario()` detecta un monto unitario («a $604,36
 *    por chapa», «a $3,50») que no es el de ninguna tarjeta (de presupuesto o de venta) del turno.
 *  - CA11 (P7-B): por el servicio completo con la IA simulada, el texto con el unitario inventado reintenta con una nota
 *    nueva y, si insiste, la persona lee el detalle determinista de la tarjeta.
 *
 * Fixture (molde: T153_Total_citado_es_el_de_la_tarjeta_Test y 53_Presupuesto_y_link_de_pdf_Test): el artículo
 * `zz-p7 CHAPA ACANALADA GALVANIZADA C27 3,50 M` vale $ 60.436 y se piden 7 (total $ 423.052 = 7 × 60.436).
 *
 * 🔴 Ningún test sale a la red (clave de prueba y Http::fake con secuencia).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de constructor,
 * readonly, enum ni #[...].
 *
 * @group chat-ia
 */
class P7_Precio_unitario_de_la_tarjeta_Test extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** El nombre del artículo del caso real: trae una medida (3,50 m) y un calibre (C27). */
    const NOMBRE_DE_LA_CHAPA = 'zz-p7 CHAPA ACANALADA GALVANIZADA C27 3,50 M';

    /** El texto literal del caso real (informe 13/12, mensaje 232). */
    const TEXTO_DEL_CASO_REAL = 'El presupuesto es para *CONSUMIDOR FINAL*, sucursal *LOCAL*: 7 chapas acanaladas galvanizada C27 de 3,5 m, a $604,36 por chapa ($60.436, y a $3,50 es 0). Total *$423.052*.';

    /** El pedido de la venta: dice cómo se cobra (la herramienta no lo saca de otra charla). */
    const PEDIDO_DE_LA_VENTA = 'siete chapas de 3,50 m acanalada calibre 27, en efectivo a la caja efectivo';

    /** @var User */
    protected $dueno;

    /** @var Article La chapa: precio 60.436. */
    protected $chapa;

    /** @var array<int, ExtencionEmpresa> */
    protected $extensiones_enganchadas = [];

    /** @var string|null Confianza del agente con la que estaba el dueño. */
    protected $confianza_original = null;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca la clave real del .env.testing: este archivo no sale a la red.
        config(['services.deepseek.api_key' => 'clave-de-prueba-p7']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->confianza_original = $this->dueno->agente_confianza;

        // Con «cauteloso» la herramienta deja la tarjeta para confirmar (con «resuelto» o «directo» la confirma en el acto).
        $this->dueno_con(['agente_confianza' => 'cauteloso']);

        $this->dar_extension('agentes_ia');
        $this->dar_extension(PropuestaPresupuestoIaHelper::EXTENSION);

        $this->chapa = Article::create([
            'name'        => self::NOMBRE_DE_LA_CHAPA,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 60436,
            'cost'        => 30000,
            'stock'       => 100,
            'iva_id'      => 2,
        ]);

        $this->actuar_como_el_dueno();

        $this->asegurar_caja_abierta($this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO));
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        $this->limpiar_escenarios();

        foreach ($this->extensiones_enganchadas as $extencion) {
            $this->dueno->extencions()->detach($extencion->id);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Engancha una extensión al dueño (la crea si no existe).
     *
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->extensiones_enganchadas[] = $extencion;
    }

    /**
     * Cambia columnas del dueño y vuelve a actuar como él.
     *
     * @param  array  $columnas
     * @return void
     */
    protected function dueno_con(array $columnas)
    {
        User::where('id', $this->dueno->id)->update($columnas);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $this->actuar_como_el_dueno();
    }

    /**
     * @return void
     */
    protected function actuar_como_el_dueno()
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');

        $this->actingAs($this->dueno, 'web');
    }

    /**
     * Lo que el modelo manda a `proponer_presupuesto`: 7 chapas a Cliente Contado.
     *
     * @return array
     */
    protected function input_del_presupuesto()
    {
        return [
            'cliente' => TestingFerreteriaSeeder::CLIENTE_CONTADO,
            'items'   => [['articulo_id' => $this->chapa->id, 'cantidad' => 7]],
        ];
    }

    /**
     * Lo que el modelo manda a `proponer_venta`: las mismas 7 chapas, de contado, en efectivo, a la caja efectivo.
     *
     * @return array
     */
    protected function input_de_la_venta()
    {
        return [
            'items'          => [['articulo_id' => $this->chapa->id, 'cantidad' => 7]],
            'cobro'          => 'contado',
            'metodo_de_pago' => TestingFerreteriaSeeder::PAGO_EFECTIVO,
            'caja'           => TestingFerreteriaSeeder::CAJA_EFECTIVO,
        ];
    }

    /**
     * Una conversación con el pedido y el mensaje del asistente del turno.
     *
     * @param  string  $canal
     * @param  string  $pedido  Para una venta tiene que decir cómo se cobra (la herramienta no lo saca de otro lado).
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function turno($canal = AiMessage::CANAL_SISTEMA, $pedido = 'siete chapas de 3,50 m acanalada calibre 27')
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => $canal]);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true, 'canal' => $canal]);

        return [$conversation, $assistant];
    }

    /**
     * Ejecuta una herramienta de carga por el despacho real y devuelve lo que ve el modelo.
     *
     * @return array
     */
    protected function herramienta($conversation, $assistant, $herramienta, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar($herramienta, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * Un turno con la tarjeta del presupuesto de las 7 chapas ya armada.
     *
     * @return array{0: AiConversation, 1: AiMessage, 2: array}
     */
    protected function turno_con_el_presupuesto()
    {
        list($conversation, $assistant) = $this->turno();

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', $this->input_del_presupuesto());

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        return [$conversation, $assistant, $respuesta];
    }

    // =====================================================================
    // CA9 — P7-A: el modelo recibe el precio de cada renglón ya calculado
    // =====================================================================

    /**
     * CA9 (P7-A, presupuesto): la respuesta trae `renglones[0]` con el texto de la tarjeta, la cantidad, el precio
     * unitario y el subtotal formateados, y la nota que dice que una medida del nombre no es un precio. El `resumen` sigue
     * siendo el de siempre (los tests y la detección de «confirmada parecida» lo comparan).
     *
     * @test
     */
    public function ca9_el_presupuesto_le_devuelve_al_modelo_el_precio_unitario_y_el_subtotal_de_cada_renglon()
    {
        list(, , $respuesta) = $this->turno_con_el_presupuesto();

        $this->assertSame('Presupuesto para ' . TestingFerreteriaSeeder::CLIENTE_CONTADO . ' · 1 artículo · $ 423.052', $respuesta['resumen'], 'El resumen no cambia.');

        $this->assertArrayHasKey('renglones', $respuesta, 'Sin los renglones el modelo reconstruye el unitario (el caso real).');
        $this->assertCount(1, $respuesta['renglones']);

        $renglon = $respuesta['renglones'][0];

        $this->assertSame('7 × ' . self::NOMBRE_DE_LA_CHAPA . ' — $ 60.436 = $ 423.052', $renglon['texto']);
        $this->assertSame('7', (string) $renglon['cantidad']);
        $this->assertSame('$ 60.436', $renglon['precio_unitario'], 'UNA unidad.');
        $this->assertSame('$ 423.052', $renglon['subtotal'], 'La cantidad por ese precio.');

        $this->assertArrayHasKey('nota_de_importes', $respuesta);
        $this->assertStringContainsString('no es un precio', (string) $respuesta['nota_de_importes'], 'Una medida del nombre (3,50 m) no es un precio.');
    }

    /**
     * CA9 (P7-A, venta): lo mismo en `proponer_venta`, y el precio unitario es el `precio` del renglón de la tarjeta
     * (con el descuento del método de pago ya aplicado, si el fixture lo trae), formateado.
     *
     * @test
     */
    public function ca9_la_venta_le_devuelve_al_modelo_el_precio_unitario_igual_al_de_la_tarjeta()
    {
        list($conversation, $assistant) = $this->turno(AiMessage::CANAL_SISTEMA, self::PEDIDO_DE_LA_VENTA);

        $respuesta = PropuestaVentaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_la_venta());

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertArrayHasKey('renglones', $respuesta, 'La venta también le oculta el precio de cada renglón al modelo.');

        $tarjeta = AiMessageAction::where('ai_message_id', $assistant->id)->where('tipo', AiMessageAction::TIPO_VENTA)->firstOrFail();

        $precio_de_la_tarjeta = $tarjeta->datos['resumen']['articulos'][0]['precio'];

        $this->assertSame(FormatoIaHelper::monto($precio_de_la_tarjeta), $respuesta['renglones'][0]['precio_unitario']);
        $this->assertArrayHasKey('nota_de_importes', $respuesta);
        $this->assertStringContainsString('no es un precio', (string) $respuesta['nota_de_importes']);
    }

    /**
     * CA9 extra (P7-A, modo directo): en el caso real el presupuesto N° 9741 se creó SIN tarjeta de por medio (el negocio
     * trabaja en «directo»): `proponer_presupuesto` confirma en el acto y la respuesta que lee el modelo es el resultado
     * (`resultado` y `detalle` con el total), sin pasar por el `resumen` de la tarjeta. Si los renglones sólo viajaran en
     * la respuesta de la tarjeta propuesta, el modelo seguiría sin el precio unitario justo en el caso que falló. Por eso
     * también ahí tienen que venir `renglones` y la nota.
     *
     * 🔴 No está en la tabla de §7 del plan: lo agrega el Programador de tests porque el caso real fue en modo directo
     * (ver ## Pendientes de la entrega). Si el Coordinador lo descarta, CA9 queda con la tarjeta propuesta.
     *
     * @test
     */
    public function ca9_en_modo_directo_el_presupuesto_confirmado_tambien_trae_el_precio_de_cada_renglon()
    {
        $this->dueno_con(['agente_confianza' => 'directo']);

        list($conversation, $assistant) = $this->turno();

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', $this->input_del_presupuesto());

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame('confirmada', isset($respuesta['estado']) ? $respuesta['estado'] : null, 'En modo directo se confirma en el acto: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $this->assertArrayHasKey('renglones', $respuesta, 'El caso real: el presupuesto salió sin tarjeta y el modelo no vio el unitario.');
        $this->assertSame('$ 60.436', $respuesta['renglones'][0]['precio_unitario']);
        $this->assertSame('$ 423.052', $respuesta['renglones'][0]['subtotal']);
        $this->assertStringContainsString('no es un precio', (string) (isset($respuesta['nota_de_importes']) ? $respuesta['nota_de_importes'] : ''));
    }

    // =====================================================================
    // CA10 — P7-B: el detector del precio unitario
    // =====================================================================

    /**
     * CA10 (P7-B, detector): con la tarjeta del presupuesto en el turno, el texto literal del caso real dispara (604,36 y
     * 3,50 son unitarios que no están en la tarjeta); «a $ 60.436 cada una», «$60.436 c/u» y una medida sin signo pesos
     * no disparan. Sin tarjeta en el turno, nada.
     *
     * @test
     */
    public function ca10_el_detector_dispara_con_el_unitario_inventado_y_no_con_el_de_la_tarjeta()
    {
        list(, $assistant) = $this->turno_con_el_presupuesto();

        $this->assertTrue(VentaConDatosInventadosIaHelper::afirma_otro_precio_unitario(self::TEXTO_DEL_CASO_REAL, $assistant), 'El caso real: $604,36 por chapa y a $3,50.');

        $negativos = [
            '7 chapas a $ 60.436 cada una, total $ 423.052.',
            'Son 7 chapas, $60.436 c/u.',
            'Son 7 chapas de 3,50 m.',
        ];

        foreach ($negativos as $texto) {
            $this->assertFalse(VentaConDatosInventadosIaHelper::afirma_otro_precio_unitario($texto, $assistant), $texto);
        }

        // Sin tarjeta en el turno (otro mensaje del asistente) la guarda no corre.
        $otro = AiMessage::create(['ai_conversation_id' => $assistant->ai_conversation_id, 'rol' => 'assistant', 'estado' => 'pendiente']);

        $this->assertFalse(VentaConDatosInventadosIaHelper::afirma_otro_precio_unitario(self::TEXTO_DEL_CASO_REAL, $otro), 'Sin tarjeta en el turno, nada.');
    }

    /**
     * CA10 (P7-B, con una tarjeta de venta): el precio de lista del artículo y el de la tarjeta son conocidos («$ 60.436 de
     * lista y con el efectivo queda en $ X» no dispara: es la misma familia de T153), y un unitario que no es ninguno de
     * los dos sí.
     *
     * @test
     */
    public function ca10_con_una_tarjeta_de_venta_el_precio_de_lista_y_el_de_la_tarjeta_son_conocidos()
    {
        list($conversation, $assistant) = $this->turno(AiMessage::CANAL_SISTEMA, self::PEDIDO_DE_LA_VENTA);

        $respuesta = PropuestaVentaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $this->input_de_la_venta());

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $tarjeta = AiMessageAction::where('ai_message_id', $assistant->id)->where('tipo', AiMessageAction::TIPO_VENTA)->firstOrFail();

        $de_la_tarjeta = FormatoIaHelper::monto($tarjeta->datos['resumen']['articulos'][0]['precio']);

        $this->assertFalse(
            VentaConDatosInventadosIaHelper::afirma_otro_precio_unitario('Cada chapa sale $ 60.436 de lista y con el efectivo queda en ' . $de_la_tarjeta . '.', $assistant),
            'El de lista y el de la tarjeta son conocidos.'
        );

        $this->assertTrue(
            VentaConDatosInventadosIaHelper::afirma_otro_precio_unitario('Cada chapa sale $ 604,36.', $assistant),
            'Un unitario que no es de ninguna tarjeta dispara también con una venta.'
        );
    }

    // =====================================================================
    // CA11 — P7-B: por el servicio, con la IA simulada
    // =====================================================================

    /**
     * Una respuesta del proveedor simulado (formato Anthropic que usa el servicio con deepseek).
     *
     * @param  string  $stop_reason
     * @param  array  $bloques
     * @return array
     */
    protected function respuesta($stop_reason, array $bloques)
    {
        return ['model' => 'x', 'stop_reason' => $stop_reason, 'content' => $bloques, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    }

    /**
     * CA11 (P7-B, por el servicio): el modelo pide `proponer_presupuesto` y contesta dos veces el texto del caso real. Se
     * arma UNA tarjeta de presupuesto; la persona NO lee «604,36» ni «$3,50» sino el detalle de la tarjeta; hubo un solo
     * reintento y su nota dice que una medida del nombre no es un precio.
     *
     * @test
     */
    public function ca11_por_el_servicio_el_unitario_inventado_reintenta_y_no_llega()
    {
        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-p7',
            'services.deepseek.model'          => 'deepseek-general-p7',
            'services.deepseek.model_agil'     => 'deepseek-flash-p7',
            'services.deepseek.model_profundo' => 'deepseek-pro-p7',
            'broadcasting.default'             => 'null',
        ]);

        $this->dueno->agente_proveedor   = 'deepseek';
        $this->dueno->agente_pensamiento = 'agil';
        $this->dueno->save();

        $herramienta = $this->respuesta('tool_use', [[
            'type' => 'tool_use', 'id' => 'toolu_p7', 'name' => 'proponer_presupuesto', 'input' => $this->input_del_presupuesto(),
        ]]);

        $texto = $this->respuesta('end_turn', [['type' => 'text', 'text' => self::TEXTO_DEL_CASO_REAL]]);

        $secuencia = Http::sequence()
            ->push($herramienta, 200)
            ->push($texto, 200)
            ->push($texto, 200)
            ->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'agotada p7']], 500));

        Http::fake(['api.deepseek.com/*' => $secuencia, '*' => Http::response(['error' => 'sin stub'], 500)]);

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'siete chapas de 3,50 m acanalada calibre 27', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);
        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true, 'canal' => AiMessage::CANAL_WHATSAPP]);

        $this->actuar_como_el_dueno();

        $respondido = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(1, AiMessageAction::where('ai_message_id', $assistant->id)->where('tipo', AiMessageAction::TIPO_PRESUPUESTO)->count(), 'La tarjeta del presupuesto se armó.');

        $this->assertStringNotContainsString('604,36', $respondido, 'El unitario inventado no llega.');
        $this->assertStringNotContainsString('$3,50', $respondido, 'La medida del nombre no llega como si fuera un precio.');
        $this->assertStringContainsString('$ 60.436', $respondido, 'La persona lee el precio de la tarjeta.');
        $this->assertStringContainsString('$ 423.052', $respondido, 'Y el total.');

        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                // Defecto del test, no del comportamiento: el cuerpo viaja con unicode escapado («art\u00edculo»). Se lo
                // decodifica y se lo vuelve a escribir con los acentos para buscar la frase tal cual.
                $bodies[] = json_encode(json_decode($par[0]->body(), true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $this->assertCount(3, $bodies, 'La herramienta, la respuesta y un solo reintento.');
        $this->assertStringContainsString('Una medida del nombre del artículo no es un precio', $bodies[2], 'La nota del reintento.');
    }

    /**
     * Ronda 2, hallazgo 3 (P7-B): lo que NO es un precio inventado. Un precio por unidad con el descuento del renglón, un saldo
     * o una deuda («pasa a», «sube a») y un envío («sale $7.000 aparte») no son el precio unitario de la tarjeta y no disparan;
     * el caso real («a $604,36 por chapa») sigue disparando.
     *
     * @test
     */
    public function ca10_un_precio_con_descuento_un_saldo_o_un_envio_no_son_un_unitario_inventado()
    {
        list($conversation, $assistant) = $this->turno(AiMessage::CANAL_SISTEMA, self::PEDIDO_DE_LA_VENTA);

        $input = $this->input_de_la_venta();
        $input['items'][0]['descuento_porcentaje'] = 10;

        $respuesta = PropuestaVentaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, $input);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $negativos = [
            'Con el 10 % de descuento quedan a $54.392,40 cada una.',
            'El saldo de su cuenta corriente pasa a $500.000.',
            'Le queda una deuda que sube a $ 1.200.000.',
            'El envío sale $7.000 aparte.',
        ];

        foreach ($negativos as $texto) {
            $this->assertFalse(VentaConDatosInventadosIaHelper::afirma_otro_precio_unitario($texto, $assistant), $texto);
        }

        $this->assertTrue(VentaConDatosInventadosIaHelper::afirma_otro_precio_unitario(self::TEXTO_DEL_CASO_REAL, $assistant), 'El caso real sigue disparando.');
    }
}
