<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un objeto de la cuenta publicitaria de Meta que armó el asistente (campaña, conjunto, anuncio, creativo, público o
 * video), misión meta-campanas-agente (14/12/2026). Es el registro local con el que el agente sabe qué puede editar,
 * activar y vigilar. Los importes están en unidades menores de la moneda de la cuenta (ARS: centavos).
 */
class MetaObjetoPublicitario extends Model
{
    /** Niveles del registro. */
    const NIVEL_CAMPANA = 'campaign';
    const NIVEL_CONJUNTO = 'adset';
    const NIVEL_ANUNCIO = 'ad';
    const NIVEL_CREATIVO = 'creative';
    const NIVEL_PUBLICO = 'audience';
    const NIVEL_VIDEO = 'video';

    protected $table = 'meta_objetos_publicitarios';

    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'owner_id'                    => 'integer',
        'presupuesto_diario'          => 'integer',
        'spend_cap'                   => 'integer',
        'datos'                       => 'array',
        'ai_message_id'               => 'integer',
        'pausado_automaticamente_at'  => 'datetime',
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
