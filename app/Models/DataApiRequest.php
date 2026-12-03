<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una consulta hecha con una clave de datos (mision api-datos-tableros, f2): dataset, formato, filas, estado HTTP,
 * IP y duracion. Nunca guarda la clave ni la URL.
 */
class DataApiRequest extends Model
{
    protected $guarded = [];

    /** Solo `created_at`: el registro no se edita. */
    public $timestamps = false;

    /**
     * Sin relaciones que cargar: el scope existe por la convencion del repo.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
