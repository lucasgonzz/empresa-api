<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use Illuminate\Support\Facades\DB;

/**
 * Dataset `stock`: una fila por articulo y deposito. Un articulo sin filas de deposito sale en UNA fila con
 * deposito vacio y la cantidad total del articulo. Sin fecha (es una foto de hoy). No incluye articulos borrados.
 *
 * Se pagina por ARTICULO completo; los depositos se traen con una sola consulta por articulo (indexada).
 */
class StockDataset extends BaseDataset
{
    public function slug()
    {
        return 'stock';
    }

    public function name()
    {
        return 'Stock';
    }

    public function description()
    {
        return 'Una fila por artículo y depósito con la cantidad, el stock mínimo y máximo, el costo, el precio final y el stock valorizado a costo. Es una foto de hoy, sin fecha.';
    }

    public function date_column()
    {
        return null;
    }

    public function required_extension()
    {
        return null;
    }

    public function columns()
    {
        return [
            $this->col('fila_id', 'texto', 'Identificador de la fila: artículo y depósito (articulo-deposito, con 0 si no tiene depósitos).'),
            $this->col('articulo_id', 'entero', 'Identificador del artículo.'),
            $this->col('codigo', 'texto', 'Código de barras del artículo.'),
            $this->col('nombre', 'texto', 'Nombre del artículo.'),
            $this->col('deposito_id', 'entero', 'Identificador del depósito (vacío si el artículo no tiene depósitos).'),
            $this->col('deposito', 'texto', 'Nombre del depósito.'),
            $this->col('cantidad', 'cantidad', 'Cantidad en el depósito.'),
            $this->col('stock_minimo', 'cantidad', 'Stock mínimo en el depósito.'),
            $this->col('stock_maximo', 'cantidad', 'Stock máximo en el depósito.'),
            $this->col('costo', 'importe', 'Costo del artículo.'),
            $this->col('precio_final', 'importe', 'Precio final de venta del artículo.'),
            $this->col('valorizado_costo', 'importe', 'Cantidad por costo.'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $owner_id = (int) $owner_id;

        $articulos = DB::table('articles')
            ->where('articles.user_id', $owner_id)
            ->whereNull('articles.deleted_at')
            ->where('articles.id', '>', (int) $cursor)
            ->orderBy('articles.id')
            ->limit($limit + 1)
            ->get(['articles.id as id', 'articles.bar_code as codigo', 'articles.name as nombre', 'articles.cost as costo', 'articles.final_price as precio_final', 'articles.stock as stock'])
            ->all();

        if (!count($articulos)) {
            return ['rows' => [], 'next' => null];
        }

        $ids = array_map(function ($articulo) {
            return $articulo->id;
        }, $articulos);

        $depositos = DB::table('address_article')
            ->leftJoin('addresses', function ($join) use ($owner_id) {
                $join->on('addresses.id', '=', 'address_article.address_id')->where('addresses.user_id', '=', $owner_id);
            })
            ->whereIn('address_article.article_id', $ids)
            ->orderBy('address_article.address_id')
            ->get([
                'address_article.article_id as articulo_id', 'address_article.address_id as deposito_id', 'addresses.street as deposito',
                'address_article.amount as cantidad', 'address_article.stock_min as stock_minimo', 'address_article.stock_max as stock_maximo',
            ]);

        $por_articulo = [];

        foreach ($depositos as $d) {
            $por_articulo[$d->articulo_id][] = $d;
        }

        $filas_por_documento = [];

        foreach ($articulos as $a) {
            $filas_por_documento[$a->id] = [];

            if (!isset($por_articulo[$a->id])) {
                // Sin depositos: una sola fila con la cantidad total del articulo.
                $filas_por_documento[$a->id][] = $this->row($a, null, null, $a->stock, null, null);

                continue;
            }

            foreach ($por_articulo[$a->id] as $d) {
                $filas_por_documento[$a->id][] = $this->row($a, $d->deposito_id, $d->deposito, $d->cantidad, $d->stock_minimo, $d->stock_maximo);
            }
        }

        return $this->cut_by_document($articulos, $filas_por_documento, $limit);
    }

    /**
     * Arma una fila de stock.
     *
     * @param object $articulo
     * @param int|null $deposito_id
     * @param string|null $deposito
     * @param mixed $cantidad
     * @param mixed $stock_minimo
     * @param mixed $stock_maximo
     * @return array
     */
    protected function row($articulo, $deposito_id, $deposito, $cantidad, $stock_minimo, $stock_maximo)
    {
        return [
            'fila_id'          => $articulo->id . '-' . (is_null($deposito_id) ? 0 : $deposito_id),
            'articulo_id'      => $articulo->id,
            'codigo'           => $articulo->codigo,
            'nombre'           => $articulo->nombre,
            'deposito_id'      => $deposito_id,
            'deposito'         => $deposito,
            'cantidad'         => $this->number($cantidad),
            'stock_minimo'     => $stock_minimo,
            'stock_maximo'     => $stock_maximo,
            'costo'            => $articulo->costo,
            'precio_final'     => $articulo->precio_final,
            'valorizado_costo' => round($this->number($cantidad) * $this->number($articulo->costo), 2),
        ];
    }
}
