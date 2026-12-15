<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un renglón del historial de una regla aprendida (misión aprendizajes-agente-wpp): quién, qué y cuándo.
 * Nunca se modifica, por eso no tiene `updated_at`.
 */
class WhatsappAgentRuleEvent extends Model
{
    protected $table = 'whatsapp_agent_rule_events';

    protected $guarded = [];

    /** Sólo `created_at`: un evento no se modifica. */
    const UPDATED_AT = null;

    /**
     * Casts de las columnas numéricas.
     *
     * @var array<string,string>
     */
    protected $casts = [
        'user_id'                => 'integer',
        'whatsapp_agent_rule_id' => 'integer',
        'actor_user_id'          => 'integer',
    ];

    /**
     * Quién hizo la acción (sólo id y nombre).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_user_id')->select('id', 'name');
    }

    /**
     * La regla del evento (sólo id y texto) para mostrar el historial con su contexto.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function rule()
    {
        return $this->belongsTo(WhatsappAgentRule::class, 'whatsapp_agent_rule_id')->select('id', 'text');
    }

    /**
     * Scope requerido por Controller::fullModel().
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithAll($query)
    {
        return $query->with(['actor', 'rule']);
    }
}
