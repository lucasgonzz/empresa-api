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
use App\Services\AsistenteIa\HerramientasDeCarga;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261213-b, ronda 2 (revisión 1, punto N3): el contraste del nombre anunciado con el id no puede rechazar
 * un id correcto por una variante mínima («Categoría · Subcategoría», «del contador») ni elegir cualquiera cuando hay dos subcategorías
 * con el mismo nombre. PHP 7.4.
 *
 * @group chat-ia
 * @group asistente-diario-20261213-b
 */
class R2_N3_Controles_de_la_ronda_2_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected $honorarios;
    protected $impuestos;
    protected $otros_a;
    protected $otros_b;
    protected $caja;
    protected $confianza_anterior;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        $this->confianza_anterior = (string) User::where('id', $this->dueno->id)->value('agente_confianza');

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);
        $this->dueno = $this->dueno->fresh();
        $this->actuar_como($this->dueno);

        $impuestos = ExpenseCategory::create(['name' => 'Impuestos', 'user_id' => $this->dueno->id]);
        $servicios = ExpenseCategory::create(['name' => 'Servicios', 'user_id' => $this->dueno->id]);
        $varios    = ExpenseCategory::create(['name' => 'Varios', 'user_id' => $this->dueno->id]);

        $this->honorarios = ExpenseConcept::create(['name' => 'HONORARIOS CONTADOR', 'user_id' => $this->dueno->id, 'expense_category_id' => $servicios->id, 'num' => 1]);
        $this->impuestos  = ExpenseConcept::create(['name' => 'IMPUESTOS MUNICIPALES', 'user_id' => $this->dueno->id, 'expense_category_id' => $impuestos->id, 'num' => 2]);
        $this->otros_a    = ExpenseConcept::create(['name' => 'OTROS', 'user_id' => $this->dueno->id, 'expense_category_id' => $servicios->id, 'num' => 3]);
        $this->otros_b    = ExpenseConcept::create(['name' => 'OTROS', 'user_id' => $this->dueno->id, 'expense_category_id' => $varios->id, 'num' => 4]);

        $this->caja = Caja::create(['name' => 'CAJA EFECTIVO R2', 'user_id' => $this->dueno->id, 'num' => 1]);

        (new CajaAperturaHelper($this->caja->id))->abrir_caja();

        $efectivo = CurrentAcountPaymentMethod::where('name', 'Efectivo')->first();

        $this->caja->current_acount_payment_methods()->sync([$efectivo->id]);
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_anterior]);

        parent::tearDown();
    }

    /**
     * proponer_gasto por el despacho real.
     *
     * @param  array  $input
     * @return array
     */
    protected function gasto(array $input)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Cargá 180.000 de ABL en efectivo', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $efectivo = CurrentAcountPaymentMethod::where('name', 'Efectivo')->first();

        $resultado = HerramientasDeCarga::ejecutar('proponer_gasto', array_merge([
            'monto' => 180000,
            'pagos' => [['metodo_de_pago_id' => $efectivo->id, 'caja_id' => $this->caja->id]],
        ], $input), $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /** El concepto con el que quedó guardada la tarjeta. */
    protected function concepto_de($respuesta)
    {
        return (int) AiMessageAction::find($respuesta['tarjeta_id'])->datos['expense_concept_id'];
    }

    /**
     * @test
     */
    public function el_id_correcto_con_la_forma_categoria_punto_subcategoria_sigue_con_ese_id()
    {
        $respuesta = $this->gasto(['subcategoria_id' => $this->impuestos->id, 'subcategoria' => 'Impuestos · IMPUESTOS MUNICIPALES']);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $this->impuestos->id, $this->concepto_de($respuesta));
        $this->assertArrayNotHasKey('aviso_subcategoria', $respuesta);
    }

    /**
     * @test
     */
    public function una_variante_minima_con_del_sigue_con_el_id()
    {
        $respuesta = $this->gasto(['subcategoria_id' => $this->honorarios->id, 'subcategoria' => 'Honorarios del contador']);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $this->honorarios->id, $this->concepto_de($respuesta));
        $this->assertArrayNotHasKey('aviso_subcategoria', $respuesta);
    }

    /**
     * @test
     */
    public function con_dos_subcategorias_del_mismo_nombre_y_un_id_que_no_coincide_pregunta()
    {
        $respuesta = $this->gasto(['subcategoria_id' => $this->honorarios->id, 'subcategoria' => 'OTROS']);

        $this->assertFalse(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($respuesta['faltan']);

        $opciones = json_encode($respuesta['opciones'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Servicios', $opciones);
        $this->assertStringContainsString('Varios', $opciones);
        $this->assertSame(0, AiMessageAction::where('tipo', AiMessageAction::TIPO_GASTO)->count(), 'Sin tarjeta.');
    }

    /**
     * @test
     */
    public function el_caso_real_sigue_corrigiendo_el_id()
    {
        $respuesta = $this->gasto(['subcategoria_id' => $this->honorarios->id, 'subcategoria' => 'IMPUESTOS MUNICIPALES']);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $this->impuestos->id, $this->concepto_de($respuesta));
        $this->assertArrayHasKey('aviso_subcategoria', $respuesta);
    }
}
