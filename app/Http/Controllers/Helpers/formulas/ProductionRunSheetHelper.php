<?php

namespace App\Http\Controllers\Helpers\formulas;

use App\Models\Article;
use App\Models\ProductionBatch;
use App\Models\Recipe;
use Illuminate\Support\Facades\DB;

/**
 * Datos del parte de produccion imprimible de una orden (mision produccion-desde-pedidos, a2b).
 *
 * El parte dice que insumos sacar (en la unidad de la formula y en la de stock/compra), de que lotes
 * (FEFO propuesto si la orden esta planificada; los reales si ya se produjo), que producto y que lote
 * se generan, y para que pedidos. Son datos puros: el PDF los dibuja (`ProductionRunPdf`).
 */
class ProductionRunSheetHelper
{
    /**
     * Parte de una orden.
     *
     * @param \App\Models\ProductionBatch $orden  Orden de produccion (`is_production_run = 1`).
     * @return array  status, run_number, production_date, article_name, amount, lot_code,
     *                expiration_date, inputs, sales (ver el contrato en los tests).
     */
    public static function sheet($orden)
    {
        $user_id = (int) $orden->user_id;

        $producto = Article::find($orden->article_id);

        $producida = (int) $orden->production_batch_status_id === ProductionRunHelper::status_id('closed', $user_id);

        $estado = !is_null($orden->canceled_at) ? 'Anulada' : ($producida ? 'Producida' : 'Planificada');

        $parte = [
            'status'          => $estado,
            'run_number'      => (int) $orden->run_number,
            'production_date' => self::fecha($orden->production_date),
            'article_name'    => is_null($producto) ? '' : $producto->name,
            'amount'          => (float) ($producida ? $orden->obtained_amount : $orden->planned_amount),
            'lot_code'        => (string) $orden->lot_code,
            'expiration_date' => self::fecha($orden->expiration_date),
            'inputs'          => [],
            'sales'           => ProductionPlanHelper::sales_of_run($orden->id, $user_id),
        ];

        if ($producida) {
            $parte['inputs'] = self::inputs_of_done_run($orden);
        } else {
            $parte = self::with_proposed_plan($parte, $orden);
        }

        return $parte;
    }

    /**
     * Partes de todas las ordenes no anuladas del mismo dueño y de la misma fecha de produccion,
     * por numero de orden.
     *
     * @param \App\Models\ProductionBatch $orden  Cualquiera de las ordenes del dia.
     * @return array  Lista de partes (ver `sheet`).
     */
    public static function sheets_of_day($orden)
    {
        $ordenes = ProductionBatch::where('user_id', $orden->user_id)
            ->where('is_production_run', 1)
            ->whereNull('canceled_at')
            ->whereDate('production_date', substr((string) $orden->production_date, 0, 10))
            ->orderBy('run_number')
            ->get();

        $partes = [];

        foreach ($ordenes as $una) {
            $partes[] = self::sheet($una);
        }

        return $partes;
    }

    /**
     * Completa el parte de una orden todavia no producida con lo que propone el plan de a2a (sin
     * candado): lote del producto "(propuesto)", vencimiento e insumos con sus lotes FEFO.
     *
     * @param array $parte  Parte base.
     * @param \App\Models\ProductionBatch $orden
     * @return array  El parte completo.
     */
    protected static function with_proposed_plan($parte, $orden)
    {
        $recipe = Recipe::where('id', $orden->recipe_id)->where('user_id', $orden->user_id)->first();

        if (is_null($recipe)) {
            return $parte;
        }

        $plan = ProductionRunHelper::plan($recipe, [
            'amount'          => $orden->planned_amount,
            'production_date' => substr((string) $orden->production_date, 0, 10),
            'address_id'      => $orden->address_id,
            'to_address_id'   => $orden->to_address_id,
        ], $orden->user_id, false);

        $parte['lot_code'] = $plan['lot_code'].' (propuesto)';
        $parte['expiration_date'] = self::fecha($plan['expiration_date']);

        foreach ($plan['inputs'] as $fila) {

            $lotes = [];

            foreach ($fila['lots'] as $lote) {
                $lotes[] = ['code' => $lote['code'], 'amount' => (float) $lote['amount'], 'expiration_date' => self::fecha($lote['expiration_date'])];
            }

            $parte['inputs'][] = [
                'article_id'     => $fila['article_id'],
                'article_name'   => $fila['article_name'],
                'formula_amount' => round($fila['formula_amount'] * $plan['tandas'], 4),
                'formula_unit'   => $fila['formula_unit'],
                'stock_amount'   => (float) $fila['amount'],
                'stock_unit'     => $fila['stock_unit'],
                'lots'           => $lotes,
                'shortage'       => (float) $fila['shortage'],
            ];
        }

        return $parte;
    }

    /**
     * Insumos de una orden ya producida: lo que consumio, con los lotes de la firma real.
     *
     * @param \App\Models\ProductionBatch $orden
     * @return array
     */
    protected static function inputs_of_done_run($orden)
    {
        $tandas = (float) $orden->batch_count;

        $filas = [];

        foreach ($orden->inputs()->orderBy('id')->get() as $insumo) {

            $article = Article::find($insumo->article_id);

            $unidad = is_null($article) ? null : DB::table('unidad_medidas')->where('id', $article->unidad_medida_id)->first();

            $lotes = [];

            if (!is_null($insumo->stock_movement_id)) {

                $firma = DB::table('stock_movement_lots as sml')
                    ->join('article_lots as lote', 'lote.id', '=', 'sml.article_lot_id')
                    ->where('sml.stock_movement_id', $insumo->stock_movement_id)
                    ->where('sml.amount', '<', 0)
                    ->orderBy('sml.id')
                    ->select('lote.code', 'lote.expiration_date', 'sml.amount')
                    ->get();

                foreach ($firma as $parte) {
                    $lotes[] = ['code' => $parte->code, 'amount' => abs((float) $parte->amount), 'expiration_date' => self::fecha($parte->expiration_date)];
                }
            }

            $filas[] = [
                'article_id'     => (int) $insumo->article_id,
                'article_name'   => is_null($article) ? '' : $article->name,
                'formula_amount' => round((float) $insumo->formula_amount * ($tandas > 0 ? $tandas : 1), 4),
                'formula_unit'   => $insumo->formula_unit,
                'stock_amount'   => (float) $insumo->amount,
                'stock_unit'     => is_null($article) ? '' : FormulaUnitHelper::etiqueta_de_stock($unidad, $article->medida),
                'lots'           => $lotes,
                'shortage'       => 0.0,
            ];
        }

        return $filas;
    }

    /**
     * Fecha 'Y-m-d' (o datetime) como 'd/m/Y'; vacio si no hay.
     *
     * @param string|null $fecha
     * @return string
     */
    protected static function fecha($fecha)
    {
        if (empty($fecha)) {
            return '';
        }

        return date('d/m/Y', strtotime(substr((string) $fecha, 0, 10)));
    }
}
