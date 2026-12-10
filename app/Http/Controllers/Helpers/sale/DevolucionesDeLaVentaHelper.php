<?php

namespace App\Http\Controllers\Helpers\sale;

/**
 * Devoluciones de una venta para el grupo «Devoluciones» de la venta abierta (misión
 * ventas-eliminadas-y-devoluciones).
 *
 * Una devolución no tiene tabla propia: es una nota de crédito (`current_acounts.status = 'nota_credito'`)
 * de la venta que tiene artículos en el pivot `article_current_acount`. Una nota de monto libre (sin
 * renglones) no es una devolución de mercadería y no entra.
 *
 * La impresión no se resuelve acá: `GET /current-acount/pdf/{id}` ya imprime el PDF de ARCA cuando la nota
 * tiene comprobante y el del movimiento si no, así que alcanza con el id de la nota.
 */
class DevolucionesDeLaVentaHelper
{
    /**
     * Devoluciones de la venta, de la más vieja a la más nueva, con los artículos devueltos.
     *
     * Dos consultas en total (las notas, con sus artículos y su comprobante en eager load), sin consulta por
     * nota.
     *
     * @param \App\Models\Sale $sale
     * @return array Contrato PLAN §2.5: [{id, num_receipt, detalle, created_at, total, moneda_id,
     *               facturada_en_arca, comprobante_arca, articulos: [...]}]
     */
    public static function de_la_venta($sale)
    {
        $notas = $sale->devoluciones()
            ->with(['articles', 'afip_ticket'])
            ->orderBy('current_acounts.id')
            ->get();

        $devoluciones = [];

        foreach ($notas as $nota) {
            $devoluciones[] = self::armar_devolucion($nota);
        }

        return $devoluciones;
    }

    /**
     * Arma el elemento del contrato para una nota de crédito.
     *
     * @param \App\Models\CurrentAcount $nota Con articles y afip_ticket cargados.
     * @return array
     */
    protected static function armar_devolucion($nota)
    {
        $ticket = $nota->afip_ticket;

        // Facturada = el comprobante tiene CAE (nunca `is_null($cae)` a secas: un '' no es un CAE).
        $facturada = !is_null($ticket) && !is_null($ticket->cae) && $ticket->cae !== '';

        $articulos = [];

        foreach ($nota->articles as $articulo) {
            $articulos[] = self::armar_articulo($articulo);
        }

        return [
            'id'                => $nota->id,
            'num_receipt'       => $nota->num_receipt,
            'detalle'           => $nota->detalle,
            'created_at'        => is_null($nota->created_at) ? null : $nota->created_at->format('Y-m-d H:i:s'),
            'total'             => (float) $nota->haber,
            'moneda_id'         => $nota->moneda_id,
            'facturada_en_arca' => $facturada,
            'comprobante_arca'  => $facturada ? [
                'id'            => $ticket->id,
                'cbte_tipo'     => $ticket->cbte_tipo,
                'punto_venta'   => $ticket->punto_venta,
                'cbte_numero'   => $ticket->cbte_numero,
            ] : null,
            'articulos'         => $articulos,
        ];
    }

    /**
     * Renglón devuelto. El subtotal es cantidad × precio con el descuento aplicado (mismo criterio que el
     * PDF de la nota de crédito).
     *
     * @param \App\Models\Article $articulo Con el pivot de la nota (amount, price, discount).
     * @return array
     */
    protected static function armar_articulo($articulo)
    {
        $cantidad = (float) $articulo->pivot->amount;
        $precio = (float) $articulo->pivot->price;
        $descuento = is_null($articulo->pivot->discount) ? 0 : (float) $articulo->pivot->discount;

        return [
            'article_id' => $articulo->id,
            'nombre'     => $articulo->name,
            'cantidad'   => $cantidad,
            'precio'     => $precio,
            'descuento'  => $descuento,
            'subtotal'   => round($cantidad * $precio * (1 - $descuento / 100), 2),
        ];
    }
}
