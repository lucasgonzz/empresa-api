<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use Illuminate\Support\Facades\DB;

/**
 * Dataset `produccion`: una orden de produccion (lote de produccion) por fila, con cantidades y costos.
 */
class ProductionDataset extends BaseDataset
{
    public function slug()
    {
        return 'produccion';
    }

    public function name()
    {
        return 'Producción';
    }

    public function description()
    {
        return 'Una fila por orden de producción: artículo, receta, estado, cantidad planificada y obtenida, lote, vencimiento y costos de materiales, total y unitario.';
    }

    public function date_column()
    {
        return 'fecha_produccion';
    }

    public function required_extension()
    {
        return null;
    }

    public function columns()
    {
        return [
            $this->col('orden_id', 'entero', 'Identificador de la orden.'),
            $this->col('numero', 'entero', 'Número de la corrida de producción.'),
            $this->col('es_orden_de_produccion', 'booleano', '1 si es una orden de producción con fórmula, 0 si es un lote simple.'),
            $this->col('fecha_produccion', 'fecha', 'Fecha de producción.'),
            $this->col('articulo_id', 'entero', 'Identificador del artículo producido.'),
            $this->col('articulo', 'texto', 'Nombre del artículo producido.'),
            $this->col('receta_id', 'entero', 'Identificador de la receta usada.'),
            $this->col('estado_id', 'entero', 'Identificador del estado de la orden.'),
            $this->col('estado', 'texto', 'Nombre del estado de la orden.'),
            $this->col('cantidad_planificada', 'cantidad', 'Cantidad que se planificó producir.'),
            $this->col('cantidad_obtenida', 'cantidad', 'Cantidad realmente obtenida.'),
            $this->col('lote', 'texto', 'Código del lote producido.'),
            $this->col('vencimiento', 'fecha', 'Fecha de vencimiento del lote producido.'),
            $this->col('costo_materiales', 'importe', 'Costo de los materiales usados.'),
            $this->col('costo_total', 'importe', 'Costo total de la orden.'),
            $this->col('costo_unitario', 'importe', 'Costo por unidad obtenida.'),
            $this->col('deposito_id', 'entero', 'Identificador del depósito de destino.'),
            $this->col('cancelada_at', 'fecha', 'Fecha en que se canceló la orden (vacío si no se canceló).'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $owner_id = (int) $owner_id;

        $query = DB::table('production_batches')
            ->leftJoin('articles', function ($join) use ($owner_id) {
                $join->on('articles.id', '=', 'production_batches.article_id')->where('articles.user_id', '=', $owner_id);
            })
            // Los estados son un CATALOGO que se siembra con un usuario del sistema y se busca por slug: no llevan el
            // `user_id` del dueño de la orden, asi que no se exige. Solo se lee su nombre (no es un dato del negocio).
            ->leftJoin('production_batch_statuses', 'production_batch_statuses.id', '=', 'production_batches.production_batch_status_id')
            ->where('production_batches.user_id', $owner_id)
            ->where('production_batches.id', '>', (int) $cursor);

        // Se filtra por la `fecha_produccion` que eligio el usuario y, si la orden no la tiene, por la de su alta.
        $this->apply_dates($query, DB::raw('COALESCE(production_batches.production_date, production_batches.created_at)'), $filters);

        $registros = $query->orderBy('production_batches.id')->limit($limit + 1)->get([
            'production_batches.id as id', 'production_batches.run_number as numero',
            'production_batches.is_production_run as es_orden_de_produccion', 'production_batches.production_date as fecha_produccion',
            'production_batches.article_id as articulo_id', 'articles.name as articulo', 'production_batches.recipe_id as receta_id',
            'production_batches.production_batch_status_id as estado_id', 'production_batch_statuses.name as estado',
            'production_batches.planned_amount as cantidad_planificada', 'production_batches.obtained_amount as cantidad_obtenida',
            'production_batches.lot_code as lote', 'production_batches.expiration_date as vencimiento',
            'production_batches.materials_cost as costo_materiales', 'production_batches.total_cost as costo_total',
            'production_batches.unit_cost as costo_unitario', 'production_batches.address_id as deposito_id',
            'production_batches.canceled_at as cancelada_at',
        ])->all();

        list($incluidos, $siguiente) = $this->cut_by_id($registros, $limit);

        $filas = [];

        foreach ($incluidos as $r) {
            $filas[] = [
                'orden_id'               => $r->id,
                'numero'                 => $r->numero,
                'es_orden_de_produccion' => $r->es_orden_de_produccion,
                'fecha_produccion'       => $r->fecha_produccion,
                'articulo_id'            => $r->articulo_id,
                'articulo'               => $r->articulo,
                'receta_id'              => $r->receta_id,
                'estado_id'              => $r->estado_id,
                'estado'                 => $r->estado,
                'cantidad_planificada'   => $r->cantidad_planificada,
                'cantidad_obtenida'      => $r->cantidad_obtenida,
                'lote'                   => $r->lote,
                'vencimiento'            => $r->vencimiento,
                'costo_materiales'       => $r->costo_materiales,
                'costo_total'            => $r->costo_total,
                'costo_unitario'         => $r->costo_unitario,
                'deposito_id'            => $r->deposito_id,
                'cancelada_at'           => $r->cancelada_at,
            ];
        }

        return ['rows' => $filas, 'next' => $siguiente];
    }
}
