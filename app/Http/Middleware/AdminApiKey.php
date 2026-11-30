<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AdminApiKey
{
    /** Parámetro del middleware (`admin.api.key:siempre`): exige la clave aunque el tri-estado diga que no. */
    const MODO_SIEMPRE = 'siempre';

    /**
     * Valida que el request venga del admin-api central.
     * Compara header X-Admin-Api-Key contra config('services.admin_api.api_key')
     * (variable ADMIN_API_INBOUND_KEY).
     *
     * Si se exige o no la clave lo decide `services.admin_api.require_api_key`
     * (variable ADMIN_SYNC_REQUIRE_API_KEY), que es TRI-ESTADO (misión cerrar-admin-sync, 10/10/2026):
     *
     *   - `true`  (definida en true)  => exige la clave.
     *   - `false` (definida en false) => NO exige: se apagó a propósito y se respeta tal cual.
     *   - `null`  (sin definir o vacía) => AUTOMÁTICO: exige la clave si esta instancia tiene
     *     ADMIN_API_INBOUND_KEY cargada, porque ahí hay con qué comparar y dejar la puerta abierta
     *     no tiene razón de ser. Un cliente con clave queda cerrado sin tocarle el .env.
     *   - `null` y la instancia SIN clave cargada => no exige (no hay con qué comparar: las demos y
     *     los entornos de test no tienen clave). Es el mismo comportamiento de antes.
     *
     * Cuando exige: 401 `{"error":"unauthorized"}` si falta el header, no coincide, o la instancia no
     * tiene clave cargada. Cada 401 deja un Log::warning (ruta, método, IP y si traía el header), nunca
     * el valor del header ni la clave: sirve para descubrir llamadores que no la mandan.
     *
     * Esta puerta no consulta la base ni la sesión: un request sin clave se corta antes de llegar al controlador.
     *
     * 🔴 VARIANTE `admin.api.key:siempre` (misión extensiones-desde-el-admin, 15/10/2026): para las rutas que
     * EMITEN un acceso (hoy `admin-sync/extensiones/acceso`). Ignora el tri-estado y exige la clave SIEMPRE:
     * una instancia sin `ADMIN_API_INBOUND_KEY` cargada (o con el flag en false) contesta 401 igual, porque
     * "no hay con qué comparar" en una ruta que abre una puerta no puede significar "pasá". Es la misma clase,
     * con la misma normalización de la clave, y por eso el guardián de rutas la sigue viendo como protegida.
     *
     * @param Request $request Request HTTP entrante.
     * @param Closure $next Siguiente middleware / controlador.
     * @param string|null $modo `siempre` para exigir la clave sin mirar el tri-estado; null = el comportamiento de siempre.
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function handle(Request $request, Closure $next, $modo = null)
    {
        $expected = $this->clave_de_la_instancia();

        if ($modo !== self::MODO_SIEMPRE && ! $this->debe_exigir_la_clave($expected)) {
            return $next($request);
        }

        if (! $this->clave_valida($request, $expected)) {
            $this->registrar_rechazo($request, ! empty($request->header('X-Admin-Api-Key')));

            return response()->json(['error' => 'unauthorized'], 401);
        }

        return $next($request);
    }

    /**
     * ¿El request trae un `X-Admin-Api-Key` válido contra una clave efectivamente cargada en la instancia? Es la
     * comprobación de `admin.api.key:siempre`, sin tri-estado y sin responder nada: la usan las operaciones que
     * abren o cierran una puerta (hoy `bloquear_sistema` de `mensualidad-update`) para decidir si aplican esa parte
     * sin cortar el resto del request. Una instancia sin clave cargada NUNCA da true.
     *
     * @param Request     $request  Request HTTP entrante.
     * @param string|null $expected Clave ya normalizada (null = la de la instancia).
     * @return bool
     */
    public function clave_valida(Request $request, $expected = null)
    {
        $expected = is_null($expected) ? $this->clave_de_la_instancia() : $expected;
        $received = $request->header('X-Admin-Api-Key');

        return $expected !== '' && ! empty($received) && hash_equals($expected, (string) $received);
    }

    /**
     * Decide si este request tiene que traer la clave, según el estado de `require_api_key`.
     *
     * @param mixed $clave_de_la_instancia Lo que haya en services.admin_api.api_key.
     * @return bool
     */
    protected function debe_exigir_la_clave($clave_de_la_instancia)
    {
        $flag = config('services.admin_api.require_api_key');

        if ($flag === null) {
            return $clave_de_la_instancia !== '';
        }

        return (bool) $flag;
    }

    /**
     * La clave de admin de ESTA instancia (`ADMIN_API_INBOUND_KEY`), normalizada para que "tiene clave cargada" y "con qué se compara"
     * sean la misma cosa:
     *   - sin espacios ni saltos de línea en los extremos (un `.env` guardado con CRLF no puede dejar la puerta cerrada para siempre);
     *   - si `env()` la convirtió en booleano (una clave que fuera literalmente `true` o `false`), se vuelve al texto, para que no
     *     quede "sin clave" y la instancia abierta por un detalle de cómo Laravel lee el `.env`.
     *
     * @return string '' si no hay clave cargada.
     */
    protected function clave_de_la_instancia()
    {
        $clave = config('services.admin_api.api_key');

        if (is_bool($clave)) {
            return $clave ? 'true' : 'false';
        }

        return is_scalar($clave) ? trim((string) $clave) : '';
    }

    /**
     * Deja constancia de un 401, sin el valor del header ni la clave.
     *
     * @param Request $request     Request rechazado.
     * @param bool    $con_header  Si traía algún X-Admin-Api-Key (sea cual sea su valor).
     * @return void
     */
    protected function registrar_rechazo(Request $request, $con_header)
    {
        $ruta = $request->route();

        Log::warning('admin-sync: pedido rechazado por falta de clave de admin (401)', [
            'ruta'       => $ruta ? $ruta->uri() : $request->path(),
            'metodo'     => $request->method(),
            'ip'         => $request->ip(),
            'con_header' => (bool) $con_header,
        ]);
    }
}
