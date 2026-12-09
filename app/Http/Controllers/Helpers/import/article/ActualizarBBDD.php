<?php

namespace App\Http\Controllers\Helpers\import\article;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\CatalogoPorListaHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\article\ArticleProviderDiscountHelper;
use App\Models\ArticleDiscount;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeHelper;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\import\article\ArticleIndexCache;
use App\Http\Controllers\Helpers\import\article\motor\PreciosEnLote;
use App\Http\Controllers\Helpers\import\article\motor\RelacionesEnLote;
use App\Http\Controllers\Helpers\import\article\motor\StockEnLote;
use App\Http\Controllers\Stock\StockMovementController;
use App\Jobs\ProcessSyncArticleToTiendaNube;
use App\Models\Article;
use App\Models\ArticleImportResult;
use App\Models\ArticleProperty;
use App\Models\ArticlePropertyType;
use App\Models\ArticlePropertyValue;
use App\Models\ArticleUbication;
use App\Models\ArticleVariant;
use App\Models\ImportConflict;
use App\Models\ImportHistory;
use App\Models\PriceType;
use App\Services\TiendaNube\TiendaNubeSyncArticleService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ActualizarBBDD {

    /**
     * Columnas de `articles` a las que el UPDATE en bloque de existentes les escribe un null explícito
     * (borrado pedido por la celda en blanco con la opción de blanco encendida). El resto de las columnas
     * descarta los nulos: una celda vacía no pisa el valor.
     */
    const COLUMNAS_QUE_ACEPTAN_NULL = ['stock_min'];

    /**
     * @param array       $articulos_para_crear_CACHE
     * @param array       $articulos_para_actualizar_CACHE
     * @param mixed       $user
     * @param int         $auth_user_id
     * @param mixed       $codigos_proveedor_repetidos
     * @param string      $chunk_number
     * @param array       $provider_buffer
     * @param int|null    $import_history_id  ID del historial para trackear diffs de relaciones (rollback)
     * @param ProcessRow|null $process_row     instancia de ProcessRow del chunk, para leer get_conflictos() (prompt 02, grupo 229)
     * @param int|null    $article_import_result_id ID del chunk (ArticleImportResult), para asociar los conflictos persistidos
     */
    function __construct($articulos_para_crear_CACHE, $articulos_para_actualizar_CACHE, $user, $auth_user_id, $codigos_proveedor_repetidos, $chunk_number, $provider_buffer, $import_history_id = null, $process_row = null, $article_import_result_id = null) {

        $this->log('');
        $this->log('********* ActualizarBBDD ************');
        $this->log('');

        $this->log('articulos_para_crear_CACHE:');
        $this->log('Cantidad: '.count($articulos_para_crear_CACHE));

        if (config('app.APP_ENV') == 'local') {
            $this->log($articulos_para_crear_CACHE);
        }

        $this->log('articulos_para_actualizar_CACHE:');
        $this->log('Cantidad: '.count($articulos_para_actualizar_CACHE));

        if (config('app.APP_ENV') == 'local') {
            $this->log($articulos_para_actualizar_CACHE);
        }

        $this->user                                 = $user;
        $this->auth_user_id                         = $auth_user_id;
        $this->codigos_proveedor_repetidos          = $codigos_proveedor_repetidos;

        /*
         * BUG real (grupo 294, incidente Servian, hallado investigando el prompt 03):
         * el sufijo era time() -- resolucion de UN SEGUNDO. InitExcelImport reinicia
         * $chunk_number en 1 en CADA importacion (no es global al tenant), asi que dos
         * importaciones del mismo usuario que caen dentro del MISMO segundo (dos
         * imports seguidos, o incluso dos chunks de la misma corrida bajo carga)
         * terminaban con el MISMO chunk_number compuesto (ej. "1-1785529529").
         * set_articulos_creados_models() (linea ~1577) filtra articulos SOLO por
         * user_id + chunk_number, sin import_history_id -- con la colision, esa query
         * devuelve tambien articulos de la importacion VIEJA, y
         * get_article_model_from_cache() les asigna precio/stock de una fila que no
         * les corresponde. Reproducido de forma no determinista corriendo la misma
         * reimportacion varias veces seguidas: aparecian StockMovement en articulos
         * sin ninguna relacion con la fila que los origino. $import_history_id ya es
         * unico por importacion (clave primaria de la tabla), asi que sirve de sufijo
         * real; time() queda solo de fallback para el llamador (ninguno hoy) que no lo
         * provea.
         */
        $this->chunk_number                         = $chunk_number . '-' . (!is_null($import_history_id) ? $import_history_id : time());

        $this->provider_buffer                      = $provider_buffer;

        /*
         * ID del historial de importación para registrar diffs de relaciones.
         * Si es null, no se trackean relaciones (comportamiento silencioso).
         */
        $this->import_history_id                    = $import_history_id;

        /*
         * ProcessRow del chunk (para leer get_conflictos()) e id del chunk (ArticleImportResult),
         * usados por persistir_conflictos() al cerrar el lote. Ambos pueden ser null si el
         * caller no los provee (compatibilidad con instanciaciones previas al prompt 02).
         */
        $this->process_row                          = $process_row;
        $this->article_import_result_id             = $article_import_result_id;

        $this->articulos_para_crear_CACHE           = $articulos_para_crear_CACHE;
        $this->articulos_para_actualizar_CACHE      = $articulos_para_actualizar_CACHE;

        /*
         * Mapa article_id => referencia al array del cache de actualización.
         * Permite fusionar diffs de relaciones en updated_props antes de persistir el chunk.
         *
         * 🔴 Se vuelve a armar en guardar_articulos() DESPUÉS de
         * merge_articulos_para_actualizar_ultima_fila_gana(): ese merge reemplaza el array entero
         * y estas referencias quedaban apuntando a los elementos del array viejo (huérfanos), así
         * que los diffs de relaciones se fusionaban en un lugar que nadie leía. Ver
         * indexar_actualizados_por_id() y get_articulos_para_actualizar().
         */
        $this->indexar_actualizados_por_id();

        $this->articulos_creados_models = [];
        $this->articulos_actualizados_models = [];

        /*
         * Índice provider_code => [Article, ...] de los artículos creados en este chunk.
         * Se arma perezosamente en creados_con_provider_code() y se invalida cada vez que
         * set_articulos_creados_models() rehace la colección.
         */
        $this->creados_index_por_provider_code = null;

        /*
         * Claves "<provider_code>|<fila de origen>" de los desempates de CREACIÓN que ya se
         * reportaron en este chunk. get_article_model_from_cache() se llama hasta siete
         * veces por artículo del cache: sin esto, el mismo conflicto entraría siete veces.
         */
        $this->desempates_de_creacion_registrados = [];

        /*
         * Acumula los IDs de artículos creados cuyo bar_code o provider_code ya existía en la BD.
         * Se llena en guardar_articulos() después del INSERT y se expone vía getter.
         */
        $this->articulos_creados_con_codigo_repetido_ids = [];

        $this->stock_movement_ct = new StockMovementController(false);

        /*
         * Misión importacion-excel-motor-rapido (24/9/2026): el stock global y por depósito del
         * lote se acumula acá y se escribe en bloque al final de actualizar_stock() (ver
         * StockEnLote). Los casos que esa clase no cubre siguen yendo por $stock_movement_ct.
         */
        $this->stock_en_lote = new StockEnLote($this->user, $this->auth_user_id, $this->stock_movement_ct);

        $this->now = Carbon::now()->toDateTimeString();

        $this->observations = [];


        $this->set_price_types();

        $this->guardar_articulos();
    }

    function get_observations() {
        return $this->observations;
    }

    function iniciar() {
        $this->inicio = microtime(true);
    }

    function terminar($text) {

        $this->fin = microtime(true);
        $dur = $this->fin - $this->inicio;

        if ($dur > 0) {
            $proceso = [
                'name'          => $text,
                'duration'      => number_format($dur, 2, '.', ''),
            ];

            $this->observations[] = $proceso;
        }
    }

    function guardar_articulos() {
        $argumentos = func_get_args();
        return \App\Services\HistorialPreciosService::ejecutar(array_column($this->articulos_para_actualizar_CACHE, 'id'), $this->auth_user_id, 'importacion', function () use ($argumentos) {
            return call_user_func_array([$this, 'guardar_articulos_sin_historial'], $argumentos);
            // La importación también registra los cambios sólo de costo (los precios de venta no se
            // movieron, por ejemplo con precio manual): la oferta del proveedor se vincula a ese evento.
        }, ['record_cost_only_changes' => true]);
    }

    function guardar_articulos_sin_historial() {

        // Crear los artículos nuevos en la bbdd
        if (!empty($this->articulos_para_crear_CACHE)) {
            
            $this->iniciar();
            $this->log('Se van a crear ' . count($this->articulos_para_crear_CACHE) . ' articulos');
            // if (app()->environment('local')) { $this->log($this->articulos_para_crear_CACHE); }

            // $this->log('sql:');
            $sql = array_map(function ($art) {
                return collect($art)->except([
                    'price_types_data',
                    'discounts',
                    'surchages',
                    'stock_global',
                    'stock_addresses',
                    'variants_data',
                    'id',
                    'fake_id',
                    /* Flag en memoria de ProcessRow; no es columna de articles. */
                    'has_repeated_code_in_db',
                    /* Prompt 307: descuentos tagueados a un proveedor, se materializan aparte
                       vía ArticleProviderDiscountHelper::sync_provider_discounts(), no son
                       columnas de articles. */
                    'provider_discounts_to_tag',
                    'provider_discounts_to_tag_provider_id',
                ])->reject(function ($valor, $columna) {
                    /*
                     * 🔴 Los marcadores en memoria de ProcessRow se descartan por PREFIJO `__`, no
                     * por lista. Ninguno es columna de `articles`, y si uno llega al INSERT revienta
                     * con "Unknown column" y se cae **el lote entero** de la importación, no la fila.
                     *
                     * Estuvo como lista explícita (`__match_key`, `__fila_origen`) desde el prompt
                     * 03 del grupo 265, y esa lista es una trampa: el día que alguien agrega un
                     * marcador nuevo, el import se rompe y ningún test lo ve. Pasó exactamente eso —
                     * la misión `costo-bruto-por-condicion-fiscal` (20/8/2026) agregó
                     * `__back_out_aplicado` para hacer idempotente el back-out, y con la lista vieja
                     * toda importación que CREARA artículos con costo se caía: para cualquier cuenta
                     * Monotributista sin tocar nada, y para un Responsable Inscripto que tildara "los
                     * costos de esta planilla son brutos".
                     *
                     * Reproducido con un Excel real contra `empresa_testing_s1`:
                     *   PDOException: SQLSTATE[42S22]: Unknown column '__back_out_aplicado'
                     *   in 'field list' — ActualizarBBDD.php:264, job ProcessArticleChunk fallido.
                     *
                     * El camino de ACTUALIZACIÓN ya filtraba por prefijo (más abajo en este mismo
                     * archivo). Que los dos usen el mismo criterio es lo que evita que vuelva.
                     */
                    return strncmp($columna, '__', 2) === 0;
                })->merge([
                    'created_at' => $this->now,
                    'updated_at' => $this->now,
                    'chunk_number'  => $this->chunk_number,
                ])->toArray();
            }, $this->articulos_para_crear_CACHE);

            /*
             * Article::insert() arma la lista de columnas con la PRIMERA tupla y bindea el resto
             * contra esa lista: si una tupla tiene una clave de menos, MySQL responde 1136 y se
             * cae el lote entero, no la fila. Pasa de verdad cuando ProcessRow descarta un valor
             * numerico invalido (hace `continue` y la clave nunca entra en $data), que para un
             * UPDATE significa "no pisar" pero para un INSERT deja la tupla corta.
             * Se completan con null las claves ausentes: para un articulo nuevo, "sin valor" ES null.
             */
            if (!empty($sql)) {

                // Union de todas las claves presentes en cualquier tupla del batch.
                $columnas = [];
                foreach ($sql as $tupla) {
                    foreach ($tupla as $columna => $valor) {
                        $columnas[$columna] = true;
                    }
                }

                // Plantilla con todas las columnas en null, para completar las tuplas cortas.
                $plantilla = array_fill_keys(array_keys($columnas), null);

                // Cuenta de columnas faltantes detectadas, para el log de abajo (no lanza excepcion).
                $columnas_faltantes_detectadas = [];

                foreach ($sql as $i => $tupla) {

                    // Claves que le faltan a esta tupla respecto de la union completa.
                    $faltantes = array_diff(array_keys($plantilla), array_keys($tupla));

                    if (!empty($faltantes)) {
                        foreach ($faltantes as $columna_faltante) {
                            $columnas_faltantes_detectadas[$columna_faltante] = true;
                        }
                    }

                    /*
                     * IMPORTANTE: la plantilla va PRIMERO en el array_merge. Así los valores reales
                     * de $tupla pisan los null de la plantilla, y ademas todas las tuplas quedan con
                     * el MISMO orden de claves (el de $plantilla). Si se invirtiera el orden
                     * ($tupla + $plantilla, union de arrays de PHP), el conteo de columnas daria
                     * igual mismo pero cada tupla quedaria con su propio orden de claves: mismo
                     * numero de columnas, pero cada tupla les asigna sus valores a columnas
                     * distintas. Corrupcion de datos silenciosa, no error.
                     */
                    $sql[$i] = array_merge($plantilla, $tupla);
                }

                if (count($columnas_faltantes_detectadas) > 0) {
                    Log::warning('guardar_articulos: se completaron con null columnas ausentes en el batch de creacion', [
                        'columnas_faltantes' => array_keys($columnas_faltantes_detectadas),
                        'cantidad_tuplas'    => count($sql),
                    ]);
                }
            }

            // $this->log($sql);

            Article::insert($sql);

            $this->terminar(count($this->articulos_para_crear_CACHE).' Articulos insertados en bbdd');

            $this->set_articulos_creados_models();

            /*
             * Registrar IDs de artículos creados cuyo bar_code o provider_code ya existía en BD.
             * El flag has_repeated_code_in_db fue marcado por ProcessRow antes del INSERT.
             * Se usan bar_code y name para localizar el modelo recién creado en articulos_creados_models.
             */
            foreach ($this->articulos_para_crear_CACHE as $art) {
                if (empty($art['has_repeated_code_in_db'])) {
                    continue;
                }
                /* Buscar el modelo persistido por bar_code o name. */
                $found = null;
                if (!empty($art['bar_code'])) {
                    $found = $this->articulos_creados_models->first(function ($m) use ($art) {
                        return trim((string)$m->bar_code) === trim((string)$art['bar_code']);
                    });
                }
                if (!$found && !empty($art['name'])) {
                    $found = $this->articulos_creados_models->first(function ($m) use ($art) {
                        return trim((string)$m->name) === trim((string)$art['name']);
                    });
                }
                if ($found) {
                    $this->articulos_creados_con_codigo_repetido_ids[] = $found->id;
                }
            }

            /*
             * Persistir el indice compartido de articulos INMEDIATAMENTE, apenas los
             * articulos nuevos tienen su id real (recien seteado en set_articulos_creados_models()).
             *
             * Antes esto se hacia una sola vez al final del lote (actualizar_cache()). Si el
             * lote fallaba mas adelante (price_types, stock, variantes, etc.), los articulos ya
             * insertados en BD quedaban fuera del cache compartido, y el siguiente lote (en este
             * u otro worker) los volvia a crear por no encontrarlos en el indice. Ver prompt 03,
             * grupo 229.
             */
            $this->actualizar_cache_articulos_creados();
        }

        // Actualizar artículos existentes por lote con SQL crudo
        if (!empty($this->articulos_para_actualizar_CACHE)) {

            /*
                Varias filas del mismo chunk pueden generar múltiples entradas para el mismo article id
                (cada fila compara contra el estado en BD al inicio del chunk). El UPDATE armado abajo
                usa CASE id WHEN ... THEN ... acumulando un WHEN por fila: en SQL gana el PRIMER WHEN
                que coincide para cada id, no el último. Por eso hay que fusionar por id con regla
                "última fila gana" antes de construir el SQL.
            */
            $this->articulos_para_actualizar_CACHE = $this->merge_articulos_para_actualizar_ultima_fila_gana(
                $this->articulos_para_actualizar_CACHE
            );

            /*
             * El merge de arriba devuelve un array NUEVO: las referencias que armó el constructor
             * apuntaban al array viejo. Se reindexa para que los diffs de relaciones que registra
             * record_relation_diff() caigan en las entradas vivas (ver el comentario del constructor).
             */
            $this->indexar_actualizados_por_id();

            $this->set_articulos_actualizados_models();

            
            if (count($this->articulos_actualizados_models) > 0) {
                
                $this->iniciar();

                $this->log('Se van a actualizar ' . count($this->articulos_actualizados_models) . ' articulos');

                $table = (new Article)->getTable();
                $casesByColumn = [];
                $ids = [];

                $casesByColumn['updated_at'] = "`updated_at` = CASE `id`";

                foreach ($this->articulos_para_actualizar_CACHE as $row) {

                    $id = DB::getPdo()->quote($row['id']);
                    $ids[] = $row['id'];

                    // $this->log($row);

                    foreach ($row as $column => $value) {

                        if (
                            $column === 'id'
                            || $column === 'price_types_data'
                            || $column === 'discounts'
                            || $column === 'surchages'
                            || $column === 'stock_global'
                            || $column === 'stock_addresses'
                            || $column === 'variants_data'
                            /* Prompt 307: idem al bloque de creación, no son columnas de articles. */
                            || $column === 'provider_discounts_to_tag'
                            || $column === 'provider_discounts_to_tag_provider_id'
                            /* Excluir campos internos de tracking (prefijo __): __bar_code, __diff__X, etc. */
                            || strncmp($column, '__', 2) === 0

                            || (is_null($value) && !in_array($column, self::COLUMNAS_QUE_ACEPTAN_NULL, true))
                            || $value === ''
                        ) continue;

                        // Los nulos de las demás columnas ya se descartaron arriba (una celda vacía no pisa nada).
                        // Sólo las de COLUMNAS_QUE_ACEPTAN_NULL llegan acá con null: es un borrado explícito.
                        // (El sentinela con el que la misión `costo-bruto-por-condicion-fiscal` intentó limpiar
                        // una columna desde el import se descartó.)
                        $quotedValue = is_null($value) ? 'NULL' : DB::getPdo()->quote($value);

                        if (!isset($casesByColumn[$column])) {
                            $casesByColumn[$column] = "`$column` = CASE `id`";
                        }

                        $casesByColumn[$column] .= " WHEN $id THEN $quotedValue";

                    }

                    $casesByColumn['updated_at'] .= " WHEN $id THEN " . DB::getPdo()->quote($this->now);
                }

                foreach ($casesByColumn as $column => $case) {
                    $casesByColumn[$column] .= " ELSE `$column` END";
                }

                $updateSql = "UPDATE `{$table}` SET ";
                $sets = [];
                foreach ($casesByColumn as $column => $case) {
                    $sets[] = $case;
                }
                $updateSql .= implode(', ', $sets);
                $updateSql .= " WHERE `id` IN (" . implode(',', $ids) . ")";

                DB::statement($updateSql);

                $this->terminar(count($this->articulos_actualizados_models).' Articulos actualizados en bbdd'); 

            }

        }

        $this->log('');
        $this->log('');
        
        // 🔁 Actualizar Stock
        $this->actualizar_stock(true);
        $this->actualizar_stock(false);

        /*
         * Los dos recorridos de arriba sólo ACUMULAN los movimientos (StockEnLote::agregar_*);
         * acá se escriben todos en bloque, en el mismo orden en que se pidieron. Antes cada
         * movimiento pagaba 17–22 consultas adentro de StockMovementController::crear().
         */
        $this->iniciar();
        $this->stock_en_lote->volcar();
        $this->terminar('Stock en lote (escritura)');

        $this->log('Se actualizo stock');


        // 🔁 Asignar price_types (a nuevos y actualizados)
        \App\Services\HistorialPreciosService::capturar(array_merge(
            collect($this->articulos_creados_models)->pluck('id')->all(),
            collect($this->articulos_actualizados_models)->pluck('id')->all()
        ));
        $this->asignar_price_types();
        $this->log('Se asignaron price_types');

 
        // 🔁 Asignar descuentos (a nuevos y actualizados)
        // Legado: descuentos globales, sin proveedor (filas del import sin provider_id).
        $this->asignar_discounts_percentages();
        $this->asignar_discounts_amounts();
        // Prompt 307: descuentos tagueados al proveedor de la fila (import con provider_id),
        // vía el mismo helper que usa la compra (prompt 306).
        $this->asignar_discounts_tagueados_a_proveedor();
        $this->log('Se asignaron discounts');

 
        // 🔁 Asignar recargos (a nuevos y actualizados)
        $this->asignar_surchages_percentages();
        $this->asignar_surchages_amounts();
        $this->log('Se asignaron surchages');

        // 👉 Calcular precios finales para todos los artículos
        // $this->calcular_precios_finales(true);
        // $this->calcular_precios_finales(false);


        /* 
            Vuelvo a llamar para que se vuelvan a cargar los articulos creados y actualizados
            y se setee al precio final con los datos actualizados como el iva_id y los price_types
        */
        $this->set_articulos_actualizados_models();
        // $this->set_articulos_creados_models();

        /*
         * Los creados se leyeron ANTES de escribir sus listas, descuentos y recargos, así que sus
         * relaciones (si alguna quedó cargada) están viejas y las demás se cargarían perezosamente,
         * una consulta por artículo, adentro de setFinalPrice(). Se cargan acá, todas juntas y
         * frescas, con la misma lista de relaciones que usa la relectura de actualizados. El dato
         * es el mismo que traería el lazy load en ese momento: todo lo relacional ya está escrito.
         */
        if (count($this->articulos_creados_models) > 0) {
            $this->articulos_creados_models->load(PreciosEnLote::RELACIONES_A_PRECARGAR);
        }

        if (app()->environment('local')) { $this->log('Calculando precios finales'); }
        $this->set_precios_finales();


        $this->set_article_ubications();



        // Relaciono los articulos credos con el proveedor, el provider_code y el precio de este proveedor
        $this->set_articles_providers();



        $this->guardar_variantes_desde_cache_simple();



        $this->upsert_provider_relations($this->provider_buffer);


        $this->actualizar_cache();

        // Persistir en bloque los conflictos (ambiguos/placeholders/sin identificador) del chunk.
        $this->persistir_conflictos();

        $this->actualizar_tienda_nube();

    }

    /**
     * Relaciona cada artículo creado con su proveedor en `article_provider` (provider_code y
     * costo), en UNA sentencia para todo el lote.
     *
     * Antes hacía attach() a ciegas por artículo: con el índice único uniq_article_provider
     * (article_id, provider_id) que agrega la migración de dedupe del pivot, un segundo attach()
     * sobre el mismo par tira "Integrity constraint violation". Después pasó a
     * syncWithoutDetaching() por artículo (dos consultas cada uno). Ahora es un upsert multi-fila
     * sobre ese mismo índice, con el mismo resultado: inserta si no existe, actualiza
     * provider_code/cost/updated_at si ya existe, nunca toca las demás relaciones del artículo, y
     * llamarlo dos veces no duplica ni lanza. Sólo depende de articulos_creados_models y de
     * observations (hay tests que lo llaman sobre una instancia sin constructor).
     *
     * @return void
     */
    function set_articles_providers() {

        $this->iniciar();

        RelacionesEnLote::vincular_proveedores_de_creados($this->articulos_creados_models);

        $this->terminar('set articles_providers');

    }

    /**
     * Adjunta todas las ubicaciones del comercio a cada artículo creado
     * (`article_article_ubication`), en UN INSERT multi-fila en vez de un attach() por
     * ubicación por artículo (ArticleUbicationsHelper::init_ubications()).
     *
     * @return void
     */
    function set_article_ubications() {

        $ubications = ArticleUbication::where('user_id', $this->user->id)
                                        ->get();

        if (count($ubications) == 0) {
            return;
        }

        $this->iniciar();

        RelacionesEnLote::vincular_ubicaciones($this->articulos_creados_models, $ubications);

        $this->terminar('set article_ubications');

    }

    function actualizar_tienda_nube() {
        
        if (config('app.USA_TIENDA_NUBE')) {

            $this->log('Entra a actualizar tienda nube');

            foreach ($this->articulos_creados_models as $article) {
                TiendaNubeSyncArticleService::add_article_to_sync($article);
                // TiendaNubeSyncArticleService::add_article_to_sync($model);
                // dispatch(new ProcessSyncArticleToTiendaNube($article));
            }

            foreach ($this->articulos_actualizados_models as $article) {
                TiendaNubeSyncArticleService::add_article_to_sync($article);
                // dispatch(new ProcessSyncArticleToTiendaNube($article));
            }
        }
    }

    function asignar_discounts_percentages() {

        // $this->log('asignar_discounts_percentages');

        $insertData = [];

        $this->iniciar();

        foreach ($this->articulos_para_crear_CACHE as $article_cache) {

            if (
                !isset($article_cache['discounts'])
                || empty($article_cache['discounts'])
            ) continue;

            // $this->log('Descuentos del articulo para crear:');
            // $this->log($article_cache['discounts']);

            $article_model = $this->get_article_model_from_cache($article_cache);

            if (!$article_model) continue;

            $article_id = $article_model->id;

            $insertData = $this->get_discounts_surchages_insert_data('discounts', $article_id, $article_cache, $insertData, '%');

            $this->log('Se guardaron descuentos para article id '.$article_id);

        }

        $this->terminar('Descuentos percentage articulos para crear');



        $this->iniciar();
        $articles_id_para_eliminarles_descuentos = [];

        foreach ($this->articulos_para_actualizar_CACHE as $article_cache) {

            if (
                !isset($article_cache['discounts'])
                || empty($article_cache['discounts'])
            ) continue;

            // $this->log('Descuentos del articulo para actualizar id '.$article_cache['id'].':');
            // $this->log($article_cache['discounts']);

            $article_model = $this->articulos_actualizados_models[$article_cache['id']] ?? null;

            if (!$article_model) continue;

            $article_id = $article_model->id;

            // Solo eliminar % cuando hay diff de ese tipo; si cambió solo el monto, los % se preservan.
            if ($this->cache_has_diff_of_type($article_cache, 'discounts', '%')) {
                $articles_id_para_eliminarles_descuentos[] = $article_id;
            }

            $insertData = $this->get_discounts_surchages_insert_data('discounts', $article_id, $article_cache, $insertData, '%');

        }

        /*
         * Estado previo en DB antes del DELETE, para el rollback: un solo SELECT para todos los
         * artículos del lote (antes era uno por artículo).
         */
        $this->track_discounts_or_surchages_en_lote(
            $articles_id_para_eliminarles_descuentos,
            'discounts',
            'discounts_percent',
            'article_discounts',
            'percentage'
        );

        DB::table('article_discounts')
            ->whereIn('article_id', $articles_id_para_eliminarles_descuentos)
            ->whereNotNull('percentage')
            ->delete();

        // $this->log('Se eliminaron descuentos con percentage de '.count($articles_id_para_eliminarles_descuentos).' articulos');

        if (!empty($insertData)) {
            // $this->log('insertData:');
            // $this->log($insertData);

            DB::table('article_discounts')->insert($insertData);

        }
        $this->terminar('Descuentos percentage articulos para actualizar');
    }

    function asignar_discounts_amounts() {

        $insertData = [];
        $this->iniciar();

        foreach ($this->articulos_para_crear_CACHE as $article_cache) {

            if (
                !isset($article_cache['discounts'])
                || empty($article_cache['discounts'])
            ) continue;

            $article_model = $this->get_article_model_from_cache($article_cache);

            if (!$article_model) continue;

            $article_id = $article_model->id;

            $insertData = $this->get_discounts_surchages_insert_data('discounts', $article_id, $article_cache, $insertData, 'amount');
            
        }

        $this->terminar('Descuentos montos articulos para crear');

        $articles_id_para_eliminarles_descuentos = [];
        $this->iniciar();

        foreach ($this->articulos_para_actualizar_CACHE as $article_cache) {

            if (
                !isset($article_cache['discounts'])
                || empty($article_cache['discounts'])
            ) continue;

            $article_model = $this->articulos_actualizados_models[$article_cache['id']] ?? null;

            if (!$article_model) continue;

            $article_id = $article_model->id;

            // Solo eliminar amount cuando hay diff de ese tipo; si cambió solo el %, los montos se preservan.
            if ($this->cache_has_diff_of_type($article_cache, 'discounts', 'amount')) {
                $articles_id_para_eliminarles_descuentos[] = $article_id;
            }

            $insertData = $this->get_discounts_surchages_insert_data('discounts', $article_id, $article_cache, $insertData, 'amount');

        }

        // Estado previo (un SELECT por lote) antes del DELETE, para el rollback.
        $this->track_discounts_or_surchages_en_lote(
            $articles_id_para_eliminarles_descuentos,
            'discounts',
            'discounts_amount',
            'article_discounts',
            'amount'
        );

        DB::table('article_discounts')
            ->whereIn('article_id', $articles_id_para_eliminarles_descuentos)
            ->whereNotNull('amount')
            ->delete();

        if (!empty($insertData)) {
            DB::table('article_discounts')->insert($insertData);
        }
        $this->terminar('Descuentos montos articulos para actualizar');
    }

    /**
     * Prompt 307: materializa (overwrite) los descuentos "tagueados" a un proveedor que
     * ProcessRow::get_provider_discounts_to_tag() calculó para las filas del import que sí
     * tienen `provider_id` (columna 'discounts' legado queda reservada para imports sin
     * proveedor asociado, ver asignar_discounts_percentages()/asignar_discounts_amounts()).
     *
     * Reusa ArticleProviderDiscountHelper::sync_provider_discounts() (mismo helper que usa
     * NewProviderOrderHelper para las compras, prompt 306): borra los article_discounts
     * tagueados previos (de cualquier proveedor) y crea los nuevos, dejando intactos los
     * descuentos manuales (provider_id null).
     *
     * Se recorre artículo por artículo (no hay bulk-insert acá) porque sync_provider_discounts
     * ya resuelve el delete+insert por artículo; el volumen esperado por chunk es acotado.
     *
     * Mision `descuentos-proveedor-en-import` (5/9/2026): el barrido y el origen ya NO se deciden
     * aca. Los decide ProcessRow, que es el unico que sabe si los descuentos salieron de la
     * planilla (barrido total, origen `import`) o del estandar del proveedor (barrido acotado al
     * proveedor anterior, origen `ficha_proveedor`).
     */
    function asignar_discounts_tagueados_a_proveedor() {

        $this->iniciar();

        // Artículos nuevos de este chunk que traen descuentos tagueados a un proveedor.
        foreach ($this->articulos_para_crear_CACHE as $article_cache) {

            if (!$this->trae_discounts_tagueados($article_cache)) continue;

            $article_model = $this->get_article_model_from_cache($article_cache);

            if (!$article_model) continue;

            $this->materializar_discounts_tagueados($article_model, $article_cache);
        }

        // Artículos ya existentes actualizados en este chunk, idem.
        foreach ($this->articulos_para_actualizar_CACHE as $article_cache) {

            if (!$this->trae_discounts_tagueados($article_cache)) continue;

            $article_model = $this->articulos_actualizados_models[$article_cache['id']] ?? null;

            if (!$article_model) continue;

            $this->materializar_discounts_tagueados($article_model, $article_cache);
        }

        $this->terminar('Descuentos tagueados a proveedor (import)');
    }

    /**
     * Si la entrada del cache trae la decisión de descuentos tagueados que armó ProcessRow.
     *
     * 🔴 Se aceptan las DOS claves. La actual es `__provider_discounts_to_tag`: lleva el prefijo de
     * marcador interno, que es lo que la mantiene fuera del INSERT/UPDATE (se descarta por prefijo
     * en los dos caminos de guardar_articulos()) y fuera del "detalle del lote" que ve el comercio,
     * donde el array de artículos actualizados se serializa ENTERO al pivot `updated_props`.
     *
     * La vieja, sin prefijo, es la del prompt 307 y hoy NO la escribe nadie: ProcessRow la borra
     * (set_discounts_de_la_fila()) y nunca la vuelve a poner. Aceptarla es una guarda defensiva,
     * por si alguien instancia estas clases desde otro camino con un cache armado a la vieja — NO
     * es compatibilidad con chunks encolados antes del deploy, y esa premisa, que decía este mismo
     * comentario hasta el 5/9/2026, es falsa y está medida: ProcessArticleChunk::__construct()
     * recibe el path del CSV y escalares, ninguna fila procesada, y su handle() instancia
     * ArticleImport, que crea ProcessRow y ActualizarBBDD en la MISMA ejecución. El cache nunca
     * cruza la cola.
     *
     * @param  array $article_cache
     * @return bool
     */
    protected function trae_discounts_tagueados($article_cache) {

        return isset($article_cache['__provider_discounts_to_tag'])
                || isset($article_cache['provider_discounts_to_tag']);
    }

    /**
     * Materializa los descuentos tagueados de UN artículo, con el barrido y el origen que decidió
     * ProcessRow::get_provider_discounts_to_tag().
     *
     *   - barrido 'total'   -> la planilla trajo los descuentos y es la fuente completa de la
     *                          verdad para esta fila: se barre todo lo tagueado y se crea lo nuevo
     *                          (semántica de siempre, prompt 307).
     *   - barrido 'acotado' -> los descuentos salieron del estándar del proveedor, no de la
     *                          planilla: se barre SOLO lo tagueado al proveedor ANTERIOR (todo) y
     *                          lo del NUEVO que sea `ficha_proveedor` y no esté editado a mano
     *                          (nada más). Los tagueados de otros proveedores (una bonificación
     *                          negociada en una compra real, por ejemplo) no son de esta operación
     *                          para borrarlos.
     *
     * 🔴 LA ASIMETRÍA ENTRE EL PROVEEDOR ANTERIOR Y EL NUEVO ES A PROPÓSITO, no un descuido:
     *
     *   - Del ANTERIOR se borra TODO lo tagueado, sin mirar el origen. El artículo dejó de ser de
     *     ese proveedor: ni su estándar de ficha ni la bonificación que se le negoció en una compra
     *     tienen por qué seguir descontándole el costo. Es exactamente lo que hace la ficha en
     *     ArticleProviderDiscountHelper::aplicar_al_asignar_proveedor().
     *
     *   - Del NUEVO se borra SOLO lo de origen `ficha_proveedor` que no esté editado a mano. Eso
     *     saca el estándar viejo de ficha cuando el proveedor cambió su bonificación (de 25% a 20%:
     *     si no se borrara, quedarían los dos) y deja intactas las bonificaciones de compra de B
     *     (`origen = compra`), las que trajo un import (`import`), las manuales del mismo B y las
     *     de ficha que el comercio editó a mano. Borrarlas sería destruir la bonificación que el
     *     comercio negoció de verdad con el proveedor al que el artículo justamente pasa.
     *
     *   - Lo que evita DUPLICAR el estándar —el defecto real: artículo del proveedor A que pasa a
     *     B, con B ya teniendo su 25% materializado en ese artículo, quedaba con 25% + 25% en
     *     cascada, factor 0,5625 en vez de 0,75, y sobre ese costo se calculan todos los precios de
     *     venta— no es el borrado sino el filtro de
     *     sacar_porcentajes_que_el_articulo_ya_tiene(), que corre después. El borrado no alcanza
     *     porque no llega a las filas de `origen` NULL, que en cualquier base con historia son
     *     todas las tagueadas anteriores a la migración de la columna. Ver ese método.
     *
     * 🔴 El borrado del NUEVO va con query propia y no con
     * ArticleProviderDiscountHelper::delete_tagged_discounts(): ese helper no filtra por origen y
     * está fuera del alcance de esta misión. Que el filtro viva acá es lo correcto igual — el
     * criterio "solo el estándar de ficha" es de esta operación del import, no del helper.
     *
     * 🔴 Deja la relación `article_discounts` descargada. `set_precios_finales()` corre después y
     * lee esa relación (ArticlePricesHelper::aplicar_descuentos); Eloquent cachea las relaciones ya
     * cargadas, así que sin esto el costo se podría recalcular con los descuentos de ANTES, sin
     * ninguna excepción de por medio, y guardarse como si estuviera bien. Es la clase de error del
     * 31/8/2026 y el que desincroniza es el que refresca.
     *
     * @param  \App\Models\Article $article_model
     * @param  array               $article_cache
     * @return void
     */
    protected function materializar_discounts_tagueados($article_model, $article_cache) {

        $descriptor = isset($article_cache['__provider_discounts_to_tag'])
                        ? $article_cache['__provider_discounts_to_tag']
                        : $article_cache['provider_discounts_to_tag'];

        /*
         * Un cache armado a la vieja (forma del prompt 307) trae la lista de items pelada, sin
         * descriptor, y el proveedor en la clave suelta de al lado. En ese caso valen los defaults
         * de entonces: barrido total y origen `import`.
         *
         * 🔴 Es una guarda defensiva, por si alguien reusa estas clases desde otro camino — no una
         * compatibilidad con chunks encolados antes del deploy. Esa premisa es falsa y está medida:
         * el cache no cruza la cola (ver la nota de trae_discounts_tagueados()). Se deja porque es
         * inerte y sacarla es más riesgo que beneficio, pero nadie tiene que construir sobre la
         * idea de que existe un camino que llega hasta acá con la forma vieja.
         */
        $es_descriptor = is_array($descriptor) && array_key_exists('items', $descriptor);

        $provider_id = ($es_descriptor && isset($descriptor['provider_id']))
                        ? $descriptor['provider_id']
                        : (isset($article_cache['provider_discounts_to_tag_provider_id'])
                            ? $article_cache['provider_discounts_to_tag_provider_id']
                            : null);

        if (is_null($provider_id)) return;

        $items = $es_descriptor ? $descriptor['items'] : $descriptor;

        $origen = ($es_descriptor && isset($descriptor['origen']))
                    ? $descriptor['origen']
                    : ArticleDiscount::ORIGEN_IMPORT;

        $barrido = ($es_descriptor && isset($descriptor['barrido']))
                    ? $descriptor['barrido']
                    : 'total';

        if ($barrido === 'acotado') {

            $provider_id_anterior = ($es_descriptor && isset($descriptor['provider_id_anterior']))
                                        ? $descriptor['provider_id_anterior']
                                        : null;

            /* Sin proveedor anterior no se borra por ese lado: el artículo no tenía proveedor (o
               está naciendo en esta importación), así que no hay descuentos suyos que reemplazar. */
            if (!is_null($provider_id_anterior)) {
                ArticleProviderDiscountHelper::delete_tagged_discounts($article_model, $provider_id_anterior);
            }

            /* Y del proveedor NUEVO, SOLO su estándar de ficha SIN editar: es lo único que esta
               operación va a volver a crear tal cual, así que es lo único que puede duplicarse.
               Todo lo demás que el artículo tenga tagueado a ese proveedor —la bonificación de una
               compra real, lo que trajo un import, lo cargado a mano— se queda. Ver la nota del
               encabezado.

               🔴 Y `editado_a_mano` se respeta, igual que la propagación desde la ficha
               (ArticleProviderDiscountHelper::propagar_a_articulos(), que solo pisa las editadas
               con el tilde explícito del usuario). El import no tiene por qué ser más destructivo
               que ella: un comercio que le bajó a mano el 25% de ficha a 18% para un artículo
               puntual no puede perderlo porque alguien reimportó la lista. Con el filtro de
               duplicados de abajo, la fila editada que sobrevive tampoco se duplica. */
            ArticleDiscount::where('article_id', $article_model->id)
                                ->where('provider_id', $provider_id)
                                ->where('origen', ArticleDiscount::ORIGEN_FICHA_PROVEEDOR)
                                ->where(function ($query) {
                                    $query->whereNull('editado_a_mano')
                                            ->orWhere('editado_a_mano', 0);
                                })
                                ->delete();

            $items = $this->sacar_porcentajes_que_el_articulo_ya_tiene($article_model, $provider_id, $items);

            ArticleProviderDiscountHelper::create_tagged_discounts($article_model, $provider_id, $items, 0, $origen);

        } elseif ($barrido === 'porcentajes_del_proveedor') {
            // El bloque lateral solo reemplaza porcentajes del proveedor de la fila.
            DB::transaction(function () use ($article_model, $provider_id, $items, $origen) {
                ArticleDiscount::where('article_id', $article_model->id)
                    ->where('provider_id', $provider_id)
                    ->whereNotNull('percentage')
                    ->whereNull('amount')
                    ->delete();
                ArticleProviderDiscountHelper::create_tagged_discounts($article_model, $provider_id, $items, 0, $origen);
            });
        } else {
            ArticleProviderDiscountHelper::sync_provider_discounts($article_model, $provider_id, $items, $origen);
        }

        $article_model->unsetRelation('article_discounts');
    }

    /**
     * Saca de los items del estándar los porcentajes que el artículo YA tiene tagueados a ESE MISMO
     * proveedor después del borrado. Devuelve la lista filtrada.
     *
     * 🔴 POR QUÉ EXISTE, porque no es una optimización: sin esto la acumulación vuelve por la
     * ventana con las filas de `origen` NULL. El borrado de arriba filtra
     * `origen = ficha_proveedor`, y la migración que agregó la columna
     * (2026_09_04_190000_add_origen_to_article_discounts_table) dejó a propósito en NULL a TODAS las
     * tagueadas anteriores —solo backfilleó `manual` a las de `provider_id` null—, así que en
     * cualquier base con historia hay descuentos tagueados sin origen. Artículo del proveedor A que
     * ya tenía un 25% tagueado a B con `origen` NULL (una compra a B previa a la migración),
     * importado con proveedor fijo B: se borra todo lo de A, el borrado por `origen` no machea nada,
     * se crea el estándar de B y el artículo queda con 25% + 25% en cascada — factor 0,5625 en vez
     * de 0,75, y sobre ese costo se calculan todos los precios de venta. Es exactamente el defecto
     * que esta misión vino a arreglar.
     *
     * 🔴 Y SE FILTRA LO QUE SE VA A CREAR, NO SE AMPLÍA EL BORRADO A `origen` NULL. Una fila de
     * origen desconocido no se puede reponer, y la regla del sistema es explícita en
     * ArticleProviderDiscountHelper::gobernado_por_la_ficha(): origen null no lo gobierna la ficha,
     * o sea no se toca. Filtrar no destruye nada, es idempotente y cubre de una sola vez las filas
     * de `origen` NULL, las de compra, las de import y las editadas a mano que sobrevivieron.
     *
     * El descuento de cada porcentaje se consume DE A UNO (multiconjunto, no set): un proveedor con
     * estándar [25, 25] sobre un artículo que ya tiene un solo 25% tagueado tiene que quedar con
     * dos, no con uno. Se comparan con ArticleProviderDiscountHelper::normalizar_porcentaje(), que
     * es la precisión real de la columna (decimal(10,2)) y evita que "25", 25.0 y "25.00" cuenten
     * como distintos.
     *
     * Los items que no traen porcentaje (un monto) pasan derecho: el barrido acotado hoy solo
     * materializa porcentajes del estándar, pero la guarda deja el método honesto si mañana no.
     *
     * @param  \App\Models\Article $article_model
     * @param  int                 $provider_id
     * @param  array               $items
     * @return array
     */
    protected function sacar_porcentajes_que_el_articulo_ya_tiene($article_model, $provider_id, $items) {

        if (empty($items)) return $items;

        $ya_tiene = [];

        $existentes = ArticleDiscount::where('article_id', $article_model->id)
                                        ->where('provider_id', $provider_id)
                                        ->whereNotNull('percentage')
                                        ->pluck('percentage');

        foreach ($existentes as $percentage) {

            $normalizado = ArticleProviderDiscountHelper::normalizar_porcentaje($percentage);

            if (is_null($normalizado)) continue;

            $ya_tiene[] = $normalizado;
        }

        if (empty($ya_tiene)) return $items;

        $filtrados = [];

        foreach ($items as $item) {

            $item_array = (array) $item;

            $percentage = isset($item_array['percentage']) ? $item_array['percentage'] : null;

            $normalizado = ArticleProviderDiscountHelper::normalizar_porcentaje($percentage);

            if (is_null($normalizado)) {
                $filtrados[] = $item;
                continue;
            }

            $posicion = array_search($normalizado, $ya_tiene, true);

            if ($posicion === false) {
                $filtrados[] = $item;
                continue;
            }

            // Consumido: si el estándar repite el porcentaje, la segunda vuelta ya no lo encuentra
            // y esa segunda fila sí se crea.
            unset($ya_tiene[$posicion]);
        }

        return $filtrados;
    }

    function asignar_surchages_percentages() {

        $insertData = [];
        $this->iniciar();
        foreach ($this->articulos_para_crear_CACHE as $article_cache) {

            if (
                !isset($article_cache['surchages'])
                || empty($article_cache['surchages'])
            ) continue;

            // $this->log('Descuentos del articulo para crear:');
            // $this->log($article_cache['surchages']);

            $article_model = $this->get_article_model_from_cache($article_cache);

            if (!$article_model) continue;

            $article_id = $article_model->id;

            $insertData = $this->get_discounts_surchages_insert_data('surchages', $article_id, $article_cache, $insertData, '%');
            
        }

        $this->terminar('Recargos porcentaje articulos para crear');


        $this->iniciar();
        $articles_id_para_eliminarles_descuentos = [];

        foreach ($this->articulos_para_actualizar_CACHE as $article_cache) {

            if (
                !isset($article_cache['surchages'])
                || empty($article_cache['surchages'])
            ) continue;

            // $this->log('Descuentos del articulo para actualizar id '.$article_cache['id'].':');
            // $this->log($article_cache['surchages']);

            $article_model = $this->articulos_actualizados_models[$article_cache['id']] ?? null;

            if (!$article_model) continue;

            $article_id = $article_model->id;

            // Solo eliminar % cuando hay diff de ese tipo; si cambió solo el monto, los % se preservan.
            if ($this->cache_has_diff_of_type($article_cache, 'surchages', '%')) {
                $articles_id_para_eliminarles_descuentos[] = $article_id;
            }

            $insertData = $this->get_discounts_surchages_insert_data('surchages', $article_id, $article_cache, $insertData, '%');

        }

        // Estado previo (un SELECT por lote) antes del DELETE, para el rollback.
        $this->track_discounts_or_surchages_en_lote(
            $articles_id_para_eliminarles_descuentos,
            'surchages',
            'surchages_percent',
            'article_surchages',
            'percentage'
        );

        DB::table('article_surchages')
            ->whereIn('article_id', $articles_id_para_eliminarles_descuentos)
            ->whereNotNull('percentage')
            ->delete();

        // $this->log('Se eliminaron recargos con percentage de '.count($articles_id_para_eliminarles_descuentos).' articulos');

        if (!empty($insertData)) {
            DB::table('article_surchages')->insert($insertData);
        }
        $this->terminar('Recargos porcentaje articulos para actualizar');
    }

    function asignar_surchages_amounts() {

        $this->iniciar();
        $insertData = [];

        foreach ($this->articulos_para_crear_CACHE as $article_cache) {

            if (
                !isset($article_cache['surchages'])
                || empty($article_cache['surchages'])
            ) continue;

            $article_model = $this->get_article_model_from_cache($article_cache);

            if (!$article_model) continue;

            $article_id = $article_model->id;

            $insertData = $this->get_discounts_surchages_insert_data('surchages', $article_id, $article_cache, $insertData, 'amount');
            
        }


        $this->terminar('Recargos montos articulos para crear');

        $articles_id_para_eliminarles_descuentos = [];

        foreach ($this->articulos_para_actualizar_CACHE as $article_cache) {

            if (
                !isset($article_cache['surchages'])
                || empty($article_cache['surchages'])
            ) continue;

            $article_model = $this->articulos_actualizados_models[$article_cache['id']] ?? null;

            if (!$article_model) continue;

            $article_id = $article_model->id;

            // Solo eliminar amount cuando hay diff de ese tipo; si cambió solo el %, los montos se preservan.
            if ($this->cache_has_diff_of_type($article_cache, 'surchages', 'amount')) {
                $articles_id_para_eliminarles_descuentos[] = $article_id;
            }

            $insertData = $this->get_discounts_surchages_insert_data('surchages', $article_id, $article_cache, $insertData, 'amount');

        }

        // Estado previo (un SELECT por lote) antes del DELETE, para el rollback.
        $this->track_discounts_or_surchages_en_lote(
            $articles_id_para_eliminarles_descuentos,
            'surchages',
            'surchages_amount',
            'article_surchages',
            'amount'
        );

        DB::table('article_surchages')
            ->whereIn('article_id', $articles_id_para_eliminarles_descuentos)
            ->whereNotNull('amount')
            ->delete();

        if (!empty($insertData)) {
            DB::table('article_surchages')->insert($insertData);
        }
        $this->terminar('Recargos montos articulos para actualizar');
    }

    /**
     * Indica si el array de diffs para una relación contiene al menos una entrada del tipo indicado.
     * Evita eliminar registros de un tipo (%, amount) cuando el diff no incluye cambios de ese tipo.
     *
     * @param array $article_cache fila del cache del artículo
     * @param string $relation 'discounts' o 'surchages'
     * @param string $diff_type '%' o 'amount'
     * @return bool
     */
    protected function cache_has_diff_of_type(array $article_cache, string $relation, string $diff_type): bool
    {
        if (empty($article_cache[$relation]) || !is_array($article_cache[$relation])) {
            return false;
        }

        foreach ($article_cache[$relation] as $diff_entry) {
            if (isset($diff_entry['type']) && $diff_entry['type'] === $diff_type) {
                return true;
            }
        }

        return false;
    }

    function get_discounts_surchages_insert_data($relation, $article_id, $article_cache, $insertData, $discount_type = '%') {

        $check_final_flag = $relation == 'surchages' ? true : false;

        foreach ($article_cache[$relation] as $discount) {

            if (

                $discount_type == '%'
                && $discount['type'] == '%'
                && is_array($discount['__diff__'.$relation.'_percent'])

            ) {

                foreach ($discount['__diff__'.$relation.'_percent']['new'] as $new_percentage) {
                    
                    // $this->log('Argegando recargo de '.$new_percentage.'%  para article id: '.$article_id);
                   
                    $insertData[] = $this->get_insert_data($article_id, $new_percentage, 'percentage', $check_final_flag);
                }

            } else if (

                $discount_type == 'amount'
                && $discount['type'] == 'amount'
                && is_array($discount['__diff__'.$relation.'_amount'])

            ) {

                foreach ($discount['__diff__'.$relation.'_amount']['new'] as $new_amount) {
                    
                    // $this->log('Argegando recargo de '.$new_amount.'  para article id: '.$article_id);
                    $insertData[] = $this->get_insert_data($article_id, $new_amount, 'amount', $check_final_flag);

                    // $insertData[] = [
                    //     'article_id' => $article_id,
                    //     'amount'     => $new_amount,
                    //     'created_at' => $this->now,
                    //     'updated_at' => $this->now,
                    // ];
                }

            }

        }

        return $insertData;
    }

    function get_insert_data($article_id, $value, $key, $check_final_flag) {

        // $this->log('get_insert_data:');
        // $this->log('check_final_flag: '.$check_final_flag);

        if ($check_final_flag) {

            // $this->log('value: ');
            // $this->log($value);

            // $this->log('is_array: '.is_array($value));

            $final_flag = $value['final'];
            $value = trim($value['value']);
        } else {

            $value = trim($value);
        }

        if ($value === '') {
            return;
        }


        $insertData = [
            'article_id' => $article_id,
            'percentage' => $key == 'percentage' ? (float)$value : null,
            'amount'     => $key == 'amount' ? (float)$value : null,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if ($check_final_flag) {
            $insertData['luego_del_precio_final'] = $final_flag ? 1 : 0;
        }

        return $insertData;
        
    }


    function actualizar_stock(bool $creados) {
        if ($creados) {

            $this->iniciar();
            foreach ($this->articulos_para_crear_CACHE as $article_cache) {

                if (
                    empty($article_cache['stock_global'])
                    && empty($article_cache['stock_addresses'])
                ) continue;

                $article_model = $this->get_article_model_from_cache($article_cache);

                if (!$article_model) continue;

                if (!empty($article_cache['stock_global'])) {
                    // $this->log('Set stock global de '.$article_model->name);
                    $this->guardar_stock_movement_global($article_model, $article_cache['stock_global']);
                }

                // Puede venir además del global (stock_actual con el mínimo de una sucursal a vaciar): los dos van.
                if (!empty($article_cache['stock_addresses'])) {
                    // $this->log('Act stock por direcciones de '.$article_model->name);
                    $this->guardar_stock_movement_addresses($article_model, $article_cache['stock_addresses']);
                }

            }

            $this->terminar('Stock de articulos creados');
        } else {

            $this->iniciar();
            foreach ($this->articulos_para_actualizar_CACHE as $article_cache) {

                if (
                    empty($article_cache['stock_global'])
                    && empty($article_cache['stock_addresses'])
                ) continue;


                $article = $this->articulos_actualizados_models[$article_cache['id']] ?? null;

                if (!$article) continue;

                if (!empty($article_cache['stock_global'])) {
                    $this->log('Act stock global de '.$article->name);

                    /*
                     * Desde el prompt 04 (grupo 229), 'new' pasó a ser el stock
                     * RESULTANTE (no el delta): guardar_stock_movement_global()
                     * espera el delta (CheckGlobalStock hace $article->stock += $amount),
                     * así que leemos 'delta' explícitamente.
                     */
                    $diff = $article_cache['stock_global']['__diff__stock'];
                    $amount = isset($diff['delta']) ? $diff['delta'] : null;

                    /*
                     * Compatibilidad: diffs viejos (pre-prompt 229/04), por ejemplo
                     * lotes ya encolados al momento del deploy, no tienen 'delta' y
                     * guardaban el delta directamente en 'new'.
                     */
                    if (is_null($amount) && isset($diff['new'])) {
                        $amount = $diff['new'];
                    }

                    // Objetivo (stock resultante esperado), para recalcular el
                    // movimiento de forma idempotente dentro de guardar_stock_movement_global().
                    $target_stock = isset($diff['new']) ? (float)$diff['new'] : null;

                    if (!is_null($amount) && (float)$amount != 0.0) {
                        $this->guardar_stock_movement_global($article, $amount, $target_stock);
                    }
                }

                // Puede venir además del global (stock_actual con el mínimo de una sucursal a vaciar): los dos van.
                if (!empty($article_cache['stock_addresses'])) {
                    $this->log('Act stock por direcciones de '.$article->name);
                    $this->guardar_stock_movement_addresses($article, $article_cache['stock_addresses']);
                }
                
            }
            $this->terminar('Stock de articulos actualizados');
        }
    }

    function guardar_stock_movement_variant($article, $variant) {

        $data = [];

        $data['concepto_stock_movement_name'] = 'Importacion de excel';

        $data['model_id'] = $article->id;
        $data['amount'] = $variant->stock;
        $data['article_variant_id'] = $variant->id;

        // $this->log('Stock para variante '.$variant->variant_description.' de '.$variant->stock);

        $this->stock_movement_ct->crear($data, true, $this->user, $this->auth_user_id);
    }

    /**
     * Crea el movimiento de stock global de un artículo importado.
     *
     * @param Article    $article      artículo a mover
     * @param float      $amount       delta a aplicar (puede ser recalculado si se pasa $target_stock)
     * @param float|null $target_stock stock RESULTANTE esperado (solo se usa en el flujo de
     *                                  actualización, viene de __diff__stock.new). Si viene, se
     *                                  recalcula el delta contra el stock real del artículo en
     *                                  este momento en vez de usar el delta calculado cuando se
     *                                  procesó la fila del Excel, para que el movimiento sea
     *                                  idempotente: si dos filas del mismo lote apuntan al mismo
     *                                  artículo con el mismo objetivo, solo la primera genera
     *                                  movimiento (prompt 04, grupo 229).
     * @return void
     */
    function guardar_stock_movement_global($article, $amount, $target_stock = null) {

        /*
         * El delta se calculó cuando se procesó la fila; el movimiento se aplica
         * al cerrar el lote. Si en el medio algo más tocó el stock, el delta viejo
         * lo deja mal. Se recalcula contra el valor real del momento, pero SOLO
         * cuando hay un objetivo explícito (flujo de artículos actualizados).
         *
         * Grupo 301, prompt 02: un delta cero NUNCA puede producir un StockMovement, en
         * ninguna de las dos rutas. Un movimiento que no mueve stock es un asiento falso en
         * el historial del cliente.
         *
         * Misión importacion-excel-motor-rapido (24/9/2026): las dos reglas viven ahora en
         * StockEnLote (agregar_global() corta el cero sin objetivo; volcar() recalcula el delta
         * contra el stock real leído UNA vez para todo el lote —lo que antes era un fresh() por
         * artículo— y corta si da cero). Acá sólo se encola el pedido; la escritura es en bloque.
         */
        $this->stock_en_lote->agregar_global($article, $amount, $target_stock);
    }

    /**
     * Encola los movimientos por depósito de un artículo (uno por dirección con `amount`) y sus
     * `stock_min`/`stock_max`. La escritura la hace StockEnLote::volcar(), en bloque, con la
     * misma semántica que tenía el `crear()` por dirección + `exists()`/`updateExistingPivot()`/
     * `attach()` por artículo.
     *
     * @param  \App\Models\Article $article
     * @param  array               $addresses [{address_id, amount, stock_min, stock_max}, …]
     * @return void
     */
    function guardar_stock_movement_addresses($article, $addresses) {

        $this->stock_en_lote->agregar_por_depositos($article, $addresses);

    }

    function asignar_price_types() {
        // Preparar los datos
        $rows_create = [];
        $updates = [];

        /*
         * Visible en la tienda de los artículos que se ACTUALIZAN (misión catalogo-por-lista-tienda,
         * 5/10/2026): "article_id-price_type_id" => [article_id, price_type_id, 1|0]. Va en un
         * UPDATE propio, ver actualizar_visible_en_tienda().
         */
        $updates_visible = [];

        /* Pares (article_id, price_type_id) ya agregados al INSERT. Ver el comentario del guard
           mas abajo: la tabla no tiene indice unico y el INSERT IGNORE no deduplica nada. */
        $pares_ya_agregados = [];

        if (app()->environment('local')) { $this->log('asignar_price_types:'); }

        // Recorrer todos los artículos
        // foreach ($articles_data as $article_data) {

        $this->iniciar();
        foreach ($this->articulos_para_crear_CACHE as $article_cache) {

            if (empty($article_cache['price_types_data'])) continue;

            $article_model = $this->get_article_model_from_cache($article_cache);

            if (!$article_model) continue;
            
            $article_id = $article_model->id;

            $price_types_data = $article_cache['price_types_data'];

            // if (app()->environment('local')) { $this->log('price_types_data de article num: '.$article_model->id); }
            // if (app()->environment('local')) { $this->log($price_types_data); }

            foreach ($price_types_data as $price_type) {

                $percentage = $this->get_price_type_percetange($price_type);

                $final_price = $this->get_price_type_final_price($price_type);

                $incluir = $this->get_incluir_en_excel_para_clientes($price_type);

                $setear_precio_final = $this->get_setear_precio_final($price_type);

                $percentage = ($percentage === '' || is_null($percentage)) ? 'NULL' : $percentage;
                $final_price = ($final_price === '' || is_null($final_price)) ? 'NULL' : $final_price;
                $incluir = $incluir ? 1 : 0;
                $setear_precio_final = $setear_precio_final ? 1 : 0;

                /*
                 * Mision `listas-de-precio-por-defecto-al-importar` (24/8/2026): guarda contra
                 * filas DUPLICADAS en article_price_type.
                 *
                 * 🔴 El INSERT IGNORE de abajo NO deduplica: la tabla no tiene indice unico sobre
                 * (article_id, price_type_id) -- la migracion 2024_09_05_101805 no lo crea y
                 * ninguna posterior lo agrega. El IGNORE solo se traga errores.
                 *
                 * Y hay un caso real donde el mismo par llega dos veces: con
                 * permitir_provider_code_repetido, varias filas del Excel con el MISMO
                 * provider_code nuevo crean varios articulos, pero get_article_model_from_cache()
                 * (~:1610) los resuelve todos al mismo modelo con un ->first() por provider_code.
                 * Medido el 24/8/2026 con 07_repetidos_en_el_archivo.xlsx: el primer articulo
                 * terminaba con 6 filas de pivot (3 duplicados de cada lista) en vez de 2.
                 *
                 * Es un defecto preexistente de get_article_model_from_cache() -- le pasa igual a
                 * descuentos y recargos --, pero antes solo se disparaba si el Excel mapeaba una
                 * columna de lista, y ahora se dispararia en toda importacion de una cuenta con
                 * listas. Se acota aca, que es donde se arma el INSERT.
                 */
                $clave_par = $article_id . '-' . $price_type['id'];

                if (isset($pares_ya_agregados[$clave_par])) {
                    continue;
                }

                $pares_ya_agregados[$clave_par] = true;

                /*
                 * Visible en la tienda (misión catalogo-por-lista-tienda, 5/10/2026): el valor del
                 * Excel, o NULL si no lo informó — un artículo nace sin habilitar en las listas
                 * restringidas (decisión de Lucas). Nunca un default de la lista: no lo hay.
                 */
                $visible_en_tienda = $this->get_visible_en_tienda($price_type);
                $visible_en_tienda = is_null($visible_en_tienda) ? 'NULL' : (int) $visible_en_tienda;

                // Almacenamos los valores para construir el SQL
                $rows_create[] = "({$article_id}, {$price_type['id']}, {$percentage}, {$final_price}, {$incluir}, {$setear_precio_final}, {$visible_en_tienda})";

            }
        }

        if (!empty($rows_create)) {
            $values = implode(",\n", $rows_create);

            $sql = "
                INSERT IGNORE INTO article_price_type (
                    article_id, price_type_id, percentage, final_price, incluir_en_excel_para_clientes, setear_precio_final, visible_en_tienda
                )
                VALUES
                {$values}
            ";

            
            if (app()->environment('local')) { $this->log('Consulta sql para crear relaciones price_types:'); }
            // if (app()->environment('local')) { $this->log($sql); }

            DB::statement($sql);
            if (app()->environment('local')) { $this->log('Se ejecuto consulta'); }
        }
        $this->terminar('price_types de articulos creados');


        $this->iniciar();

        /* Pares (article_id, price_type_id, percentage, final_price) cuyo diff hay que registrar. */
        $pares_a_trackear = [];

        foreach ($this->articulos_para_actualizar_CACHE as $article_cache) {

            if (empty($article_cache['price_types_data'])) continue;

            $article_model = $this->articulos_actualizados_models[$article_cache['id']] ?? null;

            if (!$article_model) continue;

            $article_id = $article_model->id;

            $price_types_data = $article_cache['price_types_data'];

            foreach ($price_types_data as $price_type) {

                /*
                 * Visible en la tienda (misión catalogo-por-lista-tienda, 5/10/2026): solo los pares
                 * que el Excel informó y que CAMBIAN (ProcessRow::filter_only_changed_price_types()
                 * deja en null los que vinieron iguales). Última fila gana, como el resto del lote.
                 */
                $visible_en_tienda = $this->get_visible_en_tienda($price_type);

                if (!is_null($visible_en_tienda)) {
                    $updates_visible[$article_id . '-' . (int) $price_type['id']] = [$article_id, (int) $price_type['id'], (int) $visible_en_tienda];
                }

                /*
                 * 🔴 Una lista donde SOLO cambió la visibilidad no pasa por el UPDATE de abajo ni por
                 * el registro del historial: ese UPDATE reescribe margen, precio, "setear" e
                 * "incluir en Excel" con lo que trae la fila, y con margen y precio en null le
                 * pondría el margen POR DEFECTO de la lista a un artículo que tenía uno propio. Ver
                 * la marca en ProcessRow::filter_only_changed_price_types().
                 */
                if (!empty($price_type['__solo_visible_en_tienda'])) {
                    continue;
                }

                $percentage = $this->get_price_type_percetange($price_type);

                $final_price = $this->get_price_type_final_price($price_type);

                $incluir = $this->get_incluir_en_excel_para_clientes($price_type);

                $setear_precio_final = $this->get_setear_precio_final($price_type);

                /*
                 * El diff del pivot price_type se registra antes del UPDATE masivo, pero con un
                 * solo SELECT para todos los pares del lote (ver más abajo): acá sólo se anota.
                 */
                $pares_a_trackear[] = [$article_id, (int) $price_type['id'], $percentage, $final_price];

                $percentage = ($percentage === '' || is_null($percentage)) ? 'NULL' : $percentage;
                $final_price = ($final_price === '' || is_null($final_price)) ? 'NULL' : $final_price;
                $incluir = $incluir ? 1 : 0;
                $setear_precio_final = $setear_precio_final ? 1 : 0;

                // Almacenamos los valores para construir el SQL
                $updates[] = [
                    'article_id'    => $article_id,
                    'price_type_id' => $price_type['id'],
                    'percentage'    => $percentage,
                    'final_price'   => $final_price,
                    'incluir_en_excel_para_clientes' => $incluir,
                    'setear_precio_final' => $setear_precio_final,
                ];
            }
        }

        // Estado previo de los pivots (un SELECT por lote) ANTES del UPDATE, para el rollback.
        $this->track_price_types_en_lote($pares_a_trackear);

        if (!empty($updates)) {

            $this->log('Se van a setear masivamente price_types de '.count($updates).' articulos');
            if (app()->environment('local')) { $this->log(''); }


            // Construir la consulta SQL

           $sql = "UPDATE article_price_type
                SET percentage = CASE
                    " . implode("\n", array_map(function($update) {
                        $this->log('percentage: '.$update['percentage']);
                        return "WHEN article_id = {$update['article_id']} AND price_type_id = {$update['price_type_id']} THEN " . 
                               ($update['percentage'] === 'NULL' ? "NULL" : floatval($update['percentage']));
                    }, $updates)) . "
                END,
                incluir_en_excel_para_clientes = CASE
                    " . implode("\n", array_map(function($update) {
                        return "WHEN article_id = {$update['article_id']} AND price_type_id = {$update['price_type_id']} THEN {$update['incluir_en_excel_para_clientes']}";
                    }, $updates)) . "
                END,
                final_price = CASE
                    " . implode("\n", array_map(function($update) {
                        return "WHEN article_id = {$update['article_id']} AND price_type_id = {$update['price_type_id']} THEN " . 
                               ($update['final_price'] === 'NULL' ? "NULL" : floatval($update['final_price']));
                    }, $updates)) . "
                END,
                setear_precio_final = CASE
                    " . implode("\n", array_map(function($update) {
                        return "WHEN article_id = {$update['article_id']} AND price_type_id = {$update['price_type_id']} THEN {$update['setear_precio_final']}";
                    }, $updates)) . "
                END
                WHERE (article_id, price_type_id) IN (" . implode(',', array_map(function($update) {
                    return "({$update['article_id']}, {$update['price_type_id']})";
                }, $updates)) . ")";


            // Ejecutar la consulta SQL
            // if (app()->environment('local')) { $this->log(''); }
            // if (app()->environment('local')) { $this->log('sql para setear price_types:'); }
            // if (app()->environment('local')) { $this->log($sql); }
            // if (app()->environment('local')) { $this->log(''); }
            DB::statement($sql);
            // if (app()->environment('local')) { $this->log(''); }
            // if (app()->environment('local')) { $this->log('Price_types actualizados'); }
            // if (app()->environment('local')) { $this->log(''); }
        }

        $this->actualizar_visible_en_tienda($updates_visible);

        $this->terminar('price_types de articulos actualizados');

    }

    /**
     * El `visible_en_tienda` que trae una fila de `price_types_data` (ProcessRow::add_price_type_data()),
     * como 1, 0 o null = el Excel no lo informó (misión catalogo-por-lista-tienda, 5/10/2026).
     *
     * @param  array $price_type
     * @return int|null
     */
    function get_visible_en_tienda($price_type) {

        if (!isset($price_type['pivot']['visible_en_tienda'])) {
            return null;
        }

        return CatalogoPorListaHelper::sanear_booleano($price_type['pivot']['visible_en_tienda']);
    }

    /**
     * Escribe `visible_en_tienda` en el pivote de los artículos ACTUALIZADOS que lo traen (misión
     * catalogo-por-lista-tienda, 5/10/2026), en UPDATEs de a 1000 pares.
     *
     * 🔴 UPDATE aparte, con `ELSE visible_en_tienda` y solo para los pares con valor: el CASE de
     * `incluir_en_excel_para_clientes` del UPDATE de asignar_price_types() PISA con el default de
     * la lista a todo par que pasa por ahí, y copiar ese patrón le sacaría de la tienda a los
     * mayoristas cada artículo que una importación toque por otro motivo (un costo, un margen).
     * Si ningún par trae valor, no se ejecuta ningún UPDATE.
     *
     * Escribe TODAS las filas del par: el pivote no tiene índice único y puede tener la lista atada
     * dos veces.
     *
     * 🔴 Un par SIN fila se crea antes del UPDATE (revisión independiente, 6/10/2026). Un UPDATE
     * sobre cero filas no escribe nada y no avisa: con una lista recién creada (cuyos pares todavía
     * no los ató el recálculo encolado) o un artículo viejo que nunca la tuvo, un "Sí" del Excel se
     * perdía en silencio y el importador igual decía "actualizado". Ver crear_pares_sin_fila_de_visible().
     * Y va DESPUÉS del UPDATE de margen y precio de asignar_price_types(), a propósito: ese UPDATE
     * sigue sin ver los pares nuevos, así que esta fila nace con la visibilidad y nada más (el
     * margen y el precio los escribe el recálculo de precios como a cualquier par recién nacido).
     *
     * @param  array $updates_visible  "article_id-price_type_id" => [article_id, price_type_id, 1|0]
     * @return void
     */
    protected function actualizar_visible_en_tienda(array $updates_visible) {

        if (count($updates_visible) === 0) {
            return;
        }

        foreach (array_chunk(array_values($updates_visible), 1000) as $tanda) {

            $this->crear_pares_sin_fila_de_visible($tanda);

            $whens = [];
            $pares = [];

            foreach ($tanda as $par) {

                // Todo entero: ningún valor del Excel llega crudo al SQL.
                $article_id    = (int) $par[0];
                $price_type_id = (int) $par[1];
                $valor         = (int) $par[2] === 1 ? 1 : 0;

                $whens[] = "WHEN article_id = {$article_id} AND price_type_id = {$price_type_id} THEN {$valor}";
                $pares[] = "({$article_id}, {$price_type_id})";
            }

            DB::statement(
                "UPDATE article_price_type SET visible_en_tienda = CASE " . implode(' ', $whens) . " ELSE visible_en_tienda END"
                . " WHERE (article_id, price_type_id) IN (" . implode(',', $pares) . ")"
            );
        }
    }

    /**
     * Crea la fila del pivote de los pares (artículo, lista) de una tanda que todavía no tienen
     * NINGUNA, con la visibilidad que trae el Excel (revisión independiente, 6/10/2026).
     *
     * Solo inserta (artículo, lista, visible_en_tienda): el resto de las columnas queda con los
     * defaults de la base, que es exactamente lo que deja syncWithoutDetaching() — y lo que el
     * recálculo de precios usa para llenar margen y precio de un par nuevo. 🔴 No se copia el
     * INSERT de los artículos CREADOS (asignar_price_types(), arriba): ese lleva el margen, el
     * precio y los defaults de la lista, y acá no hay ningún margen propio que respetar ni que
     * inventar.
     *
     * Antes de insertar se mira qué pares existen (un SELECT por tanda, contra la base y no contra
     * la relación cargada): la tabla no tiene índice único, así que un INSERT a ciegas sobre un par
     * que ya existe lo DUPLICARÍA. Un par con cualquier fila, aunque tenga la visibilidad en NULL,
     * no se crea: lo escribe el UPDATE de abajo en actualizar_visible_en_tienda().
     *
     * @param  array $tanda  [[article_id, price_type_id, 1|0], ...]
     * @return void
     */
    protected function crear_pares_sin_fila_de_visible(array $tanda) {

        $article_ids    = [];
        $price_type_ids = [];

        foreach ($tanda as $par) {
            $article_ids[(int) $par[0]]    = true;
            $price_type_ids[(int) $par[1]] = true;
        }

        $existentes = [];

        $filas = DB::table('article_price_type')
                    ->whereIn('article_id', array_keys($article_ids))
                    ->whereIn('price_type_id', array_keys($price_type_ids))
                    ->get(['article_id', 'price_type_id']);

        foreach ($filas as $fila) {
            $existentes[(int) $fila->article_id . '-' . (int) $fila->price_type_id] = true;
        }

        $a_crear = [];

        foreach ($tanda as $par) {

            // Todo entero: ningún valor del Excel llega crudo al INSERT.
            $article_id    = (int) $par[0];
            $price_type_id = (int) $par[1];

            if (isset($existentes[$article_id . '-' . $price_type_id])) {
                continue;
            }

            $a_crear[] = [
                'article_id'        => $article_id,
                'price_type_id'     => $price_type_id,
                'visible_en_tienda' => (int) $par[2] === 1 ? 1 : 0,
            ];
        }

        if (count($a_crear) > 0) {
            DB::table('article_price_type')->insertOrIgnore($a_crear);
        }
    }


    function get_price_type_percetange($price_type) {

        $percentage = 'NULL';

        if (
            isset($price_type['pivot']['percentage'])
            && !is_null($price_type['pivot']['percentage'])
        ) {

            $percentage = $price_type['pivot']['percentage'];

        } else if (is_null($price_type['pivot']['final_price'])) {

            $price_type_model = $this->get_price_type($price_type['id']);

            $percentage = $price_type_model->percentage;
        }

        return $percentage;
    }


    function get_price_type_final_price($price_type) {

        $final_price = 'NULL';

        if (
            isset($price_type['pivot']['final_price'])
            && !is_null($price_type['pivot']['final_price'])
        ) {

            $final_price = $price_type['pivot']['final_price'];

        } 

        return $final_price;
    }


    function get_setear_precio_final($price_type) {

        // $this->log('get_setear_precio_final:');
        // $this->log($price_type);

        /*
         * Mision `listas-de-precio-por-defecto-al-importar` (24/8/2026). La marca la pone
         * ProcessRow::add_price_type_data() cuando el articulo se esta CREANDO y el Excel no trae
         * ninguna columna de lista. En ese caso no hay ningun precio fijado a mano que respetar,
         * asi que no se propaga el `setear_precio_final` de la lista: si se propagara, el precio
         * calculado por margen se guardaria como si lo hubiera fijado una persona y la lista
         * quedaria congelada para siempre (medicion completa en el comentario de
         * ProcessRow::add_price_type_data()).
         *
         * Las filas que vienen de un Excel que SI habla de listas no traen esta clave, asi que
         * para ellas no cambia nada.
         */
        if (
            isset($price_type['pivot']['sin_datos_de_lista_en_el_excel'])
            && $price_type['pivot']['sin_datos_de_lista_en_el_excel']
        ) {
            return 0;
        }

        if ($price_type['pivot']['setear_precio_final']) {
            return $price_type['pivot']['setear_precio_final'];
        }

        $price_type_model = $this->get_price_type($price_type['id']);

        if ($price_type_model->setear_precio_final) {
            return 1;
        }
        return 0;
    }


    function get_incluir_en_excel_para_clientes($price_type) {

        $price_type_model = $this->get_price_type($price_type['id']);

        if ($price_type_model->incluir_en_lista_de_precios_de_excel) {
            return 1;
        }
        return 0;
    }

    function get_price_type($id) {
        return $this->price_types->firstWhere('id', $id);
    }

    function set_price_types() {
        $this->price_types = PriceType::where('user_id', $this->user->id)
                                        ->orderBy('position', 'ASC')
                                        ->get();
    }



    /**
     * Calcula el precio final de cada artículo creado y actualizado (misma cadena que la ficha:
     * ArticleHelper::setFinalPrice) y escribe costo_real / final_price / previus_final_price /
     * final_price_updated_at en UN UPDATE masivo.
     *
     * Misión importacion-excel-motor-rapido (24/9/2026): el cálculo corre adentro del modo lote de
     * PreciosEnLote. Con el modo prendido, los pivots de listas y los cambios de precio que
     * setFinalPrice() escribía uno por uno se recolectan y volcar() los escribe en bloque (eso lo
     * completa el constructor de precios; mientras PreciosEnLote sea el esqueleto, activar() y
     * volcar() no hacen nada y todo sigue exactamente como hoy). El finally garantiza que el modo
     * se apaga —y lo recolectado se escribe— aunque un artículo tire una excepción en el medio.
     *
     * @return void
     */
    function set_precios_finales() {

        $this->iniciar();

        $updates = [];

        PreciosEnLote::activar($this->user, $this->auth_user_id);

        /* El error del cálculo, si lo hubo: es el que tiene que llegar al job y al usuario. */
        $error_del_calculo = null;

        try {

            foreach ($this->articulos_creados_models as $article) {

                $res = ArticleHelper::setFinalPrice($article, $this->user->id, $this->user, $this->auth_user_id, false, $this->price_types);

                $update = [
                    'id'                        => $article->id,
                    'costo_real'                => $res['costo_real'],
                    'final_price'               => $res['final_price'],
                    'current_final_price'       => $res['current_final_price'],
                    'final_price_updated_at'    => $this->now,
                ];

                // $this->log('Se calculo precio de article id: '.$article->id);

                $updates[] = $update;
            }

            foreach ($this->articulos_actualizados_models as $article) {

                $res = ArticleHelper::setFinalPrice($article, $this->user->id, $this->user, $this->auth_user_id, false, $this->price_types);

                $update = [
                    'id'                        => $article->id,
                    'costo_real'                => $res['costo_real'],
                    'final_price'               => $res['final_price'],
                    'current_final_price'       => $res['current_final_price'],
                    'final_price_updated_at'    => $this->now,
                ];

                $updates[] = $update;
                // $this->log('Se calculo precio de article id: '.$article->id);
            }

            $this->log('Se van a setear precios finales de '.count($updates).' articulos');
            if (app()->environment('local')) { $this->log(''); }

            $this->updateMasivo($updates);

        } catch (\Throwable $e) {

            $error_del_calculo = $e;
        }

        /*
         * Pivots de listas y price_changes en bloque, pase lo que pase con el cálculo: lo de los
         * artículos anteriores al error se escribe igual que lo escribía el camino por artículo.
         * Si el volcado también falla, el error que sube es el del CÁLCULO (la causa real) y el
         * del volcado queda en el log; antes, con un finally, el del volcado lo tapaba. Chequeo 3
         * de la misión, 24/9/2026.
         */
        try {

            PreciosEnLote::volcar();

        } catch (\Throwable $error_del_volcado) {

            if (is_null($error_del_calculo)) {
                throw $error_del_volcado;
            }

            Log::error('ActualizarBBDD::set_precios_finales: falló también el volcado de precios en lote; se informa el error del cálculo', [
                'error_del_volcado' => $error_del_volcado->getMessage(),
                'error_del_calculo' => $error_del_calculo->getMessage(),
            ]);
        }

        if (!is_null($error_del_calculo)) {
            throw $error_del_calculo;
        }

        $this->terminar('Setear Precios');

    }

    function updateMasivo(array $updates) {
        if (empty($updates)) return;

        $ids = array_column($updates, 'id');

        // Armamos cada CASE completo
        $finalPriceCases = "final_price = CASE id\n";
        foreach ($updates as $u) {
            $valor = is_null($u['final_price']) ? 'NULL' : $u['final_price'];
            $finalPriceCases .= "WHEN {$u['id']} THEN {$valor}\n";
           
        }
        $finalPriceCases .= "ELSE final_price END";


        $costo_real_cases = "costo_real = CASE id\n";
        foreach ($updates as $u) {
            $valor = is_null($u['costo_real']) ? 'NULL' : $u['costo_real'];
            $costo_real_cases .= "WHEN {$u['id']} THEN {$valor}\n";
           
        }
        $costo_real_cases .= "ELSE costo_real END";



        $previusFinalPriceCases = "previus_final_price = CASE id\n";
        foreach ($updates as $u) {
            $valor = is_null($u['current_final_price']) ? 'NULL' : $u['current_final_price'];
            $previusFinalPriceCases .= "WHEN {$u['id']} THEN $valor\n";
        }
        $previusFinalPriceCases .= "ELSE previus_final_price END";

        $finalPriceUpdatedAtCases = "final_price_updated_at = CASE id\n";
        foreach ($updates as $u) {
            $fecha = DB::getPdo()->quote($u['final_price_updated_at']); // evita errores de comillas
            $finalPriceUpdatedAtCases .= "WHEN {$u['id']} THEN $fecha\n";
        }
        $finalPriceUpdatedAtCases .= "ELSE final_price_updated_at END";

        // Unimos todo con comas entre asignaciones
        $sql = "
            UPDATE articles SET
                $finalPriceCases,
                $costo_real_cases,
                $previusFinalPriceCases,
                $finalPriceUpdatedAtCases
            WHERE id IN (" . implode(',', $ids) . ")
        ";

        $this->log('Lanzando consulta SQL para setear precios finales');
        DB::statement($sql);
        $this->log('Precios finales actualizados');
    }


    // function get_article_model_from_cache($articulo_cache) {

    //     $article = $this->articulos_creados_models->first(function ($a) use ($articulo_cache) {
    //         return
    //             (!empty($articulo_cache['provider_code']) && $a->provider_code === $articulo_cache['provider_code']) ||
    //             (!empty($articulo_cache['bar_code']) && $a->bar_code === $articulo_cache['bar_code']) ||
    //             (!empty($articulo_cache['name']) && $a->name === $articulo_cache['name']);
    //     });

    //     return $article;
    // }


    function get_article_model_from_cache($articulo_cache) {

        $provider_code = isset($articulo_cache['provider_code'])
            ? trim((string)$articulo_cache['provider_code'])
            : '';

        $bar_code = isset($articulo_cache['bar_code'])
            ? trim((string)$articulo_cache['bar_code'])
            : '';

        $name = isset($articulo_cache['name'])
            ? trim((string)$articulo_cache['name'])
            : '';

        // 1) Si viene provider_code, NO caigas a name (evita asignar descuentos al artículo incorrecto)
        if ($provider_code !== '') {

            $candidatos = $this->creados_con_provider_code($provider_code);

            if (count($candidatos) === 1) {
                return $candidatos[0];
            }

            /*
             * DOS O MÁS artículos recién creados con el MISMO provider_code (misión
             * `desempate-por-nombre-codigo-repetido`, 9/9/2026).
             *
             * El caso real: DobleP Herrajes importa la lista de Bronzen, donde el producto
             * suelto y su pack x15 comparten el código del proveedor (`FA-NN`, `FA-NB`, ...).
             * Hasta este arreglo, acá había un `->first()` por provider_code y las dos filas
             * del Excel resolvían al MISMO modelo: el primer artículo se llevaba los recargos
             * de las dos filas y el segundo quedaba sin descuento ni recargo. Medido en la
             * base de producción de DobleP: 6 artículos con 2 recargos y 6 con ninguno. Los
             * descuentos no se duplicaban sólo porque `sync_provider_discounts()` hace un
             * barrido antes de crear; los recargos no tienen ese barrido y se acumulan.
             *
             * 🔴 POR QUÉ SE DESEMPATA POR NOMBRE Y NO POR `fake_id`, que es único por fila y
             * ya existe (ProcessRow lo genera con `uniqid()` al encolar el artículo para
             * crear). Porque acá ya no hay `fake_id` que valga:
             *
             *   1. `fake_id` NO es columna de `articles` — se excluye explícitamente del
             *      INSERT (ver guardar_articulos(), la lista del `except()`). Los modelos de
             *      $articulos_creados_models NO salen del cache: los relee de la base
             *      set_articulos_creados_models() con un `where(user_id) + where(chunk_number)`,
             *      así que llegan sin ninguna referencia a la fila que los creó.
             *   2. Reconstruir el mapa `fake_id -> id` obligaría a apoyarse en que el bloque
             *      de auto_increment que consumió el `Article::insert()` masivo sea contiguo
             *      y venga en el mismo orden que las tuplas. Con
             *      `innodb_autoinc_lock_mode = 2` (el default de MySQL 8) eso NO está
             *      garantizado en cuanto haya CUALQUIER otro insertor en `articles`, y una
             *      asignación equivocada no falla: le pone los recargos de un artículo a
             *      otro, en silencio. Es peor que el defecto que vinimos a arreglar.
             *
             *      ⚠️ Ojo con la versión anterior de este comentario, que decía "y acá hay
             *      varios chunks insertando en `articles` a la vez: es la operación normal".
             *      Eso es FALSO y lo corrige el chequeo independiente del 9/9/2026: los
             *      chunks van SIEMPRE en `Bus::chain` secuencial (InitExcelImport ~:203, en
             *      palabras del propio código: "Siempre procesamiento secuencial (Bus::chain),
             *      independientemente del entorno"), `mandar_batch()` existe pero no lo llama
             *      nadie, y `tiene_importacion_en_curso()` bloquea una segunda importación
             *      del mismo usuario. La conclusión igual se sostiene, pero por la parte que
             *      sí es cierta: la contigüidad del bloque de auto_increment no depende sólo
             *      de esta importación.
             *   3. La única forma robusta sería agregarle una columna a `articles` para
             *      arrastrar un id temporal de importación: cambio de esquema en ~40 clientes
             *      para un dato que vive treinta segundos.
             *
             * Se desempata entonces por el par (provider_code + nombre normalizado), que es
             * EXACTAMENTE el mismo criterio que usa el camino de reimportación
             * (ArticleIndexCache::find_with_index()). Que los dos caminos usen la misma regla
             * es lo que evita que "crear" y "actualizar" terminen resolviendo distinto sobre
             * el mismo archivo.
             *
             * 🔴 Y ACÁ ESTÁ LO QUE ESTA CLAVE NO PUEDE HACER, que `fake_id` sí haría:
             * (provider_code + nombre) NO ES ÚNICA. Dos filas con el mismo código y el mismo
             * nombre son indistinguibles para este criterio, y ahí esto degrada a "gana el
             * primero" — el defecto original, intacto, justo en el caso donde `fake_id`
             * habría sido exacto. No es una omisión: es el precio de no tocar el esquema. Lo
             * que sí cambia respecto de antes es que ese caso ya no es invisible — se
             * registra un `import_conflict` en el historial (ver
             * registrar_desempate_de_creacion_sin_resolver()).
             */
            if (count($candidatos) > 1) {

                $por_nombre = [];

                if ($name !== '') {

                    $key_name = ArticleIndexCache::normalize_name_for_match($name);

                    foreach ($candidatos as $candidato) {
                        if (ArticleIndexCache::normalize_name_for_match($candidato->name) === $key_name) {
                            $por_nombre[] = $candidato;
                        }
                    }

                    if (count($por_nombre) === 1) {
                        return $por_nombre[0];
                    }
                }

                /*
                 * El nombre tampoco desempata (mismo código Y mismo nombre en las dos filas,
                 * o ninguno coincide). Se deja el comportamiento de siempre —el primero— y se
                 * REGISTRA EL CONFLICTO EN EL HISTORIAL, no sólo en el laravel.log: el
                 * usuario no lee el log, y sin esta marca se crean dos artículos, el primero
                 * se lleva los recargos, los descuentos y las listas de las dos filas, el
                 * segundo queda en cero, y en la pantalla no aparece nada.
                 */
                $this->registrar_desempate_de_creacion_sin_resolver(
                    $articulo_cache,
                    $provider_code,
                    $name,
                    $candidatos,
                    count($por_nombre)
                );

                Log::warning('get_article_model_from_cache: provider_code repetido entre articulos creados y el nombre no desempata. Se usa el primero, como hasta ahora.', [
                    'provider_code'        => $provider_code,
                    'name'                 => $name,
                    'candidatos_ids'       => array_map(function ($a) { return $a->id; }, $candidatos),
                    'coincidencias_nombre' => count($por_nombre),
                ]);
            }

            if (count($candidatos) > 0) {
                return $candidatos[0];
            }

            Log::warning('get_article_model_from_cache: No se encontró artículo creado por provider_code. Se omite asignación para evitar errores.', [
                'provider_code' => $provider_code,
                'bar_code' => $bar_code,
                'name' => $name,
            ]);

            return null;
        }

        // 2) Fallback por bar_code si no hay provider_code
        if ($bar_code !== '') {

            $article = $this->articulos_creados_models->first(function ($a) use ($bar_code) {
                return trim((string)$a->bar_code) === $bar_code;
            });

            if ($article) return $article;

            Log::warning('get_article_model_from_cache: No se encontró artículo creado por bar_code. Se omite asignación para evitar errores.', [
                'bar_code' => $bar_code,
                'name' => $name,
            ]);

            return null;
        }

        // 3) Último recurso: name (pero si hay duplicados, es ambiguo)
        if ($name !== '') {

            $matches = $this->articulos_creados_models->filter(function ($a) use ($name) {
                return trim((string)$a->name) === $name;
            });

            if ($matches->count() === 1) {
                return $matches->first();
            }

            if ($matches->count() > 1) {
                Log::warning('get_article_model_from_cache: Nombre duplicado en artículos creados. Se omite asignación para evitar errores.', [
                    'name' => $name,
                    'matches_ids' => $matches->pluck('id')->values()->all(),
                ]);
                return null;
            }
        }

        return null;
    }

    /**
     * Deja EN EL HISTORIAL DE IMPORTACIÓN que dos o más artículos recién creados comparten
     * `provider_code` y que el nombre no alcanzó para saber cuál corresponde a esta fila
     * del cache (misión `desempate-por-nombre-codigo-repetido`, 9/9/2026).
     *
     * 🔴 Por qué no alcanza el `Log::warning` que había acá y nada más: el `laravel.log`
     * no lo ve el usuario jamás. El requisito acordado con Lucas es "se cae al
     * comportamiento actual **y se registra un conflicto en el historial de importación**",
     * y el camino de REIMPORTACIÓN ya lo cumple (ProcessRow::registrar_desempate_sin_resolver()).
     * El de CREACIÓN quedaba mudo: dos filas del Excel con el mismo `provider_code` nuevo y
     * el mismo nombre crean dos artículos, el primero se lleva los recargos, los descuentos
     * y las listas de las dos filas, el segundo queda en cero, y no hay una sola marca en
     * pantalla — que es exactamente el defecto que esta misión vino a arreglar.
     *
     * Se registra UNA sola vez por (código + fila de origen): get_article_model_from_cache()
     * se llama hasta siete veces por artículo del cache (listas de precio, tres pasadas de
     * descuentos, dos de recargos, ubicaciones) y sin esto el mismo conflicto entraría siete
     * veces. Y sólo se llega acá cuando la fila trae algo que asignar: si no tiene ni
     * descuentos, ni recargos, ni listas, no hay nada que se le pueda haber puesto al
     * artículo equivocado y no hay conflicto que reportar.
     *
     * @param  array  $articulo_cache            entrada del cache de creación (trae `__fila_origen`)
     * @param  string $provider_code             código compartido, ya trimeado
     * @param  string $name                      nombre de la fila, ya trimeado ('' si no vino)
     * @param  array  $candidatos                artículos creados que comparten ese código
     * @param  int    $coincidencias_de_nombre   cuántos de esos candidatos coinciden en nombre
     * @return void
     */
    protected function registrar_desempate_de_creacion_sin_resolver($articulo_cache, $provider_code, $name, array $candidatos, $coincidencias_de_nombre)
    {
        if (is_null($this->process_row)) {
            return;
        }

        /*
         * ProcessRow deja el número de fila que generó esta entrada del cache en
         * `__fila_origen` (se excluye del INSERT en guardar_articulos()). Sin él no hay
         * forma de decirle al usuario en qué fila del Excel mirar.
         */
        $fila = isset($articulo_cache['__fila_origen']) ? (int) $articulo_cache['__fila_origen'] : 0;

        $clave = $provider_code . '|' . $fila;

        if (isset($this->desempates_de_creacion_registrados[$clave])) {
            return;
        }

        $this->desempates_de_creacion_registrados[$clave] = true;

        if ($name === '') {
            /* ProcessRow decide si esto es un conflicto por fila o un solo aviso por chunk. */
            $motivo = 'fila_sin_nombre';
        } else {
            $motivo = $coincidencias_de_nombre === 0 ? 'ninguno_coincide' : 'varios_coinciden';
        }

        $this->process_row->registrar_desempate_sin_resolver(
            $fila,
            $provider_code,
            array_map(function ($articulo) { return $articulo->id; }, $candidatos),
            $name !== '' ? $name : null,
            $motivo
        );
    }

    /**
     * Artículos recién creados en este chunk que tienen ese `provider_code`, como array
     * indexado (no Collection: se consume con count() e índices).
     *
     * Se apoya en un índice que se arma UNA sola vez por chunk. No es una optimización
     * de adorno: get_article_model_from_cache() se llama una vez por artículo del cache
     * en SIETE recorridos distintos (listas de precio, descuentos %, descuentos monto,
     * descuentos tagueados, recargos %, recargos monto, ...), y la versión anterior hacía
     * un `->first()` con closure sobre la colección entera en cada llamada. Con los 3.260
     * artículos de la importación de DobleP eso son millones de comparaciones por pasada.
     *
     * @param  string $provider_code ya trimeado por el llamador
     * @return array  lista de \App\Models\Article (vacía si no hay ninguno)
     */
    protected function creados_con_provider_code($provider_code)
    {
        if (is_null($this->creados_index_por_provider_code)) {

            $index = [];

            foreach ($this->articulos_creados_models as $articulo) {

                $codigo = trim((string) $articulo->provider_code);

                if ($codigo === '') {
                    continue;
                }

                if (!isset($index[$codigo])) {
                    $index[$codigo] = [];
                }

                $index[$codigo][] = $articulo;
            }

            $this->creados_index_por_provider_code = $index;
        }

        return isset($this->creados_index_por_provider_code[$provider_code])
                ? $this->creados_index_por_provider_code[$provider_code]
                : [];
    }

    function get_articles_models_from_cache($articulos_cache) {
        $byProviderCode = [];
        $byBarCode = [];
        $byName = [];

        foreach ($articulos_cache as $art) {
            if (!empty($art['provider_code'])) {
                $byProviderCode[] = $art['provider_code'];
            } elseif (!empty($art['bar_code'])) {
                $byBarCode[] = $art['bar_code'];
            } elseif (!empty($art['name'])) {
                $byName[] = $art['name'];
            }
        }

        $articles = Article::whereIn('provider_code', $byProviderCode)
                            ->orWhereIn('bar_code', $byBarCode)
                            ->orWhereIn('name', $byName)
                            ->get();

        return $articles;
    }

    function get_articulos_creados_models() {
        return $this->articulos_creados_models;
    }

    function set_articulos_creados_models() {

        $inicio = microtime(true);
       
        $articles = Article::where('user_id', $this->user->id)
                            ->where('chunk_number', $this->chunk_number)
                            ->get();

        $this->articulos_creados_models = $articles;

        /* El índice por provider_code se arma sobre esta colección: si cambia, se invalida. */
        $this->creados_index_por_provider_code = null;

        $fin = microtime(true);
        $dur = $fin - $inicio;

        $this->terminar('Set articulos_creados en '.number_format($dur, 2, '.', '').' seg'); 
        $this->log('se seteo articulos_creados_models con '.count($this->articulos_creados_models).' articulos');
    }

    // function set_articulos_creados_models() {

    //     $inicio = microtime(true);
        
    //     $byBarCode = [];
    //     $bySku = [];
    //     $byProviderCode = [];
    //     $byName = [];

    //     foreach ($this->articulos_para_crear_CACHE as $art) {
    //         if (!empty($art['bar_code'])) {
    //             $byBarCode[] = $art['bar_code'];
    //         } else if (!empty($art['sku'])) {
    //             $bySku[] = $art['sku'];
    //         } else if (!empty($art['provider_code'])) {
    //             $byProviderCode[] = $art['provider_code'];
    //         } elseif (!empty($art['name'])) {
    //             $byName[] = $art['name'];
    //         }
    //     }

    //     $articles = Article::whereIn('bar_code', $byBarCode)
    //                         ->orWhereIn('sku', $bySku)
    //                         ->orWhereIn('provider_code', $byProviderCode)
    //                         ->orWhereIn('name', $byName)
    //                         ->get();

    //     $this->articulos_creados_models = $articles;

    //     $fin = microtime(true);
    //     $dur = $fin - $inicio;

    //     $this->terminar('Set articulos_creados en '.number_format($dur, 2, '.', '').' seg'); 
    //     $this->log('se seteo articulos_creados_models con '.count($this->articulos_creados_models).' articulos');
    // }

    /**
     * Reduce el cache de actualización cuando el mismo `id` aparece más de una vez en el chunk.
     * La última entrada del Excel debe prevalecer (misma semántica que procesar fila a fila contra BD).
     *
     * @param array $rows lista de arrays provenientes de ProcessRow / articulosParaActualizar
     * @return array filas únicas por id, en orden de primera aparición del id
     */
    protected function merge_articulos_para_actualizar_ultima_fila_gana(array $rows): array
    {
        // mapa id => fila acumulada; order conserva ids en orden de aparición
        $by_id = [];
        $order = [];

        foreach ($rows as $row) {

            if (!is_array($row) || empty($row['id'])) {
                continue;
            }

            $id = $row['id'];

            if (!isset($by_id[$id])) {

                $by_id[$id] = $row;
                $order[] = $id;
            } else {

                // Claves posteriores pisan las anteriores (última fila gana)
                $by_id[$id] = array_merge($by_id[$id], $row);

                // Un stock_min explícito sin diff (NULL o el valor original después de un blanco) vuelve al valor
                // original: el diff de una fila anterior (NULL → número, o número → NULL) quedaría falso, así que se descarta.
                if (array_key_exists('stock_min', $row) && !array_key_exists('__diff__stock_min', $row)) {
                    unset($by_id[$id]['__diff__stock_min']);
                }
            }
        }

        $merged = [];

        foreach ($order as $id) {
            $merged[] = $by_id[$id];
        }

        return $merged;
    }

    /**
     * Relee los artículos a actualizar con las relaciones que setFinalPrice() y sus helpers
     * cargan perezosamente por artículo (PreciosEnLote::RELACIONES_A_PRECARGAR), para que el
     * cálculo de precios no dispare una consulta por artículo. Se llama dos veces por lote: antes
     * del UPDATE masivo y, otra vez, antes de los precios (con iva_id, listas, descuentos y
     * recargos ya escritos); las dos veces trae el dato fresco de ese momento.
     *
     * @return void
     */
    function set_articulos_actualizados_models() {

        $this->iniciar();
        $ids = array_column($this->articulos_para_actualizar_CACHE, 'id');

        $this->articulos_actualizados_models = Article::with(PreciosEnLote::RELACIONES_A_PRECARGAR)
                                                        ->whereIn('id', $ids)
                                                        ->get()
                                                        ->keyBy('id');

        $this->log('Se seteo articulos_actualizados_models con '.count($this->articulos_actualizados_models).' articulos');


        $this->terminar('Set articulos_actualizados'); 

        // $this->log('$ids:');
        // $this->log($ids);
    }




    // Variantes:



    protected function guardar_variantes_desde_cache_simple(): void
    {

        $this->iniciar();
        if (UserHelper::hasExtencion('article_variants', $this->user)) {
            
            // 1) Artículos a CREAR
            if (isset($this->articulos_para_crear_CACHE) && is_array($this->articulos_para_crear_CACHE)) {
                foreach ($this->articulos_para_crear_CACHE as $art_cache) {
                    $this->persistir_variantes_de_articulo_cache($art_cache);
                }
            }

            // 2) Artículos a ACTUALIZAR
            if (isset($this->articulos_para_actualizar_CACHE) && is_array($this->articulos_para_actualizar_CACHE)) {
                foreach ($this->articulos_para_actualizar_CACHE as $art_cache) {
                    $this->persistir_variantes_de_articulo_cache($art_cache);
                }
            }
        }
        $this->terminar('variantes');
    }

    /**
     * Toma un artículo desde el cache (con VariantsData/variants_data) y
     * crea/actualiza sus ArticleVariant + pivots de valores.
     */
    protected function persistir_variantes_de_articulo_cache(array $art_cache): void
    {
        $article = $this->encontrar_articulo_model_desde_cache($art_cache);
        if (!$article) {
            \Log::warning('No se encontró Article para variantes', ['art_cache' => $art_cache]);
            return;
        }


        $variants = $art_cache['variants_data'] ?? [];
        if (empty($variants)) {
            return;
        }



        // Mapa acumulado de propiedades del artículo -> valores usados en todas las variantes
        // [ type_id => ['type' => ArticlePropertyType, 'prop_type_value_ids' => [1,2,3]] ]
        $article_property_map = [];



        foreach ($variants as $variant_payload) {

            /* 
                Esperamos estructura:
                    $variant_payload['properties'] = [
                        'color' => 'Negro', 
                        'talle' => '42'
                    ]
            */

            $array_property_types = $variant_payload['properties'];


            if (empty($array_property_types)) {
                // si el payload no trae 'properties' pero los valores vinieron planos,
                // props ya los rescatamos en extraer_props_de_payload()
                \Log::warning('Variant sin properties detectadas, se omite', ['variant_payload' => $variant_payload]);
                continue;
            }

            // 1) Resolver/crear tipos y valores por nombre (simple)
            $type_value_ids = [];     // ids de ArticlePropertyValue
            $pares_para_descripcion = [];     // para armar "Negro 42" etc. preservamos orden de array_property_types

            foreach ($array_property_types as $type_name => $prop_type_value_name) {

                $prop_type_name     = mb_strtolower(trim((string)$type_name));
                $prop_type_value_name    = trim((string)$prop_type_value_name);

                if ($prop_type_name === '' || $prop_type_value_name === '') continue;

                $property_type = ArticlePropertyType::firstOrCreate(
                    ['name' => $prop_type_name],
                    ['name' => $prop_type_name]
                );

                $prop_type_value = ArticlePropertyValue::firstOrCreate(
                    ['article_property_type_id' => $property_type->id, 'name' => $prop_type_value_name],
                    ['article_property_type_id' => $property_type->id, 'name' => $prop_type_value_name]
                );

                $type_value_ids[] = $prop_type_value->id;
                $pares_para_descripcion[] = $prop_type_value->name; // usamos el label tal cual

                if (!isset($article_property_map[$property_type->id])) {
                    $article_property_map[$property_type->id] = [
                        'property_type' => $property_type,
                        'prop_type_value_ids' => [],
                    ];
                }
                $article_property_map[$property_type->id]['prop_type_value_ids'][] = $prop_type_value->id;
            }

            if (empty($type_value_ids)) {
                continue;
            }

            sort($type_value_ids);



            // Cheque si la variante ya fue creada
            $variant = ArticleVariant::where('article_id', $article->id);

            foreach ($type_value_ids as $type_value_id) {

               $variant->whereHas('article_property_values', function ($q) use ($type_value_id) {
                        $q->where('article_property_value_id', $type_value_id);
                    });

            }
            $variant = $variant->first();
                                    

            // Si no existe aun, la creo
            if (!$variant) {

                $variant = new ArticleVariant();
                $variant->article_id = $article->id;


                // 4) Descripción de la variante (ej: "Negro 42")
                $variant_description = implode(' ', $pares_para_descripcion);
                $variant->variant_description = $variant_description;

                $variant->save();

                $variant->article_property_values()->sync($type_value_ids);
                
            } else {
                $this->log('Ya esta creada la variante '.$variant->variant_description);
            }


            if (
                empty($variant_payload['address_stocks'])
                && !is_null($variant_payload['stock'])
            ) {
                $variant->stock = $variant_payload['stock'];
            }

            if (!is_null($variant->stock)) {

                $this->guardar_stock_movement_variant($article, $variant);
            }


            // 👇 Asignar stocks por dirección para esta variante
            if (!empty($variant_payload['address_stocks']) && is_array($variant_payload['address_stocks'])) {
                // $this->sync_variant_address_stocks($variant, $variant_payload['address_stocks']);
                $this->sync_variant_address_pivot($variant, $variant_payload);
            }
        }

        // Crear/actualizar ArticleProperties y sus valores en base al mapa
        $this->persistir_article_properties_desde_mapa($article, $article_property_map);
    }

    protected function persistir_article_properties_desde_mapa(Article $article, array $article_property_map): void
    {
        if (empty($article_property_map)) return;

        foreach ($article_property_map as $type_id => $data) {

            /** @var \App\Models\ArticlePropertyType $property_type */
            $property_type = $data['property_type'];
            $prop_type_value_ids = array_values(array_unique(array_map('intval', $data['prop_type_value_ids'])));

            // 1) upsert ArticleProperty (article_id + type_id)
            $article_property = ArticleProperty::firstOrCreate(
                [
                    'article_id' => $article->id,
                    'article_property_type_id' => $property_type->id,
                ],
                [
                    'article_id' => $article->id,
                    'article_property_type_id' => $property_type->id,
                ]
            );

            // 2) vincular valores (belongsToMany)
            // Agregamos/actualizamos sin quitar los ya existentes
            $pairs = [];
            foreach ($prop_type_value_ids as $vid) {
                $pairs[$vid] = []; // si tu pivot no tiene columnas extra
            }
            if (!empty($pairs)) {
                $article_property->article_property_values()->syncWithoutDetaching($pairs);
            }
        }
    }



    protected function sync_variant_address_pivot(ArticleVariant $variant, array $variant_payload): void
    {



        foreach ($variant_payload['address_stocks'] as $address_id => $stock) {
            $variant->addresses()->syncWithoutDetaching([
                $address_id => [
                    'amount'    => $stock,
                ]
            ]);
            // $this->log('Se pusieron '.$stock.' en address_id: '.$address_id.' para variante '.$variant->variant_description);
        }


        foreach ($variant_payload['address_display'] as $address_id => $on_display) {

            if ($on_display) {

                $variant->addresses()->syncWithoutDetaching([ 
                    $address_id => [
                        'on_display'    => 1,
                    ]
                ]);
                // $this->log('Se pusieron en exhibicion la variante '.$variant->variant_description.' en address_id: '.$address_id);
            }

        }


        // $stocks  = (isset($variant_payload['address_stocks'])  && is_array($variant_payload['address_stocks']))  ? $variant_payload['address_stocks']  : [];
        // $display = (isset($variant_payload['address_display']) && is_array($variant_payload['address_display'])) ? $variant_payload['address_display'] : [];

        // // Construimos pares [address_id => ['amount' => X, 'on_display' => Y]]
        // $pairs = [];

        // // unir por claves; si no hay stock, amount queda null; si no hay display, on_display false
        // $address_ids = array_unique(array_merge(array_keys($stocks), array_keys($display)));

        // foreach ($address_ids as $addr_id) {
        //     if (!is_numeric($addr_id)) continue;
        //     $addr_id = (int)$addr_id;

        //     $amount = isset($stocks[$addr_id]) ? (int)$stocks[$addr_id] : null;
        //     $on_display = isset($display[$addr_id]) ? (bool)$display[$addr_id] : false;

        //     $row = [];
        //     if (!is_null($amount))   $row['amount']     = $amount;
        //     $row['on_display'] = $on_display;

        //     $pairs[$addr_id] = $row;
        // }

        // if (empty($pairs)) return;

        // if (method_exists($variant, 'addresses')) {
        //     // merge sin quitar otros pivots
        //     $variant->addresses()->syncWithoutDetaching($pairs);

        //     // Si querés que un false de on_display actualice lo existente, hacemos updates explícitos:
        //     foreach ($pairs as $aId => $pivot) {
        //         $variant->addresses()->updateExistingPivot($aId, $pivot, false);
        //     }
        //     return;
        // }

        // // Fallback sin relación definida
        // $pivotTable = $this->guess_variant_address_pivot_table();

        // foreach ($pairs as $aId => $pivot) {
        //     $exists = \DB::table($pivotTable)
        //         ->where('article_variant_id', $variant->id)
        //         ->where('address_id', $aId)
        //         ->exists();

        //     if ($exists) {
        //         \DB::table($pivotTable)
        //             ->where('article_variant_id', $variant->id)
        //             ->where('address_id', $aId)
        //             ->update($pivot);
        //     } else {
        //         \DB::table($pivotTable)->insert(array_merge([
        //             'article_variant_id' => $variant->id,
        //             'address_id' => $aId,
        //         ], $pivot));
        //     }
        // }
    }


    /**
     * Sincroniza el stock por dirección para una variante.
     * $address_stocks = ['3' => 10, 'central' => 5, 'deposito_centro' => 2]
     */
    // protected function sync_variant_address_stocks(ArticleVariant $variant, array $address_stocks): void
    // {

    //     foreach ($address_stocks as $address_id => $stock) {
    //         $variant->addresses()->attach($address_id, [
    //             'amount'    => $stock,
    //         ]);
    //         $this->log('Se pusieron '.$stock.' en address_id: '.$address_id.' para variante '.$variant->variant_description);
    //     }
    // }

    /**
     * Resuelve un address_id a partir de una clave:
     * - numérico → id
     * - string → busca por code (si existe la columna) y luego por name (case-insensitive)
     */
    protected function resolve_address_id($addr_key): ?int
    {
        if ($addr_key === null || $addr_key === '') return null;

        // numérico => id directo
        if (is_numeric($addr_key)) {
            $id = (int)$addr_key;
            if (Address::where('id', $id)->exists()) return $id;
        }

        // buscar por code si existe la columna
        $address = null;
        $table = (new Address)->getTable();
        $hasCode = \Schema::hasColumn($table, 'code');

        if ($hasCode) {
            $address = Address::whereRaw('LOWER(code) = ?', [mb_strtolower((string)$addr_key)])->first();
            if ($address) return (int)$address->id;
        }

        // buscar por name
        $address = Address::whereRaw('LOWER(name) = ?', [mb_strtolower((string)$addr_key)])->first();
        if ($address) return (int)$address->id;

        // intento por nombre normalizado (snake, sin tildes)
        $norm = $this->normalize_key((string)$addr_key);
        $address = Address::whereRaw('LOWER(name) = ?', [$norm])->first();
        if ($address) return (int)$address->id;

        \Log::warning('No se encontró Address con clave', ['addr_key' => $addr_key]);
        return null;
    }

    protected function normalize_key(string $key): string
    {
        $key = \Illuminate\Support\Str::of($key)->lower()->snake()->value();
        $key = iconv('UTF-8', 'ASCII//TRANSLIT', $key);
        return preg_replace('/[^a-z0-9_]/', '', $key);
    }

    /**
     * Intenta adivinar el nombre de la tabla pivote variant-address.
     * Ajustalo si tu proyecto usa otro.
     */
    protected function guess_variant_address_pivot_table(): string
    {
        // Prioridad por nombres típicos
        $candidates = [
            'address_article_variant',
            'article_variant_address',
            'address_article_variants',
            'article_variant_addresses',
        ];
        foreach ($candidates as $t) {
            if (\Schema::hasTable($t)) return $t;
        }
        // fallback
        return 'address_article_variant';
    }


    /**
     * Encuentra el Article (ya persistido) a partir de los datos del cache
     * - Primero intenta por id si viene.
     * - Luego por bar_code, provider_code, name (ajustá estos nombres si en tu cache se llaman distinto).
     */
    protected function encontrar_articulo_model_desde_cache(array $art_cache): ?Article
    {
        if (!empty($art_cache['id'])) {
            $m = Article::find($art_cache['id']);
            if ($m) return $m;
        }

        $q = Article::query();

        if (!empty($art_cache['bar_code'])) {
            $m = (clone $q)->where('bar_code', $art_cache['bar_code'])->first();
            if ($m) return $m;
        }
        if (!empty($art_cache['provider_code'])) {
            $m = Article::where('provider_code', $art_cache['provider_code'])->first();
            if ($m) return $m;
        }
        if (!empty($art_cache['name'])) {
            $m = Article::where('name', $art_cache['name'])->first();
            if ($m) return $m;
        }

        return null;
    }

    /**
     * Extrae el array de properties desde el payload de la variante.
     * Soporta dos formatos:
     *   A) ['properties' => ['color'=>'Negro','talle'=>'42']]
     *   B) ['color'=>'Negro','talle'=>'42', 'price'=>..., 'stock'=>...]  (sin 'properties')
     */
    protected function extraer_props_de_payload(array $variant_payload): array
    {
        if (isset($variant_payload['properties']) && is_array($variant_payload['properties'])) {
            return $variant_payload['properties'];
        }
    }


    // function actualizar_cache() {
    //     $this->iniciar();

    //     $this->log('');
    //     $this->log('');
    //     $this->log('actualizar_cache');
    //     $this->log('');

    //     $index = ArticleIndexCache::get($this->user->id);
    //     $this->log('El cache esta asi:');
    //     $this->log(count($index['ids']).' ids');
    //     $this->log(count($index['bar_codes']).' bar_codes');
    //     $this->log(count($index['skus']).' skus');
    //     $this->log(count($index['provider_codes']).' provider_codes');
    //     $this->log(count($index['names']).' names');
    //     $this->log('');

    //     foreach ($this->articulos_creados_models as $article) {
    //         // $this->log('Entro con '.$article->id);
    //         ArticleIndexCache::update($article, $this->codigos_proveedor_repetidos);
    //     }

    //     foreach ($this->articulos_actualizados_models as $article) {
    //         ArticleIndexCache::update($article, $this->codigos_proveedor_repetidos);
    //     }
    //     $this->log('');
    //     $this->log('');
    //     $this->log('');

    //     $this->terminar('Actualizar Cache');
    // }

    /**
     * Agrega al indice de importacion (RAM) los articulos RECIEN CREADOS de este lote
     * y persiste ese avance al cache compartido de inmediato (merge, no pisa lo de otros
     * workers — ver ArticleIndexCache::persist()).
     *
     * Se llama apenas set_articulos_creados_models() les asignó su id real, ANTES de seguir
     * con el resto del lote (stock, price_types, discounts, variantes, etc.), para que un
     * fallo mas adelante en el mismo lote no deje estos articulos fuera del indice compartido.
     *
     * Los articulos ACTUALIZADOS (no creados) se agregan aparte en actualizar_cache(), al
     * cierre del lote — no hace falta adelantarlos porque ya existian en BD antes del lote,
     * osea ya estaban en el indice compartido desde que se construyo.
     *
     * @return void
     */
    function actualizar_cache_articulos_creados() {
        $this->iniciar();

        $this->log('');
        $this->log('');
        $this->log('actualizar_cache_articulos_creados');
        $this->log('');

        foreach ($this->articulos_creados_models as $article) {
            /*
             * Se pasa import_history_id (grupo 294, incidente Servian) SOLO aca: estos
             * son articulos que ESTA importacion acaba de crear, y es lo que permite a
             * un chunk posterior distinguirlos de un articulo que ya existia antes de
             * arrancar (ver ArticleIndexCache::matched_article_created_by_this_import()).
             * actualizar_cache(), mas abajo, es para articulos YA EXISTENTES: a
             * proposito no le pasa este dato.
             */
            ArticleIndexCache::update($article, $this->codigos_proveedor_repetidos, $this->import_history_id);
        }

        // Persistimos ya (merge con lo que haya en el cache compartido) para no perder estos ids si el lote falla después.
        ArticleIndexCache::persist($this->user->id, 30);

        $this->terminar('Actualizar Cache (articulos creados)');
    }

    function actualizar_cache() {
        $this->iniciar();

        $this->log('');
        $this->log('');
        $this->log('actualizar_cache');
        $this->log('');

        // Importante: usar el índice memoizado (RAM) y evitar get/put repetidos
        $index = ArticleIndexCache::get_index($this->user->id);

        $this->log('El cache esta asi:');
        $this->log(count($index['ids']).' ids');
        $this->log(count($index['bar_codes']).' bar_codes');
        $this->log(count($index['skus']).' skus');
        $this->log(count($index['provider_codes']).' provider_codes');
        $this->log(count($index['names']).' names');
        $this->log('');

        /*
         * Los articulos CREADOS ya se agregaron y persistieron al cache compartido en
         * actualizar_cache_articulos_creados() (llamado desde guardar_articulos(), apenas
         * tuvieron su id real). No se repite acá: ArticleIndexCache::update() no es
         * idempotente para provider_codes (apendea sin dedupe), y llamarlo dos veces para
         * el mismo articulo generaria ids duplicados en esa sección del indice.
         */
        foreach ($this->articulos_actualizados_models as $article) {
            ArticleIndexCache::update($article, $this->codigos_proveedor_repetidos);
        }

        // ✅ Persistimos (merge con lo que haya en el cache compartido)
        ArticleIndexCache::persist($this->user->id, 30);

        $this->log('');
        $this->log('');
        $this->log('');

        $this->terminar('Actualizar Cache');
    }

    /**
     * Persiste en bloque (insert masivo, sin foreach de create()) los conflictos detectados
     * por ProcessRow durante este chunk: identificadores ambiguos, placeholders descartados
     * y filas sin identificador utilizable (prompt 02, grupo 229).
     *
     * También actualiza conflicts_count en ArticleImportResult (chunk) e ImportHistory
     * (total del import) con increment(), no con lectura-escritura: los chunks de un mismo
     * import pueden solaparse y una lectura-escritura pierde conteos.
     *
     * No hace nada si no se recibió un ProcessRow (compatibilidad con instanciaciones
     * previas al prompt 02) o si el chunk no tuvo conflictos.
     *
     * @return void
     */
    protected function persistir_conflictos(): void
    {
        $this->iniciar();

        if (is_null($this->process_row)) {
            $this->terminar('persistir_conflictos (sin process_row, se omite)');
            return;
        }

        // Detalle acumulado en memoria por ProcessRow durante el procesamiento del chunk.
        $conflictos = $this->process_row->get_conflictos();

        if (count($conflictos) === 0) {
            $this->terminar('persistir_conflictos (sin conflictos)');
            return;
        }

        $ahora = now();
        $rows  = [];

        /*
         * Los tipos informativos (ImportConflict::TIPOS_QUE_NO_CUENTAN) se persisten
         * igual, para el detalle del historial, pero NO suman a conflicts_count.
         *
         * conflicts_count son los "problemas para revisar" que muestra el botón del
         * historial de importaciones (y la red de seguridad del mensaje de resultado,
         * ArticleImportHelper::mensaje_de_resultado()). NO son "filas que no se pudieron
         * procesar": de todos los tipos, el único que seguro deja la fila afuera es
         * 'ambiguo' (ver el docblock de ImportConflict).
         *
         * 'fila_sobrescrita' (prompt 03, grupo 265) es una fila que SE RESOLVIO bien
         * (última fila gana): si sumara, cualquier Excel con un código repetido mostraría
         * problemas que no hay nada que corregir. Se cuenta aparte y se excluye del
         * incremento. NO "arreglar" esto sumándolo de nuevo: es a propósito.
         *
         * 'columna_de_precio_ignorada' (misión 44) está en la misma situación por el
         * mismo motivo: la fila se procesó bien y se aplicó todo menos una columna de
         * precio, porque el artículo ya se maneja por la otra.
         */
        $tipos_que_no_cuentan = ImportConflict::TIPOS_QUE_NO_CUENTAN;

        $conflictos_que_cuentan_para_el_historial = 0;

        foreach ($conflictos as $c) {

            if (!in_array($c['tipo'], $tipos_que_no_cuentan, true)) {
                $conflictos_que_cuentan_para_el_historial++;
            }

            $rows[] = [
                'import_history_id'        => $this->import_history_id,
                'article_import_result_id' => $this->article_import_result_id,
                'fila'                     => $c['fila'],
                'fila_ganadora'            => isset($c['fila_ganadora']) ? $c['fila_ganadora'] : null,
                'tipo'                     => $c['tipo'],
                'campo'                    => $c['campo'],
                'valor'                    => $c['valor'],
                'article_ids'              => is_null($c['article_ids'])
                                                ? null
                                                : json_encode($c['article_ids']),
                'nombre_excel'             => $c['nombre_excel'],
                'created_at'               => $ahora,
                'updated_at'               => $ahora,
            ];
        }

        /* Insert por bloques para no reventar el max_allowed_packet en excels con miles de conflictos. */
        foreach (array_chunk($rows, 500) as $bloque) {
            ImportConflict::insert($bloque);
        }

        /* Contadores atomicos (SET col = col + N): hay lotes concurrentes procesando el mismo import. */
        if (!is_null($this->article_import_result_id) && $conflictos_que_cuentan_para_el_historial > 0) {
            ArticleImportResult::where('id', $this->article_import_result_id)
                ->increment('conflicts_count', $conflictos_que_cuentan_para_el_historial);
        }

        if (!is_null($this->import_history_id) && $conflictos_que_cuentan_para_el_historial > 0) {
            ImportHistory::where('id', $this->import_history_id)
                ->increment('conflicts_count', $conflictos_que_cuentan_para_el_historial);
        }

        $this->log('Se persistieron '.count($rows).' conflictos de importacion');

        $this->terminar('Persistir conflictos de importacion');
    }


    protected function upsert_provider_relations(array $buffer, int $chunk_size = 2000): void
    {
        if (empty($buffer)) {
            return;
        }

        $this->log('upsert_provider_relations para buffer:');
        if (config('app.APP_ENV') == 'local') {
            $this->log($buffer);
        }

        // ✅ OJO: ajustá el nombre real de la tabla pivot si es distinto.
        // Comúnmente: article_provider, article_provider, article_provider_relation, etc.
        $pivot_table = 'article_provider';

        $rows = [];
        $now = now();

        /* Pares (article_id, provider_id, pivot_data) de ACTUALIZADOS cuyo diff hay que registrar. */
        $pares_a_trackear = [];

        foreach ($buffer as $article_id => $providers) {
            foreach ($providers as $provider_id => $pivot_data) {

                /*
                 * Solo trackeamos pivots de artículos actualizados (no creados). El SELECT del
                 * estado previo es uno solo para todo el lote (ver abajo).
                 */
                if (isset($this->articulos_para_actualizar_by_id[(int) $article_id])) {
                    $pares_a_trackear[] = [(int) $article_id, (int) $provider_id, $pivot_data];
                }

                $rows[] = [
                    'article_id'    => (int)$article_id,
                    'provider_id'   => (int)$provider_id,
                    'provider_code' => $pivot_data['provider_code'] ?? null,
                    'cost'          => $pivot_data['cost'] ?? null,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ];
            }
        }

        // Estado previo de los pivots (un SELECT por lote) ANTES del upsert, para el rollback.
        $this->track_provider_pivots_en_lote($pares_a_trackear);

        // Upsert por tandas para no armar un query gigante
        foreach (array_chunk($rows, $chunk_size) as $chunk) {
            \DB::table($pivot_table)->upsert(
                $chunk,
                ['article_id', 'provider_id'],
                ['provider_code', 'cost', 'updated_at']
            );
        }
    }
    

    /**
     * Registra el diff de descuentos o recargos (% o amount) de varios artículos leyendo el
     * estado previo en DB con UN solo SELECT para todo el lote (antes: uno por artículo).
     *
     * El `old` de cada artículo es exactamente el de antes (los valores de la columna que no son
     * null, como floats, en orden de id) y el `new` sale del diff que ya calculó ProcessRow (o se
     * reconstruye desde el cache de inserción si no vino). El cache de cada artículo se toma del
     * mapa por id (las entradas vivas del lote, ya fusionadas por "última fila gana").
     *
     * @param array  $article_ids  artículos con diff de este tipo, en el orden del lote
     * @param string $relation     'discounts' o 'surchages'
     * @param string $diff_key     ej: discounts_percent, surchages_amount
     * @param string $table        article_discounts o article_surchages
     * @param string $column       percentage o amount
     * @return void
     */
    protected function track_discounts_or_surchages_en_lote(
        array $article_ids,
        string $relation,
        string $diff_key,
        string $table,
        string $column
    ): void {
        if (empty($this->import_history_id) || count($article_ids) === 0) {
            return;
        }

        /* Valores actuales en DB antes del DELETE (estado previo al import), un SELECT por lote. */
        $previos = RelacionesEnLote::valores_previos($table, $column, $article_ids);

        foreach ($article_ids as $article_id) {

            $article_id = (int) $article_id;

            if (!isset($this->articulos_para_actualizar_by_id[$article_id])) {
                continue;
            }

            $article_cache = $this->articulos_para_actualizar_by_id[$article_id];

            $old_values = isset($previos[$article_id]) ? $previos[$article_id] : [];

            /*
             * Valores nuevos: preferimos el diff ya calculado en ProcessRow; si no existe,
             * reconstruimos desde el cache de inserción.
             */
            $new_values = $this->extract_relation_diff_new_values($article_cache, $relation, $diff_key);

            if (empty($new_values)) {
                $new_values = $this->build_discounts_or_surchages_new_values_from_cache(
                    $article_cache,
                    $relation,
                    $column === 'percentage' ? '%' : 'amount'
                );
            }

            $this->record_relation_diff($article_id, $diff_key, $old_values, $new_values);
        }
    }

    /**
     * Extrae el array "new" de un diff de relación anidado en discounts/surchages del cache.
     *
     * @param array  $article_cache
     * @param string $relation   discounts o surchages
     * @param string $diff_key   ej: discounts_percent
     * @return array
     */
    protected function extract_relation_diff_new_values(array $article_cache, string $relation, string $diff_key): array
    {
        if (empty($article_cache[$relation]) || !is_array($article_cache[$relation])) {
            return [];
        }

        $nested_diff_key = '__diff__' . $diff_key;

        foreach ($article_cache[$relation] as $entry) {
            if (isset($entry[$nested_diff_key]['new']) && is_array($entry[$nested_diff_key]['new'])) {
                return $entry[$nested_diff_key]['new'];
            }
        }

        return [];
    }

    /**
     * Reconstruye los valores nuevos de descuentos/recargos desde el cache de inserción.
     *
     * @param array  $article_cache
     * @param string $relation
     * @param string $value_type  '%' o 'amount'
     * @return array
     */
    protected function build_discounts_or_surchages_new_values_from_cache(
        array $article_cache,
        string $relation,
        string $value_type
    ): array {
        if (empty($article_cache[$relation]) || !is_array($article_cache[$relation])) {
            return [];
        }

        $new_values = [];

        foreach ($article_cache[$relation] as $entry) {
            if (!isset($entry['type']) || $entry['type'] !== $value_type) {
                continue;
            }

            $nested_key = '__diff__' . $relation . ($value_type === '%' ? '_percent' : '_amount');

            if (!isset($entry[$nested_key]['new']) || !is_array($entry[$nested_key]['new'])) {
                continue;
            }

            foreach ($entry[$nested_key]['new'] as $new_item) {
                if (is_array($new_item) && isset($new_item['value'])) {
                    $new_values[] = $new_item;
                } else {
                    $new_values[] = (float) $new_item;
                }
            }
        }

        return $new_values;
    }

    /**
     * Registra el diff de las listas de precio (pivot article_price_type) de todos los pares del
     * lote antes del UPDATE masivo, con UN solo SELECT (antes: uno por par artículo × lista).
     *
     * Mismo criterio que antes por par: si el pivot no existe no se registra nada (el par nuevo
     * lo termina insertando setFinalPrice); si existe y no cambió ni percentage ni final_price,
     * tampoco; si cambió, `old` = {percentage, final_price} del pivot y `new` = los valores
     * crudos normalizados a float/null.
     *
     * @param array $pares [[article_id, price_type_id, new_percentage, new_final_price], …]
     *                     (percentage/final_price crudos, antes de normalizar a 'NULL')
     * @return void
     */
    protected function track_price_types_en_lote(array $pares): void
    {
        if (empty($this->import_history_id) || count($pares) === 0) {
            return;
        }

        $previos = RelacionesEnLote::pivots_de_listas_previos($pares);

        foreach ($pares as $par) {

            $article_id      = (int) $par[0];
            $price_type_id   = (int) $par[1];
            $new_percentage  = $par[2];
            $new_final_price = $par[3];

            $clave = $article_id.'-'.$price_type_id;

            if (!isset($previos[$clave])) {
                continue;
            }

            $existing_pivot = $previos[$clave];

            $old_values = [
                'percentage'  => $existing_pivot->percentage,
                'final_price' => $existing_pivot->final_price,
            ];

            $new_values = [
                'percentage'  => ($new_percentage === '' || is_null($new_percentage) || $new_percentage === 'NULL')
                    ? null
                    : (float) $new_percentage,
                'final_price' => ($new_final_price === '' || is_null($new_final_price) || $new_final_price === 'NULL')
                    ? null
                    : (float) $new_final_price,
            ];

            /*
             * Solo registramos si hubo cambio real en percentage o final_price.
             */
            if (
                (string) ($old_values['percentage'] ?? '') === (string) ($new_values['percentage'] ?? '')
                && (string) ($old_values['final_price'] ?? '') === (string) ($new_values['final_price'] ?? '')
            ) {
                continue;
            }

            $this->record_relation_diff(
                $article_id,
                'price_type_' . $price_type_id,
                $old_values,
                $new_values
            );
        }
    }

    /**
     * Registra el diff del pivot article_provider de todos los pares del lote antes del upsert,
     * con UN solo SELECT (antes: uno por par artículo × proveedor). Mismo criterio por par que
     * antes: sin pivot previo no se registra; sin cambio en provider_code/cost tampoco.
     *
     * @param array $pares [[article_id, provider_id, pivot_data], …]  (pivot_data: provider_code y cost)
     * @return void
     */
    protected function track_provider_pivots_en_lote(array $pares): void
    {
        if (empty($this->import_history_id) || count($pares) === 0) {
            return;
        }

        $previos = RelacionesEnLote::pivots_de_proveedor_previos($pares);

        foreach ($pares as $par) {

            $article_id  = (int) $par[0];
            $provider_id = (int) $par[1];
            $pivot_data  = $par[2];

            $clave = $article_id.'-'.$provider_id;

            if (!isset($previos[$clave])) {
                continue;
            }

            $existing_pivot = $previos[$clave];

            $old_values = [
                'provider_id'   => $provider_id,
                'provider_code' => $existing_pivot->provider_code,
                'cost'          => $existing_pivot->cost,
            ];

            $new_values = [
                'provider_code' => $pivot_data['provider_code'] ?? null,
                'cost'          => $pivot_data['cost'] ?? null,
            ];

            if (
                (string) ($old_values['provider_code'] ?? '') === (string) ($new_values['provider_code'] ?? '')
                && (string) ($old_values['cost'] ?? '') === (string) ($new_values['cost'] ?? '')
            ) {
                continue;
            }

            $this->record_relation_diff($article_id, 'provider_pivot', $old_values, $new_values);
        }
    }

    /**
     * Fusiona un diff de relación en el cache del artículo (`__diff__<clave> => {old, new}`,
     * primer old gana).
     *
     * Antes además llamaba a ImportChangeRecorder::logRelationUpdated(), que buscaba el artículo
     * en el pivot `article_actualizados_import_history` (nivel ImportHistory) para actualizarlo:
     * ese pivot no lo escribe nadie, así que eran dos consultas por diff para no encontrar nada.
     * Se sacó (misión importacion-excel-motor-rapido, 24/9/2026).
     *
     * @param int    $article_id
     * @param string $diff_key
     * @param mixed  $old_value
     * @param mixed  $new_value
     * @return void
     */
    protected function record_relation_diff(int $article_id, string $diff_key, $old_value, $new_value): void
    {
        if (empty($this->import_history_id)) {
            return;
        }

        /*
         * Fusionamos en el cache del chunk (las entradas vivas, ver indexar_actualizados_por_id()).
         * get_articulos_para_actualizar() expone ese cache con los diffs puestos.
         */
        if (isset($this->articulos_para_actualizar_by_id[$article_id])) {
            ImportChangeRecorder::mergeRelationDiffIntoArticleProps(
                $this->articulos_para_actualizar_by_id[$article_id],
                $diff_key,
                $old_value,
                $new_value
            );
        }
    }

    /**
     * Arma (o rearma) el mapa article_id => referencia a la entrada del cache de actualización.
     *
     * Se llama en el constructor y otra vez después de
     * merge_articulos_para_actualizar_ultima_fila_gana(), que reemplaza el array entero: sin el
     * rearmado las referencias quedaban apuntando a los elementos del array viejo y los diffs de
     * relaciones que registra record_relation_diff() se fusionaban en arrays huérfanos.
     *
     * @return void
     */
    protected function indexar_actualizados_por_id(): void
    {
        $this->articulos_para_actualizar_by_id = [];

        foreach ($this->articulos_para_actualizar_CACHE as $index => $article_row) {
            if (is_array($article_row) && !empty($article_row['id'])) {
                $this->articulos_para_actualizar_by_id[(int) $article_row['id']] = &$this->articulos_para_actualizar_CACHE[$index];
            }
        }
    }

    /**
     * El cache de actualización tal como quedó al cerrar el lote: fusionado por id ("última fila
     * gana") y con los diffs de relaciones (`__diff__discounts_*`, `__diff__surchages_*`,
     * `__diff__price_type_<id>`, `__diff__provider_pivot`) fusionados por record_relation_diff().
     *
     * 🔴 Hoy ArticleImport::collection() serializa al pivot del chunk la copia de ProcessRow
     * (getArticulosParaActualizar()), que nunca recibe estos diffs; por eso el rollback no
     * restaura relaciones de artículos actualizados. Este getter es el punto donde se puede
     * cablear eso cuando se decida (una línea en ArticleImport), sin tocar nada más.
     *
     * @return array
     */
    public function get_articulos_para_actualizar(): array
    {
        return $this->articulos_para_actualizar_CACHE;
    }

    /**
     * Devuelve los IDs de artículos creados cuyo bar_code o provider_code ya existía en BD.
     * El array puede estar vacío si no hubo artículos con código repetido en este chunk.
     *
     * @return array
     */
    public function get_articulos_creados_con_codigo_repetido_ids(): array
    {
        return $this->articulos_creados_con_codigo_repetido_ids ?? [];
    }

    function log($text) {
        if (config('app.APP_ENV') == 'local') {
            Log::info($text);
        }
    }
}
