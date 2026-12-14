<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La configuración «Vendo en dólares» (misión venta-en-dolares, 14/12/2026): activarla, sembrar las
 * filas por moneda de las listas y decidir, para un negocio que ya existe, si tiene que quedar
 * prendida (lo usa el comando `ventas-en-dolares:migrar`).
 *
 * La lectura (qué contesta `hasExtencion('ventas_en_dolares')`, qué motor de precios corresponde)
 * vive en UserHelper::vende_en_dolares(), motor_precios_por_moneda() y listas_en_dolares_sobre_pesos().
 *
 * Todo lo que escribe es aditivo e idempotente: NUNCA recalcula ni mueve un precio en pesos (la pivot
 * `article_price_type` es la que lee la tienda) y nunca pisa una fila por moneda que ya existe.
 */
class VentaEnDolaresHelper {

    /** Moneda pesos en `monedas`. */
    const PESOS = 1;

    /** Moneda dólares en `monedas`. */
    const DOLARES = 2;

    /** Cantidad de artículos que procesa cada INSERT ... SELECT de la siembra. */
    const ARTICULOS_POR_TANDA = 1000;

    /**
     * Memo por proceso de «la tabla tiene esta columna» (el comando recorre muchos dueños).
     *
     * @var array
     */
    protected static $memo_columnas = array();

    /**
     * Se llama cuando el dueño pasa la opción de apagada (0 o NULL) a prendida (1) desde la
     * configuración: deja las filas por moneda de sus listas para que cada lista tenga sus dos
     * monedas desde el primer momento. Una cuenta con la extensión desde antes ya las tiene (su motor
     * es el legado) y no se toca.
     *
     * @param  \App\Models\User  $owner  El dueño que acaba de prender la opción (ya guardado).
     * @return int  Cantidad de filas sembradas.
     */
    static function activar($owner) {

        if (UserHelper::tiene_extension_ventas_en_dolares_cruda($owner)) {
            return 0;
        }

        return DB::transaction(function () use ($owner) {
            return self::sembrar_filas_por_moneda($owner);
        });
    }

    /**
     * Siembra `article_price_type_monedas` para cada lista a la que un artículo del dueño está atado y
     * que todavía no tiene la fila de esa moneda:
     *
     *  - fila de la moneda NATIVA del precio (pesos, salvo costo en dólares sin cotizar): copia de la
     *    pivot (`final_price`, `percentage`, `setear_precio_final`), sin «cotizar desde la otra moneda»;
     *  - fila de la OTRA moneda: `cotizar_desde_otra_moneda = 1`, `percentage` el de la pivot y
     *    `final_price` convertido con `users.dollar` (NULL si el dólar es 0 o no está cargado).
     *
     * Idempotente y sin pisar: sólo inserta lo que falta. Incluye los artículos de la papelera (un
     * artículo restaurado tiene que conservar sus listas). INSERT ... SELECT por tandas de artículos,
     * nunca por artículo. No recalcula nada.
     *
     * @param  \App\Models\User   $owner        El dueño.
     * @param  array|null         $article_ids  Sólo estos artículos del dueño; null = todos.
     * @return int  Cantidad de filas insertadas.
     */
    static function sembrar_filas_por_moneda($owner, $article_ids = null) {

        $insertadas = 0;

        // Dólar de la cuenta: sin cotización la fila convertida queda en NULL (no se inventa una).
        $dolar = (float) $owner->dollar;

        // Si el dueño cotiza los precios a pesos, un costo en dólares igual da precios en pesos.
        $cotiza = empty($owner->cotizar_precios_en_dolares) ? 0 : 1;

        // Moneda nativa del precio de un artículo, en SQL (espejo de PriceTypeHelper::moneda_nativa_del_precio()).
        $nativa_sql = 'CASE WHEN COALESCE(a.cost_in_dollars, 0) <> 0 AND ' . $cotiza . ' = 0 THEN ' . self::DOLARES . ' ELSE ' . self::PESOS . ' END';

        // La otra moneda: la que no es la nativa.
        $otra_sql = 'CASE WHEN COALESCE(a.cost_in_dollars, 0) <> 0 AND ' . $cotiza . ' = 0 THEN ' . self::PESOS . ' ELSE ' . self::DOLARES . ' END';

        // Precio de la pivot llevado a la otra moneda: pesos / dólar = dólares; dólares x dólar = pesos.
        if ($dolar > 0) {
            $convertido_sql = 'ROUND(CASE WHEN ' . $nativa_sql . ' = ' . self::PESOS . ' THEN apt.final_price / ' . $dolar . ' ELSE apt.final_price * ' . $dolar . ' END, 2)';
        } else {
            $convertido_sql = 'NULL';
        }

        // De cada par (artículo, lista) la pivot toma la primera fila, como la lee el catálogo.
        $primera_fila_sql = 'apt.id = (SELECT MIN(x.id) FROM article_price_type x WHERE x.article_id = apt.article_id AND x.price_type_id = apt.price_type_id)';

        $sembrar_tanda = function (array $ids) use (&$insertadas, $owner, $nativa_sql, $otra_sql, $convertido_sql, $primera_fila_sql) {

            if (empty($ids)) {
                return;
            }

            $marcadores = implode(',', array_fill(0, count($ids), '?'));

            // Filas insertadas hasta antes de esta tanda (para saber si la tanda sembró algo).
            $insertadas_antes_de_la_tanda = $insertadas;

            // 1. La fila de la moneda nativa: copia de la pivot.
            $insertadas += DB::affectingStatement(
                'INSERT INTO article_price_type_monedas
                    (article_id, price_type_id, moneda_id, final_price, percentage, setear_precio_final, cotizar_desde_otra_moneda, created_at, updated_at)
                 SELECT apt.article_id, apt.price_type_id, ' . $nativa_sql . ', apt.final_price, apt.percentage, COALESCE(apt.setear_precio_final, 0), 0, NOW(), NOW()
                 FROM article_price_type apt
                 JOIN articles a ON a.id = apt.article_id
                 WHERE a.user_id = ? AND a.id IN (' . $marcadores . ') AND ' . $primera_fila_sql . '
                   AND NOT EXISTS (
                        SELECT 1 FROM article_price_type_monedas m
                        WHERE m.article_id = apt.article_id AND m.price_type_id = apt.price_type_id AND m.moneda_id = ' . $nativa_sql . '
                   )',
                array_merge(array($owner->id), $ids)
            );

            // 2. La fila de la otra moneda: se cotiza desde la nativa.
            $insertadas += DB::affectingStatement(
                'INSERT INTO article_price_type_monedas
                    (article_id, price_type_id, moneda_id, final_price, percentage, setear_precio_final, cotizar_desde_otra_moneda, created_at, updated_at)
                 SELECT apt.article_id, apt.price_type_id, ' . $otra_sql . ', ' . $convertido_sql . ', apt.percentage, 0, 1, NOW(), NOW()
                 FROM article_price_type apt
                 JOIN articles a ON a.id = apt.article_id
                 WHERE a.user_id = ? AND a.id IN (' . $marcadores . ') AND ' . $primera_fila_sql . '
                   AND NOT EXISTS (
                        SELECT 1 FROM article_price_type_monedas m
                        WHERE m.article_id = apt.article_id AND m.price_type_id = apt.price_type_id AND m.moneda_id = ' . $otra_sql . '
                   )',
                array_merge(array($owner->id), $ids)
            );

            // 3. Los artículos sembrados se mueven (articles.updated_at): el store de la SPA y la caché offline
            // (sync por updated_after) sólo reciben las filas nuevas si el artículo cambió. Un UPDATE por tanda,
            // sólo si esta tanda sembró algo y sólo a los artículos del dueño que tienen lista atada.
            if ($insertadas > $insertadas_antes_de_la_tanda) {
                DB::affectingStatement(
                    'UPDATE articles SET updated_at = NOW()
                     WHERE user_id = ? AND id IN (' . $marcadores . ')
                       AND EXISTS (SELECT 1 FROM article_price_type apt WHERE apt.article_id = articles.id)',
                    array_merge(array($owner->id), $ids)
                );
            }
        };

        if (!is_null($article_ids)) {

            foreach (array_chunk(array_values(array_unique(array_map('intval', $article_ids))), self::ARTICULOS_POR_TANDA) as $tanda) {
                $sembrar_tanda($tanda);
            }

            return $insertadas;
        }

        // Todos los artículos del dueño (también los de la papelera: la tabla articles tiene borrado lógico).
        DB::table('articles')
            ->where('user_id', $owner->id)
            ->select('id')
            ->orderBy('id')
            ->chunkById(self::ARTICULOS_POR_TANDA, function ($articulos) use ($sembrar_tanda) {
                $sembrar_tanda($articulos->pluck('id')->map(function ($id) {
                    return (int) $id;
                })->all());
            });

        return $insertadas;
    }

    /**
     * El precio de una lista en una moneda a partir del costo ya llevado a esa moneda: costo + margen, y el IVA
     * DESPUÉS del margen sólo si el IVA no va al costo (para un Monotributista migrado, o una cuenta legacy con
     * `aplicar_iva_al_costo`, el IVA ya viene adentro del costo y sumarlo acá lo duplicaría). Es la misma cuenta
     * que `calc_normal` de ArticlePriceTypeMonedaHelper y que ArticlePricesHelper::aplicar_precios_segun_listas_de_precios():
     * los tres tienen que decidir el IVA igual (lo cubre el CA4 de la misión: 10 USD x 1,5 x 1,21 = 18,15).
     *
     * @param  mixed  $article  El artículo (para su IVA).
     * @param  mixed  $owner    El dueño de la cuenta.
     * @param  float  $costo    Costo base en la moneda del precio.
     * @param  float  $porcentaje  Margen de la lista, en %.
     * @return float
     */
    static function precio_de_lista_desde_el_costo($article, $owner, $costo, $porcentaje) {

        $precio = (float) $costo + ((float) $costo * (float) $porcentaje / 100);

        if (!ArticlePricesHelper::iva_va_al_costo($owner)) {
            $res    = ArticlePricesHelper::aplicar_iva($article, $precio, $owner, []);
            $precio = $res['price'];
        }

        return $precio;
    }

    /**
     * Cuántas filas por moneda faltan sembrar para el dueño (lo usa `--simular`; no escribe).
     * Cuenta los pares (artículo, lista) de la pivot sin su fila nativa: cada uno necesita dos filas.
     *
     * @param  \App\Models\User  $owner
     * @return int  Cantidad de pares (artículo, lista) que se sembrarían.
     */
    static function contar_pares_a_sembrar($owner) {

        $cotiza = empty($owner->cotizar_precios_en_dolares) ? 0 : 1;

        $nativa_sql = 'CASE WHEN COALESCE(a.cost_in_dollars, 0) <> 0 AND ' . $cotiza . ' = 0 THEN ' . self::DOLARES . ' ELSE ' . self::PESOS . ' END';

        $filas = DB::select(
            'SELECT COUNT(*) AS pares
             FROM article_price_type apt
             JOIN articles a ON a.id = apt.article_id
             WHERE a.user_id = ?
               AND apt.id = (SELECT MIN(x.id) FROM article_price_type x WHERE x.article_id = apt.article_id AND x.price_type_id = apt.price_type_id)
               AND NOT EXISTS (
                    SELECT 1 FROM article_price_type_monedas m
                    WHERE m.article_id = apt.article_id AND m.price_type_id = apt.price_type_id AND m.moneda_id = ' . $nativa_sql . '
               )',
            array($owner->id)
        );

        return (int) $filas[0]->pares;
    }

    /**
     * El valor que le corresponde a `users.vende_en_dolares` de un dueño que todavía no migró (NULL),
     * según lo que el negocio ya hace en dólares, y por qué. Es el criterio de D5 del plan:
     * queda en 1 si tiene la extensión, o ventas / presupuestos / compras / gastos en dólares, o
     * movimientos de cuenta corriente en dólares, o una cuenta corriente en dólares con saldo, o
     * precios por moneda en dólares en sus listas; si no, en 0.
     *
     * Ojo: todo cliente y proveedor tiene SU cuenta en dólares (la API crea las dos), así que la
     * existencia de la `credit_account` no sirve de criterio: hay que mirar el saldo o los movimientos.
     * Una venta en dólares BORRADA, sola, no cuenta.
     *
     * @param  \App\Models\User  $owner  Un dueño (owner_id null).
     * @return array  [int valor (0|1), string motivo (sin espacios)].
     */
    static function criterio_del_dueno($owner) {

        $dueno_id = (int) $owner->id;

        if (UserHelper::tiene_extension_ventas_en_dolares_cruda($owner)) {
            return array(1, 'extension');
        }

        if (self::hay_en_dolares('sales', $dueno_id, true)) {
            return array(1, 'ventas_en_dolares');
        }

        if (self::hay_en_dolares('current_acounts', $dueno_id, false)) {
            return array(1, 'cuenta_corriente_en_dolares');
        }

        if (self::columna_existe('current_acounts', 'credit_account_id')
            && DB::table('current_acounts as ca')
                ->join('credit_accounts as cr', 'cr.id', '=', 'ca.credit_account_id')
                ->where('ca.user_id', $dueno_id)
                ->where('cr.moneda_id', self::DOLARES)
                ->exists()) {
            return array(1, 'movimientos_de_cuenta_en_dolares');
        }

        if (self::columna_existe('credit_accounts', 'moneda_id')
            && DB::table('credit_accounts')
                ->where('user_id', $dueno_id)
                ->where('moneda_id', self::DOLARES)
                ->where('saldo', '<>', 0)
                ->exists()) {
            return array(1, 'saldo_en_dolares');
        }

        foreach (array('budgets' => 'presupuestos_en_dolares', 'provider_orders' => 'compras_en_dolares', 'expenses' => 'gastos_en_dolares') as $tabla => $motivo) {
            if (self::hay_en_dolares($tabla, $dueno_id, true)) {
                return array(1, $motivo);
            }
        }

        if (Schema::hasTable('article_price_type_monedas')
            && DB::table('article_price_type_monedas as apm')
                ->join('articles as a', 'a.id', '=', 'apm.article_id')
                ->where('a.user_id', $dueno_id)
                ->where('apm.moneda_id', self::DOLARES)
                ->exists()) {
            return array(1, 'precios_por_moneda_en_dolares');
        }

        return array(0, 'sin_actividad_en_dolares');
    }

    /**
     * ¿Hay algún registro del dueño en dólares en esa tabla (`moneda_id` = 2)?
     *
     * @param  string  $tabla
     * @param  int     $dueno_id
     * @param  bool    $respetar_borrado  true: no cuenta los registros con `deleted_at` (borrado lógico).
     * @return bool    false si la tabla o la columna no existen en esta base.
     */
    protected static function hay_en_dolares($tabla, $dueno_id, $respetar_borrado) {

        if (!self::columna_existe($tabla, 'moneda_id') || !self::columna_existe($tabla, 'user_id')) {
            return false;
        }

        $consulta = DB::table($tabla)->where('user_id', $dueno_id)->where('moneda_id', self::DOLARES);

        if ($respetar_borrado && self::columna_existe($tabla, 'deleted_at')) {
            $consulta->whereNull('deleted_at');
        }

        return $consulta->exists();
    }

    /**
     * ¿La tabla tiene esa columna? (memorizado: hay ~40 bases de clientes con esquemas distintos).
     *
     * @param  string  $tabla
     * @param  string  $columna
     * @return bool
     */
    protected static function columna_existe($tabla, $columna) {

        $clave = $tabla . '.' . $columna;

        if (!array_key_exists($clave, self::$memo_columnas)) {
            self::$memo_columnas[$clave] = Schema::hasTable($tabla) && Schema::hasColumn($tabla, $columna);
        }

        return self::$memo_columnas[$clave];
    }
}
