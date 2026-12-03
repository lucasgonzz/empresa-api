<?php

namespace App\Http\Controllers\Helpers\lotes;

use Illuminate\Support\Facades\DB;

/**
 * Reparto FEFO (primero vence, primero sale) de una cantidad entre los lotes de un articulo en un
 * deposito. Mision lotes-formulas-remitos, sub-bloque a1.
 *
 * Es calculo de lectura: no escribe nada. Lo usan el motor de stock (LoteStockHelper, que lo llama
 * ya dentro de su transaccion y con candado) y el endpoint de vista previa `article-lots/fefo`.
 *
 * Orden de consumo:
 *  1. El lote "Sin identificar" primero (es stock anterior a la activacion: agotarlo deja el
 *     articulo 100% por lote).
 *  2. Despues por fecha de vencimiento ascendente.
 *  3. Los lotes sin vencimiento al final.
 *  4. A igualdad, por id (el mas viejo primero).
 * Solo cuentan los lotes con saldo positivo en ese deposito.
 */
class LoteFefoHelper
{
    /**
     * Propone como repartir `$amount` entre los lotes del articulo en el deposito.
     *
     * @param int $article_id  Articulo.
     * @param int|null $address_id  Deposito; null = stock global.
     * @param float $amount  Cantidad positiva a repartir.
     * @param bool $bloquear  true = `lockForUpdate` sobre las filas leidas (solo dentro de una transaccion).
     * @return array  ['partes' => [['article_lot_id' => int, 'amount' => float], ...] en orden de consumo,
     *                 'faltante' => float lo que los lotes no alcanzaron a cubrir].
     */
    public static function proponer($article_id, $address_id, $amount, $bloquear = false)
    {
        // Lo que todavia falta cubrir (se redondea a 2 decimales: la precision de las tablas).
        $restante = round((float) $amount, 2);

        // Reparto resultante, en orden de consumo.
        $partes = [];

        if ($restante <= 0) {
            return ['partes' => $partes, 'faltante' => 0.0];
        }

        $consulta = DB::table('article_lot_address')
            ->join('article_lots', 'article_lots.id', '=', 'article_lot_address.article_lot_id')
            ->where('article_lots.article_id', $article_id)
            ->where('article_lot_address.amount', '>', 0);

        if (is_null($address_id)) {
            $consulta->whereNull('article_lot_address.address_id');
        } else {
            $consulta->where('article_lot_address.address_id', $address_id);
        }

        $consulta
            ->orderBy('article_lots.is_unidentified', 'desc')
            ->orderByRaw('article_lots.expiration_date IS NULL')
            ->orderBy('article_lots.expiration_date')
            ->orderBy('article_lots.id')
            ->select('article_lots.id as article_lot_id', 'article_lot_address.amount as saldo');

        if ($bloquear) {
            $consulta->lockForUpdate();
        }

        foreach ($consulta->get() as $fila) {

            if ($restante <= 0) {
                break;
            }

            // Se toma lo que tiene el lote o lo que falta, lo que sea menor.
            $tomado = min((float) $fila->saldo, $restante);

            $partes[] = [
                'article_lot_id' => (int) $fila->article_lot_id,
                'amount'         => round($tomado, 2),
            ];

            $restante = round($restante - $tomado, 2);
        }

        return ['partes' => $partes, 'faltante' => max(0.0, $restante)];
    }
}
