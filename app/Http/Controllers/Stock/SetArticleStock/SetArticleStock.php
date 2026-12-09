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
            // transmite su DISPONIBILIDAD (nunca cantidades). Nunca rompe el movimiento: una falla queda
            // en el log y la reintenta el reconciliador horario (salvo un deadlock en transacción abierta).
            app(InventoryLinkageAvailabilityHelper::class)->propagate_from_origin_safely($article);

        } 
    }



 }