<?php

namespace App\Http\Controllers\Helpers;

use App\Models\Article;
use App\Models\VehicleCompatibilityImport;
use App\Services\Compras\CodigosDeProveedor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use App\Imports\VehicleCompatibilityImport as Workbook;

/**
 * Equivalencias entre artículos por códigos de referencia (extensión Autopartes).
 *
 * Dos artículos del mismo comercio son equivalentes si comparten al menos un `normalized_code`. La relación es
 * directa y nunca transitiva. Los códigos se guardan con `CodigosDeProveedor::normalize_code` (minúsculas, sin espacios
 * ni guiones) y toda comparación se hace contra el normalizado.
 */
class ArticleEquivalenceHelper
{
    /** Máximo de códigos de referencia por artículo. */
    const MAX_CODES = 50;

    /** Máximo de equivalentes que devuelve el detalle. */
    const MAX_EQUIVALENTS = 200;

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
     * Pares (origen, equivalente) de varios artículos en UNA sola consulta, sin tope por artículo.
     *
     * Misma relación que `equivalents_query` (directa, no transitiva, mismo comercio, sin borrados) pero para
     * una lista de orígenes. Es la pieza que comparten los buscadores que intercalan equivalentes (Vender y,
     * después, el Listado): ninguna consulta por artículo.
     *
     * @param int $owner_id Comercio.
     * @param array $origin_ids Ids de los artículos de origen, en el orden en que se muestran.
     * @return array Por origen (en el orden recibido): lista de {article_id, name, shared_codes[]},
     *               ordenada por nombre e id. Un origen sin equivalentes no aparece.
     */
    public static function equivalent_pairs(int $owner_id, array $origin_ids): array
    {
        $origin_ids = array_values(array_unique(array_map('intval', $origin_ids)));
        if (empty($origin_ids)) {
            return [];
        }

        $query = DB::table('article_reference_codes as mine')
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
            ->whereIn('mine.article_id', $origin_ids)
            ->groupBy('mine.article_id', 'other.article_id', 'eq.name')
            ->selectRaw("mine.article_id as origin_id, other.article_id, eq.name, GROUP_CONCAT(DISTINCT mine.code ORDER BY mine.code SEPARATOR '\n') as shared_codes");

        $by_origin = [];
        foreach ($query->get() as $row) {
            $by_origin[(int) $row->origin_id][] = [
                'article_id' => (int) $row->article_id,
                'name' => (string) $row->name,
                'shared_codes' => explode("\n", $row->shared_codes),
            ];
        }

        $ordered = [];
        foreach ($origin_ids as $origin_id) {
            if (empty($by_origin[$origin_id])) {
                continue;
            }
            $pairs = $by_origin[$origin_id];
            usort($pairs, function ($left, $right) {
                $by_name = strcasecmp($left['name'], $right['name']);

                return $by_name !== 0 ? $by_name : $left['article_id'] <=> $right['article_id'];
            });
            $ordered[$origin_id] = $pairs;
        }

        return $ordered;
    }

    /**
     * Resuelve, en lote y sin tope, qué equivalentes se muestran debajo de los resultados de una página.
     *
     * Una consulta de pares y una de filtros: un equivalente sólo entra si cumple los mismos filtros que el usuario
     * eligió (`$allowed_query`: usuario, estado activo, filtros extra y de columna, SIN el criterio de texto). Si un
     * equivalente ya es resultado directo de la página manda el directo; si lo comparten dos originales va sólo bajo
     * el primero de `$page_ids`. Lo usan Vender y el Listado.
     *
     * @param int $owner_id Comercio.
     * @param array $page_ids Ids de los artículos directos de la página, en el orden en que se muestran.
     * @param \Illuminate\Database\Eloquent\Builder $allowed_query Consulta de artículos con los filtros del usuario.
     * @return array Por origen: lista de {article_id, name, shared_codes[]}, ordenada por nombre e id.
     */
    public static function equivalentes_por_origen(int $owner_id, array $page_ids, $allowed_query): array
    {
        $pairs = self::equivalent_pairs($owner_id, $page_ids);
        if (empty($pairs)) {
            return [];
        }

        $candidate_ids = [];
        foreach ($pairs as $list) {
            foreach ($list as $pair) {
                $candidate_ids[$pair['article_id']] = true;
            }
        }
        $allowed = array_flip(array_map('intval', (clone $allowed_query)
            ->whereIn('articles.id', array_keys($candidate_ids))
            ->reorder()
            ->select('articles.id')
            ->pluck('id')
            ->all()));

        $direct = array_flip(array_map('intval', $page_ids));
        $used = [];
        $result = [];
        foreach ($pairs as $origin_id => $list) {
            foreach ($list as $pair) {
                $id = $pair['article_id'];
                if (!isset($allowed[$id]) || isset($direct[$id]) || isset($used[$id])) {
                    continue;
                }
                $used[$id] = true;
                $result[$origin_id][] = $pair;
            }
        }

        return $result;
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

    /**
     * Normaliza un código de referencia.
     *
     * @param string $code
     * @return string
     */
    public static function normalized(string $code): string
    {
        return CodigosDeProveedor::normalize_code(self::clean($code));
    }

    /**
     * Recorta y colapsa los espacios de un código tal como lo cargó el negocio.
     *
     * @param string $code
     * @return string
     */
    private static function clean(string $code): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $code));
    }

    /**
     * Valida un código de referencia (1 a 80 caracteres y normalizado no vacío).
     *
     * @param mixed $code
     * @return string El código limpio.
     * @throws InvalidArgumentException con el texto para el usuario.
     */
    public static function validated_code($code): string
    {
        $clean = self::clean(is_scalar($code) ? (string) $code : '');
        if ($clean === '' || mb_strlen($clean) > 80 || self::normalized($clean) === '') {
            throw new InvalidArgumentException('Ingresá un código de referencia de hasta 80 caracteres.');
        }

        return $clean;
    }

    /**
     * Cantidad de códigos que ya tiene el artículo.
     *
     * @param int $owner_id
     * @param int $article_id
     * @return int
     */
    private static function count_codes(int $owner_id, int $article_id): int
    {
        return DB::table('article_reference_codes')->where('user_id', $owner_id)->where('article_id', $article_id)->count();
    }

    /**
     * Inserta un código si el artículo no lo tiene (por el único). Devuelve true si lo insertó.
     *
     * @param int $owner_id
     * @param int $article_id
     * @param string $code Código limpio.
     * @param string $source manual | import | link
     * @return bool
     */
    private static function insert_code(int $owner_id, int $article_id, string $code, string $source): bool
    {
        $now = now();

        return DB::table('article_reference_codes')->insertOrIgnore([
            'user_id' => $owner_id, 'article_id' => $article_id, 'code' => $code,
            'normalized_code' => self::normalized($code), 'source' => $source,
            'created_at' => $now, 'updated_at' => $now,
        ]) > 0;
    }

    /**
     * Agrega un código a un artículo (el llamador ya tiene el artículo bloqueado).
     *
     * @param \App\Models\Article $article
     * @param mixed $code
     * @param string $source
     * @return void
     * @throws InvalidArgumentException si es inválido, repetido o supera el tope.
     */
    public static function add_code($article, $code, string $source = 'manual'): void
    {
        $clean = self::validated_code($code);
        if (self::count_codes((int) $article->user_id, (int) $article->id) >= self::MAX_CODES) {
            throw new InvalidArgumentException('Un artículo admite hasta ' . self::MAX_CODES . ' códigos de referencia.');
        }
        if (!self::insert_code((int) $article->user_id, (int) $article->id, $clean, $source)) {
            throw new InvalidArgumentException('El artículo ya tiene ese código');
        }
    }

    /**
     * Quita un código del artículo.
     *
     * @param \App\Models\Article $article
     * @param int $code_id
     * @return void
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException si el código no es del artículo.
     */
    public static function remove_code($article, int $code_id): void
    {
        $query = DB::table('article_reference_codes')->where('user_id', $article->user_id)
            ->where('article_id', $article->id)->where('id', $code_id);
        if (!$query->exists()) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel('ArticleReferenceCode', [$code_id]);
        }
        $query->delete();
    }

    /**
     * Payload del detalle de equivalencias de un artículo (PLAN §2.7).
     *
     * Cada equivalente conserva sus claves históricas y suma `article`: el modelo completo (`withAll`, igual que
     * GET article/{id}) del equivalente, buscado en UNA sola consulta y acotado al dueño y a los no borrados; es null
     * si el artículo no se encuentra (clave opcional para el consumidor).
     *
     * @param int $owner_id
     * @param int $article_id
     * @return array {reference_codes:[{id,code,source}], equivalents:[{article_id,name,brand,provider_code,final_price,stock,shared_codes,article}]}
     */
    public static function detail(int $owner_id, int $article_id): array
    {
        $codes = DB::table('article_reference_codes')->where('user_id', $owner_id)->where('article_id', $article_id)
            ->orderBy('id')->get(['id', 'code', 'source'])->map(function ($row) {
                return ['id' => (int) $row->id, 'code' => $row->code, 'source' => $row->source];
            })->all();

        $shared = self::equivalents_query($owner_id, $article_id)->pluck('shared_codes', 'article_id')->all();
        $equivalents = [];
        if ($shared !== []) {
            $articles = DB::table('articles as a')->leftJoin('brands as b', 'b.id', '=', 'a.brand_id')
                ->where('a.user_id', $owner_id)->whereNull('a.deleted_at')->whereIn('a.id', array_keys($shared))
                ->orderBy('a.name')->orderBy('a.id')->limit(self::MAX_EQUIVALENTS)
                ->get(['a.id', 'a.name', 'b.name as brand', 'a.provider_code', 'a.final_price', 'a.stock']);
            // Modelos completos de los equivalentes (una consulta, sin N+1), indexados por id; Article ya excluye borrados.
            $full_articles = Article::whereIn('id', $articles->pluck('id')->all())
                ->where('user_id', $owner_id)->withAll()->get()->keyBy('id');
            foreach ($articles as $article) {
                $equivalents[] = [
                    'article_id' => (int) $article->id,
                    'name' => $article->name,
                    'brand' => $article->brand,
                    'provider_code' => $article->provider_code,
                    'final_price' => $article->final_price === null ? null : (float) $article->final_price,
                    'stock' => $article->stock === null ? null : (float) $article->stock,
                    'shared_codes' => explode("\n", (string) $shared[$article->id]),
                    'article' => $full_articles->get($article->id),
                ];
            }
        }

        return ['reference_codes' => $codes, 'equivalents' => $equivalents];
    }

    /**
     * Vincula dos artículos a mano haciéndolos compartir un código (el llamador ya los tiene bloqueados).
     *
     * Si ya comparten código no hace nada. Si A tiene códigos, B recibe el elegido (de A) o el primero; si sólo B
     * tiene, A recibe el primero de B; si ninguno tiene, ambos reciben un `EQ-<id>` propio. Todos con source link.
     *
     * @param \App\Models\Article $a
     * @param \App\Models\Article $b
     * @param int|null $code_id Código de A a compartir (opcional).
     * @return void
     * @throws InvalidArgumentException si el código elegido no es de A o B no admite más códigos.
     */
    public static function link($a, $b, ?int $code_id = null): void
    {
        $owner_id = (int) $a->user_id;
        if (in_array((int) $b->id, self::equivalent_article_ids($owner_id, (int) $a->id), true)) {
            return;
        }

        $codes_a = DB::table('article_reference_codes')->where('user_id', $owner_id)->where('article_id', $a->id)->orderBy('id')->get();
        $codes_b = DB::table('article_reference_codes')->where('user_id', $owner_id)->where('article_id', $b->id)->orderBy('id')->get();

        if ($code_id !== null) {
            $chosen = $codes_a->firstWhere('id', $code_id);
            if ($chosen === null) {
                throw new InvalidArgumentException('El código elegido no es del artículo.');
            }
        } else {
            $chosen = $codes_a->first();
        }

        if ($chosen !== null) {
            self::add_code($b, $chosen->code, 'link');
        } elseif ($codes_b->first() !== null) {
            self::add_code($a, $codes_b->first()->code, 'link');
        } else {
            // Ninguno tiene códigos: se inventa uno propio, EQ-<id de la fila de A>.
            $provisional = 'EQ-PENDIENTE-' . uniqid();
            self::insert_code($owner_id, (int) $a->id, $provisional, 'link');
            $row_id = (int) DB::table('article_reference_codes')->where('user_id', $owner_id)
                ->where('article_id', $a->id)->where('normalized_code', self::normalized($provisional))->value('id');
            $final = 'EQ-' . $row_id;
            DB::table('article_reference_codes')->where('id', $row_id)
                ->update(['code' => $final, 'normalized_code' => self::normalized($final)]);
            self::insert_code($owner_id, (int) $b->id, $final, 'link');
        }
    }

    /**
     * Desvincula X de Y (el llamador ya tiene los dos artículos bloqueados).
     *
     * Por cada código normalizado que comparten: si la fila de Y es `link`, se borra la de Y; si no y la de X es
     * `link`, se borra la de X (nunca se pierde el código original del otro); si las dos son reales (manual o
     * import) se borra la de Y («desvincular saca del otro artículo los códigos que comparten»). Después se
     * limpian los `link` que quedaron sin nadie más que los comparta (EQ- huérfanos), en los dos artículos.
     *
     * @param \App\Models\Article $x Artículo desde el que se desvincula.
     * @param \App\Models\Article $y El otro artículo.
     * @return void
     */
    public static function unlink($x, $y): void
    {
        $owner_id = (int) $x->user_id;
        $rows = function ($article_id) use ($owner_id) {
            return DB::table('article_reference_codes')->where('user_id', $owner_id)->where('article_id', $article_id)
                ->lockForUpdate()->get()->keyBy('normalized_code');
        };
        $x_rows = $rows($x->id);
        $y_rows = $rows($y->id);

        $to_delete = [];
        foreach ($x_rows as $normalized => $x_row) {
            if (!isset($y_rows[$normalized])) {
                continue;
            }
            $y_row = $y_rows[$normalized];
            $to_delete[] = ($y_row->source !== 'link' && $x_row->source === 'link') ? $x_row->id : $y_row->id;
        }
        if ($to_delete !== []) {
            DB::table('article_reference_codes')->whereIn('id', $to_delete)->delete();
        }

        foreach ([$x->id, $y->id] as $article_id) {
            $orphans = DB::table('article_reference_codes as mine')->where('mine.user_id', $owner_id)
                ->where('mine.article_id', $article_id)->where('mine.source', 'link')
                ->whereNotExists(function ($others) use ($owner_id) {
                    $others->selectRaw('1')->from('article_reference_codes as other')
                        ->where('other.user_id', $owner_id)->whereColumn('other.normalized_code', 'mine.normalized_code')
                        ->whereColumn('other.article_id', '<>', 'mine.article_id');
                })->pluck('mine.id')->all();
            if ($orphans !== []) {
                DB::table('article_reference_codes')->whereIn('id', $orphans)->delete();
            }
        }
    }

    /**
     * Procesa una fila de la planilla de equivalencias (artículo por código interno o de proveedor + referencias).
     *
     * Modo `add` agrega las referencias nuevas con source import. Modo `replace` antes borra del artículo los
     * códigos manual/import anteriores a la planilla (los `link` y lo cargado por esta misma importación quedan).
     *
     * @param VehicleCompatibilityImport $import
     * @param array $row Claves internal_code, provider_code, references.
     * @return void
     * @throws InvalidArgumentException con el mensaje de la fila.
     */
    public static function import_row(VehicleCompatibilityImport $import, array $row): void
    {
        $article = Workbook::article_for_codes((int) $import->user_id, $row);

        $raw = $row['references'] ?? null;
        $references = [];
        foreach (preg_split('/[,;]/', is_scalar($raw) ? (string) $raw : '') as $piece) {
            $clean = self::clean($piece);
            if ($clean !== '') {
                $references[self::normalized($clean) . '|' . $clean] = $clean;
            }
        }
        if ($references === []) {
            throw new InvalidArgumentException('La fila no trae referencias');
        }
        if (count($references) > self::MAX_CODES) {
            throw new InvalidArgumentException('La fila trae más de ' . self::MAX_CODES . ' referencias.');
        }
        foreach ($references as $reference) {
            self::validated_code($reference);
        }

        $owner_id = (int) $article->user_id;
        if ($import->mode === 'replace') {
            DB::table('article_reference_codes')->where('user_id', $owner_id)->where('article_id', $article->id)
                ->whereIn('source', ['manual', 'import'])->where('created_at', '<', $import->created_at)->delete();
        }

        foreach ($references as $reference) {
            if (self::count_codes($owner_id, (int) $article->id) >= self::MAX_CODES) {
                throw new InvalidArgumentException('El artículo superaría el máximo de ' . self::MAX_CODES . ' códigos de referencia.');
            }
            self::insert_code($owner_id, (int) $article->id, $reference, 'import');
        }
    }

    /**
     * Suma a un grupo de condiciones «o el artículo tiene un código de referencia que contiene la búsqueda».
     * Sólo con la extensión de autopartes y si la tabla existe.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Grupo de condiciones sobre `articles`.
     * @param string $normalized Búsqueda normalizada con normalize_code.
     * @param int $owner_id
     * @return void
     */
    public static function or_where_reference_code($query, string $normalized, int $owner_id): void
    {
        if ($normalized === '' || !UserHelper::hasExtencion(VehicleCompatibilityHelper::EXTENSION)
            || !Schema::hasTable('article_reference_codes')) {
            return;
        }
        $query->orWhereExists(function ($codes) use ($normalized, $owner_id) {
            $codes->selectRaw('1')->from('article_reference_codes as r')
                ->where('r.user_id', $owner_id)->whereColumn('r.article_id', 'articles.id')
                ->whereRaw('LOCATE(BINARY ?, r.normalized_code) > 0', [$normalized]);
        });
    }

    /**
     * De una lista de artículos, los que tienen un código de referencia que contiene la búsqueda
     * (para el post-filtro de variantes de Vender).
     *
     * @param int $owner_id
     * @param string $normalized
     * @param array $article_ids
     * @return array
     */
    public static function matching_article_ids(int $owner_id, string $normalized, array $article_ids): array
    {
        if ($normalized === '' || $article_ids === [] || !UserHelper::hasExtencion(VehicleCompatibilityHelper::EXTENSION)
            || !Schema::hasTable('article_reference_codes')) {
            return [];
        }

        return array_map('intval', DB::table('article_reference_codes')->where('user_id', $owner_id)
            ->whereIn('article_id', $article_ids)->whereRaw('LOCATE(BINARY ?, normalized_code) > 0', [$normalized])
            ->distinct()->pluck('article_id')->all());
    }
}
