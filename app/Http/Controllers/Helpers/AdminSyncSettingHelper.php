<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lee y escribe los ajustes de la INSTANCIA que empuja el admin con el plan de IA (misión
 * serper-cobro-por-negocio, 9/12/2026), guardados en la tabla `admin_sync_settings`:
 *   - `serper_usd_por_consulta`: cuántos dólares se cobran dentro del paquete de IA por cada consulta de Serper;
 *   - `serper_api_key_comerciocity`: la clave de Serper de ComercioCity, de respaldo para los negocios sin clave.
 *
 * 🔴 NUNCA LANZA: la tabla puede no existir (un deploy sube los archivos antes de migrar) o la base puede fallar, y
 * un error acá no puede romper una búsqueda ni dejar a un cliente sin su plan. En ese caso lee '' o null y escribe
 * nada, y deja un warning SIN el valor: una clave es un secreto y el mensaje de un QueryException trae el SQL con
 * los valores.
 *
 * 🔴 SIN MEMO ESTÁTICO: cada lectura va a la base. Un job largo tiene que ver una rotación de la clave, y los tests
 * no se contaminan entre sí. Son lecturas de una fila por un índice, sólo cuando hace falta una clave de respaldo.
 *
 * Se usa DB::table y no un modelo Eloquent a propósito: así no entra en `audit_logs` ni se serializa en ninguna
 * respuesta.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 */
class AdminSyncSettingHelper
{
    /** Nombre de la tabla de ajustes de instancia. */
    const TABLA = 'admin_sync_settings';

    /** Ajuste: precio en dólares de cada consulta cobrada de Serper. */
    const SERPER_USD_POR_CONSULTA = 'serper_usd_por_consulta';

    /** Ajuste: clave de Serper de ComercioCity (respaldo de los negocios sin clave propia). */
    const SERPER_API_KEY_COMERCIOCITY = 'serper_api_key_comerciocity';

    /**
     * El valor de un ajuste.
     *
     * @param  string  $key  Nombre del ajuste.
     * @return string|null  El valor, o null si no hay fila, está vacío o la base no pudo leerse.
     */
    public static function get($key)
    {
        try {

            $valor = DB::table(self::TABLA)->where('key', (string) $key)->value('value');

            return is_null($valor) ? null : (string) $valor;

        } catch (\Throwable $e) {

            /* Sin $e->getMessage(): el SQL trae el nombre del ajuste y puede traer el valor. */
            Log::warning('AdminSyncSettingHelper: no se pudo leer un ajuste de la instancia (¿falta migrar?).', [
                'ajuste' => (string) $key,
                'error'  => get_class($e),
            ]);

            return null;
        }
    }

    /**
     * Guarda un ajuste (upsert por `key`). Un valor null borra la fila: «no hay ajuste» y «ajuste vacío» son lo
     * mismo para quien lo lee.
     *
     * @param  string  $key  Nombre del ajuste.
     * @param  string|null  $value  El valor, o null para borrarlo.
     * @return bool  true si quedó como se pidió; false si la base falló (ya avisó al log, sin el valor).
     */
    public static function put($key, $value)
    {
        try {

            $key = (string) $key;

            if (is_null($value)) {

                DB::table(self::TABLA)->where('key', $key)->delete();

                return true;
            }

            $ahora = now();

            /* Update primero: si no tocó ninguna fila, no existía y se inserta. */
            $tocadas = DB::table(self::TABLA)->where('key', $key)->update([
                'value'      => (string) $value,
                'updated_at' => $ahora,
            ]);

            if ($tocadas === 0 && ! DB::table(self::TABLA)->where('key', $key)->exists()) {

                DB::table(self::TABLA)->insert([
                    'key'        => $key,
                    'value'      => (string) $value,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }

            return true;

        } catch (\Throwable $e) {

            Log::warning('AdminSyncSettingHelper: no se pudo guardar un ajuste de la instancia (¿falta migrar?).', [
                'ajuste' => (string) $key,
                'error'  => get_class($e),
            ]);

            return false;
        }
    }

    /**
     * La clave de Serper de ComercioCity, recortada.
     *
     * @return string  '' si no hay ninguna (o la tabla no existe).
     */
    public static function clave_serper_comerciocity()
    {
        return trim((string) self::get(self::SERPER_API_KEY_COMERCIOCITY));
    }

    /**
     * Cuántos dólares vale cada consulta cobrada de Serper.
     *
     * @return float|null  null si no hay precio, no es un número o es 0 o menos: sin precio, Serper no suma al gasto.
     */
    public static function serper_usd_por_consulta()
    {
        $valor = self::get(self::SERPER_USD_POR_CONSULTA);

        if (is_null($valor) || ! is_numeric($valor) || (float) $valor <= 0) {

            return null;
        }

        return (float) $valor;
    }
}
