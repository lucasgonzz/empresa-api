<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Renglon de un asiento contable (mision contabilidad-nucleo, b1): una cuenta por el debe o por el
 * haber, con su rol de origen y los datos de la moneda original si no fue en pesos.
 */
class JournalEntryLine extends Model
{
    protected $guarded = [];

    /**
     * Sin relaciones que cargar por defecto.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }

    /**
     * Cuenta del renglon.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function account()
    {
        return $this->belongsTo(AccountingAccount::class, 'accounting_account_id');
    }
}
