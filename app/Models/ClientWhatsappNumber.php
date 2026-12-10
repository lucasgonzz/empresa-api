<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Número extra de WhatsApp de un cliente (misión whatsapp-numeros-del-cliente).
 *
 * Se guarda normalizado (sólo dígitos) y sin repetir por cliente. `user_id` es el dueño del comercio y
 * `created_by_user_id` quien lo agregó. No reemplaza a `clients.phone`.
 */
class ClientWhatsappNumber extends Model
{
    protected $guarded = ['id'];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'user_id'            => 'integer',
        'client_id'          => 'integer',
        'created_by_user_id' => 'integer',
        'last_used_at'       => 'datetime',
    ];

    /**
     * Relaciones que expone el modelo en las respuestas de la API (ninguna).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query) {}
}
