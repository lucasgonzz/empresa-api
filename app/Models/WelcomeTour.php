<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Inscripción y progreso del dueño de una instalación nueva, independientes del modo prueba. */
class WelcomeTour extends Model
{
    protected $fillable = ['owner_id', 'primer_recorrido_url'];
    protected $casts = ['primer_recorrido_progreso' => 'array'];

    /** El recorrido no tiene relaciones para precargar. */
    public function scopeWithAll($query)
    {
        return $query;
    }
}
