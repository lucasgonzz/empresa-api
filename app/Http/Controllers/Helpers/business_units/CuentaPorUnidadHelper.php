<?php

namespace App\Http\Controllers\Helpers\business_units;

use App\Models\BusinessUnit;
use App\Models\CurrentAcount;
use Illuminate\Support\Facades\Cache;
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

    /** Prefijo de la clave de cache del "sobrante por unidad" de una cuenta (flag que decide si una venta nueva re-imputa). */
    const CLAVE_SOBRANTE = 'cuentas_por_unidad:sobrante:';


    /**
     * Fecha de activacion de las unidades de negocio del dueño: la primera `business_units.created_at` (la unidad "Principal"
     * nace en la primera lectura despues de prender la extension). Se persiste en `users.multiempresa_desde`.
     *
     * 🔴 Por que existe: la deduccion de la unidad por la SUCURSAL de una venta o una compra solo vale desde esta fecha. Al
     * prender la extension todas las sucursales caen en "Principal"; si las ventas viejas se atribuyeran a Principal pero los
     * cobros viejos (que no tienen unidad grabada) quedaran en "Sin unidad", un cliente que debia 0 mostraria Principal +1.000
     * y Sin unidad -1.000. Lo anterior queda entero en "Sin unidad" (salvo una fila con la unidad grabada).
     *
     * @param int $owner_id
     * @return string|null  'Y-m-d H:i:s', o null si el dueño no tiene unidades.
     */
    public static function fecha_de_activacion($owner_id)
    {
        $formato = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

        /*
         * 🔴 LA VERDAD ES LA COLUMNA `users.multiempresa_desde` (ronda 4). La cache (que cada actualizacion de cliente vacia con
         * `cache:clear`) no sirve para guardar una fecha de la que depende la imputacion: tras un deploy el corte saltaba a la segunda
         * unidad y "Chequear saldos" des-imputaba ventas ya cobradas. Se graba UNA vez, al crearse la primera unidad del dueño, y nunca
         * se mueve hacia adelante.
         */
        $guardada = DB::table('users')->where('id', $owner_id)->value('multiempresa_desde');

        if (!is_null($guardada) && preg_match($formato, (string) $guardada)) {
            return (string) $guardada;
        }

        // Datos previos (el dueño ya tiene unidades y la columna esta vacia): se completa con la unidad mas vieja y se guarda.
        $minima = BusinessUnit::where('user_id', $owner_id)->min('created_at');

        if (is_null($minima) || !preg_match($formato, (string) $minima)) {
            return null;
        }

        self::registrar_activacion($owner_id, $minima);

        return (string) $minima;
    }

    /**
     * Graba la fecha de activacion del dueño SOLO si todavia no tiene una (nunca la mueve).
     *
     * @param int $owner_id
     * @param \Carbon\Carbon|string $fecha  Creacion de la primera unidad.
     * @return void
     */
    public static function registrar_activacion($owner_id, $fecha)
    {
        $texto = $fecha instanceof \Carbon\Carbon ? $fecha->format('Y-m-d H:i:s') : (string) $fecha;

        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $texto)) {
            return;
        }

        DB::table('users')->where('id', $owner_id)->whereNull('multiempresa_desde')->update(['multiempresa_desde' => $texto]);
    }

    /**
     * Expresion SQL de la unidad de un movimiento. Requiere los alias de `consulta_con_unidad()`: `ca` (current_acounts),
     * `a_s` (sucursal de la venta) y `a_p` (sucursal de la compra).
     *
     * La unidad grabada manda siempre; la de la sucursal solo cuenta para movimientos con fecha >= la activacion.
     *
     * @param string|null $activacion  Resultado de `fecha_de_activacion()` (ya validado: se escribe como literal).
     * @return string
     */
    public static function expresion_unidad($activacion = null)
    {
        if (is_null($activacion)) {
            return 'ca.business_unit_id';
        }

        return "COALESCE(ca.business_unit_id, CASE WHEN ca.created_at >= '".$activacion."' THEN COALESCE(a_s.business_unit_id, a_p.business_unit_id) END)";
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
            ->selectRaw('ca.id as id, '.self::expresion_unidad(self::fecha_de_activacion($owner_id)).' as unidad')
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

        $expresion = self::expresion_unidad(self::fecha_de_activacion($owner_id));

        // Misma cuenta que `aporte_al_saldo()`: debe si hay; si no, menos el haber; las anclas aportan 0.
        $filas = self::consulta_con_unidad()
            ->where('ca.credit_account_id', $cuenta->id)
            ->where(function ($query) {
                $query->where('ca.is_provisorio', 0)->orWhereNull('ca.is_provisorio');
            })
            ->selectRaw($expresion.' as unidad, SUM(CASE WHEN ca.debe IS NOT NULL THEN ca.debe WHEN ca.haber IS NOT NULL THEN -ca.haber ELSE 0 END) as total')
            ->groupBy(DB::raw($expresion))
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

        // Fecha de corte de la unidad deducida por sucursal, serializada como `created_at` (ISO, UTC) para que el SPA compare igual.
        $activacion = self::fecha_de_activacion($owner_id);

        return [
            'activa_desde'      => is_null($activacion) ? null : \Carbon\Carbon::parse($activacion)->toJSON(),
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
        $expresion = self::expresion_unidad(self::fecha_de_activacion($owner_id));

        $filas = self::consulta_con_unidad()
            ->join('credit_accounts as cr', 'cr.id', '=', 'ca.credit_account_id')
            ->where('cr.user_id', $owner_id)
            ->where('cr.model_name', 'client')
            ->where(function ($query) {
                $query->where('ca.is_provisorio', 0)->orWhereNull('ca.is_provisorio');
            })
            ->selectRaw('cr.moneda_id as moneda, '.$expresion.' as unidad, SUM(CASE WHEN ca.debe IS NOT NULL THEN ca.debe WHEN ca.haber IS NOT NULL THEN -ca.haber ELSE 0 END) as total')
            ->groupBy('cr.moneda_id')
            ->groupBy(DB::raw($expresion))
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

    /**
     * Prende el flag MONOTONO "esta cuenta tuvo alguna vez un cobro, nota de credito o saldo inicial con unidad". Se llama al
     * crear uno. Nunca se apaga solo: asi, aunque el cobro quede imputado del todo, si despues se borra o edita la venta que
     * saldaba (y se libera un sobrante), la proxima venta de la cuenta lo ve.
     *
     * @param int $credit_account_id
     * @return void
     */
    public static function marcar_cobro_con_unidad($credit_account_id)
    {
        try {
            Cache::forever(self::CLAVE_SOBRANTE.(int) $credit_account_id, 1);
        } catch (\Throwable $e) {
            // Sin cache el flag no se guarda: la proxima lectura lo recalcula desde los datos.
        }
    }

    /**
     * ¿La cuenta tuvo alguna vez un cobro con unidad? Lee el flag de cache (sin SQL); sin flag (primera vez o cache vaciada) lo
     * calcula una vez con una lectura que NO nombra `business_unit_id` (trae los cobros de la cuenta y mira la unidad en PHP) y
     * lo guarda. Una cuenta sin cobros con unidad no paga nada mas.
     *
     * @param int $credit_account_id
     * @return bool
     */
    public static function cuenta_tuvo_cobro_con_unidad($credit_account_id)
    {
        $clave = self::CLAVE_SOBRANTE.(int) $credit_account_id;

        try {
            $guardado = Cache::get($clave);
        } catch (\Throwable $e) {
            $guardado = null;
        }

        if (!is_null($guardado)) {
            return (int) $guardado === 1;
        }

        $tuvo = self::cobros_con_unidad($credit_account_id)->count() > 0;

        try {
            Cache::forever($clave, $tuvo ? 1 : 0);
        } catch (\Throwable $e) {
            // Sin cache se vuelve a calcular en la proxima lectura.
        }

        return $tuvo;
    }

    /**
     * Los cobros (haber) de la cuenta que tienen unidad. La unidad se mira en PHP: la sentencia no nombra la columna.
     *
     * @param int $credit_account_id
     * @return \Illuminate\Support\Collection
     */
    protected static function cobros_con_unidad($credit_account_id)
    {
        return CurrentAcount::where('credit_account_id', $credit_account_id)
            ->whereNotNull('haber')
            ->get()
            ->filter(function ($cobro) {
                return !is_null($cobro->business_unit_id);
            })
            ->values();
    }

    /**
     * ¿Hay en la cuenta un cobro con unidad con SOBRANTE real (haber - imputado > 0)? Se calcula en cada venta, sin cachear, solo si
     * la cuenta tuvo alguna vez un cobro con unidad: dos consultas livianas y ningun sobrante queda sin imputar.
     *
     * @param int $credit_account_id
     * @return bool
     */
    public static function tiene_sobrante_por_unidad($credit_account_id)
    {
        if (!self::cuenta_tuvo_cobro_con_unidad($credit_account_id)) {
            return false;
        }

        $con_unidad = self::cobros_con_unidad($credit_account_id);

        if (!$con_unidad->count()) {
            return false;
        }

        $imputado = DB::table('pagado_por')
            ->whereIn('haber_id', $con_unidad->pluck('id')->all())
            ->selectRaw('haber_id, SUM(pagado) as total')
            ->groupBy('haber_id')
            ->pluck('total', 'haber_id')
            ->all();

        foreach ($con_unidad as $cobro) {

            $pagado = isset($imputado[$cobro->id]) ? (float) $imputado[$cobro->id] : 0.0;

            if ((float) $cobro->haber - $pagado > 0.005) {
                return true;
            }
        }

        return false;
    }
}
