<?php

namespace App\Http\Controllers\Helpers\formulas;

use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Article;
use App\Models\ArticleLot;
use App\Models\ProductionBatch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Anulacion de una orden de produccion de un paso (mision formulas-produccion-lotes, a2a).
 *
 * Saca el producto terminado de su lote y devuelve cada insumo a los MISMOS lotes de los que
 * salio (la firma `stock_movement_lots` de su movimiento). Si parte del lote del producto ya se
 * vendio o salio, no deja anular. La orden no se borra: queda en estado Cancelado.
 */
class CancelProductionRunHelper
{
    /**
     * Anula la orden en una transaccion con candado del dueño y de la orden.
     *
     * @param int $orden_id  Id de la orden (`production_batches.id`).
     * @param int $user_id  Dueño.
     * @return \App\Models\ProductionBatch  La orden anulada.
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException  Si la orden no es del dueño.
     * @throws \InvalidArgumentException  Con el texto que ve el usuario (nada se mueve).
     */
    public static function cancel($orden_id, $user_id)
    {
        return DB::transaction(function () use ($orden_id, $user_id) {

            // Candado del dueño y de la orden: dos anulaciones simultaneas se serializan aca.
            User::where('id', $user_id)->lockForUpdate()->first();

            $orden = ProductionBatch::where('id', $orden_id)
                ->where('user_id', $user_id)
                ->where('is_production_run', 1)
                ->lockForUpdate()
                ->firstOrFail();

            if (!is_null($orden->canceled_at)) {
                throw new InvalidArgumentException('La orden ya está anulada.');
            }

            // Orden planificada desde pedidos (estado abierto): todavia no movio stock, solo se marca anulada.
            if ((int) $orden->production_batch_status_id === ProductionRunHelper::status_id('open', $user_id)) {

                $orden->production_batch_status_id = ProductionRunHelper::status_id('canceled', $user_id);
                $orden->canceled_at = now();
                $orden->save();

                return $orden;
            }

            $producto = Article::find($orden->article_id);

            $obtenido = round((float) $orden->obtained_amount, 2);

            // Lote del producto y lo que ya salio de el.
            $lote = $producto->usa_lotes ? ArticleLot::where('production_batch_id', $orden->id)->first() : null;

            if (!is_null($lote)) {

                $saldo = (float) DB::table('article_lot_address')
                    ->where('article_lot_id', $lote->id)
                    ->where('address_id', $orden->to_address_id)
                    ->lockForUpdate()
                    ->sum('amount');

                if ($saldo < $obtenido) {
                    throw new InvalidArgumentException(
                        'No se puede anular: del lote '.$lote->code.' ya salieron '.self::cantidad_corta($obtenido - $saldo).' de '.self::cantidad_corta($obtenido).'.'
                    );
                }

            } elseif ($obtenido > 0) {

                // Producto sin lotes: se compara el stock del deposito de destino contra lo producido.
                $hay = self::stock_del_producto($producto, $orden->to_address_id);

                if ($hay < $obtenido) {
                    throw new InvalidArgumentException(
                        'No se puede anular: del lote '.$orden->lot_code.' ya salieron '.self::cantidad_corta($obtenido - max($hay, 0)).' de '.self::cantidad_corta($obtenido).'.'
                    );
                }
            }

            $motor = new StockMovementController();

            $observacion = 'Anulacion orden de produccion #'.$orden->run_number;

            // 1) El producto terminado sale del lote que creo la orden.
            $salida = [
                'model_id'                     => $producto->id,
                'amount'                       => -$obtenido,
                'concepto_stock_movement_name' => ProductionRunHelper::CONCEPTO_PRODUCTO,
                'observations'                 => $observacion,
            ];

            if (!is_null($orden->to_address_id)) {
                $salida['to_address_id'] = $orden->to_address_id;
            }

            if (!is_null($lote)) {
                $salida['lots'] = [['article_lot_id' => $lote->id, 'amount' => $obtenido]];
            }

            if (is_null($motor->crear($salida))) {
                throw new InvalidArgumentException('No se pudo sacar '.$producto->name.' del depósito elegido.');
            }

            // 2) Cada insumo vuelve a los lotes de los que salio.
            foreach ($orden->inputs()->get() as $insumo) {

                if ((float) $insumo->amount <= 0) {
                    continue;
                }

                $article = Article::find($insumo->article_id);

                $entrada = [
                    'model_id'                     => $article->id,
                    'amount'                       => (float) $insumo->amount,
                    'concepto_stock_movement_name' => ProductionRunHelper::CONCEPTO_INSUMO,
                    'observations'                 => $observacion,
                    'from_address_id'              => $insumo->address_id,
                ];

                if ($article->usa_lotes && !is_null($insumo->stock_movement_id)) {

                    $devolver = self::firma_de_salida($insumo->stock_movement_id);

                    if (!empty($devolver)) {
                        $entrada['lots'] = $devolver;
                    }
                }

                if (is_null($motor->crear($entrada))) {
                    throw new InvalidArgumentException('No se pudo devolver '.$article->name.' al depósito.');
                }
            }

            $orden->production_batch_status_id = ProductionRunHelper::status_id('canceled', $user_id);
            $orden->canceled_at = now();
            $orden->save();

            return $orden;
        });
    }

    /**
     * Stock del producto (sin lotes) en el deposito de destino, leido con candado; si el producto no
     * reparte por depositos, su stock global.
     *
     * @param \App\Models\Article $producto
     * @param int|null $address_id
     * @return float
     */
    protected static function stock_del_producto($producto, $address_id)
    {
        $filas = DB::table('address_article')->where('article_id', $producto->id)->lockForUpdate()->get();

        if ($filas->isEmpty()) {
            return (float) Article::where('id', $producto->id)->lockForUpdate()->value('stock');
        }

        $total = 0.0;

        foreach ($filas as $fila) {
            if ((int) $fila->address_id === (int) $address_id) {
                $total += (float) $fila->amount;
            }
        }

        return $total;
    }

    /**
     * Lotes de los que salio un movimiento de insumo, con la cantidad de cada uno (positiva).
     *
     * @param int $stock_movement_id
     * @return array  [['article_lot_id' => int, 'amount' => float], ...]
     */
    protected static function firma_de_salida($stock_movement_id)
    {
        $partes = [];

        $filas = DB::table('stock_movement_lots')
            ->where('stock_movement_id', $stock_movement_id)
            ->where('amount', '<', 0)
            ->orderBy('id')
            ->get();

        foreach ($filas as $fila) {
            $partes[] = ['article_lot_id' => (int) $fila->article_lot_id, 'amount' => abs((float) $fila->amount)];
        }

        return $partes;
    }

    /**
     * Cantidad para un mensaje: coma decimal y sin ceros de mas ("5", "12", "5,5").
     *
     * @param float $numero
     * @return string
     */
    protected static function cantidad_corta($numero)
    {
        return rtrim(rtrim(number_format((float) $numero, 2, ',', ''), '0'), ',');
    }
}
