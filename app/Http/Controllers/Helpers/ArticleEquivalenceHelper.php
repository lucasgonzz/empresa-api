<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Support\Facades\DB;

/**
 * Equivalencias entre artículos por códigos de referencia (extensión Autopartes).
 *
 * Dos artículos del mismo comercio son equivalentes si comparten al menos un `normalized_code`. La relación es
 * directa y nunca transitiva. (Unidad 3: sólo la consulta que comparte con la herencia de vehículos.)
 */
class ArticleEquivalenceHelper
{
    /**
     * Consulta R2: equivalentes directos de un artículo, con los códigos compartidos (tal como los cargó el otro).
     *
     * @param int $owner_id
     * @param int $article_id
     * @return \Illuminate\Database\Query\Builder Filas {article_id, shared_codes} (códigos separados por salto de línea).
     */
    public static function equivalents_query(int $owner_id, int $article_id)
    {
        return DB::table('article_reference_codes as mine')
            ->join('article_reference_codes as other', function ($join) {
                $join->on('other.user_id', '=', 'mine.user_id')
                    ->on('other.normalized_code', '=', 'mine.normalized_code')
                    ->on('other.article_id', '<>', 'mine.article_id');
            })
            ->join('articles as eq', function ($join) {
                $join->on('eq.id', '=', 'other.article_id')->on('eq.user_id', '=', 'mine.user_id');
            })
            ->whereNull('eq.deleted_at')
            ->where('mine.user_id', $owner_id)
            ->where('mine.article_id', $article_id)
            ->groupBy('other.article_id')
            ->selectRaw("other.article_id, GROUP_CONCAT(DISTINCT other.code ORDER BY other.code SEPARATOR '\n') as shared_codes");
    }

    /**
     * Ids de los equivalentes directos de un artículo (ordenados).
     *
     * @param int $owner_id
     * @param int $article_id
     * @return array
     */
    public static function equivalent_article_ids(int $owner_id, int $article_id): array
    {
        $ids = self::equivalents_query($owner_id, $article_id)->pluck('other.article_id')->all();
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }
}
