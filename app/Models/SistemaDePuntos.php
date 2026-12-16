<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * La configuración del programa de puntos de un comercio.
 *
 * El invariante "un solo programa activo por user_id" NO está en la base (no hay unique en
 * `user_id`, ver la migración): lo sostiene SistemaDePuntosController al guardar. La tabla
 * es plural a propósito para poder tener varios el día que se quieran.
 */
class SistemaDePuntos extends Model
{
    protected $guarded = [];

    /*
     * 🔴 OBLIGATORIO. Laravel derivaria 'sistema_de_puntos' para esta clase, y la tabla es
     * PLURAL desde el dia uno (decision de Lucas, 21/8/2026: hedge para poder tener varios
     * programas sin un backfill sobre las bases de los clientes).
     */
    protected $table = 'sistemas_de_puntos';

    function scopeWithAll($q) {
        $q->with('price_types');

        if (self::soporta_filtro_por_medio_de_pago()) {
            $q->with('current_acount_payment_methods');
        }
    }

    public static function soporta_filtro_por_medio_de_pago(): bool
    {
        // El código puede llegar antes de que el despliegue ejecute las migraciones.
        return Schema::hasTable('puntos_reglas_de_venta');
    }

    function price_types() {
        /*
         * 🔴 Los tres argumentos van a mano: el default de Laravel seria la tabla
         * 'price_type_sistema_de_punto' (singular) y la tabla se llama en plural.
         */
        return $this->belongsToMany(
            PriceType::class,
            'price_type_sistema_de_puntos',
            'sistema_de_puntos_id',
            'price_type_id'
        )->withPivot('multiplicador');
    }

    /**
     * Los medios de pago elegidos por el programa (filtro por medio de pago).
     *
     * El pivot trae `puntos_por_tramo`: la tasa propia del medio en puntos por tramo absolutos,
     * o null para "la tasa del programa". Los tres argumentos van a mano porque la tabla pivot
     * no sigue el nombre que derivaría Laravel.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    function current_acount_payment_methods() {
        return $this->belongsToMany(
            CurrentAcountPaymentMethod::class,
            'current_acount_payment_method_sistema_de_puntos',
            'sistema_de_puntos_id',
            'current_acount_payment_method_id'
        )->withPivot('puntos_por_tramo');
    }
}
