<?php

namespace App\Http\Controllers\Helpers\providerOrder;

use App\Http\Controllers\Stock\StockMovementController;
use App\Models\ConceptoStockMovement;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Misión stock-compras-y-reset-filtrados: «Sobrescribir stock de los negativos» en el renglón de la compra.
 *
 * Si se compran 4 unidades de un artículo que tiene -2 de stock, hoy queda en 2. Con la casilla del renglón
 * tildada tiene que quedar en 4 (lo recibido). Se resuelve con un SEGUNDO movimiento de stock, de concepto
 * propio ("Reemplazo de stock negativo"), que suma lo que falta (+2) justo después del movimiento normal de la
 * compra (+4). El movimiento de la compra queda idéntico al de siempre (lotes, historial de proveedor y
 * devoluciones lo leen así) y el reemplazo queda aislado y nombrado en el libro de movimientos.
 *
 * Reversión: sale del LIBRO (la suma neta de los movimientos de reemplazo de la compra y el artículo), no de
 * una columna aparte. Se deshace al borrar la compra y al destildar la casilla en una edición.
 *
 * Reglas:
 *  - Sólo un ingreso (el movimiento de la compra suma) y sólo si el stock ANTES de ese movimiento, en el ámbito
 *    que recibió (el depósito de la compra si reparte; el global si no), era negativo.
 *  - Los artículos con lotes quedan fuera (el motor de lotes repartiría un ingreso sin lote).
 *  - Sólo la primera recepción que encuentra negativo reemplaza: si el libro ya tiene un reemplazo neto positivo
 *    de ESTA compra y ESTE artículo, las siguientes suman normal.
 *  - Si falta el concepto en la base, no reemplaza (suma normal y deja un warning): nunca un movimiento sin concepto.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni atributos.
 */
class NegativeStockReplacementHelper
{
    /**
     * Nombre exacto del concepto de stock del reemplazo y de su reverso.
     */
    const CONCEPT_NAME = 'Reemplazo de stock negativo';

    /**
     * Si corresponde, agrega el movimiento que lleva el stock negativo a lo recibido. Se llama justo después de
     * crear el movimiento de ingreso de la compra.
     *
     * @param \App\Models\ProviderOrder $provider_order Compra que recibe.
     * @param \App\Models\Article $article Artículo del renglón.
     * @param array $new_article Renglón del payload (con su `pivot`).
     * @param \App\Models\StockMovement|null $movement Movimiento de la compra recién creado (null si no se creó).
     * @return \App\Models\StockMovement|null El movimiento de reemplazo, o null si no correspondía.
     */
    public static function replace_if_applies($provider_order, $article, $new_article, $movement)
    {
        // Casilla del renglón: sin ella (o sin ingreso) no se hace ninguna consulta.
        $is_checked = isset($new_article['pivot']['overwrite_negative_stock'])
            && filter_var($new_article['pivot']['overwrite_negative_stock'], FILTER_VALIDATE_BOOLEAN);

        if (!$is_checked || is_null($movement) || (float) $movement->amount <= 0 || $article->usa_lotes == 1) {
            return null;
        }

        $concept = ConceptoStockMovement::where('name', self::CONCEPT_NAME)->first();

        if (is_null($concept)) {
            Log::warning('NegativeStockReplacementHelper: no existe el concepto "' . self::CONCEPT_NAME . '", la compra ' . $provider_order->id . ' suma normal. Correr ConceptoStockMovementReemplazoNegativoSeeder.');
            return null;
        }

        // Sólo la primera recepción que encuentra negativo: si el libro ya tiene un reemplazo vigente, suma normal.
        if (self::net_of_replacements($provider_order->id, $article->id, $concept->id) > 0) {
            return null;
        }

        // Stock que había en el ámbito que recibió ANTES del movimiento de la compra.
        $previous_stock = self::stock_before_movement($movement);

        if (is_null($previous_stock) || $previous_stock >= 0) {
            return null;
        }

        $data = [
            'model_id'                     => $article->id,
            // Lo que falta para llegar a lo recibido: -(-2) = +2. Ya está en unidades de stock.
            'amount'                       => -$previous_stock,
            'sin_unidades_individuales'    => true,
            'provider_order_id'            => $provider_order->id,
            'concepto_stock_movement_name' => self::CONCEPT_NAME,
            'observations'                 => 'Compra N° ' . $provider_order->num . ': se reemplazó un stock negativo de ' . $previous_stock,
            'not_save_provider'            => true,
        ];

        // Mismo depósito que recibió la compra (si recibió en uno).
        if (!is_null($movement->to_address_id)) {
            $data['to_address_id'] = $movement->to_address_id;
        }

        return (new StockMovementController())->crear($data);
    }

    /**
     * Deshace los reemplazos vigentes de una compra: por cada artículo (y depósito) con reemplazo neto positivo
     * deja un movimiento de signo contrario. Sirve para el borrado de la compra (todos los artículos) y para
     * destildar la casilla en una edición (un artículo). Sin reemplazos en el libro: una sola consulta y nada más.
     *
     * @param \App\Models\ProviderOrder $provider_order Compra a la que pertenecen los reemplazos.
     * @param int|null $article_id Limita a un artículo; null = todos los de la compra.
     * @return int Cantidad de movimientos de reverso creados.
     */
    public static function undo($provider_order, $article_id = null)
    {
        $concept_id = ConceptoStockMovement::where('name', self::CONCEPT_NAME)->value('id');

        if (is_null($concept_id)) {
            return 0;
        }

        $query = StockMovement::where('provider_order_id', $provider_order->id)
            ->where('concepto_stock_movement_id', $concept_id);

        if (!is_null($article_id)) {
            $query->where('article_id', $article_id);
        }

        // Neto por artículo y depósito: el reverso respeta el ámbito donde se hizo el reemplazo.
        $rows = $query->select('article_id', 'to_address_id', DB::raw('SUM(amount) as net_amount'))
            ->groupBy('article_id', 'to_address_id')
            ->get();

        $created = 0;

        $stock_movement_controller = new StockMovementController();

        foreach ($rows as $row) {

            $net_amount = (float) $row->net_amount;

            if ($net_amount <= 0) {
                continue;
            }

            $data = [
                'model_id'                     => $row->article_id,
                'amount'                       => -$net_amount,
                'sin_unidades_individuales'    => true,
                'provider_order_id'            => $provider_order->id,
                'concepto_stock_movement_name' => self::CONCEPT_NAME,
                'observations'                 => 'Compra N° ' . $provider_order->num . ': se deshizo el reemplazo de un stock negativo de ' . (-$net_amount),
                'not_save_provider'            => true,
            ];

            if (!is_null($row->to_address_id)) {
                $data['to_address_id'] = $row->to_address_id;
            }

            $stock_movement_controller->crear($data);

            $created++;
        }

        return $created;
    }

    /**
     * Suma neta de los movimientos de reemplazo de una compra y un artículo (reemplazos menos reversos).
     *
     * @param int $provider_order_id
     * @param int $article_id
     * @param int $concept_id Id del concepto "Reemplazo de stock negativo".
     * @return float
     */
    protected static function net_of_replacements($provider_order_id, $article_id, $concept_id)
    {
        return (float) StockMovement::where('provider_order_id', $provider_order_id)
            ->where('article_id', $article_id)
            ->where('concepto_stock_movement_id', $concept_id)
            ->sum('amount');
    }

    /**
     * Stock del ámbito que recibió, ANTES de aplicar el movimiento. Se lee del propio movimiento (el motor ya
     * resolvió depósito, red de la principal y materialización): si recibió en un depósito y la foto de depósitos
     * lo trae, su `anterior`; si no, el stock global anterior.
     *
     * @param \App\Models\StockMovement $movement Movimiento de ingreso de la compra.
     * @return float|null null si el movimiento no guardó el stock anterior.
     */
    protected static function stock_before_movement($movement)
    {
        if (!is_null($movement->to_address_id) && !empty($movement->stock_por_deposito['articulo'])) {

            foreach ($movement->stock_por_deposito['articulo'] as $deposit) {

                if ((int) $deposit['address_id'] === (int) $movement->to_address_id) {
                    return (float) $deposit['anterior'];
                }
            }
        }

        if (is_null($movement->stock_anterior)) {
            return null;
        }

        return (float) $movement->stock_anterior;
    }
}
