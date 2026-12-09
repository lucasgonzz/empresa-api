<?php

namespace Tests\Feature\Precios\MasivaPorLista;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Masiva MEZCLADA en el contexto «Precio final» con otras listas (misión precios-masivos-listas,
 * ronda 3, hallazgo H1 de la revisión 2A).
 *
 * Para la lista «Precio final» la SPA manda primero la tarjeta del margen (`set_percentage_gain`) y
 * después la del precio (`set_price`), y la ayuda promete: "si cargás también el precio manual de
 * esta lista, gana el precio manual". Lo que se fija acá, en los DOS órdenes de envío:
 *
 *  - Aplicar: el artículo queda con el precio manual y SIN margen, y el pivote de «Precio final»
 *    espeja ese precio (el precio manual gana).
 *  - Revertir: vuelve el margen que el artículo tenía ANTES de la masiva (no el intermedio que puso
 *    la tarjeta del margen), el precio de antes y el precio final de antes, con el espejo restaurado.
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 ni de PHP 8.1 (expresiones de
 * comparación nuevas, operador de acceso seguro, argumentos nombrados, tipos unión, etc.).
 *
 * @group precios-masivos-listas
 */
class Precio_final_masiva_mezclada_Test extends MasivaPorListaTestCase
{
    use \Tests\Support\EjecutaMasivasAsincronas;
    use \Tests\Support\AfterCommitComoEnProduccion;

    /** @var \App\Models\PriceType La lista «Precio final» del dueño. */
    protected $precio_final;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ejecutar_after_commit_como_en_produccion();

        Notification::fake();

        $this->armar_comercios();

        $this->precio_final = $this->crear_lista_precio_final_del_dueno();
    }

    /**
     * Artículo con costo 100 y margen propio de 25 %, calculado con el motor de siempre.
     *
     * @return \App\Models\Article
     */
    protected function articulo_con_margen_25()
    {
        $articulo = $this->crear_articulo($this->dueno, ['name' => 'zz Articulo margen 25', 'cost' => 100, 'percentage_gain' => 25]);

        $this->recalcular_como_hoy([$articulo->id], $this->dueno->id);

        return $articulo;
    }

    /**
     * Artículo con costo 100, sin margen y con precio manual 400.
     *
     * @return \App\Models\Article
     */
    protected function articulo_con_precio_manual_400()
    {
        $articulo = $this->crear_articulo($this->dueno, ['name' => 'zz Articulo manual 400', 'cost' => 100, 'price' => 400]);

        $this->recalcular_como_hoy([$articulo->id], $this->dueno->id);

        return $articulo;
    }

    /**
     * @param  int $article_id
     * @return object
     */
    protected function fila_del_articulo($article_id)
    {
        return DB::table('articles')->where('id', $article_id)->first();
    }

    /**
     * Las dos tarjetas de «Precio final» (margen y precio), en el orden pedido.
     *
     * @param  bool $margen_primero true = como las manda la SPA (margen y después precio).
     * @return array
     */
    protected function tarjetas($margen_primero)
    {
        $margen = $this->item('set_percentage_gain', 30, 'Setear el Margen de ganancia — lista ' . $this->precio_final->name);
        $precio = $this->item('set_price', 100, 'Setear el Precio manual — lista ' . $this->precio_final->name);

        return $margen_primero ? [$margen, $precio] : [$precio, $margen];
    }

    /**
     * Corre la masiva mezclada en el orden pedido y comprueba aplicar y revertir sobre un artículo
     * con margen 25 y otro con precio manual 400.
     *
     * @param  bool $margen_primero
     * @return void
     */
    protected function comprobar_aplicar_y_revertir($margen_primero)
    {
        $con_margen = $this->articulo_con_margen_25();
        $manual     = $this->articulo_con_precio_manual_400();

        $antes_margen = $this->fila_del_articulo($con_margen->id);
        $antes_manual = $this->fila_del_articulo($manual->id);

        $this->assertNull($antes_margen->price, 'Fixture: el de margen calcula con margen.');
        $this->assertEqualsWithDelta(25, (float) $antes_margen->percentage_gain, 0.005, 'Fixture: margen 25.');
        $this->assertEqualsWithDelta(400, (float) $antes_manual->price, 0.005, 'Fixture: precio manual 400.');

        $espejo_antes_margen = $this->pivote($con_margen->id, $this->precio_final->id);
        $espejo_antes_manual = $this->pivote($manual->id, $this->precio_final->id);

        $masiva = $this->masiva([$con_margen->id, $manual->id], $this->tarjetas($margen_primero));

        $this->assertSame('completed', $masiva->status);

        // Aplicar: gana el precio manual, sin margen, y el espejo de «Precio final» lo copia.
        foreach ([$con_margen, $manual] as $articulo) {
            $fila = $this->fila_del_articulo($articulo->id);

            $this->assertNotNull($fila->price, 'El precio manual persiste (' . $articulo->name . ').');
            $this->assertEqualsWithDelta(100, (float) $fila->price, 0.005, 'price = 100 (' . $articulo->name . ').');
            $this->assertTrue(is_null($fila->percentage_gain) || (float) $fila->percentage_gain == 0.0, 'Gana el precio manual: el margen queda vacío (' . $articulo->name . ').');
            $this->assertEqualsWithDelta(100, (float) $fila->final_price, 0.005, 'El precio final es el manual (' . $articulo->name . ').');

            $this->afirmar_pivote($this->pivote($articulo->id, $this->precio_final->id), false, 100, 1, 'Espejo de «Precio final» tras aplicar (' . $articulo->name . ')');
        }

        // Revertir: vuelve el estado de ANTES de la masiva, no el intermedio de la tarjeta del margen.
        $this->revertir($masiva);

        $a = $this->fila_del_articulo($con_margen->id);

        $this->assertNull($a->price, 'Vuelve a calcular con margen: sin precio manual.');
        $this->assertNotNull($a->percentage_gain, 'Vuelve el margen.');
        $this->assertEqualsWithDelta(25, (float) $a->percentage_gain, 0.005, 'El margen vuelve a 25 (no 30, no vacío).');
        $this->assertEqualsWithDelta((float) $antes_margen->final_price, (float) $a->final_price, 0.005, 'Vuelve el precio final de antes.');

        $e = $this->pivote($con_margen->id, $this->precio_final->id);

        $this->afirmar_pivote($e, false, $espejo_antes_margen['final_price'], 0, 'Espejo de «Precio final» tras revertir (margen)');

        $m = $this->fila_del_articulo($manual->id);

        $this->assertEqualsWithDelta(400, (float) $m->price, 0.005, 'El de precio manual vuelve a 400.');
        $this->assertTrue(is_null($m->percentage_gain) || (float) $m->percentage_gain == 0.0, 'El de precio manual sigue sin margen.');
        $this->assertEqualsWithDelta((float) $antes_manual->final_price, (float) $m->final_price, 0.005, 'Vuelve su precio final.');

        $this->afirmar_pivote($this->pivote($manual->id, $this->precio_final->id), false, $espejo_antes_manual['final_price'], $espejo_antes_manual['setear_precio_final'], 'Espejo de «Precio final» tras revertir (manual)');
    }

    /**
     * (1) Como las manda la SPA: primero el margen, después el precio.
     *
     * @return void
     */
    public function test_margen_y_despues_precio_gana_el_precio_y_revierte_al_margen_de_antes()
    {
        $this->comprobar_aplicar_y_revertir(true);
    }

    /**
     * (2) Orden inverso (API directa): primero el precio, después el margen. Tiene que dar lo mismo.
     *
     * @return void
     */
    public function test_precio_y_despues_margen_da_lo_mismo()
    {
        $this->comprobar_aplicar_y_revertir(false);
    }
}
