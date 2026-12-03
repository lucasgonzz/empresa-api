<?php

namespace App\Http\Controllers\Helpers\lotes;

use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Address;
use App\Models\Article;
use App\Models\User;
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

    /** Mensaje cuando el dueño no tiene ninguna sucursal o depósito donde guardar el stock del artículo. */
    const MENSAJE_SIN_SUCURSAL = 'Para controlar lotes, el artículo necesita una sucursal o depósito donde guardar su stock. Creá una sucursal o un depósito y volvé a intentar.';

    /** Concepto con el que el stock global pasa a la sucursal principal (el mismo que usa MaterializarGlobal). */
    const CONCEPTO_PASE_A_PRINCIPAL = 'Creacion de deposito';

    /** Observación del movimiento que pasa el stock global a la sucursal principal. */
    const OBSERVACION_PASE_A_PRINCIPAL = 'Stock global pasado a la sucursal principal (el artículo pasó a controlar lotes)';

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

        // Mensaje de error de la activacion (null = se prendio bien).
        $error = DB::transaction(function () use ($article, $user_id) {
            return self::prender($article, $user_id);
        });

        if (!is_null($error)) {
            return ['status' => 422, 'body' => ['message' => $error]];
        }

        return ['status' => 200, 'body' => ['model' => Article::find($article->id)]];
    }

    /**
     * Prende los lotes. Regla: un articulo con lotes nunca lleva stock global, asi que si todavia
     * no reparte por depositos, primero se pasa su stock (aunque sea 0 o negativo) a la sucursal
     * principal con el motor de stock, y recien despues se marca `usa_lotes` y se vuelca el stock
     * de cada deposito en el lote "Sin identificar". Idempotente: un deposito que ya tiene fila en
     * "Sin identificar" no se vuelve a sembrar.
     *
     * Si el dueño no tiene ninguna sucursal no se cambia nada y se devuelve el mensaje de error.
     *
     * @param \App\Models\Article $article
     * @param int $user_id
     * @return string|null  Mensaje de error (no se cambio nada) o null si se prendio.
     */
    protected static function prender($article, $user_id)
    {
        // Candado sobre el articulo: dos activaciones simultaneas no crean dos "Sin identificar".
        Article::where('id', $article->id)->lockForUpdate()->first();

        // Todavia con usa_lotes en 0: el pase a la principal lo hace el motor de stock sin lotes.
        if (!self::pasar_stock_a_principal($article->id, $user_id)) {
            return self::MENSAJE_SIN_SUCURSAL;
        }

        Article::where('id', $article->id)->update(['usa_lotes' => 1]);

        // Id del lote "Sin identificar" (se crea la primera vez que hace falta).
        $sin_identificar_id = LoteStockHelper::sin_identificar_id($article, $user_id);

        $depositos = DB::table('address_article')->where('article_id', $article->id)->get();

        foreach ($depositos as $deposito) {

            $cantidad = (float) $deposito->amount;

            if (round($cantidad, 2) == 0) {
                continue;
            }

            // Ya sembrado en una activacion anterior: no se repite.
            $ya_sembrado = DB::table('article_lot_address')
                ->where('article_lot_id', $sin_identificar_id)
                ->where('address_id', $deposito->address_id)
                ->exists();

            if ($ya_sembrado) {
                continue;
            }

            LoteStockHelper::sumar_saldo($sin_identificar_id, (int) $deposito->address_id, $cantidad);

            LoteStockHelper::registrar_firma(
                null,
                (int) $deposito->address_id,
                [['article_lot_id' => $sin_identificar_id, 'amount' => round($cantidad, 2)]],
                'activacion'
            );
        }

        return null;
    }

    /**
     * Si el articulo todavia lleva su stock en `articles.stock` (sin filas en `address_article`), lo
     * pasa entero a la sucursal principal con un movimiento "Creacion de deposito" por el motor de
     * stock (el mismo camino de `MaterializarGlobal` y del comando `MigrarASucursalPrincipal`), aunque
     * el stock sea 0, negativo o null (cuenta como 0). Asi el articulo queda repartiendo por
     * depositos y sus lotes nunca necesitan un saldo sin deposito.
     *
     * Tambien lo usa el motor de stock antes de aplicar un movimiento a un articulo con lotes que
     * (por un dato anterior a esta regla) siguiera sin depositos.
     *
     * @param int $article_id
     * @param int $owner_id  Dueño del comercio.
     * @param int|null $employee_id  Empleado que opera (null = el usuario autenticado).
     * @return bool  true si el articulo reparte por depositos al terminar; false si el dueño no tiene ninguna sucursal.
     */
    public static function pasar_stock_a_principal($article_id, $owner_id, $employee_id = null)
    {
        // Ya reparte por depositos: nada que pasar.
        if (DB::table('address_article')->where('article_id', $article_id)->exists()) {
            return true;
        }

        $principal = Address::principal_de((int) $owner_id);

        if (is_null($principal)) {
            return false;
        }

        // Stock global actual leido de la base (null cuenta como 0).
        $stock = DB::table('articles')->where('id', $article_id)->value('stock');

        $stock = is_null($stock) ? 0 : (float) $stock;

        $movimiento = new StockMovementController();

        $movimiento->crear([
            'model_id'                      => (int) $article_id,
            'amount'                        => $stock,
            'to_address_id'                 => (int) $principal->id,
            'concepto_stock_movement_name'  => self::CONCEPTO_PASE_A_PRINCIPAL,
            'observations'                  => self::OBSERVACION_PASE_A_PRINCIPAL,
            'sin_unidades_individuales'     => true,
            'sin_materializar'              => true,
            'sin_sincronizar'               => true,
            'sin_stock_updated_at'          => true,
        ], false, User::find((int) $owner_id), $employee_id);

        return true;
    }
}
