<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Fila de "a que cuenta va cada operacion" (mision contabilidad-nucleo, b1): enlaza un rol de
 * operacion (con referencia opcional a una caja o a un concepto de gasto) con una cuenta del plan.
 */
class AccountingAccountRole extends Model
{
    protected $guarded = [];

    /**
     * Sin relaciones que cargar.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
