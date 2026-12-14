<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un video que el dueño grabó y subió para que lo edite ComercioCity (misión meta-campanas-agente, 14/12/2026, etapa E4).
 *
 * El ERP no guarda el archivo: sólo la fila con el uuid (el mismo del admin), el estado y lo que hace falta para anunciarlo.
 * La tabla se llama `meta_videos`.
 */
class MetaVideo extends Model
{
    /** Subiendo las partes del crudo. */
    const ESTADO_SUBIENDO = 'subiendo';

    /** Completo en el admin, esperando que Lucas lo edite. */
    const ESTADO_EN_COLA = 'en_cola';

    /** Lucas lo está editando. */
    const ESTADO_EDITANDO = 'editando';

    /** Editado y listo para usarse en un anuncio o un reel. */
    const ESTADO_EDITADO = 'editado';

    /** Lucas lo rechazó (la nota dice por qué): hay que volver a grabarlo. */
    const ESTADO_RECHAZADO = 'rechazado';

    /** Siete días sin completarse: la SPA arranca de nuevo con otro uuid. */
    const ESTADO_ABANDONADO = 'abandonado';

    /** Los estados que esperan novedades del admin (se refrescan al listar). */
    const ESTADOS_QUE_ESPERAN = ['subiendo', 'en_cola', 'editando'];

    /** Todos los estados que reconoce el contrato. */
    const ESTADOS = ['subiendo', 'en_cola', 'editando', 'editado', 'rechazado', 'abandonado'];

    /** Los que puede informar el admin por V6. */
    const ESTADOS_DE_AVISO = ['editado', 'rechazado'];

    protected $table = 'meta_videos';

    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'owner_id'                  => 'integer',
        'meta_guion_id'             => 'integer',
        'bytes'                     => 'integer',
        'parte_bytes'               => 'integer',
        'partes_totales'            => 'integer',
        'editado_bytes'             => 'integer',
        'editado_duracion_segundos' => 'integer',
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
     * El guion con el que se grabó, si lo hay.
     *
     * @return \App\Models\MetaGuion|null
     */
    public function guion()
    {
        return $this->meta_guion_id ? MetaGuion::find($this->meta_guion_id) : null;
    }
}
