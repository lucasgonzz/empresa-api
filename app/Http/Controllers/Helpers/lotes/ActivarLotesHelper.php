<?php

namespace App\Http\Controllers\Helpers\lotes;

use App\Models\Article;
use Illuminate\Support\Facades\DB;

/**
 * Prende y apaga "Controla lotes y vencimientos" en un articulo (mision lotes-formulas-remitos, a1).
 *
 * Prender es una operacion propia (no pasa por el formulario generico del articulo) para que la
 * creacion del lote "Sin identificar" con el stock actual no dependa de ningun observer.
 */
class ActivarLotesHelper
{
    /** Mensaje que recibe el usuario cuando el articulo tiene variantes. */
    const MENSAJE_CON_VARIANTES = 'Los artículos con variantes todavía no pueden llevar lotes';

    /**
     * Prende o apaga los lotes de un articulo.
     *
     * @param \App\Models\Article $article
     * @param bool $activar  true = prender, false = apagar.
     * @param int $user_id  Dueño (para el lote "Sin identificar" nuevo).
     * @return array  ['status' => int HTTP, 'body' => array respuesta].
     */
    public static function cambiar($article, $activar, $user_id)
    {
        if (!$activar) {

            // Apagar: los lotes quedan; al volver a prender, la diferencia la concilia el comando nocturno.
            Article::where('id', $article->id)->update(['usa_lotes' => 0]);

            return ['status' => 200, 'body' => ['model' => Article::find($article->id)]];
        }

        if ($article->article_variants()->count() > 0) {
            return ['status' => 422, 'body' => ['message' => self::MENSAJE_CON_VARIANTES]];
        }

        DB::transaction(function () use ($article, $user_id) {
            self::prender($article, $user_id);
        });

        return ['status' => 200, 'body' => ['model' => Article::find($article->id)]];
    }

    /**
     * Prende los lotes: marca el articulo y vuelca su stock actual de cada deposito en el lote
     * "Sin identificar". Idempotente: un deposito que ya tiene fila en "Sin identificar" no se
     * vuelve a sembrar.
     *
     * @param \App\Models\Article $article
     * @param int $user_id
     * @return void
     */
    protected static function prender($article, $user_id)
    {
        // Candado sobre el articulo: dos activaciones simultaneas no crean dos "Sin identificar".
        Article::where('id', $article->id)->lockForUpdate()->first();

        Article::where('id', $article->id)->update(['usa_lotes' => 1]);

        // Saldos actuales a sembrar: [address_id|null => cantidad].
        $saldos = [];

        $depositos = DB::table('address_article')->where('article_id', $article->id)->get();

        foreach ($depositos as $deposito) {
            $saldos[(int) $deposito->address_id] = (float) $deposito->amount;
        }

        // Sin depositos el articulo lleva stock global: va al saldo de address null.
        $es_global = count($depositos) == 0;

        if ($es_global) {
            $stock_global = (float) DB::table('articles')->where('id', $article->id)->value('stock');
            $saldos = [0 => $stock_global];
        }

        $sin_identificar_id = null;

        foreach ($saldos as $address_id => $cantidad) {

            if (round($cantidad, 2) == 0) {
                continue;
            }

            $deposito_id = $es_global ? null : $address_id;

            if (is_null($sin_identificar_id)) {
                $sin_identificar_id = LoteStockHelper::sin_identificar_id($article, $user_id);
            }

            $consulta = DB::table('article_lot_address')->where('article_lot_id', $sin_identificar_id);

            if (is_null($deposito_id)) {
                $consulta->whereNull('address_id');
            } else {
                $consulta->where('address_id', $deposito_id);
            }

            // Ya sembrado en una activacion anterior: no se repite.
            if ($consulta->exists()) {
                continue;
            }

            LoteStockHelper::sumar_saldo($sin_identificar_id, $deposito_id, $cantidad);

            LoteStockHelper::registrar_firma(
                null,
                $deposito_id,
                [['article_lot_id' => $sin_identificar_id, 'amount' => round($cantidad, 2)]],
                'activacion'
            );
        }

        // Un articulo sin stock tambien lleva su lote "Sin identificar" (recibe faltantes y reversas).
        if (is_null($sin_identificar_id)) {
            LoteStockHelper::sin_identificar_id($article, $user_id);
        }
    }
}
