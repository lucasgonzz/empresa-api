<?php

namespace App\Http\Controllers\Helpers;

use App\Models\CurrentAcountPaymentMethod;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;

/**
 * Punto central de los reportes para resolver a qué método de pago va un monto.
 *
 * Historia (ticket 177, misión m51): los reportes usaban el id fijo 3 ("Efectivo" del seeder
 * de fábrica) para lo que no tenía método, y reventaban con "Undefined offset: 3" en las bases
 * donde ese método no existe (o se borró). Regla única:
 *  - sin método (null / 0): va a Efectivo (id 3) si existe; si no, al bucket "Sin método de pago / Otros" (id 0).
 *  - método cargado que no existe en el catálogo (borrado): siempre al bucket Otros (id 0).
 *  - método existente: se suma a su propio id, igual que siempre.
 */
class ReportPaymentMethodHelper {

    /** Id histórico al que se mandaba lo que no tenía método (Efectivo del seeder de fábrica). */
    const LEGACY_DEFAULT_METHOD_ID = 3;

    /** Id del bucket explícito "Sin método de pago / Otros". */
    const NO_METHOD_ID = 0;

    /** Rótulo del bucket explícito. */
    const NO_METHOD_NAME = 'Sin método de pago / Otros';

    /**
     * Resuelve en qué clave del reparto cae un id de método de pago.
     *
     * @param array $payment_methods Reparto armado por PerformanceHelper::get_payment_methods() (clave = id).
     * @param mixed $payment_method_id Id guardado en la venta/gasto/cobro (puede ser null, 0 o inexistente).
     * @return int Clave a usar en el reparto (0 = bucket Otros).
     */
    static function resolve_method_id(array $payment_methods, $payment_method_id): int {

        // Id normalizado a entero (null y '' pasan a 0).
        $method_id = (int) $payment_method_id;

        // Sin método: Efectivo si el catálogo lo tiene (conserva los números históricos), si no Otros.
        if ($method_id === self::NO_METHOD_ID) {
            return isset($payment_methods[self::LEGACY_DEFAULT_METHOD_ID])
                ? self::LEGACY_DEFAULT_METHOD_ID
                : self::NO_METHOD_ID;
        }

        // Método que ya no existe en el catálogo: bucket Otros.
        if (!isset($payment_methods[$method_id])) {
            return self::NO_METHOD_ID;
        }

        return $method_id;
    }

    /**
     * Suma un monto al reparto por método, sin romper si el id no existe.
     * Para ids existentes equivale al "+=" de siempre.
     *
     * @param array $payment_methods Reparto por referencia (clave = id de método).
     * @param mixed $payment_method_id Id del método guardado (null, 0 o inexistente van a Efectivo/Otros).
     * @param mixed $amount Monto a sumar.
     * @return void
     */
    static function add_amount(array &$payment_methods, $payment_method_id, $amount): void {

        // Clave de destino según la regla única.
        $method_id = self::resolve_method_id($payment_methods, $payment_method_id);

        // El bucket Otros aparece sólo si recibe plata (no ensucia los repartos sin datos raros).
        if ($method_id === self::NO_METHOD_ID && (float) $amount == 0) {
            return;
        }

        // Alta perezosa del bucket con la misma forma que get_payment_methods().
        if (!isset($payment_methods[$method_id])) {
            $payment_methods[$method_id] = [
                'id'        => self::NO_METHOD_ID,
                'nombre'    => self::NO_METHOD_NAME,
                'total'     => 0,
            ];
        }

        $payment_methods[$method_id]['total'] += $amount;
    }

    /**
     * Id al que las consultas SQL mandan lo que no tiene método: 3 si existe, si no 0.
     * Sin caché estática a propósito (los tests borran el 3 dentro de una transacción).
     *
     * @return int
     */
    static function legacy_default_method_id(): int {
        return CurrentAcountPaymentMethod::where('id', self::LEGACY_DEFAULT_METHOD_ID)->exists()
            ? self::LEGACY_DEFAULT_METHOD_ID
            : self::NO_METHOD_ID;
    }

    /**
     * Indica si el id corresponde al bucket "Sin método de pago / Otros".
     *
     * @param mixed $payment_method_id
     * @return bool
     */
    static function is_no_method($payment_method_id): bool {
        return (int) $payment_method_id === self::NO_METHOD_ID;
    }

    /**
     * Agrega a un snapshot de CompanyPerformance el ítem sintético del bucket Otros en las
     * relaciones ingresos_mostrador, ingresos_cuenta_corriente y gastos. Las relaciones
     * belongsToMany hacen inner join con el catálogo, así que la fila con método 0 no se lee sola.
     * Los snapshots viejos no tienen filas con método 0: no se les agrega nada.
     *
     * @param \App\Models\CompanyPerformance $company_performance Snapshot ya persistido.
     * @return void
     */
    static function append_no_method_items($company_performance): void {

        // Relación => tabla pivote donde se guarda el monto.
        $relations = [
            'ingresos_mostrador'        => 'company_performance_ingresos_mostrador',
            'ingresos_cuenta_corriente' => 'company_performance_ingresos_cuenta_corriente',
            'gastos'                    => 'company_performance_gasto',
        ];

        foreach ($relations as $relation => $pivot_table) {

            // Fila del bucket Otros de este snapshot, si existe.
            $rows = DB::table($pivot_table)
                        ->where('company_performance_id', $company_performance->id)
                        ->where('current_acount_payment_method_id', self::NO_METHOD_ID);

            if (!$rows->exists()) {
                continue;
            }

            // Monto del bucket.
            $amount = (float) $rows->sum('amount');

            // Ítem no persistido con la forma que lee la SPA: {id, name, pivot:{amount}}.
            $item = new CurrentAcountPaymentMethod();
            $item->forceFill([
                'id'    => self::NO_METHOD_ID,
                'name'  => self::NO_METHOD_NAME,
            ]);
            $item->setRelation('pivot', new Pivot([
                'company_performance_id'            => $company_performance->id,
                'current_acount_payment_method_id'  => self::NO_METHOD_ID,
                'amount'                            => $amount,
            ]));

            // Se carga la relación si todavía no lo está y se agrega el ítem al final.
            if (!$company_performance->relationLoaded($relation)) {
                $company_performance->load($relation);
            }
            $company_performance->getRelation($relation)->push($item);
        }
    }
}
