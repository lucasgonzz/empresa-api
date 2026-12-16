<?php

namespace App\Http\Controllers\Helpers;

use App\Models\PruebaConfig;
use App\Models\User;
use App\Models\WelcomeTour;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Guarda por separado los tramos reproducidos y la posición de reanudación del dueño. */
class PrimerRecorridoHelper
{
    const VIDEO_ID = 'comerciocity-primer-recorrido-v1';

    const VIDEO_URL = 'https://videos.comerciocity.store/landing-prueba/' . self::VIDEO_ID . '.mp4';

    /** Duración del MP4 versionado medida con ffprobe. */
    const DURACION_MS = 3457833;
    const MAX_TRAMOS_POR_ENVIO = 120;

    /** Acota la fragmentación acumulada con margen para los saltos normales entre capítulos. */
    const MAX_TRAMOS_GUARDADOS = 3458;

    /** Tolera el final natural del navegador y el redondeo de los límites de reproducción. */
    const TOLERANCIA_FINAL_MS = 1000;

    /** Una diferencia leve de reloj entre navegador y servidor no debe afectar la reanudación. */
    const TOLERANCIA_RELOJ_MS = 60000;

    /** Comprueba que el alta use el destino HTTPS de videos de ComercioCity Store. */
    public static function url_valida($url): bool
    {
        if (!is_string($url) || strlen($url) > 500 || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $partes = parse_url($url);

        return ($partes['scheme'] ?? null) === 'https'
            && strcasecmp($partes['host'] ?? '', 'videos.comerciocity.store') === 0
            && strtolower(pathinfo($partes['path'] ?? '', PATHINFO_EXTENSION)) === 'mp4'
            && !isset($partes['user']) && !isset($partes['pass']) && !isset($partes['port']);
    }

    /** Inscribe exclusivamente al dueño creado durante la instalación, sin crear una prueba. */
    public static function enroll_owner(User $owner): void
    {
        WelcomeTour::create([
            'owner_id' => $owner->id,
            'primer_recorrido_url' => self::VIDEO_URL,
        ]);
    }

    /**
     * Busca el recorrido para la sesión sin inscribir a clientes anteriores. En una prueba nunca
     * se consulta la inscripción paga, aunque esté vencida o se haya omitido la URL del video.
     *
     * @return PruebaConfig|WelcomeTour|null
     */
    public static function enabled_tour(?User $user, Request $request): ?Model
    {
        if (!$user || !self::sesion_del_dueno($user, $request, (int) $user->id)) {
            return null;
        }

        if (PruebaHelper::puede_haber_prueba()) {
            // Cuando contrata, el dueño conserva la configuración y el avance sin fecha de vencimiento.
            $tour = PruebaHelper::activa($user->id) && !PruebaHelper::vencida($user->id)
                ? PruebaHelper::config($user->id) : null;
        } else {
            // Una demo por enlace mágico no es el dueño de una instalación. Durante un despliegue
            // parcial, la falta de la tabla nueva tampoco debe impedir iniciar sesión.
            if ($request->session()->has('demo_ingreso_token_id') || !Schema::hasTable('welcome_tours')) {
                return null;
            }
            $tour = WelcomeTour::where('owner_id', $user->id)->first();
        }

        return $tour && $tour->primer_recorrido_url ? $tour : null;
    }

    /** Solo la sesión real del dueño puede ver y registrar su recorrido. */
    public static function sesion_del_dueno(?User $usuario, Request $request, int $owner_id): bool
    {
        return $usuario !== null
            && (int) $usuario->id === $owner_id
            && PruebaHelper::es_sesion_web_del_dueno($usuario, $request)
            && !MostradorHelper::sesion_de_comerciocity($request);
    }

    /**
     * Arma el mismo resumen que recibe el dueño y que consulta el seguimiento del Admin.
     *
     * @param PruebaConfig|WelcomeTour|null $config
     */
    public static function resumen(?Model $config): ?array
    {
        if ($config === null || !$config->primer_recorrido_url) {
            return null;
        }

        $progreso = $config->primer_recorrido_progreso ?? [];
        $tramos = $progreso['tramos'] ?? [];
        $visto_ms = 0;
        foreach ($tramos as [$desde, $hasta]) {
            $visto_ms += $hasta - $desde;
        }

        $completo = $visto_ms >= self::DURACION_MS - self::TOLERANCIA_FINAL_MS;

        $resumen = [
            'video_id'         => self::VIDEO_ID,
            'url'              => $config->primer_recorrido_url,
            'posicion_ms'      => $progreso['posicion_ms'] ?? 0,
            'observado_en_ms'  => $progreso['observado_en_ms'] ?? null,
            'porcentaje_visto' => $completo ? 100 : min(99.9, round(100 * $visto_ms / self::DURACION_MS, 1)),
            'completo'         => $completo,
            'presentado'       => !empty($progreso['presentado']) || isset($progreso['posicion_ms']),
            'quitado'          => !empty($progreso['quitado']),
            'tour_visto'       => !empty($progreso['tour_visto']),
        ];

        if (!$completo && $resumen['posicion_ms'] >= self::DURACION_MS - self::TOLERANCIA_FINAL_MS) {
            $resumen['reanudar_ms'] = self::primer_tramo_pendiente($tramos);
        }

        return $resumen;
    }

    /** Valida el lote de reproducción que envía el navegador antes de escribir en la base. */
    public static function validar_progreso(Request $request): array
    {
        // Una acción cambia una bandera. Jamás debe adelantar el reloj del último lote reproducido.
        if ($request->has('accion')) {
            return Validator::make($request->all(), [
                'video_id' => 'required|string|max:80',
                'accion' => 'required|string|in:presentar,quitar,tour_visto',
                'tramos' => 'prohibited',
                'posicion_ms' => 'prohibited',
                'observado_en_ms' => 'prohibited',
            ])->validate();
        }

        $datos = Validator::make($request->all(), [
            'video_id' => 'required|string|max:80',
            'posicion_ms' => 'required|integer|min:0|max:' . self::DURACION_MS,
            'tramos' => 'present|array|max:' . self::MAX_TRAMOS_POR_ENVIO,
            'observado_en_ms' => 'nullable|integer|min:0|max:9007199254740991',
        ])->validate();

        foreach ($datos['tramos'] as $tramo) {
            if (!is_array($tramo) || array_keys($tramo) !== [0, 1]
                || !is_int($tramo[0]) || !is_int($tramo[1])
                || $tramo[0] < 0 || $tramo[0] >= $tramo[1] || $tramo[1] > self::DURACION_MS) {
                throw ValidationException::withMessages([
                    'tramos' => ['Cada tramo necesita un inicio y un fin válidos, en milisegundos.'],
                ]);
            }
        }

        return $datos;
    }

    /**
     * Serializa las escrituras de todos los dispositivos del dueño. Un reintento de un lote
     * anterior conserva la posición más reciente y suma los tramos que todavía faltaban.
     *
     * @param PruebaConfig|WelcomeTour $tour Registro habilitado en la sesión del dueño.
     */
    public static function registrar(Model $tour, array $datos): ?array
    {
        $resultado = DB::transaction(function () use ($tour, $datos) {
            $config = $tour->newQuery()->whereKey($tour->getKey())
                ->where('owner_id', $tour->owner_id)->lockForUpdate()->first();
            if ($config === null || !$config->primer_recorrido_url) {
                return null;
            }

            $progreso = $config->primer_recorrido_progreso ?? [];
            if (isset($datos['accion'])) {
                // Todas las transiciones son irreversibles, incluso con reintentos desde otra pestaña.
                if ($datos['accion'] === 'tour_visto') {
                    if (empty($progreso['quitado']) && !self::resumen($config)['completo']) {
                        throw ValidationException::withMessages([
                            'accion' => ['Primero terminá el video o quitalo de la barra.'],
                        ]);
                    }
                    $progreso['tour_visto'] = true;
                } elseif ($datos['accion'] === 'quitar') {
                    $progreso['quitado'] = true;
                }
                $progreso['presentado'] = true;
                $config->primer_recorrido_progreso = $progreso;
                $config->save();

                return self::resumen($config);
            }

            $progreso['tramos'] = self::unir_tramos(array_merge($progreso['tramos'] ?? [], $datos['tramos']));
            if (count($progreso['tramos']) > self::MAX_TRAMOS_GUARDADOS) {
                throw ValidationException::withMessages([
                    'tramos' => ['El avance tiene demasiados tramos de reproducción separados.'],
                ]);
            }

            $ahora_ms = (int) (microtime(true) * 1000);
            $observado_en_ms = (int) ($datos['observado_en_ms'] ?? $ahora_ms);
            // Un reloj demasiado adelantado no debe bloquear el próximo guardado de otro equipo.
            if ($observado_en_ms > $ahora_ms + self::TOLERANCIA_RELOJ_MS) {
                $observado_en_ms = $ahora_ms;
            }

            if (!isset($progreso['observado_en_ms']) || $observado_en_ms > $progreso['observado_en_ms']) {
                $progreso['posicion_ms'] = (int) $datos['posicion_ms'];
                $progreso['observado_en_ms'] = $observado_en_ms;
            }

            $config->primer_recorrido_progreso = $progreso;
            $config->save();

            return self::resumen($config);
        }, 3);

        PruebaHelper::olvidar_cache();

        return $resultado;
    }

    /** Une intervalos solapados y contiguos, sin sumar el espacio entre dos tramos separados. */
    private static function unir_tramos(array $tramos): array
    {
        usort($tramos, function (array $izquierda, array $derecha) {
            return $izquierda[0] <=> $derecha[0];
        });

        $union = [];
        foreach ($tramos as [$desde, $hasta]) {
            $ultimo = count($union) - 1;
            if ($ultimo >= 0 && $desde <= $union[$ultimo][1]) {
                $union[$ultimo][1] = max($union[$ultimo][1], $hasta);
            } else {
                $union[] = [$desde, $hasta];
            }
        }

        return $union;
    }

    /** Si llegó al final saltando capítulos, ofrece el primer tramo que le quedó pendiente. */
    private static function primer_tramo_pendiente(array $tramos): int
    {
        $anterior = 0;
        $primer_hueco = null;
        foreach ($tramos as [$desde, $hasta]) {
            if ($desde - $anterior >= self::TOLERANCIA_FINAL_MS) {
                return $anterior;
            }

            if ($desde > $anterior && $primer_hueco === null) {
                $primer_hueco = $anterior;
            }

            $anterior = $hasta;
        }

        return self::DURACION_MS - $anterior >= self::TOLERANCIA_FINAL_MS
            ? $anterior
            : ($primer_hueco ?? $anterior);
    }
}
