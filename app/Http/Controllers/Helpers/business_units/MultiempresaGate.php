<?php

namespace App\Http\Controllers\Helpers\business_units;

use Illuminate\Support\Facades\DB;

/**
 * Compuerta de la extension `multiempresa` (mision cuentas-por-unidad, c3): una consulta directa por slug, memorizada
 * por proceso. Los tests y quien cambie las extensiones de un comercio la limpian con `forget()`.
 */
class MultiempresaGate
{
    /** Slug de la extension. */
    const SLUG = 'multiempresa';

    /**
     * Respuestas ya consultadas: id del dueño => bool.
     *
     * @var array
     */
    protected static $memo = [];

    /**
     * ¿Este dueño tiene la extension?
     *
     * @param int|string|null $owner_id
     * @return bool
     */
    public static function owner_enabled($owner_id)
    {
        if (is_null($owner_id) || $owner_id === '') {
            return false;
        }

        $owner_id = (int) $owner_id;

        if (!isset(self::$memo[$owner_id])) {

            self::$memo[$owner_id] = DB::table('extencion_empresa_user')
                ->join('extencion_empresas', 'extencion_empresas.id', '=', 'extencion_empresa_user.extencion_empresa_id')
                ->where('extencion_empresa_user.user_id', $owner_id)
                ->where('extencion_empresas.slug', self::SLUG)
                ->exists();
        }

        return self::$memo[$owner_id];
    }

    /**
     * Olvida lo memorizado.
     *
     * @return void
     */
    public static function forget()
    {
        self::$memo = [];
    }
}
