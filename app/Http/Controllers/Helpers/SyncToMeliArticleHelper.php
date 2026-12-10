<?php

namespace App\Http\Controllers\Helpers;

use App\Models\Article;
use App\Models\SyncToMeliArticle;

/**
 * Reglas de Mercado Libre → Publicaciones (salientes): qué cuenta como error sin corregir y cuántos
 * productos están sincronizados (misión meli-salientes-errores, 10/12/2026).
 *
 * Los números de las tarjetas, el listado de errores y la "Cola" de la solapa Cuenta salen de acá,
 * para que no puedan dar distinto.
 */
class SyncToMeliArticleHelper
{
    /**
     * Errores vigentes: una sola fila por publicación, la de su ÚLTIMO resultado final cuando fue
     * un error.
     *
     * - Último resultado final = no hay ninguna fila posterior (id mayor) del mismo artículo y
     *   usuario en `exitosa` o `error`. `pendiente` / `en_progreso` no cuentan: mientras el
     *   reintento no termine, el artículo sigue sin haberse podido subir.
     * - El artículo tiene que existir y no estar en la papelera: no hay nada que corregir.
     *
     * 🔴 No contar filas con error "a secas": cada venta o movimiento de stock encola otra
     * sincronización, así que un mismo problema deja muchas filas y el número se infla.
     *
     * @param int $user_id
     * @return \Illuminate\Database\Eloquent\Builder Con relaciones cargadas y orden `created_at DESC`.
     */
    static function query_errores_vigentes($user_id)
    {
        return self::errores_vigentes($user_id)
                    ->withAll()
                    ->orderBy('created_at', 'DESC');
    }

    /**
     * Cantidad de publicaciones con error sin corregir.
     *
     * @param int $user_id
     * @return int
     */
    static function contar_errores_vigentes($user_id)
    {
        return self::errores_vigentes($user_id)->count();
    }

    /**
     * Productos actualmente sincronizados con Mercado Libre: artículos del usuario, fuera de la
     * papelera, marcados para Mercado Libre, con publicación (`me_li_id`) y no cerrada. Los pausados
     * cuentan: siguen vinculados.
     *
     * @param int $user_id
     * @return int
     */
    static function contar_publicaciones_sincronizadas($user_id)
    {
        return Article::where('user_id', $user_id)
                        ->where('mercado_libre', 1)
                        ->whereNotNull('me_li_id')
                        ->where('me_li_id', '!=', '')
                        ->where(function ($query) {
                            // En SQL `NULL != 'closed'` no es verdadero: el nulo va aparte.
                            $query->whereNull('meli_status')
                                  ->orWhere('meli_status', '!=', 'closed');
                        })
                        ->count();
    }

    /**
     * Los dos números de las tarjetas de arriba de la tabla.
     *
     * @param int $user_id
     * @return array<string, int>
     */
    static function resumen($user_id)
    {
        return [
            'errores_vigentes'             => self::contar_errores_vigentes($user_id),
            'publicaciones_sincronizadas'  => self::contar_publicaciones_sincronizadas($user_id),
        ];
    }

    /**
     * Base de la regla de "error vigente", sin relaciones ni orden (sirve para listar y contar).
     *
     * @param int $user_id
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function errores_vigentes($user_id)
    {
        return SyncToMeliArticle::where('sync_to_meli_articles.user_id', $user_id)
                ->where('sync_to_meli_articles.status', 'error')
                // `whereHas` respeta SoftDeletes: un artículo en la papelera queda afuera.
                ->whereHas('article')
                ->whereNotExists(function ($query) {
                    $query->selectRaw('1')
                          ->from('sync_to_meli_articles as smp')
                          ->whereColumn('smp.article_id', 'sync_to_meli_articles.article_id')
                          ->whereColumn('smp.user_id', 'sync_to_meli_articles.user_id')
                          ->whereColumn('smp.id', '>', 'sync_to_meli_articles.id')
                          ->whereIn('smp.status', ['exitosa', 'error']);
                });
    }
}
