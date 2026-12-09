<?php

namespace Tests\Feature\Precios\MasivaPorLista;

use App\Notifications\GlobalNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * El «Precio manual» de la lista «Precio final» cuando la cuenta tiene OTRAS listas (misión
 * precios-masivos-listas, ronda 2, hallazgo MAYOR de la revisión 1A).
 *
 * Con la lista «Precio final» junto a otras, la SPA le arma a esa lista las tarjetas con las claves
 * globales (`set_price`, `increment_price`, `decrement_price`; decisión D4 del plan). Antes de este
 * arreglo, "Setear 500" sobre un artículo con margen escribía `price` = 500, el recálculo lo volvía
 * a null (el margen manda) y la conciliación del ticket 204 lo descartaba avisando que no se aplicó.
 * La ficha, en cambio, al fijar el precio manual de «Precio final» VACÍA el margen del artículo
 * (ArticlePriceTypeHelper::write_through_precio_final). La masiva ahora hace lo mismo, SÓLO en este
 * contexto (cuenta con listas por artículo Y con lista «Precio final»):
 *
 *  - `set_price` (> 0): `articles.price` = valor y `articles.percentage_gain` queda vacío; se cuenta,
 *    se audita y se revierte (la reversión restaura también el margen de antes).
 *  - `increment_price` / `decrement_price`: sólo sobre los artículos que ya tienen precio manual.
 *  - Fuera de ese contexto (cuenta sin listas, o con listas sin «Precio final») todo queda como hoy,
 *    incluida la conciliación y el aviso del ticket 204.
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 ni de PHP 8.1 (expresiones de
 * comparación nuevas, operador de acceso seguro, argumentos nombrados, tipos unión, etc.).
 *
 * @group precios-masivos-listas
 */
class Precio_final_con_otras_listas_Test extends MasivaPorListaTestCase
{
    use \Tests\Support\EjecutaMasivasAsincronas;
    use \Tests\Support\AfterCommitComoEnProduccion;

    /** @var \App\Models\PriceType La lista «Precio final» del dueño (cuando el test la crea). */
    protected $precio_final;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ejecutar_after_commit_como_en_produccion();

        Notification::fake();
    }

    /**
     * Cuenta con Minorista, Mayorista y «Precio final».
     *
     * @return void
     */
    protected function armar_cuenta_con_precio_final()
    {
        $this->armar_comercios();

        $this->precio_final = $this->crear_lista_precio_final_del_dueno();
    }

    /**
     * Artículo con costo 100 y margen propio de 30 % (calculado una vez con el motor, como queda en
     * producción: `price` en null y el pivote de «Precio final» espejando el resultado).
     *
     * @param  string $nombre
     * @return \App\Models\Article
     */
    protected function articulo_con_margen($nombre = 'zz Articulo con margen')
    {
        $articulo = $this->crear_articulo($this->dueno, ['name' => $nombre, 'cost' => 100, 'percentage_gain' => 30]);

        $this->recalcular_como_hoy([$articulo->id], $this->dueno->id);

        return $articulo;
    }

    /**
     * Artículo con costo 100, sin margen y con precio manual (el `price` del artículo).
     *
     * @param  float  $precio
     * @param  string $nombre
     * @return \App\Models\Article
     */
    protected function articulo_con_precio_manual($precio, $nombre = 'zz Articulo manual')
    {
        $articulo = $this->crear_articulo($this->dueno, ['name' => $nombre, 'cost' => 100, 'price' => $precio]);

        $this->recalcular_como_hoy([$articulo->id], $this->dueno->id);

        return $articulo;
    }

    /**
     * El artículo tal como está en la base.
     *
     * @param  int $article_id
     * @return object
     */
    protected function fila_del_articulo($article_id)
    {
        return DB::table('articles')->where('id', $article_id)->first();
    }

    /**
     * El último aviso global que recibió el dueño.
     *
     * @return \App\Notifications\GlobalNotification
     */
    protected function ultimo_aviso()
    {
        $avisos = Notification::sent($this->dueno, GlobalNotification::class)->values()->all();

        $this->assertNotEmpty($avisos, 'El dueño no recibió ningún aviso de la masiva.');

        return $avisos[count($avisos) - 1];
    }

    /**
     * Todos los párrafos de todas las secciones del aviso, juntos en un texto.
     *
     * @param  \App\Notifications\GlobalNotification $aviso
     * @return string
     */
    protected function texto_del_aviso($aviso)
    {
        $texto = '';

        foreach ($aviso->info_to_show as $seccion) {
            $texto .= $seccion['title'] . "\n" . implode("\n", $seccion['parrafos']) . "\n";
        }

        return $texto;
    }

    /**
     * (1) "Setear precio manual 500" de «Precio final» sobre un artículo con margen 30: el artículo
     * queda con price 500 y SIN margen (como la ficha), el pivote de «Precio final» espeja ese
     * precio, la masiva lo cuenta, el aviso lo dice en "Qué cambió" y no avisa que no se aplicó.
     *
     * @return void
     */
    public function test_setear_precio_manual_vacia_el_margen_como_la_ficha()
    {
        $this->armar_cuenta_con_precio_final();

        $articulo = $this->articulo_con_margen();

        $antes = $this->fila_del_articulo($articulo->id);

        $this->assertEqualsWithDelta(30, (float) $antes->percentage_gain, 0.005, 'Fixture: el artículo tiene margen 30.');
        $this->assertNull($antes->price, 'Fixture: calcula con margen, sin precio manual.');

        $etiqueta = 'Setear el Precio manual — lista ' . $this->precio_final->name;

        $masiva = $this->masiva([$articulo->id], [$this->item('set_price', 500, $etiqueta)]);

        $this->assertSame(1, (int) $masiva->affected_count, 'Cambió un artículo.');
        $this->assertSame(1, (int) $masiva->changes_count, 'Un cambio.');

        $despues = $this->fila_del_articulo($articulo->id);

        $this->assertNotNull($despues->price, 'El precio manual persiste.');
        $this->assertEqualsWithDelta(500, (float) $despues->price, 0.005, 'price = 500.');
        $this->assertTrue(is_null($despues->percentage_gain) || (float) $despues->percentage_gain == 0.0, 'La ficha vacía el margen al fijar el precio manual de «Precio final».');
        $this->assertEqualsWithDelta(500, (float) $despues->final_price, 0.005, 'El precio final es el manual.');

        $espejo = $this->pivote($articulo->id, $this->precio_final->id);

        $this->assertSame(1, $espejo['setear_precio_final'], 'El pivote de «Precio final» queda con precio fijado.');
        $this->assertEqualsWithDelta(500, $espejo['final_price'], 0.005, 'El pivote de «Precio final» espeja 500.');

        // El historial guarda el precio y el margen de antes (la reversión los necesita).
        $cambios = $this->cambios($masiva, $articulo->id);

        $this->assertArrayHasKey('price', $cambios);
        $this->assertEqualsWithDelta(500, (float) $cambios['price']['new'], 0.005);

        // El aviso lo cuenta y no dice que no se aplicó.
        $aviso = $this->ultimo_aviso();
        $texto = $this->texto_del_aviso($aviso);

        $this->assertStringContainsString($etiqueta . ' en 500: 1 artículo', $texto, 'El "Qué cambió" lo cuenta.');
        $this->assertStringNotContainsString('no se aplicó', $texto, 'No avisa que el precio manual se descartó.');
    }

    /**
     * (2) Revertir esa masiva devuelve el margen 30, el precio de antes (null en uno, 400 manual en
     * el otro) y el precio final que tenían.
     *
     * @return void
     */
    public function test_revertir_restaura_margen_y_precio()
    {
        $this->armar_cuenta_con_precio_final();

        $con_margen = $this->articulo_con_margen('zz Articulo con margen rev');
        $manual     = $this->articulo_con_precio_manual(400, 'zz Articulo manual rev');

        $final_con_margen = (float) $this->fila_del_articulo($con_margen->id)->final_price;

        $masiva = $this->masiva([$con_margen->id, $manual->id], [$this->item('set_price', 500, 'Setear el Precio manual')]);

        $this->assertSame(2, (int) $masiva->affected_count);

        $a = $this->fila_del_articulo($con_margen->id);
        $this->assertEqualsWithDelta(500, (float) $a->price, 0.005, 'Fixture: el cambio persistió.');

        $this->revertir($masiva);

        $a = $this->fila_del_articulo($con_margen->id);

        $this->assertNull($a->price, 'Vuelve a calcular con margen: sin precio manual.');
        $this->assertEqualsWithDelta(30, (float) $a->percentage_gain, 0.005, 'Vuelve el margen 30.');
        $this->assertEqualsWithDelta($final_con_margen, (float) $a->final_price, 0.005, 'Vuelve el precio final de antes.');

        $pivote = $this->pivote($con_margen->id, $this->precio_final->id);

        $this->assertSame(0, $pivote['setear_precio_final'], 'El espejo de «Precio final» ya no es manual.');
        $this->assertEqualsWithDelta($final_con_margen, $pivote['final_price'], 0.005, 'El espejo vuelve al precio de antes.');

        $m = $this->fila_del_articulo($manual->id);

        $this->assertEqualsWithDelta(400, (float) $m->price, 0.005, 'El de precio manual vuelve a 400.');
        $this->assertEqualsWithDelta(400, (float) $m->final_price, 0.005);
    }

    /**
     * (3) "Aumentar precio manual 10 %" en este contexto: sólo cambia el artículo que ya tiene precio
     * manual (400 -> 440). El que calcula con margen no se toca (ni se le vacía el margen).
     *
     * @return void
     */
    public function test_aumentar_solo_donde_hay_precio_manual()
    {
        $this->armar_cuenta_con_precio_final();

        $con_margen = $this->articulo_con_margen('zz Articulo con margen inc');
        $manual     = $this->articulo_con_precio_manual(400, 'zz Articulo manual inc');

        $final_con_margen = (float) $this->fila_del_articulo($con_margen->id)->final_price;

        $masiva = $this->masiva([$con_margen->id, $manual->id], [
            $this->item('increment_price', 10, 'Aumentar el Precio manual — lista ' . $this->precio_final->name, 0),
        ]);

        $this->assertSame(1, (int) $masiva->affected_count, 'Sólo cambia el de precio manual.');
        $this->assertSame(1, (int) $masiva->changes_count);

        $m = $this->fila_del_articulo($manual->id);

        $this->assertEqualsWithDelta(440, (float) $m->price, 0.005, '400 + 10 % = 440.');
        $this->assertEqualsWithDelta(440, (float) $m->final_price, 0.005);

        $a = $this->fila_del_articulo($con_margen->id);

        $this->assertNull($a->price, 'El de margen sigue sin precio manual.');
        $this->assertEqualsWithDelta(30, (float) $a->percentage_gain, 0.005, 'Su margen no se toca.');
        $this->assertEqualsWithDelta($final_con_margen, (float) $a->final_price, 0.005, 'Su precio final no cambia.');
    }

    /**
     * (4) Cuenta SIN listas: "Setear precio manual 500" sobre un artículo con margen 30 sigue como
     * hoy. El margen NO se vacía, el precio manual no persiste (el margen manda) y la masiva avisa que
     * no se aplicó (ticket 204).
     *
     * @return void
     */
    public function test_cuenta_sin_listas_sigue_como_hoy()
    {
        $this->dueno = $this->crear_dueno();

        $articulo = $this->articulo_con_margen('zz Articulo sin listas');

        $masiva = $this->masiva([$articulo->id], [$this->item('set_price', 500, 'Setear el Precio manual')]);

        $this->assertSame(0, (int) $masiva->affected_count, 'No cambió nada: el margen manda.');
        $this->assertSame(0, (int) $masiva->changes_count);

        $fila = $this->fila_del_articulo($articulo->id);

        $this->assertNull($fila->price, 'El precio manual no persiste.');
        $this->assertEqualsWithDelta(30, (float) $fila->percentage_gain, 0.005, 'El margen NO se vacía fuera del contexto de «Precio final».');

        $this->assertStringContainsString('no se aplicó', $this->texto_del_aviso($this->ultimo_aviso()), 'Sigue el aviso del ticket 204.');
    }

    /**
     * (4 bis) Cuenta CON listas pero SIN «Precio final»: igual que hoy. El margen del artículo no se
     * vacía y el precio manual descartado se avisa.
     *
     * @return void
     */
    public function test_listas_sin_precio_final_sigue_como_hoy()
    {
        $this->armar_comercios();

        $articulo = $this->articulo_con_margen('zz Articulo listas sin PF');

        $masiva = $this->masiva([$articulo->id], [$this->item('set_price', 500, 'Setear el Precio manual')]);

        $fila = $this->fila_del_articulo($articulo->id);

        $this->assertEqualsWithDelta(30, (float) $fila->percentage_gain, 0.005, 'El margen NO se vacía sin lista «Precio final».');
        $this->assertSame(0, (int) $masiva->changes_count, 'El precio manual no persistió.');

        $this->assertStringContainsString('no se aplicó', $this->texto_del_aviso($this->ultimo_aviso()), 'Sigue el aviso del ticket 204.');
    }
}
