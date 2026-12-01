<?php

namespace Tests\Feature\Precios\MasivaPorLista;

use Illuminate\Support\Facades\DB;

/**
 * Dónde la masiva por lista NO aplica y qué no cambia (misión precios-masivos-listas, 1/12/2026;
 * PLAN CA8 y CA9). Siempre: la masiva termina `completed`, sin cambios, sin escribir y sin romper.
 *
 *  - Una lista de otro comercio o inexistente.
 *  - La lista «Precio final» (`es_precio_final = 1`): sus dos tarjetas usan las claves globales de
 *    siempre (decisión D4), así que la clave por lista de esa lista se rechaza.
 *  - Una cuenta con márgenes por categoría (`listas_de_precio = 0` + `lista_de_precios_por_categoria`):
 *    el margen de cada lista sale de la categoría y el motor pisa el pivote del artículo (D2).
 *  - Una cuenta con listas y ventas en dólares: los precios de cada lista van por moneda (D3).
 *  - CA9: con la lista «Precio final» junto a otras listas, el `increment_percentage_gain` global
 *    sigue funcionando y espeja en el pivote de «Precio final».
 *
 * Hoy las claves por lista caen en la rama genérica y la masiva falla con "Unknown column".
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 ni de PHP 8.1 (expresiones de
 * comparación nuevas, operador de acceso seguro, argumentos nombrados, tipos unión, etc.).
 *
 * @group precios-masivos-listas
 */
class Cuentas_donde_no_aplica_Test extends MasivaPorListaTestCase
{
    use \Tests\Support\EjecutaMasivasAsincronas;

    /**
     * Todas las filas del pivote de un artículo, ordenadas, para comparar antes y después.
     *
     * @param  int $article_id
     * @return array
     */
    protected function foto_del_pivote($article_id)
    {
        return DB::table('article_price_type')
                    ->where('article_id', $article_id)
                    ->orderBy('id')
                    ->get()
                    ->map(function ($fila) {
                        return (array) $fila;
                    })
                    ->all();
    }

    /**
     * Las cuatro claves por lista (margen y precio, aumentar y setear) de una lista.
     *
     * @param  \App\Models\PriceType|int $lista
     * @return array
     */
    protected function claves_de_la_lista($lista)
    {
        $id = is_object($lista) ? $lista->id : $lista;

        return [
            $this->item('increment_percentage_gain_lista_' . $id, 10, 'Aumentar el Margen de ganancia — lista x', 0),
            $this->item('set_percentage_gain_lista_' . $id, 25, 'Setear el Margen de ganancia — lista x'),
            $this->item('increment_price_lista_' . $id, 10, 'Aumentar el Precio manual — lista x', 0),
            $this->item('set_price_lista_' . $id, 180, 'Setear el Precio manual — lista x'),
        ];
    }

    /**
     * CA8 (a) y (b): una lista de OTRO comercio y una que no existe se ignoran. El pivote del
     * artículo queda idéntico y no se ata ninguna lista ajena.
     *
     * @return void
     */
    public function test_lista_ajena_e_inexistente()
    {
        $this->armar_comercios();

        $a = $this->articulo_a();

        $antes = $this->foto_del_pivote($a->id);

        $inexistente = (int) DB::table('price_types')->max('id') + 1000;

        $form = array_merge($this->claves_de_la_lista($this->lista_ajena), $this->claves_de_la_lista($inexistente));

        $masiva = $this->masiva([$a->id], $form);

        $this->assertSame(0, (int) $masiva->changes_count);
        $this->assertSame(0, (int) $masiva->affected_count);
        $this->assertSame($antes, $this->foto_del_pivote($a->id), 'El pivote no cambió.');
        $this->assertSame(0, $this->cantidad_de_filas($a->id, $this->lista_ajena->id), 'No se ata una lista ajena.');
        $this->assertSame(0, $this->cantidad_de_filas($a->id, $inexistente));
    }

    /**
     * CA8 (c): la lista «Precio final» no admite las claves por lista: su margen y su precio viven en
     * el ARTÍCULO (`percentage_gain` / `price`) y se cambian con las claves globales.
     *
     * @return void
     */
    public function test_lista_precio_final_rechazada()
    {
        $this->armar_comercios();

        $precio_final = $this->crear_lista_precio_final_del_dueno();

        $this->assertSame(1, (int) $precio_final->es_precio_final, 'Fixture: es la lista «Precio final».');

        $a = $this->articulo_a();

        $articulo_antes = (array) DB::table('articles')->where('id', $a->id)->first();
        $pivote_antes   = $this->foto_del_pivote($a->id);

        $masiva = $this->masiva([$a->id], $this->claves_de_la_lista($precio_final));

        $this->assertSame(0, (int) $masiva->changes_count);
        $this->assertSame($pivote_antes, $this->foto_del_pivote($a->id), 'El pivote no cambió.');

        $articulo_despues = (array) DB::table('articles')->where('id', $a->id)->first();

        $this->assertEquals($articulo_antes['percentage_gain'], $articulo_despues['percentage_gain'], 'El margen del artículo no se toca.');
        $this->assertEquals($articulo_antes['price'], $articulo_despues['price'], 'El precio manual del artículo no se toca.');
    }

    /**
     * CA8 (d): cuenta con márgenes por categoría (`listas_de_precio = 0` y la extensión
     * `lista_de_precios_por_categoria`): las claves por lista se ignoran sin escribir.
     *
     * @return void
     */
    public function test_cuenta_por_categoria()
    {
        $this->armar_comercios(['listas_de_precio' => 0], ['lista_de_precios_por_categoria']);

        $a = $this->articulo_a();

        $antes = $this->foto_del_pivote($a->id);

        $masiva = $this->masiva([$a->id], $this->claves_de_la_lista($this->mayorista));

        $this->assertSame(0, (int) $masiva->changes_count);
        $this->assertSame($antes, $this->foto_del_pivote($a->id), 'El pivote no cambió.');
    }

    /**
     * CA8 (e): cuenta con listas y ventas en dólares (`ventas_en_dolares`): el precio de cada lista va
     * por moneda y no por el pivote; las claves por lista se ignoran sin escribir.
     *
     * @return void
     */
    public function test_cuenta_en_dolares()
    {
        $this->armar_comercios([], ['ventas_en_dolares']);

        $a = $this->articulo_a();

        $antes = $this->foto_del_pivote($a->id);

        $masiva = $this->masiva([$a->id], $this->claves_de_la_lista($this->mayorista));

        $this->assertSame(0, (int) $masiva->changes_count);
        $this->assertSame($antes, $this->foto_del_pivote($a->id), 'El pivote no cambió.');
    }

    /**
     * CA9: con la lista «Precio final» junto a otras listas, el `increment_percentage_gain` global
     * sigue subiendo el margen del artículo (30 -> 33) y el motor espeja el precio resultante en el
     * pivote de «Precio final» (D4: cero código nuevo para esa lista).
     *
     * @return void
     */
    public function test_precio_final_con_otras_listas_usa_la_global()
    {
        $this->armar_comercios();

        $precio_final = $this->crear_lista_precio_final_del_dueno();

        $articulo = $this->crear_articulo($this->dueno, ['name' => 'zz Articulo PF', 'cost' => 100, 'percentage_gain' => 30]);

        $this->recalcular_como_hoy([$articulo->id], $this->dueno->id);

        $masiva = $this->masiva([$articulo->id], [
            $this->item('increment_percentage_gain', 10, 'Aumentar el Margen de ganancia', 0),
        ]);

        $this->assertSame(1, (int) $masiva->changes_count);

        $fila = DB::table('articles')->where('id', $articulo->id)->first();

        $this->assertEqualsWithDelta(33, (float) $fila->percentage_gain, 0.005, 'El margen del artículo sube 10 % (30 -> 33).');

        $espejo = $this->pivote($articulo->id, $precio_final->id);

        $this->assertNotNull($fila->final_price, 'El artículo tiene precio final.');
        $this->assertEqualsWithDelta((float) $fila->final_price, $espejo['final_price'], 0.005, 'El pivote de «Precio final» espeja el precio del artículo.');
        $this->assertEqualsWithDelta(33, $espejo['percentage'], 0.005, 'El pivote de «Precio final» espeja el margen del artículo.');
    }
}
