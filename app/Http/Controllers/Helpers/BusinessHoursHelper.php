<?php

namespace App\Http\Controllers\Helpers;

use App\Models\BusinessHoursConfig;
use App\Services\BusinessHoursReader;
use App\Services\BusinessHoursWeekResolver;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Lectura y guardado del horario comercial desde el sistema (ABM > Horarios, contrato C3).
 *
 * No habla con el admin: deja la fila pendiente y el envío lo hace el comando `horarios:enviar-al-admin`.
 */
class BusinessHoursHelper
{
    /**
     * El horario del comercio con la forma de C3.
     *
     * @param  int  $owner_id  Dueño del comercio.
     * @param  bool  $can_edit  Si quien pregunta puede guardar.
     * @return array
     */
    public static function leer(int $owner_id, bool $can_edit): array
    {
        $resolver = new BusinessHoursWeekResolver();
        $reader = BusinessHoursReader::for_user($owner_id);

        $days = [];

        foreach ($reader->dias_crudos() as $day) {
            if (!isset($day['dia'])) {
                continue;
            }

            $key = (string) $day['dia'];

            $days[] = [
                'dia'       => $key,
                'dia_label' => isset(BusinessHoursWeekResolver::DAY_LABELS[$key]) ? BusinessHoursWeekResolver::DAY_LABELS[$key] : $key,
                'rangos'    => isset($day['rangos']) && is_array($day['rangos']) ? array_values($day['rangos']) : [],
            ];
        }

        /* «Así queda tu semana» es lo que lee el agente: la semana guardada. Sin horarios, siete sin configurar. */
        if ($reader->hay_dato()) {
            $week = [];

            foreach ($reader->semana() as $day) {
                unset($day['hay_dato']);
                $week[] = $day;
            }
        } else {
            $week = $resolver->semana([]);
        }

        return [
            'timezone'    => $reader->timezone(),
            'day_keys'    => $resolver->day_keys(),
            'dias'        => $days,
            'semana'      => $week,
            'hay_dato'    => $reader->hay_dato(),
            'puede_editar' => $can_edit,
        ];
    }

    /**
     * Guarda una edición hecha en el sistema.
     *
     * La fecha que queda es max(ahora, anterior + 1 segundo): si la anterior vino de un reloj adelantado, guardar
     * «ahora» dejaría a esta edición como más vieja y perdería contra el admin.
     *
     * @param  int  $owner_id  Dueño del comercio.
     * @param  array  $days  Días ya validados por BusinessHoursWeekResolver::validar().
     * @return void
     */
    public static function guardar(int $owner_id, array $days): void
    {
        try {
            self::escribir($owner_id, $days);
        } catch (QueryException $e) {
            /* Dos primeras escrituras a la vez chocan contra el unique (23000) o en deadlock (40001): a la segunda
               vuelta la fila ya existe. */
            if (!in_array((string) $e->getCode(), ['23000', '40001'], true)) {
                throw $e;
            }

            self::escribir($owner_id, $days);
        }
    }

    /**
     * La escritura, con la fila bloqueada.
     *
     * @param  int  $owner_id
     * @param  array  $days
     * @return void
     */
    private static function escribir(int $owner_id, array $days): void
    {
        DB::transaction(function () use ($owner_id, $days) {
            $config = BusinessHoursConfig::where('user_id', $owner_id)->lockForUpdate()->first();

            if (is_null($config)) {
                $config = new BusinessHoursConfig(['user_id' => $owner_id]);
            }

            $edited_at = Carbon::now()->startOfSecond();

            if (!is_null($config->editado_en) && $edited_at->lessThanOrEqualTo($config->editado_en)) {
                $edited_at = $config->editado_en->copy()->addSecond();
            }

            // Sin días = sin horarios (no «cerrado»): misma forma que manda el admin en ese caso.
            $configured = count($days) > 0;

            $config->fill([
                'timezone'        => (string) config('app.timezone'),
                'actualizado_en'  => $edited_at->toIso8601String(),
                'configurado'     => $configured,
                'semana'          => $configured ? (new BusinessHoursWeekResolver())->semana($days) : [],
                'dias_crudos'     => $days,
                'editado_en'      => $edited_at,
                'pendiente_admin' => true,
            ]);

            $config->save();
        });
    }
}
