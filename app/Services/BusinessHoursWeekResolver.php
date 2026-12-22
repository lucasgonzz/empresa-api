<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Valida los días que carga el negocio desde su sistema y arma la `semana` resuelta.
 *
 * 🔴 ES LA COPIA DE DOS PIEZAS DEL ADMIN (`ClientScheduleReplacementService::validar()` y
 * `ClientScheduleSyncService::semana_resuelta()`), porque el guardado tiene que servir con el admin caído. Las dos
 * copias están atadas por el mismo archivo de casos en los dos repos
 * (`tests/Fixtures/horarios/semana_resuelta.json`): si se cambia una regla acá, se cambia allá y en el archivo.
 *
 * Precedencia: la fila 'todos' actúa por todos los días, salvo los que tienen fila propia, que la pisa siempre
 * (incluso vacía: así se dice «ese día cerramos»). Sin fila propia ni 'todos' el día está sin configurar, que no
 * es lo mismo que cerrado.
 */
class BusinessHoursWeekResolver
{
    /** Claves de día válidas, en orden de presentación, con su etiqueta. */
    const DAY_LABELS = [
        'todos'     => 'Todos los días',
        'lunes'     => 'Lunes',
        'martes'    => 'Martes',
        'miercoles' => 'Miércoles',
        'jueves'    => 'Jueves',
        'viernes'   => 'Viernes',
        'sabado'    => 'Sábado',
        'domingo'   => 'Domingo',
    ];

    /** Clave de día por índice de `Carbon::dayOfWeek` (0 = domingo). */
    const DAY_KEYS_BY_DOW = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];

    /** Una hora 'HH:MM' de 00:00 a 23:59. */
    const HOUR_REGEX = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';

    /**
     * Las claves de día con su etiqueta, para armar el selector de la pantalla.
     *
     * @return array<int, array<string, string>>
     */
    public function day_keys(): array
    {
        $keys = [];

        foreach (self::DAY_LABELS as $key => $label) {
            $keys[] = ['key' => $key, 'label' => $label];
        }

        return $keys;
    }

    /**
     * Valida el cuerpo entero y lo devuelve normalizado (rangos ordenados por apertura), sin tocar la base.
     *
     * Reglas: `dias` es lista (vacía es válida: sin horarios); cada día existe y no se repite; `rangos` es lista
     * (vacía = cerrado); horas 'HH:MM'; el cierre es posterior a la apertura (un rango no cruza la medianoche);
     * dos rangos del mismo día no se superponen (tocarse sí se puede).
     *
     * @param  array  $input  Cuerpo crudo del pedido.
     * @return array<int, array>  [['dia' => ..., 'dia_label' => ..., 'rangos' => [...]], ...]
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function validar(array $input): array
    {
        Validator::make($input, [
            'dias'                  => ['present', 'array'],
            'dias.*.dia'            => ['required', 'string', 'in:' . implode(',', array_keys(self::DAY_LABELS))],
            'dias.*.rangos'         => ['present', 'array'],
            'dias.*.rangos.*.desde' => ['required', 'string', 'regex:' . self::HOUR_REGEX],
            'dias.*.rangos.*.hasta' => ['required', 'string', 'regex:' . self::HOUR_REGEX],
        ], [
            'dias.present'                   => 'Falta la lista de días.',
            'dias.array'                     => 'La lista de días no es válida.',
            'dias.*.dia.required'            => 'Hay un día sin elegir.',
            'dias.*.dia.string'              => 'Hay un día que no es válido.',
            'dias.*.dia.in'                  => 'Hay un día que no es válido.',
            'dias.*.rangos.present'          => 'Faltan los horarios de un día.',
            'dias.*.rangos.array'            => 'Los horarios de un día no son válidos.',
            'dias.*.rangos.*.desde.required' => 'Falta una hora de apertura.',
            'dias.*.rangos.*.desde.string'   => 'Hay una hora de apertura que no es válida.',
            'dias.*.rangos.*.desde.regex'    => 'Hay una hora de apertura que no es válida (tiene que ser HH:MM).',
            'dias.*.rangos.*.hasta.required' => 'Falta una hora de cierre.',
            'dias.*.rangos.*.hasta.string'   => 'Hay una hora de cierre que no es válida.',
            'dias.*.rangos.*.hasta.regex'    => 'Hay una hora de cierre que no es válida (tiene que ser HH:MM).',
        ])->validate();

        $days = [];
        $seen = [];

        foreach ($input['dias'] as $index => $day) {
            $key = (string) $day['dia'];

            if (isset($seen[$key])) {
                throw ValidationException::withMessages([
                    'dias.' . $index . '.dia' => 'El día "' . self::DAY_LABELS[$key] . '" está cargado más de una vez.',
                ]);
            }

            $seen[$key] = true;

            $days[] = [
                'dia'       => $key,
                'dia_label' => self::DAY_LABELS[$key],
                'rangos'    => $this->validar_rangos($day['rangos'], $key, $index),
            ];
        }

        return $days;
    }

    /**
     * Los siete días resueltos, de domingo (0) a sábado (6), con la forma que manda el admin.
     *
     * @param  array  $days  Días ya validados.
     * @return array<int, array>
     */
    public function semana(array $days): array
    {
        $by_key = [];

        foreach ($days as $day) {
            $by_key[$day['dia']] = $day['rangos'];
        }

        $week = [];

        foreach (self::DAY_KEYS_BY_DOW as $dow => $key) {
            if (isset($by_key[$key])) {
                $origin = 'dia_propio';
                $ranges = $by_key[$key];
            } elseif (isset($by_key['todos'])) {
                $origin = 'todos_los_dias';
                $ranges = $by_key['todos'];
            } else {
                $origin = 'sin_configurar';
                $ranges = [];
            }

            $close = null;

            foreach ($ranges as $range) {
                if (is_null($close) || strcmp($range['hasta'], $close) > 0) {
                    $close = $range['hasta'];
                }
            }

            $configured = $origin !== 'sin_configurar';

            $week[] = [
                'dia_semana' => $dow,
                'dia'        => $key,
                'dia_label'  => self::DAY_LABELS[$key],
                // Tres valores: true abre, false cerrado, null sin configurar.
                'abierto'    => $configured ? count($ranges) > 0 : null,
                'estado'     => $configured ? (count($ranges) > 0 ? 'con_horario' : 'cerrado') : 'sin_configurar',
                'origen'     => $origin,
                'rangos'     => $ranges,
                'cierre'     => $close,
            ];
        }

        return $week;
    }

    /**
     * Valida y ordena los rangos de un día (las horas ya pasaron el formato).
     *
     * @param  array  $raw  Rangos tal como vinieron.
     * @param  string  $key  Clave del día, para el mensaje.
     * @param  int|string  $index  Posición del día, para el campo del error.
     * @return array<int, array<string, string>>
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    private function validar_rangos(array $raw, string $key, $index): array
    {
        $ranges = [];

        foreach ($raw as $range) {
            $ranges[] = ['desde' => (string) $range['desde'], 'hasta' => (string) $range['hasta']];
        }

        // Con 'HH:MM' garantizado, comparar como texto es comparar horas.
        usort($ranges, function ($a, $b) {
            return strcmp($a['desde'], $b['desde']);
        });

        $previous = null;

        foreach ($ranges as $range) {
            if (strcmp($range['hasta'], $range['desde']) <= 0) {
                throw ValidationException::withMessages([
                    'dias.' . $index . '.rangos' => 'En "' . self::DAY_LABELS[$key] . '", la hora de cierre (' . $range['hasta']
                        . ') tiene que ser posterior a la de apertura (' . $range['desde'] . ').',
                ]);
            }

            if (!is_null($previous) && strcmp($range['desde'], $previous['hasta']) < 0) {
                throw ValidationException::withMessages([
                    'dias.' . $index . '.rangos' => 'En "' . self::DAY_LABELS[$key] . '", los horarios ' . $previous['desde'] . '–'
                        . $previous['hasta'] . ' y ' . $range['desde'] . '–' . $range['hasta'] . ' se solapan.',
                ]);
            }

            $previous = $range;
        }

        return $ranges;
    }
}
