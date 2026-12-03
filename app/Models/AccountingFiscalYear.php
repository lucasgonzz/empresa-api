<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ejercicio contable de un dueño (mision contabilidad-libros-cierre, b2): rango de fechas con su estado
 * (`open` | `closed`), el resultado que se refundio al cerrarlo y el cierre de fechas anterior.
 */
class AccountingFiscalYear extends Model
{
    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'result_amount' => 'float',
    ];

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
