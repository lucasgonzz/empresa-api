<?php

namespace App\Http\Controllers\Helpers\lotes;

use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Article;
use App\Models\ArticleLot;
use App\Models\ConceptoStockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Baja de un lote (vencido, danado, descartado): saca todo su saldo del stock con un movimiento de
 * concepto "Baja de lote" por deposito (mision lotes-formulas-remitos, a1).
 *
 * Pasa por el motor de stock (`StockMovementController::crear`), asi el stock del articulo, el
 * libro de movimientos y la firma por lote quedan coherentes. Idempotente: el lote se bloquea y,
 * con saldo 0, una segunda llamada no mueve nada.
 */
class BajaDeLoteHelper
{
    /** Concepto de stock de las bajas de lote. */
    const CONCEPTO = 'Baja de lote';

    /**
     * Da de baja el saldo de un lote.
     *
     * @param int $lote_id
     * @param int|null $address_id  Deposito a dar de baja; null = todos los depositos con saldo.
     * @param string|null $observations  Motivo (por ejemplo "Vencido").
     * @param int $user_id  Dueño.
     * @return array  ['status' => int, 'body' => array].
     */
    public static function dar_de_baja($lote_id, $address_id, $observations, $user_id)
    {
        // Cantidad de movimientos generados.
        $movimientos = 0;

        $resultado = DB::transaction(function () use ($lote_id, $address_id, $observations, $user_id, &$movimientos) {

            // Candado del lote: dos clics simultaneos se serializan y el segundo ve saldo 0.
            $lote = ArticleLot::where('id', $lote_id)->where('user_id', $user_id)->lockForUpdate()->first();

            if (is_null($lote)) {
                return ['status' => 404, 'body' => ['message' => 'No encontramos el lote']];
            }

            $article = Article::find($lote->article_id);

            if (is_null($article) || !$article->usa_lotes) {
                return ['status' => 422, 'body' => ['message' => 'El artículo ya no controla lotes']];
            }

            // El concepto tiene que existir: sin el, el movimiento quedaria sin concepto.
            if (!ConceptoStockMovement::where('name', self::CONCEPTO)->exists()) {
                ConceptoStockMovement::forceCreate(['name' => self::CONCEPTO]);
            }

            $consulta = DB::table('article_lot_address')
                ->where('article_lot_id', $lote->id)
                ->where('amount', '>', 0)
                ->orderBy('id');

            if (!is_null($address_id) && $address_id !== '') {
                $consulta->where('address_id', $address_id);
            }

            $motor = new StockMovementController();

            foreach ($consulta->get() as $saldo) {

                $cantidad = (float) $saldo->amount;

                $motor->crear([
                    'model_id'                     => $article->id,
                    'amount'                       => -$cantidad,
                    'from_address_id'              => $saldo->address_id,
                    'observations'                 => $observations,
                    'concepto_stock_movement_name' => self::CONCEPTO,
                    'lots'                         => [['article_lot_id' => $lote->id, 'amount' => $cantidad]],
                ]);

                $movimientos++;
            }

            return ['status' => 200, 'body' => ['movimientos' => 0]];
        });

        if ($resultado['status'] == 200) {
            $resultado['body']['movimientos'] = $movimientos;
        }

        return $resultado;
    }
}
