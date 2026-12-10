<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tercero de facturación de un cliente (misión facturar-a-terceros).
 *
 * Persona o empresa a cuyo nombre se factura una venta del cliente. No es un cliente: la deuda y la cuenta
 * corriente siguen siendo del cliente. `user_id` es el dueño del comercio y `created_by_user_id` quien lo cargó.
 * El borrado es lógico: las facturas ya emitidas conservan su propia foto del receptor.
 */
class BillingThirdParty extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'user_id'            => 'integer',
        'client_id'          => 'integer',
        'doc_type'           => 'integer',
        'doc_number'         => 'string',
        'iva_condition_id'   => 'integer',
        'created_by_user_id' => 'integer',
        'last_used_at'       => 'datetime',
    ];

    /**
     * Condición frente al IVA del tercero.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function iva_condition()
    {
        return $this->belongsTo(IvaCondition::class);
    }

    /**
     * Relaciones que expone el modelo en las respuestas de la API (la condición frente al IVA).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with('iva_condition');
    }
}
