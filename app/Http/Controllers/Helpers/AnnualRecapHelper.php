<?php

namespace App\Http\Controllers\Helpers;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lógica del recap anual del dueño (misión recap-anual-link).
 *
 * Dos usos:
 *  - `apply()`: guarda lo que empuja el admin por `PUT api/admin-sync/recap-anual` (contrato C2).
 *  - `pending_for_session()`: arma `user.recap_anual` para el login y `GET /api/user` (contrato C3).
 *
 * El sistema nunca le pregunta nada al admin: sólo lee su propia tabla `annual_recaps`.
 */
class AnnualRecapHelper
{
    /**
     * Nombre de la tabla. Es propiedad (y no constante) sólo para que un test pueda apuntarla a una tabla
     * inexistente y comprobar que el login sigue andando sin ella; el test la cambia y la restaura.
     *
     * 🔴 POR QUÉ ESTA TABLA NO TIENE CLASE DE MODELO (no la agregues): las rutas genéricas
     * (`search`, `global-search`, `search-from-modal`, `update`, `delete`, `papelera`) resuelven cualquier
     * `App\Models\X` por el nombre que llega en la URL (`GeneralHelper::getModelName`). `annual_recaps` no
     * tiene `user_id`, así que con un modelo `AnnualRecap` el buscador genérico devolvería, a cualquier
     * empleado o al otro dueño de una base compartida, los links de recap de TODOS los dueños. Sin clase,
     * esas rutas no encuentran nada. Se accede siempre con `DB::table()`.
     *
     * @var string
     */
    public static $table = 'annual_recaps';

    /**
     * Guarda el estado que empuja el admin para un dueño y año.
     *
     * Si ya hay una fila con una `state_version` MAYOR que la recibida, no toca nada y devuelve false (llegó
     * un push viejo detrás de uno nuevo). Con la misma versión o una mayor, pisa: la misma versión se vuelve
     * a aplicar (idempotente). Todo en una transacción con la fila bloqueada, para que dos pushes seguidos
     * no se pisen al revés.
     *
     * @param  int         $owner_id       Dueño de la instancia (ya verificado por el controlador).
     * @param  int         $year           Año del recap.
     * @param  string|null $url            Link público; null = el admin lo dio de baja.
     * @param  string|null $viewed_at      Fecha ISO 8601 con zona horaria, o null si no lo vio.
     * @param  int         $state_version  Versión del estado que manda el admin.
     * @return bool true si se aplicó; false si la versión recibida era menor que la guardada.
     */
    public static function apply($owner_id, $year, $url, $viewed_at, $state_version)
    {
        // `viewed_at` llega con zona (p. ej. -03:00): se pasa a la zona de la aplicación antes de guardar,
        // porque Eloquent escribe la hora tal cual la tiene el objeto Carbon.
        $viewed_at_local = null;
        if ($viewed_at !== null) {
            $viewed_at_local = Carbon::parse($viewed_at)->setTimezone(config('app.timezone'));
        }

        $guardar = function () use ($owner_id, $year, $url, $viewed_at_local, $state_version) {
            // `viewed_at` como texto ya en la zona de la aplicación; sin modelo no hay casts, así que se
            // escribe el formato de la base a mano.
            $viewed_at_texto = $viewed_at_local === null ? null : $viewed_at_local->format('Y-m-d H:i:s');
            $ahora           = Carbon::now()->format('Y-m-d H:i:s');

            $existente = DB::table(self::$table)
                ->where('owner_id', $owner_id)
                ->where('year', $year)
                ->lockForUpdate()
                ->first();

            if ($existente !== null && (int) $existente->state_version > (int) $state_version) {
                return false;
            }

            if ($existente === null) {
                DB::table(self::$table)->insert([
                    'owner_id'      => $owner_id,
                    'year'          => $year,
                    'url'           => $url,
                    'viewed_at'     => $viewed_at_texto,
                    'state_version' => $state_version,
                    'created_at'    => $ahora,
                    'updated_at'    => $ahora,
                ]);
            } else {
                DB::table(self::$table)->where('id', $existente->id)->update([
                    'url'           => $url,
                    'viewed_at'     => $viewed_at_texto,
                    'state_version' => $state_version,
                    'updated_at'    => $ahora,
                ]);
            }

            return true;
        };

        try {
            return DB::transaction($guardar);
        } catch (\Illuminate\Database\QueryException $error) {
            // Dos primeros pushes simultáneos del mismo dueño y año chocan en el índice único: el segundo
            // reintenta una vez y ya encuentra la fila.
            return DB::transaction($guardar);
        }
    }

    /**
     * Arma `user.recap_anual` para esta sesión: `{year, url}` o null.
     *
     * Toma el recap PUBLICADO (url no null) del año más alto del dueño y lo devuelve sólo si todavía no lo vio:
     * con 2026 sin ver y 2027 visto da null (manda el último año). Sólo la sesión real del dueño lo recibe:
     * empleados (aun con admin_access), soporte, login maestro y demo reciben null.
     *
     * Nunca lanza ni hace pedidos HTTP: si la tabla no existe (código desplegado antes que la migración) o la
     * lectura falla, devuelve null para que el login siga andando.
     *
     * @param  User|null $user     Usuario que está entrando.
     * @param  Request   $request  Pedido actual (para saber qué sesión es).
     * @return array|null `['year' => int, 'url' => string]` o null.
     */
    public static function pending_for_session($user, Request $request)
    {
        try {
            if ($user === null || !empty($user->owner_id)) {
                return null;
            }

            // Sólo la sesión real del dueño (descarta empleado, soporte y login maestro) y no una demo.
            if (!PrimerRecorridoHelper::sesion_del_dueno($user, $request, (int) $user->id)
                || $request->session()->has('demo_ingreso_token_id')) {
                return null;
            }

            $recap = DB::table(self::$table)
                ->where('owner_id', $user->id)
                ->whereNotNull('url')
                ->where('url', '!=', '')
                ->orderByDesc('year')
                ->first();

            if ($recap === null || $recap->viewed_at !== null) {
                return null;
            }

            return ['year' => (int) $recap->year, 'url' => (string) $recap->url];
        } catch (\Throwable $error) {
            Log::warning('recap_anual: no se pudo leer el recap del dueño', ['error' => get_class($error)]);

            return null;
        }
    }
}
