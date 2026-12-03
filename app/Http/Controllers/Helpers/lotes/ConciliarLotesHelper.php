<?php

namespace App\Http\Controllers\Helpers\lotes;

use App\Models\Article;
use Illuminate\Support\Facades\DB;

/**
 * Conciliacion de lotes (mision lotes-formulas-remitos, a1): corrige la diferencia entre el stock
 * de un articulo con lotes y la suma de sus lotes.
 *
 * Hay cuatro escrituras de stock que esquivan el motor (importacion masiva, filas fantasma,
 * DatabaseArticleHelper y el sembrador demo) y dejan el stock del deposito distinto de la suma de
 * lotes. Esta conciliacion nocturna (`lotes:conciliar`) manda la diferencia al lote "Sin
 * identificar" con la firma `motivo = 'conciliacion'`. Idempotente: con el stock ya conciliado no
 * escribe nada.
 */
class ConciliarLotesHelper
{
    /**
     * Concilia todos los articulos con lotes de un dueño.
     *
     * @param int $user_id  Dueño (owner_id null).
     * @return int  Cantidad de ajustes hechos.
     */
    public static function conciliar_dueno($user_id)
    {
        // Ajustes hechos en total.
        $ajustes = 0;

        Article::where('user_id', $user_id)
            ->where('usa_lotes', 1)
            ->chunkById(200, function ($articulos) use (&$ajustes) {

                foreach ($articulos as $articulo) {
                    $ajustes += DB::transaction(function () use ($articulo) {
                        return self::conciliar_articulo($articulo);
                    });
                }
            });

        return $ajustes;
    }

    /**
     * Concilia un articulo con lotes.
     *
     * @param \App\Models\Article $article
     * @return int  Cantidad de ajustes hechos (uno por deposito desfasado).
     */
    public static function conciliar_articulo($article)
    {
        // Stock esperado por deposito: [address_id|0 (global) => cantidad].
        $esperado = [];

        $depositos = DB::table('address_article')->where('article_id', $article->id)->get();

        foreach ($depositos as $deposito) {
            $esperado[(int) $deposito->address_id] = (float) $deposito->amount;
        }

        // Sin depositos, el stock global es `articles.stock` (clave 0 = address null).
        if (count($depositos) == 0) {
            $esperado[0] = (float) DB::table('articles')->where('id', $article->id)->value('stock');
        }

        // Candado y suma actual de los lotes por deposito.
        $filas = DB::table('article_lot_address')
            ->join('article_lots', 'article_lots.id', '=', 'article_lot_address.article_lot_id')
            ->where('article_lots.article_id', $article->id)
            ->lockForUpdate()
            ->select('article_lot_address.address_id', 'article_lot_address.amount')
            ->get();

        // Suma de lotes por deposito.
        $actual = [];

        foreach ($filas as $fila) {
            $clave = is_null($fila->address_id) ? 0 : (int) $fila->address_id;
            $actual[$clave] = (isset($actual[$clave]) ? $actual[$clave] : 0) + (float) $fila->amount;
        }

        // Todos los depositos que aparecen de un lado o del otro.
        $claves = array_unique(array_merge(array_keys($esperado), array_keys($actual)));

        $ajustes = 0;

        foreach ($claves as $clave) {

            $diferencia = round((isset($esperado[$clave]) ? $esperado[$clave] : 0) - (isset($actual[$clave]) ? $actual[$clave] : 0), 2);

            if ($diferencia == 0) {
                continue;
            }

            $address_id = $clave == 0 ? null : $clave;

            $sin_identificar_id = LoteStockHelper::sin_identificar_id($article, $article->user_id);

            LoteStockHelper::sumar_saldo($sin_identificar_id, $address_id, $diferencia);

            LoteStockHelper::registrar_firma(
                null,
                $address_id,
                [['article_lot_id' => $sin_identificar_id, 'amount' => $diferencia]],
                'conciliacion'
            );

            $ajustes++;
        }

        return $ajustes;
    }
}
