<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cuenta del plan de cuentas de un dueño (mision contabilidad-nucleo, b1).
 *
 * Las cuentas padre (`is_postable` = 0) solo agrupan; las imputables reciben renglones de asientos.
 * `is_system` = 1 marca las que algun rol de operacion necesita (no se borran).
 */
class AccountingAccount extends Model
{
    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'is_postable' => 'integer',
        'is_active'   => 'integer',
        'is_system'   => 'integer',
    ];

    /**
     * Sin relaciones que cargar: el plan se expone plano (el arbol se arma por `parent_id`).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
