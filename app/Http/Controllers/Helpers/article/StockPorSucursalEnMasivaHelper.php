<?php

namespace App\Http\Controllers\Helpers\article;

use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Address;
use App\Models\Article;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * El stock por sucursal y por variante en una actualización masiva (misión stock-masivo-sucursales).
 *
 * 🔴 Caso real (3DTisk): «poné en 0 los negativos» terminó «completada» sin cambiar nada ni avisar,
 * porque el motor salteaba todo artículo que reparte su stock.
 *
 * Una "fila" es cada lugar donde vive stock: `articles.stock` (sin sucursales ni variantes),
 * `address_article`, `address_article_variant` o `article_variants.stock` (variante que no reparte).
 * Todo cambio va por un movimiento de stock, nunca escribiendo la columna. Lo usan el motor de masivas
 * y la tarjeta del asistente.
 *
 * 🔴 Permisos: nadie mueve por acá el stock que no puede editar en la pantalla
 * (PermisoStockPorSucursalHelper, ver puede_tocar()). Lo que queda afuera se avisa. PHP 7.4.
 */
class StockPorSucursalEnMasivaHelper
{
    /** `type` y `key` del ítem del update_form «negativos a cero». */
    const TIPO = 'stock_negativos_a_cero';

    /** Diferencia a partir de la cual una cantidad se considera distinta de 0. */
    const MARGEN = 0.0001;

    /** El ítem del update_form que arma el asistente. */
    public static function item_del_formulario()
    {
        return ['type' => self::TIPO, 'key' => self::TIPO, 'value' => 0, 'label' => 'Stock negativo → 0 (por sucursal)'];
    }

    /** ¿El ítem del update_form es el de «negativos a cero»? */
    public static function es_del_formulario(array $form)
    {
        return isset($form['type']) && $form['type'] === self::TIPO;
    }

    /**
     * ¿La persona puede editar esta fila? Con sucursal, la regla de la pantalla. El stock sin sucursal no
     * es "su sucursal": pide `article.edit_stock` sin el permiso acotado.
     *
     * @param  \App\Models\User|null  $persona
     * @param  array  $fila
     * @return bool
     */
    public static function puede_tocar($persona, array $fila)
    {
        if (!is_null($persona) && !is_null($fila['address_id'])) {
            return PermisoStockPorSucursalHelper::puede_editar($persona, $fila['address_id']);
        }

        return !is_null($persona) && (PermisoStockPorSucursalHelper::es_admin($persona)
            || (PermisoStockPorSucursalHelper::tiene_permiso($persona, PermisoStockPorSucursalHelper::PERMISO)
                && !PermisoStockPorSucursalHelper::tiene_permiso($persona, PermisoStockPorSucursalHelper::PERMISO_SOLO_SU_SUCURSAL)));
    }

    /**
     * Quien lanzó la masiva (sin employee_id, el dueño), leído una vez por corrida.
     *
     * @param  int  $owner_id
     * @param  int|null  $employee_id
     * @param  \ArrayObject|null  $memoria
     * @return \App\Models\User|null
     */
    protected static function persona_de($owner_id, $employee_id, $memoria)
    {
        $id = empty($employee_id) ? $owner_id : $employee_id;
        $clave = 'persona_de_stock_' . $id;

        if (!is_null($memoria) && isset($memoria[$clave])) {
            return $memoria[$clave];
        }

        $persona = User::find($id);

        if (!is_null($memoria)) {
            $memoria[$clave] = $persona;
        }

        return $persona;
    }

    /**
     * Anota en la memoria de la corrida por qué un artículo quedó (en parte) sin cambiar.
     *
     * @param  \ArrayObject|null  $memoria
     * @param  string  $motivo  Clave del aviso.
     * @return void
     */
    public static function anotar_salteado($memoria, $motivo)
    {
        if (is_null($memoria)) {
            return;
        }

        $motivos = isset($memoria['stock_salteado']) ? $memoria['stock_salteado'] : [];
        $motivos[$motivo] = true;
        $memoria['stock_salteado'] = $motivos;
    }

    /**
     * De los artículos con negativos: cuáles puede corregir la persona (al menos una fila) y qué queda afuera.
     *
     * @param  int  $owner_id
     * @param  array  $ids
     * @param  \App\Models\User|null  $persona
     * @return array ['ids' => int[], 'bloqueados' => int (artículos con algo afuera), 'sucursales' => array
     *               de address_id afuera (null: stock sin sucursal)]
     */
    public static function separar_por_permiso($owner_id, array $ids, $persona)
    {
        $resultado = ['ids' => [], 'bloqueados' => 0, 'sucursales' => []];

        foreach (self::filas_de_muchos($owner_id, $ids) as $id => $datos) {
            $puede = false;
            $afuera = false;

            foreach ($datos['filas'] as $fila) {
                if ($fila['cantidad'] >= -self::MARGEN) {
                    continue;
                }

                if (self::puede_tocar($persona, $fila)) {
                    $puede = true;
                } else {
                    $afuera = true;
                    $resultado['sucursales'][(int) $fila['address_id']] = $fila['address_id'];
                }
            }

            if ($puede) {
                $resultado['ids'][] = (int) $id;
            }

            $resultado['bloqueados'] += $afuera ? 1 : 0;
        }

        $resultado['sucursales'] = array_values($resultado['sucursales']);

        return $resultado;
    }

    /**
     * Las filas de stock de un artículo.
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
     * Las filas de stock de varios artículos (tres consultas cada 1000). Sólo entran las sucursales
     * vivas del dueño (nunca el domicilio de un comprador).
     *
     * @param  int  $owner_id
     * @param  array  $ids
     * @return array  [article_id => ['reparte' => bool, 'variantes' => bool, 'filas' => array]]; `reparte`
     *                dice que el stock no es la columna suelta.
     */
    public static function filas_de_muchos($owner_id, array $ids)
    {
        /* Sucursales del dueño, como claves. */
        $sucursales = array_flip(Address::sucursales_de($owner_id)->pluck('id')->all());
        $datos = [];

        foreach (array_chunk($ids, 1000) as $tanda) {

            /* La columna de cada artículo: es su única fila si no reparte. */
            $columna = DB::table('articles')->whereIn('id', $tanda)->pluck('stock', 'id');

            foreach ($columna as $id => $stock) {
                $datos[$id] = ['reparte' => false, 'variantes' => false, 'filas' => []];
            }

            /* Variantes, una vuelta por variante y sucursal (address_id null: no reparte). */
            $de_variantes = DB::table('article_variants as v')
                ->leftJoin('address_article_variant as av', 'av.article_variant_id', '=', 'v.id')
                ->leftJoin('addresses as a', 'a.id', '=', 'av.address_id')
                ->whereIn('v.article_id', $tanda)
                ->groupBy('v.article_id', 'v.id', 'v.stock', 'a.id')
                ->get(['v.article_id', 'v.id as variant_id', 'v.stock', 'a.id as address_id', DB::raw('SUM(av.amount) as cantidad')]);

            /* Variantes con alguna sucursal: su columna `stock` no es una fila aparte. */
            $reparten = $de_variantes->whereNotNull('address_id')->pluck('variant_id', 'variant_id');

            foreach ($de_variantes as $fila) {
                $id = $fila->article_id;
                $datos[$id]['reparte'] = $datos[$id]['variantes'] = true;

                if (!isset($reparten[$fila->variant_id])) {
                    $datos[$id]['filas'][] = self::fila(null, $fila->variant_id, $fila->stock);
                } elseif (!is_null($fila->address_id) && isset($sucursales[$fila->address_id])) {
                    $datos[$id]['filas'][] = self::fila($fila->address_id, $fila->variant_id, $fila->cantidad);
                }
            }

            $de_sucursales = DB::table('address_article as aa')
                ->join('addresses as a', 'a.id', '=', 'aa.address_id')
                ->whereIn('aa.article_id', $tanda)
                ->groupBy('aa.article_id', 'a.id')
                ->get(['aa.article_id', 'a.id as address_id', DB::raw('SUM(aa.amount) as cantidad')]);

            foreach ($de_sucursales as $fila) {
                $id = $fila->article_id;

                // Con variantes, las filas del artículo son la suma de las de sus variantes.
                if ($datos[$id]['variantes']) {
                    continue;
                }

                $datos[$id]['reparte'] = true;

                if (isset($sucursales[$fila->address_id])) {
                    $datos[$id]['filas'][] = self::fila($fila->address_id, null, $fila->cantidad);
                }
            }

            foreach ($columna as $id => $stock) {
                if (!$datos[$id]['reparte']) {
                    $datos[$id]['filas'][] = self::fila(null, null, $stock);
                }
            }
        }

        return $datos;
    }

    /**
     * @param  array  $filas
     * @return array [bool hay_negativas, bool hay_positivas]
     */
    public static function signos(array $filas)
    {
        $cantidades = array_column($filas, 'cantidad');

        return count($cantidades) ? [min($cantidades) < -self::MARGEN, max($cantidades) > self::MARGEN] : [false, false];
    }

    /**
     * Los ids del query con alguna fila en negativo, aunque el total no lo sea. El SQL descarta los que
     * seguro no tienen; filas_de_muchos() decide, con la misma lectura que usa el motor al aplicar.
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
                    $sub->from('address_article')->whereColumn('address_article.article_id', 'articles.id')->where('amount', '<', 0);
                })
                ->orWhereExists(function ($sub) {
                    $sub->from('article_variants as v')
                        ->leftJoin('address_article_variant as av', 'av.article_variant_id', '=', 'v.id')
                        ->whereColumn('v.article_id', 'articles.id')
                        ->where(function ($signo) {
                            $signo->where('v.stock', '<', 0)->orWhere('av.amount', '<', 0);
                        });
                });
        })->pluck('articles.id')->all();

        $ids = [];

        foreach (self::filas_de_muchos($owner_id, $candidatos) as $id => $datos) {
            if (self::signos($datos['filas'])[0]) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * Antes de proponer un cambio de stock: cuántos van a cambiar y cuántos no. Espeja las reglas de
     * MasiveUpdateHelper::aplicar_stock_por_movimiento().
     *
     * @param  int  $owner_id
     * @param  array  $ids
     * @param  float|null  $valor  El stock que se fija; null si es subir o bajar un porcentaje.
     * @param  \App\Models\User|null  $persona  Quien pide: lo que no puede editar no cuenta como cambio.
     * @return array ['cambian' => int, 'repartidos' => int, 'mixtos' => int, 'sin_permiso' => int]
     */
    public static function clasificar($owner_id, array $ids, $valor, $persona)
    {
        $cuenta = ['cambian' => 0, 'repartidos' => 0, 'mixtos' => 0, 'sin_permiso' => 0];

        // Con una sola sucursal el número de la masiva va a esa sucursal (D15).
        $una_sola = !is_null(Address::unica_sucursal_de($owner_id));

        foreach (self::filas_de_muchos($owner_id, $ids) as $datos) {
            list($negativas, $positivas) = self::signos($datos['filas']);

            if (!$datos['reparte'] || ($una_sola && !$datos['variantes'])) {
                $cuenta['cambian']++;
            } elseif (is_null($valor) || abs((float) $valor) >= self::MARGEN) {
                $cuenta['repartidos']++;
            } elseif ($positivas) {
                $cuenta[$negativas ? 'mixtos' : 'repartidos']++;
            } elseif ($negativas) {
                $puede = false;
                $afuera = false;

                foreach ($datos['filas'] as $fila) {
                    if ($fila['cantidad'] < -self::MARGEN) {
                        $permitida = self::puede_tocar($persona, $fila);
                        $puede = $puede || $permitida;
                        $afuera = $afuera || !$permitida;
                    }
                }

                $cuenta['cambian'] += $puede ? 1 : 0;
                $cuenta['sin_permiso'] += $afuera ? 1 : 0;
            }
        }

        return $cuenta;
    }

    /**
     * Lleva a 0, con un movimiento cada una, las filas en negativo que quien lanzó la masiva puede
     * editar. Las demás no se tocan.
     *
     * @param  Article  $model
     * @param  string  $observacion
     * @param  string  $form_key
     * @param  \App\Models\User|null  $owner        Dueño del comercio (la masiva corre en cola).
     * @param  int|null  $employee_id  Quien disparó la masiva.
     * @param  \ArrayObject|null  $memoria  Memoria de la corrida, donde se anota lo que no se pudo tocar.
     * @return array|null  El cambio, con la forma de apply_form_change() más `filas`; null si no hubo.
     */
    public static function poner_negativos_en_cero($model, $observacion, $form_key, $owner = null, $employee_id = null, $memoria = null)
    {
        // Una selección resuelve por id: nunca se toca el artículo de otro dueño.
        if (!$model instanceof Article || (!is_null($owner) && (int) $model->user_id !== (int) $owner->id)) {
            return null;
        }

        $antes = DB::table('articles')->where('id', $model->id)->value('stock');
        $persona = self::persona_de($model->user_id, $employee_id, $memoria);
        $filas = [];

        foreach (self::filas_de($model) as $fila) {
            if ($fila['cantidad'] >= -self::MARGEN) {
                continue;
            }

            if (!self::puede_tocar($persona, $fila)) {
                self::anotar_salteado($memoria, 'stock_sin_permiso');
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
     * @param  \ArrayObject|null  $memoria
     * @return array [bool movió algo, bool quedó algo afuera por permisos de quien revierte]
     */
    public static function revertir_filas($model, array $filas, $owner = null, $employee_id = null, $memoria = null)
    {
        $persona = self::persona_de($model->user_id, $employee_id, $memoria);
        $actuales = [];
        $movio = false;
        $sin_permiso = false;

        foreach (self::filas_de($model) as $actual) {
            $actuales[$actual['address_id'] . '-' . $actual['article_variant_id']] = $actual;
        }

        foreach ($filas as $fila) {
            $clave = $fila['address_id'] . '-' . $fila['article_variant_id'];

            // La fila dejó de existir (sucursal borrada, el artículo pasó a repartir): no se inventa.
            if (!isset($actuales[$clave])) {
                Log::info('Masiva de stock: la reversión del artículo ' . $model->id . ' no encuentra la fila, se saltea.', $fila);
                continue;
            }

            $delta = round((float) $fila['antes'] - $actuales[$clave]['cantidad'], 4);

            if (abs($delta) >= self::MARGEN && !self::puede_tocar($persona, $actuales[$clave])) {
                $sin_permiso = true;
            } elseif (abs($delta) >= self::MARGEN) {
                $movio = self::mover($model->id, $actuales[$clave], $delta, 'Actualizacion masiva del listado (revert)', $owner, $employee_id) || $movio;
            }
        }

        if ($movio) {
            self::refrescar_stock($model);
        }

        return [$movio, $sin_permiso];
    }

    /**
     * Un movimiento "Ingreso manual" sobre una fila: `to` si entra, `from` si sale.
     *
     * @return bool  false si el motor de stock no lo hizo.
     */
    protected static function mover($article_id, array $fila, $delta, $observacion, $owner, $employee_id)
    {
        $datos = [
            'model_id'                     => $article_id,
            'amount'                       => $delta,
            'article_variant_id'           => $fila['article_variant_id'],
            'concepto_stock_movement_name' => 'Ingreso manual',
            'observations'                 => $observacion,
            'sin_unidades_individuales'    => true,
        ];

        if (!is_null($fila['address_id'])) {
            $datos[$delta < 0 ? 'from_address_id' : 'to_address_id'] = $fila['address_id'];
        }

        return !is_null((new StockMovementController())->crear($datos, false, $owner, $employee_id));
    }

    /** Deja el stock del modelo en memoria al día (sigue en uso para precios y sincronización). */
    protected static function refrescar_stock($model)
    {
        $model->stock = DB::table('articles')->where('id', $model->id)->value('stock');
        $model->syncOriginalAttribute('stock');
    }

    /** Arma una fila de stock con los tipos normalizados. */
    protected static function fila($address_id, $variant_id, $cantidad)
    {
        return [
            'address_id'         => is_null($address_id) ? null : (int) $address_id,
            'article_variant_id' => is_null($variant_id) ? null : (int) $variant_id,
            'cantidad'           => (float) $cantidad,
        ];
    }
}
