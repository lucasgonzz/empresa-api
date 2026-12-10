<?php

namespace App\Http\Controllers\Helpers\article;

use App\Http\Controllers\Helpers\BackgroundProcessHelper;
use App\Http\Controllers\Helpers\Excel\Article\ArticleExportStreamer;
use App\Jobs\ProcessResetStockFilteredJob;
use App\Models\Article;
use App\Models\User;
use App\Services\Filter\FilterHistoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Misión stock-compras-y-reset-filtrados: «Resetear Stock a 0» sobre TODOS los artículos del filtro del
 * listado, no sólo los que la pantalla descargó (50 por página).
 *
 * La pantalla manda los FILTROS; acá se reaplican (la misma consulta que usa el buscador y la exportación:
 * dueño + activos + ColumnFiltersHelper), se cuenta, se abre un proceso en segundo plano y un job por tandas
 * pone cada artículo en 0 con el motor de siempre (`ResetStockHelper`, un movimiento "Reseteo de stock" por
 * pieza). Con 30.000 artículos son ~300 tandas encadenadas: cada job queda corto y un corte deja hecho lo hecho.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni atributos.
 */
class ResetStockFilteredHelper
{
    /**
     * Tipo del proceso en segundo plano (lo reconoce la píldora de la SPA).
     */
    const PROCESS_TYPE = 'reseteo_stock';

    /**
     * Cuántos artículos procesa cada job (una tanda).
     */
    const BATCH_SIZE = 100;

    /**
     * Cuenta los artículos que alcanza el filtro (dueño + activos + filtros del listado).
     *
     * @param int $owner_id Id del dueño de los artículos.
     * @param array $filters Filtros del listado.
     * @return int
     */
    public static function count($owner_id, array $filters)
    {
        return (int) ArticleExportStreamer::consulta_de_filtros($owner_id, $filters)['models']->count();
    }

    /**
     * Valida el pedido, abre el proceso en segundo plano y encola la primera tanda.
     *
     * @param int $owner_id Id del dueño.
     * @param int $auth_user_id Id del usuario que lo pidió.
     * @param array $filters Filtros del listado.
     * @return array ['status' => 200|409|422, 'body' => array] listo para devolver como JSON.
     */
    public static function enqueue($owner_id, $auth_user_id, array $filters)
    {
        if (!count($filters)) {
            return ['status' => 422, 'body' => ['message' => 'No hay filtros activos para poner el stock en cero']];
        }

        /** Filtrado reaplicado (con los filtros "usados" para el historial). */
        $filtered = ArticleExportStreamer::consulta_de_filtros($owner_id, $filters);

        /** Total real de artículos que alcanza el filtro. */
        $total = (int) $filtered['models']->count();

        if (!$total) {
            return ['status' => 422, 'body' => ['message' => 'No hay artículos que coincidan con el filtro']];
        }

        /** Proceso abierto (pendiente) que se creó en la transacción, o null si ya había uno activo. */
        $process = null;

        /** Último id de artículo del dueño al arrancar: lo que se cree después no entra. */
        $id_limit = (int) Article::where('user_id', $owner_id)->max('id');

        // El candado sobre la fila del dueño serializa el doble clic: sólo uno ve "no hay reseteo activo".
        DB::transaction(function () use ($owner_id, $auth_user_id, $total, &$process) {

            User::where('id', $owner_id)->lockForUpdate()->first();

            if (!is_null(BackgroundProcessHelper::ultimo_activo($owner_id, self::PROCESS_TYPE))) {
                return;
            }

            $process = BackgroundProcessHelper::iniciar($owner_id, self::PROCESS_TYPE, 'Poner el stock en cero', [
                'auth_user_id' => $auth_user_id,
                'total'        => $total,
                'unidad'       => 'artículos',
                'status'       => 'pendiente',
                'etapa'        => 'En cola',
            ]);
        });

        if (is_null($process)) {
            return ['status' => 409, 'body' => ['message' => 'Ya se está poniendo en cero el stock de otro filtrado. Esperá a que termine.']];
        }

        FilterHistoryService::log_action([
            'user_id'         => $owner_id,
            'auth_user_id'    => $auth_user_id,
            'action'          => 'reseteo_stock',
            'model_name'      => 'article',
            'filtrados_count' => $total,
            'afectados_count' => $total,
            'used_filters'    => $filtered['used_filters'],
        ]);

        // Fuera de la transacción: con cola sync el job corre acá mismo.
        ProcessResetStockFilteredJob::dispatch($owner_id, $auth_user_id, $filters, $id_limit, 0, $process->id, 0, 0);

        return [
            'status' => 200,
            'body'   => [
                'message'               => 'Se está poniendo en cero el stock de ' . $total . ' artículos',
                'total'                 => $total,
                'background_process_id' => $process->id,
            ],
        ];
    }

    /**
     * Procesa UNA tanda: reaplica el filtro, toma los siguientes ids (id > último, id <= tope) y resetea cada
     * artículo en su propia transacción. Un artículo roto no voltea la tanda: se cuenta y se loguea.
     *
     * @param int $owner_id Id del dueño.
     * @param int $auth_user_id Usuario que lo pidió.
     * @param array $filters Filtros del listado.
     * @param int $id_limit Tope de id fijado al arrancar.
     * @param int $last_id Último id procesado por la tanda anterior (0 la primera vez).
     * @param int $size Tamaño de la tanda.
     * @return array ['count' => artículos tomados, 'last_id' => último id tomado, 'errors' => cuántos fallaron]
     */
    public static function process_batch($owner_id, $auth_user_id, array $filters, $id_limit, $last_id, $size = self::BATCH_SIZE)
    {
        $owner = User::find($owner_id);

        if (is_null($owner)) {
            return ['count' => 0, 'last_id' => $last_id, 'errors' => 0];
        }

        /** Ids de la tanda, por orden de id. */
        $ids = ArticleExportStreamer::aplicar_filtros(
            Article::where('articles.user_id', (int) $owner_id)->where('articles.status', 'active'),
            $filters
        )['models']
            ->where('articles.id', '<=', $id_limit)
            ->where('articles.id', '>', $last_id)
            ->orderBy('articles.id', 'ASC')
            ->limit($size)
            ->pluck('articles.id');

        /** Cantidad de artículos que fallaron en esta tanda. */
        $errors = 0;

        /** Último id tomado. */
        $new_last_id = $last_id;

        foreach ($ids as $article_id) {

            $new_last_id = (int) $article_id;

            try {
                DB::transaction(function () use ($article_id, $owner, $auth_user_id) {
                    (new ResetStockHelper())->reset_stock($article_id, $owner, $auth_user_id);
                });
            } catch (\Throwable $e) {
                $errors++;
                Log::error('ResetStockFilteredHelper: no se pudo poner en cero el artículo ' . $article_id . ': ' . $e->getMessage());
            }
        }

        return ['count' => count($ids), 'last_id' => $new_last_id, 'errors' => $errors];
    }
}
