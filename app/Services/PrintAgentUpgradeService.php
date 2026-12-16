<?php

namespace App\Services;

use App\Http\Controllers\Helpers\ActualizacionDelSistemaHelper;
use App\Http\Controllers\Helpers\InstalledVersionHelper;
use App\Models\PrintAgent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Consulta el cierre de actualización del sistema para un equipo de impresión autenticado. */
class PrintAgentUpgradeService
{
    /** Encabezado que indica soporte de autoactualización y el número de versión del agente. */
    public const AGENT_HEADER = 'X-ComercioCity-Print-Agent';

    /** Encabezado de la respuesta, opcional y exclusivo del heartbeat. */
    public const UPDATE_HEADER = 'X-ComercioCity-Print-Update';

    /** Los resultados negativos frenan reintentos de cajas simultáneas ante un fallo temporal. */
    private const NEGATIVE_CACHE_SECONDS = 90;

    /** La oferta vence pronto para releer el estado si el despliegue siguiente falló o sigue abierto. */
    private const OFFER_CACHE_SECONDS = 10;

    /**
     * Obtiene el identificador opaco de un cierre confirmado para el equipo autenticado.
     * Cualquier falla del canal opcional conserva el heartbeat normal y se reintenta más tarde.
     *
     * @param Request $request Heartbeat del agente de impresión.
     * @param PrintAgent $print_agent Equipo resuelto por su credencial local.
     * @return string|null
     */
    public function offer(Request $request, PrintAgent $print_agent): ?string
    {
        // Los agentes viejos siguen informando presencia sin llamadas ni consultas nuevas.
        $agent_version = $request->header(self::AGENT_HEADER);
        if (!is_string($agent_version) || strlen($agent_version) > 30 || !preg_match('/\Av?\d+\.\d+\.\d+\z/', $agent_version)) {
            return null;
        }

        try {
            // El despliegue configura la base canónica de impresión, incluido el prefijo compartido.
            $admin_url = $this->https_base((string) config('services.admin_api.print_agent_url'));
            $admin_key = trim((string) config('services.admin_api.print_agent_key'));
            if ($admin_url === null || $admin_key === '') {
                return null;
            }

            // El deployment escribe el identificador de su destino, aunque tenga aliases o una
            // APP_URL idéntica a la de otro frente. El agente no declara este dato.
            $front_id = filter_var(config('services.admin_api.client_front_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $version = InstalledVersionHelper::code_version();
            if ($front_id === false || $version === null) {
                return null;
            }

            // El dueño configurado distingue instalaciones que comparten una sola base de datos.
            $owner_id = (int) config('app.USER_ID');
            if ($owner_id <= 0) {
                $owner_id = Cache::remember('print-agent:owner:' . $front_id, self::NEGATIVE_CACHE_SECONDS, function () {
                    return (int) InstalledVersionHelper::owner_id_de_la_instancia();
                });
            }
            if ($owner_id <= 0 || $owner_id !== (int) $print_agent->owner_id || ActualizacionDelSistemaHelper::esta_bloqueado($owner_id)) {
                return null;
            }

            // Las cajas del mismo negocio y frente comparten la consulta. Si rota la clave saliente,
            // el hash cambia y la respuesta anterior deja de usarse, sin guardar la credencial en caché.
            $cache_key = 'print-agent:upgrade:' . hash('sha256', implode('|', [$owner_id, $admin_url, $admin_key, $front_id, $version]));
            $upgrade_uuid = Cache::get($cache_key);
            if ($upgrade_uuid === null) {
                // Con cajas simultáneas, sólo la que toma el lock no bloqueante llama al Admin.
                $upgrade_uuid = Cache::lock($cache_key . ':refresh', 4)->get(function () use ($cache_key, $admin_url, $admin_key, $front_id, $version) {
                    // Una caja que haya terminado justo antes de tomar el lock puede completar la caché.
                    $confirmed = Cache::get($cache_key);
                    if ($confirmed === null) {
                        $confirmed = $this->confirmed_upgrade($admin_url, $admin_key, $front_id, $version);
                        Cache::put($cache_key, $confirmed, $confirmed === '' ? self::NEGATIVE_CACHE_SECONDS : self::OFFER_CACHE_SECONDS);
                    }

                    return $confirmed;
                });
            }

            return is_string($upgrade_uuid) && Str::isUuid($upgrade_uuid) ? $upgrade_uuid : null;
        } catch (\Throwable $error) {
            return null;
        }
    }

    /**
     * Lee el cierre en Admin sin seguir redirecciones ni reenviar el token de impresión.
     * @param string $admin_url Base HTTPS del Admin configurado.
     * @param string $admin_key Credencial saliente exclusiva del servidor ERP.
     * @param int $front_id Frente real de este ERP según el despliegue.
     * @param string $version Versión realmente instalada.
     * @return string UUID confirmado o cadena vacía para cachear un resultado negativo.
     */
    private function confirmed_upgrade(string $admin_url, string $admin_key, int $front_id, string $version): string
    {
        try {
            // El siguiente heartbeat retoma la consulta si éste falla.
            $response = Http::withHeaders(['X-Admin-Api-Key' => $admin_key])->acceptJson()
                ->timeout(2)->withOptions(['connect_timeout' => 1, 'allow_redirects' => false])
                ->get($admin_url . '/api/inbound/print-agent/upgrade', ['front_id' => $front_id, 'version' => $version]);

            // Sólo una respuesta final con el UUID esperado acredita un cierre.
            $upgrade_uuid = $response->status() === 200 ? $response->json('upgrade_id') : null;

            return is_string($upgrade_uuid) && Str::isUuid($upgrade_uuid) ? $upgrade_uuid : '';
        } catch (\Throwable $error) {
            return '';
        }
    }

    /**
     * Valida una base HTTPS sin credenciales, parámetros ni segmentos que cambien el destino.
     * @param string $url Base recibida de la configuración del servidor.
     * @return string|null
     */
    private function https_base(string $url): ?string
    {
        // Un prefijo literal como /public es válido para instalaciones compartidas.
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
            return null;
        }

        // Se descartan rutas relativas o escapadas antes de anexar la ruta interna fija.
        $path = $parts['path'] ?? '';
        if (!preg_match('~\A(?:/[a-zA-Z0-9_.-]+)*\z~', $path) || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            return null;
        }

        return $url;
    }
}
