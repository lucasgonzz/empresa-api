<?php

namespace Tests\Feature\Pdf;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * El diseñador de remitos se abre también para los diseños de "Lista de artículos" en un modo
 * "solo tabla" (misión pdf-articulos-listas-cc, CA12 del PLAN): el catálogo del diseñador
 * `GET api/pdf-column-profiles/page-layout-catalog?model_name=article&solo_tabla=1` devuelve la
 * forma de siempre más `es_catalogo: true`, sin cajas ni campos. Sin `solo_tabla`, un artículo sigue
 * dando 422 (lo fija el test 22) y el catálogo de venta no cambia.
 *
 * @group pdf-articulos-listas-cc
 */
class Catalogo_de_articulos_en_el_disenador_Test extends TestCase
{
    use DatabaseTransactions;

    /** Ruta del catálogo del diseñador. */
    const URL = 'api/pdf-column-profiles/page-layout-catalog';

    /**
     * Las columnas que sugiere el diseñador para un diseño nuevo de catálogo.
     */
    const SUGERIDAS = ['article_first_image', 'article_name', 'article_final_price'];

    /**
     * Dueño autenticado (el del fixture de la base de testing).
     *
     * @return \App\Models\User
     */
    protected function autenticar()
    {
        $owner = User::find(500);

        if (is_null($owner)) {
            $this->fail('La base de testing no tiene el usuario 500 (falta el fixture): sin él estos tests no prueban nada.');
        }

        $this->actingAs($owner, 'web');

        return $owner;
    }

    /**
     * GET al catálogo del diseñador.
     *
     * @param array $query
     * @return \Illuminate\Testing\TestResponse
     */
    protected function catalogo(array $query)
    {
        return $this->getJson(self::URL.'?'.http_build_query($query));
    }

    /**
     * @test
     */
    public function el_catalogo_de_articulos_solo_tabla_trae_la_forma_del_disenador()
    {
        $this->autenticar();

        $response = $this->catalogo(['model_name' => 'article', 'solo_tabla' => 1]);

        $response->assertStatus(200);

        $this->assertTrue($response->json('es_catalogo'), 'Tiene que avisar que es el modo catálogo.');
        $this->assertSame('article', $response->json('model_name'));
        $this->assertFalse($response->json('es_fiscal'));
        $this->assertFalse($response->json('es_ticket'));
        $this->assertSame([], $response->json('categorias'));
        $this->assertSame([], $response->json('campos'));
        $this->assertSame([], $response->json('fijos'));
        $this->assertSame([], $response->json('formatos_de_hoja'));
        $this->assertNull($response->json('diseno_derivado'));
        $this->assertNull($response->json('comprobante_de_prueba'));
        $this->assertSame(self::SUGERIDAS, $response->json('columnas_sugeridas'));
        $this->assertNotEmpty($response->json('limites.estilos_de_caja'), 'Los límites del diseñador siguen viajando.');
        $this->assertNotNull($response->json('grilla_de_tabla'), 'El diseñador mide la tabla con la grilla de siempre.');
    }

    /**
     * Sin `solo_tabla` un diseño de artículo no se arma con cajas: 422 igual que hoy.
     *
     * @test
     */
    public function sin_solo_tabla_articulo_sigue_dando_422()
    {
        $this->autenticar();

        $response = $this->catalogo(['model_name' => 'article']);

        $response->assertStatus(422);
        $this->assertSame('Ese tipo de diseño no se arma con cajas.', $response->json('message'));

        /** `solo_tabla=0` es "no". */
        $this->catalogo(['model_name' => 'article', 'solo_tabla' => 0])->assertStatus(422);
    }

    /**
     * `solo_tabla` no existe para otros modelos: el catálogo de venta es el de siempre.
     *
     * @test
     */
    public function solo_tabla_no_cambia_el_catalogo_de_venta()
    {
        $this->autenticar();

        $de_siempre = $this->catalogo(['model_name' => 'sale']);
        $con_el_parametro = $this->catalogo(['model_name' => 'sale', 'solo_tabla' => 1]);

        $de_siempre->assertStatus(200);
        $con_el_parametro->assertStatus(200);

        $this->assertNotTrue($con_el_parametro->json('es_catalogo'), 'Un diseño de venta no es el modo catálogo.');
        $this->assertSame($de_siempre->json('campos'), $con_el_parametro->json('campos'));
        $this->assertSame($de_siempre->json('categorias'), $con_el_parametro->json('categorias'));
        $this->assertSame($de_siempre->json('fijos'), $con_el_parametro->json('fijos'));
        $this->assertSame($de_siempre->json('columnas_sugeridas'), $con_el_parametro->json('columnas_sugeridas'));
    }
}
