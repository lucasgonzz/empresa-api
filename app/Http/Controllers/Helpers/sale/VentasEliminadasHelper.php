<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Models\Sale;

/**
 * Reporte de ventas eliminadas (misión ventas-eliminadas-y-devoluciones): cuántas, por cuánto, quién las
 * eliminó y por qué, en un rango de fechas.
 *
 * Decisiones (PLAN §11):
 *  - El período es por fecha de ELIMINACIÓN (`sales.deleted_at`), no por la fecha de la venta.
 *  - Se excluyen las ventas contenedoras de facturación consolidada (`soloVentasReales`): repiten el total
 *    de otras ventas.
 *  - Totales separados en pesos y en dólares, sin convertir.
 *  - Un empleado con alcance restringido ("sólo mis ventas" / "mi sucursal") ve lo mismo que en Ventas.
 */
class VentasEliminadasHelper
{
    /**
     * Cantidad, totales y lista de las ventas eliminadas del negocio en el rango.
     *
     * Una sola consulta para la lista (con sus relaciones en eager load) y dos agregados: no hay consulta
     * por fila.
     *
     * @param int $user_id Dueño del negocio.
     * @param string $desde Y-m-d, inclusive.
     * @param string $hasta Y-m-d, inclusive.
     * @return array ['cantidad' => int, 'total_pesos' => float, 'total_dolares' => float, 'ventas' => array]
     */
    public static function resumen_y_lista($user_id, $desde, $hasta)
    {
        $base = self::consulta_base($user_id)
            ->whereBetween('sales.deleted_at', [$desde.' 00:00:00', $hasta.' 23:59:59']);

        $cantidad = (clone $base)->count();

        $total_pesos = (float) (clone $base)->whereRaw(Sale::EXPRESION_EN_PESOS)->sum('sales.total');

        $total_dolares = (float) (clone $base)->where('sales.moneda_id', 2)->sum('sales.total');

        $ventas = (clone $base)
            ->with(['client:id,name', 'sale_deletion_reason', 'deleted_by:id,name'])
            ->orderBy('sales.deleted_at', 'DESC')
            ->orderBy('sales.id', 'DESC')
            ->get();

        $filas = [];

        foreach ($ventas as $venta) {
            $filas[] = self::fila_del_reporte($venta);
        }

        return [
            'cantidad'      => $cantidad,
            'total_pesos'   => round($total_pesos, 2),
            'total_dolares' => round($total_dolares, 2),
            'ventas'        => $filas,
        ];
    }

    /**
     * Id de la venta si es una venta eliminada del negocio y el usuario puede verla; null si no.
     *
     * @param int $user_id Dueño del negocio.
     * @param int $id Id de la venta.
     * @return int|null
     */
    public static function venta_eliminada($user_id, $id)
    {
        $venta = self::consulta_base($user_id)->where('sales.id', $id)->first(['sales.id']);

        return is_null($venta) ? null : (int) $venta->id;
    }

    /**
     * Ventas eliminadas del negocio dentro del alcance del usuario logueado.
     *
     * @param int $user_id Dueño del negocio.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected static function consulta_base($user_id)
    {
        $query = Sale::onlyTrashed()
            ->where('sales.user_id', $user_id)
            ->soloVentasReales();

        return ListadoVentasHelper::aplicar_alcance($query);
    }

    /**
     * Fila del reporte de una venta eliminada (contrato PLAN §2.5).
     *
     * @param \App\Models\Sale $venta Con client, sale_deletion_reason y deleted_by cargados.
     * @return array
     */
    protected static function fila_del_reporte($venta)
    {
        $nombre_del_motivo = is_null($venta->sale_deletion_reason) ? null : $venta->sale_deletion_reason->name;

        return [
            'id'                => $venta->id,
            'num'               => $venta->num,
            'fecha_venta'       => is_null($venta->created_at) ? null : $venta->created_at->format('Y-m-d H:i:s'),
            'fecha_eliminacion' => is_null($venta->deleted_at) ? null : $venta->deleted_at->format('Y-m-d H:i:s'),
            'cliente'           => is_null($venta->client) ? null : $venta->client->name,
            'total'             => (float) $venta->total,
            'moneda_id'         => $venta->moneda_id,
            'motivo'            => SaleDeletionReasonHelper::texto_del_motivo($nombre_del_motivo, $venta->deletion_reason_text),
            'eliminada_por'     => is_null($venta->deleted_by) ? null : $venta->deleted_by->name,
        ];
    }
}
