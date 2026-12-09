<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Configuracion contable de un dueño (mision contabilidad-nucleo, b1): fecha de arranque, marcas de
 * agua por tipo de documento, cierre de periodo y numeracion de asientos.
 */
class AccountingSetting extends Model
{
    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'watermarks' => 'array',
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
