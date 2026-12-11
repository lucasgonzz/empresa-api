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
 * Misión asistente-diario-20261211, revisión 1 (L1) — una corrección que nombra los DOS montos reemplaza la tarjeta cuyo monto se corrige.
 *
 * 🔴 EL DEFECTO: «No, eran 6000, no 5000» tiene los dos importes en un mismo mensaje y la convivencia de L1 los tomaba por dos gastos pedidos juntos:
 * la tarjeta de 5000 quedaba viva. Con dos tarjetas vivas, «la de azúcar era 1700, no 1650» reemplazaba la equivocada (la de 7500). Convivencia sólo si los
 * montos se dijeron como gastos distintos («7500 de hojas y 1650 de azúcar»), no en un patrón de corrección (no / era / eran / en vez de / sino).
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

        // Una sola caja de efectivo: sin ambigüedad de caja ni de método.
        $caja = Caja::create(['name' => 'CAJA R1', 'user_id' => $this->dueno->id, 'num' => 1]);
        (new CajaAperturaHelper($caja->id))->abrir_caja();
        $caja->current_acount_payment_methods()->sync([CurrentAcountPaymentMethod::where('name', 'Efectivo')->first()->id]);
    }

    /** Un turno de la persona con su assistant pendiente (en la conversación dada o una nueva). */
    protected function turno($pedido, $conversation = null)
    {
        $conversation = $conversation ?: AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /** Cierra el assistant del turno anterior. */
    protected function cerrar(AiMessage $assistant)
    {
        $assistant->contenido = 'Te dejé la tarjeta.';
        $assistant->estado    = 'listo';
        $assistant->save();
    }

    /** proponer_gasto en efectivo. */
    protected function gasto($conversation, $assistant, $monto)
    {
        $resultado = HerramientasDeCarga::ejecutar('proponer_gasto', [
            'subcategoria_id' => $this->concepto->id,
            'monto'           => $monto,
            'pagos'           => [['metodo_de_pago_id' => CurrentAcountPaymentMethod::where('name', 'Efectivo')->first()->id]],
        ], $conversation, $assistant);

        return json_decode($resultado['content'], true);
    }

    protected function estado($tarjeta_id)
    {
        return AiMessageAction::find($tarjeta_id)->estado_guardado();
    }

    /**
     * 🔴 «No, eran 6000, no 5000» con una sola tarjeta de 5000 viva: la reemplaza (hoy queda viva).
     *
     * @test
     */
    public function una_correccion_con_los_dos_montos_reemplaza_la_tarjeta_vieja()
    {
        list($conversation, $primero) = $this->turno('Cargame el flete de 5000 en efectivo');
        $cinco = $this->gasto($conversation, $primero, 5000);
        $this->assertTrue($cinco['ok'], json_encode($cinco, JSON_UNESCAPED_UNICODE));
        $this->cerrar($primero);

        list(, $segundo) = $this->turno('No, eran 6000, no 5000', $conversation);
        $seis = $this->gasto($conversation, $segundo, 6000);

        $this->assertTrue($seis['ok'], json_encode($seis, JSON_UNESCAPED_UNICODE));
        $this->assertSame(AiMessageAction::ESTADO_REEMPLAZADA, $this->estado($cinco['tarjeta_id']), 'La de 5000 se corrigió: no puede seguir viva.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($seis['tarjeta_id']));
    }

    /**
     * 🔴 Con dos tarjetas vivas (7500 y 1650), «la de azúcar era 1700, no 1650» reemplaza sólo la de 1650; la de 7500 sigue viva.
     *
     * @test
     */
    public function la_correccion_de_una_de_dos_tarjetas_reemplaza_solo_la_nombrada()
    {
        list($conversation, $primero) = $this->turno('necesito poner en gastos de hoy 7500 de hojas y 1650 de azucar, en efectivo');
        $hojas  = $this->gasto($conversation, $primero, 7500);
        $azucar = $this->gasto($conversation, $primero, 1650);
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($hojas['tarjeta_id']), 'Primero: las dos conviven.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($azucar['tarjeta_id']));
        $this->cerrar($primero);

        list(, $segundo) = $this->turno('la de azúcar era 1700, no 1650', $conversation);
        $corregida = $this->gasto($conversation, $segundo, 1700);

        $this->assertTrue($corregida['ok'], json_encode($corregida, JSON_UNESCAPED_UNICODE));
        $this->assertSame(AiMessageAction::ESTADO_REEMPLAZADA, $this->estado($azucar['tarjeta_id']), 'Se reemplaza la de 1650.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $this->estado($hojas['tarjeta_id']), 'La de 7500 sigue viva.');
    }

    /**
     * 🔴 La descripción de proponer_gasto no invita a evitar reemplaza_a en una corrección.
     *
     * @test
     */
    public function la_descripcion_no_dice_que_no_hace_falta_reemplaza_a_en_una_correccion()
    {
        $descripcion = '';

        foreach (HerramientasDeCarga::definiciones() as $herramienta) {
            if ($herramienta['name'] === 'proponer_gasto') {
                $descripcion = (string) $herramienta['description'];
            }
        }

        $this->assertStringNotContainsString('no hace falta reemplaza_a', $descripcion);
        $this->assertStringContainsString('corrección', $descripcion);
        $this->assertStringContainsString('reemplaza_a', $descripcion);
    }
}
