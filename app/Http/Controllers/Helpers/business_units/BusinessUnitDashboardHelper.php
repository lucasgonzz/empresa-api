<?php

namespace App\Http\Controllers\Helpers\business_units;

use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use App\Models\BusinessUnit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tablero consolidado de unidades de negocio (mision unidades-de-negocio, c1): ventas del periodo y saldos de cajas por
 * unidad, mas la deuda de clientes consolidada.
 *
 * Por unidad se muestran VENTAS BRUTAS (neto de IVA, sin descontar notas de credito), que salen de
 * `ContabilidadRepository::ventas_brutas_por_sucursal()`. El consolidado suma esas filas en PHP (asi nunca diverge de
 * ellas), resta en una fila propia las NOTAS DE CREDITO del periodo (`ContabilidadRepository::devoluciones`; no se
 * reparten por unidad porque no tienen sucursal) y expone las "Ventas netas" = brutas - notas de credito, que es
 * exactamente el renglon "Ventas netas" del Estado de Resultados para el mismo periodo. La unidad de una venta NO se
 * graba: se deduce de su sucursal al leer.
 */
class BusinessUnitDashboardHelper
{
    /**
     * Arma el tablero del dueño para un periodo.
     *
     * @param int $owner_id
     * @param string|null $desde  'Y-m-d'.
     * @param string|null $hasta  'Y-m-d'.
     * @return array  ['unidades', 'sin_unidad', 'consolidado'].
     * @throws \DomainException  422 si el periodo es invalido.
     */
    public static function tablero($owner_id, $desde, $hasta)
    {
        self::validar_periodo($desde, $hasta);

        BusinessUnitHelper::asegurar_inicial($owner_id);

        // Unidad de cada sucursal del dueño (una consulta).
        $unidad_de_sucursal = DB::table('addresses')->where('user_id', $owner_id)->pluck('business_unit_id', 'id')->all();

        // Una fila por unidad y la fila "sin unidad", en cero.
        $filas = [];
        $unidades = BusinessUnit::where('user_id', $owner_id)->orderBy('id')->get();

        foreach ($unidades as $unidad) {
            $filas[(int) $unidad->id] = ['id' => (int) $unidad->id, 'name' => $unidad->name, 'color' => $unidad->color, 'ventas' => 0, 'cajas_pesos' => 0, 'cajas_dolares' => 0];
        }

        $sin_unidad = ['ventas' => 0, 'cajas_pesos' => 0, 'cajas_dolares' => 0];

        // Ventas: una sola consulta agrupada por sucursal; cada sucursal suma a su unidad.
        foreach (ContabilidadRepository::ventas_brutas_por_sucursal($owner_id, $desde, $hasta) as $sucursal_id => $total) {

            $unidad_id = isset($unidad_de_sucursal[$sucursal_id]) ? (int) $unidad_de_sucursal[$sucursal_id] : 0;

            if ($unidad_id && isset($filas[$unidad_id])) {
                $filas[$unidad_id]['ventas'] += $total;
            } else {
                $sin_unidad['ventas'] += $total;
            }
        }

        // Cajas: saldo por unidad y moneda (moneda 2 = dolares; null, 0 y 1 = pesos).
        foreach (DB::table('cajas')->where('user_id', $owner_id)->get(['business_unit_id', 'moneda_id', 'saldo']) as $caja) {

            $clave = ((int) $caja->moneda_id === 2) ? 'cajas_dolares' : 'cajas_pesos';
            $unidad_id = (int) $caja->business_unit_id;

            if ($unidad_id && isset($filas[$unidad_id])) {
                $filas[$unidad_id][$clave] += (float) $caja->saldo;
            } else {
                $sin_unidad[$clave] += (float) $caja->saldo;
            }
        }

        // Consolidado: suma de las filas redondeada a 2 decimales.
        $consolidado = ['ventas' => 0, 'cajas_pesos' => 0, 'cajas_dolares' => 0];

        foreach (array_merge(array_values($filas), [$sin_unidad]) as $fila) {

            foreach (array_keys($consolidado) as $clave) {
                $consolidado[$clave] += $fila[$clave];
            }
        }

        $salida = [];

        foreach ($filas as $fila) {
            $salida[] = self::redondear($fila);
        }

        $consolidado = self::redondear($consolidado);

        // Notas de credito del periodo (en pesos, sin repartir por unidad) y ventas netas = brutas - notas de credito.
        $consolidado['notas_credito'] = round(ContabilidadRepository::devoluciones($owner_id, $desde, $hasta), 2);
        $consolidado['ventas_netas'] = round($consolidado['ventas'] - $consolidado['notas_credito'], 2);

        // Deuda de clientes. El consolidado es la suma de `credit_accounts.saldo` (lo de siempre, no cambia).
        $consolidado['deuda_clientes_pesos'] = 0;
        $consolidado['deuda_clientes_dolares'] = 0;

        foreach (DB::table('credit_accounts')->where('user_id', $owner_id)->where('model_name', 'client')->get(['moneda_id', 'saldo']) as $cuenta) {

            $clave = ((int) $cuenta->moneda_id === 2) ? 'deuda_clientes_dolares' : 'deuda_clientes_pesos';
            $consolidado[$clave] += (float) $cuenta->saldo;
        }

        $consolidado['deuda_clientes_pesos'] = round($consolidado['deuda_clientes_pesos'], 2);
        $consolidado['deuda_clientes_dolares'] = round($consolidado['deuda_clientes_dolares'], 2);

        /*
         * Cuentas por unidad (c3): la deuda de cada unidad sale de los movimientos de las cuentas de clientes (la unidad de cada
         * uno, por su sucursal o por la unidad que grabó). "Sin unidad" es el consolidado menos lo de las unidades, así que el
         * total nunca diverge de `credit_accounts.saldo` (saldos anteriores sin movimientos, anclas e historia caen ahí).
         */
        $deuda = CuentaPorUnidadHelper::deuda_de_clientes_por_unidad($owner_id);
        $resto_pesos = $consolidado['deuda_clientes_pesos'];
        $resto_dolares = $consolidado['deuda_clientes_dolares'];

        foreach ($salida as $indice => $fila) {

            $pesos = isset($deuda[1][$fila['id']]) ? round($deuda[1][$fila['id']], 2) : 0;
            $dolares = isset($deuda[2][$fila['id']]) ? round($deuda[2][$fila['id']], 2) : 0;

            $salida[$indice]['deuda_clientes_pesos'] = $pesos;
            $salida[$indice]['deuda_clientes_dolares'] = $dolares;

            $resto_pesos -= $pesos;
            $resto_dolares -= $dolares;
        }

        $sin_unidad = self::redondear($sin_unidad);
        $sin_unidad['deuda_clientes_pesos'] = round($resto_pesos, 2);
        $sin_unidad['deuda_clientes_dolares'] = round($resto_dolares, 2);

        return [
            'unidades'    => $salida,
            'sin_unidad'  => $sin_unidad,
            'consolidado' => $consolidado,
        ];
    }

    /**
     * Valida el periodo: ambas fechas, desde no posterior a hasta y no mas de 366 dias.
     *
     * @param string|null $desde
     * @param string|null $hasta
     * @return void
     * @throws \DomainException
     */
    protected static function validar_periodo($desde, $hasta)
    {
        if (empty($desde) || empty($hasta)) {
            throw new \DomainException('Elegí el período (fecha desde y fecha hasta)', 422);
        }

        try {
            $inicio = Carbon::parse($desde)->startOfDay();
            $fin = Carbon::parse($hasta)->startOfDay();
        } catch (\Exception $e) {
            throw new \DomainException('Las fechas del período no son válidas', 422);
        }

        if ($inicio->gt($fin)) {
            throw new \DomainException('La fecha desde no puede ser posterior a la fecha hasta', 422);
        }

        if ($inicio->diffInDays($fin) > 366) {
            throw new \DomainException('El período no puede superar un año', 422);
        }
    }

    /**
     * Redondea a 2 decimales los importes de una fila.
     *
     * @param array $fila
     * @return array
     */
    protected static function redondear(array $fila)
    {
        foreach (['ventas', 'cajas_pesos', 'cajas_dolares'] as $clave) {
            $fila[$clave] = round($fila[$clave], 2);
        }

        return $fila;
    }
}
