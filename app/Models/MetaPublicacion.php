<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una publicación del agente en Facebook y/o Instagram del comercio (misión meta-conexion-clientes,
 * 10/12/2026): el historial de lo que se publicó, de lo que está programado y de lo que falló.
 *
 * La publicación de verdad la hace `MetaPublicacionService`; esta clase sólo guarda el estado. La tabla se
 * llama `meta_publicaciones` (plural en castellano), por eso `$table` va explícito.
 */
class MetaPublicacion extends Model
{
    /** Programada (o por publicar): espera su hora o su turno. */
    const ESTADO_PENDIENTE = 'pendiente';

    /** Una corrida la tomó y está hablando con Meta: ninguna otra la toca. */
    const ESTADO_PUBLICANDO = 'publicando';

    /** Salió en todos los destinos pedidos. */
    const ESTADO_PUBLICADA = 'publicada';

    /** Salió en Facebook y no en Instagram (o al revés): se registra lo que sí salió. */
    const ESTADO_PARCIAL = 'parcial';

    /** No se pudo publicar (3 fallos, token vencido o error definitivo). */
    const ESTADO_FALLIDA = 'fallida';

    /** El dueño la canceló antes de que saliera, o desconectó la cuenta. */
    const ESTADO_CANCELADA = 'cancelada';

    /** Tope de intentos de una programada antes de dejarla `fallida`. */
    const MAX_INTENTOS = 3;

    /** Lo de siempre: una foto o sólo texto. */
    const TIPO_IMAGEN = 'imagen';

    /** Un reel armado con un video editado del admin (misión meta-campanas-agente, etapa E4). */
    const TIPO_REEL = 'reel';

    protected $table = 'meta_publicaciones';

    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'user_id'              => 'integer',
        'ai_message_action_id' => 'integer',
        'intentos'             => 'integer',
        'programada_para'      => 'datetime',
        'publicada_at'         => 'datetime',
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

    /**
     * Los destinos como lista (`facebook,instagram` → ['facebook','instagram']).
     *
     * @return array<int, string>
     */
    public function destinos_como_lista()
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->destinos))));
    }
}
