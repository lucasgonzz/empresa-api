<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\User;
use App\Services\BusinessHoursReader;
use Carbon\Carbon;

/**
 * Misión agente-empleados-horario-laboral (22/12/2026): la ÚNICA regla que decide si el agente le contesta a una
 * persona. La usan el canal de WhatsApp y el chat del panel, al RECIBIR el mensaje: un turno aceptado en horario se
 * contesta aunque el negocio cierre mientras se procesa.
 *
 * Con horarios cargados, un día sin configurar cuenta como cerrado: con sólo lunes a viernes, el domingo no se
 * contesta. Sin ningún horario cargado no se bloquea.
 *
 * PHP 7.4: sin match, str_contains, argumentos nombrados ni union types.
 */
class AccesoDelEmpleadoAlAgenteHelper
{
    /**
     * `error_mensaje` de los dos mensajes de un turno cortado. Los dos quedan 'listo' y se ven en pantalla, pero no
     * viajan al modelo: lo pedido fuera de hora no se ejecuta después, hay que volver a pedirlo.
     */
    const MARCA = 'turno_cortado_por_acceso';

    /** Motivo: el empleado no tiene habilitado hablar con el agente. */
    const SIN_HABILITAR = 'sin_habilitar';

    /** Motivo: tiene «sólo en horario laboral» y el negocio está cerrado ahora. */
    const FUERA_DE_HORARIO = 'fuera_de_horario';

    /** Texto para quien no está habilitado. */
    const TEXTO_SIN_HABILITAR = 'Tu usuario no tiene habilitado hablar con el agente. Si lo necesitás, pedíselo al dueño del negocio.';

    /** Texto base para quien escribe fuera de horario; si se sabe cuándo abre, se agrega una frase. */
    const TEXTO_FUERA_DE_HORARIO = 'Ahora estás fuera del horario laboral, así que no puedo responderte. Escribime de nuevo cuando estés en horario laboral.';

    /**
     * ¿Hay que cortar el turno de esta persona?
     *
     * El dueño nunca se corta. `admin_access` no exceptúa: el dueño tildó a propósito. Sin ningún horario cargado
     * no se bloquea, y con las columnas sin migrar (null) rige el default: habilitado y a cualquier hora.
     *
     * @param  \App\Models\User  $dueno  Dueño del comercio: de él es el horario.
     * @param  \App\Models\User  $persona  Quien escribe.
     * @return array|null  null = sigue como siempre; si no, ['motivo' => ..., 'texto' => ...].
     */
    public static function corte(User $dueno, User $persona): ?array
    {
        if (empty($persona->owner_id)) {
            return null;
        }

        if (!is_null($persona->agent_chat_enabled) && !(int) $persona->agent_chat_enabled) {
            return ['motivo' => self::SIN_HABILITAR, 'texto' => self::TEXTO_SIN_HABILITAR];
        }

        if (!(int) $persona->agent_chat_only_business_hours) {
            return null;
        }

        /*
         * 🔴 for_user() y no for_user_o_instancia(): en una base compartida el respaldo podría traer el horario
         * de otro negocio y bloquear mal.
         */
        $reader = BusinessHoursReader::for_user((int) $dueno->id);
        $now = Carbon::now();

        if (!self::cerrado_para_el_empleado($reader, $now)) {
            return null;
        }

        return [
            'motivo' => self::FUERA_DE_HORARIO,
            'texto'  => self::TEXTO_FUERA_DE_HORARIO . self::frase_de_apertura($reader->proxima_apertura($now, true)),
        ];
    }

    /**
     * ¿El negocio está cerrado a los efectos de este corte?
     *
     * A diferencia de estado_en() —que para el resto de los consumidores sigue diciendo «sin dato»—, acá un día
     * sin configurar de un negocio que sí cargó horarios es cerrado. Un día que abre pero sin rangos legibles no
     * bloquea.
     *
     * @param  \App\Services\BusinessHoursReader  $reader
     * @param  \Carbon\Carbon  $now
     * @return bool
     */
    private static function cerrado_para_el_empleado(BusinessHoursReader $reader, Carbon $now): bool
    {
        $state = $reader->estado_en($now);

        if ($state !== BusinessHoursReader::INSTANTE_SIN_DATO) {
            return $state === BusinessHoursReader::INSTANTE_CERRADO;
        }

        return $reader->hay_dato() && $reader->dia_de_fecha($now)['abierto'] === null;
    }

    /**
     * « El negocio abre hoy/mañana/el lunes a las HH:MM.», o nada si no se sabe cuándo abre.
     *
     * @param  array|null  $opening  Lo que devuelve BusinessHoursReader::proxima_apertura().
     * @return string
     */
    private static function frase_de_apertura(?array $opening): string
    {
        if (is_null($opening)) {
            return '';
        }

        if ($opening['dias'] === 0) {
            $when = 'hoy';
        } elseif ($opening['dias'] === 1) {
            $when = 'mañana';
        } else {
            $when = 'el ' . mb_strtolower($opening['dia_label'], 'UTF-8');
        }

        return ' El negocio abre ' . $when . ' a las ' . $opening['hora'] . '.';
    }
}
