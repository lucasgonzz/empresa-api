<?php

namespace Tests\Feature\Presupuestos;

use App\Http\Controllers\Helpers\PdfDocument\BudgetPdfDocument;
use App\Models\Budget;
use App\Models\Discount;
use App\Models\ExtencionEmpresa;
use App\Models\Iva;
use App\Models\IvaCondition;
use App\Models\PdfColumnProfile;
use App\Models\Surchage;
use Tests\Concerns\DocumentosParaPdf;
use Tests\EmpresaTestCase;
use Tests\Feature\Pdf\Concerns\ComprobantesConDisenoDePagina;

/** El PDF toma el IVA incluido de la evidencia del presupuesto y concilia con su total guardado. */
class PdfPresupuestoIvaTest extends EmpresaTestCase
{
    use DocumentosParaPdf;
    use ComprobantesConDisenoDePagina;

    /** Prepara un comercio con sus perfiles y un cliente responsable inscripto. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->preparar_dueno_para_pdf();
        $this->actingAs($this->dueno, 'web');
    }

    /** Los diseños por defecto, la reversión y los perfiles de otros modelos mantienen sus importes. */
    public function test_el_diseno_persiste_la_opcion_y_puede_revertir_el_pdf(): void
    {
        $profile = $this->diseno('budget', 'Presupuesto');
        $budget = $this->guardar_presupuesto($this->datos_presupuesto(281.50, $this->renglones_mixtos()));
        $profile_url = 'api/pdf-column-profiles/'.$profile->id;
        $original = $this->renderizar(new BudgetPdfDocument($budget), $profile);

        $this->assertDibujaTexto('Total: $281,50', $original);
        $this->assertNoDibujaTexto('Precio sin IVA', $original);
        $this->assertFalse($profile->show_budget_iva_breakdown);

        $this->putJson($profile_url, ['show_budget_iva_breakdown' => true])->assertOk();
        $this->putJson($profile_url, ['name' => 'Presupuesto con ajustes'])->assertOk();
        $this->assertTrue($profile->fresh()->show_budget_iva_breakdown);

        $active = $this->renderizar(new BudgetPdfDocument($budget->fresh()), $profile->fresh());
        $this->assertDibujaTexto('Precio sin IVA', $active);
        $this->assertDibujaTexto('Total con IVA: $281,50', $active);

        $free_prices = $this->diseno('budget', 'Presupuesto sin precios');
        $free_prices->show_budget_iva_breakdown = true;
        $this->assertPdfSinImportes(
            $this->renderizar(new BudgetPdfDocument($budget->fresh()), $free_prices)
        );

        $this->putJson($profile_url, ['show_budget_iva_breakdown' => false])->assertOk();
        $reverted = $this->renderizar(new BudgetPdfDocument($budget->fresh()), $profile->fresh());
        $this->assertSame($this->textos_legibles($original), $this->textos_legibles($reverted));
        $this->assertSame('281.50', number_format((float) $budget->fresh()->total, 2, '.', ''));
        $this->assertSame([121.0, 110.5, 50.0], $budget->fresh()->articles->pluck('pivot.price')->map(function ($price) { return (float) $price; })->all());

        $order = $this->diseno('order', 'Pedido online');
        $this->putJson('api/pdf-column-profiles/'.$order->id, ['show_budget_iva_breakdown' => true])->assertOk();
        $this->assertFalse($order->fresh()->show_budget_iva_breakdown);
    }

    /** El pie del perfil y el de cajas muestran los mismos importes por alícuota. */
    public function test_imprime_unitarios_netos_y_las_dos_alicuotas_en_filas_y_cajas(): void
    {
        $budget = $this->guardar_presupuesto($this->datos_presupuesto(281.50, $this->renglones_mixtos()));
        $profile = $this->perfil_con_iva();

        foreach ([null, $this->pie_con_caja()] as $layout) {
            $profile->page_layout = $layout;
            $pdf = $this->renderizar(new BudgetPdfDocument($budget), $profile);
            $this->assertDibujaTexto('Precio sin IVA', $pdf);
            $this->assertGreaterThanOrEqual(2, count(array_keys($this->textos_legibles($pdf), '$100', true)));
            $this->assertDibujaTexto('$50', $pdf);
            $this->assertDibujaTexto('Subtotal neto: $250', $pdf);
            $this->assertDibujaTexto('IVA 10,5%: $10,50', $pdf);
            $this->assertDibujaTexto('IVA 21%: $21', $pdf);
            $this->assertNoDibujaTexto('IVA 0%: $0', $pdf);
            $this->assertDibujaTexto('Total con IVA: $281,50', $pdf);
        }

        $budget->client->update(['iva_condition_id' => IvaCondition::where('name', 'Consumidor final')->firstOrFail()->id]);
        $pdf = $this->renderizar(new BudgetPdfDocument($budget->fresh()), $profile);
        $this->assertDibujaTexto('Total: $281,50', $pdf);
        $this->assertNoDibujaTexto('Precio sin IVA', $pdf);
        $this->assertNoDibujaTexto('Subtotal neto: $250', $pdf);
    }

    /** Reparte y redondea los ajustes una sola vez, con cantidad fraccionaria y bonificación. */
    public function test_neto_e_iva_suman_el_total_guardado_con_ajustes_y_redondeo(): void
    {
        $lines = $this->renglones_mixtos();
        $lines[0]['amount'] = 1.5;
        $lines[0]['bonus'] = 10;
        $discount = Discount::create(['name' => 'Descuento general', 'percentage' => 10, 'user_id' => $this->dueno->id]);
        $surcharge = Surchage::create(['name' => 'Recargo general', 'percentage' => 5, 'user_id' => $this->dueno->id]);
        $data = $this->datos_presupuesto(300.00, $lines);
        $data['discounts'] = [['id' => $discount->id, 'percentage' => 10]];
        $data['surchages'] = [['id' => $surcharge->id, 'percentage' => 5]];
        $data['forzar_total_monto'] = -6.04;

        $budget = $this->guardar_presupuesto($data);
        $pdf = $this->renderizar(new BudgetPdfDocument($budget), $this->perfil_con_iva());
        $this->assertDibujaTexto('Total con IVA: $300', $pdf);
        $this->assertTotalesConciliados($pdf, 30000);

        // Los precios ajustados directo ya contienen descuento y recargo. El PDF no los vuelve a aplicar.
        $data['articles'] = $this->renglones_mixtos();
        $data['total'] = 281.50;
        $data['forzar_total_monto'] = null;
        $data['aplicar_descuentos_directo_a_items'] = 1;
        $data['aplicar_recargos_directo_a_items'] = 1;
        $budget_direct = $this->guardar_presupuesto($data);
        $direct = $this->renderizar(new BudgetPdfDocument($budget_direct), $this->perfil_con_iva());
        $this->assertDibujaTexto('Subtotal neto: $250', $direct);
        $this->assertDibujaTexto('Total con IVA: $281,50', $direct);
        $this->assertTotalesConciliados($direct, 28150);
    }

    /** La diferencia entre el precio enviado y el pivot redondeado no es IVA ni pierde la evidencia. */
    public function test_reconcilia_el_total_si_el_pivot_redondeo_el_precio_de_origen(): void
    {
        $line = $this->renglon('Tornillo a granel', 0.333, 21);
        $line['amount'] = 100;
        $data = $this->datos_presupuesto(33.30, [$line]);
        $budget = $this->guardar_presupuesto($data);
        $this->assertSame(0.33, (float) $budget->articles->first()->pivot->price);

        $pdf = $this->renderizar(new BudgetPdfDocument($budget), $this->perfil_con_iva());
        $this->assertDibujaTexto('Subtotal neto: $27,52', $pdf);
        $this->assertDibujaTexto('IVA 21%: $5,78', $pdf);
        $this->assertDibujaTexto('Total con IVA: $33,30', $pdf);

        // Un formulario anterior sólo conoce el valor que se guardó en el pivot.
        unset($data['articles'][0]['pdf_iva_rate']);
        $data['articles'][0]['price'] = 0.33;
        $this->putJson('api/budget/'.$budget->id, $data)->assertOk();
        $pdf_editado = $this->renderizar(new BudgetPdfDocument($budget->fresh()), $this->perfil_con_iva());
        $this->assertDibujaTexto('IVA 21%: $5,78', $pdf_editado);
        $this->assertDibujaTexto('Total con IVA: $33,30', $pdf_editado);
    }

    /** Cambiar el catálogo, guardar con SPA anterior y duplicar mantienen el IVA de origen. */
    public function test_conserva_evidencia_al_reimprimir_editar_y_duplicar(): void
    {
        $lines = $this->renglones_mixtos();
        $data = $this->datos_presupuesto(281.50, $lines);
        $budget = $this->guardar_presupuesto($data);
        $rate = Iva::where('percentage', '27')->first();
        if (!$rate) {
            $rate = Iva::create(['name' => '27%', 'percentage' => '27']);
        }
        $budget->articles->first()->update(['iva_id' => $rate->id]);

        foreach ($data['articles'] as &$line) {
            unset($line['pdf_iva_rate']);
        }
        unset($line);
        $this->putJson('api/budget/'.$budget->id, $data)->assertOk();

        $extension = ExtencionEmpresa::where('slug', 'duplicar_presupuestos')->first()
            ?? ExtencionEmpresa::forceCreate(['slug' => 'duplicar_presupuestos', 'name' => 'Duplicar presupuestos']);
        $this->dueno->extencions()->syncWithoutDetaching([$extension->id]);
        $duplicate = $this->postJson('api/budget/'.$budget->id.'/duplicate')->assertCreated();
        $copy = Budget::findOrFail($duplicate->json('model.id'));

        foreach ([$budget->fresh(), $copy] as $stored) {
            $pdf = $this->renderizar(new BudgetPdfDocument($stored), $this->perfil_con_iva());
            $this->assertDibujaTexto('IVA 21%: $21', $pdf);
            $this->assertDibujaTexto('IVA 10,5%: $10,50', $pdf);
            $this->assertDibujaTexto('Total con IVA: $281,50', $pdf);
        }
    }

    /** Un histórico sin alícuotas guarda su precio original y usa el importe autorizado al guardar. */
    public function test_historico_sin_evidencia_conserva_el_importe_persistido(): void
    {
        $lines = $this->renglones_mixtos();
        foreach ($lines as &$line) {
            unset($line['pdf_iva_rate']);
        }
        unset($line);

        $budget = $this->guardar_presupuesto($this->datos_presupuesto(281.51, $lines));
        $profile = $this->perfil_con_iva();
        $pdf = $this->renderizar(new BudgetPdfDocument($budget), $profile);
        $this->assertDibujaTexto('$121', $pdf);
        $this->assertDibujaTexto('Total: $281,51', $pdf);
        $this->assertDibujaTexto('Desglose de IVA no disponible', $pdf);
        $this->assertNoDibujaTexto('Precio sin IVA', $pdf);
        $this->assertNoDibujaTexto('IVA 21%: $21', $pdf);

        $no_iva = $this->datos_presupuesto(281.50, $lines);
        $no_iva['iva_aplicado'] = 0;
        $budget = $this->guardar_presupuesto($no_iva);
        $pdf = $this->renderizar(new BudgetPdfDocument($budget), $profile);
        $this->assertDibujaTexto('Precio sin IVA', $pdf);
        $this->assertDibujaTexto('Subtotal neto: $281,50', $pdf);
        $this->assertDibujaTexto('Total: $281,50', $pdf);
        $this->assertNoDibujaTexto('Total con IVA: $281,50', $pdf);
    }

    /** Cajas personalizadas en varias hojas conservan desglose y espacio para el último renglón. */
    public function test_dibuja_desglose_en_cada_hoja_si_el_diseno_lo_pide(): void
    {
        $lines = $this->renglones_mixtos();
        for ($index = 1; $index <= 65; $index++) {
            $lines[] = $this->renglon('Adicional '.str_pad((string) $index, 2, '0', STR_PAD_LEFT), 1, 0);
        }

        $budget = $this->guardar_presupuesto($this->datos_presupuesto(346.50, $lines));
        $profile = $this->perfil_con_iva();
        $profile->page_layout = $this->pie_con_caja();
        $profile->show_totals_on_each_page = true;
        $pdf = $this->renderizar(new BudgetPdfDocument($budget), $profile);
        $this->assertGreaterThan(1, $this->cantidad_de_hojas($pdf));
        $this->assertDibujaTexto('Adicional 65', $pdf);
        foreach ($this->hojas($pdf) as $sheet) {
            $this->assertDibujaTexto('Total con IVA: $346,50', $sheet);
        }
    }

    /** Arma las tres tasas con precios unitarios distintos y la misma base gravada de cien. */
    private function renglones_mixtos(): array
    {
        return [
            $this->renglon('Insumo general', 121, 21),
            $this->renglon('Insumo reducido', 110.50, 10.5),
            $this->renglon('Insumo exento', 50, 0),
        ];
    }

    /**
     * Artículo y precio tal como viajan desde Vender.
     * @param string $name Nombre de prueba.
     * @param float $price Precio unitario final.
     * @param float $rate Alícuota de IVA incluida en ese precio.
     */
    private function renglon(string $name, float $price, float $rate): array
    {
        $article = $this->crear_articulo($name, ['costo_real' => 5]);

        return [
            'id' => $article->id,
            'name' => $article->name,
            'amount' => 1,
            'price' => $price,
            'costo_real' => 5,
            'bonus' => null,
            'location' => null,
            'pdf_iva_rate' => $rate,
        ];
    }

    /**
     * Datos mínimos del alta y edición de un cliente responsable inscripto.
     * @param float $total Total de Vender.
     * @param array $lines Filas ya preciadas.
     */
    private function datos_presupuesto(float $total, array $lines): array
    {
        $client = $this->crear_cliente();
        $client->update(['iva_condition_id' => IvaCondition::where('name', 'Responsable inscripto')->firstOrFail()->id]);

        return [
            'budget_status_id' => 1,
            'client_id' => $client->id,
            'discount_stock' => 0,
            'iva_aplicado' => 1,
            'discounts_in_services' => 1,
            'surchages_in_services' => 1,
            'total' => $total,
            'articles' => $lines,
            'discounts' => [],
            'surchages' => [],
            'services' => [],
            'promocion_vinotecas' => [],
            'combos' => [],
        ];
    }

    /**
     * Crea el documento por su ruta normal y vuelve a leerlo de la base.
     * @param array $data Datos de Vender.
     */
    private function guardar_presupuesto(array $data): Budget
    {
        $response = $this->postJson('api/budget', $data)->assertCreated();

        return Budget::findOrFail($response->json('model.id'));
    }

    /** Activa la presentación en memoria para probar su recorrido en ambos renderizadores. */
    private function perfil_con_iva(): PdfColumnProfile
    {
        $profile = $this->diseno('budget', 'Presupuesto');
        $profile->show_budget_iva_breakdown = true;

        return $profile;
    }

    /** Caja de totales con estilos propios, usando los campos que ofrece el editor. */
    private function pie_con_caja(): array
    {
        return $this->diseno_de_pagina([], [
            $this->caja_de_diseno('caja_totales', 12, [
                $this->campo_de_caja('tot_subtotal'),
                $this->campo_de_caja('tot_total', ['negrita' => true, 'tamano' => 11]),
            ], '', 'gris'),
        ]);
    }

    /**
     * Lee los importes impresos, en centavos, y verifica tanto la suma como el número de alícuotas.
     * @param string $pdf Documento con sus streams sin compresión.
     * @param int $expected Total en centavos.
     */
    private function assertTotalesConciliados(string $pdf, int $expected): void
    {
        $amounts = [];
        foreach ($this->textos_legibles($pdf) as $text) {
            if (preg_match('/^(?:Subtotal neto|IVA (?:10,5|21)%): \$([\d.,]+)$/', $text, $match)) {
                $amounts[] = (int) round(100 * (float) str_replace(['.', ','], ['', '.'], $match[1]));
            }
        }

        $this->assertCount(3, $amounts);
        $this->assertSame($expected, array_sum($amounts));
    }
}
