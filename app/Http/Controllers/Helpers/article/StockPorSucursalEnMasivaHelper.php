<?php

namespace App\Http\Controllers\Helpers\article;

use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Address;
use App\Models\Article;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * EL STOCK POR SUCURSAL Y POR VARIANTE EN UNA ACTUALIZACIÓN MASIVA (misión stock-masivo-sucursales).
 *
 * 🔴 EL CASO REAL (3DTisk): «poné en 0 los artículos con stock negativo» terminó «completada» sin
 * cambiar ninguno ni avisar, porque el motor de masivas salteaba todo artículo que reparte su stock.
 *
 * Una "fila" es cada lugar donde vive stock de un artículo: la columna `articles.stock` (sin
 * sucursales ni variantes), `address_article` (por sucursal), `address_article_variant` (variante en
 * una sucursal) o `article_variants.stock` (variante que no reparte). Todo cambio de una fila va por
 * un movimiento de stock, nunca escribiendo la columna. Lo usan el motor de masivas
 * (MasiveUpdateHelper) y la tarjeta del asistente (PropuestaActualizacionMasivaIaHelper).
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 */
class StockPorSucursalEnMasivaHelper
{
    /** `type` y `key` del ítem del update_form «negativos a cero». */
    const TIPO = 'stock_negativos_a_cero';

    /** Diferencia a partir de la cual una cantidad se considera distinta de 0. */
    const MARGEN = 0.0001;

    /** Cuántos artículos se leen por tanda. */
    const TANDA = 1000;

    /**
     * El ítem del formulario que arma el asistente.
     *
     * @return array
     */
    public static function item_del_formulario()
    {
        return ['type' => self::TIPO, 'key' => self::TIPO, 'value' => 0, 'label' => 'Stock negativo → 0 (por sucursal)'];
    }

    /**
     * ¿El ítem del update_form es el de «negativos a cero»?
     *
     * @param  array  $form
     * @return bool
     */
    public static function es_del_formulario(array $form)
    {
        return isset($form['type']) && $form['type'] === self::TIPO;
    }

    /**
     * Las filas de stock de UN artículo, leídas de la base.
     *
     * @param  Article  $article
     * @return array  Lista de ['address_id' => int|null, 'article_variant_id' => int|null, 'cantidad' => float].
     */
    public static function filas_de($article)
    {
        $datos = self::filas_de_muchos($article->user_id, [$article->id]);

        return isset($datos[$article->id]) ? $datos[$article->id]['filas'] : [];
    }

    /**
     * Las filas de stock de varios artículos (tres consultas por tanda).
     *
     * Sólo entran las sucursales vivas del dueño (nunca el domicilio de un comprador). `reparte` dice
     * si el stock del artículo no es la columna suelta: tiene variantes o filas de sucursal.
     *
     * @param  int  $owner_id
     * @param  array  $ids
     * @return array  [article_id => ['stock' => float|null, 'reparte' => bool, 'variantes' => bool, 'filas' => array]]
     */
    public static function filas_de_muchos($owner_id, array $ids)
    {
        /** Ids de las sucursales vivas del dueño, como claves para buscarlas rápido. */
        $sucursales = array_flip(Address::sucursales_de($owner_id)->pluck('id')->all());

        $datos = [];

        foreach (array_chunk($ids, self::TANDA) as $tanda) {

            foreach (DB::table('articles')->whereIn('id', $tanda)->get(['id', 'stock']) as $articulo) {
                $datos[(int) $articulo->id] = [
                    'stock'     => is_null($articulo->stock) ? null : (float) $articulo->stock,
                    'reparte'   => false,
                    'variantes' => false,
                    'filas'     => [],
                ];
            }

            /* Variantes: por sucursal si reparten; si no tienen ninguna fila, su columna `stock`. */
            $de_variantes = DB::table('article_variants as v')
                ->leftJoin('address_article_variant as av', 'av.article_variant_id', '=', 'v.id')
                ->leftJoin('addresses as a', 'a.id', '=', 'av.address_id')
                ->whereIn('v.article_id', $tanda)
                ->groupBy('v.article_id', 'v.id', 'v.stock', 'a.id')
                ->orderBy('v.id')
                ->orderBy('a.id')
                ->get(['v.article_id', 'v.id as variant_id', 'v.stock', 'a.id as address_id', DB::raw('SUM(av.amount) as cantidad')]);

            /* Variantes que tienen alguna fila de sucursal: su columna suelta no es una fila aparte. */
            $reparten = [];

            foreach ($de_variantes as $fila) {
                if (!is_null($fila->address_id)) {
                    $reparten[(int) $fila->variant_id] = true;
                }
            }

            foreach ($de_variantes as $fila) {

                $id = (int) $fila->article_id;

                if (!isset($datos[$id])) {
                    continue;
                }

                $datos[$id]['reparte'] = true;
                $datos[$id]['variantes'] = true;

                if (isset($reparten[(int) $fila->variant_id])) {

                    if (!is_null($fila->address_id) && isset($sucursales[$fila->address_id])) {
                        $datos[$id]['filas'][] = self::fila($fila->address_id, $fila->variant_id, $fila->cantidad);
                    }

                } else {
                    $datos[$id]['filas'][] = self::fila(null, $fila->variant_id, $fila->stock);
                }
            }

            /* Artículos sin variantes con filas de sucursal. */
            $de_sucursales = DB::table('address_article as aa')
                ->join('addresses as a', 'a.id', '=', 'aa.address_id')
                ->whereIn('aa.article_id', $tanda)
                ->groupBy('aa.article_id', 'a.id')
                ->orderBy('a.id')
                ->get(['aa.article_id', 'a.id as address_id', DB::raw('SUM(aa.amount) as cantidad')]);

            foreach ($de_sucursales as $fila) {

                $id = (int) $fila->article_id;

                // Con variantes, las filas del artículo son la suma de las de sus variantes.
                if (!isset($datos[$id]) || $datos[$id]['variantes']) {
                    continue;
                }

                $datos[$id]['reparte'] = true;

                if (isset($sucursales[$fila->address_id])) {
                    $datos[$id]['filas'][] = self::fila($fila->address_id, null, $fila->cantidad);
                }
            }

            // Los que no reparten: una sola fila, la columna del artículo.
            foreach ($tanda as $id) {
                if (isset($datos[$id]) && !$datos[$id]['reparte']) {
                    $datos[$id]['filas'][] = self::fila(null, null, $datos[$id]['stock']);
                }
            }
        }

        return $datos;
    }

    /**
     * ¿Hay filas en negativo y/o en positivo?
     *
     * @param  array  $filas
     * @return array [bool hay_negativas, bool hay_positivas]
     */
    public static function signos(array $filas)
    {
        $negativas = false;
        $positivas = false;

        foreach ($filas as $fila) {
            $negativas = $negativas || $fila['cantidad'] < -self::MARGEN;
            $positivas = $positivas || $fila['cantidad'] > self::MARGEN;
        }

        return [$negativas, $positivas];
    }

    /**
     * Los ids de los artículos del query que tienen alguna fila en negativo, aunque el total no lo sea.
     * El SQL descarta los que seguro no tienen; filas_de_muchos() decide, con la misma lectura de filas
     * que usa el motor al aplicar.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query  Artículos ya acotados (dueño y filtros).
     * @param  int  $owner_id
     * @return array<int, int>
     */
    public static function con_algun_negativo($query, $owner_id)
    {
        $candidatos = (clone $query)->where(function ($condicion) {

            $condicion->where('articles.stock', '<', 0)
                ->orWhereExists(function ($sub) {
                    $sub->select(DB::raw(1))->from('address_article')
                        ->whereColumn('address_article.article_id', 'articles.id')
                        ->where('address_article.amount', '<', 0);
                })
                ->orWhereExists(function ($sub) {
                    $sub->select(DB::raw(1))->from('article_variants')
                        ->leftJoin('address_article_variant', 'address_article_variant.article_variant_id', '=', 'article_variants.id')
                        ->whereColumn('article_variants.article_id', 'articles.id')
                        ->where(function ($signo) {
                            $signo->where('article_variants.stock', '<', 0)->orWhere('address_article_variant.amount', '<', 0);
                        });
                });
        })->pluck('articles.id')->all();

        $ids = [];

        foreach (self::filas_de_muchos($owner_id, $candidatos) as $id => $datos) {

            list($negativas) = self::signos($datos['filas']);

            if ($negativas) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * Antes de proponer un cambio de stock: cuántos artículos van a cambiar y cuántos no, y por qué.
     * Espeja las reglas de MasiveUpdateHelper::aplicar_stock_por_movimiento().
     *
     * @param  int  $owner_id
     * @param  array  $ids
     * @param  float|null  $valor  El stock que se fija; null si es subir o bajar un porcentaje.
     * @return array ['cambian' => int, 'repartidos' => int, 'mixtos' => int]
     */
    public static function clasificar($owner_id, array $ids, $valor)
    {
        $cuenta = ['cambian' => 0, 'repartidos' => 0, 'mixtos' => 0];

        // Con una sola sucursal el número de la masiva va a esa sucursal (D15).
        $una_sola = !is_null(Address::unica_sucursal_de($owner_id));

        foreach (self::filas_de_muchos($owner_id, $ids) as $datos) {

            if (!$datos['reparte'] || ($una_sola && !$datos['variantes'])) {
                $cuenta['cambian']++;
                continue;
            }

            list($negativas, $positivas) = self::signos($datos['filas']);

            if (is_null($valor) || abs((float) $valor) >= self::MARGEN) {
                $cuenta['repartidos']++;
            } elseif ($positivas) {
                $cuenta[$negativas ? 'mixtos' : 'repartidos']++;
            } elseif ($negativas) {
                $cuenta['cambian']++;
            }
        }

        return $cuenta;
    }

    /**
     * Lleva a 0, con un movimiento cada una, las filas en negativo. Las demás no se tocan.
     *
     * @param  Article  $model
     * @param  string  $observacion
     * @param  string  $form_key
     * @param  \App\Models\User|null  $owner        Dueño del comercio (la masiva corre en cola).
     * @param  int|null  $employee_id  Quien disparó la masiva.
     * @return array|null  El cambio, con la forma de apply_form_change() más `filas`; null si no hubo.
     */
    public static function poner_negativos_en_cero($model, $observacion, $form_key, $owner = null, $employee_id = null)
    {
        // Una selección resuelve por id: nunca se toca el artículo de otro dueño.
        if (!$model instanceof Article || (!is_null($owner) && (int) $model->user_id !== (int) $owner->id)) {
            return null;
        }

        $antes = DB::table('articles')->where('id', $model->id)->value('stock');

        $filas = [];

        foreach (self::filas_de($model) as $fila) {

            if ($fila['cantidad'] >= -self::MARGEN) {
                continue;
            }

            if (self::mover($model->id, $fila, -$fila['cantidad'], $observacion, $owner, $employee_id)) {
                $filas[] = [
                    'address_id'         => $fila['address_id'],
                    'article_variant_id' => $fila['article_variant_id'],
                    'antes'              => $fila['cantidad'],
                    'despues'            => 0.0,
                ];
            }
        }

        if (!count($filas)) {
            return null;
        }

        self::refrescar_stock($model);

        return [
            'prop_key'  => 'stock',
            'old_value' => is_null($antes) ? null : (float) $antes,
            'new_value' => $model->stock,
            'operation' => 'set',
            'form_key'  => $form_key,
            'filas'     => $filas,
        ];
    }

    /**
     * Reversión: cada fila vuelve a su `antes` con un movimiento por la diferencia contra lo que tiene
     * HOY (mismo criterio absoluto que la reversión del stock global).
     *
     * @param  Article  $model
     * @param  array  $filas  Las que guardó el historial de la masiva.
     * @param  \App\Models\User|null  $owner
     * @param  int|null  $employee_id
     * @return bool  Si movió algo.
     */
    public static function revertir_filas($model, array $filas, $owner = null, $employee_id = null)
    {
        $actuales = self::filas_de($model);
        $movio = false;

        foreach ($filas as $fila) {

            $encontrada = null;

            foreach ($actuales as $actual) {
                if ($actual['address_id'] === self::entero($fila['address_id']) && $actual['article_variant_id'] === self::entero($fila['article_variant_id'])) {
                    $encontrada = $actual;
                }
            }

            // La fila dejó de existir (sucursal borrada, el artículo pasó a repartir): no se inventa.
            if (is_null($encontrada)) {
                Log::info('Masiva de stock: la reversión del artículo ' . $model->id . ' no encuentra la fila, se saltea.', $fila);
                continue;
            }

            $delta = round((float) $fila['antes'] - $encontrada['cantidad'], 4);

            if (abs($delta) >= self::MARGEN) {
                $movio = self::mover($model->id, $encontrada, $delta, 'Actualizacion masiva del listado (revert)', $owner, $employee_id) || $movio;
            }
        }

        if ($movio) {
            self::refrescar_stock($model);
        }

        return $movio;
    }

    /**
     * Un movimiento "Ingreso manual" sobre una fila: `to` si entra, `from` si sale.
     *
     * @param  int  $article_id
     * @param  array  $fila
     * @param  float  $delta
     * @param  string  $observacion
     * @param  \App\Models\User|null  $owner
     * @param  int|null  $employee_id
     * @return bool  false si el motor de stock no lo hizo.
     */
    protected static function mover($article_id, array $fila, $delta, $observacion, $owner, $employee_id)
    {
        $datos = [
            'model_id'                     => $article_id,
            'amount'                       => $delta,
            'concepto_stock_movement_name' => 'Ingreso manual',
            'observations'                 => $observacion,
            'sin_unidades_individuales'    => true,
        ];

        if (!is_null($fila['article_variant_id'])) {
            $datos['article_variant_id'] = $fila['article_variant_id'];
        }

        if (!is_null($fila['address_id'])) {
            $datos[$delta < 0 ? 'from_address_id' : 'to_address_id'] = $fila['address_id'];
        }

        $ct = new StockMovementController();

        return !is_null($ct->crear($datos, false, $owner, $employee_id));
    }

    /**
     * Deja el stock del modelo en memoria al día (sigue en uso para precios y sincronización).
     *
     * @param  Article  $model
     * @return void
     */
    protected static function refrescar_stock($model)
    {
        $model->stock = DB::table('articles')->where('id', $model->id)->value('stock');
        $model->syncOriginalAttribute('stock');
    }

    /**
     * @param  int|null  $address_id
     * @param  int|null  $variant_id
     * @param  float|null  $cantidad
     * @return array  Una fila de stock.
     */
    protected static function fila($address_id, $variant_id, $cantidad)
    {
        return ['address_id' => self::entero($address_id), 'article_variant_id' => self::entero($variant_id), 'cantidad' => (float) $cantidad];
    }

    /**
     * @param  mixed  $id
     * @return int|null
     */
    protected static function entero($id)
    {
        return is_null($id) ? null : (int) $id;
    }
}
