<?php

namespace Tests\Feature\ListasSiempre;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\DesglosePrecioHelper;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeMonedaHelper;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeHelper;
use App\Http\Controllers\Helpers\import\article\motor\PreciosEnLote;
use App\Http\Controllers\Helpers\article\precios\PrecioFinalEnMasivaHelper;
use App\Http\Controllers\Helpers\article\precios\PrecioPorListaEnMasivaHelper;
use App\Models\Article;
use App\Models\Provider;
use App\Models\ProviderPriceList;

class MargenProveedorPorListaTest extends ListasSiempreTestCase
{
    public function test_una_lista_toma_el_margen_vigente_del_proveedor_y_conserva_el_personalizado(): void
    {
        [$dueno, $precio_final] = $this->con_precio_final($this->dueno_nuevo());
        $propia = $this->otra_lista($dueno, 'Mayorista', 30);
        $proveedor = Provider::create(['user_id' => $dueno->id, 'name' => 'Proveedor', 'percentage_gain' => 70]);
        $articulo = $this->articulo($dueno, 'Artículo', [
            'cost' => 100, 'provider_id' => $proveedor->id, 'percentage_gain' => 20,
            'apply_provider_percentage_gain' => 1, 'aplicar_iva' => 0,
        ]);

        ArticlePriceTypeHelper::attach_price_types($articulo, [[
            'id' => $propia->id, 'pivot' => ['percentage' => 30, 'use_provider_margin' => true],
        ]]);
        $this->recalcular($articulo, $dueno);

        $this->assertSame(170.0, (float) $this->pivote($articulo, $propia)->final_price);
        $this->assertSame(30.0, (float) $this->pivote($articulo, $propia)->percentage);
        $this->assertSame(204.0, (float) $this->pivote($articulo, $precio_final)->final_price);

        // El payload de una ficha anterior omite el check y no debe apagarlo.
        ArticlePriceTypeHelper::attach_price_types($articulo, [[
            'id' => $propia->id, 'pivot' => ['percentage' => 30],
        ]]);
        $proveedor->update(['percentage_gain' => 50]);

        $en_lote = Article::with(['provider', 'provider_price_list', 'price_types'])->findOrFail($articulo->id);
        PreciosEnLote::activar($dueno);
        try {
            ArticleHelper::setFinalPrice($en_lote, null, $dueno);
            PreciosEnLote::volcar();
        } finally {
            PreciosEnLote::descartar();
        }

        $this->assertSame(150.0, (float) $this->pivote($articulo, $propia)->final_price);
        $this->assertSame(30.0, (float) $this->pivote($articulo, $propia)->percentage);
        $this->assertSame(1, (int) $articulo->price_types()->find($propia->id)->pivot->use_provider_margin);
    }

    public function test_precio_final_puede_reemplazar_el_margen_del_articulo_y_recuperarlo(): void
    {
        [$dueno, $precio_final] = $this->con_precio_final($this->dueno_nuevo());
        $proveedor = Provider::create(['user_id' => $dueno->id, 'name' => 'Proveedor', 'percentage_gain' => 70]);
        $articulo = $this->articulo($dueno, 'Artículo', [
            'cost' => 100, 'provider_id' => $proveedor->id, 'percentage_gain' => 20,
            'apply_provider_percentage_gain' => 1, 'aplicar_iva' => 0,
        ]);

        foreach ([true, false] as $usar_proveedor) {
            ArticlePriceTypeHelper::attach_price_types($articulo, [[
                'id' => $precio_final->id, 'pivot' => ['percentage' => 20, 'use_provider_margin' => $usar_proveedor],
            ]]);
            $actualizado = $this->recalcular($articulo, $dueno);

            $this->assertSame($usar_proveedor ? 170.0 : 120.0, (float) $actualizado->final_price);
            $this->assertSame(20.0, (float) $actualizado->percentage_gain);
        }
    }

    public function test_precio_manual_de_una_lista_prevalece_y_el_check_sigue_guardado(): void
    {
        [$dueno] = $this->con_precio_final($this->dueno_nuevo());
        $propia = $this->otra_lista($dueno, 'Mayorista', 30);
        $proveedor = Provider::create(['user_id' => $dueno->id, 'name' => 'Proveedor', 'percentage_gain' => 70]);
        $articulo = $this->articulo($dueno, 'Artículo', [
            'cost' => 100, 'provider_id' => $proveedor->id, 'aplicar_iva' => 0,
        ]);

        ArticlePriceTypeHelper::attach_price_types($articulo, [[
            'id' => $propia->id, 'pivot' => [
                'percentage' => 30, 'use_provider_margin' => true, 'setear_precio_final' => 1, 'final_price' => 990,
            ],
        ]]);
        $this->recalcular($articulo, $dueno);

        $this->assertSame(990.0, (float) $this->pivote($articulo, $propia)->final_price);
        $this->assertSame(1, (int) $this->pivote($articulo, $propia)->use_provider_margin);
        $this->assertSame(30.0, (float) $this->pivote($articulo, $propia)->percentage);
    }

    public function test_una_lista_por_moneda_usa_la_lista_del_proveedor_y_preserva_sus_margenes(): void
    {
        [$dueno] = $this->con_precio_final($this->dueno_nuevo());
        $dueno = $this->con_extension($dueno, 'ventas_en_dolares');
        $propia = $this->otra_lista($dueno, 'Mayorista', 30);
        $proveedor = Provider::create(['user_id' => $dueno->id, 'name' => 'Proveedor', 'percentage_gain' => 70]);
        $lista_del_proveedor = ProviderPriceList::create(['provider_id' => $proveedor->id, 'name' => 'Convenio', 'percentage' => 40]);
        $articulo = $this->articulo($dueno, 'Artículo', [
            'cost' => 100, 'provider_id' => $proveedor->id, 'provider_price_list_id' => $lista_del_proveedor->id,
            'aplicar_iva' => 0,
        ]);
        foreach ([1 => 30, 2 => 25] as $moneda => $porcentaje) {
            $articulo->price_type_monedas()->create([
                'price_type_id' => $propia->id, 'moneda_id' => $moneda, 'percentage' => $porcentaje,
                'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => $moneda === 2 ? 1 : 0,
            ]);
        }
        ArticlePriceTypeHelper::attach_price_types($articulo, [[
            'id' => $propia->id, 'pivot' => ['percentage' => 30, 'use_provider_margin' => true],
        ]]);
        $this->recalcular($articulo, $dueno);

        $this->assertSame(140.0, (float) $this->fila_moneda($articulo, $propia, 1)->final_price);
        $this->assertSame(0.14, (float) $this->fila_moneda($articulo, $propia, 2)->final_price);
        $this->assertSame(30.0, (float) $this->fila_moneda($articulo, $propia, 1)->percentage);
        $this->assertSame(25.0, (float) $this->fila_moneda($articulo, $propia, 2)->percentage);

        $details = ArticlePriceTypeMonedaHelper::describir_lista_en_moneda($articulo->fresh(), 100, $dueno, $propia->id, 2);
        $this->assertStringContainsString('Margen del proveedor', implode(' ', DesglosePrecioHelper::solo_textos($details)));
        $this->assertStringContainsString('40%', implode(' ', DesglosePrecioHelper::solo_textos($details)));
    }

    public function test_precio_final_manualmente_fijado_ignora_el_proveedor_y_conserva_el_margen_para_volver(): void
    {
        [$dueno, $precio_final] = $this->con_precio_final($this->dueno_nuevo());
        $proveedor = Provider::create(['user_id' => $dueno->id, 'name' => 'Proveedor', 'percentage_gain' => 70]);
        $articulo = $this->articulo($dueno, 'Artículo', [
            'cost' => 100, 'provider_id' => $proveedor->id, 'percentage_gain' => 20,
            'apply_provider_percentage_gain' => 1, 'aplicar_iva' => 0,
        ]);

        ArticlePriceTypeHelper::attach_price_types($articulo, [[
            'id' => $precio_final->id,
            'pivot' => ['percentage' => 20, 'use_provider_margin' => true, 'setear_precio_final' => 1, 'final_price' => 990],
        ]]);
        $actualizado = $this->recalcular($articulo, $dueno);

        $this->assertSame(990.0, (float) $actualizado->final_price);
        $this->assertFalse(ArticleHelper::precio_sale_del_calculo($actualizado, $dueno));
        $this->assertSame(20.0, (float) $actualizado->percentage_gain);
        $this->assertSame(1, (int) $this->pivote($articulo, $precio_final)->use_provider_margin);
    }

    /** Prueba el contrato de la ficha y que una lista de otra cuenta no se pueda modificar. */
    public function test_el_guardado_de_ficha_expone_y_persiste_la_preferencia_de_la_lista(): void
    {
        [$dueno, $precio_final] = $this->con_precio_final($this->dueno_nuevo());
        $propia = $this->otra_lista($dueno, 'Mayorista', 30);
        $ajena = $this->otra_lista($this->dueno_nuevo(), 'Ajena', 30);
        $proveedor = Provider::create(['user_id' => $dueno->id, 'name' => 'Proveedor', 'percentage_gain' => 70]);
        $articulo = $this->articulo($dueno, 'Artículo', [
            'cost' => 100, 'provider_id' => $proveedor->id, 'aplicar_iva' => 0,
            'apply_provider_percentage_gain' => 0,
        ]);
        $articulo = $this->recalcular($articulo, $dueno);

        $this->actingAs($dueno, 'web');
        $this->getJson('api/price-type')
            ->assertOk()
            ->assertJsonFragment(['supports_article_price_type_provider_margin' => true]);

        $datos = array_merge($articulo->getAttributes(), [
            'cost_incluye_iva' => 0,
            'price_types' => [
                ['id' => $precio_final->id, 'pivot' => ['setear_precio_final' => 0]],
                ['id' => $propia->id, 'pivot' => ['percentage' => 30, 'use_provider_margin' => true]],
                ['id' => $ajena->id, 'pivot' => ['percentage' => 30, 'use_provider_margin' => true]],
            ],
            'price_type_monedas' => [],
            'tags' => [],
        ]);
        $this->putJson('api/article/'.$articulo->id, $datos)
            ->assertOk()
            ->assertJsonFragment(['use_provider_margin' => 1]);

        $this->assertSame(170.0, (float) $this->pivote($articulo, $propia)->final_price);
        $this->assertSame(100.0, (float) $this->pivote($articulo, $precio_final)->final_price);
        $this->assertNull($this->pivote($articulo, $ajena));
    }

    /** Las operaciones masivas detectan el margen del proveedor y conservan el propio. */
    public function test_una_suba_masiva_omite_el_margen_del_proveedor_y_si_hay_precio_manual_lo_sube(): void
    {
        [$dueno, $final] = $this->con_precio_final($this->dueno_nuevo());
        $propia = $this->otra_lista($dueno, 'Mayorista', 30);
        $proveedor = Provider::create(['user_id' => $dueno->id, 'name' => 'Proveedor', 'percentage_gain' => 70]);
        $articulo = $this->articulo($dueno, 'Artículo', [
            'cost' => 100, 'provider_id' => $proveedor->id, 'percentage_gain' => 20, 'aplicar_iva' => 0,
        ]);
        $articulo->price_types()->attach([
            $final->id => ['percentage' => 20, 'use_provider_margin' => 1],
            $propia->id => ['percentage' => 30, 'use_provider_margin' => 1],
        ]);
        $articulo = $this->recalcular($articulo, $dueno);

        $form = ['type' => PrecioFinalEnMasivaHelper::TIPO, 'key' => PrecioFinalEnMasivaHelper::SUBIR, 'value' => 10];
        $this->assertNull(PrecioFinalEnMasivaHelper::aplicar($articulo, $form, $dueno));
        $lista_form = ['key' => 'increment_percentage_gain_lista_'.$propia->id, 'value' => 10];
        $this->assertNull(PrecioPorListaEnMasivaHelper::aplicar_en_masiva($articulo, $lista_form, $dueno));
        $this->assertSame(20.0, (float) $articulo->percentage_gain);
        $this->assertSame(30.0, (float) $this->pivote($articulo, $propia)->percentage);

        $articulo->update(['price' => 200]);
        $change = PrecioFinalEnMasivaHelper::aplicar($articulo, $form, $dueno);
        $this->assertSame('price', $change['prop_key']);
        $this->assertSame(220.0, (float) $articulo->price);
    }

    /** Con fuente explícita, subir Precio final no cambia el costo que comparten las otras listas. */
    public function test_la_masiva_con_costo_mas_iva_respeta_el_margen_propio_si_el_proveedor_no_lo_aporta(): void
    {
        [$dueno, $final] = $this->con_precio_final($this->dueno_nuevo());
        $propia = $this->otra_lista($dueno, 'Mayorista', 30);
        $form = ['type' => PrecioFinalEnMasivaHelper::TIPO, 'key' => PrecioFinalEnMasivaHelper::SUBIR, 'value' => 10];

        foreach ([0 => 70, 1 => null] as $preference => $provider_margin) {
            $proveedor = Provider::create([
                'user_id' => $dueno->id, 'name' => 'Proveedor con costo más IVA',
                'percentage_gain' => $provider_margin, 'price_from_cost_mas_iva' => 1,
            ]);
            $articulo = $this->articulo($dueno, 'Artículo', [
                'cost' => 100, 'provider_id' => $proveedor->id, 'percentage_gain' => 20, 'aplicar_iva' => 0,
            ]);
            $articulo->price_types()->attach([$final->id => ['percentage' => 20, 'use_provider_margin' => $preference]]);
            $articulo = $this->recalcular($articulo, $dueno);

            $this->assertSame(120.0, (float) $articulo->final_price);
            $this->assertSame(130.0, (float) $this->pivote($articulo, $propia)->final_price);

            $change = PrecioFinalEnMasivaHelper::aplicar($articulo, $form, $dueno);
            $this->assertSame('percentage_gain', $change['prop_key']);
            $articulo = $this->recalcular($articulo, $dueno);

            $this->assertSame(132.0, (float) $articulo->final_price);
            $this->assertSame(100.0, (float) $articulo->cost);
            $this->assertSame(130.0, (float) $this->pivote($articulo, $propia)->final_price);
        }
    }
}
