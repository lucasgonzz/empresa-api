<?php

namespace App\Http\Controllers\Helpers\Budget;

use App\Http\Controllers\Helpers\VenderSearchHelper;
use App\Models\Article;

/**
 * Misión soporte-t205-m62 (ticket #205): trae los artículos VIGENTES del catálogo de los renglones
 * de un presupuesto reabierto, para que la acción «Recalcular precios» de la SPA los precie con la
 * lista elegida igual que VENDER.
 *
 * Es de SÓLO LECTURA: no escribe, no abre transacción ni toma candados. Cada fila sale de
 * `VenderSearchHelper::build_row()` (la misma forma que VENDER recibe al buscar un artículo), que
 * se reusa tal cual y no se copia.
 */
class BudgetRepricingHelper
{
    /**
     * Máximo de renglones que se aceptan por pedido.
     *
     * @var int
     */
    const MAX_ROWS = 500;

    /**
     * Motivo cuando el artículo no existe, es de otro dueño o está borrado.
     *
     * @var string
     */
    const MOTIVO_ARTICULO = 'articulo_no_encontrado';

    /**
     * Motivo cuando la variante pedida no pertenece al artículo.
     *
     * @var string
     */
    const MOTIVO_VARIANTE = 'variante_no_encontrada';

    /**
     * Indica si el pedido supera el tope de renglones.
     *
     * @param  mixed  $rows  Lista de renglones pedidos.
     * @return bool
     */
    public static function exceeds_limit($rows)
    {
        return is_array($rows) && count($rows) > self::MAX_ROWS;
    }

    /**
     * Arma una fila de respuesta por cada renglón pedido, en el mismo orden y sin deduplicar.
     *
     * @param  mixed  $rows      Renglones pedidos: `[{article_id, article_variant_id}]` (variante
     *                           0 o null = sin variante). Si no es una lista, se trata como vacía.
     * @param  int    $owner_id  Dueño de los artículos (un empleado usa el de su dueño).
     * @return array  `[{article_id, article_variant_id, articulo, motivo}]`
     */
    public static function rows_for_repricing($rows, $owner_id)
    {
        if (!is_array($rows) || count($rows) === 0) {
            return [];
        }

        // Ids de artículo válidos (enteros positivos) de todos los renglones pedidos.
        $article_ids = [];

        foreach ($rows as $row) {
            $article_id = self::normalize_id(is_array($row) ? ($row['article_id'] ?? null) : null);

            if ($article_id > 0) {
                $article_ids[] = $article_id;
            }
        }

        // Una sola consulta, sólo del dueño y sin borrados (un borrado no vuelve).
        $articles = collect();

        if (count($article_ids) > 0) {
            $articles = Article::where('user_id', $owner_id)
                            ->whereIn('id', array_values(array_unique($article_ids)))
                            ->withAllSinAcopio()
                            ->get()
                            ->keyBy('id');
        }

        // Respuesta, una fila por renglón pedido.
        $response = [];

        foreach ($rows as $row) {
            $article_id = self::normalize_id(is_array($row) ? ($row['article_id'] ?? null) : null);
            $variant_id = self::normalize_id(is_array($row) ? ($row['article_variant_id'] ?? null) : null);

            $article = $article_id > 0 ? $articles->get($article_id) : null;

            if (is_null($article)) {
                $response[] = self::build_response_row($article_id, $variant_id, null, self::MOTIVO_ARTICULO);
                continue;
            }

            // Sin variante: la fila del artículo.
            if ($variant_id === 0) {
                $response[] = self::build_response_row($article_id, $variant_id, VenderSearchHelper::build_row($article, null), null);
                continue;
            }

            // Con variante: tiene que ser una de las del artículo.
            $variant = $article->article_variants->firstWhere('id', $variant_id);

            if (is_null($variant)) {
                $response[] = self::build_response_row($article_id, $variant_id, null, self::MOTIVO_VARIANTE);
                continue;
            }

            $response[] = self::build_response_row($article_id, $variant_id, VenderSearchHelper::build_row($article, $variant), null);
        }

        return $response;
    }

    /**
     * Convierte un id recibido (número o texto) en entero; todo lo que no sea entero positivo da 0.
     *
     * @param  mixed  $value
     * @return int
     */
    protected static function normalize_id($value)
    {
        if (is_int($value)) {
            return $value > 0 ? $value : 0;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }

    /**
     * Arma una fila de la respuesta.
     *
     * @param  int          $article_id
     * @param  int          $variant_id
     * @param  mixed        $articulo   Fila de `build_row()` o null.
     * @param  string|null  $motivo     Por qué no se encontró, o null si se encontró.
     * @return array
     */
    protected static function build_response_row($article_id, $variant_id, $articulo, $motivo)
    {
        return [
            'article_id'         => $article_id,
            'article_variant_id' => $variant_id,
            'articulo'           => $articulo,
            'motivo'             => $motivo,
        ];
    }
}
