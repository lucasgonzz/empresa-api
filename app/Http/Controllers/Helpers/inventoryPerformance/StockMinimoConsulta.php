<?php

namespace App\Http\Controllers\Helpers\inventoryPerformance;

use App\Http\Controllers\Helpers\article\PermisoStockPorSucursalHelper;
use App\Models\Address;
use App\Models\Article;
use App\Models\InventoryPerformance;
use Illuminate\Http\Request;
use Illuminate\Support\Fluent;

/** Alcance único de filas, resumen y Excel del ticket #21. Nunca confía en el selector de la SPA. */
class StockMinimoConsulta
{
    public $owner_id;
    public $restricted;
    public $address_id;
    public $addresses;
    public $search;

    /**
     * «Ver los que no avisan»: sólo lo activa quien LISTA (articles_stock_minimo). El Excel, la campana
     * y el aviso al iniciar nunca lo leen: siempre excluyen a los artículos con el aviso apagado.
     *
     * @var bool
     */
    public $solo_apagados = false;

    public function __construct($persona, $owner_id, Request $request)
    {
        abort_if(is_null($persona), 401);
        $this->owner_id = $owner_id;
        $this->restricted = !PermisoStockPorSucursalHelper::es_admin($persona)
            && PermisoStockPorSucursalHelper::tiene_permiso($persona, 'article.stock_only_sucursal');
        $this->addresses = Address::sucursales_de($owner_id)->orderBy('id')->get(['id', 'street']);
        if ($this->restricted) {
            $this->addresses = $this->addresses->filter(function ($address) use ($persona) {
                return (int) $address->id === (int) $persona->address_id;
            })->values();
        }
        $request->validate(['address_id' => 'nullable|integer|min:1', 'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|min:1', 'page' => 'nullable|integer|min:1']);
        $this->address_id = $request->filled('address_id') ? (int) $request->address_id : null;
        if (!is_null($this->address_id) && !$this->addresses->contains('id', $this->address_id)) {
            abort(403, 'No tenés autorización para consultar esa sucursal.');
        }
        if ($this->restricted) {
            // Sin asignación válida se cierra el alcance: null JAMÁS significa general para un restringido.
            $this->address_id = $this->addresses->count() ? (int) $this->addresses->first()->id : null;
        }
        $this->search = (string) $request->input('search', '');
    }

    public function metadata()
    {
        return ['restricted' => $this->restricted, 'address_id' => $this->address_id,
            'can_select' => !$this->restricted, 'addresses' => $this->addresses->values(),
            'solo_apagados' => $this->solo_apagados];
    }

    public function reporte()
    {
        return self::ultimo_reporte($this->owner_id);
    }

    /**
     * Último reporte del comercio (el más nuevo; el id desempata el mismo segundo).
     *
     * @param  int  $owner_id
     * @return \App\Models\InventoryPerformance|null
     */
    public static function ultimo_reporte($owner_id)
    {
        return InventoryPerformance::where('user_id', $owner_id)->orderBy('created_at', 'desc')->orderBy('id', 'desc')->first();
    }

    /**
     * Filas del reporte dentro del alcance de quien consulta. Los artículos con el aviso apagado NUNCA
     * salen de acá (listado, resumen, campana y Excel), aunque un reporte viejo todavía tenga sus filas.
     *
     * @param  \App\Models\InventoryPerformance  $reporte
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function query($reporte)
    {
        $query = $reporte->articles_stock_minimo()->where('articles.user_id', $this->owner_id)
            ->where('articles.alertar_stock_minimo', true);
        $ids = $this->addresses->pluck('id')->all();
        if ($this->restricted && is_null($this->address_id)) {
            $query->whereRaw('1 = 0');
        } elseif (!is_null($this->address_id)) {
            $query->wherePivot('address_id', $this->address_id);
        } else {
            $query->where(function ($q) use ($ids) {
                $q->whereNull('article_inventory_performance.address_id')
                    ->orWhereIn('article_inventory_performance.address_id', $ids);
            });
        }
        if ($this->search !== '') {
            $search = $this->search;
            $query->where(function ($q) use ($search) {
                $q->where('articles.name', 'like', '%'.$search.'%')
                    ->orWhere('articles.bar_code', 'like', '%'.$search.'%')
                    ->orWhere('articles.provider_code', 'like', '%'.$search.'%');
            });
        }
        return $query;
    }

    public function resumen($reporte)
    {
        if (is_null($reporte)) {
            return ['stock_minimo' => 0, 'sin_stock' => 0, 'stock_negativo' => 0, 'costo_reposicion_stock_minimo' => 0];
        }
        return self::resumen_de_query($this->query($reporte));
    }

    /**
     * Resumen de TODO el reporte del comercio (sin recorte de sucursal), con el mismo SQL y el mismo
     * filtro de apagados que el resumen del listado. Lo usa la sincronización de un artículo para
     * dejar consolidados los totales guardados del reporte sin recorrer el catálogo.
     *
     * @param  \App\Models\InventoryPerformance  $reporte
     * @param  int  $owner_id
     * @return array
     */
    public static function resumen_del_reporte($reporte, $owner_id)
    {
        return self::resumen_de_query($reporte->articles_stock_minimo()->where('articles.user_id', $owner_id)->where('articles.alertar_stock_minimo', true));
    }

    /**
     * Mismo resumen, pero de las filas de UN artículo en el reporte (where por article_id e
     * inventory_performance_id sobre el pivot: no escanea el resto del reporte). Con
     * `$solo_con_aviso` false incluye las filas aunque la bandera «Avisar» ya haya cambiado, para
     * poder restar lo que el artículo aportaba al total guardado.
     *
     * @param  \App\Models\InventoryPerformance  $reporte
     * @param  int  $owner_id
     * @param  int  $article_id
     * @param  bool  $solo_con_aviso
     * @return array
     */
    public static function resumen_del_articulo($reporte, $owner_id, $article_id, $solo_con_aviso)
    {
        $query = $reporte->articles_stock_minimo()
            ->where('article_inventory_performance.article_id', $article_id)
            ->where('articles.user_id', $owner_id);

        if ($solo_con_aviso) {
            $query->where('articles.alertar_stock_minimo', true);
        }

        return self::resumen_de_query($query);
    }

    /**
     * SQL agregado sobre las alertas de una consulta ya acotada, sin hidratar el catálogo.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\BelongsToMany  $query
     * @return array
     */
    protected static function resumen_de_query($query)
    {
        $stock = 'CASE WHEN article_inventory_performance.address_id IS NULL THEN COALESCE(article_inventory_performance.stock_address, articles.stock) ELSE article_inventory_performance.stock_address END';
        $min = 'CASE WHEN article_inventory_performance.address_id IS NULL THEN COALESCE(article_inventory_performance.stock_min_address, articles.stock_min) ELSE article_inventory_performance.stock_min_address END';
        $cost = 'articles.cost * COALESCE(articles.presentacion, 1) / CASE WHEN articles.unidades_individuales > 0 THEN articles.unidades_individuales ELSE 1 END';
        $fila = $query->selectRaw('COUNT(*) AS cantidad, SUM(CASE WHEN '.$stock.' <= 0 THEN 1 ELSE 0 END) AS sin_stock, SUM(CASE WHEN '.$stock.' < 0 THEN 1 ELSE 0 END) AS negativo, SUM(GREATEST(0, '.$min.' - '.$stock.') * ('.$cost.')) AS costo')->toBase()->first();
        return ['stock_minimo' => (int) $fila->cantidad, 'sin_stock' => (int) $fila->sin_stock,
            'stock_negativo' => (int) $fila->negativo, 'costo_reposicion_stock_minimo' => (float) $fila->costo];
    }

    /**
     * «Ver los que no avisan»: artículos activos del comercio con el aviso apagado, leídos EN VIVO de
     * la base (el reporte no los contiene), con el mismo recorte de sucursal, búsqueda y paginado que
     * el listado del reporte. Cada fila sale con la misma forma que las del reporte (`pivot` con
     * address_id, stock_address, stock_min_address y stock_min_address_id = origen del mínimo).
     *
     * - Sucursal elegida (o la única de un restringido): sólo los que tienen depósito ahí, con el stock
     *   y el mínimo de ESE depósito.
     * - Sin sucursal (vista general, no restringido): una fila por artículo con el stock y mínimo globales.
     * - Restringido sin sucursal asignada: nada (null jamás significa general para un restringido).
     *
     * @param  int  $per_page
     * @return \Illuminate\Pagination\LengthAwarePaginator
     */
    public function paginar_apagados($per_page)
    {
        $query = Article::select(Article::columnas_sin_embedding())
            ->where('articles.user_id', $this->owner_id)
            ->where('articles.alertar_stock_minimo', false)
            ->where('articles.status', 'active')
            ->with(['category', 'sub_category', 'provider', 'brand', 'images']);

        if ($this->restricted && is_null($this->address_id)) {
            $query->whereRaw('1 = 0');
        } elseif (!is_null($this->address_id)) {
            $query->join('address_article', function ($join) {
                $join->on('address_article.article_id', '=', 'articles.id')
                    ->where('address_article.address_id', '=', $this->address_id);
            })->addSelect([
                'address_article.address_id as fila_address_id',
                'address_article.amount as fila_stock',
                'address_article.stock_min as fila_stock_min',
            ]);
        }
        if ($this->search !== '') {
            $search = $this->search;
            $query->where(function ($q) use ($search) {
                $q->where('articles.name', 'like', '%'.$search.'%')
                    ->orWhere('articles.bar_code', 'like', '%'.$search.'%')
                    ->orWhere('articles.provider_code', 'like', '%'.$search.'%');
            });
        }

        $models = $query->orderBy('articles.id')->paginate($per_page);
        $models->getCollection()->transform(function ($article) {
            $con_sucursal = !is_null($this->address_id);
            $article->setRelation('pivot', new Fluent([
                'address_id'           => $con_sucursal ? (int) $article->getAttribute('fila_address_id') : null,
                'stock_address'        => $con_sucursal ? $article->getAttribute('fila_stock') : $article->stock,
                'stock_min_address'    => $con_sucursal ? $article->getAttribute('fila_stock_min') : $article->stock_min,
                'stock_min_address_id' => $con_sucursal ? (int) $article->getAttribute('fila_address_id') : null,
            ]));
            // Las columnas auxiliares del join no son del artículo: no viajan en el JSON.
            $article->offsetUnset('fila_address_id');
            $article->offsetUnset('fila_stock');
            $article->offsetUnset('fila_stock_min');

            return $this->preparar_fila($article);
        });

        return $models;
    }

    public function preparar_fila($article)
    {
        if (!is_null($article->pivot->address_id)) {
            // Las columnas configurables también leen stock/stock_min: no deben revelar el global.
            $article->stock = $article->pivot->stock_address;
            $article->stock_min = $article->pivot->stock_min_address;
            $article->stock_max = null;
        } elseif (!is_null($article->pivot->stock_address)) {
            $article->stock = $article->pivot->stock_address;
            $article->stock_min = $article->pivot->stock_min_address;
        }
        return $article;
    }
}
