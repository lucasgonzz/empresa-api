<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dataset `lotes` (requiere la extension `lotes_vencimientos`): una fila por lote y deposito, con los dias que
 * faltan para que venza (negativo si ya vencio). El filtro de fechas es por la fecha de VENCIMIENTO.
 *
 * Se pagina por LOTE completo.
 */
class LotsDataset extends BaseDataset
{
    public function slug()
    {
        return 'lotes';
    }

    public function name()
    {
        return 'Lotes y vencimientos';
    }

    public function description()
    {
        return 'Una fila por lote y depósito con la cantidad, el costo, la fecha de vencimiento y los días que faltan para vencer. Requiere la extensión de lotes y vencimientos.';
    }

    public function date_column()
    {
        return 'vencimiento';
    }

    public function required_extension()
    {
        return 'lotes_vencimientos';
    }

    public function columns()
    {
        return [
            $this->col('fila_id', 'texto', 'Identificador de la fila: lote y depósito (lote-deposito).'),
            $this->col('lote_id', 'entero', 'Identificador del lote.'),
            $this->col('articulo_id', 'entero', 'Identificador del artículo.'),
            $this->col('codigo_articulo', 'texto', 'Código de barras del artículo.'),
            $this->col('articulo', 'texto', 'Nombre del artículo.'),
            $this->col('lote', 'texto', 'Código del lote.'),
            $this->col('vencimiento', 'fecha', 'Fecha de vencimiento del lote (vacío si no vence).'),
            $this->col('fecha_produccion', 'fecha', 'Fecha de producción del lote.'),
            $this->col('dias_para_vencer', 'entero', 'Días que faltan para que venza, contados desde hoy (negativo si ya venció; vacío si no vence).'),
            $this->col('deposito_id', 'entero', 'Identificador del depósito.'),
            $this->col('deposito', 'texto', 'Nombre del depósito.'),
            $this->col('cantidad', 'cantidad', 'Cantidad del lote en el depósito.'),
            $this->col('costo', 'importe', 'Costo unitario del lote.'),
            $this->col('proveedor_id', 'entero', 'Identificador del proveedor del lote.'),
            $this->col('sin_identificar', 'booleano', '1 si el lote se creó sin identificar (lote genérico), 0 si tiene código propio.'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $owner_id = (int) $owner_id;

        $query = DB::table('article_lots')
            ->leftJoin('articles', function ($join) use ($owner_id) {
                $join->on('articles.id', '=', 'article_lots.article_id')->where('articles.user_id', '=', $owner_id);
            })
            ->where('article_lots.user_id', $owner_id)
            ->where('article_lots.id', '>', (int) $cursor);

        $this->apply_dates($query, 'article_lots.expiration_date', $filters);

        $lotes = $query->orderBy('article_lots.id')->limit($limit + 1)->get([
            'article_lots.id as id', 'article_lots.article_id as articulo_id', 'articles.bar_code as codigo_articulo',
            'articles.name as articulo', 'article_lots.code as lote', 'article_lots.expiration_date as vencimiento',
            'article_lots.production_date as fecha_produccion', 'article_lots.cost as costo',
            'article_lots.provider_id as proveedor_id', 'article_lots.is_unidentified as sin_identificar',
        ])->all();

        if (!count($lotes)) {
            return ['rows' => [], 'next' => null];
        }

        $cabeceras = [];

        foreach ($lotes as $lote) {
            $cabeceras[$lote->id] = $lote;
        }

        $existencias = DB::table('article_lot_address')
            ->leftJoin('addresses', function ($join) use ($owner_id) {
                $join->on('addresses.id', '=', 'article_lot_address.address_id')->where('addresses.user_id', '=', $owner_id);
            })
            ->whereIn('article_lot_address.article_lot_id', array_keys($cabeceras))
            ->orderBy('article_lot_address.id')
            ->get([
                'article_lot_address.article_lot_id as lote_id', 'article_lot_address.address_id as deposito_id',
                'addresses.street as deposito', 'article_lot_address.amount as cantidad',
            ]);

        $hoy = Carbon::today();

        $filas_por_documento = [];

        foreach ($existencias as $e) {
            $l = $cabeceras[$e->lote_id];

            $dias = is_null($l->vencimiento) ? null : (int) $hoy->diffInDays(Carbon::parse($l->vencimiento)->startOfDay(), false);

            $filas_por_documento[$e->lote_id][] = [
                'fila_id'          => $l->id . '-' . $e->deposito_id,
                'lote_id'          => $l->id,
                'articulo_id'      => $l->articulo_id,
                'codigo_articulo'  => $l->codigo_articulo,
                'articulo'         => $l->articulo,
                'lote'             => $l->lote,
                'vencimiento'      => $l->vencimiento,
                'fecha_produccion' => $l->fecha_produccion,
                'dias_para_vencer' => $dias,
                'deposito_id'      => $e->deposito_id,
                'deposito'         => $e->deposito,
                'cantidad'         => $e->cantidad,
                'costo'            => $l->costo,
                'proveedor_id'     => $l->proveedor_id,
                'sin_identificar'  => $l->sin_identificar,
            ];
        }

        return $this->cut_by_document($lotes, $filas_por_documento, $limit);
    }
}
