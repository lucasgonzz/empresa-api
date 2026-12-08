<?php

namespace App\Http\Controllers\Helpers\unit_transfers;

use App\Http\Controllers\Helpers\address\SucursalVigenteHelper;
use App\Models\Article;
use App\Models\ArticleLot;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Envio de una transferencia entre unidades (mision transferencias-entre-unidades, c2).
 *
 * Enviar saca el stock del deposito de origen (con el lote elegido o por FEFO), deja un renglon por articulo y lote en
 * `deposit_movement_lines` con su costo unitario, numera el remito de salida (correlativo por dueño) y deja la transferencia
 * "en camino". Marca ademas `stock_moved_at` y `recibido_at` para que el "Mover stock" de siempre y el frente viejo del sistema
 * la vean como ya movida y no la trasladen otra vez.
 */
class UnitTransferShippingHelper
{
    /**
     * Envia el total o una parte de un pedido.
     *
     * @param int $owner_id  Dueño del comercio.
     * @param int $user_id  Usuario que envia.
     * @param int $id  Transferencia.
     * @param array $data  notes y articles: [{article_id, article_variant_id, amount, lots: [{article_lot_id, amount}]}].
     * @return \App\Models\DepositMovement
     * @throws \DomainException  Con el texto de la regla incumplida (404 si la transferencia no es del dueño).
     */
    public static function enviar($owner_id, $user_id, $id, $data)
    {
        return DB::transaction(function () use ($owner_id, $user_id, $id, $data) {

            // Candado de la fila: el doble clic espera al primero y ve el estado real.
            $movement = UnitTransferHelper::buscar($owner_id, $id, true);

            if ($movement->transfer_status !== UnitTransferHelper::PEDIDO) {
                throw new \DomainException('Esta transferencia ya se envió.', 422);
            }

            if (!SucursalVigenteHelper::existe_para_stock($movement->from_address_id, $owner_id)) {
                throw new \DomainException('El depósito de origen ya no existe (se eliminó la sucursal). No se puede enviar.', 422);
            }

            $renglones = self::validar($owner_id, $movement, isset($data['articles']) ? $data['articles'] : []);

            foreach ($renglones as $renglon) {

                $lotes = [];

                foreach ($renglon['lots'] as $lote) {
                    $lotes[] = ['article_lot_id' => $lote['article_lot_id'], 'amount' => $lote['amount']];
                }

                $stock_movement = UnitTransferHelper::mover_stock(
                    $movement,
                    $renglon['article_id'],
                    $renglon['article_variant_id'],
                    -$renglon['amount'],
                    $movement->from_address_id,
                    UnitTransferHelper::CONCEPTO_ENVIO,
                    $lotes,
                    'Envío de la transferencia N° '.$movement->num
                );

                self::guardar_renglones($owner_id, $movement, $renglon, $stock_movement);
            }

            $ahora = Carbon::now();

            $movement->transfer_status = UnitTransferHelper::EN_TRANSITO;
            $movement->shipping_note_number = UnitTransferHelper::siguiente_numero($owner_id, 'shipping_note_number');
            $movement->shipping_notes = isset($data['notes']) ? $data['notes'] : null;
            $movement->sent_at = $ahora;
            $movement->sent_user_id = $user_id;
            // Marcas de "stock movido" que comparte el movimiento de siempre y el frente viejo del sistema.
            $movement->stock_moved_at = $ahora;
            $movement->stock_moved_user_id = $user_id;
            $movement->recibido_at = is_null($movement->recibido_at) ? $ahora : $movement->recibido_at;
            $movement->save();

            return $movement;
        });
    }

    /**
     * Valida todo el envio ANTES de mover una sola unidad y lo normaliza.
     *
     * @param int $owner_id
     * @param \App\Models\DepositMovement $movement
     * @param array $articles  Renglones que manda la pantalla.
     * @return array  Lista de {article_id, article_variant_id, amount, lots: [{article_lot_id, amount}]} con amount > 0.
     * @throws \DomainException
     */
    protected static function validar($owner_id, $movement, $articles)
    {
        // Articulos (y variantes) del pedido: clave "articulo:variante".
        $del_pedido = [];

        foreach (DB::table('article_deposit_movement')->where('deposit_movement_id', $movement->id)->get() as $fila) {
            $del_pedido[$fila->article_id.':'.(int) $fila->article_variant_id] = true;
        }

        $renglones = [];

        // Articulos y variantes ya vistos en el envio.
        $vistos = [];

        foreach ((array) $articles as $article) {

            $article_id = isset($article['article_id']) ? (int) $article['article_id'] : 0;
            $variant_id = !empty($article['article_variant_id']) ? (int) $article['article_variant_id'] : null;
            $amount = isset($article['amount']) ? round((float) $article['amount'], 2) : 0;

            // Solo los articulos del pedido (cruzado con el pedido del dueño: un id ajeno no esta ahi).
            if (!isset($del_pedido[$article_id.':'.(int) $variant_id])) {
                throw new \DomainException('«'.UnitTransferHelper::nombre_de_articulo($article_id).'» no está en el pedido.', 422);
            }

            // Un renglon por articulo y variante: repetidos se sumarian a escondidas y esquivarian el control de saldo.
            if (isset($vistos[$article_id.':'.(int) $variant_id])) {
                throw new \DomainException('«'.UnitTransferHelper::nombre_de_articulo($article_id).'» está repetido en el envío: dejá un solo renglón.', 422);
            }

            $vistos[$article_id.':'.(int) $variant_id] = true;

            if ($amount < 0) {
                throw new \DomainException('La cantidad a enviar no puede ser negativa.', 422);
            }

            if ($amount == 0) {
                continue;
            }

            $renglones[] = [
                'article_id'         => $article_id,
                'article_variant_id' => $variant_id,
                'amount'             => $amount,
                'lots'               => self::validar_lotes($owner_id, $article_id, $amount, isset($article['lots']) ? $article['lots'] : []),
            ];
        }

        if (count($renglones) === 0) {
            throw new \DomainException(UnitTransferHelper::MSG_SIN_ARTICULOS, 422);
        }

        // Lotes elegidos a mano: lo pedido por lote (sumando todos los renglones) tiene que estar en el deposito de origen.
        $por_lote = [];

        foreach ($renglones as $renglon) {
            foreach ($renglon['lots'] as $lote) {
                $por_lote[$lote['article_lot_id']] = (isset($por_lote[$lote['article_lot_id']]) ? $por_lote[$lote['article_lot_id']] : 0) + $lote['amount'];
            }
        }

        foreach ($por_lote as $lote_id => $pedido) {
            UnitTransferHelper::exigir_saldo_de_lote($lote_id, $movement->from_address_id, $pedido);
        }

        return $renglones;
    }

    /**
     * Valida los lotes elegidos de un renglon: cada lote es del articulo y del dueño y la suma es lo que se envia.
     *
     * @param int $owner_id
     * @param int $article_id
     * @param float $amount  Cantidad a enviar.
     * @param array $lots  Lista de {article_lot_id, amount}; vacia = FEFO.
     * @return array  Lotes normalizados.
     * @throws \DomainException
     */
    protected static function validar_lotes($owner_id, $article_id, $amount, $lots)
    {
        $normalizados = [];
        $suma = 0;

        foreach ((array) $lots as $lote) {

            $lote_id = isset($lote['article_lot_id']) ? (int) $lote['article_lot_id'] : 0;
            $cantidad = isset($lote['amount']) ? round((float) $lote['amount'], 2) : 0;

            if ($cantidad <= 0) {
                continue;
            }

            // El lote se cruza con el articulo Y con el dueño: un lote de otro comercio no sirve aunque el id exista.
            $existe = ArticleLot::where('id', $lote_id)->where('article_id', $article_id)->where('user_id', $owner_id)->exists();

            if (!$existe) {
                throw new \DomainException('El lote elegido no es de «'.UnitTransferHelper::nombre_de_articulo($article_id).'».', 422);
            }

            $normalizados[] = ['article_lot_id' => $lote_id, 'amount' => $cantidad];
            $suma += $cantidad;
        }

        if (count($normalizados) > 0 && abs($suma - $amount) > 0.001) {
            throw new \DomainException(
                'En «'.UnitTransferHelper::nombre_de_articulo($article_id).'» los lotes suman '.UnitTransferHelper::formatear_cantidad($suma).' y vas a enviar '.UnitTransferHelper::formatear_cantidad($amount).'.',
                422
            );
        }

        return $normalizados;
    }

    /**
     * Guarda los renglones de lo enviado de un articulo: uno por lote que salio (leido de la firma del movimiento de stock, asi
     * el FEFO queda registrado) o uno solo sin lote.
     *
     * @param int $owner_id
     * @param \App\Models\DepositMovement $movement
     * @param array $renglon  Renglon validado.
     * @param \App\Models\StockMovement $stock_movement  Salida que genero el motor.
     * @return void
     */
    protected static function guardar_renglones($owner_id, $movement, $renglon, $stock_movement)
    {
        $lotes = UnitTransferHelper::lotes_de_la_salida($stock_movement->id, $movement->from_address_id);

        $costo_del_articulo = (float) Article::where('id', $renglon['article_id'])->value('cost');

        // Sin firma (articulo sin lotes, o variante) hay un solo renglon sin lote.
        if (count($lotes) === 0) {
            $lotes = [0 => $renglon['amount']];
        }

        foreach ($lotes as $lote_id => $cantidad) {

            $costo = $costo_del_articulo;

            if ($lote_id > 0) {

                $costo_del_lote = ArticleLot::where('id', $lote_id)->value('cost');

                if (!is_null($costo_del_lote)) {
                    $costo = (float) $costo_del_lote;
                }
            }

            DB::table('deposit_movement_lines')->insert([
                'user_id'             => $owner_id,
                'deposit_movement_id' => $movement->id,
                'article_id'          => $renglon['article_id'],
                'article_variant_id'  => $renglon['article_variant_id'],
                'article_lot_id'      => $lote_id > 0 ? $lote_id : null,
                'sent_amount'         => round($cantidad, 2),
                'received_amount'     => null,
                'missing_amount'      => 0,
                'unit_cost'           => $costo,
                'created_at'          => Carbon::now(),
                'updated_at'          => Carbon::now(),
            ]);
        }
    }
}
