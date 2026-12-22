<?php

namespace App\Models;

use App\Http\Controllers\Helpers\UnidadMedidaHelper;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Unidad de medida. `user_id` NULL = del sistema (compartida por toda la base); con valor = propia
 * de ese dueño. La familia sale de `magnitude` (ver UnidadMedidaHelper::FAMILIAS).
 */
class UnidadMedida extends Model
{
    protected $guarded = [];

    protected $casts = [
        'user_id' => 'integer',
    ];

    /** Campos calculados que viajan en el JSON (sin consultas). */
    protected $appends = ['family', 'family_name', 'equivalence', 'equivalence_text'];

    function scopeWithAll($q) {
        
    }

    /**
     * Las unidades que ve un comercio: las del sistema mas las propias. Agrupado para que lo que se
     * encadene despues quede AND'eado con el grupo entero. SearchController usa este scope (ABM).
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $q
     * @param  int|null  $user_id  Id del DUEÑO; null = solo las del sistema.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    function scopeDelDuenoConGlobales($q, $user_id) {
        return $q->where(function ($query) use ($user_id) {
            $query->whereNull('user_id');

            if (!is_null($user_id)) {
                $query->orWhere('user_id', $user_id);
            }
        });
    }

    /** @return string Clave de la familia (nunca null). */
    public function getFamilyAttribute() {
        return UnidadMedidaHelper::familia($this->magnitude);
    }

    /** @return string Nombre visible de la familia. */
    public function getFamilyNameAttribute() {
        return UnidadMedidaHelper::FAMILIAS[$this->family]['nombre'];
    }

    /** @return float|null Unidades de referencia que vale una de esta. */
    public function getEquivalenceAttribute() {
        return UnidadMedidaHelper::equivalencia($this);
    }

    /** @return string La equivalencia escrita. */
    public function getEquivalenceTextAttribute() {
        return UnidadMedidaHelper::texto_de_equivalencia($this);
    }
}
