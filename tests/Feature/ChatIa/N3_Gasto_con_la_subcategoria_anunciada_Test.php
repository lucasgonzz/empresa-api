<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\caja\CajaAperturaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Caja;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\ExpenseCategory;
use App\Models\ExpenseConcept;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261213-b (N3) — la subcategoría de la tarjeta de gasto es la que se anuncia.
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 165, mensajes 1121-1123): la persona pidió cargar el ABL. El asistente le
 * anunció «lo cargo en IMPUESTOS MUNICIPALES» pero la tarjeta salió con HONORARIOS CONTADOR (el id que mandó el modelo estaba
 * corrido uno en la lista alfabética), y él mismo lo notó después («quedó adjudicado a HONORARIOS CONTADOR, que no es la
 * correcta»). Nada contrastaba el id con el nombre anunciado.
 *
 * Lo que fija este archivo (la tool recibe el parámetro nuevo `subcategoria` con el NOMBRE que se le dice a la persona):
 *  - CA6: id de una subcategoría + nombre de OTRA que existe → la tarjeta usa la nombrada y la respuesta de la tool trae
 *    `aviso_subcategoria` (se prueba con el loop completo del asistente, con el modelo simulado);
 *  - CA7: un nombre que no existe → `faltan` con la lista de subcategorías y ninguna tarjeta; sólo el nombre (sin id) →
 *    se usa la subcategoría que se llama así;
 *  - CA8 (guarda): id y nombre que coinciden → tarjeta con ese id y sin aviso; sin `subcategoria` el comportamiento es el de hoy.
 *
 * Ningún test sale a la red. PHP 7.4.
 *
 * @group chat-ia
 * @group asistente-diario-20261213-b
 */
class N3_Gasto_con_la_subcategoria_anunciada_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** @var \App\Models\ExpenseConcept ALQUILER */
    protected $alquiler;

    /** @var \App\Models\ExpenseConcept HONORARIOS CONTADOR (la que se cuela por el id corrido: «h» del plan) */
    protected $honorarios;

    /** @var \App\Models\ExpenseConcept IMPUESTOS MUNICIPALES (la que se anuncia: «i» del plan) */
    protected $impuestos;

    /** @var \App\Models\Caja La caja de efectivo. */
    protected $caja_efectivo;

    /** @var string La confianza que tenía el dueño antes del test. */
    protected $confianza_anterior;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-n3',
            'services.deepseek.model'          => 'deepseek-general-n3',
            'services.deepseek.model_agil'     => 'deepseek-flash-n3',
            'services.deepseek.model_profundo' => 'deepseek-pro-n3',
        ]);

        // El dueño sembrado auto-ejecuta las tarjetas con otra confianza: en «cauteloso» la tarjeta espera el sí.
        $this->confianza_anterior = (string) User::where('id', $this->dueno->id)->value('agente_confianza');

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso', 'agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil']);
        $this->dueno = $this->dueno->fresh();
        $this->actuar_como($this->dueno);

        $categoria = ExpenseCategory::create(['name' => 'Egresos N3', 'user_id' => $this->dueno->id]);

        // Orden alfabético del caso real: HONORARIOS CONTADOR va justo antes de IMPUESTOS MUNICIPALES.
        $this->alquiler   = ExpenseConcept::create(['name' => 'ALQUILER', 'user_id' => $this->dueno->id, 'expense_category_id' => $categoria->id, 'num' => 1]);
        $this->honorarios = ExpenseConcept::create(['name' => 'HONORARIOS CONTADOR', 'user_id' => $this->dueno->id, 'expense_category_id' => $categoria->id, 'num' => 2]);
        $this->impuestos  = ExpenseConcept::create(['name' => 'IMPUESTOS MUNICIPALES', 'user_id' => $this->dueno->id, 'expense_category_id' => $categoria->id, 'num' => 3]);

        $this->caja_efectivo = Caja::create(['name' => 'CAJA EFECTIVO N3', 'user_id' => $this->dueno->id, 'num' => 1]);

        (new CajaAperturaHelper($this->caja_efectivo->id))->abrir_caja();

        $this->caja_efectivo->current_acount_payment_methods()->sync([$this->metodo('Efectivo')->id]);
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_anterior]);

        parent::tearDown();
    }

    /** Un método de pago del catálogo global, por nombre. */
    protected function metodo($nombre)
    {
        return CurrentAcountPaymentMethod::where('name', $nombre)->first();
    }

    /** La fila de pago en efectivo con la caja del escenario. */
    protected function fila_de_efectivo()
    {
        return ['metodo_de_pago_id' => $this->metodo('Efectivo')->id, 'caja_id' => $this->caja_efectivo->id];
    }

    /**
     * Una conversación con el pedido de la persona y un assistant pendiente.
     *
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Cargá 180.000 de ABL en efectivo', 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * proponer_gasto por el despacho real, decodificado.
     *
     * @param  array  $input
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant
     * @return array
     */
    protected function gasto(array $input, $conversation, $assistant)
    {
        $resultado = HerramientasDeCarga::ejecutar('proponer_gasto', array_merge([
            'monto' => 180000,
            'pagos' => [$this->fila_de_efectivo()],
        ], $input), $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * La subcategoría con la que quedó guardada una tarjeta.
     *
     * @param  int  $tarjeta_id
     * @return int
     */
    protected function concepto_de_la_tarjeta($tarjeta_id)
    {
        return (int) AiMessageAction::find($tarjeta_id)->datos['expense_concept_id'];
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

    /**
     * CA6 — El loop completo: el modelo propone el gasto con el id de HONORARIOS CONTADOR pero anuncia IMPUESTOS MUNICIPALES.
     * La tarjeta guarda IMPUESTOS MUNICIPALES y lo que vuelve al modelo trae `aviso_subcategoria`.
     *
     * @test
     */
    public function ca6_el_loop_completo_deja_la_tarjeta_en_la_subcategoria_anunciada()
    {
        list($conversation, $assistant) = $this->conversacion();

        Http::fake([
            'api.deepseek.com/*' => Http::sequence()
                ->push($this->respuesta('tool_use', [[
                    'type'  => 'tool_use',
                    'id'    => 'toolu_n3_1',
                    'name'  => 'proponer_gasto',
                    'input' => [
                        'subcategoria_id' => $this->honorarios->id,
                        'subcategoria'    => 'IMPUESTOS MUNICIPALES',
                        'monto'           => 180000,
                        'pagos'           => [$this->fila_de_efectivo()],
                    ],
                ]]), 200)
                ->push($this->respuesta('end_turn', [['type' => 'text', 'text' => 'Te dejé la tarjeta del ABL en IMPUESTOS MUNICIPALES.']]), 200)
                ->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (N3)']], 500)),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        (new AsistenteIaService())->responder($conversation, $assistant);

        $tarjetas = AiMessageAction::where('ai_message_id', $assistant->id)->where('tipo', AiMessageAction::TIPO_GASTO)->get();

        $this->assertCount(1, $tarjetas, 'Una sola tarjeta de gasto.');
        $this->assertSame((int) $this->impuestos->id, $this->concepto_de_la_tarjeta($tarjetas[0]->id), 'La tarjeta tiene que quedar en la subcategoría anunciada, no en la del id.');

        // Lo que se le devolvió al modelo en la segunda vuelta (el resultado de la tool) trae el aviso.
        $cuerpos = [];

        foreach (Http::recorded() as $par) {

            $cuerpos[] = $par[0]->body();
        }

        $this->assertCount(2, $cuerpos, 'El loop hace dos vueltas con el modelo.');
        $this->assertStringContainsString('aviso_subcategoria', $cuerpos[1], 'El resultado de la tool avisa que se corrigió la subcategoría.');
        $this->assertStringContainsString('IMPUESTOS MUNICIPALES', $cuerpos[1]);
    }

    /**
     * CA6 (por la tool) — Lo mismo sin el loop, para ver el aviso entero: nombra la que se usó y la que venía por el id.
     *
     * @test
     */
    public function ca6_la_respuesta_de_la_tool_trae_el_aviso_con_las_dos_subcategorias()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->gasto(['subcategoria_id' => $this->honorarios->id, 'subcategoria' => 'IMPUESTOS MUNICIPALES'], $conversation, $assistant);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $this->impuestos->id, $this->concepto_de_la_tarjeta($respuesta['tarjeta_id']));
        $this->assertArrayHasKey('aviso_subcategoria', $respuesta);
        $this->assertStringContainsString('IMPUESTOS MUNICIPALES', $respuesta['aviso_subcategoria']);
        $this->assertStringContainsString('HONORARIOS CONTADOR', $respuesta['aviso_subcategoria']);
    }

    /**
     * CA7 — Un nombre que no existe con un id que sí: no se arma tarjeta, `faltan` trae las subcategorías.
     *
     * @test
     */
    public function ca7_un_nombre_que_no_existe_no_arma_tarjeta_y_trae_las_opciones()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->gasto(['subcategoria_id' => $this->honorarios->id, 'subcategoria' => 'ABL'], $conversation, $assistant);

        $this->assertFalse($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($respuesta['faltan'], 'Tiene que preguntar qué subcategoría es.');
        $this->assertStringContainsString('IMPUESTOS MUNICIPALES', json_encode($respuesta['opciones'], JSON_UNESCAPED_UNICODE), 'Con la lista de subcategorías.');
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Ninguna tarjeta nueva.');
    }

    /**
     * CA7 — Sólo el nombre (sin id): se usa la subcategoría que se llama así, sin importar mayúsculas.
     *
     * @test
     */
    public function ca7_solo_el_nombre_usa_la_subcategoria_que_se_llama_asi()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->gasto(['subcategoria' => 'impuestos municipales'], $conversation, $assistant);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $this->impuestos->id, $this->concepto_de_la_tarjeta($respuesta['tarjeta_id']));
    }

    /**
     * CA8 (guarda) — Id y nombre que coinciden: la tarjeta es la de ese id y no hay aviso.
     *
     * @test
     */
    public function ca8_con_id_y_nombre_que_coinciden_no_hay_aviso()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->gasto(['subcategoria_id' => $this->honorarios->id, 'subcategoria' => 'Honorarios Contador'], $conversation, $assistant);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $this->honorarios->id, $this->concepto_de_la_tarjeta($respuesta['tarjeta_id']));
        $this->assertArrayNotHasKey('aviso_subcategoria', $respuesta);
    }

    /**
     * CA8 (guarda) — Sin `subcategoria` manda el id, como hoy.
     *
     * @test
     */
    public function ca8_sin_el_nombre_manda_el_id_como_siempre()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->gasto(['subcategoria_id' => $this->alquiler->id], $conversation, $assistant);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $this->alquiler->id, $this->concepto_de_la_tarjeta($respuesta['tarjeta_id']));
        $this->assertArrayNotHasKey('aviso_subcategoria', $respuesta);
    }

    /**
     * CA6 (schema) — la propiedad nueva `subcategoria` va AL FINAL del schema de proponer_gasto (prefijo del caché).
     *
     * @test
     */
    public function ca6_el_schema_declara_subcategoria_al_final()
    {
        $definicion = null;

        foreach (HerramientasDeCarga::definiciones(false) as $herramienta) {

            if ($herramienta['name'] === 'proponer_gasto') {
                $definicion = $herramienta;
            }
        }

        $this->assertNotNull($definicion);

        $propiedades = array_keys($definicion['input_schema']['properties']);

        $this->assertSame('subcategoria', end($propiedades));
    }
}
