<?php

namespace Tests\Feature\Vender;

use App\Models\Caja;
use Tests\Feature\EdicionCompletaVenta\EdicionCompletaVentaTestCase;

/** Verifica la validación de un PUT parcial contra el estado guardado del cobro. */
class ServianConcurrentPaymentValidationTest extends EdicionCompletaVentaTestCase
{
    /** Un PUT de contado sin datos de cobro debe conservar el pago existente al ser rechazado. */
    public function test_partial_cash_update_cannot_remove_existing_payment(): void
    {
        // El modo nuevo está activo y no hay cajas que impidan abrir la edición de contado.
        $this->usuario->update(['cuenta_corriente_como_medio_de_pago' => true]);
        Caja::where('user_id', $this->usuario->id)->delete();

        // La venta ya quedó cobrada, como después de una edición anterior que eligió Efectivo.
        $customer = $this->cliente_nuevo('Cliente de contado con edición parcial');
        $sale = $this->vender($customer, self::PESOS, 1000, [
            'omitir_en_cuenta_corriente' => 1,
            'current_acount_payment_method_id' => $this->metodo_efectivo->id,
            'selected_payment_methods' => [],
        ]);
        $payment = $sale->current_acount_payment_methods()->sole();
        $this->assertEquals(1000, $payment->pivot->amount);

        // El PUT no cambia el cliente y omite tanto la decisión como los dos campos de cobro.
        $payload = $this->payload_de_edicion($sale, ['total' => 1500, 'sub_total' => 1500]);
        unset($payload['omitir_en_cuenta_corriente'], $payload['current_acount_payment_method_id'], $payload['selected_payment_methods']);

        $this->put_venta($sale, $payload)->assertStatus(422)->assertJsonPath('sin_metodo_de_pago', true);

        $this->assertEquals(1000, $sale->fresh()->total);
        $id_preserved = $sale->current_acount_payment_methods()->sole();
        $this->assertSame($payment->id, $id_preserved->id);
        $this->assertEquals(1000, $id_preserved->pivot->amount);
        $this->assertSame(0, $sale->current_acounts()->count());
    }
}
