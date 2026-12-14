<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * El guion de un video que el dueño tiene que grabar (misión meta-campanas-agente, 14/12/2026, etapa E3). Lo arma el
 * agente con `guardar_guion_de_video` y el dueño lo lee y lo graba siguiendo el método de grabación.
 *
 * La tabla se llama `meta_guiones` (plural en castellano), por eso `$table` va explícito.
 */
class MetaGuion extends Model
{
    /** Todavía nadie lo grabó. */
    const ESTADO_PENDIENTE_DE_GRABAR = 'pendiente_de_grabar';

    /** Se subió un video grabado con este guion. */
    const ESTADO_GRABADO = 'grabado';

    /** Las etapas del embudo (más el contenido suelto), las mismas que acepta el admin al subir el crudo. */
    const ETAPAS = ['frio', 'remarketing', 'carrito', 'contenido'];

    protected $table = 'meta_guiones';

    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'owner_id' => 'integer',
    ];

    /**
     * Scope estándar del proyecto (sin relaciones que cargar).
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithAll($query)
    {
        return $query;
    }
}
