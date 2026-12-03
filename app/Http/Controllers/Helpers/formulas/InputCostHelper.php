<?php

namespace App\Http\Controllers\Helpers\formulas;

/**
 * Costo de un insumo por unidad de stock (mision formulas-produccion-lotes, a2a).
 *
 * El costo de la formula y de la orden sale SIEMPRE del costo del articulo (o del costo del
 * lote), nunca de su precio de venta (`final_price`), que es lo que hace hoy la receta vieja.
 */
class InputCostHelper
{
    /**
     * Costo de una unidad de stock del articulo.
     *
     * Parte de `costo_real` (si es null, de `cost`); si el costo esta en dolares y la cuenta cotiza
     * en dolares, lo lleva a pesos con la cotizacion del proveedor o la global (misma logica que
     * `ArticleHelper::cotizar`); y si el articulo se compra por bulto (`unidades_individuales`),
     * lo divide por las unidades del bulto.
     *
     * @param \App\Models\Article $article  Articulo del insumo.
     * @param \App\Models\User $owner  Dueño de la cuenta (cotizacion del dolar).
     * @return float
     */
    public static function unit_cost($article, $owner)
    {
        // Costo base: el real si esta cargado, si no el costo comun.
        $costo = !is_null($article->costo_real) ? (float) $article->costo_real : (float) $article->cost;

        // Costo en dolares: se cotiza igual que ArticleHelper::cotizar.
        if ($article->cost_in_dollars && !is_null($owner) && $owner->cotizar_precios_en_dolares) {

            $proveedor = $article->provider;

            if (!is_null($proveedor) && !is_null($proveedor->dolar) && (float) $proveedor->dolar > 0) {
                $costo = $costo * (float) $proveedor->dolar;
            } elseif ((float) $article->cost_in_dollars > 0) {
                $costo = $costo * (float) $owner->dollar;
            }
        }

        // Articulo que se compra por bulto: el costo es del bulto, el stock va en unidades.
        if ($article->unidades_individuales) {
            $costo = $costo / (float) $article->unidades_individuales;
        }

        return $costo;
    }

    /**
     * Costo de una unidad de stock tomada de un lote.
     *
     * El costo del lote de compra es por bulto (el renglon de compra), asi que se divide por
     * `unidades_individuales` igual que el del articulo. Un lote sin costo (o el "Sin
     * identificar") usa el costo del articulo.
     *
     * @param object|null $lote  Fila de `article_lots` (cost, is_unidentified) o null.
     * @param \App\Models\Article $article  Articulo del lote.
     * @param \App\Models\User $owner  Dueño de la cuenta.
     * @return float
     */
    public static function lot_unit_cost($lote, $article, $owner)
    {
        if (is_null($lote) || is_null($lote->cost) || !empty($lote->is_unidentified)) {
            return self::unit_cost($article, $owner);
        }

        $costo = (float) $lote->cost;

        if ($article->unidades_individuales) {
            $costo = $costo / (float) $article->unidades_individuales;
        }

        return $costo;
    }
}
