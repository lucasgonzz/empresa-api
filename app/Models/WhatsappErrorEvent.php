<?php

namespace App\Models;

use App\Http\Controllers\Helpers\WhatsappErrorEventHelper;
use Illuminate\Database\Eloquent\Model;

/**
 * Una falla del módulo de WhatsApp (misión errores-whatsapp-resumen): mensaje que no se guardó, envío que no
 * salió, entrega rechazada, respuesta del agente caída, adjunto que no bajó o problema de conexión.
 *
 * Una fila agrupa las repeticiones del mismo problema (`occurrences`). Toda la lógica de registro, agrupación y
 * saneo vive en `WhatsappErrorEventHelper`; el modelo sólo describe columnas, casts y la etiqueta del tipo.
 */
class WhatsappErrorEvent extends Model
{
    /**
     * Columnas asignables en masa.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'type',
        'message',
        'whatsapp_chat_id',
        'phone',
        'context',
        'occurrences',
        'first_occurred_at',
        'last_occurred_at',
        'seen_at',
        'resolved_at',
        'resolved_by_user_id',
    ];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'context'           => 'array',
        'occurrences'       => 'integer',
        'first_occurred_at' => 'datetime',
        'last_occurred_at'  => 'datetime',
        'seen_at'           => 'datetime',
        'resolved_at'       => 'datetime',
    ];

    /**
     * Atributos calculados que viajan siempre en el JSON.
     *
     * @var array<int, string>
     */
    protected $appends = ['type_label'];

    /**
     * Chat vinculado (puede no existir: un problema de conexión no tiene chat). Se limita a las columnas que la
     * pantalla necesita para no arrastrar el resto del chat.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function whatsapp_chat()
    {
        return $this->belongsTo(WhatsappChat::class, 'whatsapp_chat_id')->select('id', 'display_name', 'phone', 'user_id');
    }

    /**
     * Etiqueta en español del tipo (la que muestra la tarjeta del Resumen).
     *
     * @return string
     */
    public function getTypeLabelAttribute()
    {
        return WhatsappErrorEventHelper::etiqueta_del_tipo((string) $this->type);
    }

    /**
     * Carga las relaciones que expone la lista de errores.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with('whatsapp_chat');
    }
}
