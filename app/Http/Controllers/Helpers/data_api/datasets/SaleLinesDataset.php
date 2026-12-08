<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use Illuminate\Support\Facades\DB;

/**
 * Dataset `ventas_renglones`: un renglon por articulo, servicio, combo y promocion de cada venta.
 *
 * Se pagina por VENTA completa (nunca se parte una venta entre dos paginas) y las consultas de renglones van por
 * `sale_id` (indexado), una por tipo de renglon: el costo en consultas no depende de la cantidad de filas.
 * Fecha, dueño y cliente son los de la venta. El nombre, codigo y costo de cada item salen de un item DEL MISMO
 * dueño: una referencia a un articulo de otro comercio no se expone.
 */
class SaleLinesDataset extends BaseDataset
{
    public function slug()
    {
        return 'ventas_renglones';
    }

    public function name()
    {
        return 'Renglones de ventas';
    }

    public function description()
    {
        return 'Una fila por artículo, servicio, combo o promoción de cada venta, con cantidad, precio, descuento, costo e importe. Ideal para ventas por día, por artículo o por cliente.';
    }

    public function date_column()
    {
        return 'fecha';
    }

    public function required_extension()
    {
        return null;
    }

    public function columns()
    {
        return [
            $this->col('renglon_id', 'texto', 'Identificador del renglón, con su tipo adelante (articulo-12, servicio-3, combo-4, promocion-5).'),
            $this->col('venta_id', 'entero', 'Identificador de la venta a la que pertenece.'),
            $this->col('fecha', 'fecha', 'Fecha y hora de la venta.'),
            $this->col('cliente_id', 'entero', 'Identificador del cliente de la venta.'),
            $this->col('tipo', 'texto', 'articulo, servicio, combo o promocion.'),
            $this->col('item_id', 'entero', 'Identificador del artículo, servicio, combo o promoción.'),
            $this->col('codigo', 'texto', 'Código de barras del artículo (vacío en los otros tipos).'),
            $this->col('nombre', 'texto', 'Nombre del artículo, servicio, combo o promoción.'),
            $this->col('cantidad', 'cantidad', 'Cantidad vendida.'),
            $this->col('devuelto', 'cantidad', 'Cantidad devuelta (0 si no hubo devoluciones).'),
            $this->col('precio_unitario', 'importe', 'Precio unitario vendido.'),
            $this->col('descuento_porcentaje', 'importe', 'Descuento del renglón, en porcentaje (0 si no tiene).'),
            $this->col('costo_unitario', 'importe', 'Costo unitario al vender (vacío si no se registró).'),
            $this->col('importe', 'importe', 'Cantidad por precio, menos el descuento del renglón. Es antes de los descuentos y recargos generales de la venta.'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $owner_id = (int) $owner_id;

        $query = DB::table('sales')
            ->where('sales.user_id', $owner_id)
            ->whereNull('sales.deleted_at')
            ->where('sales.id', '>', (int) $cursor);

        $this->apply_dates($query, 'sales.created_at', $filters);

        $ventas = $query->orderBy('sales.id')->limit($limit + 1)->get(['sales.id as id', 'sales.created_at as fecha', 'sales.client_id as cliente_id'])->all();

        if (!count($ventas)) {
            return ['rows' => [], 'next' => null];
        }

        $ids = array_map(function ($venta) {
            return $venta->id;
        }, $ventas);

        $cabeceras = [];

        foreach ($ventas as $venta) {
            $cabeceras[$venta->id] = $venta;
        }

        /*
         * Los cuatro tipos de renglon se traen con UNA sola consulta (UNION ALL de las cuatro tablas por `sale_id`,
         * todas indexadas): el costo en consultas no depende de la cantidad de ventas ni de renglones. Cada rama
         * devuelve las mismas columnas en el mismo orden; lo que un tipo no tiene sale como NULL o 0.
         */
        $articulos = DB::table('article_sale')
            ->leftJoin('articles', function ($join) use ($owner_id) {
                $join->on('articles.id', '=', 'article_sale.article_id')->where('articles.user_id', '=', $owner_id);
            })
            ->whereIn('article_sale.sale_id', $ids)
            ->selectRaw("0 as orden, 'articulo' as tipo, article_sale.id as id, article_sale.sale_id as venta_id, article_sale.article_id as item_id")
            ->addSelect([
                'articles.bar_code as codigo', 'article_sale.name as nombre_del_renglon', 'articles.name as nombre_actual',
                'article_sale.amount as cantidad', 'article_sale.returned_amount as devuelto', 'article_sale.price as precio',
                'article_sale.discount as descuento', 'article_sale.cost as costo',
            ]);

        $servicios = DB::table('sale_service')
            ->leftJoin('services', function ($join) use ($owner_id) {
                $join->on('services.id', '=', 'sale_service.service_id')->where('services.user_id', '=', $owner_id);
            })
            ->whereIn('sale_service.sale_id', $ids)
            ->selectRaw("1 as orden, 'servicio' as tipo, sale_service.id as id, sale_service.sale_id as venta_id, sale_service.service_id as item_id, NULL as codigo, NULL as nombre_del_renglon")
            ->addSelect(['services.name as nombre_actual', 'sale_service.amount as cantidad', 'sale_service.returned_amount as devuelto', 'sale_service.price as precio', 'sale_service.discount as descuento'])
            ->selectRaw('NULL as costo');

        // La tabla de combos no guarda devoluciones ni descuento por renglon: 0.
        $combos = DB::table('combo_sale')
            ->leftJoin('combos', function ($join) use ($owner_id) {
                $join->on('combos.id', '=', 'combo_sale.combo_id')->where('combos.user_id', '=', $owner_id);
            })
            ->whereIn('combo_sale.sale_id', $ids)
            ->selectRaw("2 as orden, 'combo' as tipo, combo_sale.id as id, combo_sale.sale_id as venta_id, combo_sale.combo_id as item_id, NULL as codigo, NULL as nombre_del_renglon")
            ->addSelect(['combos.name as nombre_actual', 'combo_sale.amount as cantidad'])
            ->selectRaw('0 as devuelto')
            ->addSelect('combo_sale.price as precio')
            ->selectRaw('0 as descuento')
            ->addSelect('combo_sale.cost as costo');

        $promociones = DB::table('promocion_vinoteca_sale')
            ->leftJoin('promocion_vinotecas', function ($join) use ($owner_id) {
                $join->on('promocion_vinotecas.id', '=', 'promocion_vinoteca_sale.promocion_vinoteca_id')->where('promocion_vinotecas.user_id', '=', $owner_id);
            })
            ->whereIn('promocion_vinoteca_sale.sale_id', $ids)
            ->selectRaw("3 as orden, 'promocion' as tipo, promocion_vinoteca_sale.id as id, promocion_vinoteca_sale.sale_id as venta_id, promocion_vinoteca_sale.promocion_vinoteca_id as item_id, NULL as codigo, NULL as nombre_del_renglon")
            ->addSelect(['promocion_vinotecas.name as nombre_actual', 'promocion_vinoteca_sale.amount as cantidad'])
            ->selectRaw('0 as devuelto')
            ->addSelect('promocion_vinoteca_sale.price as precio')
            ->selectRaw('0 as descuento, NULL as costo');

        $renglones = $articulos->unionAll($servicios)->unionAll($combos)->unionAll($promociones)->get();

        // Orden dentro de cada venta: por tipo (articulo, servicio, combo, promocion) y despues por id.
        $renglones = $renglones->sort(function ($a, $b) {
            if ($a->venta_id != $b->venta_id) {
                return $a->venta_id < $b->venta_id ? -1 : 1;
            }

            if ($a->orden != $b->orden) {
                return $a->orden < $b->orden ? -1 : 1;
            }

            return $a->id < $b->id ? -1 : 1;
        });

        $filas_por_documento = [];

        foreach ($renglones as $r) {
            $nombre = !is_null($r->nombre_del_renglon) && $r->nombre_del_renglon !== '' ? $r->nombre_del_renglon : $r->nombre_actual;

            $filas_por_documento[$r->venta_id][] = $this->line($r->tipo, $r->tipo . '-' . $r->id, $cabeceras[$r->venta_id], $r->item_id, $r->codigo, $nombre, $r->cantidad, $r->devuelto, $r->precio, $r->descuento, $r->costo);
        }

        return $this->cut_by_document($ventas, $filas_por_documento, $limit);
    }

    /**
     * Arma una fila del dataset.
     *
     * @param string $tipo
     * @param string $renglon_id
     * @param object $venta  Cabecera (fecha y cliente).
     * @param int $item_id
     * @param string|null $codigo
     * @param string|null $nombre
     * @param mixed $cantidad
     * @param mixed $devuelto
     * @param mixed $precio
     * @param mixed $descuento
     * @param mixed $costo
     * @return array
     */
    protected function line($tipo, $renglon_id, $venta, $item_id, $codigo, $nombre, $cantidad, $devuelto, $precio, $descuento, $costo)
    {
        $descuento = $this->number($descuento);

        return [
            'renglon_id'           => $renglon_id,
            'venta_id'             => $venta->id,
            'fecha'                => $venta->fecha,
            'cliente_id'           => $venta->cliente_id,
            'tipo'                 => $tipo,
            'item_id'              => $item_id,
            'codigo'               => $codigo,
            'nombre'               => $nombre,
            'cantidad'             => $cantidad,
            'devuelto'             => $this->number($devuelto),
            'precio_unitario'      => $precio,
            'descuento_porcentaje' => $descuento,
            'costo_unitario'       => $costo,
            'importe'              => round($this->number($cantidad) * $this->number($precio) * (1 - $descuento / 100), 2),
        ];
    }
}
