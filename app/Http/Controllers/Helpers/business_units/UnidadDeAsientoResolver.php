<?php

namespace App\Http\Controllers\Helpers\business_units;

use Illuminate\Support\Facades\DB;

/**
 * Unidad de negocio de un asiento contable (mision cuentas-por-unidad, c3).
 *
 * Dado el documento de origen de un asiento (`source_type` + `source_id`), devuelve la unidad que se graba en
 * `journal_entries.business_unit_id`. Solo se llama cuando el dueño tiene `multiempresa` (lo decide `JournalEntryService`),
 * y todo se cruza con el dueño: nunca se lee la unidad de un documento ajeno.
 *
 *  - ventas: la unidad de su sucursal;
 *  - facturas de venta: la de su venta (si no tiene, la del punto de venta);
 *  - movimientos de cuenta corriente: la regla de `CuentaPorUnidadHelper` (la grabada, o la de su venta o compra);
 *  - compras y sus facturas: la unidad de la sucursal de la compra;
 *  - movimientos de caja y cheques: la unidad de su caja;
 *  - gastos: la unidad de las cajas de sus formas de pago SI es una sola (dos unidades distintas, o ninguna, = sin unidad);
 *  - mermas de una transferencia entre unidades (`deposit_movement_differences`): la unidad de DESTINO de la transferencia (la
 *    que recibe y pierde la mercaderia): la que la transferencia fotografio al crearse o, si no la guardo, la de su deposito
 *    de destino;
 *  - todo lo demas: sin unidad.
 */
class UnidadDeAsientoResolver
{
    /**
     * @param int $owner_id
     * @param string $source_type  Tabla del documento de origen.
     * @param int $source_id
     * @return int|null  Id de la unidad, o null.
     */
    public static function resolver($owner_id, $source_type, $source_id)
    {
        $source_id = (int) $source_id;

        switch ($source_type) {

            case 'sales':
                return self::unidad_de_venta($owner_id, $source_id);

            case 'afip_tickets':
                return self::unidad_de_factura($owner_id, $source_id);

            case 'current_acounts':
                $unidades = CuentaPorUnidadHelper::unidades_de_movimientos($owner_id, [$source_id]);

                return isset($unidades[$source_id]) ? $unidades[$source_id] : null;

            case 'provider_orders':
                return self::unidad_de_compra($owner_id, $source_id);

            case 'provider_order_afip_tickets':
                $compra_id = DB::table('provider_order_afip_tickets')->where('id', $source_id)->value('provider_order_id');

                return is_null($compra_id) ? null : self::unidad_de_compra($owner_id, (int) $compra_id);

            case 'movimiento_cajas':
                $caja_id = DB::table('movimiento_cajas')->where('id', $source_id)->value('caja_id');

                return is_null($caja_id) ? null : self::unidad_de_caja($owner_id, (int) $caja_id);

            case 'cheques':
                $caja_id = DB::table('cheques')->where('id', $source_id)->where('user_id', $owner_id)->value('caja_id');

                return is_null($caja_id) ? null : self::unidad_de_caja($owner_id, (int) $caja_id);

            case 'expenses':
                return self::unidad_de_gasto($owner_id, $source_id);

            case 'deposit_movement_differences':
                return self::unidad_de_merma($owner_id, $source_id);
        }

        return null;
    }

    /**
     * Unidad de la sucursal de una venta del dueño.
     *
     * @param int $owner_id
     * @param int $venta_id
     * @return int|null
     */
    protected static function unidad_de_venta($owner_id, $venta_id)
    {
        $unidad = DB::table('sales')
            ->join('addresses', 'addresses.id', '=', 'sales.address_id')
            ->where('sales.id', $venta_id)
            ->where('sales.user_id', $owner_id)
            ->where('addresses.user_id', $owner_id)
            ->value('addresses.business_unit_id');

        return is_null($unidad) ? null : (int) $unidad;
    }

    /**
     * Unidad de una factura: la de su venta; si la venta no tiene, la del punto de venta con el que se emitio.
     *
     * @param int $owner_id
     * @param int $factura_id
     * @return int|null
     */
    protected static function unidad_de_factura($owner_id, $factura_id)
    {
        $factura = DB::table('afip_tickets')->where('id', $factura_id)->first(['sale_id', 'afip_information_id']);

        if (is_null($factura)) {
            return null;
        }

        if (!is_null($factura->sale_id)) {

            $unidad = self::unidad_de_venta($owner_id, (int) $factura->sale_id);

            if (!is_null($unidad)) {
                return $unidad;
            }
        }

        if (is_null($factura->afip_information_id)) {
            return null;
        }

        $unidad = DB::table('afip_information')->where('id', $factura->afip_information_id)->where('user_id', $owner_id)->value('business_unit_id');

        return is_null($unidad) ? null : (int) $unidad;
    }

    /**
     * Unidad de la sucursal de una compra del dueño.
     *
     * @param int $owner_id
     * @param int $compra_id
     * @return int|null
     */
    protected static function unidad_de_compra($owner_id, $compra_id)
    {
        $unidad = DB::table('provider_orders')
            ->join('addresses', 'addresses.id', '=', 'provider_orders.address_id')
            ->where('provider_orders.id', $compra_id)
            ->where('provider_orders.user_id', $owner_id)
            ->where('addresses.user_id', $owner_id)
            ->value('addresses.business_unit_id');

        return is_null($unidad) ? null : (int) $unidad;
    }

    /**
     * Unidad de una caja del dueño.
     *
     * @param int $owner_id
     * @param int $caja_id
     * @return int|null
     */
    protected static function unidad_de_caja($owner_id, $caja_id)
    {
        $unidad = DB::table('cajas')->where('id', $caja_id)->where('user_id', $owner_id)->value('business_unit_id');

        return is_null($unidad) ? null : (int) $unidad;
    }

    /**
     * Unidad de un gasto: la de las cajas de sus formas de pago si todas son de la misma unidad.
     *
     * @param int $owner_id
     * @param int $gasto_id
     * @return int|null
     */
    protected static function unidad_de_gasto($owner_id, $gasto_id)
    {
        $unidades = DB::table('expense_current_acount_payment_method as pm')
            ->join('expenses', 'expenses.id', '=', 'pm.expense_id')
            ->join('cajas', 'cajas.id', '=', 'pm.caja_id')
            ->where('pm.expense_id', $gasto_id)
            ->where('expenses.user_id', $owner_id)
            ->where('cajas.user_id', $owner_id)
            ->pluck('cajas.business_unit_id')
            ->all();

        if (!count($unidades)) {
            return null;
        }

        $distintas = array_values(array_unique(array_map(function ($unidad) {
            return is_null($unidad) ? 0 : (int) $unidad;
        }, $unidades)));

        return (count($distintas) === 1 && $distintas[0] !== 0) ? $distintas[0] : null;
    }

    /**
     * Unidad de la merma de una transferencia: la de destino de la transferencia (la fotografiada en
     * `deposit_movements.to_business_unit_id` o, si falta, la de su deposito de destino).
     *
     * @param int $owner_id
     * @param int $diferencia_id  Id de `deposit_movement_differences`.
     * @return int|null
     */
    protected static function unidad_de_merma($owner_id, $diferencia_id)
    {
        $transferencia = DB::table('deposit_movement_differences as d')
            ->join('deposit_movements as m', 'm.id', '=', 'd.deposit_movement_id')
            ->where('d.id', $diferencia_id)
            ->where('d.user_id', $owner_id)
            ->where('m.user_id', $owner_id)
            ->first(['m.to_business_unit_id', 'm.to_address_id']);

        if (is_null($transferencia)) {
            return null;
        }

        if (!is_null($transferencia->to_business_unit_id)) {
            return (int) $transferencia->to_business_unit_id;
        }

        if (is_null($transferencia->to_address_id)) {
            return null;
        }

        $unidad = DB::table('addresses')->where('id', $transferencia->to_address_id)->where('user_id', $owner_id)->value('business_unit_id');

        return is_null($unidad) ? null : (int) $unidad;
    }
}
