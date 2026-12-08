<?php

namespace App\Http\Controllers\Helpers\formulas;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;

/**
 * Margen de una formula contra el precio de venta de su producto (mision produccion-desde-pedidos, a2b).
 *
 * El margen se calcula sobre el precio de venta neto: sin IVA cuando el IVA participa del precio de
 * ese comercio, y tal cual cuando no (monotributo migrado).
 */
class FormulaMarginHelper
{
    /**
     * Margen del costo por unidad de una formula contra el precio final del producto.
     *
     * @param float $unit_cost  Costo por unidad de la formula (`FormulaHelper::cost()['unit_cost']`).
     * @param \App\Models\Article|null $article  Producto de la formula.
     * @param \App\Models\User $owner  Dueño (condicion fiscal).
     * @param float|null $min_margin  Margen minimo en % (null = sin minimo).
     * @return array  sale_price, net_sale_price, margin_amount, margin_percentage, below_min_margin
     *                (todo null si el producto no tiene precio de venta).
     */
    public static function margin($unit_cost, $article, $owner, $min_margin = null)
    {
        $empty = [
            'sale_price'        => null,
            'net_sale_price'    => null,
            'margin_amount'     => null,
            'margin_percentage' => null,
            'below_min_margin'  => null,
        ];

        if (is_null($article) || is_null($article->final_price) || (float) $article->final_price <= 0) {
            return $empty;
        }

        $sale_price = (float) $article->final_price;

        // Sin IVA cuando el IVA participa del precio de este comercio.
        $net = ArticlePricesHelper::el_iva_participa_del_precio($owner)
            ? ArticlePricesHelper::back_out_iva($article, $sale_price)
            : $sale_price;

        $amount = $net - (float) $unit_cost;

        $percentage = $net > 0 ? round($amount / $net * 100, 2) : null;

        return [
            'sale_price'        => round($sale_price, 2),
            'net_sale_price'    => round($net, 2),
            'margin_amount'     => round($amount, 2),
            'margin_percentage' => $percentage,
            'below_min_margin'  => !is_null($min_margin) && !is_null($percentage) && $percentage < (float) $min_margin,
        ];
    }
}
