<?php

namespace App\Services\MercadoLibre;

use App\Http\Controllers\Helpers\ArticlePlatformSyncNotificationHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\import\article\motor\PreciosEnLote;
use App\Models\Article;
use App\Models\MeliAttribute;
use App\Models\SyncToMeliArticle;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sincronización de artículos locales hacia publicaciones de Mercado Libre (items).
 *
 * Misión mercado-libre-integracion (27/10/2026), lo que cambió:
 * - El gate de `add_article_to_sync` es SOLO la extensión `usa_mercado_libre` del dueño, el mismo
 *   criterio que el Kernel para correr la cola y que el listado de pedidos. El `USA_MERCADO_LIBRE`
 *   viejo del .env ya no cuenta: encolar con él sin la extensión dejaba filas que nadie procesaba
 *   (y con config:cache el env() suelto daba false de todos modos).
 * - Un artículo publicado que se desmarca de "Disponible en Mercado Libre" se encola igual, para
 *   PAUSAR la publicación; al volver a marcarlo, la sincronización normal la reactiva si la había
 *   pausado el sistema. Una publicación cerrada (`meli_status = closed`) no se reintenta en cada
 *   cambio: "Sincronizar ahora" la publica de nuevo.
 * - Alta: modelo User Products (`family_name` sin `title`) si la cuenta lo usa; título recortado al
 *   largo de la categoría; marca, código de barras y SKU como atributos automáticos; precio con
 *   fallback al precio final y mínimo de $1.000; solo fotos http/https; `POST items/validate`
 *   antes del `POST items` (si ML no lo valida, NO se publica y queda el motivo legible).
 * - Misión ml-envio-aviso-no-frena (22/12/2026): el costo de envío gratis como ADVERTENCIA no frena
 *   el alta (el aviso cuenta cómo quedó el envío y trae los precios probados) y un rechazo informa
 *   qué lo frena, qué no y qué datos se enviaron.
 * - Actualización con la menor cantidad de llamadas: un `GET items/{id}` y, si hay algo que
 *   cambiar, un `PUT`. Fotos, atributos y descripción solo si cambiaron (hash en
 *   `meli_sync_state`). Stock según tipo y condición de la publicación (ver
 *   `cambios_de_stock()`).
 * - Si ML pide esperar (429/5xx agotados), la sincronización vuelve a `pendiente` sin notificar.
 */
class ProductService extends MercadoLibreService
{
    /** Largo de título por defecto si no se pudo consultar la categoría (el de la doc de ML). */
    const LARGO_TITULO_POR_DEFECTO = 60;

    /** Segundos que vale la respuesta cacheada de "¿el dueño tiene la extensión?". */
    const SEGUNDOS_CACHE_DEL_MODULO = 60;

    /**
     * Advertencias de `items/validate` con las que se comprobó que `POST items` publica igual
     * (prueba real del 28/10/2026). Una advertencia que no esté acá sigue frenando: publicar a
     * ciegas tras un 400 desconocido puede sumar 400 en `POST items`, que es lo que el validate evita.
     */
    const ADVERTENCIAS_QUE_NO_FRENAN = [
        'shipping.me2_adoption_mandatory',
        'shipping.lost_me1_by_user',
        // Informativa: ML agrega solo el envío gratis obligatorio y la publicación sale igual.
        // Sólo cuenta como advertencia con type=warning (con type=error `solo_advertencias` frena).
        'item.shipping.mandatory_free_shipping',
        // Prueba real del 22/12/2026: con esta advertencia el validate da 400 y `POST items` con el
        // mismo payload publica (201, me2, envío a cargo del comprador). Con type=error frena.
        'shipping.free_shipping.cost_exceeded',
    ];

    /** Precio más alto que se prueba para saber desde cuánto ML acepta el envío gratis. */
    const PRECIO_TOPE_DE_PRUEBA = 200000;

    /** Redondeo de los precios que se prueban. */
    const PASO_DE_PRUEBA = 500;

    /** Máximo de llamadas extra a `items/validate` para armar la tabla de precios. */
    const MAXIMO_DE_PRUEBAS = 7;

    /**
     * Respuesta cacheada por dueño de `modulo_habilitado()`: `[user_id => [bool, timestamp]]`.
     * Cada venta y cada movimiento de stock pasan por `add_article_to_sync`; sin esto serían una
     * consulta de extensiones por renglón.
     *
     * @var array<int, array{0: bool, 1: int}>
     */
    protected static $modulo_por_dueno = [];

    /**
     * Motivo del error de la sincronización en curso cuando no es el mensaje entero (los errores
     * parciales de la actualización, sin la línea de cierre). Para no notificar dos veces lo mismo.
     *
     * @var string|null
     */
    protected $motivo_del_error = null;

    /**
     * Id de la última moderación leída por `motivo_de_moderacion` (o null). Distingue una moderación
     * nueva de la que ya se corrigió aunque ML use el mismo texto de motivo.
     *
     * @var string|null
     */
    protected $id_de_la_moderacion = null;

    /**
     * True si el módulo de Mercado Libre está prendido para ese dueño: la extensión
     * `usa_mercado_libre`. Es el MISMO criterio que usan el Kernel (para correr la cola y la
     * consulta de pedidos) y el listado de pedidos: el `USA_MERCADO_LIBRE` del .env no cuenta,
     * porque encolar con él sin la extensión dejaba filas que el scheduler nunca procesaba.
     *
     * La respuesta se recuerda 60 segundos por dueño y por proceso: un recálculo masivo de precios
     * o una importación pasan por acá con cada artículo y no pueden hacer una consulta por
     * renglón.
     *
     * @param int $user_id Dueño (owner) del artículo.
     * @return bool
     */
    public static function modulo_habilitado($user_id)
    {
        $user_id = (int) $user_id;
        $ahora = time();

        if (isset(self::$modulo_por_dueno[$user_id]) && ($ahora - self::$modulo_por_dueno[$user_id][1]) < self::SEGUNDOS_CACHE_DEL_MODULO) {
            return self::$modulo_por_dueno[$user_id][0];
        }

        $owner = User::with('extencions')->find($user_id);
        $habilitado = $owner ? UserHelper::hasExtencion('usa_mercado_libre', $owner) : false;

        self::$modulo_por_dueno[$user_id] = [$habilitado, $ahora];

        return $habilitado;
    }

    /**
     * Olvida la respuesta cacheada de `modulo_habilitado()` (tests y cambios de extensión en el
     * mismo proceso).
     *
     * @return void
     */
    public static function olvidar_cache_del_modulo()
    {
        self::$modulo_por_dueno = [];
    }

    /**
     * Si el artículo cumple requisitos mínimos, encola un registro SyncToMeliArticle pendiente.
     *
     * @param Article $article
     * @return void
     */
    public static function add_article_to_sync($article)
    {
        /*
         * Modo lote de precios (PreciosEnLote: el recálculo en segundo plano y la importación,
         * misión recalculo-precios-motor-rapido, 29/9/2026): ArticleHelper::setFinalPrice() pasa
         * por acá con CADA artículo que recalcula, y en un cliente con Mercado Libre prendido casi
         * ninguno es de Mercado Libre, así que cada recálculo escribía un Log::info y un
         * Log::error por artículo del catálogo (decenas de miles de renglones de "error" que no
         * son errores, en el mismo log donde se buscan los de verdad). En modo lote no se
         * loguea; los return y lo que se encola son exactamente los mismos. Fuera del modo lote
         * (la ficha de un artículo, la sincronización a mano), como siempre.
         */
        $en_lote = PreciosEnLote::esta_activo();

        if (!$en_lote) {
            Log::info('add_article_to_sync');
        }

        // Primero lo barato: una columna del artículo que ya está en memoria.
        if (!$article->mercado_libre) {
            // Sin publicación no hay nada que hacer en ML.
            if (empty($article->me_li_id)) {
                if (!$en_lote) {
                    Log::error("Artículo Mercado Libre: ID {$article->id}");
                }

                return;
            }

            // Publicado pero desmarcado: se encola para PAUSAR la publicación, salvo que ya la haya
            // pausado el sistema o esté cerrada (no hay nada más que hacer).
            if (self::ya_pausada_por_el_sistema($article) || (string) $article->meli_status === 'closed') {
                return;
            }

            if (!self::modulo_habilitado($article->user_id) || (method_exists($article, 'trashed') && $article->trashed())) {
                return;
            }

            self::encolar($article);

            return;
        }

        if (!self::modulo_habilitado($article->user_id)) {
            return;
        }

        // Un artículo de la papelera no se publica ni se actualiza.
        if (method_exists($article, 'trashed') && $article->trashed()) {
            return;
        }

        // Una publicación cerrada en ML no se puede reactivar: reintentarla en cada cambio de stock
        // o de precio solo gastaba llamadas y repetía el mismo error. "Sincronizar ahora" la
        // publica de nuevo (ver `MercadoLibreController::sincronizar`).
        if ((string) $article->meli_status === 'closed') {
            return;
        }

        if (!$article->meli_category_id) {
            if (!$en_lote) {
                Log::error("Artículo sin categoria de Mercado Libre: ID {$article->id}");
            }

            return;
        }

        if (is_null($article->stock)) {
            if (!$en_lote) {
                Log::error("Artículo sin stock para Mercado Libre: ID {$article->id}");
            }

            return;
        }

        if (count($article->images) == 0) {
            if (!$en_lote) {
                Log::error("Artículo sin imagenes para Mercado Libre: ID {$article->id}");
            }

            return;
        }

        self::encolar($article);
    }

    /**
     * True si la publicación del artículo está pausada y la pausó el sistema (según lo último que
     * se guardó del ítem y de la sincronización).
     *
     * @param Article $article
     * @return bool
     */
    protected static function ya_pausada_por_el_sistema($article)
    {
        if ((string) $article->meli_status !== 'paused') {
            return false;
        }

        $estado = json_decode((string) $article->meli_sync_state, true);

        return is_array($estado) && !empty($estado['pausado_por_sistema']);
    }

    /**
     * Toma una sincronización pendiente para procesarla con un update ATÓMICO
     * (`pendiente` → `en_progreso` en la misma sentencia). Si actualizó 0 filas, otro proceso ya la
     * tomó (dos `sync_to_meli_articles` solapados, o el comando y un worker): se saltea, así el
     * mismo artículo no se publica dos veces.
     *
     * @param SyncToMeliArticle $sync
     * @return bool true si la tomó este proceso.
     */
    public static function tomar_para_procesar(SyncToMeliArticle $sync)
    {
        $ahora = now();

        $tomadas = SyncToMeliArticle::where('id', $sync->id)
            ->where('status', 'pendiente')
            ->update(['status' => 'en_progreso', 'attempted_at' => $ahora]);

        if ($tomadas === 0) {
            return false;
        }

        $sync->status = 'en_progreso';
        $sync->attempted_at = $ahora;
        $sync->syncOriginalAttributes(['status', 'attempted_at']);

        return true;
    }

    /**
     * Prepara una publicación CERRADA en ML para publicarse de nuevo: le saca el código de la
     * publicación vieja (y lo que cuelga de ella) y la encola como un alta. ML no deja reactivar
     * una cerrada; republicar es la única salida.
     *
     * @param Article $article
     * @return void
     */
    public static function republicar_cerrada($article)
    {
        DB::table('articles')->where('id', $article->id)->update([
            'me_li_id'             => null,
            'meli_user_product_id' => null,
            'meli_permalink'       => null,
            'meli_sync_state'      => null,
            'meli_status'          => null,
        ]);

        foreach (['me_li_id', 'meli_user_product_id', 'meli_permalink', 'meli_sync_state', 'meli_status'] as $columna) {
            $article->setAttribute($columna, null);
        }

        self::encolar($article);
    }

    /**
     * Deja una sincronización pendiente para el artículo, si no hay ya una (sin mirar ninguna otra
     * condición). La usa "Sincronizar ahora": el veredicto lo da la sincronización, con el motivo
     * legible si algo falta.
     *
     * @param Article $article
     * @return void
     */
    public static function encolar($article)
    {
        $already_exists = SyncToMeliArticle::where('article_id', $article->id)
            ->where('user_id', $article->user_id)
            ->where('status', 'pendiente')
            ->exists();

        if (!$already_exists) {
            SyncToMeliArticle::create([
                'article_id' => $article->id,
                'user_id'    => $article->user_id,
                'status'     => 'pendiente',
            ]);
        }
    }

    /**
     * Ejecuta POST (nueva publicación) o PUT (actualización) según corresponda, aplicando reglas ML.
     *
     * @param SyncToMeliArticle $sync
     * @return void
     */
    public function sync_article(SyncToMeliArticle $sync)
    {
        $this->motivo_del_error = null;

        // Una sola notificación al fallar la sync (evita duplicar con make_request).
        $previous_notify_on_api_error = $this->notify_on_api_error;
        $this->notify_on_api_error = false;

        $sync->status = 'en_progreso';
        $sync->attempted_at = now();
        $sync->save();

        $article = null;

        try {
            $article = $sync->article;

            if (!$article) {
                throw new MercadoLibreArticuloInexistenteException('El artículo ya no existe en el sistema.');
            }

            $article->load([
                'meli_category',
                'meli_listing_type',
                'meli_buying_mode',
                'meli_item_condition',
                'images',
                'meli_attributes',
                'brand',
                'descriptions',
            ]);

            if (!$article->mercado_libre) {
                // Desmarcado de "Disponible en Mercado Libre": nunca se publica (aunque llegue por
                // "Sincronizar ahora") y, si ya estaba publicado, se pausa.
                if (empty($article->me_li_id)) {
                    throw new MercadoLibreOperacionException('El artículo no está marcado como «Disponible en Mercado Libre»: no se publica. Marcalo en el formulario del artículo para publicarlo.');
                }

                $avisos = $this->pausar_por_no_disponible($article);
            } elseif ($article->me_li_id) {
                $avisos = $this->actualizar_publicacion($article);
            } else {
                $avisos = $this->crear_publicacion($article);
            }

            $sync->status = 'exitosa';
            $sync->synced_at = now();
            $sync->error_message = count($avisos) > 0 ? 'Aviso: '.implode(' ', $avisos) : null;
            $sync->error_message_crudo = $avisos ? ErrorHandler::diagnostico_registrado('') : null;
            $sync->save();

            // Salió bien: si el mismo error vuelve más adelante, se vuelve a avisar.
            $this->recordar_motivo_notificado($article, null);
        } catch (MercadoLibreLimiteException $e) {
            // No es un error del artículo: ML pidió esperar. Vuelve a la cola y la próxima corrida
            // (pasados 2 minutos) lo reintenta. Sin notificación.
            Log::warning('Sync ML #'.$sync->id.': '.$e->getMessage());

            $sync->status = 'pendiente';
            $sync->attempted_at = now();
            $sync->error_message = 'Mercado Libre pidió esperar; se reintenta solo.';
            $sync->error_message_crudo = ErrorHandler::diagnostico_registrado($e->getMessage());
            $sync->save();
        } catch (MercadoLibreArticuloInexistenteException $e) {
            // Borrado o en la papelera: queda registrado, sin notificación (no hay nada que hacer).
            $sync->status = 'error';
            $sync->error_message = $e->getMessage();
            $sync->error_message_crudo = ErrorHandler::diagnostico_registrado($e->getMessage());
            $sync->save();
        } catch (\Throwable $e) {
            Log::error('Error al sincronizar artículo con MercadoLibre: '.$e->getMessage());

            $error_message = ErrorHandler::mensaje_de_excepcion($e);

            $sync->status = 'error';
            $sync->error_message = $error_message;
            $sync->error_message_crudo = ErrorHandler::diagnostico_registrado($e->getMessage());
            $sync->save();

            /*
             * Revisión de merge (27/10/2026): un error que no se arregla solo (el precio debajo del
             * mínimo, un atributo que falta) se repetía en CADA sincronización, y cada venta o
             * movimiento de stock dispara una: una notificación por venta. Se avisa UNA vez por
             * motivo y por artículo; la sync igual queda con el error. El motivo es el error sin la
             * línea de cierre ("el stock sí se actualizó" / "ya estaba al día"), que cambia de una
             * corrida a otra sin que cambie el problema.
             */
            $motivo = $this->hash_de(!is_null($this->motivo_del_error) ? $this->motivo_del_error : $error_message);

            if (!$article || $this->ultimo_motivo_notificado($article) !== $motivo) {
                $article_label = $article ? $article->name : ('sync #'.$sync->id);
                ArticlePlatformSyncNotificationHelper::notify_mercado_libre_sync_failed(
                    (int) $sync->user_id,
                    $article_label,
                    $error_message
                );

                if ($article) {
                    $this->recordar_motivo_notificado($article, $motivo);
                }
            }
        } finally {
            $this->notify_on_api_error = $previous_notify_on_api_error;
        }
    }

    /**
     * Hash del último motivo de error que se le notificó al dueño por este artículo
     * (`meli_sync_state.ultimo_motivo_notificado`), leído de la base (la sync pudo haberlo
     * reescrito en esta misma corrida).
     *
     * @param Article $article
     * @return string|null
     */
    protected function ultimo_motivo_notificado(Article $article)
    {
        $estado = json_decode((string) DB::table('articles')->where('id', $article->id)->value('meli_sync_state'), true);

        return (is_array($estado) && isset($estado['ultimo_motivo_notificado'])) ? (string) $estado['ultimo_motivo_notificado'] : null;
    }

    /**
     * Guarda (o borra, con null) el último motivo notificado en `meli_sync_state`, mezclándolo con
     * lo que ya tiene la base.
     *
     * @param Article $article
     * @param string|null $motivo Hash del motivo, o null para olvidarlo.
     * @return void
     */
    protected function recordar_motivo_notificado(Article $article, $motivo)
    {
        $estado = json_decode((string) DB::table('articles')->where('id', $article->id)->value('meli_sync_state'), true);
        $estado = is_array($estado) ? $estado : [];

        if (is_null($motivo)) {
            if (!array_key_exists('ultimo_motivo_notificado', $estado)) {
                return;
            }

            unset($estado['ultimo_motivo_notificado']);
        } else {
            $estado['ultimo_motivo_notificado'] = $motivo;
        }

        $this->guardar_columnas($article, [], $estado);
    }

    // ------------------------------------------------------------------------------------------
    // Alta
    // ------------------------------------------------------------------------------------------

    /**
     * Publica el artículo: arma el payload, lo valida con ML y recién ahí lo crea.
     *
     * @param Article $article
     * @return array<int, string> Avisos para el registro de la sincronización.
     */
    protected function crear_publicacion(Article $article)
    {
        $meli_payload = $this->build_create_payload($article);

        // Si ML validó solo con advertencias, se publica igual y quedan como avisos.
        // Si el envío gratis supera el precio, el payload pasa a ir con el envío a cargo del
        // comprador y ESE es el que se publica y el que queda anotado.
        $payload_a_publicar = null;
        $sin_envio_gratis = false;
        $advertencias = $this->validar_con_mercado_libre($meli_payload, $payload_a_publicar, $sin_envio_gratis, $article);
        // El payload con envío gratis (el de siempre) es el que se usa para probar otros precios.
        $payload_validado = $meli_payload;
        if (is_array($payload_a_publicar)) {
            $meli_payload = $payload_a_publicar;
        }

        // Sin reintento ante un 5xx ni ante un timeout: un POST que falló o se cortó del lado de ML
        // puede haber creado el ítem igual, y reintentar a ciegas publicaría dos veces el mismo
        // artículo.
        try {
            $response = $this->meli_authenticated_request('post', 'items', $meli_payload, [], false);
        } catch (ConnectionException $e) {
            Log::warning('Sync ML artículo '.$article->id.': el POST items se cortó: '.$e->getMessage());

            throw new MercadoLibreOperacionException(
                'Se cortó la conexión con Mercado Libre mientras se creaba la publicación. Antes de reintentar, '.
                'fijate en tu cuenta de Mercado Libre si la publicación quedó creada, para no duplicarla.'
            );
        }

        if ($response->status() >= 500) {
            throw new MercadoLibreOperacionException(
                'Mercado Libre no confirmó la creación de la publicación. Antes de reintentar, '.
                'fijate en tu cuenta de Mercado Libre si la publicación quedó creada, para no duplicarla.',
                'Mercado Libre falló al crear la publicación. HTTP '.$response->status()
            );
        }

        if (!$response->successful()) {
            throw $this->rechazo_del_alta($response, $meli_payload, $payload_validado, $article);
        }

        $item = $response->json();

        if (!is_array($item) || empty($item['id'])) {
            throw new MercadoLibreOperacionException(
                'Mercado Libre no confirmó la creación. Buscá la publicación en tu cuenta antes de reintentar para evitar duplicarla.',
                'Mercado Libre no devolvió el código de la publicación creada.'
            );
        }

        $estado = [
            'fotos'     => $this->hash_de($meli_payload['pictures']),
            'atributos' => isset($meli_payload['attributes']) ? $this->hash_de($meli_payload['attributes']) : null,
        ];

        // Medidas mandadas en `shipping.dimensions`: se anotan para no repetirlas en cada sync.
        if (isset($meli_payload['shipping']['dimensions'])) {
            $estado['dimensiones'] = $this->hash_de($meli_payload['shipping']['dimensions']);
        }

        $columnas = [
            'me_li_id'             => (string) $item['id'],
            'meli_permalink'       => isset($item['permalink']) ? (string) $item['permalink'] : null,
            'meli_status'          => isset($item['status']) ? (string) $item['status'] : null,
            'meli_user_product_id' => isset($item['user_product_id']) ? (string) $item['user_product_id'] : null,
        ];

        $this->guardar_columnas($article, $columnas, $estado);

        // Los avisos se arman con el ítem ya creado (y anotado): el envío que quedó lo dice él.
        $avisos = $this->avisos_de_advertencias($advertencias, $item, $payload_validado);

        if ($sin_envio_gratis && !$this->tiene_causa($advertencias, 'shipping.free_shipping.cost_exceeded')) {
            $avisos[] = 'El envío gratis superaba el precio de venta, así que se publicó con el envío a cargo del comprador.';
        }

        $this->notificar_envio_gratis_a_cargo_del_vendedor($article, $advertencias, $item, $avisos);

        // La descripción va aparte: ML pide crear el ítem sin descripción y agregarla después.
        $texto = MercadoLibreArticuloService::texto_de_descripcion($article);
        if (!is_null($texto)) {
            try {
                $this->subir_descripcion((string) $item['id'], $texto, true);
                $estado['descripcion'] = $this->hash_de($texto);
                $this->guardar_columnas($article, [], $estado);
            } catch (MercadoLibreLimiteException $e) {
                $avisos[] = 'La publicación se creó pero la descripción no se pudo subir ahora; se sube en la próxima sincronización.';
            } catch (\Throwable $e) {
                Log::warning('Sync ML artículo '.$article->id.': descripción no subida: '.$e->getMessage());
                $avisos[] = 'La publicación se creó pero la descripción quedó pendiente. '.ErrorHandler::mensaje_de_excepcion($e);
            }
        }

        return $avisos;
    }

    /**
     * Arma el cuerpo para POST /items (nueva publicación).
     *
     * @param Article $article
     * @return array<string, mixed>
     */
    protected function build_create_payload(Article $article)
    {
        $category = $article->meli_category;
        if (!$category || empty($category->meli_category_id)) {
            throw new MercadoLibreOperacionException('El artículo no tiene categoría de Mercado Libre. Elegila en el formulario del artículo.');
        }

        $category_id = (string) $category->meli_category_id;

        $precio = $this->precio_validado($article);

        $fotos = MercadoLibreArticuloService::fotos_publicables($article);
        if (count($fotos) === 0) {
            throw new MercadoLibreOperacionException('El artículo no tiene fotos que Mercado Libre pueda bajar. Cargale al menos una foto.');
        }

        $stock_local = $this->stock_entero($article);
        if ($stock_local <= 0) {
            throw new MercadoLibreOperacionException('El artículo no tiene stock: Mercado Libre no deja publicar sin unidades disponibles. Cuando le cargues stock se publica solo.');
        }

        $site_id = $this->resolve_site_id_from_category_id($category_id);
        $currency_id = $this->resolve_currency_id_from_site_id($site_id);

        $desired_listing_type = $article->meli_listing_type && $article->meli_listing_type->meli_id
            ? $article->meli_listing_type->meli_id
            : 'gold_special';

        $listing_type_id = $this->resolve_available_listing_type_id($desired_listing_type, $category_id);

        $buying_mode = $article->meli_buying_mode && $article->meli_buying_mode->meli_id
            ? $article->meli_buying_mode->meli_id
            : 'buy_it_now';

        $condition = $article->meli_item_condition && $article->meli_item_condition->meli_id
            ? $article->meli_item_condition->meli_id
            : 'new';

        // La publicación gratuita admite stock 1 nada más.
        $available_quantity = $listing_type_id === 'free' ? 1 : $stock_local;

        $nombre = $this->nombre_recortado($article, $category_id);

        $meli_payload = [
            'site_id'            => $site_id,
            'category_id'        => $category_id,
            'currency_id'        => $currency_id,
            'price'              => $precio,
            'available_quantity' => $available_quantity,
            'buying_mode'        => $buying_mode,
            'listing_type_id'    => $listing_type_id,
            'condition'          => $condition,
            'pictures'           => $this->pictures_desde($fotos),
        ];

        // Modelo User Products: ML genera el título desde `family_name` y rechaza `title` (400).
        if ($this->es_vendedor_user_products()) {
            $meli_payload['family_name'] = $nombre;
        } else {
            $meli_payload['title'] = $nombre;
        }

        $atributos = $this->armar_atributos($article);
        if (count($atributos) > 0) {
            $meli_payload['attributes'] = $atributos;
        }

        $dimensiones = $this->dimensiones_de_envio($article);
        if (!is_null($dimensiones)) {
            $meli_payload['shipping'] = ['dimensions' => $dimensiones];
        }

        return $meli_payload;
    }

    /**
     * `POST items/validate` con el payload del alta: ML responde 204 si lo publicaría. Si no, se
     * corta acá con las causas legibles y NO se publica (no hay sandbox en ML, y una cantidad
     * alta de 400 en `POST items` puede hacer que bloqueen la app).
     *
     * 🔴 Prueba real del 28/10/2026: ML también contesta 400 cuando TODAS las causas son
     * advertencias (`type: warning`), y con ese mismo payload `POST items` publica igual (201).
     * El caso visto: una cuenta sin Mercado Envíos activado (`shipping.me2_adoption_mandatory`).
     * Cortar ahí dejaba sin publicar algo que ML acepta, así que con solo advertencias se sigue
     * y vuelven para que la sincronización arme los avisos.
     *
     * Si el rechazo es por `shipping.free_shipping.cost_exceeded` como error, reintenta una vez con
     * el envío a cargo del comprador y, si valida, devuelve ese payload en `$payload_a_publicar`.
     *
     * @param array<string, mixed> $meli_payload Payload del alta.
     * @param array<string, mixed>|null $payload_a_publicar Salida: el payload que hay que publicar (el mismo, o con `shipping` agregado).
     * @param bool $sin_envio_gratis Salida: true si hubo que pasar el envío a cargo del comprador.
     * @param Article|null $article Artículo que se publica (nombre de categoría al informar el rechazo).
     * @return array<int, array<string, mixed>> Advertencias de ML que no frenan; vacío si validó limpio.
     */
    protected function validar_con_mercado_libre(array $meli_payload, &$payload_a_publicar = null, &$sin_envio_gratis = false, Article $article = null)
    {
        $response = $this->meli_authenticated_request('post', 'items/validate', $meli_payload);

        // Por defecto se publica el mismo payload que se validó.
        $payload_a_publicar = $meli_payload;

        $advertencias = $this->advertencias_si_ml_lo_acepta($response);
        if (!is_null($advertencias)) {
            return $advertencias;
        }

        /*
         * Costo de envío gratis mayor que el precio: la cuenta tiene "envío gratis a todo el país"
         * por defecto y, como no mandamos `shipping`, ML lo aplica (caso Servian, 2026). El vendedor
         * puede elegir envío a cargo del comprador desde ML; acá se reintenta UNA vez la validación
         * con eso. Si tampoco valida, se informa el rechazo original (el de la primera).
         */
        if ($this->rechazo_por_costo_de_envio_gratis($response->json())) {
            $reintento = $meli_payload;
            $dimensiones = isset($meli_payload['shipping']['dimensions']) ? $meli_payload['shipping']['dimensions'] : null;
            $reintento['shipping'] = ['mode' => 'me2', 'free_shipping' => false, 'local_pick_up' => false];
            if (!is_null($dimensiones)) {
                $reintento['shipping']['dimensions'] = $dimensiones;
            }

            $segunda = $this->meli_authenticated_request('post', 'items/validate', $reintento);
            $advertencias_de_la_segunda = $this->advertencias_si_ml_lo_acepta($segunda);

            if (!is_null($advertencias_de_la_segunda)) {
                $payload_a_publicar = $reintento;
                $sin_envio_gratis = true;

                return $advertencias_de_la_segunda;
            }
        }

        throw $this->rechazo_del_alta($response, $meli_payload, $meli_payload, $article);
    }

    /**
     * Interpreta la respuesta de `items/validate`: 204 es válido; 400 con solo advertencias conocidas
     * también (se publica y quedan como avisos).
     *
     * @param \Illuminate\Http\Client\Response $response
     * @return array<int, array<string, mixed>>|null Las advertencias si ML lo acepta (vacío si validó limpio); null si lo rechazó.
     */
    protected function advertencias_si_ml_lo_acepta($response)
    {
        if ($response->status() === 204) {
            return [];
        }

        $body = $response->json();

        if ($response->status() === 400 && $this->solo_advertencias($body)) {
            return $body['cause'];
        }

        return null;
    }

    /**
     * True si entre las causas del rechazo está `shipping.free_shipping.cost_exceeded`.
     *
     * @param array<string, mixed>|null $body
     * @return bool
     */
    protected function rechazo_por_costo_de_envio_gratis($body)
    {
        if (!is_array($body) || empty($body['cause']) || !is_array($body['cause'])) {
            return false;
        }

        foreach ($body['cause'] as $causa) {
            if (is_array($causa) && isset($causa['code']) && $causa['code'] === 'shipping.free_shipping.cost_exceeded') {
                return true;
            }
        }

        return false;
    }

    /**
     * Excepción de un alta rechazada por ML (en el validate o en el `POST items`). El mensaje
     * separa lo que la frena, los avisos que no la frenan, los precios probados (si el costo de
     * envío está en juego) y los datos que se enviaron, una línea por cosa. Nunca lleva texto del
     * proveedor: el cuerpo crudo queda en el diagnóstico.
     *
     * @param \Illuminate\Http\Client\Response $response Respuesta del alta o su validación.
     * @param array<string, mixed> $meli_payload Datos enviados.
     * @param array<string, mixed> $payload_validado Payload con envío gratis, para probar precios.
     * @param Article|null $article
     * @return MercadoLibreOperacionException
     */
    protected function rechazo_del_alta($response, array $meli_payload, array $payload_validado, Article $article = null)
    {
        $body = $response->json();
        $causas = is_array($body) && isset($body['cause']) && is_array($body['cause']) ? array_values($body['cause']) : [];

        /*
         * `lost_me1_by_user` sale SIEMPRE, también cuando todo pasa y se publica con me2 (medido el
         * 22/12/2026): si hay cualquier otra causa, nombrarla sólo manda al comercio a buscar un
         * problema de envío que no tiene.
         */
        $sin_me1 = array_filter($causas, function ($causa) {
            return !is_array($causa) || ($causa['code'] ?? null) !== 'shipping.lost_me1_by_user';
        });
        if (count($sin_me1) > 0) {
            $causas = array_values($sin_me1);
        }

        // Frena lo que es error (o no trae tipo) y la advertencia que no está comprobada inofensiva.
        $frenan = [];
        $no_frenan = [];
        foreach ($causas as $causa) {
            if ($this->solo_advertencias(['cause' => [$causa]])) {
                $no_frenan[] = $causa;
            } else {
                $frenan[] = $causa;
            }
        }

        $lineas_que_frenan = ErrorHandler::lineas_de_causas($frenan, $response->status(), [
            'shipping.free_shipping.cost_exceeded' => $this->indicacion_por_costo_de_envio($meli_payload),
        ]);
        if (count($lineas_que_frenan) === 0) {
            // Sin causas utilizables: se orienta por el código general o el estado HTTP.
            $sin_causas = is_array($body) ? array_diff_key($body, ['cause' => null]) : $body;
            $lineas_que_frenan = ['• '.ErrorHandler::detalle_de_respuesta($sin_causas, $response->status())];
        }

        $motivo = "Mercado Libre no aceptó la publicación (no se publicó nada).\nLo que la frena:\n".implode("\n", $lineas_que_frenan);
        // El motivo para no repetir la notificación deja afuera stock, precios y tabla: cambian
        // con cada venta y se avisaría una vez por venta.
        $this->motivo_del_error = $motivo;

        $mensaje = $motivo;

        if (count($no_frenan) > 0) {
            $mensaje .= "\nAvisos que no la frenan:\n".implode("\n", ErrorHandler::lineas_de_causas($no_frenan, $response->status(), [
                'shipping.free_shipping.cost_exceeded' => 'A este precio el envío gratis cuesta más que el producto: la publicación saldría con el envío a cargo del comprador.',
            ]));
        }

        if ($this->tiene_causa($causas, 'shipping.free_shipping.cost_exceeded')) {
            $tabla = $this->tabla_de_precios_con_envio_gratis($payload_validado, $causas);
            if (!is_null($tabla)) {
                $mensaje .= "\n".$tabla;
            }
        }

        $mensaje .= "\nDatos que se enviaron:\n".implode("\n", $this->lineas_de_datos_enviados($meli_payload, $article));

        return new MercadoLibreOperacionException($mensaje, 'Mercado Libre API error: '.$response->body());
    }

    /**
     * Las líneas de "Datos que se enviaron", tomadas del payload (lo que ML recibió). Un dato que el
     * payload no trae se omite.
     *
     * @param array<string, mixed> $meli_payload
     * @param Article|null $article Para el nombre local de la categoría.
     * @return array<int, string>
     */
    protected function lineas_de_datos_enviados(array $meli_payload, Article $article = null)
    {
        $tipos = ['gold_special' => 'Clásica', 'gold_pro' => 'Premium', 'free' => 'Gratuita'];
        $condiciones = ['new' => 'Nuevo', 'used' => 'Usado', 'refurbished' => 'Reacondicionado'];

        $lineas = [];
        if (isset($meli_payload['price'])) {
            $lineas[] = '• Precio: $'.MercadoLibreArticuloService::formatear_precio($meli_payload['price']).'.';
        }
        if (isset($meli_payload['listing_type_id'])) {
            $tipo = (string) $meli_payload['listing_type_id'];
            $lineas[] = '• Tipo de publicación: '.($tipos[$tipo] ?? $tipo).'.';
        }
        if (isset($meli_payload['condition'])) {
            $condicion = (string) $meli_payload['condition'];
            $lineas[] = '• Condición: '.($condiciones[$condicion] ?? $condicion).'.';
        }
        if (isset($meli_payload['category_id'])) {
            $categoria_id = (string) $meli_payload['category_id'];
            $categoria_nombre = $article && $article->meli_category ? trim((string) $article->meli_category->meli_category_name) : '';
            $lineas[] = '• Categoría: '.($categoria_nombre !== '' ? $categoria_nombre.' ('.$categoria_id.')' : $categoria_id).'.';
        }
        if (isset($meli_payload['available_quantity'])) {
            $lineas[] = '• Stock: '.$meli_payload['available_quantity'].'.';
        }
        $lineas[] = '• Paquete: '.$this->descripcion_del_paquete($meli_payload).'.';

        return $lineas;
    }

    /**
     * Peso y medidas tal como viajaron: atributos `SELLER_PACKAGE_*` o `shipping.dimensions`
     * ("alto x ancho x largo,gramos").
     *
     * @param array<string, mixed> $meli_payload
     * @return string Sin punto final.
     */
    protected function descripcion_del_paquete(array $meli_payload)
    {
        $nombres = [
            'SELLER_PACKAGE_WEIGHT' => 'peso',
            'SELLER_PACKAGE_HEIGHT' => 'alto',
            'SELLER_PACKAGE_WIDTH'  => 'ancho',
            'SELLER_PACKAGE_LENGTH' => 'largo',
        ];

        $enviados = [];
        foreach ($meli_payload['attributes'] ?? [] as $atributo) {
            if (isset($nombres[$atributo['id']]) && isset($atributo['value_name'])) {
                $enviados[$atributo['id']] = $nombres[$atributo['id']].' '.$atributo['value_name'];
            }
        }

        $dimensiones = isset($meli_payload['shipping']['dimensions']) ? (string) $meli_payload['shipping']['dimensions'] : '';
        if (preg_match('/^(\d+)x(\d+)x(\d+),(\d+)$/', $dimensiones, $medidas)) {
            $enviados += [
                'SELLER_PACKAGE_WEIGHT' => 'peso '.$medidas[4].' g',
                'SELLER_PACKAGE_HEIGHT' => 'alto '.$medidas[1].' cm',
                'SELLER_PACKAGE_WIDTH'  => 'ancho '.$medidas[2].' cm',
                'SELLER_PACKAGE_LENGTH' => 'largo '.$medidas[3].' cm',
            ];
        }

        if (count($enviados) === 0) {
            return 'el peso y las medidas no están cargados';
        }

        // Siempre en el mismo orden, y se nombra lo que falta.
        $partes = [];
        $faltan = [];
        foreach ($nombres as $id => $nombre) {
            if (isset($enviados[$id])) {
                $partes[] = $enviados[$id];
            } else {
                $faltan[] = $nombre;
            }
        }

        return implode(', ', $partes).(count($faltan) > 0 ? ' (sin cargar: '.implode(', ', $faltan).')' : '');
    }

    /**
     * Tabla de precios probados con envío gratis: el actual (rechazado), el más alto que todavía se
     * rechaza y el más bajo que ya se acepta. Cacheada 24 h. Es información de más: ante cualquier
     * falla devuelve null y la sincronización sigue igual.
     *
     * @param array<string, mixed> $meli_payload Payload que ML rechaza con envío gratis.
     * @param array<int, mixed> $causas Causas de la respuesta original.
     * @return string|null
     */
    protected function tabla_de_precios_con_envio_gratis(array $meli_payload, array $causas)
    {
        try {
            $precio = (float) $meli_payload['price'];
            if ($precio >= self::PRECIO_TOPE_DE_PRUEBA) {
                return null;
            }

            // Lo que cambia el costo del envío: categoría, tipo de publicación, paquete y precio.
            $paquete = $this->descripcion_del_paquete($meli_payload);
            $clave = 'meli_envio_gratis_'.sha1(json_encode([
                $this->user_id, $meli_payload['category_id'], $meli_payload['listing_type_id'], $paquete, $precio,
            ]));

            $limites = Cache::get($clave);
            if (!is_array($limites)) {
                $limites = $this->buscar_limites_del_envio_gratis($meli_payload, $causas);
                if (is_null($limites)) {
                    return null;
                }

                Cache::put($clave, $limites, now()->addHours(24));
            }

            $lineas = [
                'Precios que probamos en Mercado Libre.',
                '• $'.MercadoLibreArticuloService::formatear_precio($precio).' (precio actual): con envío gratis lo rechaza.',
            ];
            if ($limites['rechaza'] > $precio) {
                $lineas[] = '• $'.MercadoLibreArticuloService::formatear_precio($limites['rechaza']).': con envío gratis todavía lo rechaza.';
            }
            if (!is_null($limites['acepta'])) {
                $lineas[] = '• $'.MercadoLibreArticuloService::formatear_precio($limites['acepta']).': con envío gratis ya lo acepta.';
            }

            return implode("\n", $lineas);
        } catch (\Throwable $e) {
            Log::warning('Sync ML: no se pudo armar la tabla de precios: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Sube el precio (duplicando, y cuadruplicando si no alcanza) hasta que ML deja de objetar el
     * costo de envío o se llega al tope, y después biseca. No más de `MAXIMO_DE_PRUEBAS` llamadas.
     *
     * @param array<string, mixed> $meli_payload
     * @param array<int, mixed> $causas Causas de la respuesta original.
     * @return array{rechaza: float|int, acepta: int|null}|null null si una prueba no dio respuesta usable.
     */
    protected function buscar_limites_del_envio_gratis(array $meli_payload, array $causas)
    {
        $codigos_originales = array_column(array_filter($causas, 'is_array'), 'code');
        $rechaza = (float) $meli_payload['price'];
        $acepta = null;

        for ($prueba = 0; $prueba < self::MAXIMO_DE_PRUEBAS; $prueba++) {
            if (is_null($acepta)) {
                if ($rechaza >= self::PRECIO_TOPE_DE_PRUEBA) {
                    break;
                }

                $factor = $prueba < 3 ? 2 : 4;
                $candidato = (int) min(self::PRECIO_TOPE_DE_PRUEBA, ceil($rechaza * $factor / self::PASO_DE_PRUEBA) * self::PASO_DE_PRUEBA);
            } else {
                $candidato = (int) (round(($rechaza + $acepta) / 2 / self::PASO_DE_PRUEBA) * self::PASO_DE_PRUEBA);
                if ($candidato <= $rechaza || $candidato >= $acepta) {
                    break;
                }
            }

            $pasa = $this->probar_precio_con_envio_gratis($meli_payload, $candidato, $codigos_originales);
            if (is_null($pasa)) {
                return null;
            }

            if ($pasa) {
                $acepta = $candidato;
            } else {
                $rechaza = $candidato;
            }
        }

        return ['rechaza' => $rechaza, 'acepta' => $acepta];
    }

    /**
     * Una sola llamada a `items/validate` con otro precio. A propósito NO pasa por
     * `meli_authenticated_request`: ese reintenta los 429 y 5xx, y acá un tropiezo sólo cuesta la
     * tabla; no vale la pena insistirle a ML ni demorar la cola.
     *
     * @param array<string, mixed> $meli_payload
     * @param int $precio Precio a probar.
     * @param array<int, string> $codigos_originales Causas que ya traía el payload sin tocar.
     * @return bool|null true si ya no objeta el costo de envío, false si lo objeta, null si no se sabe.
     */
    protected function probar_precio_con_envio_gratis(array $meli_payload, $precio, array $codigos_originales)
    {
        $meli_payload['price'] = $precio;

        $this->esperar_turno();
        $response = $this->meli_http()
            ->withToken($this->credencial_del_conector('access_token'))
            ->timeout(10)
            ->post($this->base_url.'items/validate', $meli_payload);

        if ($response->status() === 204) {
            return true;
        }

        $body = $response->json();
        if ($response->status() !== 400 || !is_array($body) || empty($body['cause']) || !is_array($body['cause'])) {
            return null;
        }

        if ($this->tiene_causa($body['cause'], 'shipping.free_shipping.cost_exceeded')) {
            return false;
        }

        // Un motivo de rechazo nuevo (que no era del costo de envío) no dice si ese precio sirve.
        foreach ($body['cause'] as $causa) {
            if (!$this->solo_advertencias(['cause' => [$causa]]) && !in_array($causa['code'] ?? null, $codigos_originales, true)) {
                return null;
            }
        }

        return true;
    }

    /**
     * True si entre las causas está ese código.
     *
     * @param array<int, mixed> $causas
     * @param string $codigo
     * @return bool
     */
    protected function tiene_causa(array $causas, $codigo)
    {
        foreach ($causas as $causa) {
            if (is_array($causa) && ($causa['code'] ?? null) === $codigo) {
                return true;
            }
        }

        return false;
    }

    /**
     * Orienta al comercio según los datos del paquete enviados en la validación del alta.
     *
     * @param array<string, mixed> $meli_payload
     * @return string
     */
    protected function indicacion_por_costo_de_envio(array $meli_payload)
    {
        $atributos_enviados = array_column($meli_payload['attributes'] ?? [], 'id');
        $faltan_atributos = array_diff(MercadoLibreArticuloService::ATRIBUTOS_DE_PAQUETE, $atributos_enviados);

        if (empty($meli_payload['shipping']['dimensions']) && count($faltan_atributos) > 0) {
            return 'Mercado Libre calculó un costo de envío gratis mayor que el precio de venta y recibió datos incompletos del paquete. '
                .'Cargá el peso (kg), alto, ancho y largo (cm) del paquete listo para despachar en la sección Envíos (peso y medidas) de la ficha del artículo. '
                .'Guardá los cambios y elegí Sincronizar ahora en el grupo Mercado Libre. Si no ves la sección Envíos, contactá a soporte.';
        }

        return 'Mercado Libre calculó un costo de envío gratis mayor que el precio de venta. '
            .'Revisá el peso y las medidas del paquete, y el precio para Mercado Libre. '
            .'Si corregís algún dato, guardá los cambios y elegí Sincronizar ahora en el grupo Mercado Libre.';
    }

    /**
     * True si el error de ML trae causas y todas son advertencias conocidas que no frenan el alta
     * (`ADVERTENCIAS_QUE_NO_FRENAN`). Una causa sin tipo se toma como error.
     *
     * @param array<string, mixed>|null $body
     * @return bool
     */
    protected function solo_advertencias($body)
    {
        if (!is_array($body) || empty($body['cause']) || !is_array($body['cause'])) {
            return false;
        }

        foreach ($body['cause'] as $causa) {
            if (!is_array($causa) || !isset($causa['type']) || $causa['type'] !== 'warning') {
                return false;
            }

            if (!in_array($causa['code'] ?? null, self::ADVERTENCIAS_QUE_NO_FRENAN, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Avisos en castellano a partir de las advertencias de ML. Las de Mercado Envíos se explican
     * con lo que el comercio tiene que hacer; `shipping.lost_me1_by_user` vino junto con la de ME2
     * en la prueba real y dice lo mismo, así que con ella no se repite (sola, tiene su propio aviso,
     * salvo que el ítem haya quedado con me2). Lo mismo pasa con
     * `item.shipping.mandatory_free_shipping` (envío gratis obligatorio): ese aviso explica por qué
     * ML tocó el envío y el de ME1 sólo confundiría. El del costo de envío va primero.
     *
     * @param array<int, array<string, mixed>> $causas
     * @param array<string, mixed> $item Ítem que devolvió `POST items`.
     * @param array<string, mixed> $payload_validado Payload con envío gratis, para probar precios.
     * @return array<int, string>
     */
    protected function avisos_de_advertencias(array $causas, array $item, array $payload_validado)
    {
        $avisos = [];

        // Si viene la de ME2 o la del envío gratis obligatorio, la de ME1 no aporta y no se repite;
        // sola, se avisa con su texto.
        $viene_la_de_me2 = false;
        foreach ($causas as $causa) {
            if (isset($causa['code']) && in_array($causa['code'], ['shipping.me2_adoption_mandatory', 'item.shipping.mandatory_free_shipping'], true)) {
                $viene_la_de_me2 = true;
            }
        }

        foreach ($causas as $causa) {
            $codigo = isset($causa['code']) ? (string) $causa['code'] : '';

            if ($codigo === 'shipping.lost_me1_by_user') {
                if (!$viene_la_de_me2 && ($item['shipping']['mode'] ?? null) !== 'me2') {
                    $avisos[] = 'Mercado Libre avisó que tu cuenta ya no puede usar Mercado Envíos 1 (el envío a cargo del vendedor), '.
                        'así que la publicación puede haber quedado sin envío. Revisá las formas de envío desde tu cuenta de Mercado Libre.';
                }
                continue;
            }

            if ($codigo === 'shipping.me2_adoption_mandatory') {
                $avisos[] = 'La publicación se creó sin Mercado Envíos porque tu cuenta de Mercado Libre no lo tiene activado. '.
                    'Activalo desde tu cuenta de Mercado Libre para ofrecer envío.';
                continue;
            }

            // Envío gratis obligatorio: ML lo agregó solo y el costo del envío lo paga el vendedor.
            if ($codigo === 'item.shipping.mandatory_free_shipping') {
                $avisos[] = ErrorHandler::translate_meli_message('Mandatory free shipping added');
                continue;
            }
        }

        if ($this->tiene_causa($causas, 'shipping.free_shipping.cost_exceeded')) {
            array_unshift($avisos, $this->aviso_por_costo_de_envio($causas, $item, $payload_validado));
        }

        return $avisos;
    }

    /**
     * Aviso de un alta publicada pese a que el envío gratis cuesta más que el producto: dice cómo
     * quedó el envío según el ítem devuelto y agrega los precios probados.
     *
     * @param array<int, array<string, mixed>> $causas
     * @param array<string, mixed> $item Ítem que devolvió `POST items`.
     * @param array<string, mixed> $payload_validado
     * @return string
     */
    protected function aviso_por_costo_de_envio(array $causas, array $item, array $payload_validado)
    {
        $precio = '$'.MercadoLibreArticuloService::formatear_precio($payload_validado['price']);
        $envio_gratis = $item['shipping']['free_shipping'] ?? null;

        if ($envio_gratis === false) {
            $aviso = 'La publicación se creó con el envío a cargo del comprador: a '.$precio.' el envío gratis cuesta más que el producto.';
        } elseif ($envio_gratis === true) {
            $aviso = 'ATENCIÓN: la publicación quedó con envío gratis, que lo pagás vos, y a '.$precio.' ese envío cuesta más que el producto. Revisala en Mercado Libre.';
        } else {
            $aviso = 'Mercado Libre avisó que a '.$precio.' el envío gratis cuesta más que el producto. Revisá en Mercado Libre cómo quedó el envío de la publicación.';
        }

        $tabla = $this->tabla_de_precios_con_envio_gratis($payload_validado, $causas);

        return is_null($tabla) ? $aviso : $aviso."\n".$tabla;
    }

    /**
     * Si ML dejó la publicación con envío gratis pese a haber avisado que cuesta más que el
     * producto, además del aviso en la sincronización se notifica al dueño: es plata que paga él y
     * el aviso de una sincronización exitosa se puede no mirar nunca. Una falla al notificar no
     * cambia el resultado: la publicación ya existe.
     *
     * @param Article $article
     * @param array<int, array<string, mixed>> $advertencias
     * @param array<string, mixed> $item Ítem que devolvió `POST items`.
     * @param array<int, string> $avisos Avisos ya armados; el del costo de envío es el primero.
     * @return void
     */
    protected function notificar_envio_gratis_a_cargo_del_vendedor(Article $article, array $advertencias, array $item, array $avisos)
    {
        if (($item['shipping']['free_shipping'] ?? null) !== true
            || !$this->tiene_causa($advertencias, 'shipping.free_shipping.cost_exceeded')) {
            return;
        }

        try {
            ErrorHandler::notify((int) $article->user_id, 'Mercado Libre: publicación con envío gratis a tu cargo', [
                ['title' => $article->name, 'parrafos' => [$avisos[0]]],
            ], 'warning');
        } catch (\Throwable $e) {
            Log::warning('Sync ML artículo '.$article->id.': no se pudo notificar el envío gratis: '.$e->getMessage());
        }
    }

    // ------------------------------------------------------------------------------------------
    // Actualización
    // ------------------------------------------------------------------------------------------

    /**
     * Actualiza una publicación existente con la menor cantidad de llamadas: `GET items/{id}` y un
     * `PUT` solo con lo que cambió (más la descripción si cambió).
     *
     * @param Article $article
     * @return array<int, string> Avisos para el registro de la sincronización.
     */
    protected function actualizar_publicacion(Article $article)
    {
        $me_li_id = (string) $article->me_li_id;
        $avisos = [];

        $meli_item = $this->make_request('get', "items/{$me_li_id}");
        if (!is_array($meli_item)) {
            throw new MercadoLibreOperacionException("La publicación {$me_li_id} no existe en Mercado Libre (puede haber sido eliminada).");
        }

        $status = isset($meli_item['status']) ? (string) $meli_item['status'] : null;
        $estado = $this->estado_de_sync($article);

        $columnas = [
            'meli_status'          => $status,
            'meli_permalink'       => isset($meli_item['permalink']) ? (string) $meli_item['permalink'] : $article->meli_permalink,
            'meli_user_product_id' => !empty($meli_item['user_product_id']) ? (string) $meli_item['user_product_id'] : $article->meli_user_product_id,
        ];

        if ($status === 'closed') {
            $this->guardar_columnas($article, $columnas, $estado);

            throw new MercadoLibreOperacionException('La publicación está finalizada en Mercado Libre (cerrada) y no se puede reactivar. Para volver a venderlo hay que publicarlo de nuevo.');
        }

        /*
         * En revisión. Prueba real del 28/10/2026: ML la frenó por "el título y/o las fotos no
         * coinciden con el producto" con `sub_status = waiting_for_patch`, o sea esperando que el
         * vendedor la corrija. Hasta entonces se cortaba acá sin mandar nada, y corregir el nombre o
         * las fotos en el sistema no llegaba nunca a ML. Con `waiting_for_patch` se sigue y se manda
         * lo que cambió; en cualquier otra revisión ML no acepta cambios y se corta con el motivo.
         * Esa otra revisión es ML revisando la corrección: se borra la marca de corrección mandada,
         * así un nuevo freno (aunque sea por el mismo motivo) vuelve a pedir corregir.
         */
        $esperando_correccion = false;
        $motivo_de_revision = null;

        if ($status === 'under_review') {
            $motivo_de_revision = $this->motivo_de_moderacion($me_li_id);
            $esperando_correccion = isset($meli_item['sub_status']) && is_array($meli_item['sub_status'])
                && in_array('waiting_for_patch', $meli_item['sub_status'], true);

            if (!$esperando_correccion) {
                unset($estado['correccion_enviada']);
                $this->guardar_columnas($article, $columnas, $estado);

                throw new MercadoLibreOperacionException(
                    'Mercado Libre está revisando la publicación'.
                    (!is_null($motivo_de_revision) ? ': '.$motivo_de_revision : '. Entrá a Mercado Libre para ver qué hay que corregir.')
                );
            }
        }

        $es_catalogo = $this->meli_item_is_catalog_listing($meli_item);
        $es_user_product = $this->meli_item_is_user_product_listing($meli_item) || !empty($meli_item['family_name']);

        $meli_payload = [];

        // Errores que NO frenan el resto (sobre todo el stock: no mandarlo es vender lo que no
        // hay). Se informan al final, con la sync en error, después de haber mandado lo demás.
        $errores_parciales = [];
        $diagnosticos_parciales = [];

        // Precio. Solo si cambió (si ML ya no lo devuelve en /items, se manda igual). Si no valida
        // (mínimo de $1.000, sin precio), no se manda, pero el stock y el estado viajan igual.
        try {
            $precio = $this->precio_validado($article);
            if (!isset($meli_item['price']) || abs((float) $meli_item['price'] - $precio) >= 0.01) {
                $meli_payload['price'] = $precio;
            }
        } catch (MercadoLibreLimiteException $e) {
            throw $e;
        } catch (\Exception $e) {
            $errores_parciales[] = ErrorHandler::mensaje_de_excepcion($e);
            $diagnosticos_parciales[] = $e->getMessage();
        }

        // El nombre con el que sigue publicada, si el del artículo es otro y ML no deja cambiarlo
        // (User Products). En revisión cambia lo que se le pide al dueño: corregir el nombre no sirve.
        $nombre_bloqueado = null;

        // Título / family_name: solo sin ventas, fuera de catálogo, y si cambió.
        if (!$es_catalogo && (int) ($meli_item['sold_quantity'] ?? 0) === 0) {
            $categoria_meli = $article->meli_category ? (string) $article->meli_category->meli_category_id : (string) ($meli_item['category_id'] ?? '');
            $nombre = $this->nombre_recortado($article, $categoria_meli);
            $campo = $es_user_product ? 'family_name' : 'title';
            $actual = isset($meli_item[$campo]) ? (string) $meli_item[$campo] : '';

            // Un nombre que ML ya rechazó (User Products) no se vuelve a mandar en cada sync: costaría
            // un PUT fallido y un reintento cada vez. Si el nombre cambia otra vez, se prueba de nuevo.
            $nombre_ya_rechazado = isset($estado['nombre_rechazado']) && $estado['nombre_rechazado'] === $this->hash_de($nombre);

            if (mb_strtolower(trim($nombre)) !== mb_strtolower(trim($actual))) {
                if ($nombre_ya_rechazado) {
                    $nombre_bloqueado = $actual;
                } else {
                    $meli_payload[$campo] = $nombre;
                }
            }
        }

        // Lo guardado antes de los cambios de stock (que pueden anotar `pausado_por_sistema`).
        $estado_antes_del_stock = $estado;

        // Stock y pausa por stock.
        list($cambios_de_stock, $estado, $aviso_de_stock) = $this->cambios_de_stock($article, $meli_item, $estado, $es_catalogo, $es_user_product);
        $meli_payload = array_merge($meli_payload, $cambios_de_stock);
        if (!is_null($aviso_de_stock)) {
            $avisos[] = $aviso_de_stock;
        }

        $estado_nuevo = $estado;

        // Fotos y atributos: solo si cambiaron respecto de lo último que se mandó. En catálogo
        // los pone ML.
        if (!$es_catalogo) {
            $fotos = MercadoLibreArticuloService::fotos_publicables($article);
            if (count($fotos) > 0) {
                $pictures = $this->pictures_desde($fotos);
                $hash_fotos = $this->hash_de($pictures);
                if (!isset($estado['fotos']) || $estado['fotos'] !== $hash_fotos) {
                    $meli_payload['pictures'] = $pictures;
                    $estado_nuevo['fotos'] = $hash_fotos;
                }
            }

            $atributos = $this->armar_atributos($article);
            if (count($atributos) > 0) {
                $hash_atributos = $this->hash_de($atributos);
                if (!isset($estado['atributos']) || $estado['atributos'] !== $hash_atributos) {
                    $meli_payload['attributes'] = $atributos;
                    $estado_nuevo['atributos'] = $hash_atributos;
                }
            }

            // Medidas del paquete en `shipping.dimensions` (categorías sin los atributos): si
            // cambian cuentan como cambio, igual que las fotos y los atributos.
            $dimensiones = $this->dimensiones_de_envio($article);
            if (!is_null($dimensiones)) {
                $hash_dimensiones = $this->hash_de($dimensiones);
                if (!isset($estado['dimensiones']) || $estado['dimensiones'] !== $hash_dimensiones) {
                    $meli_payload['shipping'] = ['dimensions' => $dimensiones];
                    $estado_nuevo['dimensiones'] = $hash_dimensiones;
                }
            }
        }

        // Descripción (va en otra llamada, más abajo): si cambió, en revisión también es corrección.
        $texto = MercadoLibreArticuloService::texto_de_descripcion($article);
        $descripcion_cambiada = !is_null($texto) && !$es_catalogo
            && (!isset($estado['descripcion']) || $estado['descripcion'] !== $this->hash_de($texto));

        // Lo que corrige una publicación frenada por ML. El precio y el stock no la corrigen.
        $campos_de_correccion = ['title' => true, 'family_name' => true, 'pictures' => true, 'attributes' => true];

        /*
         * Corrección ya mandada para ESTE motivo. ML deja la publicación en `waiting_for_patch` hasta
         * que la vuelve a revisar (prueba real del 28/10/2026: horas después de mandarle los
         * atributos corregidos seguía igual), así que sin esta marca cada venta o movimiento de stock
         * volvía a pedirle al dueño una corrección que ya hizo. Una moderación nueva (otro id de ML, o
         * otro motivo si ML no mandó id) pide corregir de nuevo.
         */
        $hash_del_motivo = $this->hash_de((string) $this->id_de_la_moderacion.'|'.(string) $motivo_de_revision);
        $correccion_ya_enviada = $esperando_correccion
            && isset($estado['correccion_enviada']) && $estado['correccion_enviada'] === $hash_del_motivo;

        if ($esperando_correccion) {
            // Una publicación en revisión no se activa ni se pausa: lo decide ML al revisarla. La marca
            // de pausa del sistema queda como estaba: `cambios_de_stock` la apaga si hay stock, y
            // perderla dejaría pausada para siempre una publicación que el sistema pausó por falta de
            // stock y que ML vuelve a pausar al aprobarla.
            unset($meli_payload['status']);
            foreach (['estado', 'estado_nuevo'] as $variable) {
                if (array_key_exists('pausado_por_sistema', $estado_antes_del_stock)) {
                    ${$variable}['pausado_por_sistema'] = $estado_antes_del_stock['pausado_por_sistema'];
                } else {
                    unset(${$variable}['pausado_por_sistema']);
                }
            }

            // Sin nada nuevo que mandar: si la corrección ya se mandó, se espera a ML; si no, queda
            // el motivo (con lo que no se pudo mandar, por ejemplo un precio debajo del mínimo).
            if (count($meli_payload) === 0 && !$descripcion_cambiada) {
                $this->guardar_columnas($article, $columnas, $estado);

                if ($correccion_ya_enviada && count($errores_parciales) === 0) {
                    $avisos[] = $this->aviso_de_correccion_en_revision($motivo_de_revision);

                    return $avisos;
                }

                // Para no notificar dos veces lo mismo: con la corrección ya mandada el problema son
                // los errores parciales (la misma clave que el cierre de abajo cuando viaja stock).
                $encabezado = $correccion_ya_enviada
                    ? $this->aviso_de_correccion_en_revision($motivo_de_revision)
                    : $this->mensaje_de_correccion_pendiente($motivo_de_revision, $nombre_bloqueado);

                $this->motivo_del_error = $correccion_ya_enviada ? implode("\n", $errores_parciales) : $encabezado;

                throw new MercadoLibreOperacionException(
                    $encabezado.
                    (count($errores_parciales) > 0 ? "\n".implode("\n", $errores_parciales) : '')
                );
            }
        }

        // Si en lo que hay que mandar va stock o estado (para el mensaje final).
        $habia_stock_para_mandar = isset($meli_payload['available_quantity']) || isset($meli_payload['status']);

        // Si en revisión llegó a ML alguna corrección (en el PUT o la descripción).
        $correccion_enviada = false;

        if (count($meli_payload) > 0) {
            $resultado = $this->put_meli_item_with_fallback($me_li_id, $meli_payload);
            $avisos = array_merge($avisos, $resultado['avisos']);

            if (is_array($resultado['item']) && isset($resultado['item']['status'])) {
                $columnas['meli_status'] = (string) $resultado['item']['status'];
            }

            // ML no dejó cambiar el nombre: se anota cuál, para no volver a mandarlo. Solo con la
            // marca del rechazo del nombre: en el reintento "solo stock", `quitados` trae todo.
            if (!empty($resultado['nombre_rechazado']) && isset($meli_payload['family_name'])) {
                $estado_nuevo['nombre_rechazado'] = $this->hash_de($meli_payload['family_name']);
                $nombre_bloqueado = isset($meli_item['family_name']) ? (string) $meli_item['family_name'] : '';
            }

            // Corrección que de verdad quedó en ML: un campo de corrección que viajó y no se quitó.
            if (is_null($resultado['error_parcial'])) {
                $corregidos = array_diff(array_keys(array_intersect_key($meli_payload, $campos_de_correccion)), $resultado['quitados']);
                $correccion_enviada = count($corregidos) > 0;
            }

            // ML rechazó el PUT combinado y solo pasó el stock/estado: lo demás (fotos, atributos,
            // título, precio) NO quedó en ML, así que tampoco se da por mandado.
            if (!is_null($resultado['error_parcial'])) {
                $errores_parciales[] = ErrorHandler::mensaje_de_excepcion($resultado['error_parcial']);
                $diagnosticos_parciales[] = $resultado['error_parcial']->getMessage();
                foreach (['fotos', 'atributos', 'dimensiones'] as $clave) {
                    if (isset($estado[$clave])) {
                        $estado_nuevo[$clave] = $estado[$clave];
                    } else {
                        unset($estado_nuevo[$clave]);
                    }
                }
            }

            // ML rechazó `available_quantity` en /items: la publicación es User Product, se usa
            // el recurso de stock del UP.
            if (in_array('available_quantity', $resultado['quitados'], true) && !empty($meli_item['user_product_id'])) {
                try {
                    $this->sync_user_product_stock($article, $meli_item);
                } catch (MercadoLibreLimiteException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    Log::warning('Sync ML artículo '.$article->id.': stock por user product falló: '.$e->getMessage());
                    $avisos[] = 'No se pudo actualizar el stock de esta publicación. '.ErrorHandler::mensaje_de_excepcion($e);
                }
            }
        }

        // Descripción: solo si cambió.
        if ($descripcion_cambiada) {
            try {
                $this->subir_descripcion($me_li_id, $texto, !isset($estado['descripcion']));
                $estado_nuevo['descripcion'] = $this->hash_de($texto);
                $correccion_enviada = true;
            } catch (MercadoLibreLimiteException $e) {
                $avisos[] = 'La descripción no se pudo actualizar ahora; se reintenta en la próxima sincronización.';
            } catch (\Throwable $e) {
                Log::warning('Sync ML artículo '.$article->id.': descripción no actualizada: '.$e->getMessage());
                $avisos[] = 'No se pudo actualizar la descripción. '.ErrorHandler::mensaje_de_excepcion($e);
            }
        }

        // La marca de corrección mandada vale mientras dure ESTA revisión.
        if ($esperando_correccion && $correccion_enviada) {
            $estado_nuevo['correccion_enviada'] = $hash_del_motivo;
        } elseif (!$esperando_correccion) {
            unset($estado_nuevo['correccion_enviada']);
        }

        $this->guardar_columnas($article, $columnas, $estado_nuevo);

        if ($esperando_correccion) {
            // No llegó ninguna corrección, ni ahora ni antes (solo precio o stock, o ML rechazó lo
            // corregido): la publicación sigue frenada y la sync queda en error con el motivo, aunque
            // el stock viaje.
            if (!$correccion_enviada && !$correccion_ya_enviada) {
                $this->motivo_del_error = $this->mensaje_de_correccion_pendiente($motivo_de_revision, $nombre_bloqueado);

                throw new MercadoLibreOperacionException(
                    $this->motivo_del_error.
                    (count($errores_parciales) > 0 ? "\n".implode("\n", $errores_parciales) : '').
                    ($habia_stock_para_mandar ? "\nEl stock sí se actualizó en Mercado Libre." : ''),
                    $diagnosticos_parciales ? implode("\n", $diagnosticos_parciales) : null
                );
            }

            // La corrección se mandó (ahora o en una sync anterior) y ML la vuelve a revisar: se
            // avisa, con el motivo que tenía.
            if ($columnas['meli_status'] === 'under_review') {
                $avisos[] = $this->aviso_de_correccion_en_revision($motivo_de_revision);
            }
        }

        if (count($errores_parciales) > 0) {
            $this->motivo_del_error = implode("\n", $errores_parciales);

            $cierre = $habia_stock_para_mandar
                ? 'El stock y el estado de la publicación sí se actualizaron en Mercado Libre.'
                : 'El stock en Mercado Libre ya estaba al día.';

            throw new MercadoLibreOperacionException(
                implode("\n", $errores_parciales)."\n".$cierre,
                implode("\n", $diagnosticos_parciales)
            );
        }

        return $avisos;
    }

    /**
     * El artículo se desmarcó de "Disponible en Mercado Libre" pero tiene publicación: se PAUSA
     * (`status=paused`) y se anota `pausado_por_sistema`, para que al volver a marcarlo la
     * sincronización normal la reactive. Si ya estaba pausada (por el vendedor o por falta de
     * stock) o cerrada, no se toca: una pausa que no hizo el sistema no se reactiva sola después.
     *
     * @param Article $article
     * @return array<int, string> Avisos para el registro de la sincronización.
     */
    protected function pausar_por_no_disponible(Article $article)
    {
        $me_li_id = (string) $article->me_li_id;

        $meli_item = $this->make_request('get', "items/{$me_li_id}");
        if (!is_array($meli_item)) {
            throw new MercadoLibreOperacionException("La publicación {$me_li_id} no existe en Mercado Libre (puede haber sido eliminada).");
        }

        $status = isset($meli_item['status']) ? (string) $meli_item['status'] : null;
        $estado = $this->estado_de_sync($article);

        $columnas = [
            'meli_status'    => $status,
            'meli_permalink' => isset($meli_item['permalink']) ? (string) $meli_item['permalink'] : $article->meli_permalink,
        ];

        if ($status === 'closed') {
            $this->guardar_columnas($article, $columnas, $estado);

            return ['El artículo no está marcado como «Disponible en Mercado Libre» y la publicación ya estaba finalizada.'];
        }

        if ($status === 'paused') {
            $this->guardar_columnas($article, $columnas, $estado);

            return ['El artículo no está marcado como «Disponible en Mercado Libre» y la publicación ya estaba pausada.'];
        }

        $resultado = $this->put_meli_item_with_fallback($me_li_id, ['status' => 'paused']);

        $columnas['meli_status'] = (is_array($resultado['item']) && isset($resultado['item']['status']))
            ? (string) $resultado['item']['status']
            : 'paused';
        $estado['pausado_por_sistema'] = true;

        $this->guardar_columnas($article, $columnas, $estado);

        return ['El artículo no está marcado como «Disponible en Mercado Libre»: la publicación se pausó en Mercado Libre. Se reactiva sola cuando lo vuelvas a marcar.'];
    }

    /**
     * Cambios de stock / estado para el PUT, según tipo y condición de la publicación:
     *
     * - Catálogo: no se toca (lo sincroniza la publicación de marketplace asociada).
     * - User Product con multiorigen: no se toca (va por depósito en ML) y se avisa.
     * - Nueva y no gratuita: `available_quantity = max(stock, 0)`. Con 0 ML la pausa sola como
     *   `out_of_stock` y la reactiva sola al volver el stock.
     * - Gratuita o usada: con stock <= 0 se pausa (`status=paused`) y se anota
     *   `pausado_por_sistema` en `meli_sync_state`; al volver el stock se reactiva SOLO si la había
     *   pausado el sistema (una pausa del vendedor desde ML se respeta).
     *
     * @param Article $article
     * @param array<string, mixed> $meli_item
     * @param array<string, mixed> $estado `meli_sync_state` actual.
     * @param bool $es_catalogo
     * @param bool $es_user_product
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: string|null}
     */
    protected function cambios_de_stock(Article $article, array $meli_item, array $estado, $es_catalogo, $es_user_product)
    {
        $cambios = [];

        // En catálogo y en multiorigen el stock no se toca desde acá; lo único que sí se hace es
        // reactivar una publicación que pausó el sistema (por ejemplo, porque el artículo se
        // desmarcó de "Disponible en Mercado Libre" y ahora se volvió a marcar).
        if ($es_catalogo || ($es_user_product && $this->es_multiorigen())) {
            if (isset($meli_item['status']) && $meli_item['status'] === 'paused' && !empty($estado['pausado_por_sistema'])) {
                $cambios['status'] = 'active';
                $estado['pausado_por_sistema'] = false;
            }

            $aviso = $es_catalogo
                ? null
                : 'La cuenta usa multiorigen: el stock se maneja por depósito en Mercado Libre y no se actualiza desde el sistema.';

            return [$cambios, $estado, $aviso];
        }

        $stock = max($this->stock_entero($article), 0);
        $listing_type_id = isset($meli_item['listing_type_id']) ? (string) $meli_item['listing_type_id'] : null;
        $condition = isset($meli_item['condition']) ? (string) $meli_item['condition'] : 'new';
        $status = isset($meli_item['status']) ? (string) $meli_item['status'] : null;
        $cantidad_en_ml = isset($meli_item['available_quantity']) ? (int) $meli_item['available_quantity'] : null;
        $pausado_por_sistema = !empty($estado['pausado_por_sistema']);

        $pausa_por_falta_de_stock = $listing_type_id === 'free' || $condition === 'used';

        if ($pausa_por_falta_de_stock) {
            if ($stock <= 0) {
                if ($status !== 'paused') {
                    $cambios['status'] = 'paused';
                    $estado['pausado_por_sistema'] = true;
                }

                return [$cambios, $estado, null];
            }

            $cantidad = $listing_type_id === 'free' ? 1 : $stock;
            if ($cantidad_en_ml !== $cantidad) {
                $cambios['available_quantity'] = $cantidad;
            }
        } else {
            if ($cantidad_en_ml !== $stock) {
                $cambios['available_quantity'] = $stock;
            }
        }

        if ($stock > 0 && $status === 'paused' && $pausado_por_sistema) {
            $cambios['status'] = 'active';
        }

        if ($stock > 0) {
            $estado['pausado_por_sistema'] = false;
        }

        return [$cambios, $estado, null];
    }

    /**
     * Motivo de la última moderación de la publicación, o null si no se pudo consultar.
     *
     * @param string $me_li_id
     * @return string|null
     */
    protected function motivo_de_moderacion($me_li_id)
    {
        $this->id_de_la_moderacion = null;

        try {
            $moderacion = $this->make_request('get', "moderations/last_moderation/{$me_li_id}-ITM");
        } catch (\Throwable $e) {
            return null;
        }

        if (!is_array($moderacion)) {
            return null;
        }

        /*
         * Forma real (medida el 28/10/2026): una LISTA de moderaciones, cada una con `wordings`
         * [{type: REASON, value}, {type: REMEDY, value}]. Hasta ese día solo se leía un objeto con
         * `reason`/`remedy`, nunca coincidía, y el comercio veía "Entrá a Mercado Libre para ver qué
         * hay que corregir" aunque ML sí explicaba el motivo.
         */
        if (isset($moderacion[0]) && is_array($moderacion[0])) {
            $textos = [];
            $ids = [];
            foreach ($moderacion as $una) {
                if (is_array($una) && isset($una['id']) && (is_string($una['id']) || is_int($una['id']))) {
                    $ids[] = (string) $una['id'];
                }
                if (!is_array($una) || empty($una['wordings']) || !is_array($una['wordings'])) {
                    continue;
                }
                foreach ($una['wordings'] as $wording) {
                    if (is_array($wording) && in_array($wording['type'] ?? null, ['REASON', 'REMEDY'], true) && is_string($wording['value'] ?? null)) {
                        $texto = $this->texto_de_moderacion($wording['value']);
                        if ($texto !== '') {
                            $textos[] = $texto;
                        }
                    }
                }
            }

            $this->id_de_la_moderacion = count($ids) > 0 ? implode(',', $ids) : null;

            return count($textos) > 0 ? implode(' — ', array_unique($textos)) : null;
        }

        $partes = [];
        foreach (['reason', 'remedy', 'description'] as $clave) {
            if (!empty($moderacion[$clave]) && is_string($moderacion[$clave])) {
                $partes[] = $this->texto_de_moderacion($moderacion[$clave]);
            }
        }

        if (count($partes) === 0 && isset($moderacion['reasons']) && is_array($moderacion['reasons'])) {
            foreach ($moderacion['reasons'] as $razon) {
                if (is_array($razon) && is_string($razon['description'] ?? null)) {
                    $partes[] = $this->texto_de_moderacion($razon['description']);
                } elseif (is_string($razon)) {
                    $partes[] = $this->texto_de_moderacion($razon);
                }
            }
        }

        $partes = array_filter($partes);
        return $partes ? implode(' — ', array_unique($partes)) : null;
    }

    /**
     * Mensaje de una publicación que ML frenó (`waiting_for_patch`) cuando todavía no le llegó la
     * corrección.
     *
     * @param string|null $motivo Motivo de la moderación, si ML lo explicó.
     * @param string|null $nombre_bloqueado Nombre con el que sigue publicada si el del artículo es otro
     *        y ML no deja cambiarlo (User Products); null si el nombre no es el problema.
     * @return string
     */
    protected function mensaje_de_correccion_pendiente($motivo, $nombre_bloqueado = null)
    {
        $mensaje = 'Mercado Libre pausó la publicación hasta que la corrijas'.
            (!is_null($motivo) ? ': '.$motivo : '.');

        // User Products: el nombre no se puede cambiar, así que corregirlo en el sistema no llega a
        // ML. Revisión de merge (28/10/2026): pedirle "corregí y guardá" lo dejaba en un bucle.
        if (!is_null($nombre_bloqueado)) {
            return $mensaje.' Mercado Libre no deja cambiar el nombre de esta publicación'.
                ($nombre_bloqueado !== '' ? ' (sigue publicada como «'.$nombre_bloqueado.'»)' : '').
                ': si lo que no coincide es el nombre, cambiá las fotos del artículo para que coincidan con ese nombre, '.
                'o finalizá la publicación en Mercado Libre y publicala de nuevo desde el sistema.';
        }

        return $mensaje.' Corregí el artículo y guardalo: el sistema le manda la corrección a Mercado Libre.';
    }

    /**
     * Aviso de una publicación en revisión a la que ya se le mandó la corrección: queda esperando
     * que ML la apruebe, y el dueño no tiene nada más que hacer por ese motivo.
     *
     * @param string|null $motivo Motivo de la moderación (texto de ML) o null si no se pudo leer.
     * @return string
     */
    protected function aviso_de_correccion_en_revision($motivo)
    {
        return 'Se le mandó la corrección a Mercado Libre y la publicación sigue en revisión hasta que Mercado Libre la apruebe'.
            (!is_null($motivo) ? ' (motivo: '.$motivo.')' : '').'.';
    }

    /**
     * Texto de una moderación listo para mostrar. ML arma el REMEDY con bloques HTML y la API lo
     * devuelve sin ellos, pegando las oraciones ("…nuestras políticasAjusta el título…"): se separan
     * donde una minúscula queda pegada a una palabra que empieza en mayúscula.
     *
     * @param string $texto
     * @return string
     */
    protected function texto_de_moderacion($texto)
    {
        $texto = trim(strip_tags($texto));
        if (preg_match('/^[[{]|SQLSTATE|Stack trace|Bearer\s+|access_token\s*[:=]|refresh_token\s*[:=]|cURL error|\bHTTP(?:\/\d(?:\.\d)?)?\s+[45]\d{2}\b/i', $texto)) {
            return '';
        }
        $texto = mb_strcut($texto, 0, 800, 'UTF-8');
        // Solo una palabra entera en minúsculas pegada a otra que empieza en mayúscula: así no se
        // parten nombres como "WhatsApp", "iPhone" o "MercadoLibre" (revisión del 28/10/2026).
        $texto = preg_replace('/(?<!\p{L})(\p{Ll}{3,})(\p{Lu}\p{Ll}+\s)/u', '$1. $2', $texto);

        return trim(preg_replace('/\s+/u', ' ', $texto));
    }

    /**
     * Indica si el ítem tiene un tag de ML en su array tags.
     *
     * @param array<string, mixed> $meli_item
     * @param string $tag
     * @return bool
     */
    protected function meli_item_has_tag(array $meli_item, $tag)
    {
        $tags = $meli_item['tags'] ?? [];
        if (!is_array($tags)) {
            return false;
        }

        return in_array($tag, $tags, true);
    }

    /**
     * Publicación bajo el modelo User Products.
     *
     * @param array<string, mixed> $meli_item
     * @return bool
     */
    protected function meli_item_is_user_product_listing(array $meli_item)
    {
        if ($this->meli_item_has_tag($meli_item, 'user_product_listing')) {
            return true;
        }

        $user_product_id = $meli_item['user_product_id'] ?? null;

        return $user_product_id !== null && $user_product_id !== '';
    }

    /**
     * Publicación de catálogo: título, fotos y ficha los pone ML; precio y stock se sincronizan
     * desde la publicación de marketplace asociada.
     *
     * @param array<string, mixed> $meli_item
     * @return bool
     */
    protected function meli_item_is_catalog_listing(array $meli_item)
    {
        return !empty($meli_item['catalog_listing']);
    }

    /**
     * FALLBACK: actualiza el stock de una publicación User Product por
     * `PUT user-products/{id}/stock/type/{tipo}` (con `x-version`). Se usa solo si ML rechazó
     * `available_quantity` en `PUT items`.
     *
     * @param Article $article
     * @param array<string, mixed> $meli_item
     * @return void
     */
    protected function sync_user_product_stock(Article $article, array $meli_item)
    {
        $user_product_id = $meli_item['user_product_id'] ?? null;
        if ($user_product_id === null || $user_product_id === '') {
            Log::warning("Sync ML artículo {$article->id}: ítem User Product sin user_product_id; no se actualiza stock.");

            return;
        }

        $listing_type_id = $meli_item['listing_type_id'] ?? null;
        $stock_local = $this->stock_entero($article);
        if ($listing_type_id === 'free') {
            $target_quantity = min(max($stock_local, 0), 1);
        } else {
            $target_quantity = max($stock_local, 0);
        }

        $stock_response = $this->meli_authenticated_request('get', "user-products/{$user_product_id}/stock");
        if ($stock_response->status() === 404) {
            throw new MercadoLibreOperacionException('No se encontró el stock de esta publicación. Revisá si sigue activa en tu cuenta de Mercado Libre.');
        }
        if (!$stock_response->successful()) {
            throw ErrorHandler::excepcion_de_respuesta($stock_response);
        }

        $x_version = $stock_response->header('x-version');
        if ($x_version === null || $x_version === '') {
            throw new MercadoLibreOperacionException(
                'No se pudo confirmar el estado del stock en Mercado Libre. Volvé a sincronizar en unos minutos.',
                "Mercado Libre no devolvió x-version para user_product {$user_product_id}."
            );
        }

        $stock_body = $stock_response->json();
        $location_type = $this->resolve_user_product_stock_location_type($stock_body);

        $put_response = $this->meli_authenticated_request(
            'put',
            "user-products/{$user_product_id}/stock/type/{$location_type}",
            ['quantity' => $target_quantity],
            ['x-version' => $x_version]
        );

        if (!$put_response->successful()) {
            throw ErrorHandler::excepcion_de_respuesta($put_response);
        }

        Log::info("Sync ML artículo {$article->id}: stock user_product {$user_product_id} → {$target_quantity} ({$location_type}).");
    }

    /**
     * Elige la ubicación de stock a actualizar según lo que devuelve GET user-products/{id}/stock.
     *
     * @param array<string, mixed>|null $stock_body
     * @return string selling_address|meli_facility
     */
    protected function resolve_user_product_stock_location_type($stock_body)
    {
        $locations = [];
        if (is_array($stock_body) && isset($stock_body['locations']) && is_array($stock_body['locations'])) {
            $locations = $stock_body['locations'];
        }

        $types = [];
        foreach ($locations as $location) {
            if (is_array($location) && !empty($location['type'])) {
                $types[] = $location['type'];
            }
        }

        if (in_array('selling_address', $types, true)) {
            return 'selling_address';
        }

        if (in_array('meli_facility', $types, true)) {
            return 'meli_facility';
        }

        return 'selling_address';
    }

    /**
     * PUT /items con reintento omitiendo los campos que ML rechace como no modificables.
     *
     * Si lo único que había para mandar era el precio y ML no lo deja cambiar (automatización de
     * precios activa), no es un error: se avisa y la sincronización sigue.
     *
     * Último recurso (revisión de la misión, 27/10/2026): si ML rechaza el PUT por otro motivo
     * (una foto, un atributo) y en el payload iba stock o estado, se reintenta con SOLO
     * `available_quantity` / `status`. Un error en una foto no puede dejar la publicación vendiendo
     * unidades que ya no hay. Si eso pasa, el motivo del rechazo vuelve en `error_parcial` para que
     * la sincronización quede en error y lo muestre.
     *
     * @param string $me_li_id
     * @param array<string, mixed> $meli_payload
     * @return array{item: array<string, mixed>|null, quitados: array<int, string>, avisos: array<int, string>, error_parcial: \Throwable|null}
     */
    protected function put_meli_item_with_fallback($me_li_id, array $meli_payload)
    {
        // `nombre_rechazado`: ML rechazó el nombre (family_name) y se reintentó sin él. Va aparte de
        // `quitados` porque en el último recurso "solo stock" ahí entra todo lo que no es stock.
        $resultado = ['item' => null, 'quitados' => [], 'avisos' => [], 'error_parcial' => null, 'nombre_rechazado' => false];

        if (count($meli_payload) === 0) {
            return $resultado;
        }

        $original = $meli_payload;

        try {
            $resultado['item'] = $this->make_request('put', "items/{$me_li_id}", $meli_payload);

            return $resultado;
        } catch (MercadoLibreLimiteException $e) {
            throw $e;
        } catch (\Exception $e) {
            $error = $e;
        }

        $reduced_payload = $this->remove_blocked_item_fields_from_payload($meli_payload, $error);

        if ($reduced_payload !== null) {
            $resultado['quitados'] = array_values(array_diff(array_keys($meli_payload), array_keys($reduced_payload)));

            if (in_array('price', $resultado['quitados'], true)) {
                $resultado['avisos'][] = 'Mercado Libre no deja cambiar el precio de esta publicación (tiene automatización de precios activa).';
            }

            if (in_array('family_name', $resultado['quitados'], true)) {
                $resultado['nombre_rechazado'] = true;
                $resultado['avisos'][] = 'Mercado Libre no aceptó el nombre nuevo de esta publicación: en el modelo nuevo de publicaciones '.
                    'el nombre no se puede cambiar después de publicar. Lo demás sí se actualizó.';
            }

            if (count($reduced_payload) === 0) {
                return $resultado;
            }

            Log::info("Reintento PUT /items/{$me_li_id} sin campos rechazados por Mercado Libre.");

            try {
                $resultado['item'] = $this->make_request('put', "items/{$me_li_id}", $reduced_payload);

                return $resultado;
            } catch (MercadoLibreLimiteException $e) {
                throw $e;
            } catch (\Exception $e) {
                $error = $e;
                $meli_payload = $reduced_payload;
            }
        }

        // Último recurso: solo stock y estado.
        $solo_stock = array_intersect_key($meli_payload, ['available_quantity' => true, 'status' => true]);

        if (count($solo_stock) === 0 || count($solo_stock) === count($meli_payload)) {
            throw $error;
        }

        Log::info("Reintento PUT /items/{$me_li_id} solo con stock y estado (Mercado Libre rechazó el resto).");

        $resultado['item'] = $this->make_request('put', "items/{$me_li_id}", $solo_stock);
        $resultado['quitados'] = array_values(array_diff(array_keys($original), array_keys($solo_stock)));
        $resultado['error_parcial'] = $error;

        return $resultado;
    }

    /**
     * Quita del payload campos que ML indicó como no modificables en el error de validación.
     *
     * @param array<string, mixed> $meli_payload
     * @param \Exception $e
     * @return array<string, mixed>|null null si no hay nada que quitar o el payload no cambia
     */
    protected function remove_blocked_item_fields_from_payload(array $meli_payload, \Exception $e)
    {
        $error_message = $e->getMessage();
        $reduced_payload = $meli_payload;
        $changed = false;

        if (strpos($error_message, 'item.price.not_modifiable') !== false || strpos($error_message, 'price_automation') !== false) {
            if (array_key_exists('price', $reduced_payload)) {
                unset($reduced_payload['price']);
                $changed = true;
            }
        }

        // Prueba real del 28/10/2026: en User Products ML no deja cambiar el nombre ("The field
        // family name is invalid", BODY_INVALID_FIELDS) y rechaza el PUT entero, con el precio
        // adentro. Se saca el nombre y se reintenta con el resto.
        if (stripos($error_message, 'The field family name is invalid') !== false) {
            if (array_key_exists('family_name', $reduced_payload)) {
                unset($reduced_payload['family_name']);
                $changed = true;
            }
        }

        if (
            strpos($error_message, 'field_not_updatable') !== false
            || strpos($error_message, 'available_quantity') !== false
        ) {
            if (array_key_exists('available_quantity', $reduced_payload)) {
                unset($reduced_payload['available_quantity']);
                $changed = true;
            }
            if (array_key_exists('status', $reduced_payload)) {
                unset($reduced_payload['status']);
                $changed = true;
            }
        }

        if (!$changed) {
            return null;
        }

        return $reduced_payload;
    }

    // ------------------------------------------------------------------------------------------
    // Piezas comunes
    // ------------------------------------------------------------------------------------------

    /**
     * Precio para ML ya validado: con fallback al precio final y no menos de $1.000.
     *
     * @param Article $article
     * @return float
     */
    protected function precio_validado(Article $article)
    {
        $precio = MercadoLibreArticuloService::precio_para_meli($article);

        if (is_null($precio)) {
            throw new MercadoLibreOperacionException('El artículo no tiene precio para Mercado Libre. Cargale un precio (o marcá una lista de precios para Mercado Libre).');
        }

        if ($precio < MercadoLibreArticuloService::PRECIO_MINIMO) {
            throw new MercadoLibreOperacionException(
                'El precio para Mercado Libre ($'.MercadoLibreArticuloService::formatear_precio($precio).') está debajo del mínimo de $'.
                MercadoLibreArticuloService::formatear_precio(MercadoLibreArticuloService::PRECIO_MINIMO).' que exige Mercado Libre.'
            );
        }

        return round($precio, 2);
    }

    /**
     * Precio a usar en ML (compatibilidad con llamadores viejos): ver `precio_validado()`.
     *
     * @param Article $article
     * @return float
     */
    public function get_price($article)
    {
        return $this->precio_validado($article);
    }

    /**
     * Stock del artículo en unidades enteras (ML no admite fracciones; 2,5 son 2).
     *
     * @param Article $article
     * @return int
     */
    protected function stock_entero(Article $article)
    {
        return (int) floor((float) $article->stock);
    }

    /**
     * Nombre del artículo recortado al largo máximo de título de la categoría.
     *
     * @param Article $article
     * @param string $meli_category_id
     * @return string
     */
    protected function nombre_recortado(Article $article, $meli_category_id)
    {
        $maximo = self::LARGO_TITULO_POR_DEFECTO;

        if ($meli_category_id !== '') {
            try {
                $categoria = (new CatalogoPublicoService($this->user_id))->categoria($meli_category_id);
                if (is_array($categoria) && isset($categoria['settings']['max_title_length']) && (int) $categoria['settings']['max_title_length'] > 0) {
                    $maximo = (int) $categoria['settings']['max_title_length'];
                }
            } catch (\Throwable $e) {
                // Sin la categoría se usa el largo por defecto.
            }
        }

        $nombre = trim(preg_replace('/\s+/u', ' ', (string) $article->name));

        if (mb_strlen($nombre) > $maximo) {
            $nombre = rtrim(mb_substr($nombre, 0, $maximo));
        }

        return $nombre;
    }

    /**
     * `pictures` del payload a partir de las URLs.
     *
     * @param array<int, string> $fotos
     * @return array<int, array<string, string>>
     */
    protected function pictures_desde(array $fotos)
    {
        $pictures = [];
        foreach ($fotos as $url) {
            $pictures[] = ['source' => $url];
        }

        return $pictures;
    }

    /**
     * Construye el array pictures para la API de items (compatibilidad).
     *
     * @param Article $article
     * @return array<int, array<string, string>>
     */
    protected function build_pictures_payload(Article $article)
    {
        return $this->pictures_desde(MercadoLibreArticuloService::fotos_publicables($article));
    }

    /**
     * Atributos del ítem: los que cargó el usuario y, para los que no cargó, los automáticos
     * (marca, código de barras, SKU y medidas del paquete) si la categoría los tiene.
     *
     * @param Article $article
     * @return array<int, array<string, string>>
     */
    protected function armar_atributos(Article $article)
    {
        $por_id = [];

        foreach ($article->meli_attributes as $meli_attribute) {
            $meli_id = (string) $meli_attribute->meli_id;
            if ($meli_id === '') {
                continue;
            }

            $attribute = ['id' => $meli_id];

            $value_id = trim((string) $meli_attribute->pivot->value_id);
            $value_name = trim((string) $meli_attribute->pivot->value_name);

            if ($value_id !== '') {
                $attribute['value_id'] = $value_id;
            }

            if ($value_name !== '') {
                $attribute['value_name'] = $value_name;
            }

            if (count($attribute) > 1) {
                $por_id[$meli_id] = $attribute;
            }
        }

        $category = $article->meli_category;

        if ($category) {
            $automaticos = MeliAttribute::where('meli_category_id', $category->id)
                ->whereIn('meli_id', array_merge(['BRAND', 'GTIN', 'SELLER_SKU'], MercadoLibreArticuloService::ATRIBUTOS_DE_PAQUETE))
                ->with('meli_attributes_tags')
                ->get(['id', 'meli_id']);

            foreach ($automaticos as $automatico) {
                $meli_id = $automatico->meli_id;

                // Mercado Libre ignora este dato en categorías de solo lectura. Si la categoría
                // lo exige, también de forma condicional, se conserva la validación del código.
                if ($meli_id === 'GTIN') {
                    $tags = CategoryService::tags_activos($automatico);
                    if (in_array('read_only', $tags, true)
                        && !CategoryService::es_requerido($tags)
                        && !in_array('conditional_required', $tags, true)) {
                        unset($por_id[$meli_id]);

                        continue;
                    }
                }

                if (isset($por_id[$meli_id])) {
                    continue;
                }

                $valor = MercadoLibreArticuloService::valor_automatico($article, $meli_id);

                if (!is_null($valor)) {
                    $por_id[$meli_id] = ['id' => (string) $meli_id, 'value_name' => $valor];
                }
            }
        }

        return array_values($por_id);
    }

    /**
     * `shipping.dimensions` ("alto x ancho x largo,gramos", ej. `10x20x30,350`): las medidas del
     * paquete para las categorías que NO tienen los atributos `SELLER_PACKAGE_*` (en las que sí, van
     * como atributos). Sin ellas ML calcula el envío gratis obligatorio con las medidas por defecto
     * de la categoría y puede rechazar un repuesto chico ("el costo de envío supera el precio").
     * No se manda `free_shipping` ni `mode`: eso lo decide ML.
     *
     * @param Article $article
     * @return string|null null si falta alguna medida o la categoría ya las recibe como atributos.
     */
    protected function dimensiones_de_envio(Article $article)
    {
        $medidas = MercadoLibreArticuloService::medidas_del_paquete($article);
        if (is_null($medidas)) {
            return null;
        }

        $category = $article->meli_category;
        if ($category) {
            $tiene_atributos = MeliAttribute::where('meli_category_id', $category->id)
                ->whereIn('meli_id', MercadoLibreArticuloService::ATRIBUTOS_DE_PAQUETE)
                ->exists();

            if ($tiene_atributos) {
                return null;
            }
        }

        return $medidas['SELLER_PACKAGE_HEIGHT'].'x'.$medidas['SELLER_PACKAGE_WIDTH'].'x'.$medidas['SELLER_PACKAGE_LENGTH'].','.$medidas['SELLER_PACKAGE_WEIGHT'];
    }

    /**
     * Agrega atributos de categoría ML al payload del ítem (compatibilidad).
     *
     * @param array<string, mixed> $meli_payload
     * @param Article $article
     * @return array<string, mixed>
     */
    public function add_attributes($meli_payload, $article)
    {
        $meli_payload['attributes'] = $this->armar_atributos($article);

        return $meli_payload;
    }

    /**
     * Sube la descripción en texto plano. `$es_nueva`: primero `POST` y, si ML dice que ya hay una,
     * `PUT`. Si no: `PUT` y, si no había ninguna (404), `POST`.
     *
     * @param string $me_li_id
     * @param string $texto
     * @param bool $es_nueva
     * @return void
     */
    protected function subir_descripcion($me_li_id, $texto, $es_nueva)
    {
        $payload = ['plain_text' => $texto];
        $endpoint = "items/{$me_li_id}/description";

        $primero = $es_nueva ? 'post' : 'put';
        $segundo = $es_nueva ? 'put' : 'post';

        $response = $this->meli_authenticated_request($primero, $endpoint, $payload);

        if ($response->successful()) {
            return;
        }

        $response = $this->meli_authenticated_request($segundo, $endpoint, $payload);

        if (!$response->successful()) {
            throw ErrorHandler::excepcion_de_respuesta($response);
        }
    }

    /**
     * Crea o actualiza la descripción en texto plano del ítem en ML (compatibilidad con
     * llamadores viejos).
     *
     * @param Article $article
     * @return void
     */
    public function set_description($article)
    {
        $texto = MercadoLibreArticuloService::texto_de_descripcion($article);

        if (is_null($texto) || !$article->me_li_id) {
            return;
        }

        try {
            $estado = $this->estado_de_sync($article);
            $this->subir_descripcion((string) $article->me_li_id, $texto, !isset($estado['descripcion']));
            $estado['descripcion'] = $this->hash_de($texto);
            $this->guardar_columnas($article, [], $estado);
        } catch (\Exception $e) {
            Log::error("Error al setear descripción para artículo ID {$article->id}: ".$e->getMessage());
            $this->notify_meli_exception(
                $e,
                'Error al actualizar descripción en Mercado Libre: '.$article->name
            );
        }
    }

    /**
     * `meli_sync_state` del artículo decodificado.
     *
     * @param Article $article
     * @return array<string, mixed>
     */
    protected function estado_de_sync(Article $article)
    {
        $crudo = $article->meli_sync_state;

        if (is_array($crudo)) {
            return $crudo;
        }

        $estado = json_decode((string) $crudo, true);

        return is_array($estado) ? $estado : [];
    }

    /**
     * Persiste columnas de ML del artículo y su `meli_sync_state` con el query builder (sin
     * eventos del modelo ni `updated_at`): es un dato de la integración, no una edición del
     * artículo, y no tiene por qué disparar el observer (embeddings, etc.) ni cambiar la fecha de
     * modificación que mira la SPA.
     *
     * @param Article $article
     * @param array<string, mixed> $columnas
     * @param array<string, mixed>|null $estado
     * @return void
     */
    protected function guardar_columnas(Article $article, array $columnas, $estado)
    {
        if (is_array($estado)) {
            $columnas['meli_sync_state'] = json_encode($estado);
        }

        if (count($columnas) === 0) {
            return;
        }

        DB::table('articles')->where('id', $article->id)->update($columnas);

        foreach ($columnas as $columna => $valor) {
            $article->setAttribute($columna, $valor);
        }
        $article->syncOriginalAttributes(array_keys($columnas));
    }

    /**
     * Hash estable de un valor (para saber si algo cambió desde la última sincronización).
     *
     * @param mixed $valor
     * @return string
     */
    protected function hash_de($valor)
    {
        return sha1(is_string($valor) ? $valor : json_encode($valor));
    }

    /**
     * Obtiene site_id (MLA, MLB, …) a partir del prefijo del category_id de ML.
     *
     * @param string $category_id
     * @return string
     */
    protected function resolve_site_id_from_category_id($category_id)
    {
        if (strlen($category_id) >= 3) {
            return strtoupper(substr($category_id, 0, 3));
        }

        return 'MLA';
    }

    /**
     * Mapea site_id a currency_id por convención ML (extensible si se agregan sites).
     *
     * @param string $site_id
     * @return string
     */
    protected function resolve_currency_id_from_site_id($site_id)
    {
        $map = [
            'MLA' => 'ARS',
            'MLB' => 'BRL',
            'MLM' => 'MXN',
            'MLC' => 'CLP',
            'MCO' => 'COP',
            'MLU' => 'UYU',
            'MPE' => 'PEN',
            'MLV' => 'VES',
            'MEC' => 'USD',
        ];

        return $map[$site_id] ?? 'ARS';
    }

    /**
     * Verifica listing types disponibles para el vendedor y categoría; si el deseado no está, elige uno válido.
     *
     * @param string $desired_listing_type_id
     * @param string $category_id
     * @return string
     */
    protected function resolve_available_listing_type_id($desired_listing_type_id, $category_id)
    {
        $meli_seller_id = $this->meli_seller_id();
        if ($meli_seller_id === '') {
            return $desired_listing_type_id;
        }

        try {
            $response = $this->make_request(
                'get',
                "users/{$meli_seller_id}/available_listing_types",
                ['category_id' => $category_id]
            );
        } catch (MercadoLibreLimiteException $e) {
            throw $e;
        } catch (\Exception $e) {
            // Si no se pudo consultar, se intenta con el deseado: el validate dirá si no sirve.
            return $desired_listing_type_id;
        }

        $available_ids = [];
        if (isset($response['available']) && is_array($response['available'])) {
            foreach ($response['available'] as $row) {
                if (!empty($row['id'])) {
                    $available_ids[] = $row['id'];
                }
            }
        }

        if (count($available_ids) === 0) {
            return $desired_listing_type_id;
        }

        if (in_array($desired_listing_type_id, $available_ids, true)) {
            return $desired_listing_type_id;
        }

        if (in_array('gold_special', $available_ids, true)) {
            return 'gold_special';
        }

        if (in_array('gold_pro', $available_ids, true)) {
            return 'gold_pro';
        }

        return $available_ids[0];
    }
}
