<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Models\CurrentAcount;
use App\Models\Sale;
use Illuminate\Support\Facades\Schema;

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
     * ¿Existe la columna informativa `devolucion_client_id`? Guarda de esquema para la ventana entre el
     * despliegue del código y la migración. Se resuelve una vez por proceso.
     *
     * @return bool
     */
    public static function hay_columna_de_cliente_informativo()
    {
        static $existe = null;

        if (is_null($existe)) {
            $existe = Schema::hasColumn('current_acounts', 'devolucion_client_id');
        }

        return $existe;
    }

    /**
     * Notas de crédito con artículos (devoluciones de mercadería) de un cliente del comercio.
     *
     * Cliente de la devolución: el contable de la nota (`client_id`) primero; sólo si la nota no lo tiene, el
     * de su venta (devoluciones históricas, venta del comercio aun eliminada) o, si tampoco tiene venta, el
     * informativo `devolucion_client_id`. Las notas de monto libre (sin renglones) quedan afuera.
     *
     * @param int $user_id Dueño del comercio.
     * @param int $client_id Cliente ya verificado como del comercio.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function query_del_cliente($user_id, $client_id)
    {
        $hay_informativo = self::hay_columna_de_cliente_informativo();

        return CurrentAcount::where('current_acounts.user_id', $user_id)
            ->where('current_acounts.status', 'nota_credito')
            ->whereNull('current_acounts.provider_id')
            ->where(function ($renglones) {
                $renglones->whereRaw('EXISTS (SELECT 1 FROM article_current_acount WHERE article_current_acount.current_acount_id = current_acounts.id)')
                    ->orWhereRaw('EXISTS (SELECT 1 FROM current_acount_service WHERE current_acount_service.current_acount_id = current_acounts.id)')
                    ->orWhereRaw('EXISTS (SELECT 1 FROM nota_credito_descriptions WHERE nota_credito_descriptions.current_acount_id = current_acounts.id)');
            })
            ->where(function ($query) use ($user_id, $client_id, $hay_informativo) {
                $query->where('current_acounts.client_id', $client_id)
                    ->orWhere(function ($sin_contable) use ($user_id, $client_id, $hay_informativo) {
                        $sin_contable->whereNull('current_acounts.client_id')
                            ->where(function ($respaldo) use ($user_id, $client_id, $hay_informativo) {
                                $respaldo->whereRaw(
                                    'EXISTS (SELECT 1 FROM sales WHERE sales.id = current_acounts.sale_id AND sales.client_id = ? AND sales.user_id = ?)',
                                    [$client_id, $user_id]
                                );

                                if ($hay_informativo) {
                                    $respaldo->orWhere(function ($sin_venta) use ($client_id) {
                                        $sin_venta->whereNull('current_acounts.sale_id')
                                            ->where('current_acounts.devolucion_client_id', $client_id);
                                    });
                                }
                            });
                    });
            });
    }

    /**
     * Cantidad de devoluciones del cliente.
     *
     * @param int $user_id
     * @param int $client_id
     * @return int
     */
    public static function cantidad_del_cliente($user_id, $client_id)
    {
        return self::query_del_cliente($user_id, $client_id)->count();
    }

    /**
     * Tabla liviana de devoluciones del cliente, de la más nueva a la más vieja (id descendente).
     *
     * Dos consultas: las notas y sus ventas (eager load acotado a id, num y dueño; la venta ajena se oculta).
     * Se carga `credit_account` porque el accesor `moneda_id` lo lee cuando la nota no guarda moneda.
     *
     * @param int $user_id
     * @param int $client_id
     * @return array [{id, num_receipt, created_at, total, moneda_id, venta: {id, num}|null}]
     */
    public static function lista_del_cliente($user_id, $client_id)
    {
        $notas = self::query_del_cliente($user_id, $client_id)
            ->with([
                'credit_account:id,moneda_id',
                'sale' => function ($query) use ($user_id) {
                    $query->select('sales.id', 'sales.num', 'sales.user_id')->where('sales.user_id', $user_id);
                },
            ])
            ->orderBy('current_acounts.id', 'desc')
            ->get();

        $devoluciones = [];

        foreach ($notas as $nota) {
            $devoluciones[] = [
                'id'          => $nota->id,
                'num_receipt' => $nota->num_receipt,
                'created_at'  => is_null($nota->created_at) ? null : $nota->created_at->format('Y-m-d H:i:s'),
                'total'       => (float) $nota->haber,
                'moneda_id'   => $nota->moneda_id,
                'venta'       => self::armar_venta($nota),
            ];
        }

        return $devoluciones;
    }

    /**
     * Detalle de una devolución del cliente: contrato de la tarjeta de la venta más su venta.
     *
     * @param int $user_id
     * @param int $client_id
     * @param int $return_id
     * @return array|null Null si la nota no es una devolución de ese cliente del comercio.
     */
    public static function detalle_del_cliente($user_id, $client_id, $return_id)
    {
        $nota = self::query_del_cliente($user_id, $client_id)
            ->where('current_acounts.id', $return_id)
            ->with([
                'articles',
                'services',
                'nota_credito_descriptions',
                'afip_ticket',
                'credit_account:id,moneda_id',
                'sale' => function ($query) use ($user_id) {
                    $query->select('sales.id', 'sales.num', 'sales.user_id')->where('sales.user_id', $user_id);
                },
            ])
            ->first();

        if (is_null($nota)) {
            return null;
        }

        $devolucion = self::armar_devolucion($nota);
        $devolucion['venta'] = self::armar_venta($nota);

        $devolucion['servicios'] = [];

        foreach ($nota->services as $servicio) {
            $cantidad = (float) $servicio->pivot->amount;
            $precio = (float) $servicio->pivot->price;
            $descuento = is_null($servicio->pivot->discount) ? 0 : (float) $servicio->pivot->discount;

            $devolucion['servicios'][] = [
                'nombre'   => $servicio->name,
                'cantidad' => $cantidad,
                'precio'   => $precio,
                'subtotal' => round($cantidad * $precio * (1 - $descuento / 100), 2),
            ];
        }

        $devolucion['conceptos'] = [];

        foreach ($nota->nota_credito_descriptions as $concepto) {
            $precio = (float) $concepto->price;

            $devolucion['conceptos'][] = [
                'nombre'   => $concepto->notes,
                'cantidad' => 1,
                'precio'   => $precio,
                'subtotal' => $precio,
            ];
        }

        return $devolucion;
    }

    /**
     * Id de la venta original de una devolución del cliente, si es del comercio (aun eliminada).
     *
     * @param int $user_id
     * @param int $client_id
     * @param int $return_id
     * @return int|null Null si la devolución no existe, no tiene venta o la venta no es del comercio.
     */
    public static function venta_del_cliente($user_id, $client_id, $return_id)
    {
        $nota = self::query_del_cliente($user_id, $client_id)
            ->where('current_acounts.id', $return_id)
            ->whereNotNull('current_acounts.sale_id')
            ->first(['current_acounts.id', 'current_acounts.sale_id']);

        if (is_null($nota)) {
            return null;
        }

        $venta = Sale::withTrashed()->where('user_id', $user_id)->where('id', $nota->sale_id)->first(['id']);

        return is_null($venta) ? null : $venta->id;
    }

    /**
     * Referencia a la venta de la nota ({id, num}) o null si no tiene o no es del comercio.
     *
     * @param \App\Models\CurrentAcount $nota Con `sale` cargada y acotada al comercio.
     * @return array|null
     */
    protected static function armar_venta($nota)
    {
        return is_null($nota->sale) ? null : ['id' => $nota->sale->id, 'num' => $nota->sale->num];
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
