<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\ExpenseCategory;
use App\Models\ExpenseConcept;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261222 (AA7, CA14 y CA15) — ofrecer primero la subcategoría que ya existe y no
 * contarle al dueño fallas internas.
 *
 * El caso real (conversación 221): se creó la subcategoría «931» existiendo «CARGAS SOCIALES», y el asistente le dijo
 * al dueño «el sistema no reconoció el nombre de la subcategoría que mandé».
 *
 * Nada sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class AA22_8_Gasto_con_subcategoria_existente_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** @var ExpenseCategory */
    protected $categoria;

    /** @var array<int,ExpenseConcept> */
    protected $conceptos = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);
        $this->dueno = $this->dueno->fresh();
        $this->actuar_como($this->dueno);

        $this->categoria = ExpenseCategory::create(['name' => 'Gastos del local AA22', 'user_id' => $this->dueno->id]);

        foreach (['CARGAS SOCIALES AA22', 'IMPUESTOS MUNICIPALES AA22'] as $i => $nombre) {
            $this->conceptos[] = ExpenseConcept::create(['name' => $nombre, 'user_id' => $this->dueno->id, 'expense_category_id' => $this->categoria->id, 'num' => $i + 1]);
        }
    }

    /**
     * CA14: la tarjeta se arma y el resultado trae las subcategorías de la categoría.
     *
     * @test
     */
    public function ca14_subcategoria_nueva_trae_las_existentes()
    {
        $respuesta = $this->gasto(['subcategoria_nueva' => '931', 'categoria' => 'Gastos del local AA22']);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertSame(1, AiMessageAction::where('id', $respuesta['tarjeta_id'])->count(), 'La tarjeta se arma como hoy.');

        $existentes = $this->buscar_clave($respuesta, 'subcategorias_de_la_categoria');

        $this->assertNotNull($existentes, 'Falta subcategorias_de_la_categoria: ' . json_encode($respuesta));
        $this->assertCount(2, $existentes);

        $texto = json_encode($existentes, JSON_UNESCAPED_UNICODE);

        foreach ($this->conceptos as $concepto) {
            $this->assertStringContainsString((string) $concepto->name, $texto);
            $this->assertStringContainsString((string) $concepto->id, $texto);
        }

        $this->assertNotEmpty($this->buscar_clave($respuesta, 'antes_de_confirmar'));
    }

    /**
     * CA14 (negativo, pasa hoy): en una categoría nueva o vacía no viajan esas claves.
     *
     * @test
     */
    public function ca14_categoria_vacia_sin_claves()
    {
        ExpenseCategory::create(['name' => 'Categoria vacia AA22', 'user_id' => $this->dueno->id]);

        foreach (['Categoria vacia AA22', 'Categoria sin crear AA22'] as $categoria) {
            $respuesta = $this->gasto(['subcategoria_nueva' => '931', 'categoria' => $categoria]);

            $this->assertTrue($respuesta['ok'], json_encode($respuesta));
            $this->assertNull($this->buscar_clave($respuesta, 'subcategorias_de_la_categoria'), $categoria);
            $this->assertNull($this->buscar_clave($respuesta, 'antes_de_confirmar'), $categoria);
        }
    }

    /**
     * CA15: la consigna pide no contar fallas internas y ofrecer primero la existente; el `faltan` de una
     * subcategoría anunciada que no coincide está dirigido al modelo.
     *
     * @test
     */
    public function ca15_consigna_y_faltan_sin_fallas_internas()
    {
        list($conversation, $assistant) = $this->conversacion();

        $prompt = (new AsistenteIaService())->build_system_prompt($conversation, $this->dueno, true, true);

        $this->assertStringContainsString('creás vos con proponer_alta de expense_concept', $prompt, 'La frase que fija el test 71 sigue.');
        $this->assertStringContainsString('Nunca le cuentes a la persona que el sistema no reconoció algo que mandaste', $prompt);
        $this->assertStringContainsString('ofrecé ésa primero', $prompt);

        $respuesta = $this->gasto([
            'subcategoria_id' => (int) $this->conceptos[0]->id,
            'subcategoria'    => 'Formulario inexistente AA22',
        ]);

        $this->assertNotEmpty($this->buscar_clave($respuesta, 'faltan'), json_encode($respuesta));

        $texto = mb_strtolower(json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $this->assertStringNotContainsString('nombraste', $texto);
        $this->assertStringNotContainsString('no reconoció', $texto);
    }

    // ---------------------------------------------------------------------

    /** Conversación del dueño con su assistant pendiente. */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Cargame el 931, 50000 en efectivo', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * proponer_gasto por el despacho real, con monto y efectivo.
     *
     * @param  array  $input
     * @return array
     */
    protected function gasto(array $input)
    {
        list($conversation, $assistant) = $this->conversacion();

        $efectivo = CurrentAcountPaymentMethod::where('name', 'Efectivo')->first();

        $resultado = HerramientasDeCarga::ejecutar('proponer_gasto', $input + [
            'monto' => 50000,
            'pagos' => [['metodo_de_pago_id' => $efectivo->id]],
        ], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * El valor de una clave en cualquier nivel del resultado, o null.
     *
     * @param  mixed  $datos
     * @param  string  $clave
     * @return mixed
     */
    protected function buscar_clave($datos, $clave)
    {
        if (!is_array($datos)) {
            return null;
        }

        if (array_key_exists($clave, $datos)) {
            return $datos[$clave];
        }

        foreach ($datos as $valor) {
            $encontrado = $this->buscar_clave($valor, $clave);

            if (!is_null($encontrado)) {
                return $encontrado;
            }
        }

        return null;
    }
}
