<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\Afip\CandadoDeFacturaHelper;
use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\CommonLaravel\SearchController;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\CatalogoPorListaHelper;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\article\ArticleProviderDiscountHelper;
use App\Http\Controllers\Helpers\article\StockMinimoMaximoEnMasivaHelper;
use App\Http\Controllers\Helpers\article\StockPorSucursalEnMasivaHelper;
use App\Http\Controllers\Helpers\article\precios\PrecioFinalEnMasivaHelper;
use App\Http\Controllers\Helpers\article\precios\PrecioPorListaEnMasivaHelper;
use App\Http\Controllers\Helpers\article\precios\RecalculoDePreciosEnLote;
use App\Http\Controllers\Helpers\combo\ComboCalculadoHelper;
use App\Http\Controllers\Stock\StockMovementController;
use App\Jobs\ProcessMasiveUpdateJob;
use App\Http\Controllers\Helpers\masivas\EjecucionPorTandasHelper;
use App\Models\Address;
use App\Models\Article;
use App\Models\MasiveUpdate;
use App\Models\User;
use App\Notifications\GlobalNotification;
use App\Services\Filter\FilterHistoryService;
use App\Services\TiendaNube\TiendaNubeSyncArticleService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MasiveUpdateHelper
{
    /**
     * Crea un registro pendiente de actualización masiva.
     *
     * @param int $owner_user_id
     * @param int $auth_user_id
     * @param string $model_name
     * @param bool $from_filter
     * @param array $criteria
     * @return \App\Models\MasiveUpdate
     */
    public static function create_pending_update($owner_user_id, $auth_user_id, $model_name, $from_filter, $criteria)
    {
        if (EjecucionPorTandasHelper::es_de_articulos($model_name)) {
            $model_name = 'article';
            $criteria = EjecucionPorTandasHelper::inicializar($criteria);
        }
        $masive_update = MasiveUpdate::create([
            'user_id' => (int) $owner_user_id,
            'employee_id' => (int) $auth_user_id,
            'model_name' => $model_name,
            'action' => 'update',
            'status' => 'pending',
            'from_filter' => (bool) $from_filter,
            'criteria_json' => json_encode($criteria),
        ]);

        /*
         * El registro visible nace ACÁ, en el request, y no cuando el worker levanta el job:
         * en el shared hosting el worker pasa una vez por minuto, y hasta entonces el usuario
         * que acaba de apretar "Actualizar" no vería ningún proceso. process_update() lo
         * retoma por referencia y le pone el total cuando resuelve los modelos.
         */
        BackgroundProcessHelper::iniciar(
            $masive_update->user_id,
            'actualizacion_masiva',
            'Actualización masiva de ' . DeleteModelsHelper::get_model_label($model_name),
            [
                'auth_user_id' => $masive_update->employee_id,
                'referencia'   => $masive_update,
                'unidad'       => 'registros',
                'status'       => 'pendiente',
                'etapa'        => 'En espera del procesador',
            ]
        );

        return $masive_update;
    }

    /**
     * Encola una actualización masiva: resuelve los registros alcanzados, guarda la masiva
     * pendiente con su criterio (incluido `resolved_models_id`) y despacha el job.
     *
     * Es el cuerpo que tenía UpdateController::update() (misión asistente-masivas-imagenes-y-remito,
     * 19/9/2026), movido acá para que la pantalla y el asistente encolen por EL MISMO camino: mismo
     * guard de "al menos un filtro efectivo", el tope por artículos (EjecucionPorTandasHelper::MAXIMO_ARTICULOS; 3000 en el resto), misma `criteria_json`, mismo
     * historial y misma reversión. El controller solo traduce el request y la respuesta:
     * `response()->json($r['body'], $r['status'])`. Ninguna respuesta observable del endpoint cambia.
     *
     * La resolución por filtro pasa por SearchController::search() vía Request::create, igual que
     * resolve_models_from_criteria(): ese search resuelve el dueño por Auth, así que quien llama
     * tiene que estar autenticado (la pantalla lo está por el request; el asistente confirma en el
     * request del clic o con la persona puesta en Auth por ConfirmacionPorTextoIaHelper).
     *
     * `$filtro_extra` es para lo que no es un filtro de columna (hoy, "imagen en blanco" del
     * asistente: las imágenes viven en otra tabla). Recibe la colección resuelta por el search y
     * devuelve `['models' => iterable, 'used_filter' => array|null]`; el `used_filter` se suma a
     * los del search ANTES del guard de filtros efectivos —"los artículos sin imagen" es un
     * criterio de filtrado tan válido como una columna— y queda en el historial como
     * `['key' => 'imagen', 'operator' => 'en_blanco', 'value' => true, 'type' => 'imagen']`.
     *
     * @param  string  $model_name  Nombre snake_case del modelo de la ruta ('article').
     * @param  bool  $from_filter
     * @param  array|null  $filter_form  Filtros de columna (solo con $from_filter).
     * @param  array|null  $update_form  [{type, key, value, round}]
     * @param  array|null  $models_id  Selección manual (solo sin $from_filter).
     * @param  int  $owner_id
     * @param  int  $auth_user_id
     * @param  callable|null  $filtro_extra
     * @param  array|null  $used_filters_manual  Solo sin $from_filter: el criterio legible que
     *                                           reemplaza a "Seleccion manual" en el historial.
     * @param  array  $opciones  Opcionales (misión masiva-sin-tope-confirmar-75), todas booleanas:
     *                           `check_inventory_percentage` pide el freno de negocio (sólo artículos): si la
     *                           selección alcanza MÁS del 75% del inventario activo del dueño devuelve 422
     *                           `requires_confirmation` sin encolar nada; `confirmed_massive` es la
     *                           confirmación de la persona y saltea ese freno. Sin `check_inventory_percentage`
     *                           (el asistente de IA, que tiene su propia tarjeta, y las pantallas viejas) no
     *                           cambia nada.
     * @return array  ['status' => 200|422, 'body' => array]
     */
    public static function encolar_actualizacion($model_name, $from_filter, $filter_form, $update_form, $models_id, $owner_id, $auth_user_id, $filtro_extra = null, $used_filters_manual = null, array $opciones = [])
    {
        $models = [];
        $formated_model_name = GeneralHelper::getModelName($model_name);
        if (strtolower($formated_model_name) === strtolower(Article::class)) {
            $model_name = 'article';
        }

        /*
         * 🔴 Los cheques NO se actualizan en forma masiva (misión cheque-edicion-acotada, 8/10/2026).
         * Esta actualización asigna cualquier clave del update_form al modelo y lo guarda, y resuelve
         * los registros por id sin filtrar por dueño: por acá se podía reescribir `client_id`, `amount`
         * o `current_acount_id` de un cheque, que es justo lo que `PUT cheque/{id}` blinda (solo
         * número, banco, notas y fechas). Se corta ANTES de buscar o encolar nada, para las dos
         * entradas (la pantalla genérica y el asistente de IA). Se compara la clase ya resuelta y en
         * minúsculas, así 'cheque', 'Cheque' o 'cheque-' dan lo mismo.
         */
        if (strtolower($formated_model_name) === strtolower(\App\Models\Cheque::class)) {
            Log::info('Se interrumpio actualizacion: los cheques no se actualizan en forma masiva.');
            return self::respuesta_de_encolado(422, ['message' => 'Los cheques no se actualizan en forma masiva.']);
        }

        /*
         * 🔴 Los movimientos de caja tampoco (misión movimientos-caja-manuales, 9/10/2026), por el
         * mismo motivo que los cheques: esta actualización resuelve los ids con find() sin dueño y
         * asigna cualquier columna sin recalcular saldos, así que por acá se podía reescribir el
         * movimiento de una venta, el de un turno ya arqueado o el de otro comercio, salteando todo
         * lo que MovimientoCajaController::update() blinda (tenencia, origen, apertura vigente,
         * importes y recálculo). Mismo corte: antes de buscar o encolar nada, para las dos
         * entradas, comparando la clase resuelta en minúsculas.
         */
        if (strtolower($formated_model_name) === strtolower(\App\Models\MovimientoCaja::class)) {
            Log::info('Se interrumpio actualizacion: los movimientos de caja no se actualizan en forma masiva.');
            return self::respuesta_de_encolado(422, ['message' => 'Los movimientos de caja no se actualizan en forma masiva.']);
        }

        /*
         * 🔴 Los conceptos de movimiento de caja tampoco (misión destrabar-videos-centro,
         * 16/10/2026). Esta actualización resuelve los ids con find() sin dueño: por acá se podía
         * renombrar un concepto del sistema (que el código busca por id fijo y por nombre) o el de
         * otro comercio, salteando lo que ConceptoMovimientoCajaController::update() blinda. Mismo
         * corte que los de arriba.
         */
        if (strtolower($formated_model_name) === strtolower(\App\Models\ConceptoMovimientoCaja::class)) {
            Log::info('Se interrumpio actualizacion: los conceptos de movimiento de caja no se actualizan en forma masiva.');
            return self::respuesta_de_encolado(422, ['message' => 'Los conceptos de movimiento de caja no se actualizan en forma masiva.']);
        }

        /*
         * 🔴 La configuración del bot de WhatsApp tampoco (misión whatsapp-envio-simulado-demos,
         * 15/10/2026). Esta actualización resuelve los ids con find() sin dueño y asigna cualquier
         * columna del update_form: por acá cualquier usuario autenticado podía prender
         * `envio_simulado` (el modo en que los mensajes se dan por enviados sin mandarse) o pisar
         * la clave de Kapso de OTRO negocio, salteando todo lo que `WhatsappBotController::update_config()`
         * blinda (solo el dueño, solo sus propios campos, el guard de las tres credenciales). Mismo
         * corte que los cheques y los movimientos de caja: antes de buscar o encolar nada, para
         * las dos entradas, comparando la clase resuelta en minúsculas.
         */
        if (strtolower($formated_model_name) === strtolower(\App\Models\WhatsappBotConfig::class)) {
            Log::info('Se interrumpio actualizacion: la configuracion de WhatsApp no se actualiza en forma masiva.');
            return self::respuesta_de_encolado(422, ['message' => 'La configuración de WhatsApp no se actualiza en forma masiva.']);
        }

        /*
         * 🔴 Las cajas sólo las modifica en forma masiva el dueño o un administrador (misión soporte-t249-m84).
         * Esta actualización asigna cualquier clave `checkbox` del update_form al modelo: un empleado podía
         * encender `recibe_transferencias_de_empleados` en cualquier caja salteando lo que
         * `CajaController::update()` blinda (sólo dueño/admin). Mismo corte que los de arriba: antes de buscar
         * o encolar nada, para las dos entradas, comparando la clase resuelta en minúsculas. Dueño y
         * administradores (admin_access) siguen igual.
         */
        if (strtolower($formated_model_name) === strtolower(\App\Models\Caja::class)) {
            $actor = \App\Models\User::find($auth_user_id);

            // Sin usuario (llamada del sistema) pasa, igual que en CajaVisibilidadHelper; un empleado no administrador no.
            if (!is_null($actor) && !\App\Http\Controllers\Helpers\caja\CajaVisibilidadHelper::es_admin($actor)) {
                Log::info('Se interrumpio actualizacion: las cajas sólo las modifica en forma masiva el dueño o un administrador.');
                return self::respuesta_de_encolado(422, ['message' => 'Sólo el dueño o un administrador puede modificar cajas.']);
            }
        }

        if (strtolower($formated_model_name) === strtolower(\App\Models\WhatsappChat::class)) {
            return self::respuesta_de_encolado(422, ['message' => 'Los chats de WhatsApp se administran desde su conversación.']);
        }

        /*
         * 🔴 Las unidades de medida tampoco (misión unidades-medida-familias): por acá se podía
         * reescribir una del sistema (compartida por todos los comercios de la base) o la de otro
         * dueño, salteando lo que UnidadMedidaController::update() blinda.
         */
        if (strtolower($formated_model_name) === strtolower(\App\Models\UnidadMedida::class)) {
            return self::respuesta_de_encolado(422, ['message' => 'Las unidades de medida no se actualizan en forma masiva.']);
        }

        if ($model_name === 'article') {
            $rechazo_temprano = EjecucionPorTandasHelper::prechequear($owner_id);
            if ($rechazo_temprano !== null) {
                return $rechazo_temprano;
            }
        }

        $from_filter = (boolean) $from_filter;
        $models_id = is_array($models_id) ? $models_id : [];
        if ($model_name === 'article') {
            // Una selección es un conjunto: un ID repetido no puede duplicar un incremento/stock.
            $models_id = array_values(array_unique(array_map('intval', $models_id)));
        }
        // Un filter_form ausente entra al search como lista vacía (sin filtros efectivos → 422),
        // no como null: con null search() devolvería un JsonResponse en vez del array.
        $filter_form = is_array($filter_form) ? $filter_form : [];

        if ($from_filter) {
            $request = Request::create('/', 'PUT', [
                'filter_form' => $filter_form,
            ]);
            $search_ct = new SearchController();
            if ($model_name === 'article') {
                $res = $search_ct->search($request, $model_name, $filter_form, 0, true, false, true);
                $used_filters = $res['used_filters'];
                $query = clone $res['query'];
                if (is_callable($filtro_extra)) {
                    $declarado = call_user_func($filtro_extra, collect());
                    $extra = $declarado['used_filter'] ?? null;
                    // Único callback actual: la misma relación images que usa el filtro del asistente.
                    if (!is_array($extra) || ($extra['key'] ?? null) !== 'imagen'
                        || !in_array($extra['operator'] ?? null, ['en_blanco', 'no_en_blanco'], true)) {
                        return self::respuesta_de_encolado(422, ['message' => 'Este filtro adicional requiere una selección acotada de artículos.']);
                    }
                    $query = $extra['operator'] === 'en_blanco' ? $query->whereDoesntHave('images') : $query->whereHas('images');
                    $used_filters[] = $extra;
                }
                $efectivos = array_filter($used_filters, function ($filter) {
                    return isset($filter['operator']) && $filter['operator'] !== 'order_by';
                });
                if (count($efectivos) === 0) {
                    return self::respuesta_de_encolado(422, ['message' => 'No se permite actualizar por filtro si no hay criterios de filtrado.']);
                }
                // Una sola lectura de IDs congela la selección; ni OFFSET ni relaciones de 30000 modelos.
                // Se lee un id de más que el techo para saber si lo superó sin traer todo el conjunto.
                $seleccionados = $query->setEagerLoads([])->limit(EjecucionPorTandasHelper::MAXIMO_ARTICULOS + 1)->pluck('articles.id')->all();
                $models = collect();
                if (count($seleccionados) > EjecucionPorTandasHelper::MAXIMO_ARTICULOS) {
                    // Se cuenta el total real (la lectura de IDs se corta en el techo + 1) para decirle a la persona de cuánto se pasó.
                    $total_real = (clone $query)->setEagerLoads([])->count('articles.id');
                    Log::info('NO se permitio actualizar por filtro: ' . $total_real . ' artículos superan el tope.');
                    return self::respuesta_de_encolado(422, ['message' => self::mensaje_tope_excedido($total_real, 'artículos', EjecucionPorTandasHelper::MAXIMO_ARTICULOS)]);
                }
                if (is_callable($filtro_extra)) {
                    // El callback sólo usa id/images; no cargar embeddings, precios ni withAll.
                    $por_id = Article::select('articles.id')->where('user_id', $owner_id)->whereIn('id', $seleccionados)
                        ->with('images')->get()->keyBy('id');
                    foreach ($seleccionados as $id) {
                        if ($por_id->has($id)) {
                            $models->push($por_id->get($id));
                        }
                    }
                    $filtrado = call_user_func($filtro_extra, $models);
                    $models = collect($filtrado['models'] ?? []);
                } else {
                    foreach ($seleccionados as $id) {
                        $models->push((object) ['id' => $id]);
                    }
                }
                FilterHistoryService::log_action(['user_id' => $owner_id, 'auth_user_id' => $auth_user_id,
                    'action' => 'busqueda', 'model_name' => 'article', 'filtrados_count' => count($models),
                    'afectados_count' => 0, 'used_filters' => $used_filters]);
            } else {
                $res = $search_ct->search($request, $model_name, $filter_form, 0, true);
                $models = $res['models'];
                $used_filters = $res['used_filters'];
            }

            if ($model_name !== 'article' && is_callable($filtro_extra)) {
                $filtrado = call_user_func($filtro_extra, $models);
                $models = isset($filtrado['models']) ? $filtrado['models'] : [];
                if (!empty($filtrado['used_filter']) && is_array($filtrado['used_filter'])) {
                    $used_filters[] = $filtrado['used_filter'];
                }
            }

            $effective_filters = array_filter($used_filters, function ($filter) {
                return isset($filter['operator']) && $filter['operator'] != 'order_by';
            });
            if (count($effective_filters) == 0) {
                Log::info('Se interrumpio actualizacion: filtros vacios o no restrictivos (solo order_by).');
                return self::respuesta_de_encolado(422, [
                    'message' => 'No se permite actualizar por filtro si no hay criterios de filtrado.',
                ]);
            }
        } else {
            if (count($models_id) == 0) {
                Log::info('Se interrumpio actualizacion: seleccion manual sin models_id.');
                return self::respuesta_de_encolado(422, [
                    'message' => 'No se permite actualizar sin selección de registros.',
                ]);
            }
            if ($model_name === 'article') {
                if (count($models_id) > EjecucionPorTandasHelper::MAXIMO_ARTICULOS) {
                    return self::respuesta_de_encolado(422, ['message' => self::mensaje_tope_excedido(count($models_id), 'artículos', EjecucionPorTandasHelper::MAXIMO_ARTICULOS)]);
                }
                $propios = array_fill_keys(Article::where('user_id', $owner_id)->whereIn('id', $models_id)->pluck('id')->all(), true);
                if (count($propios) < count($models_id)) {
                    // Conservar el diagnóstico al excluir temprano, sin hidratar ni revelar artículos ajenos.
                    Log::warning('MasiveUpdateHelper: se omitieron artículos de otro dueño o inexistentes de la selección masiva.', [
                        'owner_id' => (int) $owner_id, 'cantidad' => count($models_id) - count($propios),
                    ]);
                }
                foreach ($models_id as $id) {
                    $models[] = isset($propios[$id]) ? (object) ['id' => $id] : null;
                }
            } else {
                foreach ($models_id as $id) {
                    $models[] = $formated_model_name::find($id);
                }
            }
            // Una selección que resolvió el asistente por un criterio que no es una columna
            // (los artículos sin imagen) deja ese criterio legible en el historial en vez de
            // "Seleccion manual", que es lo que se guarda cuando la persona tildó de a uno.
            $used_filters = is_array($used_filters_manual) && count($used_filters_manual)
                ? $used_filters_manual
                : [
                    [
                        'key'       => 'Seleccion manual'
                    ],
                ];
        }

        // Los artículos ya se acotaron arriba contra su techo técnico; el resto de los modelos se resuelve
        // con find() uno por uno en un solo job (sin tandas) y conserva el tope de 3000.
        if ($model_name !== 'article' && count($models) >= 3000) {
            Log::info('NO se permitio actualizar los '.count($models).' '.$model_name);
            return self::respuesta_de_encolado(422, ['message' => self::mensaje_tope_excedido(count($models), 'registros', 2999)]);
        }

        $resolved_models_id = [];
        foreach ($models as $model) {
            if ($model && isset($model->id)) {
                $resolved_models_id[] = $model->id;
            }
        }

        if (count($resolved_models_id) == 0) {
            return self::respuesta_de_encolado(422, [
                'message' => 'No hay registros para actualizar',
            ]);
        }

        // Freno de negocio: más del 75% del inventario activo pide confirmación antes de crear nada.
        if ($model_name === 'article'
            && !empty($opciones['check_inventory_percentage'])
            && empty($opciones['confirmed_massive'])) {
            $confirmacion = self::confirmacion_por_inventario($owner_id, $resolved_models_id);
            if ($confirmacion !== null) {
                return $confirmacion;
            }
        }

        $criteria = [
            'from_filter' => $from_filter,
            'used_filters' => $used_filters,
            'update_form' => $update_form,
            'models_id' => $from_filter ? [] : $models_id,
            'resolved_models_id' => $resolved_models_id,
            'filter_form' => $from_filter ? $filter_form : [],
        ];

        $crear = function () use ($owner_id, $auth_user_id, $model_name, $from_filter, $criteria) {
            $masiva = self::create_pending_update($owner_id, $auth_user_id, $model_name, $from_filter, $criteria);
            ProcessMasiveUpdateJob::dispatch($masiva->id)->afterCommit();
            return $masiva;
        };
        if ($model_name === 'article') {
            $admision = EjecucionPorTandasHelper::encolar($owner_id, $crear);
            if ($admision['status'] !== 200) {
                return $admision;
            }
            $masive_update = $admision['masiva'];
        } else {
            $masive_update = $crear();
        }

        Log::info('UpdateController: actualizacion masiva encolada', [
            'masive_update_id' => $masive_update->id,
            'model_name' => $model_name,
            'records_count' => count($resolved_models_id),
        ]);

        return self::respuesta_de_encolado(200, [
            'message' => 'La actualización masiva se está procesando en segundo plano',
            'masive_update_id' => $masive_update->id,
            'queued_count' => count($resolved_models_id),
        ]);
    }

    /**
     * Decide si una masiva de artículos alcanza MÁS del 75% del inventario del dueño y, si es así,
     * arma la respuesta 422 que le pide a la pantalla que confirme.
     *
     * Inventario = artículos del dueño con status `active` y no eliminados (SoftDeletes), que es lo que
     * muestra y filtra el listado; el conteo de "alcanzados" usa la misma definición, así que el
     * porcentaje nunca pasa de 100 aunque una selección manual traiga inactivos. La comparación es en
     * enteros (count * 4 > total * 3): exactamente 75% NO pide confirmación. Sin umbral mínimo de
     * inventario: el pedido es literal y la confirmación es un clic.
     *
     * @param  int  $owner_id  Dueño de la cuenta.
     * @param  int[]  $ids  Ids resueltos de la selección congelada.
     * @return array|null  Respuesta de encolado (422) o null si no hace falta confirmar.
     */
    protected static function confirmacion_por_inventario($owner_id, array $ids)
    {
        // Inventario activo del dueño (el SoftDeletes del modelo excluye los eliminados).
        $total = Article::where('user_id', $owner_id)->where('status', 'active')->count();
        if ($total <= 0) {
            return null;
        }
        // Activos alcanzados por la selección.
        $alcanzados = Article::where('user_id', $owner_id)->where('status', 'active')->whereIn('id', $ids)->count();
        if ($alcanzados * 4 <= $total * 3) {
            return null;
        }
        $porcentaje = round($alcanzados * 100 / $total, 1);
        // Entero sin decimales ("80%"); con decimal, coma ("92,4%").
        $porcentaje_texto = floor($porcentaje) == $porcentaje
            ? number_format($porcentaje, 0, ',', '.')
            : number_format($porcentaje, 1, ',', '.');
        $mensaje = 'Esta actualización afecta el ' . $porcentaje_texto . '% de tu inventario ('
            . number_format($alcanzados, 0, ',', '.') . ' de ' . number_format($total, 0, ',', '.')
            . ' artículos). ¿Confirmás que querés seguir?';
        return self::respuesta_de_encolado(422, [
            'requires_confirmation' => true,
            'code'                  => 'confirmar_porcentaje_inventario',
            'percentage'            => $porcentaje,
            'count'                 => $alcanzados,
            'total'                 => $total,
            'message'               => $mensaje,
        ]);
    }

    /**
     * Arma el mensaje claro cuando una actualización masiva supera el tope de registros por vez.
     *
     * El máximo viene por parámetro porque no es el mismo para todos los modelos (los artículos
     * tienen un techo técnico propio) y el texto tiene que decirle a la persona el número real.
     *
     * @param  int  $cantidad  Registros que alcanzaba la selección o el filtro.
     * @param  string  $unidad  Nombre en plural de lo que se iba a actualizar.
     * @param  int  $maximo  Máximo de registros permitido por actualización masiva.
     * @return string
     */
    protected static function mensaje_tope_excedido($cantidad, $unidad, $maximo)
    {
        return 'No se pudo actualizar: la selección alcanza ' . number_format((int) $cantidad, 0, ',', '.') . ' ' . $unidad
            . ' y el máximo permitido por actualización masiva es ' . number_format((int) $maximo, 0, ',', '.') . '. '
            . 'Acotá el filtro (por ejemplo por categoría, proveedor o rango de código) y repetí la acción por tandas.';
    }

    /**
     * @param  int  $status
     * @param  array  $body
     * @return array
     */
    protected static function respuesta_de_encolado($status, array $body)
    {
        return [
            'status' => (int) $status,
            'body'   => $body,
        ];
    }

    /**
     * Crea un registro pendiente de reversión sobre una actualización previa.
     *
     * @param \App\Models\MasiveUpdate $parent_masive_update
     * @param int $auth_user_id
     * @return \App\Models\MasiveUpdate
     */
    public static function create_pending_revert(MasiveUpdate $parent_masive_update, $auth_user_id)
    {
        $criteria = ['revert_of_masive_update_id' => $parent_masive_update->id];
        if (EjecucionPorTandasHelper::es_de_articulos($parent_masive_update)) {
            $criteria['resolved_models_id'] = DB::table('masive_update_article')->where('masive_update_id', $parent_masive_update->id)
                ->orderBy('id')->limit(EjecucionPorTandasHelper::MAXIMO_ARTICULOS + 1)->pluck('id')->all();
            if (count($criteria['resolved_models_id']) > EjecucionPorTandasHelper::MAXIMO_ARTICULOS) {
                throw new \RuntimeException('La reversión supera el límite de registros.');
            }
            $criteria = EjecucionPorTandasHelper::inicializar($criteria);
        }
        $revert_masive_update = MasiveUpdate::create([
            'user_id' => (int) $parent_masive_update->user_id,
            'employee_id' => (int) $auth_user_id,
            'model_name' => EjecucionPorTandasHelper::es_de_articulos($parent_masive_update) ? 'article' : $parent_masive_update->model_name,
            'action' => 'revert',
            'status' => 'pending',
            'from_filter' => false,
            'parent_masive_update_id' => $parent_masive_update->id,
            'criteria_json' => json_encode($criteria),
        ]);

        // Mismo motivo que en create_pending_update: que se vea desde que se pidió.
        BackgroundProcessHelper::iniciar(
            $revert_masive_update->user_id,
            'reversion_masiva',
            'Reversión de una actualización masiva',
            [
                'auth_user_id' => $revert_masive_update->employee_id,
                'referencia'   => $revert_masive_update,
                'unidad'       => 'registros',
                'status'       => 'pendiente',
                'etapa'        => 'En espera del procesador',
                'detalle'      => 'Actualización masiva de ' . DeleteModelsHelper::get_model_label($parent_masive_update->model_name) . ' #' . $parent_masive_update->id,
            ]
        );

        return $revert_masive_update;
    }

    /**
     * Resuelve modelos a actualizar según criterios guardados en el registro.
     *
     * @param \App\Models\MasiveUpdate $masive_update
     * @return array{models: array, used_filters: array}
     */
    public static function resolve_models_from_criteria(MasiveUpdate $masive_update)
    {
        $criteria = json_decode($masive_update->criteria_json, true);
        if (!is_array($criteria)) {
            $criteria = [];
        }

        $model_name = $masive_update->model_name;
        $formated_model_name = GeneralHelper::getModelName($model_name);
        $models = [];
        $used_filters = isset($criteria['used_filters']) ? $criteria['used_filters'] : [];

        $resolved_models_id = isset($criteria['resolved_models_id']) ? $criteria['resolved_models_id'] : [];

        if (count($resolved_models_id)) {
            foreach ($resolved_models_id as $id) {
                $model = $formated_model_name::find($id);
                if ($model) {
                    $models[] = $model;
                }
            }
            return [
                'models' => $models,
                'used_filters' => $used_filters,
            ];
        }

        if ($masive_update->from_filter) {
            $request = Request::create('/', 'PUT', [
                'filter_form' => isset($criteria['filter_form']) ? $criteria['filter_form'] : [],
            ]);
            $search_ct = new SearchController();
            $res = $search_ct->search(
                $request,
                $model_name,
                isset($criteria['filter_form']) ? $criteria['filter_form'] : [],
                0,
                true
            );
            $models = $res['models'];
            $used_filters = $res['used_filters'];
        } else {
            $models_id = isset($criteria['models_id']) ? $criteria['models_id'] : [];
            foreach ($models_id as $id) {
                $model = $formated_model_name::find($id);
                if ($model) {
                    $models[] = $model;
                }
            }
            $used_filters = [
                [
                    'key' => 'Seleccion manual',
                ],
            ];
        }

        return [
            'models' => $models,
            'used_filters' => $used_filters,
        ];
    }

    /**
     * Ejecuta la actualización masiva y persiste cambios por artículo u otros modelos.
     *
     * @param \App\Models\MasiveUpdate $masive_update
     * @return void
     */
    public static function process_update(MasiveUpdate $masive_update)
    {
        // Una masiva de ventas conserva su capacidad; se excluye con la factura del mismo registro.
        $ventas_fiscales = [];
        if (strtolower(GeneralHelper::getModelName($masive_update->model_name)) === strtolower(\App\Models\Sale::class)) {
            $resueltos_fiscales = self::resolve_models_from_criteria($masive_update);
            foreach ($resueltos_fiscales['models'] as $venta_fiscal) {
                if ($venta_fiscal) {
                    $ventas_fiscales[] = (int) $venta_fiscal->id;
                }
            }
        }
        return CandadoDeFacturaHelper::ventas($ventas_fiscales, function () use ($masive_update, $ventas_fiscales) {
        $masive_update->status = 'processing';
        $masive_update->save();

        $criteria = json_decode($masive_update->criteria_json, true);
        $update_form = isset($criteria['update_form']) ? $criteria['update_form'] : [];

        // Los costos declarados como BRUTOS van al final: ver ordenar_formulario_para_costo_bruto().
        $update_form = self::ordenar_formulario_para_costo_bruto($update_form);

        $resolved = self::resolve_models_from_criteria($masive_update);
        $models = $resolved['models'];
        $used_filters = $resolved['used_filters'];
        if (strtolower(GeneralHelper::getModelName($masive_update->model_name)) === strtolower(\App\Models\Sale::class)) {
            foreach ($models as $modelo_fiscal) {
                if ($modelo_fiscal && !in_array((int) $modelo_fiscal->id, $ventas_fiscales, true)) {
                    \App\Http\Controllers\Helpers\Afip\FacturaDeVentaHelper::rechazar('La selección de ventas de la actualización cambió. Volvé a prepararla antes de modificarla.');
                }
            }
        }

        $model_name = $masive_update->model_name;

        /*
         * El registro visible (misión procesos-en-segundo-plano, 18/9/2026) se abre ANTES del
         * tope de 3000 a propósito: si la masiva se rechaza por tamaño, mark_failed() lo
         * encuentra por referencia y el usuario ve "falló" con el motivo, en vez de una masiva
         * que desapareció sin explicación. El total ya se conoce (los modelos están
         * resueltos), así que la barra arranca medible.
         */
        $proceso = self::retomar_o_abrir_proceso(
            $masive_update,
            'actualizacion_masiva',
            'Actualización masiva de ' . DeleteModelsHelper::get_model_label($model_name),
            [
                'total'   => count($models),
                'detalle' => count($models) . ' ' . DeleteModelsHelper::get_model_label($model_name),
                'etapa'   => 'Aplicando los cambios',
            ]
        );

        if (count($models) >= 3000) {
            // Camino viejo (modelos que no son artículos, ya cortado en el encolado): se conserva el texto
            // original porque un test del área (ProcesosEnSegundoPlano) fija que menciona "3000" sin separador.
            throw new Exception('No se permitio actualizar ' . count($models) . ' registros');
        }

        $aplicado = self::aplicar_modelos($masive_update, $models, $proceso);
        $affected_count = $aplicado['afectados'];
        $changes_count = $aplicado['cambios'];
        $non_article_items = $aplicado['otros'];

        $criteria['used_filters_resolved'] = $used_filters;

        /*
         * Avisos de la corrida (misión soporte-t204-m53, ticket #204): lo que la masiva NO pudo
         * aplicar aunque lo intentó (por ejemplo, un Precio manual que el margen o las listas de
         * precio reemplazaron al recalcular). Se guardan en el criterio, junto a lo demás de la
         * corrida, para que notify_result() los cuente en el modal «Resultado». Sólo van si hubo.
         */
        if (!empty($aplicado['avisos'])) {
            $criteria['avisos'] = $aplicado['avisos'];
        }

        $masive_update->criteria_json = json_encode($criteria);
        $masive_update->non_article_items_json = count($non_article_items)
            ? json_encode($non_article_items)
            : null;
        $masive_update->affected_count = $affected_count;
        $masive_update->changes_count = $changes_count;
        $masive_update->status = 'completed';
        $masive_update->error_message = null;
        $masive_update->save();

        // Los mismos números que acaba de guardar la masiva: el detalle del modal y el
        // historial dicen lo mismo.
        BackgroundProcessHelper::completar($proceso, [
            'afectados' => $affected_count,
            'cambios'   => $changes_count,
        ]);

        if ($model_name == 'article') {
            FilterHistoryService::log_action([
                'user_id' => $masive_update->user_id,
                'auth_user_id' => $masive_update->employee_id,
                'action' => 'actualizacion',
                'model_name' => 'article',
                'filtrados_count' => count($models),
                'afectados_count' => $changes_count,
                'used_filters' => $used_filters,
            ]);
        }

        Log::info('MasiveUpdateHelper: actualizacion masiva completada', [
            'masive_update_id' => $masive_update->id,
            'affected_count' => $affected_count,
            'changes_count' => $changes_count,
        ]);
        });
    }

    /** Motor compartido: el llamador por tandas provee una transacción y como máximo 50 modelos. */
    public static function aplicar_modelos(MasiveUpdate $masive_update, $models, $proceso = null)
    {
        $model_name = $masive_update->model_name;
        $criteria = json_decode($masive_update->criteria_json, true);
        $update_form = self::ordenar_formulario_para_costo_bruto($criteria['update_form'] ?? []);
        $affected_count = 0;
        $changes_count = 0;
        $non_article_items = [];

        /** Modelos recorridos hasta ahora, para el avance del registro visible. */
        $recorridos = 0;

        /*
         * Usuario del comercio, resuelto UNA sola vez para toda la masiva.
         *
         * Se resuelve al objeto y no se pasa el id: `debe_aplicar_al_asignar()` hace `User::find()`
         * cuando recibe un id numerico, y aca eso serian hasta 3000 SELECT extra por corrida
         * —tambien con la preferencia apagada, porque la consulta pasa antes de leer la columna—.
         * Con el objeto ya resuelto no hay ninguna query por articulo.
         */
        $user_del_comercio = $model_name == 'article' ? User::find($masive_update->user_id) : null;

        /*
         * Memoria de ESTA corrida para la clave "visible en la tienda, lista X" (misión
         * catalogo-por-lista-tienda, B2 de la revisión independiente, 6/10/2026): la lista se valida
         * una vez y los avisos del log salen una vez, en lugar de una consulta y una línea por
         * artículo (hasta 3000). Es una variable local a propósito y no una estática: ver
         * CatalogoPorListaHelper::nueva_memoria_de_corrida().
         */
        $memoria_de_la_corrida = CatalogoPorListaHelper::nueva_memoria_de_corrida();

        /*
         * «Precio final» con otras listas (misión precios-masivos-listas, ronda 3): el precio manual de la
         * lista va DESPUÉS del margen del artículo, así gana el precio manual en cualquier orden de envío.
         */
        if ($model_name == 'article') {
            $update_form = PrecioPorListaEnMasivaHelper::ordenar_formulario($update_form, $user_del_comercio, $memoria_de_la_corrida);
        }

        /*
         * Articulos que ya tienen sus cambios guardados y a los que les falta el precio (mision
         * recalculo-precios-motor-rapido, 28/9/2026). Ver recalcular_precios_de_la_masiva(): el
         * setFinalPrice() por articulo paso a correr en tandas con el motor en bloque.
         */
        $pendientes_de_precio = [];

        /*
         * Cambios de `price` de los articulos de la tanda pendiente (mision soporte-t204-m53, ticket
         * #204): [article_id => todos los cambios del articulo, tal como se guardaron en el historial].
         * apply_form_change() guarda el precio y lo informa como cambio, pero el recalculo de la tanda
         * puede deshacerlo (el margen lo anula, las listas lo ignoran). Despues de cada recalculo se
         * relee la base y se concilia lo informado con lo que quedo (ver
         * conciliar_precio_manual_persistido()). Se vacia junto con $pendientes_de_precio.
         */
        $cambios_de_precio_pendientes = [];

        /*
         * Cuántas operaciones sobre `price` se contaron por artículo de la tanda pendiente
         * ([article_id => cantidad]). El historial del artículo guarda UN cambio por campo (la última
         * operación pisa a la anterior) pero `$changes_count` suma una vez por operación: si el
         * recálculo deshace el precio hay que descontar todas, no una.
         */
        $operaciones_de_precio_pendientes = [];

        /*
         * Avisos de la corrida: cuantos articulos tuvieron un Precio manual que no persistio
         * (`precio_manual_descartado`) y cuantos lo conservaron pero el comercio trabaja con listas de
         * precio que ese precio no mueve (`precio_manual_sin_efecto_en_listas`).
         *
         * Y los de stock: artículos con «Stock → 0» y stock en los dos signos (`stock_sucursales_mixtas`)
         * o que reparten y recibieron un número que no se puede repartir (`stock_repartido`).
         */
        $avisos = [
            'precio_manual_descartado' => 0,
            'precio_manual_sin_efecto_en_listas' => 0,
            'stock_sucursales_mixtas' => 0,
            'stock_repartido' => 0,
            'stock_sin_permiso' => 0,
        ];

        $tamanio_de_tanda = RecalculoDePreciosEnLote::tamanio_de_lote();

        foreach ($models as $model) {
            // Se cuenta ANTES del continue: un modelo nulo también es un registro recorrido, y
            // si no la barra quedaba por debajo del total hasta que completar() la corrigiera.
            $recorridos++;

            if (!$model) {
                continue;
            }

            $article_changes = [];
            $model_changes = [];
            $model_had_changes = false;

            /*
             * Proveedor que tenia el articulo ANTES de aplicar los cambios de esta masiva. Se lee
             * aca porque apply_form_change() asigna y guarda de una, asi que despues del foreach ya
             * no hay forma de saber cual era.
             *
             * `provider_id` entra a la masiva porque en el SPA la propiedad tiene
             * `use_to_update: true` (src/models/article.js), y apply_form_change() asigna cualquier
             * prop_key de forma generica (`$model->{$prop_key}`), sin nombrar ninguna columna.
             */
            $provider_id_previo = $model_name == 'article' ? $model->provider_id : null;

            foreach ($update_form as $form) {
                $change = self::apply_form_change($model, $form, $user_del_comercio, $masive_update->employee_id, $memoria_de_la_corrida);
                if ($change) {
                    // Si el precio vació el margen, `margen_anterior` es el de ANTES de la masiva (no el de otra tarjeta).
                    $change = PrecioPorListaEnMasivaHelper::con_margen_de_antes_de_la_masiva($change, $article_changes);
                    $model_had_changes = true;
                    $changes_count++;
                    $change_payload = [
                        'old' => $change['old_value'],
                        'new' => $change['new_value'],
                        'operation' => $change['operation'],
                        'form_key' => $change['form_key'],
                    ];
                    /*
                     * Margen / precio manual por lista (misión precios-masivos-listas): el cambio trae
                     * cómo estaba la fila del pivote para poder revertirla. El historial lo ignora.
                     */
                    if (isset($change['pivot_anterior'])) {
                        $change_payload['pivot_anterior'] = $change['pivot_anterior'];
                    }
                    // Precio manual de «Precio final» con otras listas: el margen que se vació, para la reversión.
                    if (array_key_exists('margen_anterior', $change)) {
                        $change_payload['margen_anterior'] = $change['margen_anterior'];
                    }
                    // Stock por sucursal o variante: qué filas se movieron, para la reversión.
                    if (isset($change['filas'])) {
                        $change_payload['filas'] = $change['filas'];
                    }
                    if ($model_name == 'article') {
                        $article_changes[$change['prop_key']] = $change_payload;

                        // Una operación más sobre el precio de este artículo.
                        if ($change['prop_key'] === 'price') {
                            $operaciones_de_precio_pendientes[(int) $model->id] = (isset($operaciones_de_precio_pendientes[(int) $model->id]) ? $operaciones_de_precio_pendientes[(int) $model->id] : 0) + 1;
                        }
                    } else {
                        $model_changes[$change['prop_key']] = $change_payload;
                    }
                }
            }

            // Lo que el stock salteó en este artículo: una vez por artículo y motivo.
            if (isset($memoria_de_la_corrida['stock_salteado'])) {
                foreach (array_keys($memoria_de_la_corrida['stock_salteado']) as $motivo) {
                    $avisos[$motivo]++;
                }
                unset($memoria_de_la_corrida['stock_salteado']);
            }

            if ($model_had_changes) {
                if ($model_name == 'article') {
                    /*
                     * Mision descuentos-proveedor-al-asignar (4/9/2026): cambiar el proveedor en
                     * tanda desde el listado es el mismo acto que cambiarlo de a uno, y el comercio
                     * que prendio la preferencia lo espera igual. Antes del merge de refractor este
                     * camino andaba solo, porque el mecanismo viejo vivia DENTRO del pipeline de
                     * precio (ArticlePricesHelper::aplicar_provider_discounts, eliminada en el
                     * prompt 261) y cualquier setFinalPrice lo disparaba.
                     *
                     * 🔴 El usuario va EXPLICITO. Esto corre en ProcessMasiveUpdateJob, que es
                     * ShouldQueue: en el worker no hay sesion ni Auth::user(), asi que dejar que el
                     * helper resuelva por su cuenta daria false siempre y la preferencia quedaria
                     * muerta acá, sin ningun error que lo delate.
                     *
                     * Va antes del recalculo de precios, que es quien tiene que ver los descuentos
                     * nuevos: los escribe en la base ahora, y el motor lee el articulo de la base
                     * cuando le toca su tanda.
                     */
                    ArticleProviderDiscountHelper::aplicar_al_asignar_proveedor(
                        $model,
                        $provider_id_previo,
                        $user_del_comercio
                    );

                    /*
                     * El precio NO se calcula aca: el articulo queda pendiente y se recalcula con
                     * su tanda (ver recalcular_precios_de_la_masiva()). Sus cambios ya estan
                     * guardados (apply_form_change() y la materializacion escriben en la base), que
                     * es lo unico que el calculo lee.
                     *
                     * 🔴 El attach del historial va ACA, antes del precio, y no despues como
                     * cuando el precio se calculaba en el lugar: los cambios del articulo ya estan
                     * guardados, y el historial tiene que decir que se tocaron aunque el recalculo
                     * de su tanda falle.
                     *
                     * ⚠️ Lo que NO da: una reversion. Si el recalculo falla, la masiva termina en
                     * fallo, y una masiva fallida no se puede revertir desde la pantalla
                     * (can_revert() exige `completed`). Por eso, si el motor tira en una tanda,
                     * esa tanda se recalcula articulo por articulo (ver
                     * recalcular_precios_de_la_masiva()): quedan sin precio nuevo a lo sumo los
                     * articulos que de verdad no se pueden calcular, como en develop.
                     */
                    $pendientes_de_precio[] = $model;
                    $masive_update->articles()->attach($model->id, [
                        'changes_json' => json_encode($article_changes),
                    ]);

                    // Si tocó el precio, se recuerda para conciliarlo después del recálculo.
                    if (isset($article_changes['price'])) {
                        $cambios_de_precio_pendientes[(int) $model->id] = $article_changes;
                    }
                } else {
                    $non_article_items[] = [
                        'model_id' => $model->id,
                        'changes' => $model_changes,
                    ];
                }
                $affected_count++;
            }

            // Tanda llena: se recalcula ya, para no juntar en memoria mas de una tanda de modelos.
            if (count($pendientes_de_precio) >= $tamanio_de_tanda) {
                self::recalcular_precios_de_la_masiva(
                    $pendientes_de_precio,
                    $user_del_comercio,
                    $masive_update->user_id,
                    $masive_update->employee_id
                );

                self::conciliar_precio_manual_persistido(
                    $masive_update,
                    $cambios_de_precio_pendientes,
                    $user_del_comercio,
                    $memoria_de_la_corrida,
                    $affected_count,
                    $changes_count,
                    $avisos,
                    $operaciones_de_precio_pendientes
                );

                $pendientes_de_precio = [];
                $cambios_de_precio_pendientes = [];
                $operaciones_de_precio_pendientes = [];
            }

            /*
             * Avance del registro visible cada CADA_CUANTAS_UNIDADES modelos y no en cada uno:
             * cada llamada es un UPDATE, y en una masiva de 3000 serían 3000 escrituras de
             * más. El broadcast lo regula el helper. Los números parciales viajan para que el
             * detalle del modal ya muestre algo mientras corre.
             */
            if ($proceso !== null && $recorridos % BackgroundProcessHelper::CADA_CUANTAS_UNIDADES === 0) {
                BackgroundProcessHelper::avanzar($proceso, $recorridos, [
                    'resultado' => ['afectados' => $affected_count, 'cambios' => $changes_count],
                ]);
            }
        }

        // La ultima tanda, la que no llego a llenarse.
        self::recalcular_precios_de_la_masiva(
            $pendientes_de_precio,
            $user_del_comercio,
            $masive_update->user_id,
            $masive_update->employee_id
        );

        self::conciliar_precio_manual_persistido(
            $masive_update,
            $cambios_de_precio_pendientes,
            $user_del_comercio,
            $memoria_de_la_corrida,
            $affected_count,
            $changes_count,
            $avisos,
            $operaciones_de_precio_pendientes
        );

        // Sólo viajan los avisos que ocurrieron.
        $avisos = array_filter($avisos, function ($cantidad) {
            return $cantidad > 0;
        });

        return ['afectados' => $affected_count, 'cambios' => $changes_count, 'otros' => $non_article_items, 'avisos' => $avisos];
    }

    /**
     * Concilia los cambios de `price` que la masiva informó con lo que quedó guardado DESPUÉS del
     * recálculo de la tanda (misión soporte-t204-m53, ticket #204, 3DTisk: «Precio manual» informaba
     * 43 cambios y los artículos seguían igual).
     *
     * apply_form_change() guarda `articles.price` y devuelve el cambio, pero setFinalPrice() puede
     * deshacerlo: pone `price` en null cuando el margen manda y, con listas de precio, ignora el
     * manual. Se relee `articles.price` de los artículos de la tanda (una consulta) y, por artículo:
     *
     *  - quedó en el valor nuevo: el cambio es real y queda. Si el comercio trabaja con listas de
     *    precio (sin lista «Precio final»), ese precio no mueve ninguna lista: se cuenta en el aviso
     *    `precio_manual_sin_efecto_en_listas`.
     *  - quedó en null o en el valor de antes: NO persistió. Se saca del historial de la masiva
     *    (si era lo único que tenía el artículo, el artículo sale del historial), se descuenta de
     *    los contadores y se cuenta en el aviso `precio_manual_descartado`.
     *  - quedó en otro valor: se audita el valor real que quedó guardado.
     *
     * @param  \App\Models\MasiveUpdate $masive_update       La masiva en curso.
     * @param  array                    $cambios_pendientes   [article_id => cambios del artículo], con 'price'.
     * @param  \App\Models\User|null    $owner                Dueño del comercio.
     * @param  \ArrayObject|null         $memoria              Memoria de la corrida (comercio resuelto una vez).
     * @param  int                      $affected_count       Contador de afectados (por referencia).
     * @param  int                      $changes_count        Contador de cambios (por referencia).
     * @param  array                    $avisos               Contadores de avisos (por referencia).
     * @param  array                    $operaciones_de_precio [article_id => operaciones sobre `price` contadas]; al descartar se descuentan todas (mínimo 1).
     * @return void
     */
    protected static function conciliar_precio_manual_persistido(MasiveUpdate $masive_update, array $cambios_pendientes, $owner, $memoria, &$affected_count, &$changes_count, array &$avisos, array $operaciones_de_precio = [])
    {
        if (count($cambios_pendientes) === 0) {
            return;
        }

        // Tolerancia: `articles.price` guarda 2 decimales.
        $tolerancia = 0.005;

        // El precio que quedó guardado de cada artículo de la tanda: una sola consulta.
        $precios_guardados = DB::table('articles')
            ->whereIn('id', array_keys($cambios_pendientes))
            ->pluck('price', 'id');

        // Si el comercio calcula todo con listas de precio, el precio manual no las mueve.
        $comercio = PrecioFinalEnMasivaHelper::comercio($owner, $memoria);

        foreach ($cambios_pendientes as $article_id => $article_changes) {

            $persistido = $precios_guardados->has($article_id) ? $precios_guardados->get($article_id) : null;
            $viejo = $article_changes['price']['old'];
            $nuevo = $article_changes['price']['new'];

            // Quitar el precio manual (U3, 07/12): que `price` quede null ES el valor nuevo, no un «no persistió».
            if (is_null($nuevo) && is_null($persistido)) {
                continue;
            }

            // Quedó en el valor nuevo: el cambio es real.
            if (!is_null($persistido) && !is_null($nuevo) && abs((float) $persistido - (float) $nuevo) < $tolerancia) {
                if (!empty($comercio['listas_de_precio'])) {
                    $avisos['precio_manual_sin_efecto_en_listas']++;
                }
                continue;
            }

            $no_persistio = is_null($persistido)
                || (!is_null($viejo) && abs((float) $persistido - (float) $viejo) < $tolerancia);

            // Quedó en otro valor (lo calculó el sistema): se audita lo que de verdad quedó.
            if (!$no_persistio) {
                $article_changes['price']['new'] = $persistido;
                $masive_update->articles()->updateExistingPivot($article_id, [
                    'changes_json' => json_encode($article_changes),
                ]);
                continue;
            }

            // No persistió: fuera del historial y de los contadores.
            unset($article_changes['price']);
            $changes_count -= isset($operaciones_de_precio[$article_id]) ? max(1, (int) $operaciones_de_precio[$article_id]) : 1;
            $avisos['precio_manual_descartado']++;

            if (count($article_changes) === 0) {
                $masive_update->articles()->detach($article_id);
                $affected_count--;
            } else {
                $masive_update->articles()->updateExistingPivot($article_id, [
                    'changes_json' => json_encode($article_changes),
                ]);
            }
        }
    }

    /**
     * Revierte los cambios registrados en una actualización masiva previa.
     *
     * @param \App\Models\MasiveUpdate $revert_masive_update
     * @param \App\Models\MasiveUpdate $parent_masive_update
     * @return void
     */
    public static function process_revert(MasiveUpdate $revert_masive_update, MasiveUpdate $parent_masive_update)
    {
        // Revertir es otra escritura: tampoco puede intercalarse con la emisión en curso.
        $ventas_fiscales = [];
        if (strtolower(GeneralHelper::getModelName($parent_masive_update->model_name)) === strtolower(\App\Models\Sale::class)) {
            $items_fiscales = json_decode($parent_masive_update->non_article_items_json, true);
            foreach (is_array($items_fiscales) ? $items_fiscales : [] as $item_fiscal) {
                if (isset($item_fiscal['model_id'])) {
                    $ventas_fiscales[] = (int) $item_fiscal['model_id'];
                }
            }
        }
        return CandadoDeFacturaHelper::ventas($ventas_fiscales, function () use ($revert_masive_update, $parent_masive_update) {
        $revert_masive_update->status = 'processing';
        $revert_masive_update->save();

        /*
         * El registro visible de la reversión apunta a la masiva DE REVERSIÓN (la hija), que
         * es la que tiene status propio y la que mark_failed() recibe si algo se rompe. El
         * total son los registros que la masiva original tocó: el pivot para artículos, la
         * lista guardada en JSON para el resto. Los loops de abajo avanzan sobre esta fila.
         */
        self::retomar_o_abrir_proceso(
            $revert_masive_update,
            'reversion_masiva',
            'Reversión de una actualización masiva',
            [
                'total'   => self::cantidad_de_registros_a_revertir($parent_masive_update),
                'detalle' => 'Actualización masiva de ' . DeleteModelsHelper::get_model_label($parent_masive_update->model_name) . ' #' . $parent_masive_update->id,
                'etapa'   => 'Restaurando los valores anteriores',
            ]
        );

        if ($parent_masive_update->model_name != 'article') {
            self::revert_non_article_items($revert_masive_update, $parent_masive_update);
        } else {
            self::revert_article_pivot_changes($revert_masive_update, $parent_masive_update);
        }

        $parent_masive_update->status = 'reverted';
        $parent_masive_update->reverted_at = now();
        $parent_masive_update->save();

        $revert_masive_update->affected_count = $parent_masive_update->affected_count;
        $revert_masive_update->changes_count = $parent_masive_update->changes_count;
        $revert_masive_update->status = 'completed';
        $revert_masive_update->save();

        BackgroundProcessHelper::completar(BackgroundProcessHelper::por_referencia($revert_masive_update), [
            'afectados' => (int) $revert_masive_update->affected_count,
            'cambios'   => (int) $revert_masive_update->changes_count,
        ]);
        });
    }

    /**
     * El registro visible de la masiva, ya en `en_proceso` y con su total.
     *
     * Lo normal es que exista desde create_pending_update()/create_pending_revert() (nació en
     * el request, en `pendiente`) y acá solo se lo retome; si no existe —una masiva encolada
     * antes de este cambio, o un registro que no se pudo crear—, se abre recién ahora. En los
     * dos casos el resultado es el mismo: una fila en_proceso con el total, la etapa y el
     * detalle, sobre la que avanzan los loops.
     *
     * @param \App\Models\MasiveUpdate $masive_update
     * @param string $tipo
     * @param string $titulo
     * @param array  $opciones  total, detalle, etapa.
     * @return \App\Models\BackgroundProcess|null
     */
    protected static function retomar_o_abrir_proceso(MasiveUpdate $masive_update, $tipo, $titulo, array $opciones)
    {
        $proceso = BackgroundProcessHelper::por_referencia($masive_update);

        if (!is_null($proceso)) {
            $opciones['forzar_broadcast'] = true;

            return BackgroundProcessHelper::avanzar($proceso, 0, $opciones);
        }

        return BackgroundProcessHelper::iniciar($masive_update->user_id, $tipo, $titulo, array_merge($opciones, [
            'auth_user_id' => $masive_update->employee_id,
            'referencia'   => $masive_update,
            'unidad'       => 'registros',
        ]));
    }

    /**
     * Cuántos registros va a recorrer la reversión: el total de la barra del registro visible.
     *
     * @param \App\Models\MasiveUpdate $parent_masive_update
     * @return int
     */
    protected static function cantidad_de_registros_a_revertir(MasiveUpdate $parent_masive_update)
    {
        if ($parent_masive_update->model_name == 'article') {
            return (int) $parent_masive_update->articles()->count();
        }

        $items = json_decode($parent_masive_update->non_article_items_json, true);

        return is_array($items) ? count($items) : 0;
    }

    /**
     * Indica si un valor de formulario numérico/texto trae dato para aplicar.
     *
     * @param mixed $value
     * @return bool
     */
    protected static function form_scalar_value_is_filled($value)
    {
        return !is_null($value) && $value !== '';
    }

    /**
     * Si un `set_` de la masiva NO cambió nada (y entonces no se registra en el historial).
     *
     * Para todas las columnas es la comparación de siempre, `==`. 🔴 SALVO EL STOCK MÍNIMO
     * (`stock_min`, revisión independiente de la misión agente-mejoras-uso-real, 30/10/2026): ahí NULL
     * quiere decir "sin mínimo" y 0 quiere decir "avisame cuando se acabe", y con `==` (en PHP null ==
     * 0) setear 0 sobre un artículo sin mínimo se GUARDABA sin registrarse como cambio, así que la
     * reversión no lo podía deshacer. Para esa columna la comparación es estricta: null contra null es
     * igual; null contra un número, distinto; dos números, por su valor. Las demás columnas no cambian.
     *
     * @param  string  $prop_key
     * @param  mixed  $viejo
     * @param  mixed  $nuevo
     * @return bool
     */
    protected static function set_sin_cambio($prop_key, $viejo, $nuevo)
    {
        if ($prop_key !== 'stock_min') {
            return $viejo == $nuevo;
        }

        if (is_null($viejo) || is_null($nuevo)) {
            return is_null($viejo) && is_null($nuevo);
        }

        return (float) $viejo == (float) $nuevo;
    }

    /**
     * Indica si un checkbox de actualización masiva debe aplicarse (solo 0 o 1 explícitos).
     *
     * @param mixed $value
     * @return bool
     */
    protected static function checkbox_value_means_modify($value)
    {
        return $value === 0
            || $value === 1
            || $value === '0'
            || $value === '1';
    }

    /**
     * Si la propiedad que la masiva quiere tocar es el stock de un articulo.
     *
     * @param  mixed   $model
     * @param  string  $prop_key
     * @return bool
     */
    protected static function es_stock_de_articulo($model, $prop_key)
    {
        return $model instanceof Article && $prop_key === 'stock';
    }

    /**
     * Lleva el stock de un articulo al valor que pide la masiva, pero POR UN MOVIMIENTO DE STOCK
     * y no escribiendo la columna (auditoria de stock, 5/9/2026).
     *
     * Escribir `articles.stock` a mano era el unico camino de la aplicacion que cambiaba el stock
     * sin dejar rastro en `stock_movements`: el historial del articulo no explicaba el salto, y en
     * un articulo con depositos la columna quedaba desalineada de la suma de depositos hasta el
     * siguiente movimiento, que la pisaba (era ademas el estado desde el que borrar una venta
     * perdia stock, ver el test 17 de ventas). Por eso:
     *
     *  - Un articulo con stock GLOBAL (sin depositos ni variantes) recibe un "Ingreso manual" por
     *    la diferencia, con la observacion que dice de donde salio. La cantidad ya esta en
     *    unidades (`sin_unidades_individuales`), porque la masiva escribe el stock final que el
     *    usuario ve en el listado, no bultos.
     *  - Un articulo con depositos o variantes no recibe un numero global: su stock es la suma de esas
     *    partes y el numero no dice a cual deposito o variante va. EXCEPCIONES: con UNA sola sucursal
     *    y sin variantes va a esa sucursal (misión sucursal-siempre, D15); y «fijar 0» sin ninguna
     *    fila en positivo lleva a 0 cada fila en negativo (misión stock-masivo-sucursales). Lo que se
     *    saltea se anota en la memoria de la corrida para avisarlo (ver aplicar_stock_repartido()).
     *
     * @param  \App\Models\Article    $model
     * @param  float                  $nuevo        Stock final que pide la masiva.
     * @param  string                 $operation    set | increment | decrement | revert (para el registro).
     * @param  string                 $form_key
     * @param  \App\Models\User|null  $owner        Dueño del comercio (la masiva corre en cola, sin sesion).
     * @param  int|null               $employee_id  Quien disparo la masiva.
     * @param  \ArrayObject|null      $memoria      Memoria de la corrida, donde se anota lo salteado.
     * @return array|null  El cambio aplicado, con la misma forma que devuelve apply_form_change().
     */
    protected static function aplicar_stock_por_movimiento($model, $nuevo, $operation, $form_key, $owner = null, $employee_id = null, $memoria = null)
    {
        // De la fila, no del modelo: un item anterior de la misma masiva pudo haberlo movido.
        $old_value = DB::table('articles')->where('id', $model->id)->value('stock');
        $old_value = is_null($old_value) ? null : (float) $old_value;

        // "Reparte" sin contar las filas de domicilios de comprador (buyer_id): no son sucursales.
        if ($model->addresses()->whereNull('addresses.buyer_id')->count() >= 1 && count($model->article_variants) == 0) {

            /*
             * Misión sucursal-siempre (23/10/2026, D15): con UNA sola sucursal el negocio ve el stock
             * como un total (D1), así que el número de la masiva es el stock de esa sucursal: se lleva la
             * fila al valor pedido con un movimiento por la diferencia contra la fila. Con dos o más, un
             * número global no dice a qué sucursal va: se saltea como siempre.
             */
            $unica = Address::unica_sucursal_de(!is_null($owner) ? $owner->id : $model->user_id);

            if (!is_null($unica)) {
                return self::aplicar_stock_en_la_unica_sucursal($model, $nuevo, $operation, $form_key, $unica, $old_value, $owner, $employee_id);
            }
        }

        if (count($model->addresses) >= 1 || count($model->article_variants) >= 1) {
            return self::aplicar_stock_repartido($model, $nuevo, $operation, $form_key, $owner, $employee_id, $memoria);
        }

        /*
            Un articulo SIN stock (null: no lo lleva) al que se le fija 0 no necesita movimiento:
            se escribe la columna, que es lo unico que cambia. Revertirlo a null se resuelve en
            revert_masive_update(), que limpia la columna.
        */
        if (is_null($old_value) && (float) $nuevo == 0.0) {

            if ($operation === 'revert') {
                return null;
            }

            DB::table('articles')->where('id', $model->id)->update(['stock' => 0]);
            $model->stock = 0;
            $model->syncOriginalAttribute('stock');

            return [
                'prop_key' => 'stock',
                'old_value' => null,
                'new_value' => 0,
                'operation' => $operation,
                'form_key' => $form_key,
            ];
        }

        $actual = is_null($old_value) ? 0 : $old_value;
        $delta = (float) $nuevo - $actual;

        if (abs($delta) < 0.0001) {
            return null;
        }

        $ct = new StockMovementController();
        $ct->crear([
            'model_id'                      => $model->id,
            'amount'                        => $delta,
            'concepto_stock_movement_name'  => 'Ingreso manual',
            'observations'                  => 'Actualizacion masiva del listado ('.$operation.')',
            'sin_unidades_individuales'     => true,
        ], false, $owner, $employee_id);

        // El modelo en memoria sigue en uso por el resto de la masiva (precios, sync).
        $model->stock = $model->fresh()->stock;
        $model->syncOriginalAttribute('stock');

        return [
            'prop_key' => 'stock',
            'old_value' => $old_value,
            'new_value' => $model->stock,
            'operation' => $operation,
            'form_key' => $form_key,
        ];
    }

    /**
     * El stock que pide la masiva sobre un artículo que reparte por sucursales o variantes. Sólo «fijar
     * 0» sin ninguna fila en positivo se puede cumplir sin borrar stock: cada fila negativa va a 0. El
     * resto se saltea y se anota el motivo en la memoria de la corrida. Una reversión sin `filas` se
     * saltea sin aviso.
     *
     * @param  \App\Models\Article    $model
     * @param  float                  $nuevo
     * @param  string                 $operation
     * @param  string                 $form_key
     * @param  \App\Models\User|null  $owner
     * @param  int|null               $employee_id
     * @param  \ArrayObject|null      $memoria
     * @return array|null
     */
    protected static function aplicar_stock_repartido($model, $nuevo, $operation, $form_key, $owner, $employee_id, $memoria)
    {
        if ($operation === 'revert') {
            Log::info('Masiva de stock: el articulo '.$model->id.' reparte por depositos o variantes, no se revierte un stock global. Se saltea.');
            return null;
        }

        $motivo = 'stock_repartido';

        if ($operation === 'set' && abs((float) $nuevo) < StockPorSucursalEnMasivaHelper::MARGEN) {

            list($negativas, $positivas) = StockPorSucursalEnMasivaHelper::signos(StockPorSucursalEnMasivaHelper::filas_de($model));

            if (!$positivas) {
                return $negativas
                    ? StockPorSucursalEnMasivaHelper::poner_negativos_en_cero($model, 'Actualizacion masiva del listado (set)', $form_key, $owner, $employee_id, $memoria)
                    : null;
            }

            if ($negativas) {
                $motivo = 'stock_sucursales_mixtas';
            }
        }

        Log::info('Masiva de stock: el articulo '.$model->id.' reparte por depositos o variantes, se saltea ('.$motivo.').');

        StockPorSucursalEnMasivaHelper::anotar_salteado($memoria, $motivo);

        return null;
    }

    /**
     * D15 de la misión sucursal-siempre: el stock que pide la masiva, escrito en la ÚNICA sucursal de
     * un negocio que tiene una sola. Mismo movimiento que el del stock global ("Ingreso manual", la
     * observación de la masiva, sin unidades por bulto), pero por la diferencia contra la FILA de la
     * sucursal y nombrándola (`to` si entra, `from` si sale, como lo lee el motor).
     *
     * @param  \App\Models\Article    $model
     * @param  float                  $nuevo
     * @param  string                 $operation
     * @param  string                 $form_key
     * @param  \App\Models\Address    $unica
     * @param  float|null             $old_value   articles.stock antes (para el registro de la masiva).
     * @param  \App\Models\User|null  $owner
     * @param  int|null               $employee_id
     * @return array|null
     */
    protected static function aplicar_stock_en_la_unica_sucursal($model, $nuevo, $operation, $form_key, $unica, $old_value, $owner = null, $employee_id = null)
    {
        $delta = round((float) $nuevo - Address::stock_en_fila($model->id, $unica->id), 2);

        if (abs($delta) < 0.0001) {
            return null;
        }

        $ct = new StockMovementController();
        $ct->crear([
            'model_id'                      => $model->id,
            'amount'                        => $delta,
            ($delta < 0 ? 'from_address_id' : 'to_address_id') => $unica->id,
            'concepto_stock_movement_name'  => 'Ingreso manual',
            'observations'                  => 'Actualizacion masiva del listado ('.$operation.')',
            'sin_unidades_individuales'     => true,
        ], false, $owner, $employee_id);

        $model->stock = $model->fresh()->stock;
        $model->syncOriginalAttribute('stock');

        return [
            'prop_key' => 'stock',
            'old_value' => $old_value,
            'new_value' => $model->stock,
            'operation' => $operation,
            'form_key' => $form_key,
        ];
    }

    /**
     * Misión `masiva-costo-neto-o-bruto` (3/10/2026) — ¿el ítem del formulario declara que el costo
     * que se está cargando es BRUTO (con IVA incluido)?
     *
     * Es la quinta vía que escribe `articles.cost` a partir de un número que fijó una persona, y
     * aplica la MISMA regla que el ABM, la compra y el import: **el que carga el costo declara si es
     * neto o bruto; si es bruto el sistema le saca el IVA con la alícuota del artículo; siempre se
     * guarda el neto**. La decisión final la toma el resolvedor único
     * ArticlePricesHelper::el_costo_cargado_es_bruto(), así que un Monotributista migrado nunca
     * descompone aunque le llegue `true`.
     *
     * 🔴 Solo cuenta si la clave `cost_incluye_iva` VIENE en el ítem. Ausente o null significa "como
     * siempre" (neto): es lo que mandan el asistente de IA (PropuestaActualizacionMasivaIaHelper),
     * las masivas que ya estaban encoladas y una SPA vieja en caché. Si acá se asumiera algo ante
     * la ausencia, un `set_cost` que hoy se guarda tal cual pasaría a descomponerse en silencio.
     *
     * Solo aplica a la propiedad `cost` de un Article: cualquier otro modelo o campo ignora la clave.
     *
     * @param  mixed                $model     Registro que se está actualizando.
     * @param  string               $prop_key  Propiedad que toca el ítem (`cost`, `stock`...).
     * @param  array                $form      Ítem del formulario.
     * @param  \App\Models\User|null $owner     Dueño del comercio (la masiva corre en cola, sin sesión).
     * @return bool                            true si el valor del ítem hay que tratarlo como bruto.
     */
    protected static function costo_declarado_como_bruto($model, $prop_key, $form, $owner = null)
    {
        if (!($model instanceof Article) || $prop_key !== 'cost') {
            return false;
        }

        if (!array_key_exists('cost_incluye_iva', $form) || is_null($form['cost_incluye_iva'])) {
            return false;
        }

        return ArticlePricesHelper::el_costo_cargado_es_bruto($owner, $form['cost_incluye_iva']);
    }

    /**
     * Costo NETO de un número que la persona declaró BRUTO, redondeado a los 6 decimales de la
     * columna `articles.cost`.
     *
     * Se redondea acá y no se deja que lo haga MySQL al guardar porque `apply_form_change()` decide
     * si hubo cambio comparando `old_value == $model->cost` ANTES de que MySQL redondee: con el
     * neto sin redondear (826,4462809917355) contra el guardado ("826.446281") una masiva repetida
     * contaba como cambio cada artículo, adjuntaba un pivot y metía 13 decimales en `changes_json`.
     * No dañaba datos, pero inflaba los números del historial.
     *
     * @param  \App\Models\Article $model  Artículo cuya alícuota se usa.
     * @param  float               $bruto  Costo con IVA incluido.
     * @return float                       Costo neto, a 6 decimales.
     */
    protected static function costo_neto_de_un_bruto($model, $bruto)
    {
        return round(ArticlePricesHelper::back_out_iva($model, $bruto), 6);
    }

    /**
     * Aumenta o disminuye el costo de un artículo en un porcentaje, REDONDEANDO EL BRUTO.
     *
     * Sin redondeo, un % sobre el neto y el mismo % sobre el bruto dan exactamente el mismo costo
     * (el IVA es un factor constante), así que apply_form_change() sigue por su camino de siempre.
     * El redondeo es lo único que los distingue: la persona que declara "mi costo es el bruto" y
     * pide redondear espera ver redondeado ESE número (1270,5 → 1271), no el neto (1050 → 1050). Por
     * eso se va al bruto, se aplica el %, se redondea y se vuelve al neto, que es lo que se guarda.
     *
     * @param  \App\Models\Article $model       Artículo con el costo neto actual.
     * @param  float               $porcentaje  Porcentaje con signo (positivo aumenta, negativo disminuye).
     * @return float                            Nuevo costo NETO (sin IVA).
     */
    protected static function variar_costo_en_bruto($model, $porcentaje)
    {
        /*
         * 🔴 El bruto se limpia a 4 decimales ANTES de aplicar el %, y el resultado también antes de
         * redondearlo a entero. `articles.cost` es decimal(22,6): el neto guardado ya viene
         * redondeado (100 / 1,21 = 82,644628) y al volver a sumarle el IVA el bruto no da exacto
         * (99,99999988 en vez de 100). Con eso un empate genuino en .5 (100 + 5,5% = 105,5) caía
         * a 105 en vez de 106 con ROUND_HALF_UP, y pasaba en la mitad de los empates (medido por el
         * checker adversarial de la Fase 7). Redondear a 4 decimales absorbe ese ruido sin mover
         * ningún valor que no sea un empate.
         */
        $bruto_actual = round(ArticlePricesHelper::sumar_iva($model, (float) $model->cost), 4);

        $bruto_nuevo = round(round($bruto_actual + ($bruto_actual * $porcentaje / 100), 4), 0, PHP_ROUND_HALF_UP);

        // A 6 decimales, que es lo que guarda la columna: ver costo_neto_de_un_bruto().
        return self::costo_neto_de_un_bruto($model, $bruto_nuevo);
    }

    /**
     * Deja al final del formulario los costos declarados como BRUTOS, respetando el orden relativo
     * del resto.
     *
     * Si la misma masiva cambia la alícuota (`iva_id`) y fija un costo bruto, el back-out tiene que
     * usar la alícuota NUEVA, igual que el ABM (que asigna `iva_id` antes de descomponer). El
     * formulario llega en el orden de las tarjetas de la pantalla, que no garantiza eso. Los ítems
     * sin la declaración no se mueven de lugar, así que una masiva sin costo bruto corre idéntica.
     *
     * @param  array $update_form Ítems del formulario tal como se guardaron al encolar.
     * @return array              Los mismos ítems, con los de costo bruto al final.
     */
    protected static function ordenar_formulario_para_costo_bruto($update_form)
    {
        if (!is_array($update_form)) {
            return $update_form;
        }

        $primeros = [];
        $costos_brutos = [];

        foreach ($update_form as $form) {
            /*
             * Misma conversión que usa la decisión final (el resolvedor castea con
             * FILTER_VALIDATE_BOOLEAN): con `!empty()` un string "false" o "off" se movía al final
             * aunque después se tratara como neto, y eso podía cambiar el orden de dos ítems de
             * costo en el mismo formulario. Desde la pantalla llega un booleano JSON; esto cubre la
             * API directa.
             */
            $es_costo_bruto = is_array($form)
                && isset($form['cost_incluye_iva'])
                && filter_var($form['cost_incluye_iva'], FILTER_VALIDATE_BOOLEAN)
                && isset($form['key'])
                && in_array($form['key'], ['set_cost', 'increment_cost', 'decrement_cost'], true);

            if ($es_costo_bruto) {
                $costos_brutos[] = $form;
            } else {
                $primeros[] = $form;
            }
        }

        return array_merge($primeros, $costos_brutos);
    }

    /**
     * Aplica un ítem del formulario de actualización y devuelve el cambio si hubo modificación.
     *
     * @param object $model
     * @param array $form
     * @param \App\Models\User|null $owner
     * @param int|null $employee_id
     * @param \ArrayObject|null $memoria_de_la_corrida  Memoria de la corrida para "visible en la tienda,
     *        lista X" (CatalogoPorListaHelper::nueva_memoria_de_corrida()). Opcional: sin ella la lista
     *        se valida en cada llamada, como antes.
     * @return array|null
     */
    public static function apply_form_change($model, $form, $owner = null, $employee_id = null, $memoria_de_la_corrida = null)
    {
        if (!is_array($form) || !isset($form['type']) || !isset($form['key'])) {
            return null;
        }

        /*
         * "Visible en la tienda, lista X" (misión catalogo-por-lista-tienda, 5/10/2026): la clave
         * `visible_en_tienda_lista_{id}` (checkbox, 0 o 1) no es una columna de `articles` sino
         * del pivote `article_price_type` de ESA lista, así que tiene su propia rama, y va ANTES
         * que todas las genéricas: la de checkbox de abajo haría `$model->visible_en_tienda_lista_5
         * = 1; $model->save()` y la masiva entera terminaría en "Unknown column". La rama valida
         * que la lista sea del dueño (con el `$owner` que llega, porque en la cola no hay sesión),
         * escribe el pivote y devuelve el cambio con la forma de siempre para poder revertirlo
         * (ver revert_article_pivot_changes()). Detalle en CatalogoPorListaHelper::aplicar_en_masiva().
         */
        if (CatalogoPorListaHelper::es_clave_de_masiva($form['key'])) {
            return CatalogoPorListaHelper::aplicar_en_masiva($model, $form, $owner, $memoria_de_la_corrida);
        }

        /*
         * "Stock mínimo / máximo de la sucursal X" (misión agente-mejoras-uso-real, E2, 29/10/2026): la
         * clave `stock_min_sucursal_{id}` / `stock_max_sucursal_{id}` es una columna del pivote
         * `address_article` de ESA sucursal, no de `articles`. Rama propia y antes de las genéricas por
         * el mismo motivo que la de arriba ("Unknown column"). Escribe solo esa columna, solo sobre una
         * fila que ya existe, y devuelve el cambio con la forma de siempre para la reversión. Detalle
         * en StockMinimoMaximoEnMasivaHelper.
         */
        if (StockMinimoMaximoEnMasivaHelper::es_clave_de_masiva($form['key'])) {
            return StockMinimoMaximoEnMasivaHelper::aplicar_en_masiva($model, $form, $owner, $memoria_de_la_corrida);
        }

        /*
         * "Margen de ganancia / precio manual de la lista X" (misión precios-masivos-listas,
         * 1/12/2026): `{increment|decrement|set}_{percentage_gain|price}_lista_{id}` vive en el pivote
         * `article_price_type`, no en `articles`. Rama propia y antes de las genéricas (darían "Unknown
         * column"). Valida negocio y lista, escribe sólo el pivote (el motor recalcula el precio en la
         * tanda) y deja `pivot_anterior` para la reversión. Detalle en PrecioPorListaEnMasivaHelper.
         */
        if (PrecioPorListaEnMasivaHelper::es_clave_de_masiva($form['key'])) {
            return PrecioPorListaEnMasivaHelper::aplicar_en_masiva($model, $form, $owner, $memoria_de_la_corrida);
        }

        /*
         * «Precio manual» de la lista «Precio final» con otras listas (misión precios-masivos-listas, ronda 2):
         * la SPA le arma a esa lista las tarjetas con las claves globales `set_price` / `increment_price` /
         * `decrement_price`. Sólo en una cuenta con listas por artículo Y con la lista «Precio final», fijar
         * el precio vacía el margen del artículo (como la ficha) y un % sólo toca a los que ya tienen precio
         * manual. Fuera de ese contexto no interviene y siguen las ramas genéricas de siempre. Si da false,
         * que la resuelva la rama genérica. Detalle en PrecioPorListaEnMasivaHelper.
         */
        if (PrecioPorListaEnMasivaHelper::es_precio_global_con_precio_final($model, $form, $owner, $memoria_de_la_corrida)) {
            $cambio_de_precio = PrecioPorListaEnMasivaHelper::aplicar_precio_global_con_precio_final($model, $form, $memoria_de_la_corrida);

            if ($cambio_de_precio !== false) {
                return $cambio_de_precio;
            }
        }

        /*
         * "Precio final sube/baja X %" (misión asistente-masiva-precio-manual, 10/10/2026): no es una
         * columna sino el precio que se cobra, así que tiene su propia rama. La palanca se decide por
         * artículo, con el comercio: en uno de precio manual sube ese precio; donde el margen no mueve
         * el precio (listas de precio, listas por categoría, proveedor con costo de lista + IVA) sube
         * el costo; en el resto de los de costo + margen recalcula SU margen; en uno sin costo ni
         * precio no escribe nada. Devuelve el cambio con la forma de siempre (sobre `price`, `cost` o
         * `percentage_gain`), así que la reversión de siempre lo restaura. El dueño va explícito (en
         * la cola no hay sesión) y la memoria de la corrida hace que el comercio se resuelva una vez
         * por corrida y el proveedor una vez por proveedor. Detalle en PrecioFinalEnMasivaHelper.
         */
        if (PrecioFinalEnMasivaHelper::es_de_la_masiva($form)) {
            return PrecioFinalEnMasivaHelper::aplicar($model, $form, $owner, $memoria_de_la_corrida);
        }

        /*
         * "Reemplazá tal texto por tal otro en el nombre" (misión asistente-diario-20261119, rama C, A4):
         * `type: reemplazo_de_texto` no lo lee ninguna rama genérica, así que va antes que ellas. Cambia
         * solo ese pedazo del nombre y devuelve el cambio sobre `name` con el nombre entero de antes, que
         * es lo que la reversión genérica restaura tal cual. Detalle en RenombreEnMasivaHelper.
         */
        if (\App\Http\Controllers\Helpers\article\RenombreEnMasivaHelper::es_de_la_masiva($form)) {
            return \App\Http\Controllers\Helpers\article\RenombreEnMasivaHelper::aplicar($model, $form, $owner);
        }

        /*
         * "Sacale el cero de adelante a los códigos de ese proveedor" (misión asistente-diario-20261202, P2):
         * `type: codigo_de_proveedor` no lo lee ninguna rama genérica, así que va antes que ellas. Cambia el código
         * del artículo y el de su fila de `article_provider`, sólo de los ids que vio la persona en la tarjeta, sin
         * dejar repetidos ni vacíos, y devuelve el cambio con `pivot_anterior` para la reversión. Detalle en
         * CodigoDeProveedorEnMasivaHelper.
         */
        if (\App\Http\Controllers\Helpers\article\CodigoDeProveedorEnMasivaHelper::es_de_la_masiva($form)) {
            return \App\Http\Controllers\Helpers\article\CodigoDeProveedorEnMasivaHelper::aplicar($model, $form, $owner, $memoria_de_la_corrida);
        }

        /*
         * «Negativos a cero» (misión stock-masivo-sucursales): sólo lo manda el asistente. Cada sucursal o
         * variante en negativo va a 0 con su movimiento; el stock positivo no se toca.
         */
        if (StockPorSucursalEnMasivaHelper::es_del_formulario($form)) {
            return StockPorSucursalEnMasivaHelper::poner_negativos_en_cero($model, 'Actualizacion masiva del listado (negativos a cero)', $form['key'], $owner, $employee_id, $memoria_de_la_corrida);
        }

        if ($form['type'] == 'number' && strpos($form['key'], 'decrement') !== false && self::form_scalar_value_is_filled($form['value'])) {
            $prop_key = substr($form['key'], 10);
            $old_value = $model->{$prop_key};

            /*
             * Un porcentaje de nada es nada (misión asistente-masiva-precio-manual, 10/10/2026): con la
             * columna en null, `null * x / 100` daba 0 y se GUARDABA 0 sin contarlo como cambio (en
             * PHP null == 0), así que ni el historial ni la reversión se enteraban. En un artículo sin
             * margen ese `price = 0.00` quedaba leyéndose después como un precio manual de $0. Ahora
             * no se escribe nada. El stock sigue por su camino de siempre (aplicar_stock_por_movimiento()).
             */
            if (is_null($old_value) && !self::es_stock_de_articulo($model, $prop_key)) {
                return null;
            }

            $value = $model->{$prop_key} * (float) $form['value'] / 100;
            $nuevo = $model->{$prop_key} - $value;
            if (!empty($form['round']) && self::costo_declarado_como_bruto($model, $prop_key, $form, $owner)) {
                // Costo BRUTO + redondear: se redondea el bruto, no el neto. Ver variar_costo_en_bruto().
                $nuevo = self::variar_costo_en_bruto($model, -1 * (float) $form['value']);
            } elseif (!empty($form['round'])) {
                $nuevo = round($nuevo, 0, PHP_ROUND_HALF_UP);
            }

            if (self::es_stock_de_articulo($model, $prop_key)) {
                return self::aplicar_stock_por_movimiento($model, $nuevo, 'decrement', $form['key'], $owner, $employee_id, $memoria_de_la_corrida);
            }

            $model->{$prop_key} = $nuevo;
            $model->save();

            if ($old_value == $model->{$prop_key}) {
                return null;
            }

            return [
                'prop_key' => $prop_key,
                'old_value' => $old_value,
                'new_value' => $model->{$prop_key},
                'operation' => 'decrement',
                'form_key' => $form['key'],
            ];
        }

        if ($form['type'] == 'number' && strpos($form['key'], 'increment') !== false && self::form_scalar_value_is_filled($form['value'])) {
            $prop_key = substr($form['key'], 10);
            $old_value = $model->{$prop_key};

            // Mismo motivo que en la rama de decrement: sobre null no se escribe un 0.
            if (is_null($old_value) && !self::es_stock_de_articulo($model, $prop_key)) {
                return null;
            }

            $value = $model->{$prop_key} * (float) $form['value'] / 100;
            $nuevo = $model->{$prop_key} + $value;
            if (!empty($form['round']) && self::costo_declarado_como_bruto($model, $prop_key, $form, $owner)) {
                // Costo BRUTO + redondear: se redondea el bruto, no el neto. Ver variar_costo_en_bruto().
                $nuevo = self::variar_costo_en_bruto($model, (float) $form['value']);
            } elseif (!empty($form['round'])) {
                $nuevo = round($nuevo, 0, PHP_ROUND_HALF_UP);
            }

            if (self::es_stock_de_articulo($model, $prop_key)) {
                return self::aplicar_stock_por_movimiento($model, $nuevo, 'increment', $form['key'], $owner, $employee_id, $memoria_de_la_corrida);
            }

            $model->{$prop_key} = $nuevo;
            $model->save();

            if ($old_value == $model->{$prop_key}) {
                return null;
            }

            return [
                'prop_key' => $prop_key,
                'old_value' => $old_value,
                'new_value' => $model->{$prop_key},
                'operation' => 'increment',
                'form_key' => $form['key'],
            ];
        }

        /*
         * Quitar el PRECIO MANUAL (misión asistente-diario-20261207, U3): sólo lo manda el asistente, con `vaciar: true`.
         * `price` vuelve a null y la tanda recalcula el precio. La pantalla no manda `vaciar` (sigue la rama `set_`).
         * Un 0 no sirve para quitarlo: se leería como un precio manual de $0.
         */
        if ($form['type'] == 'number' && $form['key'] === 'set_price' && !empty($form['vaciar'])) {
            $old_value = $model->price;

            // Ya no tenía precio manual (null o vacío): no hay nada que quitar ni que revertir.
            if (is_null($old_value) || $old_value === '') {
                return null;
            }

            $model->price = null;
            $model->save();

            return ['prop_key' => 'price', 'old_value' => $old_value, 'new_value' => null, 'operation' => 'set', 'form_key' => 'set_price'];
        }

        if ($form['type'] == 'number' && strpos($form['key'], 'set_') !== false && self::form_scalar_value_is_filled($form['value'])) {
            $prop_key = substr($form['key'], 4);
            $old_value = $model->{$prop_key};

            if (self::es_stock_de_articulo($model, $prop_key)) {
                return self::aplicar_stock_por_movimiento($model, (float) $form['value'], 'set', $form['key'], $owner, $employee_id, $memoria_de_la_corrida);
            }

            /*
             * Misión `masiva-costo-neto-o-bruto` (3/10/2026): si la persona declaró que el valor
             * que fija es el costo BRUTO (con IVA), se le saca el IVA con la alícuota de ESTE
             * artículo y se guarda el neto, que es la convención del sistema para `articles.cost`.
             * Sin la declaración (o con ella en false) se guarda tal cual, como siempre.
             */
            if (self::costo_declarado_como_bruto($model, $prop_key, $form, $owner)) {
                $model->{$prop_key} = self::costo_neto_de_un_bruto($model, (float) $form['value']);
            } else {
                $model->{$prop_key} = (float) $form['value'];
            }
            $model->save();

            if (self::set_sin_cambio($prop_key, $old_value, $model->{$prop_key})) {
                return null;
            }

            return [
                'prop_key' => $prop_key,
                'old_value' => $old_value,
                'new_value' => $model->{$prop_key},
                'operation' => 'set',
                'form_key' => $form['key'],
            ];
        }

        /*
         * Dejar al artículo SIN proveedor (misión asistente-diario-20261206, U3): sólo lo manda el asistente, con
         * `vaciar: true`. La pantalla nunca lo manda, y sin esa marca un valor vacío o 0 sigue sin cambiar nada (rama de abajo).
         */
        if (
            $form['type'] == 'search'
            && $form['key'] === 'provider_id'
            && !empty($form['vaciar'])
        ) {
            $old_value = $model->provider_id;
            $model->provider_id = null;
            $model->save();

            if (is_null($old_value)) {
                return null;
            }

            return [
                'prop_key' => 'provider_id',
                'old_value' => $old_value,
                'new_value' => null,
                'operation' => 'set',
                'form_key' => 'provider_id',
            ];
        }

        if (
            $form['type'] == 'search'
            && strpos($form['key'], '_id') !== false
            && self::form_scalar_value_is_filled($form['value'])
            && $form['value'] != 0
        ) {
            $prop_key = $form['key'];
            $old_value = $model->{$prop_key};
            $model->{$prop_key} = $form['value'];
            $model->save();

            if ($old_value == $model->{$prop_key}) {
                return null;
            }

            return [
                'prop_key' => $prop_key,
                'old_value' => $old_value,
                'new_value' => $model->{$prop_key},
                'operation' => 'set',
                'form_key' => $form['key'],
            ];
        }

        if (
            $form['type'] == 'select'
            && strpos($form['key'], '_id') !== false
            && self::form_scalar_value_is_filled($form['value'])
            && $form['value'] != 0
        ) {
            $prop_key = $form['key'];
            $old_value = $model->{$prop_key};
            $model->{$prop_key} = $form['value'];
            $model->save();

            if ($old_value == $model->{$prop_key}) {
                return null;
            }

            return [
                'prop_key' => $prop_key,
                'old_value' => $old_value,
                'new_value' => $model->{$prop_key},
                'operation' => 'set',
                'form_key' => $form['key'],
            ];
        }

        if ($form['type'] == 'checkbox' && self::checkbox_value_means_modify($form['value'] ?? null)) {
            $prop_key = $form['key'];
            $old_value = $model->{$prop_key};
            $model->{$prop_key} = (int) $form['value'];
            $model->save();

            if ($old_value == $model->{$prop_key}) {
                return null;
            }

            return [
                'prop_key' => $prop_key,
                'old_value' => $old_value,
                'new_value' => $model->{$prop_key},
                'operation' => 'set',
                'form_key' => $form['key'],
            ];
        }

        return null;
    }

    /**
     * Revierte cambios guardados en el pivot de artículos.
     *
     * @param \App\Models\MasiveUpdate $revert_masive_update
     * @param \App\Models\MasiveUpdate $parent_masive_update
     * @return void
     */
    public static function revert_article_pivot_changes(MasiveUpdate $revert_masive_update, MasiveUpdate $parent_masive_update, array $pivots = null)
    {
        if ($pivots === null) {
            $parent_masive_update->load('articles');
        } else {
            $parent_masive_update->setRelation('articles', $parent_masive_update->articles()->wherePivotIn('id', $pivots)->get());
        }

        /* Mismo motivo que en process_update(): resuelto una vez, cero queries por articulo. */
        $user_del_comercio = User::find($parent_masive_update->user_id);

        /* Memoria de ESTA reversión para "visible en la tienda, lista X": ver process_update(). */
        $memoria_de_la_corrida = CatalogoPorListaHelper::nueva_memoria_de_corrida();

        /* El registro visible de la reversión, buscado una vez; el avance va cada CADA_CUANTAS_UNIDADES. */
        $proceso = $pivots === null ? BackgroundProcessHelper::por_referencia($revert_masive_update) : null;
        $recorridos = 0;

        /*
         * Mismo criterio que process_update() (28/9/2026): los articulos ya revertidos se juntan y
         * el precio se recalcula por tandas con el motor (ver recalcular_precios_de_la_masiva()).
         */
        $pendientes_de_precio = [];

        $tamanio_de_tanda = RecalculoDePreciosEnLote::tamanio_de_lote();

        foreach ($parent_masive_update->articles as $article) {
            // Se cuenta antes de cualquier continue: un pivot ilegible o un artículo borrado
            // también son registros recorridos para la barra.
            $recorridos++;

            if ($proceso !== null && $recorridos % BackgroundProcessHelper::CADA_CUANTAS_UNIDADES === 0) {
                BackgroundProcessHelper::avanzar($proceso, $recorridos);
            }

            $changes = json_decode($article->pivot->changes_json, true);
            if (!is_array($changes)) {
                continue;
            }

            $model = Article::where('id', $article->id)
                ->where('user_id', $parent_masive_update->user_id)
                ->first();

            if (!$model) {
                continue;
            }

            $revert_changes = [];

            // Listas cuyo pivote ya se restauró en ESTE artículo (ver la rama de abajo).
            $listas_restauradas = [];

            foreach ($changes as $prop_key => $change) {
                /*
                 * array_key_exists y no isset (tanda correctivos 2408, ítem 6): isset da false
                 * cuando 'old' existe con valor NULL, que es justo el caso más común de una
                 * masiva (asignar categoría a artículos que no tenían). Con isset, revertir
                 * salteaba esos campos y los artículos quedaban con la categoría asignada.
                 * Restaurar a NULL es restaurar.
                 */
                if (!is_array($change) || !array_key_exists('old', $change)) {
                    continue;
                }

                /*
                 * Espejo de la rama de apply_form_change() (misión catalogo-por-lista-tienda,
                 * 5/10/2026): "visible en la tienda, lista X" vive en el pivote, no en `articles`.
                 * Sin esta rama, la línea de abajo asignaría `$model->visible_en_tienda_lista_5` y
                 * el save() reventaría con "Unknown column", dejando la reversión en fallo. Se
                 * restaura el `old` exacto (NULL vuelve a NULL, nunca a 0).
                 */
                if (CatalogoPorListaHelper::es_clave_de_masiva($prop_key)) {
                    $revertido = CatalogoPorListaHelper::revertir_en_masiva($model, $prop_key, $change['old'], $user_del_comercio, $memoria_de_la_corrida);

                    if (!is_null($revertido)) {
                        $revert_changes[$prop_key] = $revertido;
                    }
                    continue;
                }

                /*
                 * Espejo de la rama por lista de apply_form_change() (misión precios-masivos-listas):
                 * se restaura el `pivot_anterior` de la fila. Con margen Y precio manual de la MISMA lista
                 * en una masiva, vale el del PRIMER cambio registrado (el estado de antes de la masiva) y
                 * los demás de esa lista se saltean, o quedaría el estado intermedio.
                 */
                if (PrecioPorListaEnMasivaHelper::es_prop_key($prop_key)) {
                    $lista_id = PrecioPorListaEnMasivaHelper::lista_del_prop_key($prop_key);

                    if (!isset($listas_restauradas[$lista_id])) {
                        $listas_restauradas[$lista_id] = true;
                        $revertido = PrecioPorListaEnMasivaHelper::revertir_en_masiva($model, $prop_key, $change, $user_del_comercio, $memoria_de_la_corrida);

                        if (!is_null($revertido)) {
                            $revert_changes[$prop_key] = $revertido;
                        }
                    }
                    continue;
                }

                /*
                 * Espejo de la rama del mínimo / máximo por sucursal de apply_form_change() (misión
                 * agente-mejoras-uso-real, E2): vuelve a escribir en el pivote el `old` exacto (NULL
                 * vuelve a NULL). Sin esta rama, la asignación genérica de abajo reventaría el save().
                 */
                if (StockMinimoMaximoEnMasivaHelper::es_clave_de_masiva($prop_key)) {
                    $revertido = StockMinimoMaximoEnMasivaHelper::revertir_en_masiva($model, $prop_key, $change['old'], $user_del_comercio, $memoria_de_la_corrida);

                    if (!is_null($revertido)) {
                        $revert_changes[$prop_key] = $revertido;
                    }
                    continue;
                }

                /*
                 * Espejo de la rama del código de proveedor de apply_form_change() (misión asistente-diario-20261202,
                 * P2): devuelve el código del artículo y el de su fila de `article_provider` (`pivot_anterior`), esta
                 * última sólo si hoy vale lo que dejó la masiva. Detalle en CodigoDeProveedorEnMasivaHelper::revertir().
                 */
                if (\App\Http\Controllers\Helpers\article\CodigoDeProveedorEnMasivaHelper::es_cambio_de_la_masiva($change)) {
                    $revertido = \App\Http\Controllers\Helpers\article\CodigoDeProveedorEnMasivaHelper::revertir($model, $change);

                    if (!is_null($revertido)) {
                        $revert_changes[$prop_key] = $revertido;
                    }
                    continue;
                }

                $old_before_revert = $model->{$prop_key};

                /*
                    El stock se revierte igual que se aplico: con un movimiento, nunca escribiendo
                    la columna. Si el articulo paso a repartir por depositos entre la masiva y su
                    reversion, aplicar_stock_por_movimiento() lo saltea y lo deja en el log.
                */
                // Stock movido fila por fila (sucursal o variante): cada una vuelve a lo que tenía.
                if (self::es_stock_de_articulo($model, $prop_key) && !empty($change['filas'])) {
                    list($movio, $sin_permiso) = StockPorSucursalEnMasivaHelper::revertir_filas($model, $change['filas'], $user_del_comercio, $revert_masive_update->employee_id, $memoria_de_la_corrida);

                    if ($movio || $sin_permiso) {
                        $revert_changes[$prop_key] = [
                            'old' => $old_before_revert,
                            'new' => $model->stock,
                            'operation' => 'revert',
                        ];

                        // Queda en el historial de la reversión, de donde lo cuenta notify_result().
                        if ($sin_permiso) {
                            $revert_changes[$prop_key]['sin_permiso'] = true;
                        }
                    }
                    continue;
                }

                if (self::es_stock_de_articulo($model, $prop_key)) {
                    $aplicado = self::aplicar_stock_por_movimiento($model, is_null($change['old']) ? 0 : (float) $change['old'], 'revert', 'revert_stock', $user_del_comercio, $revert_masive_update->employee_id);

                    /*
                        Si antes de la masiva el articulo NO llevaba stock (null), revertir es
                        volver a null: el movimiento de arriba lo deja en 0 (y el libro, en neto
                        cero) y la columna se limpia aparte, que es lo que "restaurar" significa.
                    */
                    if (is_null($change['old']) && !is_null(DB::table('articles')->where('id', $model->id)->value('stock'))) {
                        DB::table('articles')->where('id', $model->id)->update(['stock' => null]);
                        $model->stock = null;
                        $model->syncOriginalAttribute('stock');
                        $aplicado = true;
                    }

                    if ($aplicado) {
                        $revert_changes[$prop_key] = [
                            'old' => $old_before_revert,
                            'new' => $model->stock,
                            'operation' => 'revert',
                        ];
                    }
                    continue;
                }

                $model->{$prop_key} = $change['old'];
                // Si ese cambio de precio vació el margen del artículo, vuelve también el margen.
                PrecioPorListaEnMasivaHelper::restaurar_margen_anterior($model, $prop_key, $change);
                $revert_changes[$prop_key] = [
                    'old' => $old_before_revert,
                    'new' => $change['old'],
                    'operation' => 'revert',
                ];
            }

            $model->save();

            /*
             * Contraparte de la materializacion que hace process_update(): si la masiva que se esta
             * revirtiendo cambio el proveedor, revertirla tiene que devolver tambien los descuentos
             * al estado del proveedor original. Sin esto, revertir dejaria el articulo con el
             * proveedor viejo pero con los descuentos del nuevo — el peor de los dos estados, y
             * ademas silencioso.
             *
             * `$revert_changes['provider_id']['old']` es el proveedor que el articulo tenia JUSTO
             * ANTES de revertir (lo escribe el foreach de arriba como `$old_before_revert`), que es
             * el que hay que barrer; el `provider_id` que quedo en el modelo es el original.
             *
             * 🔴 SON DOS CAMINOS, no uno, y el segundo se descubrio en el revisor de merge:
             *
             *   - Si el proveedor original NO era null (masiva A -> B), alcanza con el helper de
             *     asignacion: barre los de B y recrea los de A.
             *   - Si el proveedor original ERA null (masiva null -> B, que es el caso mas comun de
             *     una masiva: asignarle proveedor a los que no tenian), el helper de asignacion sale
             *     por su guarda de "sin proveedor nuevo no se toca nada" — la que protege al usuario
             *     que le saca el proveedor a un articulo a mano — y los descuentos de B quedaban
             *     huerfanos, con el setFinalPrice() de abajo recalculando el costo con ellos puestos.
             *     Para ese caso va el metodo dedicado, que barre porque ACA sabemos que esos
             *     descuentos los puso esta misma masiva (ver su docblock).
             *
             * Usuario explicito, mismo motivo que en process_update(): esto tambien corre en cola.
             */
            if (isset($revert_changes['provider_id'])) {

                $provider_id_de_la_masiva = $revert_changes['provider_id']['old'];

                if (!is_null($model->provider_id) && is_null($provider_id_de_la_masiva)) {

                    /*
                     * Reversión de una masiva que QUITÓ el proveedor (misión asistente-diario-20261206, revisión 1): la ida dejó
                     * provider_id en null y no tocó los descuentos (la guarda «sin proveedor nuevo» de
                     * aplicar_al_asignar_proveedor), así que el artículo nunca los perdió. Volver a materializarlos los duplicaba
                     * y bajaba costo y precio. No hay nada que rehacer.
                     */
                } elseif (!is_null($model->provider_id)) {

                    ArticleProviderDiscountHelper::aplicar_al_asignar_proveedor(
                        $model,
                        $provider_id_de_la_masiva,
                        $user_del_comercio
                    );
                } else {

                    ArticleProviderDiscountHelper::revertir_materializacion_de_masiva(
                        $model,
                        $provider_id_de_la_masiva,
                        $user_del_comercio
                    );
                }
            }

            /*
             * El precio se recalcula con la tanda, no aca (ver process_update()). El attach va
             * antes por el mismo motivo: el articulo ya quedo revertido en la base, y el historial
             * tiene que decirlo aunque el recalculo de la tanda fallara. Si el motor tira, la tanda
             * se recalcula articulo por articulo y la reversion termina en fallo con el motivo (ver
             * recalcular_precios_de_la_masiva()).
             */
            $pendientes_de_precio[] = $model;

            $revert_masive_update->articles()->attach($model->id, [
                'changes_json' => json_encode($revert_changes),
            ]);

            if (count($pendientes_de_precio) >= $tamanio_de_tanda) {
                self::recalcular_precios_de_la_masiva(
                    $pendientes_de_precio,
                    $user_del_comercio,
                    $parent_masive_update->user_id,
                    $revert_masive_update->employee_id
                );

                $pendientes_de_precio = [];
            }
        }

        self::recalcular_precios_de_la_masiva(
            $pendientes_de_precio,
            $user_del_comercio,
            $parent_masive_update->user_id,
            $revert_masive_update->employee_id
        );
    }

    /**
     * Recalcula el precio de los articulos de una masiva (o de su reversion) con el motor en bloque,
     * y los marca para sincronizar con Tienda Nube (mision recalculo-precios-motor-rapido,
     * 28/9/2026).
     *
     * 🔴 POR QUE ASI. Hasta esta mision, cada articulo de la masiva corria su propio
     * `ArticleHelper::setFinalPrice()` apenas se le aplicaban los cambios: leia sus relaciones de a
     * una (descuentos, recargos, proveedor, categoria, IVA, listas...) y escribia por su cuenta dos
     * UPDATE de `articles`, un INSERT de price_changes y tres o cuatro consultas por lista. En una
     * masiva de 3.000 articulos eso son decenas de miles de consultas. Ahora el MISMO calculo corre
     * con RecalculoDePreciosEnLote, que lee la tanda de una vez y escribe en bloque, dejando la base
     * exactamente igual (el invariante del motor).
     *
     * Lo que se conserva, a proposito:
     *   - El precio se calcula DESPUES de apply_form_change() y de la materializacion de descuentos
     *     de cada articulo, que ya guardaron en la base: el motor lee el articulo de ahi.
     *   - `employee_id` de los price_changes = el de la masiva (quien la lanzo o quien la revierte),
     *     igual que el `$auth_user_id` que se le pasaba a setFinalPrice().
     *   - El dueño es el de la masiva, resuelto una vez (antes, un User::find() por articulo adentro
     *     de setFinalPrice()).
     *   - `TiendaNubeSyncArticleService::add_article_to_sync()` por articulo, DESPUES del precio,
     *     como antes: solo deja una marca "pendiente" (no toma una foto del precio), pero asi el
     *     sincronizador de Tienda Nube nunca queda con la marca consumida antes de que el precio
     *     nuevo este escrito.
     *
     * Un articulo que aparezca dos veces en la misma tanda (ids repetidos en la seleccion) se
     * recalcula una sola vez, con el estado final: el resultado en `articles` es el mismo, pero queda
     * un solo price_change en vez de uno por pasada.
     *
     * Si el dueño no existe o es un empleado (dato roto: el motor se niega a calcular con un
     * empleado), se cae al setFinalPrice() por articulo de siempre, exactamente como antes.
     *
     * 🔴 SI EL MOTOR TIRA EN UNA TANDA (seguimiento del 29/9/2026, chequeo de lectura critica): a esa
     * altura los cambios de TODA la tanda ya estan guardados (apply_form_change(), la
     * materializacion y el historial pasaron articulo por articulo). Si la excepcion subiera tal
     * cual, la masiva terminaria en fallo con hasta una tanda entera (1.000 articulos) con el costo
     * nuevo y el precio viejo, y sin forma de revertirla desde la pantalla: can_revert() exige
     * `completed`. En develop ese mismo fallo dejaba asi a UN articulo, el que tiro.
     *
     * Por eso la tanda cae al setFinalPrice() por articulo de siempre (mismo usuario, mismo
     * employee_id, el modelo en memoria como antes), atrapando articulo por articulo: el que se puede
     * calcular queda con su precio y su marca de Tienda Nube; el que ni asi se puede queda como en
     * develop. Al terminar la tanda se relanza la PRIMERA excepcion (la del motor), asi que la masiva
     * sigue terminando en fallo con ese mensaje, como hoy — pero con a lo sumo los articulos que de
     * verdad no se pueden calcular sin precio. La caida al camino por articulo queda en el log con el
     * motivo.
     *
     * @param  \App\Models\Article[]  $modelos      Articulos con sus cambios ya guardados.
     * @param  \App\Models\User|null  $owner        Dueño del comercio (resuelto una vez).
     * @param  int                    $owner_id     Id del dueño (el user_id de la masiva).
     * @param  int|null               $employee_id  employee_id de los price_changes.
     * @return void
     * @throws \Throwable  La primera excepcion de la tanda, despues de recalcular lo que se pudo.
     */
    protected static function recalcular_precios_de_la_masiva(array $modelos, $owner, $owner_id, $employee_id)
    {
        if (count($modelos) === 0) {
            return;
        }

        if (!is_null($owner) && empty($owner->owner_id)) {

            $ids = [];

            foreach ($modelos as $modelo) {
                $ids[] = (int) $modelo->id;
            }

            try {

                RecalculoDePreciosEnLote::recalcular($ids, $owner, $employee_id);

            } catch (\Throwable $e) {

                /*
                 * La tanda del motor es atomica: si tiro, no escribio nada de esta tanda (ni precios,
                 * ni pivots, ni price_changes) y dejo el modo lote apagado. Los modelos en memoria
                 * de la masiva no los toco (el motor lee sus propias copias), asi que el camino por
                 * articulo arranca del mismo estado que tenia develop.
                 */
                Log::warning('MasiveUpdateHelper: el motor de precios fallo en una tanda de la masiva; se recalcula articulo por articulo', [
                    'articulos'   => count($ids),
                    'owner_id'    => (int) $owner_id,
                    'employee_id' => $employee_id,
                    'motivo'      => $e->getMessage(),
                    'archivo'     => $e->getFile(),
                    'linea'       => $e->getLine(),
                ]);

                self::recalcular_de_a_uno($modelos, $owner_id, $employee_id, $e);

                return;
            }

            foreach ($modelos as $modelo) {
                TiendaNubeSyncArticleService::add_article_to_sync($modelo);
            }

            /*
             * Combos calculados (misión combos-calculados, 30/9/2026): el motor ya escribió los
             * precios de la tanda (y los de cada lista), así que los combos calculados que incluyen
             * alguno de estos artículos rehacen su cuenta ahora. El motor no lo hace solo: escribe
             * en bloque y no pasa por el gancho de `setFinalPrice()`. Una consulta por tanda, y
             * nada más si ningún combo calculado incluye estos artículos.
             *
             * Sin el segundo parámetro (el dueño) a propósito: los ids ya son de artículos de este
             * dueño, y pasarlo agregaría una consulta a `users` por tanda que no hace falta (hay
             * tests que cuentan cuántas veces se busca al dueño en una masiva).
             */
            ComboCalculadoHelper::recalcular_por_articulos($ids);

            return;
        }

        self::recalcular_de_a_uno($modelos, $owner_id, $employee_id);
    }

    /**
     * El camino por articulo de siempre, para una tanda de la masiva: setFinalPrice() con el modelo
     * en memoria, el user_id del dueño y el employee_id de la masiva (exactamente la llamada que
     * hacia develop por cada articulo), y la marca de Tienda Nube despues del precio.
     *
     * 🔴 Atrapa POR ARTICULO: un articulo que no se puede calcular no deja sin precio al resto de la
     * tanda, que ya tiene sus cambios guardados. Al terminar relanza la primera excepcion —la que
     * vino de afuera (la del motor) o, si no vino ninguna, la del primer articulo que fallo— para que
     * la masiva termine en fallo, como hoy. Los demas fallos quedan en el log.
     *
     * @param  \App\Models\Article[] $modelos
     * @param  int                   $owner_id
     * @param  int|null              $employee_id
     * @param  \Throwable|null       $primera_excepcion  La que ya ocurrio antes (la del motor), si hubo.
     * @return void
     * @throws \Throwable  La primera excepcion, si hubo alguna.
     */
    protected static function recalcular_de_a_uno(array $modelos, $owner_id, $employee_id, $primera_excepcion = null)
    {
        foreach ($modelos as $modelo) {

            try {

                ArticleHelper::setFinalPrice($modelo, $owner_id, null, $employee_id);

            } catch (\Throwable $e) {

                Log::warning('MasiveUpdateHelper: no se pudo recalcular el precio de un articulo de la masiva', [
                    'article_id'  => (int) $modelo->id,
                    'employee_id' => $employee_id,
                    'motivo'      => $e->getMessage(),
                ]);

                if (is_null($primera_excepcion)) {
                    $primera_excepcion = $e;
                }

                // Sin precio nuevo no hay nada nuevo que mandar a Tienda Nube.
                continue;
            }

            TiendaNubeSyncArticleService::add_article_to_sync($modelo);
        }

        if (!is_null($primera_excepcion)) {
            throw $primera_excepcion;
        }
    }

    /**
     * Revierte cambios de modelos que no son artículo usando JSON almacenado.
     *
     * @param \App\Models\MasiveUpdate $revert_masive_update
     * @param \App\Models\MasiveUpdate $parent_masive_update
     * @return void
     */
    protected static function revert_non_article_items(MasiveUpdate $revert_masive_update, MasiveUpdate $parent_masive_update)
    {
        $items = json_decode($parent_masive_update->non_article_items_json, true);
        if (!is_array($items)) {
            return;
        }

        $formated_model_name = GeneralHelper::getModelName($parent_masive_update->model_name);

        /* Mismo avance que en el camino de artículos. */
        $proceso = BackgroundProcessHelper::por_referencia($revert_masive_update);
        $recorridos = 0;

        foreach ($items as $item) {
            $recorridos++;

            if ($recorridos % BackgroundProcessHelper::CADA_CUANTAS_UNIDADES === 0) {
                BackgroundProcessHelper::avanzar($proceso, $recorridos);
            }

            if (!isset($item['model_id']) || !isset($item['changes'])) {
                continue;
            }
            $model = $formated_model_name::find($item['model_id']);
            if (!$model) {
                continue;
            }
            foreach ($item['changes'] as $prop_key => $change) {
                // Mismo criterio que revert_article_pivot_changes: un old en NULL también
                // se restaura (array_key_exists, no isset).
                if (is_array($change) && array_key_exists('old', $change)) {
                    $model->{$prop_key} = $change['old'];
                }
            }
            $model->save();
        }
    }

    /**
     * Indica si una actualización puede revertirse.
     *
     * @param \App\Models\MasiveUpdate $masive_update
     * @return bool
     */
    public static function can_revert(MasiveUpdate $masive_update)
    {
        if ($masive_update->action != 'update') {
            return false;
        }
        $estado_por_tandas = EjecucionPorTandasHelper::estado($masive_update);
        $fallo_parcial = EjecucionPorTandasHelper::es_de_articulos($masive_update) && $masive_update->status === 'failed'
            && $estado_por_tandas !== null && (int) $masive_update->affected_count > 0;
        if ($masive_update->status != 'completed' && !$fallo_parcial) {
            return false;
        }
        if (!is_null($masive_update->reverted_at)) {
            return false;
        }

        if (EjecucionPorTandasHelper::es_de_articulos($masive_update) && !$masive_update->articles()->exists()) {
            return false;
        }

        $has_completed_revert = $masive_update->child_reverts()
            ->where('action', 'revert')
            ->where(function ($q) {
                $q->whereIn('status', ['pending', 'processing', 'completed'])
                    ->orWhere(function ($parcial) {
                        $parcial->where('status', 'failed')->whereHas('articles');
                    });
            })->exists();

        return !$has_completed_revert;
    }

    /**
     * Marca el registro como fallido.
     *
     * @param \App\Models\MasiveUpdate $masive_update
     * @param string $error_message
     * @return void
     */
    public static function mark_failed(MasiveUpdate $masive_update, $error_message)
    {
        $masive_update->status = 'failed';
        $masive_update->error_message = $error_message;
        $masive_update->save();

        /*
         * Cierra el registro visible con el mismo motivo. Si la masiva reventó antes de que
         * process_update() llegara a abrirlo, por_referencia() devuelve null y el helper no
         * hace nada: no hay fila que cerrar.
         */
        BackgroundProcessHelper::fallar(
            BackgroundProcessHelper::por_referencia($masive_update),
            (string) $error_message
        );
    }

    /**
     * Notifica al owner el resultado de una operación masiva.
     *
     * @param \App\Models\MasiveUpdate $masive_update
     * @param bool $success
     * @param string|null $error_message
     * @return void
     */
    public static function notify_result(MasiveUpdate $masive_update, $success, $error_message = null)
    {
        $owner_user = User::find($masive_update->user_id);
        if (!$owner_user) {
            return;
        }

        $is_revert = $masive_update->action == 'revert';
        $es_de_articulos = $masive_update->model_name == 'article';
        $model_label = $es_de_articulos ? 'artículos' : $masive_update->model_name;

        /*
         * Una masiva que termina sin cambiar nada NO es un "finalizó correctamente" (misión
         * asistente-masiva-precio-manual, 10/10/2026): en demo, "subile 10 % el precio manual" a
         * artículos que calculan con costo + margen terminaba en verde con "Registros afectados: 0"
         * y nada más, y el dueño entendía que se había aplicado. El modal global
         * (global-notification/Modal.vue) no pinta `color_variant`, así que lo que importa es el
         * texto: dice que no cambió nada y cuántos alcanzó. Solo para la actualización; una
         * reversión en 0 sigue como siempre.
         */
        $sin_cambios = $success && !$is_revert && (int) $masive_update->affected_count === 0;
        $alcanzados = self::cantidad_de_alcanzados($masive_update);

        if ($success) {
            if ($sin_cambios) {
                $message = 'La actualización masiva de ' . $model_label . ' terminó sin cambiar '
                    . ($es_de_articulos ? 'ningún artículo' : 'ningún registro');
            } else {
                $message = $is_revert
                    ? 'La reversión de la actualización masiva finalizó correctamente'
                    : 'La actualización masiva de ' . $model_label . ' finalizó correctamente';
            }

            $parrafos = [];

            if ($sin_cambios) {
                $parrafos[] = self::parrafo_de_masiva_sin_cambios($alcanzados, $es_de_articulos);
            } elseif (!is_null($alcanzados) && $alcanzados !== (int) $masive_update->affected_count) {
                $parrafos[] = ($es_de_articulos ? 'Artículos' : 'Registros') . ' alcanzados: ' . $alcanzados;
            }

            // Lo que la masiva intentó y no pudo aplicar, con qué hacer (ticket #204).
            if (!$is_revert) {
                foreach (self::parrafos_de_avisos($masive_update) as $parrafo_de_aviso) {
                    $parrafos[] = $parrafo_de_aviso;
                }
            }

            // En una reversión, lo que quedó sin revertir porque quien la pidió no puede tocar esa sucursal.
            if ($is_revert) {
                $sin_revertir = DB::table('masive_update_article')->where('masive_update_id', $masive_update->id)
                    ->where('changes_json', 'like', '%"sin_permiso":true%')->count();

                if ($sin_revertir > 0) {
                    $parrafos[] = 'En ' . $sin_revertir . ($sin_revertir === 1 ? ' artículo' : ' artículos')
                        . ' no se revirtió todo el stock: tu usuario no puede tocar el de alguna de sus sucursales.';
                }
            }

            $parrafos[] = 'Registros afectados: ' . (int) $masive_update->affected_count;
            $parrafos[] = 'Cambios aplicados: ' . (int) $masive_update->changes_count;

            $info_to_show = [
                [
                    'title' => 'Resultado',
                    'parrafos' => $parrafos,
                ],
            ];

            /*
             * Qué cambió y en cuáles artículos (misión precios-masivos-listas): sólo en la actualización
             * de artículos; "Resultado" queda como está. Si falla armarlo, el aviso sale igual.
             */
            if ($es_de_articulos && !$is_revert) {
                try {
                    $secciones = $sin_cambios
                        ? PrecioPorListaEnMasivaHelper::seccion_de_lo_que_se_pidio($masive_update)
                        : PrecioPorListaEnMasivaHelper::secciones_de_lo_que_cambio($masive_update);

                    $info_to_show = array_merge($info_to_show, $secciones);
                } catch (\Throwable $e) {
                    Log::warning('MasiveUpdateHelper: no se pudo armar el detalle del aviso de la masiva ' . $masive_update->id . ': ' . $e->getMessage());
                }
            }

            $entendido_button = [
                'btn_text' => 'Entendido',
                'btn_variant' => 'primary',
            ];

            if ($masive_update->model_name == 'article') {
                $entendido_button['function_name'] = 'refresh_articles_after_masive_update';
            }

            $functions_to_execute = [
                [
                    'btn_text' => 'Ver historial',
                    'btn_variant' => 'outline-primary',
                    'function_name' => 'open_masive_update_history',
                ],
                $entendido_button,
            ];
        } else {
            $message = $is_revert
                ? 'No se pudo completar la reversión de la actualización masiva'
                : 'No se pudo completar la actualización masiva de ' . $model_label;

            $info_to_show = [];
            if ($error_message) {
                $info_to_show[] = [
                    'title' => 'Detalle del error',
                    'parrafos' => [$error_message],
                ];
            }

            $functions_to_execute = [
                [
                    'btn_text' => 'Entendido',
                    'btn_variant' => 'primary',
                ],
            ];
        }

        if (!$success) {
            $color_variant = 'danger';
        } else {
            $color_variant = $sin_cambios ? 'warning' : 'success';
        }

        $owner_user->notify(new GlobalNotification([
            'message_text' => $message,
            'color_variant' => $color_variant,
            'functions_to_execute' => $functions_to_execute,
            'info_to_show' => $info_to_show,
            'owner_id' => $owner_user->id,
            'is_only_for_auth_user' => $masive_update->employee_id,
        ]));
    }

    /**
     * Cuántos registros alcanzó la masiva: los `resolved_models_id` que quedaron en su criterio al
     * encolarla. null si no los tiene (una reversión, o una masiva encolada antes de que se
     * guardaran).
     *
     * @param \App\Models\MasiveUpdate $masive_update
     * @return int|null
     */
    protected static function cantidad_de_alcanzados(MasiveUpdate $masive_update)
    {
        $criteria = json_decode($masive_update->criteria_json, true);

        if (!is_array($criteria) || !isset($criteria['resolved_models_id']) || !is_array($criteria['resolved_models_id'])) {
            return null;
        }

        return count($criteria['resolved_models_id']);
    }

    /**
     * El primer párrafo del aviso de una masiva que terminó sin cambiar nada: cuántos alcanzó y por
     * qué ninguno cambió.
     *
     * @param int|null $alcanzados
     * @param bool $es_de_articulos
     * @return string
     */
    protected static function parrafo_de_masiva_sin_cambios($alcanzados, $es_de_articulos)
    {
        $singular = $es_de_articulos ? 'artículo' : 'registro';
        $plural = $es_de_articulos ? 'artículos' : 'registros';

        if (is_null($alcanzados)) {
            return 'Ningún ' . $singular . ' cambió: ya tenían esos valores o el cambio no se les aplica.';
        }

        if ($alcanzados === 1) {
            return 'Alcanzó a 1 ' . $singular . ', pero no cambió: ya tenía esos valores o el cambio no se le aplica.';
        }

        return 'Alcanzó a ' . $alcanzados . ' ' . $plural . ', pero ninguno cambió: ya tenían esos valores o el cambio no se les aplica.';
    }

    /**
     * Los párrafos del modal «Resultado» para los avisos que dejó la corrida en `criteria_json['avisos']`:
     * qué pasó y qué puede hacer la persona (misión soporte-t204-m53, ticket #204).
     *
     * @param \App\Models\MasiveUpdate $masive_update
     * @return array Lista de textos (vacía si no hubo avisos).
     */
    public static function parrafos_de_avisos(MasiveUpdate $masive_update)
    {
        $criteria = json_decode($masive_update->criteria_json, true);

        if (!is_array($criteria) || empty($criteria['avisos']) || !is_array($criteria['avisos'])) {
            return [];
        }

        $avisos = $criteria['avisos'];
        $parrafos = [];

        $descartados = isset($avisos['precio_manual_descartado']) ? (int) $avisos['precio_manual_descartado'] : 0;
        $sin_efecto = isset($avisos['precio_manual_sin_efecto_en_listas']) ? (int) $avisos['precio_manual_sin_efecto_en_listas'] : 0;

        if ($descartados > 0) {
            $parrafos[] = 'El Precio manual no se aplicó a ' . $descartados . ($descartados === 1 ? ' artículo' : ' artículos')
                . ': su precio se calcula con el margen de ganancia o con las listas de precio, y ese cálculo reemplaza al precio manual. '
                . 'Para cambiarles el precio usá «Precio final», o ajustá el margen, el costo o la lista de precio desde el Listado.';
        }

        if ($sin_efecto > 0) {
            $parrafos[] = 'En ' . $sin_efecto . ($sin_efecto === 1 ? ' artículo' : ' artículos')
                . ' se guardó el Precio manual, pero tu comercio trabaja con listas de precio y ese precio no modifica ninguna lista: '
                . 'las listas siguen con los mismos valores. Para cambiar lo que cobrás en cada lista, ajustá el costo o el porcentaje de la lista desde el Listado.';
        }

        $mixtos = isset($avisos['stock_sucursales_mixtas']) ? (int) $avisos['stock_sucursales_mixtas'] : 0;
        $repartidos = isset($avisos['stock_repartido']) ? (int) $avisos['stock_repartido'] : 0;

        if ($mixtos > 0) {
            $parrafos[] = 'Stock → 0 no se aplicó a ' . $mixtos . ($mixtos === 1 ? ' artículo: tiene' : ' artículos: tienen')
                . ' stock en una sucursal y negativo en otra, y ' . ($mixtos === 1 ? 'llevarlo' : 'llevarlos') . ' a 0 borraría el stock que hay. '
                . 'Para dejar en 0 sólo la sucursal en negativo, corregila desde el stock por sucursal del Listado o pedíselo al asistente («poné en 0 los negativos»).';
        }

        $sin_permiso = isset($avisos['stock_sin_permiso']) ? (int) $avisos['stock_sin_permiso'] : 0;

        if ($sin_permiso > 0) {
            $parrafos[] = 'En ' . $sin_permiso . ($sin_permiso === 1 ? ' artículo' : ' artículos')
                . ' quedó stock negativo sin cambiar: tu usuario no puede tocar el stock de esas sucursales. Pedile a alguien con permiso que lo corrija.';
        }

        if ($repartidos > 0) {
            $parrafos[] = 'El stock no se cambió en ' . $repartidos . ($repartidos === 1 ? ' artículo: reparte' : ' artículos: reparten')
                . ' el stock entre sucursales o variantes y un número total no dice cuánto va a cada una. Cambialo por sucursal desde el Listado.';
        }

        return $parrafos;
    }
}
