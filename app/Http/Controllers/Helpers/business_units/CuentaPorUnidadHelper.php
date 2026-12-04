<?php

namespace App\Http\Controllers\Helpers\business_units;

use App\Models\BusinessUnit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cuentas por unidad (mision cuentas-por-unidad, c3): el saldo de una cuenta corriente repartido por unidad de negocio.
 *
 * 🔴 PRINCIPIO: la cadena de saldos NO se parte. El saldo de cada unidad es una LECTURA derivada de los mismos movimientos
 * y el consolidado es siempre `credit_accounts.saldo` (lo que el sistema ya muestra). Lo que no se puede asignar a una
 * unidad (historia anterior a prender la extension, anclas, importaciones) cae en "Sin unidad" por construccion, porque
 * `sin_unidad = consolidado - suma de unidades`.
 *
 * REGLA DE UNIDAD DE UN MOVIMIENTO (unica, la define `expresion_unidad()`):
 *   COALESCE(current_acounts.business_unit_id, unidad de la sucursal de su venta, unidad de la sucursal de su compra)
 * Se graba SOLO en los movimientos sin documento con sucursal (cobros y pagos, NC, ND, saldo inicial); ventas y compras la
 * deducen de su sucursal al leer, igual que el tablero de c1.
 *
 * Este helper solo LEE (salvo validar): nada de lo que hace corre si el pedido o la fila no traen una unidad.
 */
class CuentaPorUnidadHelper
{
    /** Texto del 422 de una unidad que no es del dueño o de un dueño sin la extension. */
    const MSG_UNIDAD_AJENA = 'La unidad de negocio elegida no es de este negocio.';

    /**
     * Expresion SQL de la unidad de un movimiento. Requiere los alias de `consulta_con_unidad()`: `ca` (current_acounts),
     * `a_s` (sucursal de la venta) y `a_p` (sucursal de la compra).
     *
     * @return string
     */
    public static function expresion_unidad()
    {
        return 'COALESCE(ca.business_unit_id, a_s.business_unit_id, a_p.business_unit_id)';
    }

    /**
     * Consulta base sobre `current_acounts as ca` con los joins necesarios para deducir la unidad de cada movimiento por la
     * sucursal de su venta o de su compra.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public static function consulta_con_unidad()
    {
        return DB::table('current_acounts as ca')
            ->leftJoin('sales as s', 's.id', '=', 'ca.sale_id')
            ->leftJoin('addresses as a_s', 'a_s.id', '=', 's.address_id')
            ->leftJoin('provider_orders as po', 'po.id', '=', 'ca.provider_order_id')
            ->leftJoin('addresses as a_p', 'a_p.id', '=', 'po.address_id');
    }

    /**
     * Unidad de cada movimiento pedido (una consulta). Solo mira movimientos de cuentas del dueño.
     *
     * @param int $owner_id
     * @param array $ids  Ids de `current_acounts`.
     * @return array  [current_acount_id => business_unit_id|null]; un id que no es del dueño no aparece.
     */
    public static function unidades_de_movimientos($owner_id, array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if (!count($ids)) {
            return [];
        }

        $filas = self::consulta_con_unidad()
            ->join('credit_accounts as cr', 'cr.id', '=', 'ca.credit_account_id')
            ->where('cr.user_id', $owner_id)
            ->whereIn('ca.id', $ids)
            ->selectRaw('ca.id as id, '.self::expresion_unidad().' as unidad')
            ->get();

        $resultado = [];

        foreach ($filas as $fila) {
            $resultado[(int) $fila->id] = is_null($fila->unidad) ? null : (int) $fila->unidad;
        }

        return $resultado;
    }

    /**
     * Saldos de una cuenta corriente por unidad.
     *
     * @param int $owner_id
     * @param int $credit_account_id
     * @return array  ['credit_account_id', 'moneda_id', 'unidades' => [{id, name, color, saldo}], 'sin_unidad', 'consolidado'].
     * @throws \DomainException  404 si la cuenta no es del dueño.
     */
    public static function saldos_de_cuenta($owner_id, $credit_account_id)
    {
        $cuenta = DB::table('credit_accounts')->where('id', (int) $credit_account_id)->where('user_id', $owner_id)->first();

        if (is_null($cuenta)) {
            throw new \DomainException('No existe esa cuenta corriente', 404);
        }

        BusinessUnitHelper::asegurar_inicial($owner_id);

        // Misma cuenta que `aporte_al_saldo()`: debe si hay; si no, menos el haber; las anclas aportan 0.
        $filas = self::consulta_con_unidad()
            ->where('ca.credit_account_id', $cuenta->id)
            ->where(function ($query) {
                $query->where('ca.is_provisorio', 0)->orWhereNull('ca.is_provisorio');
            })
            ->selectRaw(self::expresion_unidad().' as unidad, SUM(CASE WHEN ca.debe IS NOT NULL THEN ca.debe WHEN ca.haber IS NOT NULL THEN -ca.haber ELSE 0 END) as total')
            ->groupBy(DB::raw(self::expresion_unidad()))
            ->get();

        $por_unidad = [];

        foreach ($filas as $fila) {
            if (!is_null($fila->unidad)) {
                $por_unidad[(int) $fila->unidad] = (float) $fila->total;
            }
        }

        $consolidado = round((float) $cuenta->saldo, 2);
        $suma = 0.0;
        $unidades = [];

        foreach (BusinessUnit::where('user_id', $owner_id)->orderBy('id')->get() as $unidad) {

            $saldo = isset($por_unidad[(int) $unidad->id]) ? round($por_unidad[(int) $unidad->id], 2) : 0.0;

            $suma += $saldo;

            $unidades[] = ['id' => (int) $unidad->id, 'name' => $unidad->name, 'color' => $unidad->color, 'saldo' => $saldo];
        }

        return [
            'credit_account_id' => (int) $cuenta->id,
            'moneda_id'         => is_null($cuenta->moneda_id) ? 1 : (int) $cuenta->moneda_id,
            'unidades'          => $unidades,
            'sin_unidad'        => round($consolidado - $suma, 2),
            'consolidado'       => $consolidado,
        ];
    }

    /**
     * Unidades del dueño para los formularios de cobro.
     *
     * @param int $owner_id
     * @return array  [{id, name, color}].
     */
    public static function opciones($owner_id)
    {
        BusinessUnitHelper::asegurar_inicial($owner_id);

        $opciones = [];

        foreach (BusinessUnit::where('user_id', $owner_id)->orderBy('id')->get() as $unidad) {
            $opciones[] = ['id' => (int) $unidad->id, 'name' => $unidad->name, 'color' => $unidad->color];
        }

        return $opciones;
    }

    /**
     * Valida la unidad que trae un pedido: tiene que ser del dueño Y el dueño tener `multiempresa`. Solo se llama cuando el
     * pedido trae una unidad (sin unidad no se consulta nada).
     *
     * @param int $owner_id
     * @param int|string $business_unit_id
     * @return \App\Models\BusinessUnit
     * @throws \Illuminate\Validation\ValidationException  422 con el texto exacto.
     */
    public static function validar_unidad_del_pedido($owner_id, $business_unit_id)
    {
        $unidad = null;

        if (MultiempresaGate::owner_enabled($owner_id) && is_numeric($business_unit_id)) {
            $unidad = BusinessUnit::where('id', (int) $business_unit_id)->where('user_id', $owner_id)->first();
        }

        if (is_null($unidad)) {
            throw ValidationException::withMessages(['cuenta_corriente' => self::MSG_UNIDAD_AJENA]);
        }

        return $unidad;
    }

    /**
     * Un pago de una unidad no puede ir dirigido a movimientos de otra: valida `to_pay` y `to_pay_ids` contra la unidad del
     * pago.
     *
     * @param int $owner_id
     * @param \App\Models\BusinessUnit $unidad  Unidad del pago.
     * @param array $ids_dirigidos  Ids de los movimientos elegidos.
     * @return void
     * @throws \Illuminate\Validation\ValidationException  422 con los nombres reales de las dos unidades.
     */
    public static function validar_movimientos_dirigidos($owner_id, $unidad, array $ids_dirigidos)
    {
        $unidades = self::unidades_de_movimientos($owner_id, $ids_dirigidos);

        foreach ($ids_dirigidos as $id) {

            $id = (int) $id;

            if (!array_key_exists($id, $unidades) || (int) $unidades[$id] === (int) $unidad->id) {
                continue;
            }

            $nombre = 'Sin unidad';

            if (!is_null($unidades[$id])) {
                $otra = BusinessUnit::where('id', $unidades[$id])->where('user_id', $owner_id)->first();
                $nombre = is_null($otra) ? 'Sin unidad' : $otra->name;
            }

            throw ValidationException::withMessages(['cuenta_corriente' => 'El movimiento elegido es de la unidad «'.$nombre.'» y el pago es de «'.$unidad->name.'». Elegí la misma unidad.']);
        }
    }

    /**
     * Deuda de los clientes del dueño por unidad y moneda (tablero).
     *
     * @param int $owner_id
     * @return array  [moneda_id => [business_unit_id => saldo]] (moneda 2 = dolares; el resto, pesos).
     */
    public static function deuda_de_clientes_por_unidad($owner_id)
    {
        $filas = self::consulta_con_unidad()
            ->join('credit_accounts as cr', 'cr.id', '=', 'ca.credit_account_id')
            ->where('cr.user_id', $owner_id)
            ->where('cr.model_name', 'client')
            ->where(function ($query) {
                $query->where('ca.is_provisorio', 0)->orWhereNull('ca.is_provisorio');
            })
            ->selectRaw('cr.moneda_id as moneda, '.self::expresion_unidad().' as unidad, SUM(CASE WHEN ca.debe IS NOT NULL THEN ca.debe WHEN ca.haber IS NOT NULL THEN -ca.haber ELSE 0 END) as total')
            ->groupBy('cr.moneda_id')
            ->groupBy(DB::raw(self::expresion_unidad()))
            ->get();

        $resultado = [1 => [], 2 => []];

        foreach ($filas as $fila) {

            if (is_null($fila->unidad)) {
                continue;
            }

            $moneda = ((int) $fila->moneda === 2) ? 2 : 1;
            $unidad = (int) $fila->unidad;

            $resultado[$moneda][$unidad] = (isset($resultado[$moneda][$unidad]) ? $resultado[$moneda][$unidad] : 0) + (float) $fila->total;
        }

        return $resultado;
    }
}
