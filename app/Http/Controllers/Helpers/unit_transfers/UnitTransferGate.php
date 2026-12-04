<?php

namespace App\Http\Controllers\Helpers\unit_transfers;

use Illuminate\Support\Facades\DB;

/**
 * Compuerta de las transferencias entre unidades (mision transferencias-entre-unidades, c2): van detras de la extension
 * `multiempresa`. Una consulta directa por slug, sin memoria (la usa la conciliacion nocturna una vez por dueño). Sirve para que la
 * conciliacion contable no consulte la tabla de diferencias a quien no usa transferencias.
 */
class UnitTransferGate
{
    /** Slug de la extension. */
    const SLUG = 'multiempresa';

    /**
     * ¿Este dueño tiene la extension `multiempresa`?
     *
     * @param int|string|null $owner_id
     * @return bool
     */
    public static function owner_enabled($owner_id)
    {
        if (is_null($owner_id) || $owner_id === '') {
            return false;
        }

        return DB::table('extencion_empresa_user')
            ->join('extencion_empresas', 'extencion_empresas.id', '=', 'extencion_empresa_user.extencion_empresa_id')
            ->where('extencion_empresa_user.user_id', (int) $owner_id)
            ->where('extencion_empresas.slug', self::SLUG)
            ->exists();
    }
}
