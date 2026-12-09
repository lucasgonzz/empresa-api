<?php

namespace Tests\Feature\Vender;

use App\Http\Controllers\CommonLaravel\AuthController;
use App\Http\Controllers\Helpers\AfipHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Pdf\NewSalePdf;
use App\Models\AfipTicket;
use App\Models\Article;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\PriceType;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Smalot\PdfParser\Parser;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t221-m59 (ticket 221, La Martina): opción por negocio, apagada por defecto, para que
 * los importes escritos en Personalizado de UN artículo (el "Varios" del negocio) reciban el descuento
 * automático del medio de pago. La API sólo persiste la opción y guarda la venta con el precio que
 * manda Vender; el cálculo en pantalla se prueba en empresa-spa.
 *
 * Cubre CA1 (apagada por defecto), CA2 (guardar, conservar, quitar, empleado), CA3 (artículo de otro
 * negocio) y CA10 (venta guardada, total, factura y comprobante coherentes, con la opción activa y apagada).
 */
class DescuentoPagoEnPersonalizadoTest extends EmpresaTestCase
{
    /** Columna nueva de `users` con el id del artículo elegido por el dueño (null = apagada). */
    private const COLUMN = 'custom_price_payment_discount_article_id';

    /** Id del medio de pago Efectivo en la base sembrada. */
    private const CASH = 3;

    /** Mensaje exacto que ve el dueño cuando elige un artículo ajeno (PLAN §2.2). */
    private const FOREIGN_ARTICLE_MESSAGE = 'El artículo elegido para el descuento por medio de pago no es de este negocio.';

    /**
     * CA1 y CA2: la opción nace apagada, el dueño la guarda con el id de su Varios, un perfil sin la
     * clave (SPA anterior) la conserva, mandar null la apaga y otro negocio no se entera.
     */
    public function test_option_is_off_by_default_and_saved_per_owner(): void
    {
        // CA1: la columna existe y vale null para el dueño autenticado y para otro negocio recién creado.
        $owner = auth()->user();
        $other_owner = User::factory()->create();
        $this->assertTrue(Schema::hasColumn('users', self::COLUMN), 'Falta la columna users.'.self::COLUMN);
        $this->assertNull($owner->fresh()->{self::COLUMN});
        $this->assertNull($other_owner->fresh()->{self::COLUMN});

        // CA2: el dueño elige su artículo Varios y el perfil lo devuelve con el nombre del artículo.
        $varios = $this->create_varios_article($owner);
        $this->save_profile($owner, [self::COLUMN => $varios->id])
            ->assertJsonPath('model.'.self::COLUMN, $varios->id)
            ->assertJsonPath('model.custom_price_payment_discount_article.name', 'Varios');
        $this->assertSame($varios->id, $owner->fresh()->{self::COLUMN});

        // Un perfil de una SPA anterior no trae la clave: el valor se conserva.
        $legacy_profile = $owner->fresh()->toArray();
        unset($legacy_profile[self::COLUMN], $legacy_profile['custom_price_payment_discount_article']);
        $this->putJson('api/user/'.$owner->id, $legacy_profile)->assertOk()
            ->assertJsonPath('model.'.self::COLUMN, $varios->id);
        $this->assertSame($varios->id, $owner->fresh()->{self::COLUMN});

        // Mandar null apaga la opción.
        $this->save_profile($owner, [self::COLUMN => null])
            ->assertJsonPath('model.'.self::COLUMN, null);
        $this->assertNull($owner->fresh()->{self::COLUMN});

        // Otro negocio sigue apagado durante todo el recorrido.
        $this->assertNull($other_owner->fresh()->{self::COLUMN});
    }

    /**
     * CA2: el empleado no cambia la opción del negocio, ni en su propio perfil, y al autenticarse
     * lee el id del dueño dentro de `owner`.
     */
    public function test_employee_cannot_change_it_and_reads_owner_value(): void
    {
        // El dueño ya eligió su Varios y un empleado con acceso administrativo opera el negocio.
        $owner = auth()->user();
        $varios = $this->create_varios_article($owner);
        $this->save_profile($owner, [self::COLUMN => $varios->id]);
        $employee = User::factory()->create(['owner_id' => $owner->id, 'admin_access' => 1]);
        $this->actingAs($employee, 'web');

        // El empleado intenta apagarla en el dueño y fijarla en su propio perfil.
        $profile = $employee->fresh()->toArray();
        $profile[self::COLUMN] = null;
        $this->putJson('api/user/'.$owner->id, $profile)->assertOk();
        $profile[self::COLUMN] = $varios->id;
        $this->putJson('api/user/'.$employee->id, $profile)->assertOk();

        $this->assertSame($varios->id, $owner->fresh()->{self::COLUMN});
        $this->assertNull($employee->fresh()->{self::COLUMN});

        // Autenticación del empleado: el dueño viaja con el id elegido.
        $authenticated = (new AuthController())->set_employee_props($employee->fresh())->toArray();
        $this->assertSame($varios->id, $authenticated['owner'][self::COLUMN]);
    }

    /**
     * CA3: un artículo de otro negocio se rechaza con 422 y el mensaje exacto, sin guardar nada y
     * conservando el valor anterior.
     */
    public function test_rejects_article_from_another_business_with_clear_message(): void
    {
        // El dueño tiene elegido su Varios y otro negocio tiene un artículo propio.
        $owner = auth()->user();
        $varios = $this->create_varios_article($owner);
        $this->save_profile($owner, [self::COLUMN => $varios->id]);
        $other_owner = User::factory()->create();
        $foreign_article = $this->create_varios_article($other_owner);

        // El perfil trae además un cambio de nombre: tampoco debe guardarse (el rechazo es previo a todo efecto).
        $name_before = $owner->fresh()->name;
        $profile = array_replace($owner->fresh()->toArray(), [
            self::COLUMN => $foreign_article->id,
            'name' => 'Nombre que no debe guardarse',
        ]);
        $this->putJson('api/user/'.$owner->id, $profile)
            ->assertStatus(422)
            ->assertJsonPath('message', self::FOREIGN_ARTICLE_MESSAGE);

        $this->assertSame($varios->id, $owner->fresh()->{self::COLUMN});
        $this->assertSame($name_before, $owner->fresh()->name);
        $this->assertNull($other_owner->fresh()->{self::COLUMN});
    }

    /**
     * CA10: la venta guardada con las filas que manda Vender queda coherente en pivots, total,
     * recálculo de la API, factura y comprobante, con la opción activa y apagada.
     *
     * @param bool $active Si el dueño eligió su Varios para el descuento del medio de pago.
     * @param int $first_row Precio guardado de la fila escrita de 3.000.
     * @param int $second_row Precio guardado de la fila escrita de 2.000.
     * @param int $total Total esperado de la venta.
     * @dataProvider sale_cases
     */
    public function test_sale_rows_total_invoice_and_pdf_match(bool $active, int $first_row, int $second_row, int $total): void
    {
        // La opción se guarda por la API de configuración, como lo hace el dueño.
        $owner = auth()->user();
        $varios = $this->create_varios_article($owner);
        if ($active) {
            $this->save_profile($owner, [self::COLUMN => $varios->id]);
            $this->assertSame($varios->id, $owner->fresh()->{self::COLUMN}, 'La opción no quedó guardada.');
        }

        // Vender manda las filas escritas con el precio tipeado y el precio final de cada fila.
        $payload = $this->sale_payload($owner, $varios, $first_row, $second_row, $total);
        $sale = Sale::findOrFail($this->postJson('api/sale', $payload)->assertStatus(201)->json('model.id'));

        // Dos filas de pivot, una por importe escrito, con el precio final de cada una.
        $rows = $sale->articles()->get();
        $this->assertCount(2, $rows);
        $prices = $rows->map(function ($row) {
            return (float) $row->pivot->price;
        })->sort()->values()->all();
        $expected_prices = [(float) min($first_row, $second_row), (float) max($first_row, $second_row)];
        $this->assertEquals($expected_prices, $prices);

        // Total guardado y recálculo de la API sumando las filas.
        $this->assertEquals($total, $sale->total);
        $this->assertEqualsWithDelta($total, SaleHelper::getTotalSale($sale, true, true, false, true), 0.01);

        // Factura: la suma del precio por renglón que calcula AfipHelper es el total.
        $invoice_total = 0;
        foreach ($rows as $row) {
            $afip = new AfipHelper(new AfipTicket(['cbte_letra' => 'A', 'cbte_tipo' => 1]), null, null, $sale->user, $sale);
            $row->is_article = true;
            $afip->article = $row;
            $invoice_total += $afip->getArticlePriceWithDiscounts() * $row->pivot->amount;
        }
        $this->assertEqualsWithDelta($total, $invoice_total, 0.01);

        // El medio de pago cobra el total completo.
        $this->assertEquals($total, $sale->current_acount_payment_methods()->whereKey(self::CASH)->sole()->pivot->amount);

        // El comprobante imprime el mismo total. El logo del fixture apunta a la web y no hace falta.
        $sale->user()->update(['image_url' => null]);
        $pdf = new NewSalePdf($sale->fresh(), null, null, null, false);
        $pdf_text = (new Parser())->parseContent($pdf->Output('S'))->getText();
        $localized_total = '$'.number_format($total, 0, '', '.');
        $this->assertMatchesRegularExpression('/(?:^|[\r\n])\s*Total:\s*'.preg_quote($localized_total, '/').'(?![\d.,])/i', $pdf_text);
    }

    /** @return array Opción activa (filas con 5% de descuento) y apagada (filas tal como se escribieron). */
    public function sale_cases(): array
    {
        return [
            'opción activa' => [true, 2850, 1900, 4750],
            'opción apagada' => [false, 3000, 2000, 5000],
        ];
    }

    /**
     * Guarda campos del perfil con la API de configuración del dueño, partiendo del perfil completo.
     *
     * @param User $owner Comercio que se configura.
     * @param array $changes Claves nuevas que viajan en el perfil.
     * @return \Illuminate\Testing\TestResponse
     */
    private function save_profile(User $owner, array $changes)
    {
        // Perfil completo porque el contrato común del formulario incluye otros campos.
        $profile = array_replace($owner->fresh()->toArray(), $changes);

        return $this->putJson('api/user/'.$owner->id, $profile)->assertOk();
    }

    /**
     * Crea el artículo "Varios" de un negocio, con un precio de lista cualquiera.
     *
     * @param User $owner Dueño del artículo.
     * @return Article
     */
    private function create_varios_article(User $owner): Article
    {
        return Article::create([
            'name' => 'Varios',
            'user_id' => $owner->id,
            'final_price' => 100,
            'status' => 'active',
        ]);
    }

    /**
     * Arma el POST de Vender: cobro íntegro en Efectivo de un Varios con dos filas escritas en Personalizado.
     *
     * @param User $owner Dueño del comercio.
     * @param Article $varios Artículo Varios.
     * @param int $first_row Precio final de la fila escrita de 3.000.
     * @param int $second_row Precio final de la fila escrita de 2.000.
     * @param int $total Total de la venta.
     * @return array
     */
    private function sale_payload(User $owner, Article $varios, int $first_row, int $second_row, int $total): array
    {
        // Cliente y lista propios para no depender del estado de la base sembrada.
        $price_list = PriceType::create(['name' => 'Lista descuento personalizado', 'user_id' => $owner->id, 'position' => 5]);
        $client = Client::create([
            'name' => 'Cliente descuento personalizado',
            'user_id' => $owner->id,
            'price_type_id' => $price_list->id,
        ]);
        CreditAccount::firstOrCreate(
            ['model_name' => 'client', 'model_id' => $client->id, 'moneda_id' => 1],
            ['saldo' => 0, 'user_id' => $owner->id]
        );

        return [
            'client_id' => $client->id,
            'price_type_id' => $price_list->id,
            'moneda_id' => 1,
            'save_current_acount' => 1,
            'omitir_en_cuenta_corriente' => 1,
            'current_acount_payment_method_id' => self::CASH,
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
            'total' => $total,
            'sub_total' => $total,
            'terminada' => 1,
            'items' => [[
                'is_article' => true,
                'id' => $varios->id,
                'name' => $varios->name,
                'price_vender' => 100,
                'amount' => 1,
                'discount' => 0,
                'price_vender_personalizado' => '',
                'varios_precios' => [
                    [
                        'id' => 1,
                        'price_vender' => 3000,
                        'amount' => 1,
                        'es_precio_personalizado' => true,
                        'price_vender_con_recargos' => $first_row,
                    ],
                    [
                        'id' => 2,
                        'price_vender' => 2000,
                        'amount' => 1,
                        'es_precio_personalizado' => true,
                        'price_vender_con_recargos' => $second_row,
                    ],
                ],
            ]],
        ];
    }
}
