<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una regla que el agente de WhatsApp aprendió de las correcciones del equipo (misión aprendizajes-agente-wpp).
 *
 * Estados: propuesta | activa | rechazada | desactivada. Sólo las `activa` entran al prompt del agente.
 */
class WhatsappAgentRule extends Model
{
    protected $table = 'whatsapp_agent_rules';

    protected $guarded = [];

    /**
     * Casts de las columnas numéricas y de fecha.
     *
     * @var array<string,string>
     */
    protected $casts = [
        'user_id'              => 'integer',
        'times_corrected'      => 'integer',
        'proposed_by_user_id'  => 'integer',
        'decided_by_user_id'   => 'integer',
        'source_correction_id' => 'integer',
        'decided_at'           => 'datetime',
    ];

    /**
     * Quién originó la regla (sólo id y nombre).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function proposed_by()
    {
        return $this->belongsTo(User::class, 'proposed_by_user_id')->select('id', 'name');
    }

    /**
     * Quién la aceptó o rechazó (sólo id y nombre).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function decided_by()
    {
        return $this->belongsTo(User::class, 'decided_by_user_id')->select('id', 'name');
    }

    /**
     * Las correcciones asociadas a la regla (los casos «antes / después» que la originaron), las más nuevas
     * primero. Sin `limit` a propósito: en un eager load el límite se aplicaría al total y no por regla; la
     * pantalla recorta a los últimos casos en `WhatsappAgentLearningHelper::overview()`.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function cases()
    {
        return $this->hasMany(WhatsappAgentCorrection::class, 'whatsapp_agent_rule_id')->orderBy('id', 'desc');
    }

    /**
     * Scope requerido por Controller::fullModel().
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithAll($query)
    {
        return $query->with(['proposed_by', 'decided_by', 'cases.created_by']);
    }
}
