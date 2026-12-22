<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\Helpers\UserHelper;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Opción del comercio "contar en la caja del día lo cobrado de las ventas pendientes de entrega"
 * (`users.cobros_por_entregar_en_fecha_de_cobro`, misión soporte-t211-m85).
 *
 * Regla única que consumen Ventas del día (y sus Excel), Flujo de caja y la caja vieja:
 *
 *   apagada (default) -> sólo cuentan las ventas `terminada = 1`. Es el SQL de siempre.
 *   prendida          -> cuentan también las ventas PENDIENTES DE ENTREGA reconocibles
 *                        (`terminada = 0`, con `fecha_entrega`, y que no sean de chequeo de depósito:
 *                        `to_check` / `checked`, que todavía no generaron cuenta corriente ni caja).
 *
 * La fecha de cada una sigue siendo la de siempre (`created_at`): marcar la venta como entregada no
 * mueve ningún día.
 */
class CobrosPorEntregarHelper
{
    /**
     * Resultado memoizado de "¿existe current_acounts.cobro_al_vender_sale_id?". null = sin preguntar.
     *
     * @var bool|null
     */
    private static $hay_columna_de_marca = null;

    /**
     * Indica si el comercio tiene prendida la opción. Siempre se resuelve al dueño.
     * Devuelve false si no hay usuario o si la columna todavía no existe (deploy antes de migrar).
     *
     * @param User|int|null $user Usuario, id de usuario o null para el de la sesión.
     * @return bool
     */
    public static function activo($user = null): bool
    {
        if (is_null($user)) {
            $user = UserHelper::user(true);
        } elseif (is_numeric($user)) {
            $user = User::find($user);
        }

        if (is_null($user)) {
            return false;
        }

        if ($user->owner_id) {
            $user = User::find($user->owner_id);
            if (is_null($user)) {
                return false;
            }
        }

        return (bool) $user->cobros_por_entregar_en_fecha_de_cobro;
    }

    /**
     * Aplica a la query de ventas el criterio de "terminada" según la opción del comercio.
     * Apagada: el mismo `where terminada = 1` de siempre. Prendida: terminada o pendiente reconocible.
     *
     * @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query Query de ventas.
     * @param User|int|null $user Usuario o dueño del reporte (null = el de la sesión).
     * @param string $tabla Nombre o alias de la tabla de ventas en la query.
     * @return mixed La misma query.
     */
    public static function aplicar_filtro_de_terminada($query, $user = null, string $tabla = 'sales')
    {
        if (!self::activo($user)) {
            return $query->where($tabla.'.terminada', 1);
        }

        return $query->where(function ($q) use ($tabla) {
            $q->where($tabla.'.terminada', 1)
              ->orWhere(function ($pendiente) use ($tabla) {
                  $pendiente->where($tabla.'.terminada', 0)
                            ->whereNotNull($tabla.'.fecha_entrega')
                            ->whereRaw('COALESCE('.$tabla.'.to_check, 0) = 0')
                            ->whereRaw('COALESCE('.$tabla.'.checked, 0) = 0');
              });
        });
    }

    /**
     * Indica si la tabla current_acounts ya tiene la marca del cobro al vender. El deploy sube los
     * archivos antes de migrar: sin la columna el código no la lee ni la escribe. Memoizado.
     *
     * @return bool
     */
    public static function hay_columna_de_cobro_al_vender(): bool
    {
        if (is_null(self::$hay_columna_de_marca)) {
            self::$hay_columna_de_marca = Schema::hasColumn('current_acounts', 'cobro_al_vender_sale_id');
        }

        return self::$hay_columna_de_marca;
    }

    /**
     * Borra la memoización (tests que migran en medio del proceso).
     *
     * @return void
     */
    public static function olvidar(): void
    {
        self::$hay_columna_de_marca = null;
    }
}
