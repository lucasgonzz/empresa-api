<?php

namespace Tests\Feature\VentaEnDolaresConfig;

use App\Http\Controllers\Helpers\VentaEnDolaresHelper;
use App\Models\Article;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Misión venta-en-dolares, ronda 2 (hallazgo H1 de los revisores A y C): el payload REAL de la SPA.
 *
 * `PriceTypeMonedas.vue` (cargar_monedas / toPayload) manda por defecto, cuando el artículo que tiene en
 * memoria no trae filas por moneda, la fila en PESOS con `cotizar_desde_otra_moneda = 1` y `percentage` y
 * `final_price` vacíos (''), más la fila en dólares que el usuario completó. En una cuenta híbrida los pesos
 * los manda el motor en pesos: ese tilde que nadie eligió NO puede pasar los pesos a cotizarse desde los
 * dólares (escribiría la pivot, que lee la tienda, salteando margen, redondeo y percepciones).
 *
 * Y la siembra tiene que tocar `articles.updated_at`: el store de la SPA y la caché offline (sync por
 * `updated_after`) sólo reciben las filas sembradas si el artículo se movió.
 *
 * @group venta-en-dolares-config
 */
class Payload_de_la_spa_Test extends VentaEnDolaresBase
{
    /**
     * Las filas por defecto de la SPA para la lista A: pesos «cotizar» vacío y dólares con margen 50.
     *
     * @return array
     */
    protected function filas_por_defecto_de_la_spa()
    {
        return [
            ['price_type_id' => $this->lista_a->id, 'moneda_id' => self::PESOS,   'percentage' => '', 'final_price' => '', 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 1],
            ['price_type_id' => $this->lista_a->id, 'moneda_id' => self::DOLARES, 'percentage' => 50, 'final_price' => '', 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0],
        ];
    }

    /**
     * Variantes de la cuenta de referencia: sin redondeo y con redondeo por centenas.
     *
     * @return array
     */
    public function variantes()
    {
        return [
            'simple'   => ['simple'],
            'redondeo' => ['redondeo'],
        ];
    }

    /**
     * (b) Artículo existente recién sembrado: el PUT con las filas por defecto de la SPA deja la pivot igual.
     *
     * @dataProvider variantes
     * @test
     *
     * @param  string  $variante
     */
    public function articulo_existente_sembrado_con_las_filas_por_defecto_de_la_spa($variante)
    {
        $this->armar_cuenta($variante);
        $this->prender_por_api();

        $antes = $this->foto_de_precios();

        $this->actingAs(User::find($this->dueno->id), 'web');

        $ficha = $this->ficha_del_articulo($this->articulo);
        $ficha['price_type_monedas'] = $this->filas_por_defecto_de_la_spa();

        $respuesta = $this->putJson('api/article/' . $this->articulo->id, $ficha);
        $this->assertEquals(200, $respuesta->getStatusCode(), substr($respuesta->getContent(), 0, 500));

        $this->assertMismaFoto($antes, $this->foto_de_precios(), 'Payload por defecto de la SPA (' . $variante . '):');
        $this->assertSame(0, (int) $this->exigir_fila($this->lista_a->id, self::PESOS)->cotizar_desde_otra_moneda, 'Los pesos no se cotizan desde los dólares si nadie lo eligió.');
    }

    /**
     * (a) Artículo nuevo creado con las filas por defecto de la SPA: su pivot es la de una cuenta sin dólares.
     *
     * @dataProvider variantes
     * @test
     *
     * @param  string  $variante
     */
    public function articulo_nuevo_con_las_filas_por_defecto_de_la_spa($variante)
    {
        $this->armar_cuenta($variante);
        $esperada = $this->foto_de_precios();
        $this->prender_por_api();

        $this->actingAs(User::find($this->dueno->id), 'web');

        $respuesta = $this->postJson('api/article', [
            'name'                           => 'zz Articulo nuevo spa ' . uniqid(),
            'cost'                           => 10000,
            'cost_in_dollars'                => 0,
            'percentage_gain'                => 30,
            'online'                         => 0,
            'precio_pausado'                 => 0,
            'aplicar_iva'                    => 1,
            'iva_id'                         => self::IVA_21,
            'apply_provider_percentage_gain' => 0,
            'status'                         => 'active',
            'in_offer'                       => 0,
            'default_in_vender'              => 0,
            'cost_incluye_iva'               => 0,
            'price_types'                    => [
                ['id' => $this->lista_a->id, 'pivot' => ['percentage' => 30, 'final_price' => null, 'setear_precio_final' => 0]],
                ['id' => $this->lista_b->id, 'pivot' => ['percentage' => 0, 'final_price' => 20000, 'setear_precio_final' => 1]],
            ],
            'price_type_monedas'             => $this->filas_por_defecto_de_la_spa(),
            'tags'                           => [],
        ]);

        $this->assertEquals(201, $respuesta->getStatusCode(), substr($respuesta->getContent(), 0, 500));

        $nuevo = Article::find((int) $respuesta->json('model.id'));

        $this->assertMismoPrecio($esperada['pivot'][$this->lista_a->id], (float) $this->pivote($nuevo, $this->lista_a)->final_price, 'La pivot de A del artículo nuevo sale del motor en pesos (' . $variante . ').');
        $this->assertMismoPrecio(18.15, (float) $this->fila_moneda($nuevo, $this->lista_a, self::DOLARES)->final_price, 'El margen propio en dólares sí se respeta.');
    }

    /**
     * La siembra mueve `articles.updated_at` de los artículos sembrados (al prender y por el helper del comando).
     *
     * @test
     */
    public function la_siembra_mueve_updated_at_del_articulo()
    {
        $this->armar_cuenta('simple');

        DB::table('articles')->where('id', $this->articulo->id)->update(['updated_at' => '2020-01-01 00:00:00']);

        $this->prender_por_api();

        $this->assertGreaterThan('2020-01-02 00:00:00', (string) DB::table('articles')->where('id', $this->articulo->id)->value('updated_at'), 'Prender tiene que mover updated_at del artículo sembrado.');

        // El comando usa el mismo helper: una lista nueva sin filas se siembra y mueve el artículo.
        DB::table('article_price_type_monedas')->where('article_id', $this->articulo->id)->delete();
        DB::table('articles')->where('id', $this->articulo->id)->update(['updated_at' => '2020-01-01 00:00:00']);

        VentaEnDolaresHelper::sembrar_filas_por_moneda(User::find($this->dueno->id));

        $this->assertGreaterThan('2020-01-02 00:00:00', (string) DB::table('articles')->where('id', $this->articulo->id)->value('updated_at'), 'La siembra por el helper también mueve updated_at.');
    }
}
