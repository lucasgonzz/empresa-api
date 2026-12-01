<?php

namespace Tests\Feature\Vender;

use App\Http\Controllers\CommonLaravel\AuthController;
use App\Http\Controllers\Helpers\AfipHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Pdf\NewSalePdf;
use App\Models\AfipTicket;
use App\Models\Article;
use App\Models\Caja;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\Cuota;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\CurrentAcountPaymentMethodDiscount;
use App\Models\Discount;
use App\Models\PriceType;
use App\Models\Sale;
use App\Models\Surchage;
use App\Models\User;
use Smalot\PdfParser\Parser;
use Tests\EmpresaTestCase;

/** Prueba el perfil del negocio y el contrato HTTP que usa Vender para guardar ventas. */
class ServianVenderPaymentOptionsTest extends EmpresaTestCase
{
    private const ADJUST_CUSTOM_PRICE = 'recargos_en_precios_personalizados';
    private const ACCOUNT_PAYMENT = 'cuenta_corriente_como_medio_de_pago';
    private const CASH = 3;
    private const CREDIT_CARD = 5;

    /** Las dos preferencias nacen apagadas, se guardan por dueño y soportan perfiles anteriores. */
    public function test_owner_can_save_new_preferences_without_affecting_other_businesses(): void
    {
        // El dueño autenticado y otro comercio sin preferencias configuradas.
        $owner = auth()->user();
        $other_owner = User::factory()->create();
        $owner_url = 'api/user/'.$owner->id;

        $this->assertFalse($other_owner->fresh()->{self::ADJUST_CUSTOM_PRICE});
        $this->assertFalse($other_owner->fresh()->{self::ACCOUNT_PAYMENT});

        // El primer guardado enciende las dos opciones.
        $this->save_preferences($owner, [self::ADJUST_CUSTOM_PRICE => true, self::ACCOUNT_PAYMENT => true])
            ->assertJsonPath('model.'.self::ADJUST_CUSTOM_PRICE, true)
            ->assertJsonPath('model.'.self::ACCOUNT_PAYMENT, true);

        // Un perfil de una SPA anterior no incluye las preferencias.
        $legacy_profile = $owner->fresh()->toArray();
        unset($legacy_profile[self::ADJUST_CUSTOM_PRICE], $legacy_profile[self::ACCOUNT_PAYMENT]);
        $this->putJson($owner_url, $legacy_profile)->assertOk()
            ->assertJsonPath('model.'.self::ADJUST_CUSTOM_PRICE, true)
            ->assertJsonPath('model.'.self::ACCOUNT_PAYMENT, true);

        // Apagar una opción no apaga la otra.
        $legacy_profile[self::ACCOUNT_PAYMENT] = false;
        $this->putJson($owner_url, $legacy_profile)->assertOk()
            ->assertJsonPath('model.'.self::ADJUST_CUSTOM_PRICE, true)
            ->assertJsonPath('model.'.self::ACCOUNT_PAYMENT, false);
        $this->assertFalse($other_owner->fresh()->{self::ADJUST_CUSTOM_PRICE});
        $this->assertFalse($other_owner->fresh()->{self::ACCOUNT_PAYMENT});
    }

    /** El empleado ve las opciones del negocio en autenticación y no modifica ninguna de las dos. */
    public function test_employee_reads_owner_preferences_without_overwriting_them(): void
    {
        // El negocio las activa antes de que opere un empleado con acceso administrativo.
        $owner = auth()->user();
        $this->save_preferences($owner, [self::ADJUST_CUSTOM_PRICE => true, self::ACCOUNT_PAYMENT => true]);
        $employee = User::factory()->create(['owner_id' => $owner->id, 'admin_access' => 1]);
        $this->actingAs($employee, 'web');

        // El mismo perfil intenta guardar preferencias en el dueño y luego en el empleado.
        $profile = $employee->fresh()->toArray();
        $profile[self::ADJUST_CUSTOM_PRICE] = false;
        $profile[self::ACCOUNT_PAYMENT] = false;
        $this->putJson('api/user/'.$owner->id, $profile)->assertOk();

        $profile[self::ADJUST_CUSTOM_PRICE] = true;
        $profile[self::ACCOUNT_PAYMENT] = true;
        $this->putJson('api/user/'.$employee->id, $profile)->assertOk();

        $this->assertFalse($employee->fresh()->{self::ADJUST_CUSTOM_PRICE});
        $this->assertFalse($employee->fresh()->{self::ACCOUNT_PAYMENT});

        // Resolver el perfil como lo hace autenticación, incluido el comercio del empleado.
        $authenticated = (new AuthController())->set_employee_props($employee->fresh())->toArray();
        $this->assertTrue($authenticated['owner'][self::ADJUST_CUSTOM_PRICE]);
        $this->assertTrue($authenticated['owner'][self::ACCOUNT_PAYMENT]);
    }

    /** La misma venta con cliente queda como deuda o como un cobro en efectivo según su elección. */
    public function test_sale_records_either_customer_debt_or_cash_payment(): void
    {
        // Los dos POST comparten cliente, renglón e importe.
        $owner = auth()->user();
        $this->save_preferences($owner, [self::ACCOUNT_PAYMENT => true]);
        $account_sale = $this->sale_payload($owner);
        $cash_sale = array_replace($account_sale, [
            'omitir_en_cuenta_corriente' => 1,
            'current_acount_payment_method_id' => self::CASH,
        ]);
        $method_ids = CurrentAcountPaymentMethod::orderBy('id')->pluck('id')->all();

        $on_account = $this->create_sale($account_sale);
        // La guarda de doble clic distingue las dos ventas por la ventana de cinco segundos.
        $this->travel(6)->seconds();
        try {
            $paid = $this->create_sale($cash_sale);
        } finally {
            $this->travelBack();
        }

        $this->assertEquals(1000, $on_account->current_acounts()->sole()->debe);
        $this->assertSame(0, $on_account->current_acount_payment_methods()->count());
        $this->assertSame(0, $paid->current_acounts()->count());
        $this->assertEquals(1000, $paid->current_acount_payment_methods()->whereKey(self::CASH)->sole()->pivot->amount);
        $this->assertSame($method_ids, CurrentAcountPaymentMethod::orderBy('id')->pluck('id')->all());
    }

    /**
     * Cada forma de cobro contradice una venta a cuenta cuando la opción está activada.
     *
     * @param bool $editing Si la venta ya existe.
     * @param array $payment Medio único o reparto cobrado que contradice la deuda.
     * @dataProvider paid_account_conflicts
     */
    public function test_rejects_paid_methods_before_writing(bool $editing, array $payment): void
    {
        // El total de la petición inválida se distingue de cualquier venta anterior.
        $owner = auth()->user();
        $this->save_preferences($owner, [self::ACCOUNT_PAYMENT => true]);
        $payload = $this->sale_payload($owner);
        $contradictory_payload = array_replace($payload, $payment, ['total' => 1500, 'sub_total' => 1500]);

        if (!$editing) {
            // El alta propone cobrar y dejar deuda a la vez.
            $sale_count = Sale::where('user_id', $owner->id)->count();
            $this->postJson('api/sale', $contradictory_payload)->assertStatus(422);
            $this->assertSame($sale_count, Sale::where('user_id', $owner->id)->count());

            return;
        }

        // Sin enviar la omisión, el PUT debe leer el estado persistido de la venta.
        $sale = $this->create_sale($payload);
        $debt_id = $sale->current_acounts()->sole()->id;
        unset($contradictory_payload['omitir_en_cuenta_corriente']);
        $this->putJson('api/sale/'.$sale->id, $contradictory_payload)->assertStatus(422);
        $this->assertEquals(1000, $sale->fresh()->total);
        $this->assertSame($debt_id, $sale->current_acounts()->sole()->id);
        $this->assertSame(0, $sale->current_acount_payment_methods()->count());
    }

    /** @return array Cada camino de escritura y tipo de cobro contradictorio. */
    public function paid_account_conflicts(): array
    {
        // Los importes e identificadores reales alcanzan la misma validación que los cobros válidos.
        $cash = ['current_acount_payment_method_id' => self::CASH];
        $split = ['selected_payment_methods' => [['current_acount_payment_method_id' => self::CASH, 'amount' => 1500]]];

        return [
            'alta con medio único' => [false, $cash],
            'alta con reparto' => [false, $split],
            'edición con medio único' => [true, $cash],
            'edición con reparto' => [true, $split],
        ];
    }

    /** Conserva el camino legado de ventas a cuenta con un método de pago residual en el payload. */
    public function test_legacy_account_sale_still_accepts_residual_payment_fields(): void
    {
        // Una SPA anterior puede mandar el método por defecto aunque la venta quede a cuenta.
        $owner = auth()->user();
        $payload = array_replace($this->sale_payload($owner), [
            'current_acount_payment_method_id' => self::CASH,
        ]);

        $sale = $this->create_sale($payload);
        $this->assertEquals(1000, $sale->current_acounts()->sole()->debe);
        $this->assertSame(0, $sale->current_acount_payment_methods()->count());
    }

    /** Alterna una venta editable entre contado y cuenta sin conservar cobros ni duplicar débitos. */
    public function test_editing_sale_switches_payment_without_duplicating_debt(): void
    {
        // La edición de un cobro está permitida para un medio único en comercios sin cajas.
        $owner = auth()->user();
        Caja::where('user_id', $owner->id)->delete();
        $this->save_preferences($owner, [self::ACCOUNT_PAYMENT => true]);
        $account_sale = $this->sale_payload($owner);
        $cash_sale = array_replace($account_sale, [
            'omitir_en_cuenta_corriente' => 1,
            'current_acount_payment_method_id' => self::CASH,
        ]);

        // Se parte de una venta cobrada para verificar que el PUT realmente retira el pivote.
        $sale = $this->create_sale($cash_sale);
        $url = 'api/sale/'.$sale->id;
        $this->assertSame(1, $sale->current_acount_payment_methods()->count());

        $this->putJson($url, $account_sale)->assertOk();
        $this->assertEquals(1000, $sale->current_acounts()->sole()->debe);
        $this->assertSame(0, $sale->current_acount_payment_methods()->count());

        $this->putJson($url, $account_sale)->assertOk();
        $this->assertEquals(1000, $sale->current_acounts()->sole()->debe);

        $this->putJson($url, $cash_sale)->assertOk();
        $this->assertSame(0, $sale->current_acounts()->count());
        $this->assertEquals(1000, $sale->current_acount_payment_methods()->whereKey(self::CASH)->sole()->pivot->amount);
    }

    /** El PUT no puede convertir una deuda en un cobro que quedaría fuera del arqueo. */
    public function test_edit_does_not_convert_debt_to_unregistered_cash_with_till(): void
    {
        // Hay una caja del dueño, aunque el alta a cuenta nunca necesita una caja.
        $owner = auth()->user();
        $cash_till = Caja::create(['num' => 902001, 'user_id' => $owner->id]);
        $this->save_preferences($owner, [self::ACCOUNT_PAYMENT => true]);
        $account_sale = $this->sale_payload($owner);
        $sale = $this->create_sale($account_sale);
        $original_debt = $sale->current_acounts()->sole();
        $cash_sale = array_replace($account_sale, [
            'omitir_en_cuenta_corriente' => 1,
            'current_acount_payment_method_id' => self::CASH,
            'caja_id' => $cash_till->id,
        ]);

        $this->putJson('api/sale/'.$sale->id, $cash_sale)->assertStatus(422);
        $this->assertSame($original_debt->id, $sale->current_acounts()->sole()->id);
        $this->assertEquals(1000, $sale->current_acounts()->sole()->debe);
        $this->assertSame(0, $sale->current_acount_payment_methods()->count());
    }

    /**
     * El contrato de precios directos conserva el precio manual base y el mismo total al guardar,
     * al recalcular para factura, en el PDF real y al volver a editar.
     *
     * @param string $adjustment Ajuste que ya contiene el precio enviado por Vender.
     * @param int $amount Total unitario con el ajuste aplicado.
     * @dataProvider custom_price_adjustments
     */
    public function test_custom_price_contract_preserves_signed_adjustment_across_documents(string $adjustment, int $amount): void
    {
        // La API recibe el precio calculado por Vender y los flags que indican si es directo.
        $owner = auth()->user();
        $this->save_preferences($owner, [
            self::ADJUST_CUSTOM_PRICE => $adjustment !== 'off',
            self::ACCOUNT_PAYMENT => true,
        ]);
        $payload = $this->sale_payload($owner, $amount);
        $payload['items'][0]['price_vender_personalizado'] = 1000;

        if ($adjustment === 'discount') {
            // Como manda el panel cuando el descuento general ya integra el precio del renglón.
            $discount = Discount::create(['name' => 'Descuento Servian', 'percentage' => 10, 'user_id' => $owner->id]);
            $payload['discounts'] = [['id' => $discount->id, 'percentage' => 10]];
            $payload['aplicar_descuentos_directo_a_items'] = 1;
            $payload['items'][0]['price_vender_sin_descuentos'] = 1000;
        } elseif ($adjustment === 'surcharge') {
            // Como manda el panel cuando el recargo general ya integra el precio del renglón.
            $surcharge = Surchage::create(['name' => 'Recargo Servian', 'percentage' => 10, 'user_id' => $owner->id]);
            $payload['surchages'] = [['id' => $surcharge->id, 'percentage' => 10]];
            $payload['aplicar_recargos_directo_a_items'] = 1;
            $payload['items'][0]['price_vender_sin_recargos'] = 1000;
        } else {
            // El ajuste por método o cuotas pertenece al cobro de contado.
            $payload['omitir_en_cuenta_corriente'] = 1;
            $payload['current_acount_payment_method_id'] = self::CREDIT_CARD;
            if ($adjustment === 'installments') {
                $payload['cantidad_cuotas'] = 3;
                $payload['cuotas'] = 3;
                $payload['cuota_recargo'] = 10;
                Cuota::updateOrCreate([
                    'user_id' => $owner->id,
                    'payment_method_id' => self::CREDIT_CARD,
                    'cantidad_cuotas' => 3,
                ], ['descuento' => 0, 'recargo' => 10]);
            } else {
                CurrentAcountPaymentMethodDiscount::updateOrCreate([
                    'user_id' => $owner->id,
                    'current_acount_payment_method_id' => self::CREDIT_CARD,
                    'cuotas' => null,
                ], ['discount_percentage' => -10]);
            }
        }

        // Persistir y reabrir por la ruta real, conservando las capas de ajuste.
        $sale = $this->create_sale($payload);
        $this->assert_sale_price_surfaces($sale, $amount);
        if ($adjustment === 'discount' || $adjustment === 'surcharge') {
            $this->assertEquals($amount, $sale->current_acounts()->sole()->debe);
        }

        if (!$payload['omitir_en_cuenta_corriente']) {
            $this->putJson('api/sale/'.$sale->id, $payload)->assertOk();
            $this->assert_sale_price_surfaces($sale->fresh(), $amount);
            $this->assertEquals($amount, $sale->current_acounts()->sole()->debe);
        }
    }

    /** @return array Combinaciones de ajuste personalizado y total esperado. */
    public function custom_price_adjustments(): array
    {
        return [
            'opción apagada' => ['off', 1000],
            'ajuste del medio de pago' => ['method', 1100],
            'ajuste de cuotas' => ['installments', 1100],
            'descuento general' => ['discount', 900],
            'recargo general' => ['surcharge', 1100],
        ];
    }

    /**
     * Guarda las preferencias con la misma API de configuración que utiliza el dueño.
     *
     * @param User $owner Comercio que se está configurando.
     * @param array $preferences Opciones nuevas que viajan en el perfil.
     * @return \Illuminate\Testing\TestResponse
     */
    private function save_preferences(User $owner, array $preferences)
    {
        // Usar un perfil completo porque el contrato común del formulario todavía incluye otros campos.
        $profile = array_replace($owner->fresh()->toArray(), $preferences);

        return $this->putJson('api/user/'.$owner->id, $profile)->assertOk();
    }

    /**
     * Construye un renglón, una lista y una cuenta de cliente aislados para los POST y PUT.
     *
     * @param User $owner Dueño del comercio.
     * @param int $amount Precio final unitario y total de la venta.
     * @return array
     */
    private function sale_payload(User $owner, int $amount = 1000): array
    {
        // La lista evita depender del estado de las listas de la base sembrada.
        $price_list = PriceType::create(['name' => 'Lista Servian venta', 'user_id' => $owner->id, 'position' => 5]);
        $client = Client::create([
            'name' => 'Cliente Servian venta',
            'user_id' => $owner->id,
            'price_type_id' => $price_list->id,
            'pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar' => true,
        ]);
        CreditAccount::firstOrCreate(
            ['model_name' => 'client', 'model_id' => $client->id, 'moneda_id' => 1],
            ['saldo' => 0, 'user_id' => $owner->id]
        );
        $article = Article::create([
            'name' => 'Artículo Servian venta',
            'user_id' => $owner->id,
            'final_price' => 1000,
            'status' => 'active',
        ]);

        return [
            'client_id' => $client->id,
            'price_type_id' => $price_list->id,
            'moneda_id' => 1,
            'save_current_acount' => 1,
            'omitir_en_cuenta_corriente' => 0,
            'current_acount_payment_method_id' => 0,
            'selected_payment_methods' => [],
            'to_check' => 0,
            'checked' => 0,
            'confirmed' => 0,
            'discount_stock' => 0,
            'discounts_in_services' => 1,
            'surchages_in_services' => 1,
            'discounts' => [],
            'surchages' => [],
            'returned_items' => [],
            'total' => $amount,
            'sub_total' => $amount,
            'terminada' => 1,
            'items' => [[
                'is_article' => true,
                'id' => $article->id,
                'name' => $article->name,
                'price_vender' => $amount,
                'amount' => 1,
                'discount' => 0,
            ]],
        ];
    }

    /**
     * Lee el modelo realmente creado por el endpoint.
     *
     * @param array $payload Datos de Vender.
     * @return Sale
     */
    private function create_sale(array $payload): Sale
    {
        // La respuesta da el identificador que se comprueba en la base.
        $response = $this->postJson('api/sale', $payload)->assertStatus(201);

        return Sale::findOrFail($response->json('model.id'));
    }

    /**
     * Compara las superficies de lectura con el total que mandó Vender.
     *
     * @param Sale $sale Venta persistida.
     * @param int $amount Total unitario esperado.
     * @return void
     */
    private function assert_sale_price_surfaces(Sale $sale, int $amount): void
    {
        // La existencia de la partida se valida al leer el pivote, no a partir del payload devuelto.
        $item = $sale->articles()->sole();
        $this->assertEquals($amount, $item->pivot->price);
        $this->assertEquals($amount, $sale->total);
        $this->assertEqualsWithDelta($amount, SaleHelper::getTotalSale($sale, true, true, false, true), 0.01);

        // El cálculo de factura se ejecuta en memoria, sin solicitar un comprobante a ARCA.
        $afip = new AfipHelper(new AfipTicket(['cbte_letra' => 'A', 'cbte_tipo' => 1]), null, null, $sale->user, $sale);
        $item->is_article = true;
        $afip->article = $item;
        $this->assertEqualsWithDelta($amount, $afip->getArticlePriceWithDiscounts(), 0.01);

        // El logo del fixture apunta a la web y no hace falta para renderizar el total.
        $sale->user()->update(['image_url' => null]);
        // El remito comercial real se renderiza en memoria y se comprueba el total impreso.
        $pdf = new NewSalePdf($sale, null, null, null, false);
        $pdf_text = (new Parser())->parseContent($pdf->Output('S'))->getText();
        $localized_amount = '$'.number_format($amount, 0, '', '.');
        $this->assertMatchesRegularExpression('/(?:^|[\r\n])\s*Total:\s*'.preg_quote($localized_amount, '/').'(?![\d.,])/i', $pdf_text);
    }
}
