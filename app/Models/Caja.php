<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Caja registradora / arqueo del comercio.
 * `users`: empleados que pueden usar la caja en ventas y cobros.
 * `treasury_users`: empleados que ven la caja en el módulo de tesorería; si está vacío, el front usa `users`.
 */
class Caja extends Model
{
    protected $guarded = [];

    /**
     * Casts de columnas de liquidación/comisión (Grupo 223 · Prompt 01).
     * `comision_iva_incluido` como boolean para que el front reciba true/false, no 0/1.
     */
    protected $casts = [
        'comision_porcentaje'    => 'float',
        'comision_iva_alicuota'  => 'float',
        'comision_iva_incluido'  => 'boolean',
        // Caja que los empleados pueden usar como DESTINO de transferencias aunque no la vean (apagada por defecto).
        'recibe_transferencias_de_empleados' => 'boolean',
    ];

    /**
     * Eager load estándar para respuestas API (fullModel / index).
     *
     * @param \Illuminate\Database\Eloquent\Builder $q
     * @return void
     */
    function scopeWithAll($q) {
        $q->with('current_acount_payment_methods', 'users', 'treasury_users', 'employee', 'expense_concept', 'liquidacion_configs', 'addresses');
    }

    /**
     * Concepto de gasto configurado para el gasto automático que genera la comisión de esta caja.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    function expense_concept() {
        return $this->belongsTo(ExpenseConcept::class);
    }

    /**
     * Overrides de liquidación/comisión por método de pago dentro de esta caja.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    function liquidacion_configs() {
        return $this->hasMany(CajaLiquidacionConfig::class);
    }

    function current_acount_payment_methods() {
        return $this->belongsToMany(CurrentAcountPaymentMethod::class);
    }

    /**
     * Empleados con permiso de uso en vender y selectores de caja por método de pago.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    function users() {
        return $this->belongsToMany(User::class);
    }

    /**
     * Empleados que pueden ver la caja en el listado de tesorería (tabla de cajas).
     * Tabla pivot: `caja_treasury_user`. Lista vacía en API implica fallback a `users` en el cliente.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    function treasury_users() {
        return $this->belongsToMany(User::class, 'caja_treasury_user');
    }

    function employee() {
        return $this->belongsTo(User::class, 'employee_id');
    }

    /**
     * Sucursal/deposito de la caja (columna `cajas.address_id`, migracion
     * 2025_11_07_154645_add_address_id_to_cajas_table).
     *
     * 🔴 No la borres por "no la usa nadie": la usa el buscador general. Sin este metodo,
     * GlobalSearchQueryHelper::valid_relation_props() descarta la relacion con method_exists() y
     * EN SILENCIO, asi que "Sucursal" se ve tildada en el desplegable de Cajas y no filtra nada.
     * El nombre tiene que seguir siendo la key sin el sufijo `_id`, en snake_case.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    function address() {
        return $this->belongsTo(Address::class, 'address_id');
    }

    /**
     * Sucursales ADICIONALES donde también se usa la caja (tabla pivote `address_caja`). La sucursal
     * propia sigue siendo `address_id`; acá van las otras. Sin filas, la caja conserva su alcance.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    function addresses() {
        return $this->belongsToMany(Address::class);
    }
}
