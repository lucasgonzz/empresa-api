<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Compuerta de costo cero de la contabilidad (mision contabilidad-nucleo, b1).
 *
 * Responde "¿este dueño tiene la extension `contabilidad`?" SIN ir a la base en regimen: la lista de
 * ids de dueños con la extension vive en un memo estatico (vence a los 60 segundos, para workers de
 * larga vida) y, si no esta, en la cache de Laravel (24 horas, driver `file` en produccion). Solo la
 * primera lectura tras una invalidacion hace SQL.
 *
 * Por que NO se usa `UserHelper::hasExtencion`: sin sesion hace un `User::find` y carga la relacion
 * de extensiones, o sea 2 consultas en el camino caliente de Vender, compras, cobros y caja. Un
 * cliente sin la extension no puede pagar ninguna.
 *
 * `forget()` invalida las dos capas; lo llama quien cambia las extensiones de un comercio
 * (`UserExtencionController@update`). Cualquier otro camino que asigne la extension se pone al dia
 * por el vencimiento de la cache (24 horas) o por la activacion perezosa.
 */
class AccountingGate
{
    /** Slug de la extension. */
    const SLUG = 'contabilidad';

    /** Clave de la lista cacheada. */
    const CACHE_KEY = 'contabilidad:duenos_activos';

    /** Segundos que vive la lista en la cache de Laravel. */
    const CACHE_SECONDS = 86400;

    /** Segundos que vive el memo del proceso. */
    const MEMO_SECONDS = 60;

    /**
     * Cantidad de veces que el gate fue a la base. Lo leen los tests para probar el costo cero.
     *
     * @var int
     */
    public static $db_hits = 0;

    /**
     * Lista memorizada de ids de dueños con la extension (null = todavia no se leyo).
     *
     * @var array|null
     */
    protected static $memo_ids = null;

    /**
     * Momento (time()) en que se cargo el memo.
     *
     * @var int
     */
    protected static $memo_at = 0;

    /**
     * Ids de los dueños con la extension `contabilidad`.
     *
     * @return array  Enteros.
     */
    public static function owner_ids()
    {
        if (!is_null(self::$memo_ids) && (time() - self::$memo_at) <= self::MEMO_SECONDS) {
            return self::$memo_ids;
        }

        try {
            $ids = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, function () {
                return self::query_owner_ids();
            });
        } catch (\Throwable $e) {
            // Si la cache no responde, se pregunta directo: el gate es un ahorro, no una guarda.
            $ids = self::query_owner_ids();
        }

        self::$memo_ids = is_array($ids) ? $ids : [];
        self::$memo_at = time();

        return self::$memo_ids;
    }

    /**
     * La consulta real (unica via a la base): dueños con la extension asignada.
     *
     * @return array  Enteros sin repetir.
     */
    protected static function query_owner_ids()
    {
        self::$db_hits++;

        $ids = DB::table('extencion_empresa_user')
            ->join('extencion_empresas', 'extencion_empresas.id', '=', 'extencion_empresa_user.extencion_empresa_id')
            ->where('extencion_empresas.slug', self::SLUG)
            ->pluck('extencion_empresa_user.user_id')
            ->all();

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * ¿Este dueño tiene la contabilidad activada?
     *
     * @param int|string|null $owner_id
     * @return bool
     */
    public static function owner_enabled($owner_id)
    {
        if (is_null($owner_id) || $owner_id === '') {
            return false;
        }

        return in_array((int) $owner_id, self::owner_ids(), true);
    }

    /**
     * ¿Algun dueño tiene la contabilidad activada? Para los documentos que no traen el dueño en sus
     * atributos (movimientos de caja, comprobantes de ARCA): el procesador decide despues.
     *
     * @return bool
     */
    public static function any_owner_enabled()
    {
        return count(self::owner_ids()) > 0;
    }

    /**
     * Invalida el memo y la cache: la proxima lectura va a la base.
     *
     * @return void
     */
    public static function forget()
    {
        self::$memo_ids = null;
        self::$memo_at = 0;

        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable $e) {
            // Sin cache no hay nada que invalidar.
        }
    }
}
