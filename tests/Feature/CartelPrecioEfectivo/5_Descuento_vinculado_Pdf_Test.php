<?php

namespace Tests\Feature\CartelPrecioEfectivo;

use App\Http\Controllers\Helpers\ArticleOfferCashPriceHelper;
use App\Models\Discount;
use Illuminate\Support\Facades\DB;

/**
 * CA3 a CA9 — el PDF de ofertas con el descuento general vinculado a la plantilla
 * (misión soporte-t173-m52, ticket 173 de La Martina). Cobro: 2499 con 5 % = 2374,05 -> cartel $2.374.
 *
 * @group cartel_precio_efectivo
 */
class Descuento_vinculado_Pdf_Test extends CartelPrecioEfectivoTestCase
{
    /**
     * Plantilla del ticket con el formato efectivo prendido y el descuento vinculado.
     */
    private function plantilla_vinculada($dueno, $descuento_id, array $extra = array())
    {
        return $this->crear_plantilla($dueno, array_merge(array(
            'mostrar_precio_efectivo' => 1,
            'discount_id'             => $descuento_id,
        ), $extra));
    }

    /** @test */
    public function test_caso_del_ticket_descuento_general_5_vinculado()
    {
        $dueno = $this->crear_dueno();
        $descuento = $this->crear_descuento($dueno, 5);
        $articulo_id = $this->crear_articulo($dueno);
        $plantilla = $this->plantilla_vinculada($dueno, $descuento->id);

        $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);

        $this->assertStringContainsString('$2.499', $pdf);
        $this->assertStringContainsString('PAGANDO EN EFECTIVO', $pdf);
        $this->assertStringContainsString('O TRANSFERENCIA', $pdf);
        $this->assertStringContainsString('$2.374', $pdf);
        $this->assertStringNotContainsString('Precio sin impuestos', $pdf);
        $this->assertStringNotContainsString('Precio anterior', $pdf);
    }

    /** @test */
    public function test_el_vinculo_gana_a_la_regla_de_efectivo()
    {
        $dueno = $this->crear_dueno();
        $this->crear_regla($dueno, $this->crear_metodo('Efectivo'), 10);
        $descuento = $this->crear_descuento($dueno, 5);
        $articulo_id = $this->crear_articulo($dueno);
        $plantilla = $this->plantilla_vinculada($dueno, $descuento->id);

        $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);

        $this->assertStringContainsString('$2.374', $pdf);
        $this->assertStringNotContainsString('$2.249', $pdf);
    }

    /** @test */
    public function test_vinculo_con_lista_de_precios()
    {
        $dueno = $this->crear_dueno(true);
        $lista = $this->crear_lista($dueno);
        $descuento = $this->crear_descuento($dueno, 5);
        $articulo_id = $this->crear_articulo($dueno);
        DB::table('article_price_type')->insert(array(
            'article_id'    => $articulo_id,
            'price_type_id' => $lista->id,
            'final_price'   => 3000,
        ));
        $plantilla = $this->plantilla_vinculada($dueno, $descuento->id);
        request()->query->set('price_type_id', $lista->id);

        $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);

        $this->assertStringContainsString('$3.000', $pdf);
        $this->assertStringContainsString('$2.850', $pdf);
    }

    /** @test */
    public function test_descuento_borrado_despues_cae_sin_recuadro()
    {
        $dueno = $this->crear_dueno();
        $descuento = $this->crear_descuento($dueno, 5);
        $articulo_id = $this->crear_articulo($dueno);
        $plantilla = $this->plantilla_vinculada($dueno, $descuento->id);
        $descuento->delete();

        $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);

        $this->assertStringContainsString('$2.499', $pdf);
        $this->assertStringNotContainsString('PAGANDO EN EFECTIVO', $pdf);
    }

    /** @test */
    public function test_descuento_borrado_despues_cae_a_la_regla()
    {
        $dueno = $this->crear_dueno();
        $this->crear_regla($dueno, $this->crear_metodo('Efectivo'), 10);
        $descuento = $this->crear_descuento($dueno, 5);
        $articulo_id = $this->crear_articulo($dueno);
        $plantilla = $this->plantilla_vinculada($dueno, $descuento->id);
        $descuento->delete();

        $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);

        $this->assertStringContainsString('PAGANDO EN EFECTIVO', $pdf);
        $this->assertStringContainsString('$2.249', $pdf);
    }

    /** @test */
    public function test_vinculo_a_cliente_o_porcentaje_invalido_cae_al_fallback()
    {
        $cambios = array(
            array('client_id' => 7),
            array('percentage' => 0),
            array('percentage' => 100),
        );

        foreach ($cambios as $cambio) {
            $dueno = $this->crear_dueno();
            $descuento = $this->crear_descuento($dueno, 5);
            $articulo_id = $this->crear_articulo($dueno);
            $plantilla = $this->plantilla_vinculada($dueno, $descuento->id);
            Discount::where('id', $descuento->id)->update($cambio);

            /* Sin reglas por medio de pago: sin recuadro. */
            $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);
            $this->assertStringContainsString('$2.499', $pdf);
            $this->assertStringNotContainsString('PAGANDO EN EFECTIVO', $pdf);

            /* Con regla Efectivo 10 %: cae a la regla. */
            $this->crear_regla($dueno, $this->crear_metodo('Efectivo'), 10);
            $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);
            $this->assertStringContainsString('$2.249', $pdf);
        }
    }

    /** @test */
    public function test_id_basura_no_revienta()
    {
        $dueno = $this->crear_dueno();
        $articulo_id = $this->crear_articulo($dueno);
        $plantilla = $this->plantilla_vinculada($dueno, 999999999);

        $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);
        $this->assertStringContainsString('$2.499', $pdf);
        $this->assertStringNotContainsString('PAGANDO EN EFECTIVO', $pdf);

        $this->crear_regla($dueno, $this->crear_metodo('Efectivo'), 10);
        $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);
        $this->assertStringContainsString('$2.249', $pdf);
    }

    /** @test */
    public function test_formato_apagado_identico_con_vinculo()
    {
        $dueno = $this->crear_dueno();
        $descuento = $this->crear_descuento($dueno, 5);
        $articulo_id = $this->crear_articulo($dueno);
        $plantilla = $this->plantilla_vinculada($dueno, $descuento->id, array('mostrar_precio_efectivo' => 0));

        $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);

        $this->assertStringContainsString('Precio sin impuestos: $2.065,29', $pdf);
        $this->assertStringContainsString('Precio anterior: $2.399', $pdf);
        $this->assertStringNotContainsString('PAGANDO EN EFECTIVO', $pdf);
        $this->assertStringNotContainsString('$2.374', $pdf);
    }

    /** @test */
    public function test_sin_vinculo_ni_reglas_sin_recuadro()
    {
        $dueno = $this->crear_dueno();
        $articulo_id = $this->crear_articulo($dueno);
        $plantilla = $this->plantilla_vinculada($dueno, null);

        $pdf = $this->pdf_plano($plantilla, array($articulo_id), $dueno);

        $this->assertStringContainsString('$2.499', $pdf);
        $this->assertStringNotContainsString('PAGANDO EN EFECTIVO', $pdf);
    }

    /** @test */
    public function test_helper_template_cash_discount_percentage()
    {
        $dueno = $this->crear_dueno();
        $descuento = $this->crear_descuento($dueno, 5);
        $vinculada = $this->plantilla_vinculada($dueno, $descuento->id);
        $invalida = $this->plantilla_vinculada($dueno, 999999999);

        /* Vínculo válido: 5. */
        $this->assertEquals(5.0, ArticleOfferCashPriceHelper::template_cash_discount_percentage($vinculada, $dueno->id));
        /* Sin nada: null. */
        $this->assertNull(ArticleOfferCashPriceHelper::template_cash_discount_percentage($invalida, $dueno->id));
        /* Vínculo inválido con regla: el de la regla. */
        $this->crear_regla($dueno, $this->crear_metodo('Efectivo'), 10);
        $this->assertEquals(10.0, ArticleOfferCashPriceHelper::template_cash_discount_percentage($invalida, $dueno->id));
    }
}
