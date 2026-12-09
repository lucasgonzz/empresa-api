<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\CommonLaravel\Helpers\Numbers;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Models\Cuota;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Descuento automático por medio de pago, SÓLO INFORMATIVO, para el pie del ticket de venta
 * (misión soporte-t221-m60, ticket de soporte #221).
 *
 * El descuento por pagar en Efectivo o Transferencia ya está adentro de los precios y del total de
 * la venta: este helper nunca lo resta. Sólo averigua, con lo que quedó GUARDADO en la venta, qué
 * porcentaje e importe se descontaron, para imprimir "Incluye descuento por pago en Efectivo (5%): $5,00".
 *
 * Reglas de cálculo (la primera que aplique por cada fila del pivot):
 *  - R1 conservado: `auto_discount_amount` > 0 (lo guarda el reparto de un pago mixto).
 *  - R2 legado: `discount_amount` > 0 (pivot histórico con el importe explícito).
 *  - R3 medio único calculado: una sola fila de pivot sin importe y con `0 < discount_percentage < 100`;
 *    importe = sub_total x pct / (100 - pct). Si `sub_total` trae factores adentro (descuentos o
 *    recargos directo a renglones) o no es un número positivo, se informa el porcentaje SIN importe.
 *
 * Nunca se usa la configuración actual de descuentos: una reimpresión muestra lo que pasó al vender.
 *
 * Compatibilidad: las dos columnas `auto_*` del pivot pueden no existir todavía (base sin migrar);
 * toda lectura y escritura pasa por la guarda `hay_columnas()`.
 */
class DescuentoAutomaticoDelTicketHelper
{
    /** Tabla pivot de medios de pago de la venta. */
    const TABLA = 'current_acount_payment_method_sale';

    /** Columnas informativas nuevas del pivot. */
    const COLUMNA_IMPORTE = 'auto_discount_amount';
    const COLUMNA_PORCENTAJE = 'auto_discount_percentage';

    /**
     * Memo de la guarda de esquema (null = todavía no se preguntó).
     *
     * @var bool|null
     */
    protected static $existen_columnas = null;

    /**
     * ¿La tabla pivot ya tiene las dos columnas `auto_*`? Se pregunta una sola vez por proceso.
     *
     * @return bool
     */
    public static function hay_columnas()
    {
        if (is_null(self::$existen_columnas)) {
            self::$existen_columnas = Schema::hasColumn(self::TABLA, self::COLUMNA_IMPORTE)
                && Schema::hasColumn(self::TABLA, self::COLUMNA_PORCENTAJE);
        }

        return self::$existen_columnas;
    }

    /**
     * Borra el memo de la guarda (lo usa el test que esconde y devuelve las columnas).
     *
     * @return void
     */
    public static function olvidar_esquema()
    {
        self::$existen_columnas = null;
    }

    /**
     * Las columnas de un `withPivot()` con las dos `auto_*` agregadas SÓLO si la base ya las tiene.
     *
     * @param  array  $columnas  Las columnas de siempre del pivot.
     * @return array
     */
    public static function columnas_pivot($columnas)
    {
        if (self::hay_columnas()) {
            $columnas[] = self::COLUMNA_IMPORTE;
            $columnas[] = self::COLUMNA_PORCENTAJE;
        }

        return $columnas;
    }

    /**
     * Conserva, en las columnas informativas del pivot, el descuento que ya trae cada fila del
     * reparto de un pago mixto (`selected_payment_methods[].discount_amount`).
     *
     * Suma por medio de pago y escribe en la PRIMERA fila del pivot de ese medio para no duplicar
     * si el reparto repite el método. Sólo toca las dos columnas nuevas: `amount`, `discount_amount`
     * y `discount_percentage` quedan como los dejó `attach_payment_methods()`.
     *
     * @param  \App\Models\Sale  $sale   Venta ya guardada con sus pivots.
     * @param  array             $filas  Filas del reparto tal como llegan en el request.
     * @return void
     */
    public static function conservar_descuentos_del_reparto($sale, $filas)
    {
        if (!self::hay_columnas() || !is_array($filas)) {
            return;
        }

        // Descuento acumulado, y cuota de la primera fila, por medio de pago.
        $importes_por_metodo = [];
        $cuotas_por_metodo = [];

        foreach ($filas as $fila) {
            if (
                !is_array($fila)
                || empty($fila['current_acount_payment_method_id'])
                || !isset($fila['discount_amount'])
                || !is_numeric($fila['discount_amount'])
                || (float) $fila['discount_amount'] <= 0
            ) {
                continue;
            }

            $metodo_id = (int) $fila['current_acount_payment_method_id'];

            if (!isset($importes_por_metodo[$metodo_id])) {
                $importes_por_metodo[$metodo_id] = 0;
                $cuotas_por_metodo[$metodo_id] = !empty($fila['cuota_id']) ? $fila['cuota_id'] : null;
            }

            $importes_por_metodo[$metodo_id] += (float) $fila['discount_amount'];
        }

        foreach ($importes_por_metodo as $metodo_id => $importe) {
            $pivot = DB::table(self::TABLA)
                ->where('sale_id', $sale->id)
                ->where('current_acount_payment_method_id', $metodo_id)
                ->orderBy('id')
                ->first();

            if (!$pivot) {
                continue;
            }

            // Porcentaje: la regla del medio vigente ahora (se guarda UNA vez, al vender); si no hay,
            // el descuento de la cuota elegida; si no, queda sin porcentaje.
            $porcentaje = SaleHelper::resolver_descuento_recargo_metodo_pago($sale->user_id, $metodo_id, null);

            if (is_null($porcentaje) || $porcentaje <= 0) {
                $porcentaje = null;

                if (!is_null($cuotas_por_metodo[$metodo_id])) {
                    $cuota = Cuota::find($cuotas_por_metodo[$metodo_id]);

                    if ($cuota && (float) $cuota->descuento > 0) {
                        $porcentaje = (float) $cuota->descuento;
                    }
                }
            }

            DB::table(self::TABLA)
                ->where('id', $pivot->id)
                ->update([
                    self::COLUMNA_IMPORTE => round($importe, 2),
                    self::COLUMNA_PORCENTAJE => $porcentaje,
                ]);
        }
    }

    /**
     * Aplica las reglas R1, R2 y R3 y devuelve una entrada por medio con descuento automático.
     *
     * @param  \App\Models\Sale  $sale  Venta con `current_acount_payment_methods` (y `discounts` / `surchages`).
     * @return array  Lista de ['medio' => string, 'porcentaje' => float|null, 'importe' => float|null].
     */
    public static function renglones($sale)
    {
        $renglones = [];

        $medios = $sale->current_acount_payment_methods;

        if (!$medios || !count($medios)) {
            return $renglones;
        }

        foreach ($medios as $medio) {
            $pivot = $medio->pivot;

            $auto_importe = self::numero_positivo($pivot->auto_discount_amount);
            $legado_importe = self::numero_positivo($pivot->discount_amount);
            $porcentaje_guardado = self::numero_positivo($pivot->discount_percentage);

            // R1: descuento conservado por el reparto.
            if (!is_null($auto_importe)) {
                $renglones[] = [
                    'medio' => $medio->name,
                    'porcentaje' => self::numero_positivo($pivot->auto_discount_percentage),
                    'importe' => $auto_importe,
                ];
                continue;
            }

            // R2: importe explícito histórico.
            if (!is_null($legado_importe)) {
                $renglones[] = [
                    'medio' => $medio->name,
                    'porcentaje' => $porcentaje_guardado,
                    'importe' => $legado_importe,
                ];
                continue;
            }

            // R3: medio único, se calcula con lo guardado en la venta.
            if (count($medios) === 1 && !is_null($porcentaje_guardado) && $porcentaje_guardado < 100) {
                $renglones[] = [
                    'medio' => $medio->name,
                    'porcentaje' => $porcentaje_guardado,
                    'importe' => self::importe_calculado($sale, $porcentaje_guardado),
                ];
            }
        }

        return $renglones;
    }

    /**
     * Los textos de la línea informativa, o [] si el negocio no activó la opción.
     *
     * @param  \App\Models\Sale  $sale
     * @param  \App\Models\User  $user  Dueño del negocio (con `sale_ticket_show_payment_discount`).
     * @return array<int,string>
     */
    public static function textos($sale, $user)
    {
        if (!$user || !$user->sale_ticket_show_payment_discount) {
            return [];
        }

        $textos = [];

        foreach (self::renglones($sale) as $renglon) {
            $texto = 'Incluye descuento por pago en '.$renglon['medio'];

            if (!is_null($renglon['porcentaje'])) {
                $texto .= ' ('.self::porcentaje_es($renglon['porcentaje']).'%)';
            }

            if (!is_null($renglon['importe'])) {
                $texto .= ': $'.Numbers::price($renglon['importe']);
            }

            $textos[] = $texto;
        }

        return $textos;
    }

    /**
     * Importe del caso R3: sub_total x pct / (100 - pct), o null si la cuenta no sería exacta.
     *
     * @param  \App\Models\Sale  $sale
     * @param  float             $porcentaje
     * @return float|null
     */
    protected static function importe_calculado($sale, $porcentaje)
    {
        $sub_total = self::numero_positivo($sale->sub_total);

        if (is_null($sub_total)) {
            return null;
        }

        // Con descuentos o recargos aplicados directo a los renglones, sub_total los trae adentro.
        $tiene_descuentos = $sale->aplicar_descuentos_directo_a_items && count($sale->discounts) > 0;
        $tiene_recargos = $sale->aplicar_recargos_directo_a_items && count($sale->surchages) > 0;

        if ($tiene_descuentos || $tiene_recargos) {
            return null;
        }

        return round($sub_total * $porcentaje / (100 - $porcentaje), 2);
    }

    /**
     * Devuelve el valor como float si es numérico y mayor que cero; si no, null.
     *
     * @param  mixed  $valor
     * @return float|null
     */
    protected static function numero_positivo($valor)
    {
        if (is_numeric($valor) && (float) $valor > 0) {
            return (float) $valor;
        }

        return null;
    }

    /**
     * Porcentaje sin ceros de más y con coma decimal (5 -> "5", 2.5 -> "2,5").
     *
     * @param  float  $porcentaje
     * @return string
     */
    protected static function porcentaje_es($porcentaje)
    {
        $texto = rtrim(rtrim(number_format((float) $porcentaje, 2, ',', ''), '0'), ',');

        return $texto === '' ? '0' : $texto;
    }
}
