<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una corrección que alguien del negocio le hizo al agente de WhatsApp (misión aprendizajes-agente-wpp).
 *
 * `agent_text` es el «antes» (lo que dijo el agente) y `human_text` el «después» (lo que escribió la persona).
 * Ver la migración `create_whatsapp_agent_corrections_table` para el significado de cada columna.
 */
class WhatsappAgentCorrection extends Model
{
    protected $table = 'whatsapp_agent_corrections';

    protected $guarded = [];

    /**
     * Casts de las columnas numéricas y de fecha.
     *
     * @var array<string,string>
     */
    protected $casts = [
        'user_id'                  => 'integer',
        'created_by_user_id'       => 'integer',
        'whatsapp_chat_id'         => 'integer',
        'whatsapp_chat_message_id' => 'integer',
        'whatsapp_agent_rule_id'   => 'integer',
        'distill_attempts'         => 'integer',
        'data_notice_resolved_at'  => 'datetime',
        'distilled_at'             => 'datetime',
    ];

    /**
     * Quién corrigió: sólo id y nombre, nunca el usuario completo.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function created_by()
    {
        return $this->belongsTo(User::class, 'created_by_user_id')->select('id', 'name');
    }

    /**
     * Scope requerido por Controller::fullModel().
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithAll($query)
    {
        return $query->with('created_by');
    }
}
