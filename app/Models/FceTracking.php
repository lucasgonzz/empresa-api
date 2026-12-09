<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Seguimiento de una Factura de Crédito Electrónica MiPyME (mision fce-mipyme): lo que el usuario registra frente
 * al comprador y las fechas de vencimiento. El estado de cobro, la aceptación tácita y la anulación por nota de
 * crédito no se guardan: los calcula `FceTrackingHelper` al leer.
 */
class FceTracking extends Model
{
    protected $guarded = [];

    /**
     * Carga completa para las respuestas de la API.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with('events');
    }

    /**
     * Historial de acciones, de la más vieja a la más nueva.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function events()
    {
        return $this->hasMany(FceTrackingEvent::class)->orderBy('id');
    }
}
