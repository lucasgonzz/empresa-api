<?php

namespace App\Http\Controllers\Helpers\inventoryPerformance;

use App\Http\Controllers\Helpers\article\PermisoStockPorSucursalHelper;
use App\Models\Article;
use App\Models\InventoryPerformance;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;

/**
 * Alertas de stock mínimo a medida (misión stock-minimo-alertas-e-import, cliente 17): la propiedad
 * `articles.alertar_stock_minimo`, la regla única de «este artículo está bajo el mínimo» y la edición
 * en vivo desde la solapa de alertas.
 *
 * Tres responsabilidades:
 *  1. Regla única de alerta (`filas_de_alerta`): la usan el recorrido del reporte (job) y la
 *     sincronización de UN artículo, así no hay dos criterios de «bajo el mínimo» que se desfasen.
 *  2. Edición en vivo (`cambiar`, `refrescar_articulo`): escribe el artículo y parchea sus filas en el
 *     último reporte sin recorrer el catálogo.
 *  3. Serialización con la publicación del reporte: un candado corto por comercio ordena «edita» y
 *     «publica»; el recorrido pesado queda FUERA del candado. Lo que se edita mientras el recorrido
 *     corre se anota en una lista de ids (cache) y la publicación la reaplica con datos en vivo.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promoción de constructor, readonly, enum ni #[...].
 */
class StockMinimoAlertaHelper
{
    /** Permiso que habilita editar el stock mínimo (ya existente; no se crea uno nuevo). */
    const PERMISO_MINIMOS = 'article.stock_min_max';

    /** Prefijo de la llave del candado corto «edita / publica» de un comercio. */
    const LLAVE_CANDADO = 'stock_minimo_alerta_candado_';

    /** Prefijo de la llave de la lista de ids editados mientras el reporte se recorre. */
    const LLAVE_COLA = 'stock_minimo_resync_';

    /** Vida máxima del candado si el proceso muere sin liberarlo (las secciones críticas son de segundos). */
    const SEGUNDOS_DEL_CANDADO = 300;

    /** Cuánto espera una edición del usuario el candado antes de pedirle que reintente. */
    const SEGUNDOS_DE_ESPERA_EDICION = 20;

    /** Cuánto espera la publicación del reporte (una edición dura menos de un segundo). */
    const SEGUNDOS_DE_ESPERA_PUBLICACION = 120;

    /** Vida de la lista de ids si el job murió sin cerrarla (el timeout del job es 60 min). */
    const MINUTOS_DE_LA_COLA = 120;

    // ==========================================================================================
    //  Regla única de alerta
    // ==========================================================================================

    /**
     * Filas de alerta de un artículo: la regla de siempre del reporte, extraída tal cual.
     *
     * - General: mínimo y stock no nulos y `stock <= stock_min` (con `<=`).
     * - Por depósito: mínimo del depósito no nulo y `stock_min >= amount` (con `>=`).
     * La asimetría `<=` / `>=` es la de siempre y se conserva a propósito. Un artículo con la
     * propiedad apagada no tiene filas.
     *
     * @param  \App\Models\Article  $article  Con `addresses` cargada (pivot amount/stock_min).
     * @return array  Filas planas [article_id, address_id, stock_address, stock_min_address].
     */
    static function filas_de_alerta($article)
    {
        if (!$article->alertar_stock_minimo) {
            return [];
        }

        $filas = [];

        if (!is_null($article->stock_min) && !is_null($article->stock) && $article->stock <= $article->stock_min) {
            $filas[] = [
                'article_id'        => $article->id,
                'address_id'        => null,
                'stock_address'     => $article->stock,
                'stock_min_address' => $article->stock_min,
            ];
        }

        // Un faltante global no reemplaza los de cada local (ticket #21).
        foreach ($article->addresses as $address) {
            if (!is_null($address->pivot->stock_min) && $address->pivot->stock_min >= $address->pivot->amount) {
                $filas[] = [
                    'article_id'        => $article->id,
                    'address_id'        => $address->id,
                    'stock_address'     => $address->pivot->amount,
                    'stock_min_address' => $address->pivot->stock_min,
                ];
            }
        }

        return $filas;
    }

    /**
     * Filas de alerta de un artículo con los datos de la base de hoy (mismo recorte que el reporte:
     * artículo activo del dueño, depósitos del dueño sin comprador).
     *
     * @param  int  $owner_id
     * @param  int  $article_id
     * @return array  Vacío si el artículo no existe, no es del dueño, no está activo o está apagado.
     */
    static function filas_en_vivo($owner_id, $article_id)
    {
        $article = InventoryPerformanceHelper::consulta_del_recorrido($owner_id)->whereKey($article_id)->first();

        return is_null($article) ? [] : self::filas_de_alerta($article);
    }

    // ==========================================================================================
    //  Candado corto «edita / publica» y lista de ids editados durante el recorrido
    // ==========================================================================================

    /**
     * Almacén de cache del candado y de la lista de ids. Tienen que ser VISIBLES entre procesos
     * (web, worker, comando): con el almacén predeterminado `array` o `null` (instalaciones viejas)
     * cada proceso tendría su propio candado y su propia lista, y la serialización «edita / publica»
     * no existiría. En ese caso se usa el almacén `file` (`storage/framework/cache/data`, local del
     * servidor y común a web y worker; sin migraciones ni settings). Con cualquier otro almacén
     * (file, database, redis, memcached) se respeta el predeterminado. Bajo PHPUnit se queda el
     * `array` de los tests: aislado por proceso, sin archivos compartidos entre procesos paralelos.
     *
     * @return \Illuminate\Contracts\Cache\Repository
     */
    static function almacen()
    {
        if (!app()->runningUnitTests()) {
            $driver = config('cache.stores.'.config('cache.default').'.driver');

            if (in_array($driver, ['array', 'null'], true)) {
                return Cache::store('file');
            }
        }

        return Cache::store();
    }

    /**
     * Ejecuta la acción con el candado del comercio. Es corto: nunca envuelve el recorrido del catálogo.
     *
     * @param  int       $owner_id
     * @param  callable  $accion
     * @param  int       $espera  Segundos máximos de espera del candado.
     * @return mixed  Lo que devuelva la acción.
     */
    static function con_candado($owner_id, callable $accion, $espera = self::SEGUNDOS_DE_ESPERA_EDICION)
    {
        $candado = self::almacen()->lock(self::LLAVE_CANDADO.$owner_id, self::SEGUNDOS_DEL_CANDADO);

        try {
            $candado->block($espera);
        } catch (LockTimeoutException $e) {
            abort(503, 'El reporte de stock mínimo se está publicando. Reintentá en unos segundos.');
        }

        try {
            return $accion();
        } finally {
            $candado->release();
        }
    }

    /**
     * Marca el INICIO del recorrido del catálogo: desde acá, cada artículo editado se anota en la
     * lista de ids para reaplicarlo sobre el reporte que se va a publicar. Lo que se editó antes
     * lo ve el recorrido, así que se descarta la lista vieja.
     *
     * @param  int  $owner_id
     * @return void
     */
    static function marcar_generacion($owner_id)
    {
        self::con_candado($owner_id, function () use ($owner_id) {
            self::almacen()->put(self::LLAVE_COLA.$owner_id, [],Carbon::now()->addMinutes(self::MINUTOS_DE_LA_COLA));
        }, self::SEGUNDOS_DE_ESPERA_PUBLICACION);
    }

    /**
     * Anota un artículo editado si hay un recorrido en curso. Lectura-modificación-escritura de la
     * lista: SÓLO se llama con el candado tomado (mismo candado que la publicación).
     *
     * @param  int  $owner_id
     * @param  int  $article_id
     * @return bool  true si había un recorrido en curso y quedó anotado.
     */
    static function registrar_cambio($owner_id, $article_id)
    {
        $cola = self::almacen()->get(self::LLAVE_COLA.$owner_id);

        if (!is_array($cola)) {
            return false;
        }

        $cola[(int) $article_id] = true;
        self::almacen()->put(self::LLAVE_COLA.$owner_id, $cola, Carbon::now()->addMinutes(self::MINUTOS_DE_LA_COLA));

        return true;
    }

    /**
     * Cierra la lista de ids (fin del recorrido, con éxito o con error).
     *
     * @param  int  $owner_id
     * @return void
     */
    static function cerrar_generacion($owner_id)
    {
        self::almacen()->forget(self::LLAVE_COLA.$owner_id);
    }

    /**
     * Reaplica sobre el reporte recién escrito los artículos editados durante el recorrido, con
     * datos en vivo, y deja consolidados los totales guardados del reporte. Se llama DENTRO de la
     * transacción de publicación y con el candado tomado; la lista se cierra después del commit.
     *
     * @param  \App\Models\InventoryPerformance  $reporte
     * @param  int  $owner_id
     * @return int  Cantidad de artículos reaplicados.
     */
    static function consolidar_cola($reporte, $owner_id)
    {
        $cola = self::almacen()->get(self::LLAVE_COLA.$owner_id);

        if (!is_array($cola) || count($cola) === 0) {
            return 0;
        }

        foreach (array_keys($cola) as $article_id) {
            self::reemplazar_filas($reporte->id, $article_id, self::filas_en_vivo($owner_id, $article_id));
        }

        self::actualizar_totales($reporte, $owner_id);

        return count($cola);
    }

    // ==========================================================================================
    //  Parche de un artículo en el reporte
    // ==========================================================================================

    /**
     * Reemplaza las filas de UN artículo en un reporte (borra las suyas y reinserta las dadas), de
     * forma atómica. Sin tocar el resto del reporte.
     *
     * @param  int    $reporte_id
     * @param  int    $article_id
     * @param  array  $filas  Filas planas de `filas_de_alerta`.
     * @return void
     */
    static function reemplazar_filas($reporte_id, $article_id, array $filas)
    {
        DB::transaction(function () use ($reporte_id, $article_id, $filas) {
            DB::table('article_inventory_performance')
                ->where('inventory_performance_id', $reporte_id)
                ->where('article_id', $article_id)
                ->delete();

            $ahora = Carbon::now();
            $nuevas = [];
            foreach ($filas as $fila) {
                $nuevas[] = [
                    'article_id'               => $fila['article_id'],
                    'inventory_performance_id' => $reporte_id,
                    'address_id'               => $fila['address_id'],
                    'stock_address'            => $fila['stock_address'],
                    'stock_min_address'        => $fila['stock_min_address'],
                    'created_at'               => $ahora,
                    'updated_at'               => $ahora,
                ];
            }
            if (count($nuevas) > 0) {
                DB::table('article_inventory_performance')->insert($nuevas);
            }
        });
    }

    /**
     * Recalcula `stock_minimo` y `costo_reposicion_stock_minimo` guardados en el reporte con el
     * mismo SQL agregado del resumen (no recorre el catálogo ni hidrata artículos).
     *
     * @param  \App\Models\InventoryPerformance  $reporte
     * @param  int  $owner_id
     * @return void
     */
    static function actualizar_totales($reporte, $owner_id)
    {
        $resumen = StockMinimoConsulta::resumen_del_reporte($reporte, $owner_id);

        $reporte->stock_minimo = $resumen['stock_minimo'];
        $reporte->costo_reposicion_stock_minimo = $resumen['costo_reposicion_stock_minimo'];
        if ($reporte->isDirty()) {
            $reporte->save();
        }
    }

    /**
     * Ajusta `stock_minimo` y `costo_reposicion_stock_minimo` guardados sumando lo que el artículo
     * aporta ahora y restando lo que aportaba antes (misma fórmula de costo del resumen). Nunca
     * baja de cero.
     *
     * @param  \App\Models\InventoryPerformance  $reporte
     * @param  array  $despues
     * @param  array  $antes
     * @return void
     */
    static function ajustar_totales($reporte, array $despues, array $antes)
    {
        $reporte->stock_minimo = max(0, (int) $reporte->stock_minimo + $despues['stock_minimo'] - $antes['stock_minimo']);
        $reporte->costo_reposicion_stock_minimo = max(0, (float) $reporte->costo_reposicion_stock_minimo
            + $despues['costo_reposicion_stock_minimo'] - $antes['costo_reposicion_stock_minimo']);
        if ($reporte->isDirty()) {
            $reporte->save();
        }
    }

    /**
     * Sincroniza un artículo con el último reporte completo del comercio (sin recalcular el
     * catálogo) y lo anota para el reporte en curso si lo hay. SIN candado: lo llama quien ya lo tiene.
     *
     * @param  int  $owner_id
     * @param  int  $article_id
     * @return array  Filas de alerta de hoy del artículo.
     */
    static function sincronizar_sin_candado($owner_id, $article_id)
    {
        $filas = self::filas_en_vivo($owner_id, $article_id);
        $reporte = StockMinimoConsulta::ultimo_reporte($owner_id);

        if (!is_null($reporte)) {
            // Totales guardados por diferencia del artículo (dos consultas acotadas al pivot de ese
            // artículo); el recuento completo queda sólo en la publicación (`consolidar_cola`).
            $antes = StockMinimoConsulta::resumen_del_articulo($reporte, $owner_id, $article_id, false);
            self::reemplazar_filas($reporte->id, $article_id, $filas);
            $despues = StockMinimoConsulta::resumen_del_articulo($reporte, $owner_id, $article_id, true);
            self::ajustar_totales($reporte, $despues, $antes);
        }

        self::registrar_cambio($owner_id, $article_id);

        return $filas;
    }

    /**
     * Sincroniza un artículo que ya se guardó por otra vía (la ficha): toma el candado, parchea su
     * fila del reporte y lo anota para el reporte en curso.
     *
     * @param  int  $owner_id
     * @param  int  $article_id
     * @return array  Filas de alerta de hoy del artículo.
     */
    static function refrescar_articulo($owner_id, $article_id)
    {
        return self::con_candado($owner_id, function () use ($owner_id, $article_id) {
            return self::sincronizar_sin_candado($owner_id, $article_id);
        });
    }

    // ==========================================================================================
    //  Permisos
    // ==========================================================================================

    /**
     * ¿La persona está acotada a una sucursal para editar? Quien sólo ve su sucursal
     * (`article.stock_only_sucursal`) o sólo edita la suya (`article.edit_stock_only_sucursal`).
     * El dueño y el admin nunca están acotados.
     *
     * @param  \App\Models\User  $persona
     * @param  \App\Http\Controllers\Helpers\inventoryPerformance\StockMinimoConsulta|null  $consulta
     * @return bool
     */
    static function esta_acotado($persona, $consulta = null)
    {
        if (PermisoStockPorSucursalHelper::es_admin($persona)) {
            return false;
        }

        return (!is_null($consulta) && $consulta->restricted)
            || PermisoStockPorSucursalHelper::tiene_permiso($persona, 'article.stock_only_sucursal')
            || PermisoStockPorSucursalHelper::tiene_permiso($persona, PermisoStockPorSucursalHelper::PERMISO_SOLO_SU_SUCURSAL);
    }

    /**
     * ¿Puede editar el stock mínimo? Admin o `article.stock_min_max`. No exige `article.edit_stock`
     * (ése es para el stock real).
     *
     * @param  \App\Models\User  $persona
     * @return bool
     */
    static function puede_editar_minimos($persona)
    {
        return PermisoStockPorSucursalHelper::es_admin($persona)
            || PermisoStockPorSucursalHelper::tiene_permiso($persona, self::PERMISO_MINIMOS);
    }

    /**
     * ¿Puede cambiar la opción «Avisar» (afecta a todas las sucursales)? Tiene permiso de mínimos y
     * no está acotado a una sucursal.
     *
     * @param  \App\Models\User  $persona
     * @param  \App\Http\Controllers\Helpers\inventoryPerformance\StockMinimoConsulta|null  $consulta
     * @return bool
     */
    static function puede_cambiar_aviso($persona, $consulta = null)
    {
        return self::puede_editar_minimos($persona) && !self::esta_acotado($persona, $consulta);
    }

    /**
     * Interpreta el valor de la opción tal como llega de la SPA: JSON (true/false) o formulario
     * ("true", "false", "1", "0", "on", "off").
     *
     * @param  mixed  $valor
     * @return bool|null  null si no es un booleano reconocible.
     */
    static function interpretar_booleano($valor)
    {
        if (is_bool($valor)) {
            return $valor;
        }
        if (!is_scalar($valor)) {
            return null;
        }

        return filter_var($valor, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    // ==========================================================================================
    //  Edición en vivo desde la alerta (PUT articles-stock-minimo/{article})
    // ==========================================================================================

    /**
     * Cambia «Avisar» y/o el stock mínimo que la alerta usa, desde la solapa. Orden: dueño del dato
     * (404) → permiso de mínimos (403) → validación (422) → alcance de sucursal (403) → escritura
     * y parche del reporte en una sola transacción bajo el candado. Nada se escribe antes de pasar todo lo anterior.
     *
     * Payload (todo opcional): `alertar_stock_minimo` (bool), `stock_min` (entero >= 0 o null; null =
     * en blanco; ausente = no se toca), `address_id` (null = mínimo general `articles.stock_min`;
     * número = mínimo de esa sucursal `address_article.stock_min`).
     *
     * @param  \App\Models\User     $persona
     * @param  int                  $owner_id
     * @param  int|string           $article_id
     * @param  \Illuminate\Http\Request  $request
     * @return array  ['article_id', 'en_alerta' (en el alcance de quien pidió), 'restringido', 'address_propio']
     */
    static function cambiar($persona, $owner_id, $article_id, Request $request)
    {
        abort_if(is_null($persona), 401);

        // 1. Dueño del dato: un artículo de otra empresa responde igual que uno inexistente.
        $article = Article::where('user_id', $owner_id)->findOrFail($article_id);

        // 2. Permiso de mínimos (a nivel comercio).
        abort_unless(self::puede_editar_minimos($persona), 403, 'No tenés permiso para editar el stock mínimo.');

        // 3. Validación: escribe en un artículo del cliente desde un request parcial y los números
        //    llegan de un campo de texto libre, por eso se valida acá con 422 y no sólo en la SPA.
        $request->validate([
            'alertar_stock_minimo' => 'nullable|boolean',
            'stock_min'            => 'nullable|integer|min:0|max:2000000000',
            'address_id'           => 'nullable|integer|min:1',
        ]);

        $quiere_aviso = !is_null($request->input('alertar_stock_minimo'));
        $nuevo_aviso = $quiere_aviso ? self::interpretar_booleano($request->input('alertar_stock_minimo')) : null;
        $quiere_minimo = $request->has('stock_min');
        $nuevo_minimo = $quiere_minimo && !is_null($request->input('stock_min')) ? (int) $request->input('stock_min') : null;
        $address_id = $request->filled('address_id') ? (int) $request->input('address_id') : null;

        // 4. Alcance: el aviso y el mínimo general afectan a todas las sucursales; el de una sucursal
        //    exige que sea del comercio y, si la persona está acotada, que sea la suya.
        $consulta = new StockMinimoConsulta($persona, $owner_id, new Request());
        $acotado = self::esta_acotado($persona, $consulta);

        if ($quiere_aviso) {
            abort_if($acotado, 403, 'No tenés autorización para cambiar el aviso de todas las sucursales.');
        }
        if ($quiere_minimo) {
            if (is_null($address_id)) {
                abort_if($acotado, 403, 'No tenés autorización para cambiar el stock mínimo general.');
            } else {
                abort_unless($consulta->addresses->contains('id', $address_id), 403, 'No tenés autorización para esa sucursal.');
                abort_if($acotado && (int) $persona->address_id !== $address_id, 403, 'No tenés autorización para esa sucursal.');
                abort_unless(
                    DB::table('address_article')->where('article_id', $article->id)->where('address_id', $address_id)->exists(),
                    422,
                    'El artículo no tiene stock cargado en esa sucursal.'
                );
            }
        }

        // 5. Escritura y parche del reporte en UNA transacción, serializados con su publicación bajo el
        //    candado: si el parche falla, la edición se deshace y la respuesta de error es verdad.
        $filas = null;
        self::con_candado($owner_id, function () use ($owner_id, $article, $quiere_aviso, $nuevo_aviso, $quiere_minimo, $nuevo_minimo, $address_id, &$filas) {
            $filas = DB::transaction(function () use ($owner_id, $article, $quiere_aviso, $nuevo_aviso, $quiere_minimo, $nuevo_minimo, $address_id) {
                $hubo_cambio = false;

                // Fila bloqueada: la comparación y la escritura no se pisan con otro guardado.
                $actual = Article::where('user_id', $owner_id)->where('id', $article->id)->lockForUpdate()->firstOrFail();
                $cambios = [];

                if ($quiere_aviso && (bool) $actual->alertar_stock_minimo !== $nuevo_aviso) {
                    $cambios['alertar_stock_minimo'] = $nuevo_aviso;
                }
                if ($quiere_minimo && is_null($address_id) && !self::son_iguales($actual->stock_min, $nuevo_minimo)) {
                    $cambios['stock_min'] = $nuevo_minimo;
                }
                if (count($cambios) > 0) {
                    // Query builder de Eloquent: sólo estas columnas y updated_at, sin observers.
                    Article::where('user_id', $owner_id)->where('id', $article->id)->update($cambios);
                    $hubo_cambio = true;
                }

                if ($quiere_minimo && !is_null($address_id)) {
                    $deposito = DB::table('address_article')->where('article_id', $article->id)->where('address_id', $address_id)->lockForUpdate()->first();
                    if (!is_null($deposito) && !self::son_iguales($deposito->stock_min, $nuevo_minimo)) {
                        // Sólo el mínimo: el stock y el máximo del depósito no se tocan.
                        DB::table('address_article')->where('article_id', $article->id)->where('address_id', $address_id)->update(['stock_min' => $nuevo_minimo]);
                        $hubo_cambio = true;
                    }
                }

                return $hubo_cambio
                    ? self::sincronizar_sin_candado($owner_id, $article->id)
                    : self::filas_en_vivo($owner_id, $article->id);
            });
        });

        // Dentro del alcance de quien pidió: el acotado no ve la fila general ni otras sucursales.
        $ids_visibles = $consulta->addresses->pluck('id')->map(function ($id) { return (int) $id; })->all();
        $en_alerta = false;
        foreach ($filas as $fila) {
            if (is_null($fila['address_id']) ? !$consulta->restricted : in_array((int) $fila['address_id'], $ids_visibles, true)) {
                $en_alerta = true;
            }
        }

        return [
            'article_id'     => $article->id,
            'en_alerta'      => $en_alerta,
            'restringido'    => $acotado,
            'address_propio' => (int) $persona->address_id,
        ];
    }

    /**
     * Compara dos mínimos (número o null) sin que «5» y 5, o null y 0, se confundan.
     *
     * @param  mixed  $a
     * @param  mixed  $b
     * @return bool
     */
    protected static function son_iguales($a, $b)
    {
        if (is_null($a) || is_null($b)) {
            return is_null($a) && is_null($b);
        }

        return (float) $a === (float) $b;
    }

    /**
     * Forma segura de la fila del artículo para una persona acotada a una sucursal: las mismas
     * columnas que la lista, pero con el stock y el mínimo de SU sucursal en lugar de los globales,
     * y sin relaciones ni depósitos de otras sucursales (nada de fullModel).
     *
     * @param  int  $article_id
     * @param  int  $address_id  Sucursal de la persona.
     * @return \App\Models\Article
     */
    static function fila_segura($article_id, $address_id)
    {
        $article = Article::select(Article::columnas_sin_embedding())->findOrFail($article_id);
        $deposito = DB::table('address_article')->where('article_id', $article->id)->where('address_id', $address_id)->first();

        $article->stock = is_null($deposito) ? null : $deposito->amount;
        $article->stock_min = is_null($deposito) ? null : $deposito->stock_min;
        $article->stock_max = null;
        $article->setRelation('pivot', new Fluent([
            'address_id'        => (int) $address_id,
            'stock_address'     => $article->stock,
            'stock_min_address' => $article->stock_min,
        ]));

        return $article;
    }
}
