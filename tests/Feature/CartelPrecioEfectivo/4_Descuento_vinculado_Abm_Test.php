<?php

namespace Tests\Feature\CartelPrecioEfectivo;

use App\Http\Controllers\Helpers\ArticleOfferCashPriceHelper;
use App\Models\ArticlePdf;

/**
 * CA1, CA2 y CA9 — ABM `api/article-pdf` con el descuento vinculado `discount_id`
 * (misión soporte-t173-m52, ticket 173 de La Martina).
 *
 * @group cartel_precio_efectivo
 */
class Descuento_vinculado_Abm_Test extends CartelPrecioEfectivoTestCase
{
    /** @test */
    public function test_crear_con_descuento_general_lo_guarda()
    {
        $dueno = $this->crear_dueno();
        $descuento = $this->crear_descuento($dueno, 5);
        $this->actingAs($dueno, 'web');

        $respuesta = $this->postJson('api/article-pdf', array(
            'nombre'      => 'zz Vinculada',
            'discount_id' => $descuento->id,
        ));

        $respuesta->assertStatus(201);
        $this->assertEquals($descuento->id, $respuesta->json('model.discount_id'));
        $this->assertEquals($descuento->id, ArticlePdf::find($respuesta->json('model.id'))->discount_id);
    }

    /** @test */
    public function test_update_null_y_cero_desvinculan()
    {
        $dueno = $this->crear_dueno();
        $descuento = $this->crear_descuento($dueno, 5);
        $plantilla = $this->crear_plantilla($dueno, array('discount_id' => $descuento->id));
        $this->actingAs($dueno, 'web');

        $this->putJson('api/article-pdf/'.$plantilla->id, array('nombre' => 'zz Cartel', 'discount_id' => null))
            ->assertStatus(200);
        $this->assertNull(ArticlePdf::find($plantilla->id)->discount_id);

        ArticlePdf::where('id', $plantilla->id)->update(array('discount_id' => $descuento->id));
        $this->putJson('api/article-pdf/'.$plantilla->id, array('nombre' => 'zz Cartel', 'discount_id' => 0))
            ->assertStatus(200);
        $this->assertNull(ArticlePdf::find($plantilla->id)->discount_id);
    }

    /** @test */
    public function test_update_sin_el_campo_no_lo_toca()
    {
        $dueno = $this->crear_dueno();
        $descuento = $this->crear_descuento($dueno, 5);
        $plantilla = $this->crear_plantilla($dueno, array('discount_id' => $descuento->id));
        $this->actingAs($dueno, 'web');

        /* Un SPA viejo en caché no manda el campo: no puede borrar el vínculo. */
        $this->putJson('api/article-pdf/'.$plantilla->id, array('nombre' => 'zz Renombrada'))
            ->assertStatus(200);

        $this->assertEquals($descuento->id, ArticlePdf::find($plantilla->id)->discount_id);
    }

    /** @test */
    public function test_crear_sin_el_campo_queda_null()
    {
        $dueno = $this->crear_dueno();
        $this->actingAs($dueno, 'web');

        $respuesta = $this->postJson('api/article-pdf', array('nombre' => 'zz Sin vínculo'));

        $respuesta->assertStatus(201);
        $this->assertNull(ArticlePdf::find($respuesta->json('model.id'))->discount_id);
    }

    /** @test */
    public function test_descuento_inexistente_da_422_con_mensaje()
    {
        $dueno = $this->crear_dueno();
        $plantilla = $this->crear_plantilla($dueno);
        $this->actingAs($dueno, 'web');
        $antes = ArticlePdf::where('user_id', $dueno->id)->count();

        $respuesta = $this->postJson('api/article-pdf', array('nombre' => 'zz Nueva', 'discount_id' => 999999999));
        $respuesta->assertStatus(422);
        $this->assertStringContainsString('no existe o fue borrado', $respuesta->json('errors.discount_id.0'));
        $this->assertEquals($antes, ArticlePdf::where('user_id', $dueno->id)->count());

        $respuesta = $this->putJson('api/article-pdf/'.$plantilla->id, array('nombre' => 'zz Cambiada', 'discount_id' => 999999999));
        $respuesta->assertStatus(422);
        $this->assertStringContainsString('no existe o fue borrado', $respuesta->json('errors.discount_id.0'));
        $this->assertEquals('zz Cartel', ArticlePdf::find($plantilla->id)->nombre);
        $this->assertNull(ArticlePdf::find($plantilla->id)->discount_id);
    }

    /** @test */
    public function test_descuento_ajeno_da_422()
    {
        $dueno = $this->crear_dueno();
        $otro = $this->crear_dueno();
        $ajeno = $this->crear_descuento($otro, 5);
        $this->actingAs($dueno, 'web');
        $antes = ArticlePdf::where('user_id', $dueno->id)->count();

        $respuesta = $this->postJson('api/article-pdf', array('nombre' => 'zz Nueva', 'discount_id' => $ajeno->id));

        $respuesta->assertStatus(422);
        $this->assertStringContainsString('no existe o fue borrado', $respuesta->json('errors.discount_id.0'));
        $this->assertEquals($antes, ArticlePdf::where('user_id', $dueno->id)->count());
    }

    /** @test */
    public function test_descuento_borrado_da_422()
    {
        $dueno = $this->crear_dueno();
        $descuento = $this->crear_descuento($dueno, 5);
        $descuento->delete();
        $plantilla = $this->crear_plantilla($dueno);
        $this->actingAs($dueno, 'web');

        $respuesta = $this->putJson('api/article-pdf/'.$plantilla->id, array('nombre' => 'zz Cartel', 'discount_id' => $descuento->id));

        $respuesta->assertStatus(422);
        $this->assertStringContainsString('no existe o fue borrado', $respuesta->json('errors.discount_id.0'));
        $this->assertNull(ArticlePdf::find($plantilla->id)->discount_id);
    }

    /** @test */
    public function test_descuento_de_cliente_da_422()
    {
        $dueno = $this->crear_dueno();
        $descuento = $this->crear_descuento($dueno, 5, array('client_id' => 7));
        $this->actingAs($dueno, 'web');
        $antes = ArticlePdf::where('user_id', $dueno->id)->count();

        $respuesta = $this->postJson('api/article-pdf', array('nombre' => 'zz Nueva', 'discount_id' => $descuento->id));

        $respuesta->assertStatus(422);
        $this->assertStringContainsString('es de un cliente', $respuesta->json('errors.discount_id.0'));
        $this->assertEquals($antes, ArticlePdf::where('user_id', $dueno->id)->count());
    }

    /** @test */
    public function test_porcentaje_0_100_y_negativo_dan_422()
    {
        $dueno = $this->crear_dueno();
        $this->actingAs($dueno, 'web');

        foreach (array(0, 100, -5) as $porcentaje) {
            $descuento = $this->crear_descuento($dueno, $porcentaje);

            $respuesta = $this->postJson('api/article-pdf', array('nombre' => 'zz Nueva', 'discount_id' => $descuento->id));

            $respuesta->assertStatus(422);
            $this->assertStringContainsString('mayor que 0 y menor que 100', $respuesta->json('errors.discount_id.0'));
        }
        $this->assertEquals(0, ArticlePdf::where('user_id', $dueno->id)->count());
    }

    /** @test */
    public function test_helper_linked_discount_problem()
    {
        $dueno = $this->crear_dueno();
        $valido = $this->crear_descuento($dueno, 5);
        $de_cliente = $this->crear_descuento($dueno, 5, array('client_id' => 7));
        $en_cero = $this->crear_descuento($dueno, 0);

        $this->assertNull(ArticleOfferCashPriceHelper::linked_discount_problem(null, $dueno->id));
        $this->assertNull(ArticleOfferCashPriceHelper::linked_discount_problem(0, $dueno->id));
        $this->assertNull(ArticleOfferCashPriceHelper::linked_discount_problem('', $dueno->id));
        $this->assertNull(ArticleOfferCashPriceHelper::linked_discount_problem($valido->id, $dueno->id));
        $this->assertStringContainsString('no existe o fue borrado', ArticleOfferCashPriceHelper::linked_discount_problem(999999999, $dueno->id));
        $this->assertStringContainsString('es de un cliente', ArticleOfferCashPriceHelper::linked_discount_problem($de_cliente->id, $dueno->id));
        $this->assertStringContainsString('mayor que 0 y menor que 100', ArticleOfferCashPriceHelper::linked_discount_problem($en_cero->id, $dueno->id));
    }
}
