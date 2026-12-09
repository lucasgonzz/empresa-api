<?php

namespace Tests\Feature\Precios\MasivaPorLista;

use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Models\MasiveUpdate;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Precios\RecalculoEnLote\RecalculoEnLoteTestCase;

/**
 * Base de los tests de la actualización masiva de artículos "por lista de precios" en
 * empresa-api (misión precios-masivos-listas, 1/12/2026).
 *
 * Lo que se prueba: cuando el negocio trabaja con listas de precios, la masiva puede cambiar,
 * lista por lista, el margen de ganancia y el precio manual del pivote `article_price_type`, con
 * claves nuevas en el `update_form` de `PUT api/update/article`:
 *
 *     {increment|decrement|set}_{percentage_gain|price}_lista_{id de la lista}
 *
 * y el aviso final de TODA masiva de artículos cuenta qué cambió y en cuáles artículos.
 *
 * Escenario (PLAN §1.4): un dueño "neutro" de RecalculoEnLoteTestCase (responsable inscripto, sin
 * redondeos, IVA al precio de venta, IVA 21 %) con `listas_de_precio = 1` y dos listas propias:
 * Minorista 30 % (posición 1) y Mayorista 20 % (posición 2); más OTRO comercio con su lista, para
 * probar que nada cruza de dueño.
 *
 *  - Artículo A: costo 100, calcula con el margen de cada lista.
 *      Minorista = 100 x 1,30 x 1,21 = 157,30   ·   Mayorista = 100 x 1,20 x 1,21 = 145,20
 *  - Artículo B: costo 100 con precio manual 200 en Mayorista (setear_precio_final = 1).
 *      Mayorista = 200 (sin redondear)   ·   margen derivado = 200 / 1,21 - 100 = 65,29
 *
 * Todo pasa por el endpoint real y con la cola de tandas real (trait EjecutaMasivasAsincronas de
 * cada test): el artículo cambiado queda en `pendientes_de_precio` y lo recalcula el motor de
 * siempre; este helper NO calcula precios.
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 ni de PHP 8.1 (expresiones de
 * comparación nuevas, operador de acceso seguro, argumentos nombrados, tipos unión, etc.).
 */
abstract class MasivaPorListaTestCase extends RecalculoEnLoteTestCase
{
    /** @var \App\Models\User Dueño de Minorista y Mayorista (queda logueado). */
    protected $dueno;

    /** @var \App\Models\User Otro comercio, con su propia lista. */
    protected $otro_dueno;

    /** @var \App\Models\PriceType Minorista 30 %, posición 1. */
    protected $minorista;

    /** @var \App\Models\PriceType Mayorista 20 %, posición 2. */
    protected $mayorista;

    /** @var \App\Models\PriceType Lista del otro comercio. */
    protected $lista_ajena;

    /**
     * Arma los dos comercios y deja logueado al dueño de Minorista y Mayorista.
     *
     * @param  array $flags_dueno       Columnas de users que se suman (o pisan) a `listas_de_precio = 1`.
     * @param  array $extensiones_dueno Slugs de extencion_empresas del dueño.
     * @return void
     */
    protected function armar_comercios(array $flags_dueno = [], array $extensiones_dueno = [])
    {
        // El otro comercio primero: crear_dueno() deja logueado al último que crea.
        $this->otro_dueno  = $this->crear_dueno(['listas_de_precio' => 1]);
        $this->lista_ajena = $this->crear_lista($this->otro_dueno, 'Ajena', 30, 1);

        $this->dueno = $this->crear_dueno(array_merge(['listas_de_precio' => 1], $flags_dueno), $extensiones_dueno);

        $this->minorista = $this->crear_lista($this->dueno, 'Minorista', 30, 1);
        $this->mayorista = $this->crear_lista($this->dueno, 'Mayorista', 20, 2);
    }

    /**
     * El artículo A del escenario: costo 100, sin precio manual. Se calcula una vez con el motor
     * de siempre, así que sus pivotes quedan atados: Minorista 30 / 157,30 y Mayorista 20 / 145,20.
     *
     * @param  string $nombre
     * @return \App\Models\Article
     */
    protected function articulo_a($nombre = 'zz Articulo A')
    {
        $articulo = $this->crear_articulo($this->dueno, ['name' => $nombre, 'cost' => 100]);

        $this->recalcular_como_hoy([$articulo->id], $this->dueno->id);

        return $articulo;
    }

    /**
     * El artículo B del escenario: costo 100 con precio manual 200 en Mayorista (la ficha lo guarda
     * como `setear_precio_final = 1` y `final_price = 200`). Después de calcularlo, el pivote de
     * Mayorista queda en setear 1 / 200 (margen derivado 65,29) y el de Minorista en 30 / 157,30.
     *
     * @param  string $nombre
     * @return \App\Models\Article
     */
    protected function articulo_b($nombre = 'zz Articulo B')
    {
        $articulo = $this->crear_articulo($this->dueno, ['name' => $nombre, 'cost' => 100]);

        DB::table('article_price_type')->insert([
            'article_id'          => $articulo->id,
            'price_type_id'       => $this->mayorista->id,
            'percentage'          => null,
            'final_price'         => 200,
            'setear_precio_final' => 1,
        ]);

        $this->recalcular_como_hoy([$articulo->id], $this->dueno->id);

        return $articulo;
    }

    /**
     * Crea la lista «Precio final» del dueño (la que espeja el precio del artículo) como tercera
     * lista y limpia el memo del proceso, para que el motor y el helper la vean.
     *
     * @return \App\Models\PriceType
     */
    protected function crear_lista_precio_final_del_dueno()
    {
        $lista = PriceTypeHelper::crear_lista_precio_final($this->dueno->id, 3);

        PriceTypeHelper::olvidar_precio_final($this->dueno->id);

        return $lista;
    }

    /**
     * Una fila del pivote article_price_type, tal como está en la base (cada valor numérico como
     * float, o null). Falla si el par no tiene exactamente UNA fila.
     *
     * @param  int $article_id
     * @param  int $price_type_id
     * @return array ['percentage', 'final_price', 'setear_precio_final']
     */
    protected function pivote($article_id, $price_type_id)
    {
        $filas = DB::table('article_price_type')
                    ->where('article_id', $article_id)
                    ->where('price_type_id', $price_type_id)
                    ->get();

        $this->assertCount(1, $filas, 'Tiene que haber exactamente una fila del artículo ' . $article_id . ' en la lista ' . $price_type_id);

        $fila = $filas->first();

        return [
            'percentage'          => is_null($fila->percentage) ? null : (float) $fila->percentage,
            'final_price'         => is_null($fila->final_price) ? null : (float) $fila->final_price,
            'setear_precio_final' => (int) $fila->setear_precio_final,
        ];
    }

    /**
     * Cuántas filas tiene el par artículo / lista (0 = la lista no está atada).
     *
     * @param  int $article_id
     * @param  int $price_type_id
     * @return int
     */
    protected function cantidad_de_filas($article_id, $price_type_id)
    {
        return DB::table('article_price_type')
                    ->where('article_id', $article_id)
                    ->where('price_type_id', $price_type_id)
                    ->count();
    }

    /**
     * Afirma que el pivote tiene estos tres valores (margen, precio final y si el precio es manual).
     *
     * @param  array      $pivote   Lo que devolvió pivote().
     * @param  float|null|false $margen  false = no se mira el margen (con precio manual el motor
     *                                   guarda uno derivado y el test no lo fija).
     * @param  float|null $precio
     * @param  int        $manual   setear_precio_final esperado (0 o 1).
     * @param  string     $mensaje
     * @return void
     */
    protected function afirmar_pivote(array $pivote, $margen, $precio, $manual, $mensaje = '')
    {
        $this->assertSame($manual, $pivote['setear_precio_final'], $mensaje . ' · setear_precio_final');

        if ($margen === false) {
            // No se mira el margen.
        } elseif (is_null($margen)) {
            $this->assertNull($pivote['percentage'], $mensaje . ' · percentage');
        } else {
            $this->assertNotNull($pivote['percentage'], $mensaje . ' · percentage no tendría que ser null');
            $this->assertEqualsWithDelta($margen, $pivote['percentage'], 0.005, $mensaje . ' · percentage');
        }

        if (is_null($precio)) {
            $this->assertNull($pivote['final_price'], $mensaje . ' · final_price');
        } else {
            $this->assertNotNull($pivote['final_price'], $mensaje . ' · final_price no tendría que ser null');
            $this->assertEqualsWithDelta($precio, $pivote['final_price'], 0.005, $mensaje . ' · final_price');
        }
    }

    /**
     * Una entrada del `update_form` de la masiva, como la arma la SPA (`build_flat_form`).
     *
     * @param  string      $key    Ej. 'increment_percentage_gain_lista_7'.
     * @param  float|int   $valor
     * @param  string|null $label  Texto de la tarjeta; el aviso final lo reutiliza.
     * @param  int|null    $round  1 = redondear el resultado a entero; null = no manda la clave
     *                             (las claves `set_` no llevan `round`).
     * @return array
     */
    protected function item($key, $valor, $label = null, $round = null)
    {
        $item = ['type' => 'number', 'key' => $key, 'value' => $valor];

        if (!is_null($label)) {
            $item['label'] = $label;
        }

        if (!is_null($round)) {
            $item['round'] = $round;
        }

        return $item;
    }

    /**
     * Texto de la tarjeta de una lista, el mismo que arma la SPA: "<Aumentar el> Margen de ganancia
     * — lista zz Mayorista".
     *
     * @param  string                $prefijo    'Aumentar el' | 'Disminuir el' | 'Setear el'
     * @param  string                $propiedad  'Margen de ganancia' | 'Precio manual'
     * @param  \App\Models\PriceType $lista
     * @return string
     */
    protected function etiqueta($prefijo, $propiedad, $lista)
    {
        return $prefijo . ' ' . $propiedad . ' — lista ' . $lista->name;
    }

    /**
     * Lanza la masiva por selección manual (PUT api/update/article) y devuelve la MasiveUpdate ya
     * procesada. Falla si no terminó `completed`: es lo que hoy pasa con las claves por lista, que
     * caen en la rama genérica y revientan con "Unknown column".
     *
     * @param  int[] $ids
     * @param  array $update_form
     * @return \App\Models\MasiveUpdate
     */
    protected function masiva(array $ids, array $update_form)
    {
        $respuesta = $this->putJson('api/update/article', [
            'from_filter' => 0,
            'models_id'   => $ids,
            'update_form' => $update_form,
        ])->assertStatus(200);

        $masiva = MasiveUpdate::find($respuesta->json('masive_update_id'));

        $this->assertNotNull($masiva, 'No quedó registrada la masiva.');
        $this->assertSame('completed', $masiva->status, 'La masiva no terminó (status ' . $masiva->status . '): ' . $masiva->error_message);

        return $masiva;
    }

    /**
     * Revierte una masiva por el endpoint real y devuelve la original releída.
     *
     * @param  \App\Models\MasiveUpdate $masiva
     * @return \App\Models\MasiveUpdate
     */
    protected function revertir($masiva)
    {
        $this->postJson('api/masive-update/' . $masiva->id . '/revert')->assertStatus(200);

        $masiva = $masiva->fresh();

        $this->assertSame('reverted', $masiva->status, 'La reversión no terminó.');

        return $masiva;
    }

    /**
     * El `changes_json` que la masiva guardó para un artículo.
     *
     * @param  \App\Models\MasiveUpdate $masiva
     * @param  int                      $article_id
     * @return array
     */
    protected function cambios($masiva, $article_id)
    {
        $json = DB::table('masive_update_article')
                    ->where('masive_update_id', $masiva->id)
                    ->where('article_id', $article_id)
                    ->value('changes_json');

        $this->assertNotNull($json, 'La masiva no dejó cambios registrados para el artículo ' . $article_id);

        return json_decode($json, true);
    }
}
