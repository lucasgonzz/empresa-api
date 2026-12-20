<?php

namespace App\Http\Controllers\CommonLaravel;

use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\AssignedClientsScopeHelper;
use App\Http\Controllers\Helpers\ColumnFiltersHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\ExtraFiltersHelper;
use App\Http\Controllers\Helpers\GlobalSearchMatchesHelper;
use App\Http\Controllers\Helpers\GlobalSearchQueryHelper;
use App\Http\Controllers\Helpers\sale\ListadoVentasHelper;
use App\Http\Controllers\Helpers\sale\SaleArticlesEagerLoadHelper;
use App\Http\Controllers\Helpers\ArticleEquivalenceHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Http\Controllers\Helpers\VenderSearchHelper;
use App\Http\Controllers\Helpers\caja\CajaVisibilidadHelper;
use App\Models\Caja;
use App\Http\Controllers\Helpers\client\AcopioPendienteClientesHelper;
use App\Models\Article;
use App\Models\Client;
use App\Models\CurrentAcount;
use App\Models\Provider;
use App\Services\Compras\CodigosDeProveedor;
use App\Services\Filter\FilterHistoryService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class SearchController extends Controller
{
    /**
     * @param bool $return_raw_models Si true (solo uso interno), devuelve la colección/paginador sin armar JSON ni log de historial.
     */
    /**
     * Query base del modelo, con el filtro por usuario SOLO si la tabla lo admite.
     *
     * 🔴 NO TODAS LAS TABLAS SON POR USUARIO, Y APLICARLES EL FILTRO ES UN 500.
     *
     * `current_acount_payment_methods`, por ejemplo, es un catalogo GLOBAL de la base: no tiene
     * columna `user_id` y su propio index() no filtra. Cuando el buscador le aplicaba el filtro
     * igual, el `paginate()` de mas abajo reventaba con
     *
     *     SQLSTATE[42S22]: Unknown column 'user_id' in 'WHERE'
     *     (select count(*) as aggregate from `current_acount_payment_methods` where `user_id` = 2700)
     *
     * Medido en la produccion de masquito el 3/9/2026: diez veces en un solo dia, y le pasa a
     * cualquier cliente en 4.x que abra ese buscador.
     *
     * Es la misma clase de problema que ya estaba resuelta para `withAll()` unas lineas mas abajo,
     * y por el mismo motivo: este endpoint dejo de usarse a mano y ahora lo dispara el listado por
     * defecto de cada modulo con solo entrar, asi que llega a modelos a los que antes nadie lo
     * llevaba. Aquello se blindo con method_exists; esto faltaba.
     *
     * ⚠️ Que una tabla global no se filtre NO afloja ningun aislamiento entre clientes: cada
     * cliente tiene su propia base de datos. El `user_id` de estas tablas separa a los usuarios de
     * UN mismo comercio, y las que no lo tienen es porque su contenido es del comercio entero.
     *
     * 🔴 GANCHO OPT-IN `scopeDelDuenoConGlobales($query, $user_id)` (misión
     * movimientos-deposito-auditoria, 3/10/2026). Hay tablas que mezclan filas GLOBALES del
     * sistema (`user_id` NULL) con filas propias de cada dueño: `deposit_movement_statuses` tiene los
     * fijos "En proceso" y "Recibido" con `user_id` NULL más los estados que crea cada comercio.
     * Con el filtro de siempre (`user_id = dueño`) los fijos no salían, y el ABM de estados —que
     * lista por `global-search`— quedaba vacío (medido en vivo). El modelo que define ese scope
     * decide su propio filtro (dueño + globales); para CUALQUIER otro modelo esto no cambia nada:
     * sigue exactamente el camino de abajo.
     *
     * @param  string  $model_name  Clase del modelo, con namespace.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function query_base_del_modelo($model_name)
    {
        $instancia = new $model_name();

        // Opt-in: solo los modelos que definen el scope (hoy, DepositMovementStatus).
        if (method_exists($instancia, 'scopeDelDuenoConGlobales')) {
            return $model_name::delDuenoConGlobales($this->userId());
        }

        if (! Schema::hasColumn($instancia->getTable(), 'user_id')) {
            return $model_name::query();
        }

        return $model_name::where('user_id', $this->userId());
    }

    /**
     * Misión cajas-permisos-claros (ticket 167 de Trama): el buscador de Tesorería respeta la regla de
     * visibilidad de cajas. Sin esto, un empleado escribía en el buscador y le aparecían las cajas de
     * otras sucursales aunque el listado las ocultara (la SPA ignora su filtro cuando hay búsqueda).
     * Sólo actúa sobre `Caja` y sobre empleados no administradores; para todo lo demás devuelve la
     * query tal cual. No se aplica a `searchFromModal`: ese es catálogo de selección.
     *
     * @param \Illuminate\Database\Eloquent\Builder $models Query base del modelo.
     * @param string $model_name Clase del modelo, con namespace.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function acotar_cajas_a_tesoreria($models, $model_name)
    {
        $auth_user = $this->user(false);

        if (is_null($auth_user)) {
            return $models;
        }

        // Misión soporte-t249-m81: gastos y transferencias también se acotan por las cajas que involucran.
        if ($model_name === \App\Models\Expense::class) {
            return CajaVisibilidadHelper::acotar_gastos_a_tesoreria($models, $this->userId(), $auth_user);
        }

        if ($model_name === \App\Models\MovimientoEntreCaja::class) {
            return CajaVisibilidadHelper::acotar_transferencias_a_tesoreria($models, $this->userId(), $auth_user);
        }

        if ($model_name !== Caja::class) {
            return $models;
        }

        return CajaVisibilidadHelper::acotar_a_tesoreria($models, $auth_user);
    }

    /**
     * Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo busca entre los suyos. Acota la
     * consulta de `Client` (por su vendedor), de `CurrentAcount` (movimientos de sus clientes; los de proveedores no
     * cambian) y de `CreditAccount` (cuentas de sus clientes). Para cualquier otro modelo, o para quien no está
     * limitado (dueño, administrador, opción apagada), devuelve la consulta tal cual.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $models      Query base del modelo.
     * @param  string                                    $model_name  Clase del modelo, con namespace.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function acotar_a_clientes_asignados($models, $model_name)
    {
        return AssignedClientsScopeHelper::scope_for_model($models, $model_name);
    }

    function search(Request $request, $model_name_param, $_filters = null, $paginate = 0, $return_used_filters = false, $return_raw_models = false, $return_query = false) {
        $model_name = GeneralHelper::getModelName($model_name_param);
        $models = $this->acotar_a_clientes_asignados(
            $this->acotar_cajas_a_tesoreria($this->query_base_del_modelo($model_name), $model_name),
            $model_name
        );

        $auth_user = $this->user(false);
        if (!is_null($auth_user)) {
            Log::info('------------------------');
            Log::info($this->user(false)->name.' esta haciendo un filtrado de '.$model_name_param);
        }

        if (is_null($_filters) || $_filters == 'null') {
            $filters = $request->filters;
        } else {
            $filters = $_filters;
        }

        if ($request->papelera) {
            $models = $models->whereNotNull('deleted_at')
                            ->withTrashed();
        }
        
        // Log::info('filters:');
        // Log::info($filters);

        $column_filters_result = ColumnFiltersHelper::apply($models, $filters, $model_name_param, $model_name);
        $models = $column_filters_result['models'];
        $used_filters = $column_filters_result['used_filters'];

        /*
         * 🔴 GANCHO OPT-IN DE LA PANTALLA DE VENTAS (mision alcance-de-ventas-caminos-faltantes,
         * 16/10/2026). Solo si el modelo es `sale`, el cuerpo trae la marca `ventas_pantalla` y NO es una
         * llamada interna (`$return_raw_models` / `$return_used_filters`: el Excel, la papelera, las
         * masivas): aplica el recorte de dias, la base de Ventas, el alcance de permisos y los filtros de
         * pantalla, y devuelve los totales del mismo conjunto. Para cualquier otro modelo, o sin la marca,
         * no hace NADA: la respuesta es la de siempre, byte a byte. Esta ruta es generica y la comparten
         * Deposito, Por entregar, Por estado y "Ventas del articulo", que tienen permisos propios y no
         * se acotan: por eso la marca. Va despues de los filtros de columna y antes del orderBy/paginate.
         * La regla vive en ListadoVentasHelper, no aca.
         */
        $totales_de_pantalla = null;

        if ($model_name_param === 'sale'
            && !$return_raw_models
            && !$return_used_filters
            && ListadoVentasHelper::tiene_marca_de_pantalla($request)) {

            $de_pantalla = ListadoVentasHelper::para_busqueda($models, $request, $this->userId());
            $models = $de_pantalla['conjunto'];
            $totales_de_pantalla = $de_pantalla['totales'];
        }

        if ($model_name_param == 'article') {
            $models = $models->where('status', 'active');
        }
        $models = $models->withAll()
                        ->orderBy('created_at', 'DESC');

        // Desempate por clave primaria, mismo motivo que en globalSearch: `created_at` se repite
        // en todo catálogo importado en lote, y con LIMIT/OFFSET sobre una clave con empates MySQL
        // puede devolver la misma fila en dos páginas. Por acá pagina la papelera de cada módulo.
        $tabla_del_modelo = (new $model_name())->getTable();
        $clave_primaria = (new $model_name())->getKeyName();

        if (Schema::hasColumn($tabla_del_modelo, $clave_primaria)) {
            $models = $models->orderBy($clave_primaria, 'DESC');
        }

        if ($model_name_param === 'sale') {
            SaleArticlesEagerLoadHelper::apply_images_if_preferred($models, $this->userId());
        }

        // Uso interno de la masiva: el mismo WHERE/orden, antes de hidratar el catálogo entero.
        if ($return_query) {
            return ['query' => $models, 'used_filters' => $used_filters];
        }

        if ($paginate) {
            $per_page = (int) $request->input('per_page', 50);
            if ($per_page < 1) {
                $per_page = 5;
            }
            if ($per_page > 200) {
                $per_page = 200;
            }

            // Página del QUERY STRING, explícita. Misma razón que en globalSearch: si un `page` se
            // cuela en el cuerpo del POST, $request->input() lo prefiere por sobre el de la URL y
            // la paginación se rompe entera sin ningún error. Acá todavía no pasó -ningún
            // consumidor manda `page` en el cuerpo hoy-, pero el endpoint queda blindado igual:
            // el mismo error ya se cometió una vez en el endpoint de al lado.
            $pagina_pedida = (int) $request->query('page', 1);

            if ($pagina_pedida < 1) {
                $pagina_pedida = 1;
            }

            $models = $models->paginate($per_page, ['*'], 'page', $pagina_pedida);

            if ($model_name_param === 'client'
                && !$return_raw_models
                && !$return_used_filters
                && !$request->papelera
                && $request->boolean('clientes_acopio_pendiente')) {
                AcopioPendienteClientesHelper::agregar_a_pagina($models->getCollection());
            }
        } else {
            $models = $models->get();
        }

        if ($return_raw_models) {
            return $models;
        }

        // Log::info('Resultado de la busqueda: '.count($models).' modelos');
        // Log::info('-------------------');

        if ($model_name_param == 'article') {

            Log::info('used_filters:');
            Log::info($used_filters);

            FilterHistoryService::log_action([
                'user_id'             => $this->userId(true),
                'auth_user_id'        => $this->userId(false),
                'action'              => 'busqueda',
                'model_name'          => 'article',
                'filtrados_count'     => count($models),
                'afectados_count'     => 0,
                'used_filters'        => $used_filters,
            ]);
        }

        if (is_null($_filters)) {

            $respuesta = ['models' => $models];

            /* `totales` SOLO con la marca de la pantalla de Ventas: para cualquier otro caso, la clave no existe. */
            if (!is_null($totales_de_pantalla)) {
                $respuesta['totales'] = $totales_de_pantalla;
            }

            return response()->json($respuesta, 200);
        } else {

            if ($return_used_filters) {
                return [
                    'models'        => $models,
                    'used_filters'  => $used_filters,
                ];
            }

            /*
             * Con la marca y paginado (`search/sale/null/1`, el que usa la busqueda por N° de factura)
             * la respuesta es el MISMO JSON del paginador mas la clave `totales` al lado de
             * `data` / `total` / `last_page`. Sin paginar (`get()`) no hay paginador al que sumarle
             * nada y la lista se devuelve como siempre.
             */
            if (!is_null($totales_de_pantalla) && $models instanceof LengthAwarePaginator) {
                return response()->json(array_merge($models->toArray(), ['totales' => $totales_de_pantalla]), 200);
            }

            return $models;
        }
    }

    /**
     * Crea un modelo "al vuelo" desde el buscador, cuando el usuario escribe un valor
     * que todavia no existe (ej: escribe una localidad nueva en el buscador de localidades).
     *
     * @param Request $request Trae user_id implicito, depends_on_key/depends_on_value opcional
     *                         (para completar la dependencia, ej: category_id de una sub categoria)
     *                         y properties_to_set (pares key/value adicionales que arma el front).
     * @param string $_model_name Nombre del modelo en singular (ej: 'combo', 'location').
     * @param string $property Propiedad que se esta buscando/creando (ej: 'name').
     * @param string $query Valor tipeado por el usuario que no matcheo ningun resultado existente.
     * @return \Illuminate\Http\JsonResponse 201 con el modelo creado, o 422 si faltan datos obligatorios.
     */
    function saveIfNotExist(Request $request, $_model_name, $property, $query) {
        $model_name = GeneralHelper::getModelName($_model_name);
        $data = [];
        // Calculo de nombre de tabla en plural (regla existente: termina en 'y' -> 'ies', si no + 's').
        if (substr($_model_name, strlen($_model_name)-1) == 'y') {
            $model_name_plural = substr($_model_name, 0, strlen($_model_name)-1).'ies';
        } else {
            $model_name_plural = $_model_name.'s';
        }

        $data['user_id'] = $this->userId();
        $data[$property] = $query;

        /** num solo si la tabla realmente tiene la columna: saveIfNotExist es generico y hay modelos sin num. */
        if (Schema::hasColumn($model_name_plural, 'num')) {
            $data['num'] = $this->num($model_name_plural);
        }

        /** La dependencia del buscador (ej: category_id al crear una sub categoria) llega en el mismo par que ya usa searchFromModal. */
        if ($request->filled('depends_on_key') && $request->filled('depends_on_value')) {
            $data[$request->depends_on_key] = $request->depends_on_value;
        }

        // Propiedades adicionales que arma el front (por modelo). Se saltean las que no traen
        // 'key' o cuyo 'value' viene vacio, para no pisar defaults de columnas numericas con ''.
        $properties_to_set = $request->input('properties_to_set', []);
        if (is_array($properties_to_set)) {
            foreach ($properties_to_set as $property_to_set) {
                if (!is_array($property_to_set) || !isset($property_to_set['key'])) {
                    continue;
                }
                if (!isset($property_to_set['value']) || $property_to_set['value'] === '') {
                    continue;
                }
                $data[$property_to_set['key']] = $property_to_set['value'];
            }
        }

        try {

            // Intento de creacion real. Si la base rechaza el insert (ej: columna NOT NULL sin valor),
            // se captura abajo en vez de dejar que explote como 500 mudo.
            $model = $model_name::create($data);

        } catch (QueryException $e) {

            // Log con el payload completo para poder diagnosticar el proximo caso sin adivinar.
            Log::info('saveIfNotExist fallo para '.$_model_name.'. Data: '.json_encode($data).'. Error: '.$e->getMessage());

            return response()->json([
                'message' => 'No se pudo crear '.$_model_name.' porque faltan datos obligatorios. Cargalo desde su formulario completo.',
            ], 422);
        }

        if (
            $_model_name == 'client'
            || $_model_name == 'provider'
        ) {

            CreditAccountHelper::crear_credit_accounts($_model_name, $model->id);

        }

        return response()->json(['model' => $this->fullModel($_model_name, $model->id)], 201);
    }


    /**
     * Buscador de los modales (el input con lupa de un select/search de formulario): texto libre
     * contra las columnas que manda la SPA en `props_to_filter`, OR entre columnas y AND de palabras
     * adentro de cada una (num y bar_code por igualdad).
     *
     * 🔴 `props_to_filter` SALE DEL PEDIDO Y SON NOMBRES DE COLUMNA (mision
     * filtros-key-sin-inyeccion, 5/10/2026). Hasta esa fecha cada prop se concatenaba en un
     * `whereRaw($prop.' LIKE ?')`: estar adentro de un where(closure) no alcanzaba, porque una prop
     * como "name)) OR ((1=1" cierra los parentesis del closure y la condicion de dueño queda afuera.
     * Ahora cada prop tiene que ser una columna real de la tabla (la misma regla de
     * ColumnFiltersHelper, una sola consulta de columnas) y la que no lo es SE IGNORA: es un
     * buscador de texto libre, no una masiva, y es el mismo criterio que ya aplica
     * GlobalSearchQueryHelper a sus props. `depends_on_key` va por where(), que envuelve el
     * identificador: no tiene el mismo problema.
     *
     * @param  Request  $request
     * @param  string   $model_name_param
     * @return \Illuminate\Http\JsonResponse
     */
    function searchFromModal(Request $request, $model_name_param) {
        $model_name = GeneralHelper::getModelName($model_name_param);
        // Misión soporte-t241-m78: cuentas y movimientos se acotan a los clientes asignados del limitado (los clientes
        // son el catálogo de selección completo y se resuelven al paginar, sin los saldos ajenos).
        $models = $this->query_base_del_modelo($model_name);

        if ($model_name !== Client::class) {
            $models = $this->acotar_a_clientes_asignados($models, $model_name);
        }

        $models = $models->withAll();

        // Solo las props que son columnas reales, con su nombre real.
        $columnas_del_modelo = ColumnFiltersHelper::columnas_de_la_tabla($model_name);
        $props_validas = [];

        // ¿Es el limitado buscando clientes? Entonces vale la lista blanca de columnas (misión soporte-t241).
        $limitado_sobre_clientes = $model_name === Client::class && AssignedClientsScopeHelper::is_limited();

        foreach ((array) $request->props_to_filter as $prop_pedida) {
            $columna = ColumnFiltersHelper::columna_valida($prop_pedida, $columnas_del_modelo);

            // Limitado sobre clientes: sólo columnas de identificación (lista blanca); el resto se descarta.
            if (!is_null($columna)
                && !($limitado_sobre_clientes && !AssignedClientsScopeHelper::is_catalog_column($columna))) {
                $props_validas[] = $columna;
            }
        }

        // El pedido nombro props pero ninguna es columna: no hay donde buscar el texto, asi que no
        // matchea nada. Sin esto el where(closure) quedaba vacio, Laravel lo descarta y el modal
        // devolvia la lista entera del dueño como si hubiera coincidido. Sin props en el pedido el
        // comportamiento es el de siempre.
        $pidio_props = count((array) $request->props_to_filter) > 0;

        // El código completo sólo suma coincidencias si no se desactivó esa columna.
        $normalized_code = $model_name === Article::class
            ? CodigosDeProveedor::normalized_query_for_props($props_validas, (string) $request->query_value)
            : '';

        $models = $models->where(function ($query) use ($request, $props_validas, $pidio_props, $normalized_code) {

            if ($pidio_props && !count($props_validas)) {
                $query->whereRaw('1 = 0');
            }

            foreach ($props_validas as $prop_to_filter) {

                $query->orWhere(function ($subQuery) use ($prop_to_filter, $request) {
                    if ($prop_to_filter == 'num' || $prop_to_filter == 'bar_code') {
                        $subQuery->where($prop_to_filter, $request->query_value);
                        // Log::info($prop_to_filter.' igual a'.$request->query_value);
                    } else {
                        $keywords = explode(' ', $request->query_value);
                        foreach ($keywords as $keyword) {
                            // where() y no whereRaw(): la columna ya esta validada, y ademas
                            // Laravel la envuelve en backticks. No volver a concatenarla.
                            $subQuery->where($prop_to_filter, 'LIKE', "%$keyword%");
                            // Log::info($prop_to_filter.' contenga '.$keyword);
                        }
                    }
                });

            }

            if ($normalized_code !== '') {
                $query->orWhere(function ($sub) use ($normalized_code) {
                    CodigosDeProveedor::filter_normalized($sub, $normalized_code, $this->userId());
                });
            }

        });

        // El limitado sobre clientes sólo puede depender de una columna de identificación (comparación exacta).
        if (isset($request->depends_on_key)
            && (!$limitado_sobre_clientes || AssignedClientsScopeHelper::is_catalog_column($request->depends_on_key))) {
            $models->where($request->depends_on_key, $request->depends_on_value);
        }

        /**
         * Filtro opcional por sucursal que NO deja afuera a los que no tienen sucursal asignada.
         *
         * Regla unica del sistema (decision de Lucas, 11/8/2026): un cliente sin sucursal
         * asignada aparece en TODAS las sucursales.
         *
         * Por que no se reusa depends_on_key/depends_on_value: ese mecanismo hace un where
         * estricto sobre la columna, o sea exactamente lo contrario de lo decidido.
         *
         * Es opcional a proposito: sin el parametro (o con 0/vacio) la query queda igual que
         * antes de este cambio, asi que ningun otro modelo que use search-from-modal cambia
         * de comportamiento.
         */
        $address_id_con_nulos = (int) $request->input('address_id_con_nulos', 0);
        if ($address_id_con_nulos > 0) {
            $models->where(function ($subquery) use ($address_id_con_nulos) {
                $subquery->where('address_id', $address_id_con_nulos)
                        ->orWhereNull('address_id')
                        // El orWhere de 0 NO es redundante: el select "Sucursal" del formulario
                        // del cliente tiene value: 0 como valor inicial, asi que en la base
                        // conviven null y 0 para el mismo significado ("sin sucursal"). Sacarlo
                        // deja afuera a todos los clientes guardados desde ese formulario.
                        ->orWhere('address_id', 0);
            });
        }

        if ($model_name_param == 'article') {
            $models->where('status', 'active');
        }

        // 🔴 Este paginate no tenía NINGÚN order by. Sin orden explícito, MySQL puede devolver las
        // filas en cualquier orden -y uno distinto en cada consulta-, así que dos páginas del mismo
        // buscador podían traer la misma fila o saltearla. Se ordena por clave primaria, que es lo
        // único único que todo modelo tiene, y la página sale del query string como en el resto del
        // archivo (ver la nota larga en globalSearch).
        $tabla_modal = (new $model_name())->getTable();
        $clave_modal = (new $model_name())->getKeyName();

        if (Schema::hasColumn($tabla_modal, $clave_modal)) {
            $models = $models->orderBy($clave_modal, 'DESC');
        }

        $pagina_modal = (int) $request->query('page', 1);

        if ($pagina_modal < 1) {
            $pagina_modal = 1;
        }

        $models = $models->paginate(25, ['*'], 'page', $pagina_modal);

        // Misión soporte-t241-m78: catálogo de selección. El limitado ve a todos los clientes pero sin los saldos de
        // los que no tiene asignados (no hace nada para otros modelos ni para quien no está limitado).
        if ($model_name === Client::class) {
            AssignedClientsScopeHelper::strip_foreign_balances($models);
        }

        return response()->json(['models' => $models], 200);
    }

    /**
     * Buscador general unificado (view-header de todos los módulos).
     *
     * Evolución de `searchFromModal`: además de props propias del modelo (OR con AND de
     * keywords vía LIKE, igual criterio que `searchFromModal`), soporta OR contra props de
     * relaciones (`relation_props`, vía `orWhereHas`) y un AND de filtros extra por módulo
     * (`extra_filters`, ej. categoría / stock en el listado de artículos).
     *
     * Payload esperado (JSON body, POST):
     * - query_value    (string) Criterio de texto. OJO: se llama `query_value`, nunca `query`
     *                   (`$request->query` es una propiedad real de Symfony\Request, no un input).
     * - props           (array)  Columnas propias del modelo a considerar en el grupo de coincidencia
     *                   (ej: ["name","bar_code"] o [{key:"name",keyword_mode:"todas"}]). Cada item
     *                   puede venir como string suelto (payload viejo del frontend, se trata como
     *                   keyword_mode 'alguna') o como objeto { key, keyword_mode }, con keyword_mode
     *                   'todas' (la prop debe contener TODAS las palabras del criterio ella sola) o
     *                   'alguna' (la prop aporta al "pozo común": alcanza con que aporte alguna
     *                   palabra, mientras el resto aparezca en otra prop del pozo). Default 'alguna'.
     *                   IMPORTANTE: el payload viejo (array de strings) sigue funcionando, pero
     *                   CAMBIA de comportamiento respecto de antes de este prompt: pasa del modo
     *                   estricto ('todas', el de siempre) al distribuido ('alguna', el que usa
     *                   Vender), que es el nuevo default pedido. Es intencional.
     * - relation_props  (array)  Objetos { relation, props, keyword_mode } para el grupo de
     *                   coincidencia contra relaciones vía whereHas. Mismo significado de
     *                   keyword_mode que en props (default 'alguna' si no viene).
     * - conector        (string) 'or' (default) o 'and'. Conecta el grupo de props/relaciones en
     *                   modo 'todas' (estricto) con el grupo en modo 'alguna' (distribuido). Con
     *                   'and', ambos grupos tienen que cumplirse; con 'or' (o cualquier otro valor),
     *                   alcanza con que se cumpla uno de los dos. Ver GlobalSearchQueryHelper::apply.
     * - extra_filters   (array)  Objetos { key, operator, value } que ANDean sobre el resultado del
     *                   grupo de coincidencia de texto. Delegado en ExtraFiltersHelper::apply.
     *                   Whitelist de operadores: '=' (igualdad, admite 0 como valor legítimo),
     *                   'like' (contains), '>' / '<' / '>=' / '<=' (comparación numérica, solo si la
     *                   columna es numérica y el valor también lo es), 'in' (el valor es un array
     *                   de números, típicamente ids: solo columnas numéricas; un array vacío = ninguna
     *                   fila; lo usa Tesorería > Cheques para acotar la búsqueda a la solapa), 'numeric_presence' (solo
     *                   columnas numéricas; valores 'con_valor' = no nula, 'positivo' = mayor a
     *                   cero, 'todos' = sin filtro), 'address_stock_seteado' (filtra por RELACIÓN y
     *                   no por columna: deja pasar los modelos a los que se les cargó la sucursal
     *                   indicada, cualquiera sea el valor del pivote; valor 0 = todas), y los legacy
     *                   'category' (fuerza category_id) y 'stock_option' (con_stock /
     *                   hayan_tenido_stock / sin_stock / con_o_sin_stock).
     *                   Cualquier otro operador se ignora en silencio. La key se valida contra el
     *                   schema de la tabla salvo para 'category' y 'address_stock_seteado', que no
     *                   filtran por una columna del modelo y por lo tanto no tienen key que validar.
     * - filters         (array)  Filtros de columna del listado (los de la lupa de cada header),
     *                   misma forma exacta que recibe `search`. Delegado en
     *                   `ColumnFiltersHelper::apply`, el mismo helper que usa `search` — nunca
     *                   reimplementar un pedazo de esa traducción acá. Se AND'ean con el grupo de
     *                   coincidencia de texto y con `extra_filters`. Si alguno de estos filtros trae
     *                   `ordenar_de`, ese orden tiene PRIORIDAD sobre `order_by`/`order_direction`
     *                   (ver más abajo). Una key de texto que el modelo declara en
     *                   `columnas_mostradas_para_filtros()` filtra y ordena por lo que la columna
     *                   MUESTRA y no por lo guardado (hoy: `banco` de cheque, el banco del catálogo o
     *                   el texto; ver "COLUMNAS MOSTRADAS" en ColumnFiltersHelper).
     * - per_page        (int)    Tamaño de página (clamp 1..200, default 50). Página vía ?page=.
     * - contexto        (string|null) (Prompt 04, grupo 179) Flag opcional que declara que la
     *                   llamada viene de un módulo con lógica propia de búsqueda. Únicamente
     *                   soportado hoy para el modelo `article`, whitelist estricta en
     *                   `VenderSearchHelper::is_valid_contexto`:
     *                     - 'vender': excluye insumos, agrega coincidencia EXACTA de código de
     *                       barras (artículo y variantes) cuando el criterio es una sola palabra, y
     *                       expande las variantes de cada artículo en filas propias con su propio
     *                       precio/imágenes/depósitos (mismo comportamiento que
     *                       `VenderController::search_nombre`).
     *                     - 'provider_order' / 'recipe': igual que 'vender' pero SIN excluir
     *                       insumos (pedido a proveedor y receta los necesitan).
     *                   Sin `contexto` válido (o con un modelo distinto de `article`), `globalSearch`
     *                   sigue su camino normal: sin variantes expandidas, sin excluir insumos,
     *                   paginado con `paginate()` de Eloquent. La forma de la respuesta es SIEMPRE
     *                   la misma (`{ models: { data, last_page, total, ... } }`), tenga o no
     *                   `contexto` — nunca la forma plana de `search_nombre`.
     * - ventas_pantalla (object|null) (mision alcance-de-ventas-caminos-faltantes, 16/10/2026) Marca
     *                   OPT-IN de la pantalla de Ventas, solo para el modelo `sale`: su presencia dice
     *                   "este pedido lo hace la pantalla de Ventas". Con ella el servidor aplica el
     *                   recorte de dias (`sale.index.previus_days`), la base de Ventas, el alcance de
     *                   permisos del empleado y los filtros de pantalla (solapa + show options:
     *                   `address_id`, `employee_id`, `only_owner`, `ventas_cobradas_show_option`,
     *                   `afip_ticket_show_option`, `payment_method_show_option`,
     *                   `mostrar_consolidadas`), y agrega la clave `totales` a la respuesta. Sin la
     *                   marca, o con otro modelo, no cambia nada. Ver `ListadoVentasHelper::para_busqueda`.
     *
     * @param Request $request
     * @param string $model_name_param Nombre del modelo en snake_case (ej: 'article').
     * @return \Illuminate\Http\JsonResponse `{ models: <paginador>, matches: <desglose>|null }`.
     *         `models` tiene la misma forma que `search` (paginador con data/last_page/total).
     *         `matches` (grupo 274, ver `GlobalSearchMatchesHelper`) es el desglose de que
     *         propiedad aporto a cada resultado de esta página: `null` sin criterio de texto, con
     *         contexto Vender, o si no hay ninguna propiedad tildada por la que desglosar.
     *         O un JSON de error controlado (400) si el modelo/prop/relación pedida no existe.
     *         Con la marca `ventas_pantalla` (solo `sale`) se suma la clave `totales`, con la forma de
     *         `totales` de `GET sale/from-date/ventas`; en cualquier otro caso esa clave no existe.
     */
    function globalSearch(Request $request, $model_name_param) {

        // Resolución del modelo Eloquent a partir del nombre en snake_case del param de ruta.
        $model_name = GeneralHelper::getModelName($model_name_param);

        // `nota_credito` NO es un modelo: es la pantalla "Notas de crédito" de Comprobantes, que
        // lista las cuentas corrientes con status 'nota_credito'. Su listado "Por fecha" tiene un
        // endpoint propio (NotaCreditoController@index), pero el modo "Historico", el buscador y
        // el paginado de esa pantalla le piden a este endpoint con el nombre `nota_credito`, y sin
        // este alias la respuesta era 400 "Modelo inexistente" (el cartel "Hubo un error y no
        // pudimos leer el detalle" del 21/10/2026). Se resuelve como CurrentAcount acotado a NC;
        // el resto del método (texto, filtros de columna, orden y paginado) es el de siempre.
        //
        // 🔴 El nombre llega CON GUION de la SPA (`routeString()` pasa los `_` a `-`: la ruta real
        // es `global-search/nota-credito`) y con guion bajo desde cualquier otro consumidor; se
        // reconocen los dos. getModelName() ya hace la misma equivalencia para los modelos reales.
        $es_nota_credito = in_array($model_name_param, ['nota_credito', 'nota-credito'], true);

        // Lo mismo le pasa a la otra solapa de Comprobantes, "Pagos de clientes" (`pago_de_cliente`):
        // tampoco es un modelo, son cuentas corrientes con status 'pago_from_client' de un cliente.
        // Su buscador general daba el mismo 400 (detectado por el chequeo independiente, 21/10/2026).
        $es_pago_de_cliente = in_array($model_name_param, ['pago_de_cliente', 'pago-de-cliente'], true);

        if ($es_nota_credito || $es_pago_de_cliente) {
            $model_name = CurrentAcount::class;
        }

        // Si el modelo no existe, devolvemos error controlado en vez de un 500 por clase inexistente.
        if (!class_exists($model_name)) {
            return response()->json(['error' => 'Modelo inexistente: '.$model_name_param], 400);
        }

        // Criterio de texto. SIEMPRE `query_value` (nunca `$request->query`, que es una propiedad
        // real de Symfony\Request y no el input del mismo nombre).
        $query_value = trim((string) $request->input('query_value'));

        // Listas recibidas del frontend. Con default a array vacío si no vienen.
        $props = $request->input('props', []);
        $relation_props = $request->input('relation_props', []);
        $extra_filters = $request->input('extra_filters', []);

        // Filtros de columna del listado (los de la lupa de cada header). Misma forma exacta que los
        // que recibe `search`: los traduce a SQL ColumnFiltersHelper, que es el mismo helper que usa
        // aquel endpoint — nunca reimplementar un pedazo de esa traduccion aca.
        $column_filters = $request->input('filters', []);

        // Conector entre el grupo estricto ('todas') y el grupo distribuido ('alguna') de props y
        // relaciones. Default 'or': alcanza con que se cumpla uno de los dos grupos.
        $conector = $request->input('conector', 'or');

        // Contexto opcional (Prompt 04, grupo 179): declara que la llamada viene de un módulo con
        // lógica propia de búsqueda (hoy, Vender / pedido a proveedor / receta). Ver PHPDoc arriba.
        $contexto = $request->input('contexto', null);

        // Solo el modelo article tiene lógica de contexto (Vender busca artículos). Cualquier otro
        // modelo, o un contexto fuera de la whitelist, sigue el camino normal sin tocar nada de esto.
        $usar_contexto_vender = $model_name_param == 'article' && VenderSearchHelper::is_valid_contexto($contexto);
        $es_compra = $model_name_param === 'article' && $contexto === 'provider_order';
        $provider_id_compra = $es_compra ? (int) $request->input('provider_id', 0) : 0;
        $mostrar_codigo_principal = $request->boolean('mostrar_codigo_principal');
        if ($provider_id_compra && !Provider::where('user_id', $this->userId())->where('id', $provider_id_compra)->exists()) {
            return response()->json(['message' => 'El proveedor no pertenece a este comercio.'], 422);
        }

        // Instancia temporal del modelo, usada solo para chequear existencia de columnas/relaciones
        // antes de armar la query (evita 500 por prop o relación inexistente).
        $model_instance = new $model_name();

        // Nombre de la tabla del modelo, para resolver tipo de columna vía el schema builder.
        $table = $model_instance->getTable();

        // Query base: solo el filtro por usuario. El withAll() se aplica aparte (ver abajo), porque
        // no todos los modelos lo definen.
        $models = $this->acotar_cajas_a_tesoreria($this->query_base_del_modelo($model_name), $model_name);

        // Misión soporte-t241-m78: con la marca `catalogo_de_seleccion` (Vender, Presupuestos) el limitado a sus
        // clientes asignados ve a todos los clientes como hoy, pero sin los saldos de los ajenos (se les vacían
        // después de paginar) y con los saldos agregados sólo de los suyos. Sin la marca (el listado de Clientes)
        // la búsqueda se acota a sus clientes. Quien no está limitado no nota nada: la marca no cambia la respuesta.
        $es_catalogo_de_clientes = $model_name === Client::class && $request->boolean('catalogo_de_seleccion');

        if (!$es_catalogo_de_clientes) {
            $models = $this->acotar_a_clientes_asignados($models, $model_name);
        }

        // En ese catálogo (todas las filas, saldos ajenos vacíos) los criterios por saldo se ignoran: filtrar u ordenar
        // por saldo dejaría deducir la deuda de un cliente que no es del vendedor. Dueño y no limitados: sin cambio.
        $ordenar_por_saldo_prohibido = false;

        if ($es_catalogo_de_clientes) {
            // ¿El pedido buscaba el texto sólo por relaciones (sin props propias)? Las relaciones se descartan del
            // todo, así que ese pedido no tiene dónde buscar y no debe devolver el catálogo entero.
            $pidio_solo_relaciones = !empty($relation_props) && empty($props);

            // Lista blanca: sólo columnas de identificación; sin relaciones (podrían llegar a los saldos).
            $props = AssignedClientsScopeHelper::only_identification_criteria($props);
            $extra_filters = AssignedClientsScopeHelper::only_identification_criteria($extra_filters);
            $column_filters = AssignedClientsScopeHelper::only_identification_criteria($column_filters);
            $ordenar_por_saldo_prohibido = AssignedClientsScopeHelper::is_limited();

            if ($ordenar_por_saldo_prohibido) {
                $relation_props = [];

                // Texto buscado sólo por relaciones: no matchea nada.
                if ($pidio_solo_relaciones && $query_value !== '') {
                    $models = $models->whereRaw('1 = 0');
                }
            }
        }

        // withAll() solo si el modelo lo define. De los ~273 modelos en app/Models, solo ~197
        // definen scopeWithAll; los ~76 restantes tiraban BadMethodCallException (500) apenas se
        // llamaba a ->withAll() sobre ellos. Hasta ahora este endpoint se usaba a mano y nadie
        // buscaba en esos modelos, pero el listado por defecto (prompt 03 de este grupo) dispara
        // esta misma llamada solo con entrar a cualquier módulo, así que hay que blindarlo acá.
        //
        // Con contexto Vender NO se aplica acá: el paginado real de más abajo (ver
        // $usar_contexto_vender) hace su propia consulta liviana primero y recién carga las
        // relaciones completas (withAllSinAcopio(), sin sales_with_deliveries_in_acopio, que
        // ningún consumidor de Vender lee) para los artículos de la página que se va a mostrar.
        if (method_exists($model_instance, 'scopeWithAll') && !$usar_contexto_vender) {
            $models = $models->withAll();
        }

        // Alias `nota_credito` (ver arriba): solo las notas de crédito, y con las relaciones que
        // dibuja la pantalla. Se califica la columna con la tabla para que no choque con ninguna
        // relación que se una más abajo.
        if ($es_nota_credito) {
            $models = $models->where($table.'.status', 'nota_credito')
                             ->conRelacionesDeNotaCredito();
        }

        // Alias `pago_de_cliente`: solo los pagos de clientes, con lo que dibuja la pantalla
        // (mismo criterio que PagoDeClienteController@index, vía el scope compartido).
        if ($es_pago_de_cliente) {
            $models = $models->pagosDeClientes();
        }

        // Mismo gate que arriba, para scopeSinEmbedding (misión busqueda-lenta-y-pausa-embeddings).
        // Hoy solo Article lo define, pero este endpoint es genérico para ~150 modelos y el gate por
        // method_exists es OBLIGATORIO: llamar a ->sinEmbedding() sobre un modelo que no lo define
        // tira BadMethodCallException, el mismo motivo de arriba para scopeWithAll. Va DESPUÉS de
        // withAll() pero no hay conflicto de orden: sinEmbedding() hace un select() explícito (ver
        // Article::scopeSinEmbedding) y withAll() solo agrega eager loads, nunca toca columnas. Y el
        // select explícito sobrevive al paginate() de más abajo (pasa ['*'] como columnas, pero
        // Eloquent solo usa ese valor si el builder todavía no tiene columnas seteadas).
        if (method_exists($model_instance, 'scopeSinEmbedding')) {
            $models = $models->sinEmbedding();
        }

        // Exclusión de insumos (contexto Vender), aplicada ANTES del grupo de coincidencia de texto
        // para que quede AND'eada con el resto de la query, igual que search_nombre.
        if ($usar_contexto_vender) {
            $models = VenderSearchHelper::apply_conditions($models, $query_value, $contexto);
        }

        // Equivalentes de los resultados (misión servian-equivalentes-en-vender). Opt-in estricto con
        // `con_equivalentes`, la extensión Autopartes y la tabla de códigos:
        // - Vender (contexto 'vender'): cualquier criterio, equivalentes intercalados en `models.data`.
        // - Listado (sin contexto): sólo con un criterio del buscador (texto o filtros fijos con valor); los
        //   equivalentes van en la clave paralela `equivalentes`, fuera de `models`.
        // Se guarda una copia de la consulta con usuario (e insumos, en Vender) ya aplicados y SIN el criterio de
        // texto: más abajo se le suman los mismos filtros que eligió el usuario, para que un equivalente los
        // respete igual que un directo.
        $opt_in_equivalentes = $model_name_param === 'article' && $request->boolean('con_equivalentes')
            && UserHelper::hasExtencion(VehicleCompatibilityHelper::EXTENSION) && Schema::hasTable('article_reference_codes');
        $con_equivalentes = $opt_in_equivalentes && $usar_contexto_vender && $contexto === 'vender';
        $con_equivalentes_listado = $opt_in_equivalentes && !$usar_contexto_vender && $contexto === null
            && ($query_value !== '' || $this->tiene_filtros_fijos_con_valor($extra_filters));
        $base_equivalentes = ($con_equivalentes || $con_equivalentes_listado) ? clone $models : null;

        // Dueño ya resuelto: la serialización de cada artículo no vuelve a buscarlo (precios_por_metodo_pago).
        // Sólo en la consulta opt-in de equivalentes; el resto de las búsquedas conserva el camino de siempre.
        if ($base_equivalentes !== null) {
            $request->attributes->set('precios_owner_id', $this->userId());
        }

        // Callback de condiciones extra de texto (coincidencia exacta de código de barras, artículo
        // y variantes), solo con contexto Vender válido. Se le pasa a GlobalSearchQueryHelper::apply
        // para que quede DENTRO del mismo grupo de coincidencia de texto (no como un AND aparte).
        $extra_text_conditions = $usar_contexto_vender ? VenderSearchHelper::bar_code_condition_callback() : null;

        // Extension de la propiedad `name` con la descripcion de las variantes (mision
        // busqueda-vender-por-variantes, 1/10/2026): "zapatilla azul" encuentra el articulo
        // "Zapatilla" con variantes "azul 35" y "azul 36". Solo con contexto Vender valido, y el
        // helper devuelve null si el comercio no tiene la extension `article_variants`: en ese caso
        // el SQL queda exactamente como antes.
        $name_extension_condition = $usar_contexto_vender ? VenderSearchHelper::variant_description_condition_callback() : null;

        // Cambiar sólo cómo se evalúa esta propiedad conserva keyword_mode, conector y filtros.
        $property_conditions = $es_compra ? [
            'provider_code' => function ($sub, $keyword) use ($provider_id_compra) {
                CodigosDeProveedor::filtrar($sub, $keyword, $provider_id_compra, true);
            },
        ] : [];

        // Alternativa por código completo, después de las coincidencias históricas por palabra.
        $normalized_code = $model_name === Article::class
            ? CodigosDeProveedor::normalized_query_for_props((array) $props, $query_value)
            : '';
        $complete_criterion_condition = $normalized_code === '' ? null : function ($sub) use ($normalized_code, $provider_id_compra) {
            CodigosDeProveedor::filter_normalized($sub, $normalized_code, $this->userId(), $provider_id_compra);
        };

        // Grupo de coincidencia de texto (props + relaciones, con su keyword_mode y el conector),
        // delegado en GlobalSearchQueryHelper. Reemplaza el armado inline que antes mezclaba OR de
        // props con AND de palabras adentro de cada una (ver PHPDoc del helper para la lógica de
        // los dos modos y su combinación).
        $models = GlobalSearchQueryHelper::apply($models, $query_value, $props, $relation_props, $conector, $table, $model_instance, $extra_text_conditions, $name_extension_condition, $property_conditions, $complete_criterion_condition);

        // AND de filtros extra, fuera del closure del grupo OR para que sean condiciones AND reales.
        // Delegado en ExtraFiltersHelper::apply (whitelist de operadores genéricos: '=', 'like',
        // comparación numérica '>','<','>=','<=', 'in' (lista de números/ids), 'numeric_presence', 'address_stock_seteado', y los
        // legacy 'category' y 'stock_option'). Cualquier operador fuera de la whitelist se ignora en silencio (no se
        // ejecuta SQL arbitrario con la key/valor que venga del request).
        $models = ExtraFiltersHelper::apply($models, $table, $extra_filters);

        // Filtros de columna del listado, delegados en ColumnFiltersHelper (mismo helper que usa
        // `search`). Se aplican DESPUES de ExtraFiltersHelper::apply (AND real, no dentro del
        // closure del grupo OR de texto) y ANTES del orderBy de mas abajo: si alguno de estos
        // filtros trae `ordenar_de`, el helper ya le agrega su propio orderBy acá, y el orderBy de
        // `order_by`/`order_direction` queda como criterio secundario. Es lo que corresponde: si el
        // usuario toco explicitamente la flecha de una columna, ese orden manda sobre el default
        // (created_at DESC). Aplicarlo despues invertiria la prioridad, y el sintoma seria "toco la
        // flecha y no pasa nada" — dificil de rastrear justamente porque no falla, solo ordena por
        // otra cosa.
        $column_filters_result = ColumnFiltersHelper::apply($models, $column_filters, $model_name_param, $model_name);
        $models = $column_filters_result['models'];
        $used_column_filters = $column_filters_result['used_filters'];

        if ($base_equivalentes !== null) {
            $base_equivalentes = ExtraFiltersHelper::apply($base_equivalentes, $table, $extra_filters);
            $base_equivalentes = ColumnFiltersHelper::apply($base_equivalentes, $column_filters, $model_name_param, $model_name)['models'];
            $base_equivalentes = $base_equivalentes->where('status', 'active');
        }

        // Modelos que solo se buscan entre los ACTIVOS, porque asi los devuelve el index que llena
        // su store y ese es el universo que el usuario espera ver en un buscador.
        //
        // `provider` se agrego el 10/8/2026 (hallazgo 20260805-global-search-provider-sin-filtro-status).
        // El grupo 352 paso la busqueda de proveedores del store a la API, y las dos fuentes no
        // coincidian: ProviderController::index() filtra where('status', 'active') (linea 25) y este
        // endpoint no filtraba nada. Desde ese cambio el buscador ofrecia proveedores dados de baja
        // en el alta de compra, en el campo proveedor del articulo y en el cheque endosado. No fue
        // una regresion de codigo —el codigo nuevo hacia lo que decia—: cambio la fuente de datos y
        // con ella el resultado, sin que nada lo avisara.
        //
        // La lista es explicita a proposito. Este endpoint es generico para ~150 modelos y muchas
        // tablas tienen una columna `status` que NO significa alta/baja (estados de venta, de
        // importacion, etc.): filtrar solo por tener la columna haria desaparecer registros validos
        // en silencio, que es exactamente el modo de falla que este arreglo viene a cerrar.
        $model_names_solo_activos = ['article', 'provider'];

        if (in_array($model_name_param, $model_names_solo_activos, true)) {
            $models = $models->where('status', 'active');
        }

        // 🔴 GANCHO OPT-IN DE LA PANTALLA DE VENTAS (mision alcance-de-ventas-caminos-faltantes,
        // 16/10/2026). Solo si el modelo es `sale` y el cuerpo trae la marca `ventas_pantalla`:
        // aplica el recorte de dias, la base de Ventas, el alcance de permisos y los filtros de
        // pantalla, y calcula los totales del MISMO conjunto (filas, `models.total` y `totales`
        // salen juntos). Va despues de los filtros de texto, extra_filters y columnas, y antes del
        // orderBy/paginate. Sin la marca, o con otro modelo, no hace nada: la respuesta es la de
        // siempre, byte a byte. Esta ruta la comparten Deposito, Por entregar, Por estado y "Ventas
        // del articulo", que tienen permisos propios y no se acotan. La regla vive en
        // ListadoVentasHelper, no aca.
        $totales_de_pantalla = null;

        if ($model_name_param === 'sale' && ListadoVentasHelper::tiene_marca_de_pantalla($request)) {
            $de_pantalla = ListadoVentasHelper::para_busqueda($models, $request, $this->userId());
            $models = $de_pantalla['conjunto'];
            $totales_de_pantalla = $de_pantalla['totales'];
        }

        // Suma de saldos (pesos y dolares) de TODOS los registros que matchean el filtro vigente,
        // no solo los de la pagina que se va a devolver. Hoy solo aplica a client y provider, que
        // comparten las mismas dos columnas (alimentadas por CurrentAcountHelper::set_model_saldo()
        // sobre la cuenta corriente polimorfica) y las tienen declaradas y filtrables en sus
        // models/*.js del front (models/client.js, models/provider.js).
        //
        // Se clona el builder ANTES del orderBy/paginate de mas abajo: el mismo WHERE que arma la
        // tabla, pero agregado con SUM() en SQL en vez de sumar en PHP sobre las filas de una sola
        // pagina (que es el bug que este calculo viene a resolver). No se reusa $models para el
        // SUM porque paginate() lo pisa mas abajo con el resultado paginado.
        $saldos = null;

        if (Schema::hasColumn($table, 'saldo_pesos')) {

            // Conjunto sobre el que se suman los saldos: el mismo del listado, salvo en el catálogo de selección del
            // limitado, donde se suman sólo sus clientes asignados aunque las filas sean todas.
            $base_de_saldos = $es_catalogo_de_clientes
                ? AssignedClientsScopeHelper::scope_clients(clone $models)
                : $models;

            $saldos = [
                'saldo_pesos' => (float) (clone $base_de_saldos)->sum('saldo_pesos'),
            ];

            if (Schema::hasColumn($table, 'saldo_dolares')) {
                $saldos['saldo_dolares'] = (float) (clone $base_de_saldos)->sum('saldo_dolares');
            }
        }

        // Paginado con clamp 1..200 (default 50), igual que `search`.
        $per_page = (int) $request->input('per_page', 50);
        if ($per_page < 1) {
            $per_page = 50;
        }
        if ($per_page > 200) {
            $per_page = 200;
        }

        // Orden configurable por request, validado contra el schema real de la tabla (nunca contra
        // una lista fija): este endpoint es genérico para ~150 modelos del sistema y mantener a
        // mano una whitelist de columnas por modelo sería inviable. El valor de `order_by` SIEMPRE
        // se valida con Schema::hasColumn ANTES de llegar a orderBy(); nunca se concatena en un
        // string de SQL ni se pasa por orderByRaw, así se evite cualquier chance de inyección.
        $order_direction = strtoupper(trim((string) $request->input('order_direction', 'DESC')));
        if ($order_direction !== 'ASC' && $order_direction !== 'DESC') {
            $order_direction = 'DESC';
        }

        $order_by = trim((string) $request->input('order_by', ''));
        if ($order_by === '' || !Schema::hasColumn($table, $order_by)
            || ($ordenar_por_saldo_prohibido && !AssignedClientsScopeHelper::is_catalog_column($order_by))) {
            // Sin valor, o columna que no existe en la tabla real: se cae al comportamiento de
            // siempre (created_at) sin lanzar error, para que el buscador nunca rompa por una key
            // rara mandada desde el front.
            $order_by = 'created_at';
        }

        $models = $models->orderBy($order_by, $order_direction);

        // Desempate final por clave primaria, SIEMPRE. Sin esto la paginación no es determinística:
        // con LIMIT/OFFSET sobre una clave de orden que tiene valores repetidos, MySQL no garantiza
        // ningún orden entre las filas empatadas y puede devolver la misma fila en dos páginas (o
        // saltearla en las dos). El caso real no es raro: `created_at` -el fallback de acá arriba-
        // se repite en cientos de artículos de un catálogo importado en lote, y ordenar por una
        // columna como marca o categoría empata por diseño.
        //
        // Va DESPUÉS del orden pedido, así que no cambia el criterio que eligió el usuario: solo
        // fija un orden estable entre las filas que ese criterio deja empatadas.
        $primary_key = $model_instance->getKeyName();

        if ($order_by !== $primary_key && Schema::hasColumn($table, $primary_key)) {
            $models = $models->orderBy($primary_key, $order_direction);
        }

        // 🔴 La página se resuelve del QUERY STRING y se le pasa explícita a paginate(), en vez de
        // dejar que Laravel la resuelva sola con resolveCurrentPage().
        //
        // El default de Laravel lee `page` con $request->input(), que une body + query string con el
        // BODY como operando izquierdo -o sea, el body gana-. Este endpoint recibe POST con un
        // cuerpo JSON armado por el front, así que cualquier `page` que se cuele ahí adentro anula
        // el `?page=N` de la URL sin ningún error: el request se ve perfecto en la pestaña Network y
        // el backend devuelve otra página. Pasó exactamente eso el 8/9/2026 y dejó la paginación de
        // todos los listados clavada en la página 1 (medido: con ?page=3 y {"page":1} en el body,
        // resolveCurrentPage() devuelve 1).
        //
        // La página es parte de la URL, no del criterio de búsqueda que viaja en el cuerpo. Leerla
        // solo de la URL deja este endpoint inmune a esa clase de error, para cualquier consumidor.
        $page_actual = (int) $request->query('page', 1);

        if ($page_actual < 1) {
            $page_actual = 1;
        }

        if ($usar_contexto_vender) {

            // La expansión de variantes cambia la cantidad de filas: no se puede paginar con
            // paginate() de Eloquent (paginaría ANTES de expandir). Paginado real en 2 fases, en vez
            // de traer TODOS los artículos que matchean con las relaciones completas antes de
            // paginar en PHP (mismo arreglo que `VenderController::search_nombre`, que comparte
            // estos mismos métodos del helper).
            //
            // Fase 1: consulta LIVIANA (mismo WHERE de arriba, sin ninguna relación pesada) solo
            // para decidir qué pares (artículo, variante) son el resultado y en qué orden.
            $light_query = (clone $models)->select($table . '.id', 'name', 'provider_code', 'bar_code', 'provider_id');
            if ($es_compra) {
                $light_query->with('providers');
            }

            if (UserHelper::hasExtencion('article_variants')) {
                $light_query->with(['article_variants' => function ($variant_query) {
                    $variant_query->select('id', 'article_id', 'bar_code', 'oculta', 'variant_description');
                }]);

                // La expansión decide sobre los mismos códigos del SQL. El dueño sólo se
                // necesita en esta fase si hay una coincidencia normalizada habilitada.
                if ($normalized_code !== '') {
                    $light_query->addSelect($table . '.user_id')->with('providers');
                }
            }

            // Con un criterio de cualquier largo el total se cuenta con tope (ver
            // VenderSearchHelper::pagina_sql_con_total_acotado); `total_es_minimo` le avisa al
            // frontend que ese número es un piso. Con la extensión de variantes devuelve null y
            // el total sigue siendo exacto (camino de expansión).
            $pagina_acotada = VenderSearchHelper::pagina_sql_con_total_acotado($light_query, $per_page, $page_actual);
            $pagina_sql = $pagina_acotada ? $pagina_acotada['paginador'] : null;
            $total_es_minimo = $pagina_acotada ? $pagina_acotada['total_es_minimo'] : false;
            $light_articles = $pagina_sql ? $pagina_sql->getCollection() : $light_query->get();
            if ($es_compra) {
                foreach ($light_articles as $article) {
                    $article->provider_code = $provider_id_compra
                        ? CodigosDeProveedor::codigo_para($article, $provider_id_compra)
                        : trim((string) $article->provider_code . ' ' . $article->providers->map(function ($provider) { return $provider->pivot->provider_code; })->implode(' '));
                }
            }

            $descriptors = VenderSearchHelper::match_descriptors($light_articles, $query_value, $normalized_code, $provider_id_compra);

            // Misma página que usa el camino normal de abajo: sale del query string, no de
            // resolveCurrentPage() (ver la nota larga donde se calcula $page_actual).
            $current_page = $page_actual;

            $page_descriptors = $pagina_sql ? $descriptors : $descriptors->forPage($current_page, $per_page)->values();
            $total_descriptores = $pagina_sql ? $pagina_sql->total() : $descriptors->count();

            // Fase 2: recién acá se cargan las relaciones completas (withAllSinAcopio()), y SOLO
            // para los artículos de la página pedida.
            // Equivalentes de los originales de la página (misma carga en lote, sin consulta por artículo).
            $original_ids = $page_descriptors->pluck('article_id')->unique()->values();
            // Un equivalente que comparten dos originales va bajo el que el modal muestra primero: se evalúan
            // los originales en el mismo orden alfabético (nombre, id) con que el modal reordena las filas.
            $nombres_de_originales = $light_articles->pluck('name', 'id');
            $ids_en_orden_visible = $original_ids->all();
            usort($ids_en_orden_visible, function ($left, $right) use ($nombres_de_originales) {
                $por_nombre = strcasecmp((string) $nombres_de_originales->get($left), (string) $nombres_de_originales->get($right));

                return $por_nombre !== 0 ? $por_nombre : $left <=> $right;
            });
            $equivalentes_por_origen = $con_equivalentes
                ? ArticleEquivalenceHelper::equivalentes_por_origen((int) $this->userId(), $ids_en_orden_visible, $base_equivalentes)
                : [];
            $ids_a_cargar = $original_ids->all();
            foreach ($equivalentes_por_origen as $lista_de_pares) {
                foreach ($lista_de_pares as $par) {
                    $ids_a_cargar[] = $par['article_id'];
                }
            }

            $full_articles = $model_name::whereIn('id', $ids_a_cargar)
                                ->withAllSinAcopio()
                                ->get()
                                ->keyBy('id');

            // El orden final es el de los descriptores (Fase 1), no el de whereIn (Fase 2, sin
            // garantía de orden): se arma buscando cada artículo completo por id.
            $results = $page_descriptors->map(function ($descriptor) use ($full_articles, $es_compra, $provider_id_compra, $mostrar_codigo_principal) {
                            $article = $full_articles->get($descriptor->article_id);

                            if (is_null($article)) {
                                return null;
                            }
                            if ($es_compra && ($provider_id_compra || !$mostrar_codigo_principal)) {
                                $article->provider_code = CodigosDeProveedor::codigo_para($article, $provider_id_compra);
                            }

                            $variant = is_null($descriptor->variant_id)
                                        ? null
                                        : optional($article->article_variants)->firstWhere('id', $descriptor->variant_id);

                            return VenderSearchHelper::build_row($article, $variant);
                        })
                        ->filter()
                        ->values();

            $filas_directas = $results->count();
            $results = VenderSearchHelper::intercalate_equivalents($results, $equivalentes_por_origen, $full_articles);

            $models = new LengthAwarePaginator(
                $results,
                $total_descriptores,
                $per_page,
                $current_page
            );

            // El rango from/to describe la página de directos, no las filas expandidas con equivalentes.
            if (!empty($equivalentes_por_origen)) {
                $models = VenderSearchHelper::paginador_con_rango_directo($models, $filas_directas);
            }
        } else {

            // La página va EXPLÍCITA (4to argumento) y no la resuelve Laravel solo: ver la nota
            // donde se calcula $page_actual. El 3er argumento es el nombre del parámetro, que se
            // mantiene en 'page' para que los links del paginador salgan iguales que siempre.
            $models = $models->paginate($per_page, ['*'], 'page', $page_actual);

            // Equivalentes del Listado: mapa paralelo a `models`, que no cambia (ver ArticleEquivalenceHelper).
            if ($con_equivalentes_listado) {
                $equivalentes_del_listado = $this->equivalentes_del_listado($models->getCollection(), $base_equivalentes);
            }
        }

        if ($model_name_param === 'client' && $request->boolean('clientes_acopio_pendiente')) {
            AcopioPendienteClientesHelper::agregar_a_pagina($models->getCollection());
        }

        // Misión soporte-t241-m78: catálogo de selección del limitado, sin los saldos de los clientes ajenos.
        if ($es_catalogo_de_clientes) {
            AssignedClientsScopeHelper::strip_foreign_balances($models);
        }

        // Historial de filtrados (Grupo 273, Prompt 02): `search()` ya lo registraba para article,
        // pero si el listado pasa a filtrar por `globalSearch`, ese historial dejaba de registrarse
        // sin que nadie lo note. Solo si HUBO filtros de columna usados: `globalSearch` tambien lo
        // dispara el listado por defecto de cada modulo, que corre solo con entrar — registrar eso
        // incondicionalmente (como hace `search()`) llenaria el historial de entradas vacias, una
        // por cada vez que alguien abre el listado.
        if ($model_name_param == 'article' && count($used_column_filters)) {

            FilterHistoryService::log_action([
                'user_id'             => $this->userId(true),
                'auth_user_id'        => $this->userId(false),
                'action'              => 'busqueda',
                'model_name'          => 'article',
                'filtrados_count'     => $models->total(),
                'afectados_count'     => 0,
                'used_filters'        => $used_column_filters,
            ]);
        }

        // Desglose de coincidencias (grupo 274): por que propiedad aparecio cada resultado de esta
        // pagina. Se calcula en PHP sobre las filas ya traidas -- ninguna consulta nueva salvo el
        // loadMissing de relaciones que no hubiera traido withAll(). Devuelve null cuando no hay
        // criterio de texto (listado por defecto) o cuando no hay nada que desglosar.
        $matches = null;

        if (!$usar_contexto_vender) {
            $matches = GlobalSearchMatchesHelper::build(
                $models->getCollection(),
                $query_value,
                $props,
                $relation_props,
                $table,
                $model_instance
            );
        }

        $respuesta = ['models' => $models, 'matches' => $matches, 'saldos' => $saldos];

        // `total_es_minimo` SOLO con contexto Vender (misma regla que `totales`: para los demás
        // modelos la clave no existe y la respuesta es idéntica a la de siempre).
        if ($usar_contexto_vender) {
            $respuesta['total_es_minimo'] = $total_es_minimo;
        }

        // `equivalentes` SOLO con el opt-in del Listado (texto o filtros fijos del buscador): mapa por id de original,
        // siempre objeto JSON aunque esté vacío. Sin las condiciones la clave no existe.
        if ($con_equivalentes_listado) {
            $respuesta['equivalentes'] = (object) $equivalentes_del_listado;
        }

        // `totales` SOLO con la marca de la pantalla de Ventas: para cualquier otro caso la clave no
        // existe (no se agrega un `totales => null`), asi la respuesta es identica a la de siempre.
        if (!is_null($totales_de_pantalla)) {
            $respuesta['totales'] = $totales_de_pantalla;
        }

        return response()->json($respuesta, 200);
    }

    /**
     * Indica si los filtros extra traen algún criterio con valor (filtros fijos elegidos en el buscador, atajos
     * incluidos). Un valor vacío, «todos» o «con_o_sin_stock» no filtra nada y no cuenta.
     *
     * @param mixed $extra_filters Lista `extra_filters` del request.
     * @return bool
     */
    protected function tiene_filtros_fijos_con_valor($extra_filters)
    {
        if (!is_array($extra_filters)) {
            return false;
        }
        foreach ($extra_filters as $filter) {
            $value = is_array($filter) && array_key_exists('value', $filter) ? $filter['value'] : null;
            if ($value === null || $value === '' || $value === 'todos' || $value === 'con_o_sin_stock' || $value === []) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Equivalentes de la página del Listado: mapa `{id del original: [equivalente completo, …]}`.
     *
     * Los pares se resuelven en lote con ArticleEquivalenceHelper::equivalentes_por_origen y los artículos se
     * cargan con UNA consulta `withAll()` (misma forma que una fila del Listado). Cada equivalente suma
     * `equivalente_de` y `codigos_compartidos`.
     *
     * @param \Illuminate\Support\Collection $page_rows Filas directas de la página, en orden.
     * @param \Illuminate\Database\Eloquent\Builder $base_equivalentes Consulta con los filtros del usuario, sin texto.
     * @return array
     */
    protected function equivalentes_del_listado($page_rows, $base_equivalentes)
    {
        $page_ids = $page_rows->pluck('id')->all();
        $by_origin = ArticleEquivalenceHelper::equivalentes_por_origen((int) $this->userId(), $page_ids, $base_equivalentes);
        if (empty($by_origin)) {
            return [];
        }

        $ids = [];
        foreach ($by_origin as $pairs) {
            foreach ($pairs as $pair) {
                $ids[] = $pair['article_id'];
            }
        }
        $articles = Article::whereIn('id', $ids)->withAll()->get()->keyBy('id');
        $origin_names = $page_rows->pluck('name', 'id');

        $map = [];
        foreach ($by_origin as $origin_id => $pairs) {
            foreach ($pairs as $pair) {
                $article = $articles->get($pair['article_id']);
                if (is_null($article)) {
                    continue;
                }
                $article->setAttribute('equivalente_de', ['article_id' => $origin_id, 'name' => $origin_names->get($origin_id)]);
                $article->setAttribute('codigos_compartidos', $pair['shared_codes']);
                $map[$origin_id][] = $article;
            }
        }

        return $map;
    }

    /**
     * Indica si una columna de la tabla es de tipo numérico (int/decimal/float), consultando
     * `information_schema` directamente (sin Doctrine DBAL, que rompe con "Unknown database type
     * enum" apenas la tabla tiene alguna columna enum, sin importar qué columna se pida).
     *
     * Se conserva este método (sus llamadores actuales dentro de `globalSearch` no cambian de
     * comportamiento), pero delega en `ExtraFiltersHelper::is_numeric_column`, que es ahora la
     * implementación real y reusable por cualquier buscador (ver ExtraFiltersHelper).
     *
     * @param string $table Nombre de la tabla (sin prefijo de base de datos).
     * @param string $column Nombre de la columna a chequear.
     * @return bool
     */
    protected function is_numeric_column($table, $column) {
        return ExtraFiltersHelper::is_numeric_column($table, $column);
    }
}
