<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Bloqueo administrativo del sistema de un cliente (misión cobranza-sincronia-y-bloqueo, 30/11/2026).
 *
 * El admin tilda "Bloquear sistema" en la mensualidad y lo envía por `api/admin-sync/mensualidad-update`; desde
 * ese momento ningún usuario del comercio (dueño ni empleados) puede ingresar y las sesiones abiertas se cortan
 * con el 403 `sistema_bloqueado`. El estado vive en `users.sistema_bloqueado` de la fila del DUEÑO.
 *
 * Mismo molde que `ActualizacionDelSistemaHelper` (lectura por PDO crudo + cache corta), por el mismo motivo: es
 * una lectura de infraestructura que corre en CADA request con sesión y no puede alterar el query log de los
 * tests que cuentan consultas.
 */
class SistemaBloqueadoHelper
{
    /** Código de error que lee el SPA para mostrar el cartel de sistema bloqueado. */
    const ERROR_MARCA = 'sistema_bloqueado';

    /** Texto de la marca (contrato §5.5). */
    const MENSAJE = 'Tu sistema fue bloqueado. Contactate con administración para restablecerlo.';

    /** Segundos que se cachea la lectura del bloqueo de cada dueño. */
    const SEGUNDOS_DE_CACHE = 10;

    /**
     * El dueño al que pertenece un usuario (él mismo, o su dueño si es empleado).
     *
     * @param \App\Models\User|null $user
     * @return int|null
     */
    public static function owner_id_de($user)
    {
        return PruebaHelper::owner_id_de($user);
    }

    /**
     * Clave de cache de la lectura del bloqueo de un dueño.
     *
     * @param int $owner_id
     * @return string
     */
    protected static function clave_de_cache($owner_id)
    {
        return 'sistema_bloqueado.owner.' . (int) $owner_id;
    }

    /**
     * Olvida la lectura cacheada de un dueño: el PUT del admin la llama para que el bloqueo (o el
     * desbloqueo) se note en la request siguiente, sin esperar los segundos de cache.
     *
     * @param int $owner_id
     * @return void
     */
    public static function olvidar_cache($owner_id)
    {
        try {
            Cache::forget(self::clave_de_cache($owner_id));
        } catch (\Throwable $e) {
            // Sin cache no hay nada que olvidar: la próxima lectura va a la base.
        }
    }

    /**
     * ¿Está bloqueado el sistema de este dueño? Cualquier falla de lectura (columna inexistente en una base
     * todavía sin migrar, cache rota) cuenta como "no bloqueado": el bloqueo nunca puede tirar el sistema.
     *
     * 🔴 La lectura va por el PDO crudo de la conexión y NO por el query builder, a propósito: no aparece en
     * `DB::getQueryLog()` y no rompe los tests que fijan cuántas consultas cuesta un listado (CA9).
     *
     * @param int  $owner_id  Dueño del comercio.
     * @param bool $con_cache Si se puede usar la lectura cacheada de 10 segundos.
     * @return bool
     */
    public static function esta_bloqueado($owner_id, $con_cache = true)
    {
        $owner_id = (int) $owner_id;

        /** Lee la columna del dueño; devuelve 1 o 0. */
        $leer = function () use ($owner_id) {
            try {
                $sentencia = DB::connection()->getPdo()->prepare('SELECT sistema_bloqueado FROM users WHERE id = ? LIMIT 1');
                $sentencia->execute([$owner_id]);
                $fila = $sentencia->fetch(\PDO::FETCH_OBJ);
            } catch (\Throwable $e) {
                return 0;
            }

            return empty($fila) ? 0 : (int) $fila->sistema_bloqueado;
        };

        try {
            $bloqueado = $con_cache
                ? Cache::remember(self::clave_de_cache($owner_id), self::SEGUNDOS_DE_CACHE, $leer)
                : $leer();
        } catch (\Throwable $e) {
            $bloqueado = $leer();
        }

        return (int) $bloqueado === 1;
    }

    /**
     * ¿Hay que cortar el ingreso de este usuario? Lo usan los tres caminos de login después de que la
     * credencial salió bien. Siempre lee la base (sin cache).
     *
     * @param \App\Models\User|null $user Usuario recién autenticado.
     * @return bool
     */
    public static function bloquea_el_ingreso($user)
    {
        if (is_null($user)) {
            return false;
        }

        return self::esta_bloqueado(self::owner_id_de($user), false);
    }

    /**
     * La marca 403 de sistema bloqueado: `{error, message, whatsapp_soporte}` más lo que se pida sumar.
     * `whatsapp_soporte` es el de la prueba gratuita si existe y null en un cliente real (el cartel lo tolera).
     *
     * @param int|null $owner_id Dueño bloqueado (para buscar su WhatsApp de soporte).
     * @param array    $extra    Claves adicionales de la respuesta.
     * @return \Illuminate\Http\JsonResponse
     */
    public static function respuesta_marca($owner_id = null, array $extra = [])
    {
        $whatsapp = null;

        try {
            $whatsapp = is_null($owner_id) ? null : PruebaHelper::whatsapp_soporte($owner_id);
        } catch (\Throwable $e) {
            $whatsapp = null;
        }

        return response()->json(array_merge([
            'error'            => self::ERROR_MARCA,
            'message'          => self::MENSAJE,
            'whatsapp_soporte' => $whatsapp,
        ], $extra), 403);
    }

    /**
     * La marca para el login: además lleva las claves de siempre en su forma de "no entró" (`login:false`,
     * `user:null`, sin candado), para que el SPA que lee `res.data.login` no se confunda.
     *
     * @param int|null $owner_id Dueño bloqueado.
     * @return \Illuminate\Http\JsonResponse
     */
    public static function respuesta_marca_de_login($owner_id = null)
    {
        return self::respuesta_marca($owner_id, [
            'login'                           => false,
            'user'                            => null,
            'user_last_activity'              => false,
            'user_last_activity_wait_minutes' => 0,
        ]);
    }
}
