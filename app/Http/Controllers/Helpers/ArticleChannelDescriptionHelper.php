<?php

namespace App\Http\Controllers\Helpers;

use App\Models\Article;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Lógica de las descripciones por canal del artículo (misión descripcion-articulo-por-canal, 10/12/2026).
 *
 * Campos de `articles` que maneja:
 *  - `general_description`        HTML de Categoría (el catálogo y el buscador interno).
 *  - `online_store_description`   HTML de Tienda online.
 *  - `meli_description_html`      HTML de Mercado Libre (edición); `meli_descripcion` es su texto plano.
 *  - `descripcion`                texto plano visible de Categoría (buscador); además es el campo de autopartes.
 *  - `general_description_source` null = legado (se lee de las filas de `descriptions`),
 *                                 'rows' = Categoría es la proyección de las filas (lote o filas nuevas),
 *                                 'manual' = Categoría la editó (o vació) una persona: las filas ya no cuentan.
 *  - `general_description_backup` texto plano de Categoría anterior que las filas ocultaban (nunca se publica).
 *
 * Reglas que cumple todo lo de acá:
 *  - Una clave omitida en el request NUNCA limpia un valor guardado (SPA anterior).
 *  - Nada de lo que escribe este helper toca `articles.updated_at` fuera del save normal del formulario:
 *    el lote y la proyección de filas usan el Query Builder con `updated_at = updated_at` (la clave del
 *    sync de la SPA no se mueve).
 */
class ArticleChannelDescriptionHelper
{
    /** Valor de `general_description_source` cuando Categoría proyecta las filas de `descriptions`. */
    const SOURCE_ROWS = 'rows';

    /** Valor de `general_description_source` cuando una persona editó o vació Categoría. */
    const SOURCE_MANUAL = 'manual';

    /**
     * Aplica al modelo las claves de descripción del formulario del artículo (alta y edición).
     *
     * No guarda: el controlador hace el save. Sólo toca lo que el request trae:
     *  - `general_description`: se sanea; si cambió respecto de lo guardado, pasa a source 'manual' y
     *    `descripcion` queda con el texto visible. Si es igual a lo guardado no se toca nada (la SPA
     *    nueva reenvía el valor en cada guardado y no tiene que cortar la proyección de las filas).
     *  - `online_store_description`: se sanea y se guarda.
     *  - `meli_description_html`: se sanea; `meli_descripcion` queda con su texto plano.
     *  - `meli_descripcion` sin la clave HTML (SPA anterior): se guarda tal cual; el hook `saving` del
     *    modelo sincroniza el HTML si el texto cambió.
     *  - `descripcion` sin `general_description` (SPA anterior): se guarda tal cual y no toca el HTML.
     *
     * @param Article $model Artículo a modificar (nuevo o existente).
     * @param Request $request Request del formulario.
     * @return void
     */
    public static function apply_request(Article $model, Request $request)
    {
        $tiene_categoria  = $request->has('general_description');
        $categoria_nueva  = $tiene_categoria ? DescriptionHtmlHelper::sanitize($request->general_description) : null;
        $categoria_actual = DescriptionHtmlHelper::sanitize($model->general_description);

        // Texto plano legado (SPA anterior, campo de autopartes). Si el request trae HTML de Categoría con
        // contenido (nuevo o reenviado igual) o ya hay uno guardado, el texto buscable sale de ese HTML o de
        // lo guardado: la copia plana que viaja en el mismo request puede ser vieja y no lo pisa. Si el HTML
        // llega vacío y no hay nada guardado, el plano sigue siendo del caller (autopartes).
        $categoria_manda = $tiene_categoria && ($categoria_nueva !== null || $categoria_actual !== null);

        if ($request->has('descripcion') && ! $categoria_manda) {
            $model->descripcion = $request->descripcion;
        }

        // Vaciado explícito de un artículo legado sin migrar (source null, columna null, filas en `descriptions`):
        // llega como marcador HTML vacío (`<p><br></p>`, sanea a null) y no como null/'' que es "sin tocar".
        // Pasa a manual para que no vuelvan las filas ni el plano viejo ni lo tome el lote de unificación.
        $vaciado_legado = $tiene_categoria
            && $categoria_nueva === null
            && $categoria_actual === null
            && $model->general_description_source === null
            && is_string($request->general_description)
            && trim($request->general_description) !== '';

        if ($tiene_categoria && ($categoria_nueva !== $categoria_actual || $vaciado_legado)) {
            $model->general_description        = $categoria_nueva;
            $model->general_description_source = self::SOURCE_MANUAL;
            $model->descripcion                = DescriptionHtmlHelper::to_search_text($categoria_nueva);
        }

        if ($request->has('online_store_description')) {
            $model->online_store_description = DescriptionHtmlHelper::sanitize($request->online_store_description);
        }

        // `meli_description_html` null sin HTML guardado es el "sin tocar" que reenvía la SPA nueva: no borra
        // el `meli_descripcion` legado. Vaciar a mano llega como marcador HTML vacío (`<p><br></p>`, sanea a
        // null) y sí borra; null con HTML ya guardado también se toma como vaciado.
        $html_crudo     = $request->has('meli_description_html') ? $request->meli_description_html : null;
        $html_sin_tocar = $html_crudo === null && $model->meli_description_html === null;

        if ($request->has('meli_description_html') && ! $html_sin_tocar) {
            $html = DescriptionHtmlHelper::sanitize($html_crudo);

            $model->meli_description_html = $html;
            $model->meli_descripcion      = $html === null ? null : DescriptionHtmlHelper::to_plain_text($html);
        } elseif ($request->has('meli_descripcion')) {
            $model->meli_descripcion = $request->meli_descripcion;
        }
    }

    /**
     * Proyecta filas de `descriptions` en el HTML de Categoría, conservando el orden recibido.
     *
     * Por fila válida (con título o con contenido visible):
     *  - título: `<p class="description-title">título escapado como texto</p>` (un `<` o `&` del título
     *    se ve literal, nunca como marcado);
     *  - contenido: `<div class="description-content">…</div>`; si el contenido ya es HTML se sanea, si
     *    es texto plano se escapa y los saltos de línea pasan a `<br>`.
     * La proyección es determinística e idempotente: sanear su resultado no lo cambia.
     *
     * @param iterable<object|array> $rows Filas con `title` y `content`, en el orden de la ficha (por id).
     * @return string|null HTML saneado, o null si ninguna fila es válida.
     */
    public static function rows_to_html($rows)
    {
        $secciones = [];

        foreach ($rows as $row) {
            $row       = (array) $row;
            $titulo    = trim((string) ($row['title'] ?? ''));
            $contenido = trim((string) ($row['content'] ?? ''));
            $html      = '';

            if ($titulo !== '') {
                $html .= '<p class="'.DescriptionHtmlHelper::SECTION_TITLE_CLASS.'">'.e($titulo).'</p>';
            }

            if ($contenido !== '') {
                $cuerpo = DescriptionHtmlHelper::looks_like_html($contenido)
                    ? DescriptionHtmlHelper::sanitize($contenido)
                    : nl2br(e($contenido), false);

                if ($cuerpo !== null && $cuerpo !== '') {
                    $html .= '<div class="'.DescriptionHtmlHelper::SECTION_CONTENT_CLASS.'">'.$cuerpo.'</div>';
                }
            }

            if ($html !== '') {
                $secciones[] = $html;
            }
        }

        return DescriptionHtmlHelper::sanitize(implode('', $secciones));
    }

    /**
     * Filas de `descriptions` de un artículo en el orden de la ficha (por id), sin pasar por Eloquent.
     *
     * @param int $article_id
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function rows_of_article($article_id)
    {
        return DB::table('descriptions')
            ->where('article_id', $article_id)
            ->orderBy('id')
            ->get(['id', 'title', 'content']);
    }

    /**
     * Recalcula Categoría de un artículo que está en modo 'rows' después de crear, editar o borrar una
     * de sus filas. En cualquier otro modo no hace nada: legado (null) se resuelve leyendo las filas, y
     * 'manual' no se pisa nunca (una edición vacía no tiene que resucitar las filas).
     *
     * Escribe con Query Builder: no dispara observers ni jobs y no mueve `articles.updated_at`.
     *
     * @param int|string|null $article_id
     * @return void
     */
    public static function refresh_rows_projection($article_id)
    {
        if (empty($article_id)) {
            return;
        }

        $article_id = (int) $article_id;

        // Transacción con lock de la fila del artículo (mismo orden que la unificación: artículo primero,
        // filas después) y condición source = 'rows' bajo lock: una edición manual o una unificación
        // concurrente no se pisan.
        DB::transaction(function () use ($article_id) {
            $source = DB::table('articles')->where('id', $article_id)->lockForUpdate()->value('general_description_source');

            if ($source !== self::SOURCE_ROWS) {
                return;
            }

            $html = self::rows_to_html(self::rows_of_article($article_id));

            DB::table('articles')->where('id', $article_id)->where('general_description_source', self::SOURCE_ROWS)->update([
                'general_description' => $html,
                'descripcion'         => DescriptionHtmlHelper::to_search_text($html),
                // Que MySQL no mueva el reloj del sync aunque la columna tenga ON UPDATE.
                'updated_at'          => DB::raw('`updated_at`'),
            ]);
        });
    }

    /**
     * Recalcula la proyección de varios artículos (borrados masivos por Query Builder que no pasan por el
     * observer). En orden de id para tomar los locks siempre en el mismo orden.
     *
     * @param array<int, int|string> $article_ids
     * @return void
     */
    public static function refresh_rows_projections(array $article_ids)
    {
        $ids = array_unique(array_map('intval', $article_ids));
        sort($ids);

        foreach ($ids as $id) {
            self::refresh_rows_projection($id);
        }
    }

    /**
     * Unifica un artículo legado: proyecta sus filas en Categoría, pasa a source 'rows' y respalda el
     * texto de Categoría anterior que las filas ocultaban. Transaccional, con lock por artículo.
     *
     * No hace nada si el artículo ya no es legado (otra pasada o una edición lo adelantó) o si no tiene
     * filas válidas. Con `$dry_run` calcula el resultado sin escribir.
     *
     * @param int $article_id
     * @param bool $dry_run Si es true no escribe nada.
     * @return string 'unified' | 'unified_with_backup' | 'skipped_no_valid_rows' | 'skipped_not_legacy'
     */
    public static function unify_article($article_id, $dry_run = false)
    {
        return DB::transaction(function () use ($article_id, $dry_run) {
            // Lock de la fila: una edición del formulario espera a que termine el artículo.
            $article = DB::table('articles')->where('id', $article_id)->lockForUpdate()
                ->first(['id', 'descripcion', 'general_description_source']);

            if ($article === null || $article->general_description_source !== null) {
                return 'skipped_not_legacy';
            }

            $html = self::rows_to_html(self::rows_of_article($article_id));

            if ($html === null) {
                return 'skipped_no_valid_rows';
            }

            $busqueda = DescriptionHtmlHelper::to_search_text($html);
            $anterior = trim((string) $article->descripcion);

            // El texto anterior se respalda cuando difiere de lo que ahora queda visible: era texto que
            // las filas ocultaban (no se publica, pero tampoco se pierde).
            $respaldar = $anterior !== '' && $anterior !== (string) $busqueda;

            if (! $dry_run) {
                $cambios = [
                    'general_description'        => $html,
                    'general_description_source' => self::SOURCE_ROWS,
                    'descripcion'                => $busqueda,
                    'updated_at'                 => DB::raw('`updated_at`'),
                ];

                if ($respaldar) {
                    $cambios['general_description_backup'] = $article->descripcion;
                }

                DB::table('articles')->where('id', $article_id)->update($cambios);
            }

            return $respaldar ? 'unified_with_backup' : 'unified';
        });
    }

    /**
     * Texto plano de Categoría para los canales que no muestran HTML (Mercado Libre).
     *
     * @param Article $article
     * @return string|null null si Categoría está vacía.
     */
    public static function general_plain_text(Article $article)
    {
        if (DescriptionHtmlHelper::is_blank($article->general_description)) {
            return null;
        }

        $texto = DescriptionHtmlHelper::to_plain_text($article->general_description);

        return $texto === '' ? null : $texto;
    }
}
