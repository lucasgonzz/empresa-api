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
 * Misión asistente-diario-20261211, revisiones 1 y 2 (L1) — la convivencia de gastos es ESTRUCTURAL, no por palabras.
 *
 * 🔴 DECISIÓN DE DISEÑO (revisión 2): detectar correcciones o pedidos múltiples por listas de palabras falla para los dos lados («cambiá el de 5000 por 6000»
 * dejaba dos tarjetas confirmables = gasto duplicado; «los gastos de hoy eran 7500 de hojas y 1650 de azúcar» perdía uno). Contrato nuevo: por defecto una
 * propuesta con la misma clave reemplaza a la viva (como en develop); sólo con `es_otro_gasto: true` la nueva convive; con `reemplaza_a` se toca sólo esa. Estos
 * tests reemplazan a los de la revisión 1, que asumían la detección por texto.
 *
 * @group chat-ia
 */
class R1_Correccion_de_gasto_con_dos_montos_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** @var \App\Models\ExpenseConcept */
    protected $concepto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);
        $this->dueno = $this->dueno->fresh();
        $this->actuar_como($this->dueno);

        $categoria      = ExpenseCategory::create(['name' => 'Servicios R1', 'user_id' => $this->dueno->id]);
        $this->concepto = ExpenseConcept::create(['name' => 'Gastos R1', 'user_id' => $this->dueno->id, 'expense_category_id' => $categoria->id, 'num' => 1]);

        $caja = Caja::create(['name' => 'CAJA R1', 'user_id' => $this->dueno->id, 'num' => 1]);
        (new CajaAperturaHelper($caja->id))->abrir_caja();
        $caja->current_acount_payment_methods()->sync([CurrentAcountPaymentMethod::where('name', 'Efectivo')->first()->id]);
    }

    protected function turno($pedido, $conversation = null)
    {
        $conversation = $conversation ?: AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    protected function cerrar(AiMessage $assistant)
    {
        $assistant->contenido = 'Te dejé la tarjeta.';
        $assistant->estado    = 'listo';
        $assistant->save();
    }

    protected function gasto($conversation, $assistant, $monto, array $extra = [])
    {
        $resultado = HerramientasDeCarga::ejecutar('proponer_gasto', array_merge([
            'subcategoria_id' => $this->concepto->id,
            'monto'           => $monto,
            'pagos'           => [['metodo_de_pago_id' => CurrentAcountPaymentMethod::where('name', 'Efectivo')->first()->id]],
        ], $extra), $conversation, $assistant);

        return json_decode($resultado['content'], true);
    }

    protected function estado($tarjeta_id)
    {
        return AiMessageAction::find($tarjeta_id)->estado_guardado();
    }

    /**
     * 🔴 Cualquier forma de corregir un monto, sin flag, reemplaza la tarjeta vieja: nunca quedan dos confirmables («No, eran 6000, no 5000», «cambiá el de
     * 5000 por 6000», «pasalo de 5000 a 6000»).
     *
     * @test
     */
    public function cualquier_correccion_sin_el_flag_reemplaza_la_tarjeta_vieja()
    {
        foreach (['No, eran 6000, no 5000', 'cambiá el de 5000 por 6000', 'pasalo de 5000 a 6000'] as $correccion) {

            list($conversation, $primero) = $this->turno('Cargame el flete de 5000 en efectivo');
            $cinco = $this->gasto($conversation, $primero, 5000);
            $this->assertTrue($cinco['ok'], json_encode($cinco, JSON_UNESCAPED_UNICODE));
            $this->cerrar($primero);

            list(, $segundo) = $this->turno($correccion, $conversation);
            $seis = $this->gasto($conversation, $segundo, 6000);

            $this->assertTrue($seis['ok'], json_encode($seis, JSON_UNESCAPED_UNICODE));
            $this->assertSame(AiMessageAction::ESTADO_REEMPLAZADA, $this->estado($cinco['tarjeta_id']), 'Con «' . $correccion . '» la de 5000 no puede seguir viva.');
            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($seis['tarjeta_id']));
        }
    }

    /**
     * 🔴 Varios gastos distintos con `es_otro_gasto`: conviven aunque el mensaje sea «los gastos de hoy eran 7500 de hojas y 1650 de azúcar» o «mejor cargame…»;
     * y la corrección de uno con `reemplaza_a` reemplaza sólo ése.
     *
     * @test
     */
    public function los_gastos_distintos_con_el_flag_conviven_diga_lo_que_diga_el_mensaje()
    {
        foreach (['los gastos de hoy eran 7500 de hojas y 1650 de azucar, en efectivo', 'mejor cargame 7500 de hojas y 1650 de azucar, en efectivo'] as $pedido) {

            list($conversation, $primero) = $this->turno($pedido);
            $hojas  = $this->gasto($conversation, $primero, 7500);
            $azucar = $this->gasto($conversation, $primero, 1650, ['es_otro_gasto' => true]);

            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($hojas['tarjeta_id']), 'Con «' . $pedido . '» las dos conviven.');
            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($azucar['tarjeta_id']));
            $this->cerrar($primero);

            list(, $segundo) = $this->turno('la de azúcar era 1700, no 1650', $conversation);
            $corregida = $this->gasto($conversation, $segundo, 1700, ['reemplaza_a' => $azucar['tarjeta_id']]);

            $this->assertTrue($corregida['ok'], json_encode($corregida, JSON_UNESCAPED_UNICODE));
            $this->assertSame(AiMessageAction::ESTADO_REEMPLAZADA, $this->estado($azucar['tarjeta_id']), 'Se reemplaza la de 1650.');
            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($hojas['tarjeta_id']), 'La de 7500 sigue viva.');
        }
    }

    /**
     * 🔴 La descripción de proponer_gasto explica `es_otro_gasto` (y que en una corrección no se usa) y el esquema lo ofrece.
     *
     * @test
     */
    public function la_descripcion_y_el_esquema_explican_es_otro_gasto()
    {
        $herramienta = null;

        foreach (HerramientasDeCarga::definiciones() as $definicion) {
            if ($definicion['name'] === 'proponer_gasto') {
                $herramienta = $definicion;
            }
        }

        $this->assertNotNull($herramienta);
        $this->assertArrayHasKey('es_otro_gasto', $herramienta['input_schema']['properties']);
        $this->assertStringContainsString('es_otro_gasto', (string) $herramienta['description']);
        $this->assertStringContainsString('en una corrección', (string) $herramienta['description']);
        $this->assertStringNotContainsString('no hace falta reemplaza_a', (string) $herramienta['description']);
    }
}
