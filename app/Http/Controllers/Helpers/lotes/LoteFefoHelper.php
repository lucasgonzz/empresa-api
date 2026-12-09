<?php

namespace App\Http\Controllers\Helpers\lotes;

use App\Models\Address;
use App\Models\ArticleLot;
use Carbon\Carbon;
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

    /**
     * Listado paginado de lotes con sus saldos (consulta de lectura de la pantalla "Lotes y
     * vencimientos").
     *
     * Filtros del request: `estado` = vencidos | por_vencer_7 | por_vencer_30 | todos (default
     * todos), `article_id`, `address_id`, `con_saldo` (default 1: solo lotes con saldo distinto de
     * 0; con 0 aparecen tambien los vacios), `per_page` (default 50).
     *
     * @param \Illuminate\Http\Request $request
     * @param int $user_id  Dueño.
     * @return \Illuminate\Pagination\LengthAwarePaginator  Cada lote con `article`, `balances`,
     *         `saldo_total` y `dias_para_vencer` (null sin vencimiento; negativo = ya vencio).
     */
    public static function listar($request, $user_id)
    {
        // Hoy, sin hora (en test queda fijo con Carbon::setTestNow).
        $hoy = Carbon::today();

        $estado = $request->input('estado', 'todos');

        // Si se filtra por deposito, el saldo que cuenta es el de ese deposito.
        $address_id = $request->input('address_id');
        $filtra_deposito = !is_null($address_id) && $address_id !== '' && $address_id != 0;

        $consulta = ArticleLot::where('article_lots.user_id', $user_id)->with('article:id,name,bar_code,provider_code', 'balances');

        if ($request->filled('article_id')) {
            $consulta->where('article_lots.article_id', $request->input('article_id'));
        }

        if ($estado == 'vencidos') {
            $consulta->whereDate('article_lots.expiration_date', '<', $hoy->toDateString());
        } elseif ($estado == 'por_vencer_7') {
            $consulta->whereDate('article_lots.expiration_date', '>=', $hoy->toDateString())
                ->whereDate('article_lots.expiration_date', '<=', $hoy->copy()->addDays(7)->toDateString());
        } elseif ($estado == 'por_vencer_30') {
            $consulta->whereDate('article_lots.expiration_date', '>=', $hoy->toDateString())
                ->whereDate('article_lots.expiration_date', '<=', $hoy->copy()->addDays(30)->toDateString());
        }

        $con_saldo = (string) $request->input('con_saldo', '1') !== '0';

        if ($con_saldo || $filtra_deposito) {

            $consulta->whereIn('article_lots.id', function ($subconsulta) use ($address_id, $filtra_deposito, $con_saldo) {

                $subconsulta->select('article_lot_address.article_lot_id')->from('article_lot_address');

                if ($filtra_deposito) {
                    $subconsulta->where('article_lot_address.address_id', $address_id);
                }

                if ($con_saldo) {
                    $subconsulta->where('article_lot_address.amount', '<>', 0);
                }
            });
        }

        $consulta
            ->orderByRaw('article_lots.expiration_date IS NULL')
            ->orderBy('article_lots.expiration_date')
            ->orderBy('article_lots.id');

        $lotes = $consulta->paginate((int) $request->input('per_page', 50));

        // Nombres de deposito ya leidos.
        $nombres = [];

        // Campos calculados de cada lote de la pagina.
        foreach ($lotes->items() as $lote) {

            $saldo_total = 0;

            foreach ($lote->balances as $saldo) {
                if (!$filtra_deposito || $saldo->address_id == $address_id) {
                    $saldo_total += (float) $saldo->amount;
                }
            }

            $lote->saldo_total = round($saldo_total, 2);

            // Campos planos que lee la SPA: nombre del articulo y saldos por deposito con su nombre.
            $lote->article_name = is_null($lote->article) ? null : $lote->article->name;

            $saldos_por_deposito = [];

            foreach ($lote->balances as $saldo) {

                if ($filtra_deposito && $saldo->address_id != $address_id) {
                    continue;
                }

                if (!is_null($saldo->address_id) && !isset($nombres[$saldo->address_id])) {
                    $address = Address::find($saldo->address_id);
                    $nombres[$saldo->address_id] = is_null($address) ? null : $address->street;
                }

                $saldos_por_deposito[] = [
                    'address_id'   => $saldo->address_id,
                    'amount'       => (float) $saldo->amount,
                    'address_name' => is_null($saldo->address_id) ? null : $nombres[$saldo->address_id],
                ];
            }

            $lote->article_lot_addresses = $saldos_por_deposito;

            $lote->dias_para_vencer = is_null($lote->expiration_date)
                ? null
                : $hoy->diffInDays(Carbon::parse($lote->expiration_date)->startOfDay(), false);
        }

        return $lotes;
    }
}
