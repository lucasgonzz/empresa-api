<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cabecera de un asiento contable (mision contabilidad-nucleo, b1).
 *
 * `status`: `active` (vigente), `reversed` (un contraasiento lo anulo) o `reversal` (es el
 * contraasiento). Los asientos automaticos tienen `source_type`/`source_id` del documento que los
 * origino; los manuales tienen `is_manual` = 1.
 */
class JournalEntry extends Model
{
    protected $guarded = [];

    /**
     * Conversiones de tipo de las columnas.
     *
     * @var array
     */
    protected $casts = [
        'is_manual' => 'integer',
        'version'   => 'integer',
        'num'       => 'integer',
    ];

    /**
     * Carga los renglones con el codigo y el nombre de su cuenta.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
        $query->with('lines.account:id,code,name');
    }

    /**
     * Renglones del asiento.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function lines()
    {
        return $this->hasMany(JournalEntryLine::class, 'journal_entry_id')->orderBy('id');
    }
}
