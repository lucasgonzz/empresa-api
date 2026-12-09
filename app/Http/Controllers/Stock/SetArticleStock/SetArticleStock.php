<?php

namespace App\Http\Controllers\Stock\SetArticleStock;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\InventoryLinkageAvailabilityHelper;
use App\Http\Controllers\Stock\SetArticleStock\CheckCartAmount;
use App\Http\Controllers\Stock\SetArticleStock\CheckFromAddress;
use App\Http\Controllers\Stock\SetArticleStock\CheckGlobalStock;
use App\Http\Controllers\Stock\SetArticleStock\CheckToAddress;
use App\Http\Controllers\Stock\SetArticleStock\CheckVariants;
use App\Models\ConceptoStockMovement;

class SetArticleStock  {
    
    static function set_article_stock($stock_movement, $article, $set_updated_at, $user_id = null) {

        if (!is_null($article)) {

            // Stock previo al movimiento, para que checkAdvises detecte la transición
            // sin-stock -> con-stock (no dispara el mail en cualquier actualización de stock).
            $stock_anterior = is_null($article->stock) ? 0 : (float) $article->stock;

            CheckFromAddress::check_from_address($stock_movement, $article);

            CheckToAddress::check_to_address($stock_movement, $article);

            CheckVariants::check_article_variant($stock_movement, $article);

            CheckGlobalStock::check_global_stock($stock_movement, $article, $set_updated_at);

            ArticleHelper::setArticleStockFromAddresses($article, false, $user_id);

            ArticleHelper::checkAdvises($article, $stock_anterior);

            CheckCartAmount::check_cart_amount($stock_movement, $article);

            // Vinculación de inventario: si este artículo es el origen de copias de otros negocios, les
            // transmite su DISPONIBILIDAD (nunca cantidades). La decisión de propagar se toma SÓLO con
            // valores de la base, nunca con el "antes" del modelo en memoria: ese modelo se carga sin
            // candado y, con dos movimientos simultáneos, el segundo traería un "antes" viejo y se
            // perdería la transición (O=5: A vende 5 y propaga; B ingresa 3 con O=5 en memoria, ve 5 -> 3
            // y no propaga, y el origen queda con stock y la copia agotada). Se propaga si el movimiento
            // PUDO cruzar el cero: con P = stock posterior leído de la base (lo que dejaron el
            // incremento atómico y el recálculo por depósitos) y A = |amount| del movimiento, el stock
            // previo real estuvo en [P - A, P + A] (un movimiento cambia el total a lo sumo en |amount|),
            // y si ese intervalo tiene valores de los dos lados de "disponible" (> 0 vs <= 0) pudo haber
            // cruce. Es conservador: puede propagar de más (idempotente, la propagación lee el origen
            // desde la base en el UPDATE y la última converge) pero nunca de menos. Un movimiento lejos
            // del cero (50 ± 1) o hondo en negativo (-20 ± 1) no ejecuta ninguna consulta nueva, así un
            // negocio sin vínculos conserva la cantidad exacta de consultas por compra o venta. Un origen
            // sin control de stock (NULL) no llega acá con NULL (check_global_stock lo normaliza a 0).
            // Nunca rompe el movimiento: una falla queda en el log y la reintenta el reconciliador
            // (salvo un deadlock en transacción abierta).
            $stock_posterior = is_null($article->stock) ? 0 : (float) $article->stock;

            // Magnitud máxima con la que el movimiento pudo cambiar el total del artículo.
            $monto_absoluto = abs((float) $stock_movement->amount);

            if ($stock_posterior - $monto_absoluto <= 0 && $stock_posterior + $monto_absoluto > 0) {
                app(InventoryLinkageAvailabilityHelper::class)->propagate_from_origin_safely($article);
            }

        } 
    }



 }