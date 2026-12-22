<?php

namespace App\Services;

use App\Http\Controllers\Helpers\asistente_ia\AsistenteCanalHelper;
use App\Jobs\EnviarPedidoDeImagenAlAdminJob;
use App\Models\BusinessHoursConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Manda al admin el horario editado en el sistema (contrato C2: `PUT {admin}/api/inbound/business-hours`).
 *
 * Es el único camino de ida. La fila queda pendiente hasta que el admin contesta 200 (lo aplicó) o 409 (tiene uno
 * más nuevo y lo va a mandar); cualquier otra cosa se reintenta en la corrida siguiente.
 */
class BusinessHoursAdminSync
{
    /** Ruta de C2 en el admin. */
    const PATH = '/api/inbound/business-hours';

    /** Clave de caché que limita el aviso al log a uno por hora. */
    const WARNING_CACHE_KEY = 'business_hours_admin_sync_warning';

    /** Clave de caché que limita a uno por día el aviso de que no hay dueño de la instancia. */
    const NO_OWNER_CACHE_KEY = 'business_hours_admin_sync_no_owner';

    /**
     * ¿Hay algo para mandar y a dónde? Es el gate del programador de tareas.
     *
     * Puede lanzar si la columna todavía no existe: el gate del Kernel lo atrapa y corre el comando, que sale solo.
     *
     * @return bool
     */
    public static function hay_para_enviar(): bool
    {
        return self::url() !== ''
            && self::clave() !== ''
            && BusinessHoursConfig::where('pendiente_admin', true)->exists();
    }

    /**
     * Manda el horario pendiente del comercio de esta instancia.
     *
     * @return void
     */
    public function enviar(): void
    {
        if (!Schema::hasColumn('business_hours_configs', 'pendiente_admin') || self::url() === '' || self::clave() === '') {
            return;
        }

        /* La clave identifica a ESTE cliente en el admin: se manda sólo el horario del dueño de la instancia, con
           el mismo criterio con el que se recibe el push. */
        $owner = AsistenteCanalHelper::dueno();

        if (is_null($owner)) {
            $this->avisar_sin_dueno();

            return;
        }

        $config = BusinessHoursConfig::where('user_id', $owner->id)
            ->where('pendiente_admin', true)
            ->whereNotNull('editado_en')
            ->first();

        if (is_null($config)) {
            return;
        }

        // La fecha tal como está en la base: con ella se confirma que nadie editó durante el envío.
        $sent_edited_at = $config->getRawOriginal('editado_en');

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-Admin-Api-Key' => self::clave()])
                ->withOptions(['connect_timeout' => 5])
                ->timeout(15)
                ->put(self::url() . self::PATH, $this->payload($config));
        } catch (\Throwable $e) {
            $this->avisar('sin respuesta del admin: ' . $e->getMessage());

            return;
        }

        if ($response->status() !== 200 && $response->status() !== 409) {
            $this->avisar('el admin contestó HTTP ' . $response->status());

            return;
        }

        BusinessHoursConfig::where('id', $config->id)
            ->where('editado_en', $sent_edited_at)
            ->update(['pendiente_admin' => false]);
    }

    /**
     * El cuerpo de C2: `editado_en` ISO 8601 con zona, zona horaria y los días sin etiquetas.
     *
     * @param  \App\Models\BusinessHoursConfig  $config
     * @return array
     */
    private function payload(BusinessHoursConfig $config): array
    {
        $days = [];

        foreach ((array) $config->dias_crudos as $day) {
            $ranges = [];

            foreach ((array) ($day['rangos'] ?? []) as $range) {
                $ranges[] = ['desde' => $range['desde'], 'hasta' => $range['hasta']];
            }

            $days[] = ['dia' => $day['dia'], 'rangos' => $ranges];
        }

        return [
            'editado_en' => $config->editado_en->toIso8601String(),
            'timezone'   => (string) ($config->timezone ?: config('app.timezone')),
            'dias'       => $days,
        ];
    }

    /**
     * Deja el aviso en el log, como mucho una vez por hora.
     *
     * @param  string  $reason
     * @return void
     */
    private function avisar(string $reason): void
    {
        if (Cache::add(self::WARNING_CACHE_KEY, 1, 3600)) {
            Log::warning('horarios:enviar-al-admin: el horario quedó pendiente, se reintenta: ' . $reason);
        }
    }

    /**
     * Hay horarios pendientes y no se sabe de qué dueño son los de esta instancia: se avisa una vez por día.
     *
     * @return void
     */
    private function avisar_sin_dueno(): void
    {
        if (BusinessHoursConfig::where('pendiente_admin', true)->exists() && Cache::add(self::NO_OWNER_CACHE_KEY, 1, 86400)) {
            Log::warning('horarios:enviar-al-admin: hay horarios pendientes y no se puede determinar el dueño de la instancia (revisar USER_ID).');
        }
    }

    /** @return string URL base del admin, sin `/api`. */
    private static function url(): string
    {
        return EnviarPedidoDeImagenAlAdminJob::base_del_admin();
    }

    /** @return string Clave con la que esta instancia le habla al admin. */
    private static function clave(): string
    {
        return trim((string) config('services.admin_api.inbound_key'));
    }
}
