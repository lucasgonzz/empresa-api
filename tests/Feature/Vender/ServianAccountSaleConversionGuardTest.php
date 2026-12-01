<?php

namespace Tests\Feature\Vender;

use App\Models\Caja;
use Tests\Feature\EdicionCompletaVenta\EdicionCompletaVentaTestCase;

/** Verifica que editar el medio de pago no retire movimientos de una venta ya vinculada. */
class ServianAccountSaleConversionGuardTest extends EdicionCompletaVentaTestCase
{
    /** Un cobro dirigido e imputado debe conservar la venta a la que se aplicó. */
    public function test_account_sale_with_allocated_payment_cannot_be_converted_to_cash(): void
    {
        // Registrar primero un cobro real para establecer una imputación y un destino explícito.
        $this->enable_account_payment();
        $customer = $this->cliente_nuevo('Cliente de conversión con cobro');
        $account = $this->cuenta($customer, self::PESOS);
        $sale = $this->vender($customer, self::PESOS, 1000);
        $debit = $this->debito_de($sale, $account);
        $payment = $this->pagar($customer, $account, [
            $this->fila_de_pago(self::PESOS, self::PESOS, 300, $this->caja_pesos),
        ], ['to_pay' => ['id' => $debit->id]]);
        $this->assertEquals($debit->id, $payment->fresh()->to_pay_id);
        $this->assertTrue($debit->pagado_por()->reorder()->exists());

        // Dejar el comercio sin cajas para que la guarda a comprobar sea la del débito.
        Caja::where('user_id', $this->usuario->id)->delete();

        $this->assert_rejected_without_financial_changes($sale, $customer, $this->cash_selection());
    }

    /** La conversión tampoco puede desvincular una devolución asentada en la cuenta. */
    public function test_account_sale_with_credit_note_cannot_be_converted_to_cash(): void
    {
        // La devolución crea la nota de crédito y su vinculación mediante la API real.
        $this->enable_account_payment();
        $customer = $this->cliente_nuevo('Cliente de conversión con devolución');
        $sale = $this->vender($customer, self::PESOS, 1000);
        $this->avanzar_reloj_de_ventas();
        $this->postJson('api/devoluciones', [
            'sale_id' => $sale->id,
            'client_id' => $customer->id,
            'generar_current_acount' => true,
            'total_devolucion' => 100,
            'observaciones' => 'Devolución parcial',
            'items' => [],
            'descriptions' => [],
            'discounts' => [],
            'surchages' => [],
            'regresar_stock' => false,
            'update_unidades_devueltas' => false,
        ])->assertCreated();
        $this->assertTrue($sale->current_acounts()->whereNotNull('haber')->exists());
        Caja::where('user_id', $this->usuario->id)->delete();

        $this->assert_rejected_without_financial_changes($sale, $customer, $this->cash_selection());
    }

    /** Un plan existente impide retirar el débito que todavía deben cubrir sus cuotas. */
    public function test_account_sale_with_payment_plan_cannot_be_converted_to_cash(): void
    {
        // Una venta con plan aún sin cobros distingue esta guarda de la detección de imputaciones.
        $this->enable_account_payment();
        $customer = $this->cliente_nuevo('Cliente de conversión con plan');
        $sale = $this->vender($customer, self::PESOS, 1000);
        $this->avanzar_reloj_de_ventas();
        $this->postJson('api/payment-plan', [
            'sale_id' => $sale->id,
            'cantidad_cuotas' => 2,
            'frequency' => 'monthly',
            'start_date' => date('Y-m-d'),
        ])->assertCreated();
        Caja::where('user_id', $this->usuario->id)->delete();

        $this->assert_rejected_without_financial_changes($sale, $customer, $this->cash_selection());
    }

    /**
     * Una edición que mantiene la revisión pendiente no reemplaza el débito ni borra un cobro.
     *
     * @param bool $is_cash Si la venta inicial está cobrada.
     * @param string $check_field Marca de revisión con la que quedaría la venta.
     * @dataProvider account_conversion_in_review
     */
    public function test_sale_in_review_cannot_switch_payment_mode(bool $is_cash, string $check_field): void
    {
        // Las marcas de revisión impiden recalcular el débito, aunque no haya caja ni imputación.
        $this->enable_account_payment();
        Caja::where('user_id', $this->usuario->id)->delete();
        $customer = $this->cliente_nuevo('Cliente de conversión durante revisión');
        $cash = $this->cash_selection();
        $account = ['omitir_en_cuenta_corriente' => 0, 'current_acount_payment_method_id' => 0, 'selected_payment_methods' => []];
        $sale = $this->vender($customer, self::PESOS, 1000, $is_cash ? $cash : $account);
        $next_payment = ($is_cash ? $account : $cash) + [$check_field => 1];

        $this->assert_rejected_without_financial_changes($sale, $customer, $next_payment);
    }

    /** @return array Ambas marcas de revisión y ambas direcciones del cambio de cobro. */
    public function account_conversion_in_review(): array
    {
        return [
            'cuenta a contado para revisar' => [false, 'to_check'],
            'cuenta a contado revisada' => [false, 'checked'],
            'contado a cuenta para revisar' => [true, 'to_check'],
            'contado a cuenta revisada' => [true, 'checked'],
        ];
    }

    /** Activa la preferencia del dueño en el fixture local. */
    private function enable_account_payment(): void
    {
        $this->usuario->update(['cuenta_corriente_como_medio_de_pago' => true]);
    }

    /** @return array Campos del selector cuando el usuario elige cobrar la venta en efectivo. */
    private function cash_selection(): array
    {
        return [
            'omitir_en_cuenta_corriente' => 1,
            'current_acount_payment_method_id' => $this->metodo_efectivo->id,
            'selected_payment_methods' => [],
        ];
    }

    /**
     * Ejecuta el PUT real y compara el estado financiero, incluidas imputaciones y métodos adjuntos.
     *
     * @param \App\Models\Sale $sale Venta guardada.
     * @param \App\Models\Client $customer Cliente de la cuenta.
     * @param array $next_payment Nueva elección y estado de revisión del PUT.
     * @return void
     */
    private function assert_rejected_without_financial_changes($sale, $customer, array $next_payment): void
    {
        // La foto incluye deuda, cobros, imputaciones, saldos, planes y estado de los artículos.
        $before = $this->foto_cruda($sale, [$customer]);
        $payment_method_ids = $sale->current_acount_payment_methods()->pluck('current_acount_payment_methods.id')->all();

        $this->put_venta($sale, $this->payload_de_edicion($sale, $next_payment))->assertStatus(422);

        $this->assertSame($before, $this->foto_cruda($sale, [$customer]));
        $this->assertSame($payment_method_ids, $sale->current_acount_payment_methods()->pluck('current_acount_payment_methods.id')->all());
    }
}
