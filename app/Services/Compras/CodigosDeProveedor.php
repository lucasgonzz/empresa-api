<?php

namespace App\Services\Compras;

use App\Http\Controllers\Helpers\ArticleEquivalenceHelper;
use App\Models\Article;
use App\Models\Provider;
use Illuminate\Support\Facades\DB;

/** La referencia pertenece al par artículo/proveedor, nunca al último proveedor del artículo. */
class CodigosDeProveedor
{
    /**
     * Conserva la comparación exacta o parcial histórica de un término de Compras.
     */
    public static function filtrar($query, $codigo, $provider_id = null, $parcial = false)
    {
        $operador = $parcial ? 'LIKE' : '=';
        $valor = $parcial ? '%' . (string) $codigo . '%' : (string) $codigo;

        return self::where_searchable_codes($query, $provider_id, function ($sub, $column) use ($operador, $valor) {
            $sub->where($column, $operador, $valor);
        });
    }

    /**
     * Elimina espacios y guiones ASCII, y conserva los demás caracteres.
     */
    public static function normalize_code($value): string
    {
        return mb_strtolower(str_replace([' ', '-'], '', (string) $value), 'UTF-8');
    }

    /**
     * Devuelve el criterio completo normalizado sólo si el código está seleccionado.
     *
     * @param array $props Props propias, simples o con clave `key`.
     * @param string $value Criterio original del buscador.
     */
    public static function normalized_query_for_props(array $props, string $value): string
    {
        foreach ($props as $prop) {
            $key = is_array($prop) ? ($prop['key'] ?? null) : $prop;
            if ($key === 'provider_code') {
                return self::normalize_code($value);
            }
        }

        return '';
    }

    /**
     * Suma una coincidencia por subcadena completa sobre los códigos buscables.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Consulta sobre articles.
     * @param string $normalized_query Criterio ya normalizado con normalize_code.
     * @param int $owner_id Dueño autenticado que ya limita la consulta de artículos.
     * @param int|null $provider_id Proveedor elegido en Compras, si corresponde.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function filter_normalized($query, string $normalized_query, int $owner_id, $provider_id = null)
    {
        if ($normalized_query === '') {
            return $query;
        }

        return $query->where(function ($codes) use ($normalized_query, $owner_id, $provider_id) {
            self::where_searchable_codes($codes, $provider_id, function ($sub, $column) use ($normalized_query) {
                // LOCATE trata %, _ y otros caracteres como texto. La comparación binaria
                // distingue acentos tras bajar mayúsculas, igual que la comparación PHP.
                $sub->whereRaw("LOCATE(BINARY ?, BINARY LOWER(REPLACE(REPLACE($column, ' ', ''), '-', ''))) > 0", [$normalized_query]);
            }, $owner_id);

            // Autopartes: también los códigos de referencia (equivalencias). Compras con proveedor elegido no cambia.
            if (!$provider_id) {
                ArticleEquivalenceHelper::or_where_reference_code($codes, $normalized_query, $owner_id);
            }
        });
    }

    /**
     * Repite la condición normalizada sobre un artículo ya cargado para descriptores y desglose.
     * Si se cargaron proveedores en lote, compara cada código sin concatenar referencias distintas.
     *
     * @param Article $article Artículo con user_id, provider_id y el código legado real.
     * @param string $normalized_query Criterio ya normalizado con normalize_code.
     * @param int|null $provider_id Proveedor elegido en Compras, si corresponde.
     */
    public static function matches_normalized(Article $article, string $normalized_query, $provider_id = null): bool
    {
        if ($normalized_query === '') {
            return false;
        }

        // En Compras la fase de variantes puede reemplazar provider_code para el matching anterior.
        if ((!$provider_id || (int) $article->provider_id === (int) $provider_id)
            && strpos(self::normalize_code($article->getRawOriginal('provider_code')), $normalized_query) !== false) {
            return true;
        }

        if (!$article->relationLoaded('providers')) {
            return false;
        }

        foreach ($article->providers as $provider) {
            if ((int) $provider->user_id !== (int) $article->user_id
                || ($provider_id && (int) $provider->id !== (int) $provider_id)) {
                continue;
            }

            if (strpos(self::normalize_code($provider->pivot->provider_code), $normalized_query) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Aplica la comparación elegida al campo legado y al pivot del mismo dueño.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Consulta sobre articles.
     * @param int|null $provider_id Proveedor elegido, si corresponde.
     * @param callable $condition Agrega la comparación a una de las dos columnas fijas.
     * @param int|null $owner_id Dueño de la búsqueda completa, o null para conservar la consulta por palabra.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function where_searchable_codes($query, $provider_id, callable $condition, ?int $owner_id = null)
    {
        return $query->where(function ($grupo) use ($provider_id, $condition, $owner_id) {
            $grupo->where(function ($legado) use ($provider_id, $condition) {
                $condition($legado, 'articles.provider_code');
                if ($provider_id) {
                    $legado->where('articles.provider_id', (int) $provider_id);
                }
            });

            // Un solo conjunto de IDs para el dueño autenticado evita volver a evaluar la
            // normalización del pivot por cada artículo del catálogo.
            $pivot = $grupo->getQuery()->newQuery()->from('article_provider')
                ->join('providers', 'providers.id', '=', 'article_provider.provider_id')
                ->whereNull('providers.deleted_at');
            $condition($pivot, 'article_provider.provider_code');
            if ($provider_id) {
                $pivot->where('article_provider.provider_id', (int) $provider_id);
            }

            if ($owner_id !== null) {
                $matching_ids = $pivot->select('article_provider.article_id')
                    ->where('providers.user_id', $owner_id)->distinct();

                // DISTINCT impide fusionar la derivada con la subconsulta correlacionada.
                // El pivot se recorre una vez. EXISTS sólo compara IDs del conjunto resultante.
                $matched_articles = $pivot->newQuery()->selectRaw('1')
                    ->fromSub($matching_ids, 'matching_provider_codes')
                    ->whereColumn('matching_provider_codes.article_id', 'articles.id');
                $grupo->addWhereExistsQuery($matched_articles, 'or');
            } else {
                // Compras conserva la subconsulta correlacionada de cada palabra histórica.
                $pivot->selectRaw('1')
                    ->whereColumn('article_provider.article_id', 'articles.id')
                    ->whereColumn('providers.user_id', 'articles.user_id');
                $grupo->addWhereExistsQuery($pivot, 'or');
            }
        });
    }

    public static function candidatos($owner_id, $provider_id, $codigo)
    {
        // Buscar desde el código indexado del pivot evita recorrer todo el catálogo por cada fila OCR.
        $ids = DB::table('article_provider')->join('articles', 'articles.id', '=', 'article_provider.article_id')
            ->join('providers', 'providers.id', '=', 'article_provider.provider_id')
            ->where('articles.user_id', $owner_id)->where('providers.user_id', $owner_id)
            ->whereNull('articles.deleted_at')->whereNull('providers.deleted_at')
            ->where('article_provider.provider_code', (string) $codigo);
        $legado = Article::where('user_id', $owner_id)->where('provider_code', (string) $codigo);
        if ($provider_id) {
            $ids->where('article_provider.provider_id', (int) $provider_id);
            $legado->where('provider_id', (int) $provider_id);
        }
        $candidatos = array_merge($ids->limit(2)->pluck('article_provider.article_id')->all(), $legado->limit(2)->pluck('id')->all());
        return Article::where('user_id', $owner_id)->whereIn('id', array_unique($candidatos))->orderBy('id')->limit(2)->get();
    }

    public static function codigo_para(Article $article, $provider_id)
    {
        if (!$provider_id) {
            return null;
        }
        $relacion = $article->relationLoaded('providers')
            ? $article->providers->firstWhere('id', (int) $provider_id)
            : $article->providers()->where('providers.id', (int) $provider_id)->first();
        if ($relacion && isset($relacion->pivot->provider_code) && trim((string) $relacion->pivot->provider_code) !== '') {
            return $relacion->pivot->provider_code;
        }
        return (int) $article->provider_id === (int) $provider_id ? $article->provider_code : null;
    }

    public static function nombre_exacto($nombre)
    {
        // La collation _ci de MySQL equipara Piña/Pina. Eso no alcanza para confirmar una compra.
        return mb_strtolower(trim((string) $nombre), 'UTF-8');
    }

    public static function resguardar_referencia_actual(Article $article)
    {
        if (!$article->provider_id || is_null($article->provider_code) || trim((string) $article->provider_code) === '') {
            return;
        }
        $article->loadMissing('providers');
        $relacion = $article->providers->firstWhere('id', (int) $article->provider_id);
        if ($relacion && !is_null($relacion->pivot->provider_code) && trim((string) $relacion->pivot->provider_code) !== '') {
            return;
        }
        if (!Provider::where('user_id', $article->user_id)->where('id', $article->provider_id)->exists()) {
            return;
        }
        // Algunos catálogos viejos sólo tenían el par escalar: salvarlo antes de cambiar de proveedor.
        if ($relacion) {
            DB::table('article_provider')->where('article_id', $article->id)->where('provider_id', $article->provider_id)
                ->where(function ($vacio) { $vacio->whereNull('provider_code')->orWhere('provider_code', ''); })
                ->update(['provider_code' => $article->provider_code, 'updated_at' => now()]);
        } else {
            DB::table('article_provider')->insertOrIgnore([
                'article_id' => $article->id, 'provider_id' => $article->provider_id,
                'provider_code' => $article->provider_code, 'cost' => $article->cost,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $article->unsetRelation('providers');
    }

    public static function articulos_de_carga_manual($filas, $owner_id, $provider_id)
    {
        if (!is_array($filas)) {
            return $filas;
        }
        $articulos = Article::where('user_id', $owner_id)->whereIn('id', array_column($filas, 'id'))->with('providers')->get()->keyBy('id');
        foreach ($filas as &$fila) {
            $article = isset($fila['id']) ? $articulos->get($fila['id']) : null;
            // El formulario sólo permite editar el código de los artículos nuevos/inactivos.
            // Una SPA anterior manda el escalar de los activos: no atribuirlo al proveedor elegido.
            if ($article && $article->status !== 'inactive') {
                $fila['provider_code'] = self::codigo_para($article, $provider_id);
            }
        }
        unset($fila);
        return $filas;
    }
}
