<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Helpers\ActualizacionDelSistemaHelper;
use App\Http\Controllers\Helpers\SistemaBloqueadoHelper;
use App\Http\Controllers\Helpers\data_api\datasets\BaseDataset;
use App\Models\DataApiKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Autentica una consulta a la API de datos por su CLAVE (mision api-datos-tableros, f2).
 *
 * La clave no es una sesion ni un token de Sanctum: es una clave del COMERCIO que vive en `data_api_keys` (solo su
 * sha256) y que NO autentica ninguna otra ruta del sistema. Mismo espiritu que `PrintAgentToken`.
 *
 * Orden de las decisiones:
 *  1. La clave llega por `Authorization: Bearer` (Power BI), por HTTP Basica con la clave como contraseña y
 *     cualquier usuario (Excel, Power BI) o por `?clave=` (Google Sheets, `IMPORTDATA`). Sin clave, inexistente o
 *     revocada: 401 `clave_invalida`, con el MISMO texto en los tres casos (no se filtra cual es cual). Cada fallo
 *     suma a un contador por IP (freno a quien prueba claves).
 *  2. Limite de consultas por minuto de ESA clave (429 `demasiadas_consultas` con `Retry-After`).
 *  3. El dueño de la clave tiene la extension `api_datos` (403 `extension_inactiva`).
 *  4. El comercio no esta bloqueado por el admin (403) ni en medio de una actualizacion (503).
 *
 * 🔴 EL DUEÑO SALE SOLO DE LA CLAVE. Este middleware (y todo lo que corre detras) NO lee la sesion, `Auth` ni
 * `UserHelper`, y por eso no usa `check_extencion_empresa`: sin usuario autenticado `UserHelper::userId()` cae al
 * `USER_ID` del .env, que serviria los datos del comercio por defecto a cualquiera sin clave.
 *
 * La revocacion es inmediata: se lee la base en cada request, sin cache.
 */
class DataApiKeyAuth
{
    /** Texto unico de todos los rechazos por clave: inexistente, mal escrita o revocada. */
    const MENSAJE_CLAVE_INVALIDA = 'La clave de acceso no es válida o fue revocada.';

    /**
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $clave = $this->clave_del_request($request);

        $dato = null;

        if (is_string($clave) && $clave !== '' && strlen($clave) <= 200) {
            $dato = DataApiKey::where('token_hash', hash('sha256', $clave))->whereNull('revoked_at')->first();
        }

        if (is_null($dato)) {
            return $this->rechazo_por_clave_invalida($request);
        }

        /* Limite por clave: una clave filtrada no puede tirar abajo el hosting compartido. */
        $limite = 'datos-api:' . $dato->id;

        if (RateLimiter::tooManyAttempts($limite, (int) config('api_datos.consultas_por_minuto'))) {
            return $this->rechazo('demasiadas_consultas', 'Hiciste demasiadas consultas con esta clave. Esperá un momento y volvé a intentar.', 429, RateLimiter::availableIn($limite));
        }

        RateLimiter::hit($limite, 60);

        $dueno_id = (int) $dato->user_id;

        if (!BaseDataset::owner_has_extension($dueno_id, 'api_datos')) {
            return $this->rechazo('extension_inactiva', 'Este comercio no tiene activado el acceso a datos para tableros.', 403);
        }

        if (SistemaBloqueadoHelper::esta_bloqueado($dueno_id)) {
            return $this->rechazo('sistema_bloqueado', 'El sistema de este comercio está bloqueado.', 403);
        }

        if (ActualizacionDelSistemaHelper::esta_bloqueado($dueno_id)) {
            return $this->rechazo('sistema_actualizando', 'El sistema de este comercio se está actualizando. Volvé a intentar en unos minutos.', 503);
        }

        $request->attributes->set('data_api_key', $dato);
        $request->attributes->set('data_api_owner_id', $dueno_id);

        return $next($request);
    }

    /**
     * La clave que mando el cliente, por Bearer, Basica o `?clave=` (en ese orden de prioridad).
     *
     * @param \Illuminate\Http\Request $request
     * @return string|null
     */
    protected function clave_del_request(Request $request)
    {
        $bearer = $request->bearerToken();

        if (is_string($bearer) && $bearer !== '') {
            return $bearer;
        }

        $cabecera = (string) $request->header('Authorization');

        if (stripos($cabecera, 'Basic ') === 0) {
            $decodificado = base64_decode(trim(substr($cabecera, 6)), true);

            if (is_string($decodificado) && strpos($decodificado, ':') !== false) {
                return explode(':', $decodificado, 2)[1];
            }

            return null;
        }

        $en_la_url = $request->query('clave');

        return is_string($en_la_url) ? $en_la_url : null;
    }

    /**
     * 401 con el texto unico, o 429 si esa IP ya hizo demasiados intentos fallidos en el ultimo minuto.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    protected function rechazo_por_clave_invalida(Request $request)
    {
        $contador = 'datos-api-fallos:' . $request->ip();

        if (RateLimiter::tooManyAttempts($contador, (int) config('api_datos.fallos_por_minuto'))) {
            return $this->rechazo('demasiados_intentos', 'Hiciste demasiados intentos con una clave inválida. Esperá un momento.', 429, RateLimiter::availableIn($contador));
        }

        RateLimiter::hit($contador, 60);

        return $this->rechazo('clave_invalida', self::MENSAJE_CLAVE_INVALIDA, 401);
    }

    /**
     * Respuesta de rechazo `{code, message}`.
     *
     * @param string $codigo
     * @param string $mensaje
     * @param int $estado
     * @param int|null $reintentar_en  Segundos para el header Retry-After.
     * @return \Illuminate\Http\JsonResponse
     */
    protected function rechazo($codigo, $mensaje, $estado, $reintentar_en = null)
    {
        $encabezados = [];

        if (!is_null($reintentar_en)) {
            $encabezados['Retry-After'] = (string) max(1, (int) $reintentar_en);
        }

        return response()->json(['code' => $codigo, 'message' => $mensaje], $estado, $encabezados, JSON_UNESCAPED_UNICODE);
    }
}
