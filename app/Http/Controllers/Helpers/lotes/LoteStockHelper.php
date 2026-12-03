<?php

namespace App\Http\Controllers\Helpers\lotes;

use App\Models\ArticleLot;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Motor de lotes: reparte cada movimiento de stock de un articulo con lotes entre sus lotes
 * (mision lotes-formulas-remitos, sub-bloque a1).
 *
 * Lo llama `StockMovementController::crear()` justo despues de aplicar el stock al deposito
 * (`SetArticleStock`), asi que cualquier pantalla que mueva stock (venta, compra, devolucion,
 * transferencia, ajuste manual) queda cubierta sin tocarla. Hace tres cosas:
 *  1. Decide de que lotes sale / a que lotes entra la cantidad (reglas abajo).
 *  2. Actualiza el saldo `article_lot_address` de cada lote con incremento SQL.
 *  3. Deja la "firma" del movimiento en `stock_movement_lots` (trazabilidad).
 *
 * Invariante que sostiene: por deposito, `address_article.amount` = suma de los saldos de los
 * lotes del articulo en ese deposito.
 *
 * GUARDA DE RENDIMIENTO (CA15): la primera linea de `aplicar()` corta si el articulo no tiene
 * `usa_lotes` (o el movimiento es de una variante). Esa columna ya viene en el `Article::find` del
 * motor, asi que un articulo sin lotes no ejecuta NINGUNA consulta de lotes.
 *
 * Reglas de reparto de cada lado (deposito) del movimiento:
 *  1. Lotes explicitos (`$data['lots']`): se aplican tal cual; un `code` nuevo crea el lote.
 *  2. Entrada sin lote: si trae `sale_id` (venta borrada, renglon quitado, nota de credito) vuelve
 *     a los lotes que esa venta consumio, empezando por el ultimo consumido; el resto va a "Sin
 *     identificar".
 *  3. Salida sin lote: si trae `provider_order_id` sale de los lotes que esa compra aporto segun
 *     su firma (el ultimo primero); si no trae compra, por FEFO ("Sin identificar" primero, despues por vencimiento). Lo
 *     que ningun lote alcanza queda en "Sin identificar" en negativo.
 *  4. Transferencia entre depositos: se calcula la salida del origen y el mismo reparto entra en
 *     los mismos lotes del destino.
 */
class LoteStockHelper
{
    /** Conceptos que mueven stock de un deposito a otro (el monto del origen se invierte). */
    const CONCEPTOS_TRANSFERENCIA = ['Mov entre depositos', 'Mov manual entre depositos'];

    /**
     * Concepto con el que el motor de stock pasa el stock global de un articulo a la sucursal
     * principal (`MaterializarGlobal` y el comando `MigrarASucursalPrincipal`). Junto con la marca
     * `sin_materializar` del movimiento identifica ese traslado.
     */
    const CONCEPTO_MATERIALIZACION = 'Creacion de deposito';

    /**
     * Punto de entrada del motor. No hace nada si el articulo no lleva lotes.
     *
     * @param \App\Models\StockMovement $stock_movement  Movimiento recien guardado (con el stock ya aplicado).
     * @param \App\Models\Article $article  Articulo del movimiento.
     * @param array $data  Datos con los que se creo el movimiento (puede traer `lots`).
     * @return void
     */
    public static function aplicar($stock_movement, $article, $data)
    {
        // Guarda barata: sin lotes (o movimiento de variante) no se ejecuta ninguna consulta.
        if (!$article->usa_lotes || $stock_movement->article_variant_id) {
            return;
        }

        DB::transaction(function () use ($stock_movement, $article, $data) {
            self::aplicar_en_transaccion($stock_movement, $article, $data);
        });
    }

    /**
     * Cuerpo del motor, ya dentro de la transaccion.
     *
     * @param \App\Models\StockMovement $stock_movement
     * @param \App\Models\Article $article
     * @param array $data
     * @return void
     */
    protected static function aplicar_en_transaccion($stock_movement, $article, $data)
    {
        // Cantidad del movimiento ya convertida a unidades de stock.
        $amount = round((float) $stock_movement->amount, 2);

        if ($amount == 0) {
            return;
        }

        // Candado sobre los saldos del articulo: dos movimientos simultaneos se serializan aca.
        DB::table('article_lot_address')
            ->join('article_lots', 'article_lots.id', '=', 'article_lot_address.article_lot_id')
            ->where('article_lots.article_id', $article->id)
            ->lockForUpdate()
            ->pluck('article_lot_address.id');

        // Lotes pedidos explicitamente, en la unidad de $data['amount'] -> se llevan a unidades de stock.
        $lotes_pedidos = self::normalizar_lotes_pedidos($data, $amount);

        // true si el movimiento es una transferencia entre depositos.
        $es_transferencia = self::es_transferencia($stock_movement);

        // true si el movimiento pasa el stock global a la sucursal principal (ver CONCEPTO_MATERIALIZACION).
        $es_materializacion = self::es_materializacion($stock_movement, $data);

        // Reparto de la salida del origen, que la entrada del destino copia en una transferencia.
        $partes_de_salida = null;

        foreach (self::resolver_lados($stock_movement, $article, $amount, $es_transferencia) as $lado) {

            $delta = round($lado['delta'], 2);

            if ($delta == 0) {
                continue;
            }

            if ($es_transferencia && $delta > 0 && !is_null($partes_de_salida)) {

                // Regla 4: la entrada al destino repite el reparto de la salida del origen.
                $partes = [];

                foreach ($partes_de_salida as $parte) {
                    $partes[] = ['article_lot_id' => $parte['article_lot_id'], 'amount' => abs($parte['amount'])];
                    self::sumar_saldo($parte['article_lot_id'], $lado['address_id'], abs($parte['amount']));
                }
            } elseif ($es_materializacion && $delta > 0 && !is_null($lado['address_id'])) {

                // Los lotes del stock global viajan con el a la principal (invariante por deposito).
                $partes = self::trasladar_global_a_deposito($stock_movement, $article, $lado['address_id'], $delta);
            } else {

                $partes = self::repartir($stock_movement, $article, $lado['address_id'], $delta, $lotes_pedidos);

                if ($es_transferencia && $delta < 0) {
                    $partes_de_salida = $partes;
                }
            }

            self::registrar_firma($stock_movement, $lado['address_id'], $partes);
        }
    }

    /**
     * Si el movimiento es una transferencia entre depositos (por su concepto).
     *
     * @param \App\Models\StockMovement $stock_movement
     * @return bool
     */
    protected static function es_transferencia($stock_movement)
    {
        $concepto = $stock_movement->concepto_movement;

        return !is_null($concepto) && in_array($concepto->name, self::CONCEPTOS_TRANSFERENCIA);
    }

    /**
     * Si el movimiento es el traslado del stock global a la sucursal principal que hace el motor de
     * stock antes del primer movimiento por sucursal de un articulo (concepto "Creacion de
     * deposito" con la marca `sin_materializar`).
     *
     * @param \App\Models\StockMovement $stock_movement
     * @param array $data  Datos con los que se creo el movimiento.
     * @return bool
     */
    protected static function es_materializacion($stock_movement, $data)
    {
        if (empty($data['sin_materializar'])) {
            return false;
        }

        $concepto = $stock_movement->concepto_movement;

        return !is_null($concepto) && $concepto->name === self::CONCEPTO_MATERIALIZACION;
    }

    /**
     * Pasa todos los saldos de lotes SIN deposito (address_id NULL, el stock global) del articulo
     * al deposito que recibe la materializacion: mismos lotes, misma cantidad. Asi el stock del
     * deposito sigue siendo la suma de sus lotes y un lote comprado cuando el articulo era global
     * no queda varado sin deposito.
     *
     * Lo que el global no cubre (el movimiento trae mas cantidad que la suma de esos lotes, por un
     * desfasaje previo) va a "Sin identificar" del deposito, con signo, para que el deposito
     * cierre exacto con la cantidad que recibio. Deja la firma de la salida del global
     * (address NULL, negativa); la de la entrada la registra quien llama.
     *
     * @param \App\Models\StockMovement $stock_movement
     * @param \App\Models\Article $article
     * @param int $address_id  Deposito que recibe (la principal).
     * @param float $delta  Cantidad que recibe el deposito (positiva).
     * @return array  Partes de la entrada al deposito: [['article_lot_id', 'amount'], ...].
     */
    protected static function trasladar_global_a_deposito($stock_movement, $article, $address_id, $delta)
    {
        // Saldos sin deposito del articulo (con candado), los lotes mas viejos primero.
        $filas = DB::table('article_lot_address')
            ->join('article_lots', 'article_lots.id', '=', 'article_lot_address.article_lot_id')
            ->where('article_lots.article_id', $article->id)
            ->whereNull('article_lot_address.address_id')
            ->where('article_lot_address.amount', '!=', 0)
            ->orderBy('article_lots.id')
            ->select('article_lots.id as article_lot_id', 'article_lot_address.amount as saldo')
            ->lockForUpdate()
            ->get();

        // Partes que salen del global (negativas) y entran al deposito (positivas).
        $partes_salida = [];
        $partes_entrada = [];

        // Total trasladado.
        $trasladado = 0;

        foreach ($filas as $fila) {

            $saldo = round((float) $fila->saldo, 2);

            $partes_salida[] = self::aplicar_parte((int) $fila->article_lot_id, null, -$saldo);
            $partes_entrada[] = self::aplicar_parte((int) $fila->article_lot_id, $address_id, $saldo);

            $trasladado = round($trasladado + $saldo, 2);
        }

        // Diferencia contra lo que recibe el deposito: a "Sin identificar".
        $resto = round($delta - $trasladado, 2);

        if ($resto != 0) {
            $sin_identificar_id = self::sin_identificar_id($article, $stock_movement->user_id);

            $partes_entrada[] = self::aplicar_parte($sin_identificar_id, $address_id, $resto);
        }

        self::registrar_firma($stock_movement, null, $partes_salida);

        return $partes_entrada;
    }

    /**
     * Lados del movimiento: cada deposito (o el stock global) que cambio de saldo y cuanto.
     * Replica lo que hizo `SetArticleStock`: el origen recibe el monto (invertido en una
     * transferencia), el destino el monto, y sin deposito real el movimiento fue al stock global.
     *
     * @param \App\Models\StockMovement $stock_movement
     * @param \App\Models\Article $article
     * @param float $amount  Monto del movimiento.
     * @param bool $es_transferencia
     * @return array  Lista de ['address_id' => int|null, 'delta' => float], el origen primero.
     */
    protected static function resolver_lados($stock_movement, $article, $amount, $es_transferencia)
    {
        $lados = [];

        if (self::deposito_con_fila($article->id, $stock_movement->from_address_id)) {
            $lados[] = [
                'address_id' => (int) $stock_movement->from_address_id,
                'delta'      => $es_transferencia ? -$amount : $amount,
            ];
        }

        if (self::deposito_con_fila($article->id, $stock_movement->to_address_id)) {
            $lados[] = ['address_id' => (int) $stock_movement->to_address_id, 'delta' => $amount];
        }

        // Sin deposito real el stock lo llevo `articles.stock` (global): el saldo va a address null.
        if (empty($lados)) {
            $lados[] = ['address_id' => null, 'delta' => $amount];
        }

        return $lados;
    }

    /**
     * Si el articulo tiene fila de ese deposito en `address_article` (es decir, el motor de stock
     * efectivamente lo toco).
     *
     * @param int $article_id
     * @param int|null $address_id
     * @return bool
     */
    protected static function deposito_con_fila($article_id, $address_id)
    {
        if (is_null($address_id) || $address_id == 0) {
            return false;
        }

        return DB::table('address_article')
            ->where('article_id', $article_id)
            ->where('address_id', $address_id)
            ->exists();
    }

    /**
     * Normaliza `$data['lots']`: descarta lo que no es una lista de arreglos y deja cada cantidad
     * positiva y redondeada. Las cantidades de los lotes vienen YA en unidades de stock (quien
     * llama las multiplica por `unidades_individuales` si corresponde).
     *
     * @param array $data
     * @param float $amount_movimiento  Monto del movimiento (sin uso directo; firma estable).
     * @return array  Lista de pedidos con 'amount' positivo.
     */
    protected static function normalizar_lotes_pedidos($data, $amount_movimiento)
    {
        if (empty($data['lots']) || !is_array($data['lots'])) {
            return [];
        }

        $pedidos = [];

        foreach ($data['lots'] as $pedido) {

            if (!is_array($pedido) || !isset($pedido['amount'])) {
                continue;
            }

            $cantidad = round(abs((float) $pedido['amount']), 2);

            if ($cantidad > 0) {
                $pedido['amount'] = $cantidad;
                $pedidos[] = $pedido;
            }
        }

        return $pedidos;
    }

    /**
     * Reparte el cambio de un lado entre los lotes y actualiza los saldos.
     *
     * @param \App\Models\StockMovement $stock_movement
     * @param \App\Models\Article $article
     * @param int|null $address_id
     * @param float $delta  Cambio con signo del lado.
     * @param array $lotes_pedidos  Lotes explicitos normalizados.
     * @return array  Partes aplicadas: [['article_lot_id' => int, 'amount' => float con signo], ...].
     */
    protected static function repartir($stock_movement, $article, $address_id, $delta, $lotes_pedidos)
    {
        // Signo del cambio y cantidad absoluta que falta repartir.
        $signo = $delta < 0 ? -1 : 1;
        $restante = round(abs($delta), 2);

        // Partes ya aplicadas.
        $partes = [];

        // Regla 1: lotes explicitos.
        foreach ($lotes_pedidos as $pedido) {

            if ($restante <= 0) {
                break;
            }

            $cantidad = min($pedido['amount'], $restante);

            $lote_id = self::resolver_lote($article, $stock_movement, $pedido);

            $partes[] = self::aplicar_parte($lote_id, $address_id, $signo * $cantidad);

            $restante = round($restante - $cantidad, 2);
        }

        // Reglas 2 y 3: el resto sin lote elegido.
        if ($restante > 0 && $signo < 0) {

            if ($stock_movement->provider_order_id) {
                $restante = self::salir_de_lotes_de_compra($stock_movement, $article, $address_id, $restante, $partes);
            } else {
                $restante = self::salir_por_fefo($article, $address_id, $restante, $partes);
            }
        } elseif ($restante > 0 && $stock_movement->sale_id) {

            $restante = self::volver_a_lotes_de_venta($stock_movement, $article, $address_id, $restante, $partes);
        }

        // Lo que ningun lote cubrio: "Sin identificar" (en negativo si es una salida).
        if ($restante > 0) {
            $sin_identificar_id = self::sin_identificar_id($article, $stock_movement->user_id);

            $partes[] = self::aplicar_parte($sin_identificar_id, $address_id, $signo * $restante);
        }

        return $partes;
    }

    /**
     * Salida FEFO: toma de los lotes en orden de vencimiento (con candado).
     *
     * @param \App\Models\Article $article
     * @param int|null $address_id
     * @param float $restante  Cantidad positiva a sacar.
     * @param array $partes  Partes aplicadas (se le agregan las nuevas, por referencia).
     * @return float  Lo que ningun lote pudo cubrir.
     */
    protected static function salir_por_fefo($article, $address_id, $restante, &$partes)
    {
        $propuesta = LoteFefoHelper::proponer($article->id, $address_id, $restante, true);

        foreach ($propuesta['partes'] as $parte) {
            $partes[] = self::aplicar_parte($parte['article_lot_id'], $address_id, -$parte['amount']);
        }

        return round($propuesta['faltante'], 2);
    }

    /**
     * Salida de una compra anulada o editada a menos: sale de los lotes que ESA compra le dejo al
     * articulo (el ultimo primero), hasta lo que ella puso y hasta el saldo actual del lote.
     *
     * Se sigue la firma (`stock_movement_lots`) de los movimientos de la compra, igual que
     * `volver_a_lotes_de_venta` con las ventas, y NO el `provider_order_id` del lote: un lote que
     * se reusa por codigo (dos compras con el mismo "L1") conserva el `provider_order_id` de la
     * primera, asi que buscar por ahi revertia la compra 2 contra la cantidad de la compra 1
     * (revision 1, H2).
     *
     * @param \App\Models\StockMovement $stock_movement  Movimiento de reversa (se excluye de la suma).
     * @param \App\Models\Article $article
     * @param int|null $address_id
     * @param float $restante  Cantidad positiva a sacar.
     * @param array $partes  Por referencia.
     * @return float  Lo que esos lotes no alcanzaron a cubrir.
     */
    protected static function salir_de_lotes_de_compra($stock_movement, $article, $address_id, $restante, &$partes)
    {
        // Neto por lote que los movimientos de esta compra pusieron en el deposito (solo los positivos).
        $consulta = DB::table('stock_movement_lots as sml')
            ->join('stock_movements as sm', 'sm.id', '=', 'sml.stock_movement_id')
            ->where('sm.provider_order_id', $stock_movement->provider_order_id)
            ->where('sm.article_id', $article->id)
            ->where('sm.id', '!=', $stock_movement->id)
            ->whereNull('sml.motivo')
            ->groupBy('sml.article_lot_id')
            ->havingRaw('SUM(sml.amount) > 0')
            ->orderByRaw('MAX(CASE WHEN sml.amount > 0 THEN sml.id END) DESC')
            ->selectRaw('sml.article_lot_id as article_lot_id, SUM(sml.amount) as aportado');

        if (is_null($address_id)) {
            $consulta->whereNull('sml.address_id');
        } else {
            $consulta->where('sml.address_id', $address_id);
        }

        foreach ($consulta->get() as $fila) {

            if ($restante <= 0) {
                break;
            }

            // Lo que el lote tiene hoy en el deposito: no se saca mas de lo que hay.
            $saldo = self::saldo_del_lote((int) $fila->article_lot_id, $address_id);

            $tomado = round(min((float) $fila->aportado, $saldo, $restante), 2);

            if ($tomado <= 0) {
                continue;
            }

            $partes[] = self::aplicar_parte((int) $fila->article_lot_id, $address_id, -$tomado);

            $restante = round($restante - $tomado, 2);
        }

        return $restante;
    }

    /**
     * Saldo actual de un lote en un deposito (0 si no tiene fila).
     *
     * @param int $lote_id
     * @param int|null $address_id  null = stock global.
     * @return float
     */
    protected static function saldo_del_lote($lote_id, $address_id)
    {
        $consulta = DB::table('article_lot_address')->where('article_lot_id', $lote_id);

        if (is_null($address_id)) {
            $consulta->whereNull('address_id');
        } else {
            $consulta->where('address_id', $address_id);
        }

        return (float) $consulta->sum('amount');
    }

    /**
     * Entrada por reversa de una venta (venta borrada, renglon quitado, nota de credito): vuelve a
     * los lotes que la venta consumio, empezando por el ultimo consumido, sin superar lo que cada
     * lote le dio a esa venta (neto de lo que ya se devolvio).
     *
     * @param \App\Models\StockMovement $stock_movement
     * @param \App\Models\Article $article
     * @param int|null $address_id
     * @param float $restante
     * @param array $partes  Por referencia.
     * @return float  Lo que la venta no habia consumido de ningun lote.
     */
    protected static function volver_a_lotes_de_venta($stock_movement, $article, $address_id, $restante, &$partes)
    {
        $consulta = DB::table('stock_movement_lots as sml')
            ->join('stock_movements as sm', 'sm.id', '=', 'sml.stock_movement_id')
            ->where('sm.sale_id', $stock_movement->sale_id)
            ->where('sm.article_id', $article->id)
            ->where('sm.id', '!=', $stock_movement->id)
            ->whereNull('sml.motivo')
            ->groupBy('sml.article_lot_id')
            ->havingRaw('-SUM(sml.amount) > 0')
            ->orderByRaw('MAX(CASE WHEN sml.amount < 0 THEN sml.id END) DESC')
            ->selectRaw('sml.article_lot_id as article_lot_id, -SUM(sml.amount) as consumido');

        if (is_null($address_id)) {
            $consulta->whereNull('sml.address_id');
        } else {
            $consulta->where('sml.address_id', $address_id);
        }

        foreach ($consulta->get() as $fila) {

            if ($restante <= 0) {
                break;
            }

            $devuelto = round(min((float) $fila->consumido, $restante), 2);

            $partes[] = self::aplicar_parte((int) $fila->article_lot_id, $address_id, $devuelto);

            $restante = round($restante - $devuelto, 2);
        }

        return $restante;
    }

    /**
     * Resuelve el lote de un pedido explicito: por id (si es del articulo) o por codigo, creandolo
     * si no existe. Sin id ni codigo usa "Sin identificar".
     *
     * @param \App\Models\Article $article
     * @param \App\Models\StockMovement $stock_movement
     * @param array $pedido  ['article_lot_id'|'code', 'expiration_date', 'provider_id', 'provider_order_id', 'cost'...]
     * @return int  Id del lote.
     */
    protected static function resolver_lote($article, $stock_movement, $pedido)
    {
        if (!empty($pedido['article_lot_id'])) {

            $lote = ArticleLot::where('id', $pedido['article_lot_id'])->where('article_id', $article->id)->first();

            if (!is_null($lote)) {
                return (int) $lote->id;
            }
        }

        $codigo = isset($pedido['code']) ? trim((string) $pedido['code']) : '';

        if ($codigo === '') {
            return self::sin_identificar_id($article, $stock_movement->user_id);
        }

        // Vencimiento del pedido: vacio = sin vencimiento.
        $vencimiento = !empty($pedido['expiration_date']) ? substr((string) $pedido['expiration_date'], 0, 10) : null;

        $lote = ArticleLot::where('article_id', $article->id)
            ->where('code', $codigo)
            ->where('is_unidentified', 0)
            ->orderBy('id')
            ->first();

        if (!is_null($lote)) {

            // Un lote existente sin vencimiento adopta el que llega ahora.
            if (is_null($lote->expiration_date) && !is_null($vencimiento)) {
                $lote->expiration_date = $vencimiento;
                $lote->save();
            }

            return (int) $lote->id;
        }

        $lote = ArticleLot::create([
            'user_id'             => $stock_movement->user_id,
            'article_id'          => $article->id,
            'code'                => $codigo,
            'expiration_date'     => $vencimiento,
            'production_date'     => !empty($pedido['production_date']) ? $pedido['production_date'] : null,
            'cost'                => isset($pedido['cost']) ? $pedido['cost'] : null,
            'provider_id'         => !empty($pedido['provider_id']) ? $pedido['provider_id'] : null,
            'provider_order_id'   => !empty($pedido['provider_order_id']) ? $pedido['provider_order_id'] : null,
            'production_batch_id' => !empty($pedido['production_batch_id']) ? $pedido['production_batch_id'] : null,
            'is_unidentified'     => 0,
        ]);

        return (int) $lote->id;
    }

    /**
     * Id del lote "Sin identificar" del articulo (lo crea si falta).
     *
     * @param \App\Models\Article $article
     * @param int|null $user_id  Dueño para el lote nuevo.
     * @return int
     */
    public static function sin_identificar_id($article, $user_id)
    {
        $lote = ArticleLot::where('article_id', $article->id)->where('is_unidentified', 1)->orderBy('id')->first();

        if (is_null($lote)) {
            $lote = ArticleLot::create([
                'user_id'         => $user_id,
                'article_id'      => $article->id,
                'code'            => 'Sin identificar',
                'is_unidentified' => 1,
            ]);
        }

        return (int) $lote->id;
    }

    /**
     * Aplica una parte al saldo del lote y devuelve la parte para la firma.
     *
     * @param int $lote_id
     * @param int|null $address_id
     * @param float $cantidad  Con signo.
     * @return array  ['article_lot_id' => int, 'amount' => float]
     */
    protected static function aplicar_parte($lote_id, $address_id, $cantidad)
    {
        self::sumar_saldo($lote_id, $address_id, $cantidad);

        return ['article_lot_id' => (int) $lote_id, 'amount' => round($cantidad, 2)];
    }

    /**
     * Suma (o resta) al saldo de un lote en un deposito con UN incremento SQL (sin leer y reescribir
     * en PHP: evita el "lost update"). Si el lote no tiene fila en ese deposito la abre.
     *
     * @param int $lote_id
     * @param int|null $address_id  null = stock global.
     * @param float $cantidad  Con signo.
     * @return void
     */
    public static function sumar_saldo($lote_id, $address_id, $cantidad)
    {
        $consulta = DB::table('article_lot_address')->where('article_lot_id', $lote_id);

        if (is_null($address_id)) {
            $consulta->whereNull('address_id');
        } else {
            $consulta->where('address_id', $address_id);
        }

        if ($consulta->exists()) {

            $consulta->update([
                'amount'     => DB::raw('COALESCE(amount, 0) + ('.sprintf('%.4F', $cantidad).')'),
                'updated_at' => Carbon::now(),
            ]);

            return;
        }

        DB::table('article_lot_address')->insert([
            'article_lot_id' => $lote_id,
            'address_id'     => $address_id,
            'amount'         => round($cantidad, 2),
            'created_at'     => Carbon::now(),
            'updated_at'     => Carbon::now(),
        ]);
    }

    /**
     * Deja la firma del movimiento en `stock_movement_lots` (una fila por lote y deposito).
     *
     * @param \App\Models\StockMovement $stock_movement
     * @param int|null $address_id
     * @param array $partes  [['article_lot_id', 'amount' con signo], ...]
     * @param string|null $motivo  'activacion' | 'conciliacion' | null (movimiento comun).
     * @return void
     */
    public static function registrar_firma($stock_movement, $address_id, $partes, $motivo = null)
    {
        foreach ($partes as $parte) {

            DB::table('stock_movement_lots')->insert([
                'stock_movement_id' => is_null($stock_movement) ? null : $stock_movement->id,
                'article_lot_id'    => $parte['article_lot_id'],
                'address_id'        => $address_id,
                'amount'            => $parte['amount'],
                'motivo'            => $motivo,
                'created_at'        => Carbon::now(),
                'updated_at'        => Carbon::now(),
            ]);
        }
    }
}
