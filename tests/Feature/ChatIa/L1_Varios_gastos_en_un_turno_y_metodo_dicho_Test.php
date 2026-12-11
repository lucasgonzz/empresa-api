<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\caja\CajaAperturaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Caja;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseConcept;
use App\Models\MovimientoCaja;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261211 (L1) — varios gastos pedidos en un mismo mensaje conviven, el texto no cuenta tarjetas de más
 * y el método de pago lo dice la persona.
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 152, mensajes 1081-1088): «necesito poner en gastos de hoy 7500 de hojas y 1650 de
 * azucar». El asistente preguntó subcategoría y método, la persona contestó «gastos del local», el asistente volvió a pedir el
 * método y la persona dijo «dale». Entonces el modelo eligió efectivo por su cuenta, la segunda tarjeta de gasto (misma
 * subcategoría = misma clave) REEMPLAZÓ a la primera y el texto dijo «Dejé dos tarjetas para confirmar» con una sola viva.
 *
 * Lo que fija este archivo:
 *  - CA1/CA2: dos gastos de la misma subcategoría que la persona dijo en un mismo mensaje quedan las dos tarjetas vivas
 *    (también con una subcategoría nueva por nombre) y se confirman sin perder ninguna;
 *  - CA3: la corrección de siempre sigue reemplazando (flete 5000 → 6000) y un duplicado exacto también;
 *  - CA4: corregir con dos hermanas vivas y sin `reemplaza_a` pregunta en vez de adivinar; con `reemplaza_a` sólo toca esa;
 *  - CA5: el texto nunca dice más tarjetas de las que quedaron vivas;
 *  - CA6/CA7: un «dale» no es un método de pago; sí lo es lo escrito, lo propuesto y aceptado, o el único método habilitado.
 *
 * Ningún test sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class L1_Varios_gastos_en_un_turno_y_metodo_dicho_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** El pedido real de Ferre Total. */
    const PEDIDO = 'necesito poner en gastos de hoy 7500 de hojas y 1650 de azucar';

    /** @var \App\Models\ExpenseConcept */
    protected $concepto;

    /** @var \App\Models\Caja La caja de efectivo. */
    protected $caja_efectivo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-l1',
            'services.deepseek.model'          => 'deepseek-general-l1',
            'services.deepseek.model_agil'     => 'deepseek-flash-l1',
            'services.deepseek.model_profundo' => 'deepseek-pro-l1',
        ]);

        // En «cauteloso» la tarjeta espera el sí: se ve qué se propone ANTES de crear nada.
        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso', 'agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil']);
        $this->dueno = $this->dueno->fresh();
        $this->actuar_como($this->dueno);

        $categoria      = ExpenseCategory::create(['name' => 'Servicios L1', 'user_id' => $this->dueno->id]);
        $this->concepto = ExpenseConcept::create(['name' => 'Gastos del local', 'user_id' => $this->dueno->id, 'expense_category_id' => $categoria->id, 'num' => 1]);
    }

    /** Un método de pago del catálogo global, por nombre. */
    protected function metodo($nombre)
    {
        return CurrentAcountPaymentMethod::where('name', $nombre)->first();
    }

    /**
     * Una caja abierta del dueño con los métodos que acepta (null = ninguno cargado = acepta todos).
     *
     * @param  string  $nombre
     * @param  array|null  $acepta
     * @return \App\Models\Caja
     */
    protected function caja($nombre, $acepta)
    {
        $caja = Caja::create(['name' => $nombre, 'user_id' => $this->dueno->id, 'num' => Caja::where('user_id', $this->dueno->id)->count() + 1]);

        (new CajaAperturaHelper($caja->id))->abrir_caja();

        if (!is_null($acepta)) {
            $ids = [];
            foreach ($acepta as $nombre_del_metodo) {
                $ids[] = $this->metodo($nombre_del_metodo)->id;
            }
            $caja->current_acount_payment_methods()->sync($ids);
        }

        return $caja->fresh();
    }

    /**
     * El negocio con VARIAS formas de pagar (una caja de efectivo y otra que acepta todo): el método no se puede deducir.
     *
     * @return void
     */
    protected function negocio_con_varios_metodos()
    {
        $this->caja_efectivo = $this->caja('MOSTRADOR 1 EFECTIVO', ['Efectivo']);
        $this->caja('MOSTRADOR 1 GALICIA', null);
    }

    /**
     * Una conversación con las vueltas de antes ya contestadas y un assistant 'pendiente' al final.
     *
     * @param  array<int, array{0: string, 1: string|null}>  $vueltas  [lo que escribió la persona, lo que contestó el asistente (null = el último, pendiente)].
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function conversacion(array $vueltas)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $assistant = null;

        foreach ($vueltas as $vuelta) {

            AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $vuelta[0], 'estado' => 'listo']);

            $assistant = AiMessage::create([
                'ai_conversation_id'   => $conversation->id,
                'rol'                  => 'assistant',
                'contenido'            => $vuelta[1],
                'estado'               => is_null($vuelta[1]) ? 'pendiente' : 'listo',
                'acciones_habilitadas' => true,
            ]);
        }

        return [$conversation, $assistant];
    }

    /** Una herramienta por el despacho real, decodificada (sin exigir que sea ok). */
    protected function herramienta($nombre, $conversation, $assistant, array $input = [])
    {
        $resultado = HerramientasDeCarga::ejecutar($nombre, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /** proponer_gasto en efectivo sobre la subcategoría del escenario (o una nueva por nombre). */
    protected function gasto($conversation, $assistant, $monto, array $extra = [])
    {
        $base = [
            'monto' => $monto,
            'pagos' => [$this->fila_de_efectivo()],
        ];

        if (!isset($extra['subcategoria_nueva'])) {
            $base['subcategoria_id'] = $this->concepto->id;
        }

        return $this->herramienta('proponer_gasto', $conversation, $assistant, array_merge($base, $extra));
    }

    /**
     * La fila de pago en efectivo, con la caja de efectivo si el escenario tiene varias (si no, el sistema la elige sola).
     *
     * @return array
     */
    protected function fila_de_efectivo()
    {
        $fila = ['metodo_de_pago_id' => $this->metodo('Efectivo')->id];

        if (!is_null($this->caja_efectivo) && Caja::where('user_id', $this->dueno->id)->count() > 1) {
            $fila['caja_id'] = $this->caja_efectivo->id;
        }

        return $fila;
    }

    /** Estado actual de una tarjeta. */
    protected function estado($tarjeta_id)
    {
        return AiMessageAction::find($tarjeta_id)->estado_guardado();
    }

    /** Confirma la tarjeta por el endpoint real. */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé las tarjetas.';
        $assistant->estado    = 'listo';
        $assistant->save();

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /** Los dos turnos de CA1: la persona pide los dos gastos y dice «en efectivo». */
    protected function turno_de_los_dos_gastos()
    {
        $this->negocio_con_varios_metodos();

        return $this->conversacion([
            [self::PEDIDO, 'Decime el método: efectivo, transferencia, débito o Mercado Pago'],
            ['en efectivo', null],
        ]);
    }

    /**
     * 🔴 CA1 — Los dos gastos que la persona dijo en un mismo mensaje conviven: las dos tarjetas quedan `propuesta`, la segunda
     * sin reemplazar nada, y al confirmar las dos hay dos gastos y dos movimientos de caja.
     *
     * @test
     */
    public function ca1_dos_gastos_dichos_en_un_mensaje_quedan_las_dos_tarjetas_vivas()
    {
        list($conversation, $assistant) = $this->turno_de_los_dos_gastos();

        $primera = $this->gasto($conversation, $assistant, 7500);
        $segunda = $this->gasto($conversation, $assistant, 1650, ['es_otro_gasto' => true]);

        $this->assertTrue($primera['ok'], json_encode($primera, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($segunda['ok'], json_encode($segunda, JSON_UNESCAPED_UNICODE));

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($primera['tarjeta_id']), 'La primera tarjeta no se pisa.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($segunda['tarjeta_id']));
        $this->assertSame([], $segunda['reemplazo'], 'La segunda no reemplaza nada.');

        $this->confirmar($conversation, $assistant, $primera['tarjeta_id'])->assertStatus(200);
        $this->confirmar($conversation, $assistant, $segunda['tarjeta_id'])->assertStatus(200);

        $gastos = Expense::where('user_id', $this->dueno->id)->orderBy('amount', 'DESC')->get();
        $this->assertCount(2, $gastos, 'Se registraron los dos gastos.');
        $this->assertEqualsWithDelta(7500, (float) $gastos[0]->amount, 0.01);
        $this->assertEqualsWithDelta(1650, (float) $gastos[1]->amount, 0.01);

        $this->assertSame(2, MovimientoCaja::whereIn('expense_id', $gastos->pluck('id')->all())->count(), 'Cada gasto movió la caja.');
    }

    /**
     * 🔴 CA2 — Igual, pero con la subcategoría NUEVA por nombre en las dos (el caso real: «Gastos del local» todavía no existía):
     * las dos quedan vivas y al confirmar queda UNA sola subcategoría con los dos gastos adentro.
     *
     * @test
     */
    public function ca2_con_la_subcategoria_nueva_las_dos_conviven_y_se_crea_una_sola()
    {
        list($conversation, $assistant) = $this->turno_de_los_dos_gastos();

        $nueva = ['subcategoria_nueva' => 'Gastos de oficina L1', 'categoria' => 'Servicios L1'];

        $primera = $this->gasto($conversation, $assistant, 7500, $nueva);
        $segunda = $this->gasto($conversation, $assistant, 1650, array_merge($nueva, ['es_otro_gasto' => true]));

        $this->assertTrue($primera['ok'], json_encode($primera, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($segunda['ok'], json_encode($segunda, JSON_UNESCAPED_UNICODE));
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($primera['tarjeta_id']), 'La primera tarjeta no se pisa.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($segunda['tarjeta_id']));

        $this->confirmar($conversation, $assistant, $primera['tarjeta_id'])->assertStatus(200);
        $this->confirmar($conversation, $assistant, $segunda['tarjeta_id'])->assertStatus(200);

        $conceptos = ExpenseConcept::where('user_id', $this->dueno->id)->where('name', 'Gastos de oficina L1')->get();
        $this->assertCount(1, $conceptos, 'Una sola subcategoría nueva.');
        $this->assertSame(2, Expense::where('user_id', $this->dueno->id)->where('expense_concept_id', $conceptos[0]->id)->count(), 'Con los dos gastos adentro.');
    }

    /**
     * CA3 (guardián, hoy ya pasa) — la corrección de siempre sigue reemplazando: nadie dijo el 5000 y el 6000 juntos. Y un
     * duplicado exacto (el mismo monto dos veces) también reemplaza a la primera.
     *
     * @test
     */
    public function ca3_la_correccion_y_el_duplicado_exacto_siguen_reemplazando()
    {
        $this->negocio_con_varios_metodos();

        list($conversation, $assistant) = $this->conversacion([['Cargame el flete de 5000 en efectivo', null]]);

        $cinco = $this->gasto($conversation, $assistant, 5000);
        $seis  = $this->gasto($conversation, $assistant, 6000);

        $this->assertSame(AiMessageAction::ESTADO_REEMPLAZADA, $this->estado($cinco['tarjeta_id']), 'El 6000 corrige al 5000.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($seis['tarjeta_id']));

        list($conversation_b, $assistant_b) = $this->conversacion([[self::PEDIDO . ' en efectivo', null]]);

        $uno  = $this->gasto($conversation_b, $assistant_b, 7500);
        $otro = $this->gasto($conversation_b, $assistant_b, 7500);

        $this->assertSame(AiMessageAction::ESTADO_REEMPLAZADA, $this->estado($uno['tarjeta_id']), 'Un duplicado exacto reemplaza a la primera.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($otro['tarjeta_id']));
    }

    /**
     * 🔴 CA4 (contrato nuevo, revisión 2) — Sin `es_otro_gasto` la segunda propuesta de la misma subcategoría REEMPLAZA a la viva (igual que antes) y el resultado
     * le dice al modelo, explícito, qué tarjeta reemplazó y cómo volver a proponerla como otro gasto. No se crea nada solo.
     *
     * @test
     */
    public function ca4_sin_el_flag_el_segundo_reemplaza_y_el_resultado_avisa_al_modelo()
    {
        list($conversation, $assistant) = $this->turno_de_los_dos_gastos();

        $primera = $this->gasto($conversation, $assistant, 7500);
        $segunda = $this->gasto($conversation, $assistant, 1650);

        $this->assertSame(AiMessageAction::ESTADO_REEMPLAZADA, $this->estado($primera['tarjeta_id']), 'Sin el flag, la misma clave reemplaza.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($segunda['tarjeta_id']));

        $texto = json_encode($segunda, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('es_otro_gasto', $texto, 'El resultado le dice al modelo cómo volver a proponerla.');
        $this->assertStringContainsString('7.500', $texto, 'Y nombra el monto de la tarjeta reemplazada.');
    }

    /**
     * 🔴 CA4 (reemplaza_a) — Con las dos tarjetas conviviendo, una corrección con `reemplaza_a` = la de 1650 reemplaza sólo ésa; la de 7500 sigue viva.
     *
     * @test
     */
    public function ca4_con_reemplaza_a_se_toca_solo_esa_tarjeta()
    {
        list($conversation, $assistant) = $this->turno_de_los_dos_gastos();

        $primera = $this->gasto($conversation, $assistant, 7500);
        $segunda = $this->gasto($conversation, $assistant, 1650, ['es_otro_gasto' => true]);

        $assistant->contenido = 'Dejé dos tarjetas para confirmar.';
        $assistant->estado    = 'listo';
        $assistant->save();

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'la de azúcar era 1700', 'estado' => 'listo']);
        $turno_2 = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $corregida = $this->gasto($conversation, $turno_2, 1700, ['reemplaza_a' => $segunda['tarjeta_id']]);

        $this->assertTrue($corregida['ok'], json_encode($corregida, JSON_UNESCAPED_UNICODE));
        $this->assertSame(AiMessageAction::ESTADO_REEMPLAZADA, $this->estado($segunda['tarjeta_id']), 'La de 1650 se reemplazó.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($primera['tarjeta_id']), 'La de 7500 sigue viva.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($corregida['tarjeta_id']));
    }

    // ---------------------------------------------------------------------
    // CA5 — el texto no cuenta tarjetas de más (con el modelo simulado)
    // ---------------------------------------------------------------------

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

    /** Un bloque de herramienta de proponer_gasto en efectivo. */
    protected function bloque_de_gasto($monto, $otro_gasto = false)
    {
        $input = [
            'subcategoria_id' => $this->concepto->id,
            'monto'           => $monto,
            'pagos'           => [$this->fila_de_efectivo()],
        ];

        if ($otro_gasto) {
            $input['es_otro_gasto'] = true;
        }

        return [
            'type'  => 'tool_use',
            'id'    => 'toolu_l1_' . uniqid(),
            'name'  => 'proponer_gasto',
            'input' => $input,
        ];
    }

    /** El modelo contesta las respuestas dadas, en orden; agotadas, un 500. */
    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (L1)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * 🔴 CA5 — El turno deja UNA tarjeta viva y el texto del modelo dice «Dejé dos tarjetas para confirmar»: el contenido final
     * termina con la aclaración de cuántas quedaron, una sola vez.
     *
     * @test
     */
    public function ca5_el_texto_que_dice_dos_tarjetas_con_una_sola_viva_se_aclara()
    {
        list($conversation, $assistant) = $this->turno_de_los_dos_gastos();

        $texto = 'Dejé dos tarjetas para confirmar: 7.500 de hojas y 1.650 de azúcar, en efectivo.';

        $this->el_modelo_contesta([
            $this->respuesta('tool_use', [$this->bloque_de_gasto(7500)]),
            $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]),
        ]);

        $final = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(1, AiMessageAction::where('ai_message_id', $assistant->id)->where('estado', AiMessageAction::ESTADO_PROPUESTA)->count(), 'Quedó una sola tarjeta viva.');
        $this->assertStringStartsWith($texto, $final);
        $this->assertStringEndsWith('Aclaración: con este mensaje quedó 1 tarjeta para confirmar.', $final);
        $this->assertSame(1, substr_count($final, 'Aclaración:'), 'La aclaración va una sola vez.');
    }

    /**
     * CA5 (contraste) — Con las DOS tarjetas vivas el mismo texto es verdad y no lleva aclaración. Hoy la segunda pisa a la
     * primera, así que sólo queda este contraste si las dos conviven (CA1): se exige primero que convivan.
     *
     * @test
     */
    public function ca5_con_las_dos_tarjetas_vivas_el_mismo_texto_no_se_aclara()
    {
        list($conversation, $assistant) = $this->turno_de_los_dos_gastos();

        $texto = 'Dejé dos tarjetas para confirmar: 7.500 de hojas y 1.650 de azúcar, en efectivo.';

        $this->el_modelo_contesta([
            $this->respuesta('tool_use', [$this->bloque_de_gasto(7500), $this->bloque_de_gasto(1650, true)]),
            $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]),
        ]);

        $final = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(2, AiMessageAction::where('ai_message_id', $assistant->id)->where('estado', AiMessageAction::ESTADO_PROPUESTA)->count(), 'Las dos tarjetas siguen vivas.');
        $this->assertStringNotContainsString('Aclaración:', $final);
    }

    // ---------------------------------------------------------------------
    // CA6 / CA7 — el método de pago lo dice la persona
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA6 — El caso real: la persona dijo «gastos del local» y «dale»; el asistente había listado cuatro métodos. El modelo
     * propone Efectivo por su cuenta: no hay tarjeta, `faltan` pide «cómo se pagó» y trae las opciones de método.
     *
     * @test
     */
    public function ca6_un_dale_no_es_un_metodo_de_pago()
    {
        $this->negocio_con_varios_metodos();

        list($conversation, $assistant) = $this->conversacion([
            [self::PEDIDO, 'Decime la subcategoría y el método de pago: efectivo, transferencia, débito o Mercado Pago, por ejemplo MOSTRADOR 1 EFECTIVO.'],
            ['gastos del local', 'Decime el método: efectivo, transferencia, débito o Mercado Pago'],
            ['dale', null],
        ]);

        $respuesta = $this->gasto($conversation, $assistant, 7500);

        $this->assertFalse($respuesta['ok'], 'No se arma la tarjeta con un método que nadie dijo: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertContains('cómo se pagó', $respuesta['faltan']);
        $this->assertArrayHasKey('metodos_de_pago', (array) $respuesta['opciones']);
        $this->assertSame(0, AiMessageAction::where('ai_message_id', $assistant->id)->count(), 'No se creó ninguna tarjeta.');
    }

    /**
     * CA7 (a) y (b) (guardianes, hoy ya pasan) — el método escrito por la persona, o propuesto por el asistente y aceptado con un
     * «dale», cuentan como dichos.
     *
     * @test
     */
    public function ca7_el_metodo_escrito_o_propuesto_y_aceptado_si_cuenta()
    {
        $this->negocio_con_varios_metodos();

        // (a) la persona escribió «en efectivo».
        list($conversation, $assistant) = $this->conversacion([[self::PEDIDO . ' en efectivo', null]]);
        $a = $this->gasto($conversation, $assistant, 7500);
        $this->assertTrue($a['ok'], json_encode($a, JSON_UNESCAPED_UNICODE));

        // (b) el asistente preguntó «¿Lo pagaste en efectivo?» y la persona dijo «dale».
        list($conversation_b, $assistant_b) = $this->conversacion([
            [self::PEDIDO, '¿Lo pagaste en efectivo?'],
            ['dale', null],
        ]);
        $b = $this->gasto($conversation_b, $assistant_b, 7500);
        $this->assertTrue($b['ok'], json_encode($b, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 🔴 CA7 (c) — Con UNA sola caja que acepta sólo Efectivo, nadie dijo el método y el modelo propone Efectivo: la tarjeta se
     * crea y el aviso dice que es el único método de pago habilitado.
     *
     * @test
     */
    public function ca7_con_un_unico_metodo_habilitado_se_usa_y_se_dice()
    {
        $this->caja_efectivo = $this->caja('CAJA UNICA L1', ['Efectivo']);

        list($conversation, $assistant) = $this->conversacion([['necesito poner en gastos de hoy 7500 de hojas', null]]);

        $respuesta = $this->gasto($conversation, $assistant, 7500);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $aviso = (string) AiMessageAction::find($respuesta['tarjeta_id'])->presentacion['aviso'];
        $this->assertStringContainsString('único método de pago', $aviso);
    }
}
