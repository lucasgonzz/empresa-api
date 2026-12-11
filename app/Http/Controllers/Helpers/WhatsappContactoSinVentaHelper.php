<?php

namespace App\Http\Controllers\Helpers;

use App\Models\Provider;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\BusinessHoursReader;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LO QUE EL AGENTE DE CLIENTES POR WHATSAPP NO LE VENDE NI LE CONTESTA DE MÁS (misión asistente-diario-20261211: L6, L7 y K4).
 *
 * 🔴 L6 — EL CASO REAL: un distribuidor le escribió al comercio «Mañana andamos por la zona avisame si necesitan algo» y el agente le ofreció precios
 * como si fuera un cliente. Si el teléfono del chat es el de un proveedor cargado del MISMO dueño (se comparan los últimos 10 dígitos), el agente no
 * llama al modelo: deja una respuesta neutra y el chat queda marcado como consulta para el comercio. La regla del prompt cubre al viajante que no
 * está cargado como proveedor.
 *
 * 🔴 L7 — EL CASO REAL (Ferre Total, chat 134, mensajes 620-623): el agente se despidió («¡Gracias a vos! Que tengas buen día»), el cliente contestó
 * «Igualmente» y el agente volvió a despedirse. Si la última saliente de la IA fue un cierre de cortesía y lo único que escribió el cliente desde
 * entonces es otro cierre, el agente se calla.
 *
 * 🔴 K4 — EL CASO REAL: el agente dijo «mañana sábado de 8 a 13» un miércoles porque no sabía qué día era. `nota_de_fecha_y_horario()` arma la
 * línea interna con la fecha y la hora del comercio, mañana, y el horario de hoy y de mañana si está cargado.
 *
 * Nunca lanza: ante cualquier falla devuelve «no» (el agente contesta como siempre) o una nota vacía.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class WhatsappContactoSinVentaHelper
{
    /** Lo que se le contesta a un proveedor (sin llamar al modelo). */
    const RESPUESTA_A_PROVEEDOR = 'Gracias, le paso tu mensaje al equipo del comercio.';

    /** Cómo empieza la nota del seguimiento de un proveedor; sigue su nombre. */
    const NOTA_DE_PROVEEDOR = 'Mensaje de proveedor: ';

    /**
     * Las frases que, solas o juntas, forman un cierre de cortesía (normalizadas: minúsculas, sin tildes ni signos). Las más largas primero,
     * para que «muchas gracias» no se coma «gracias» a medias.
     */
    const FRASES_DE_CIERRE = [
        'que tengas un buen dia', 'que tengas buen dia', 'que tengas buenas tardes', 'que tengas buena tarde', 'que tengas buenas noches',
        'que tengas buena noche', 'que descanses', 'buen fin de semana', 'gracias a vos', 'a vos tambien', 'muchas gracias', 'mil gracias',
        'hasta luego', 'hasta manana', 'nos vemos', 'buenas tardes', 'buenas noches', 'un abrazo', 'buen dia', 'igualmente', 'buenisimo',
        'perfecto', 'gracias', 'saludos', 'abrazo', 'genial', 'okey', 'dale', 'listo', 'joya', 'chau', 'chao', 'igual', 'a vos', 'ok',
    ];

    /** Frases (normalizadas) que hacen de la saliente del agente una despedida si no pregunta nada. */
    const FRASES_DE_DESPEDIDA = [
        'que tengas', 'cualquier cosa me escribis', 'cualquier cosa escribime', 'cualquier cosa avisame', 'cualquier cosa nos escribis',
        'estamos en contacto', 'hasta luego', 'saludos', 'buen dia', 'buenas tardes', 'buenas noches', 'de nada',
    ];

    /**
     * El proveedor del dueño del chat cuyo teléfono coincide con el del chat (últimos 10 dígitos), o null.
     *
     * Sólo proveedores del MISMO dueño (`user_id` del chat). Si dos proveedores comparten el número, el primero por id: es proveedor igual.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return \App\Models\Provider|null
     */
    public static function proveedor_del_chat(WhatsappChat $chat)
    {
        try {

            if (trim((string) $chat->phone) === '') {

                return null;
            }

            $candidatos = Provider::where('user_id', (int) $chat->user_id)
                                  ->whereNotNull('phone')
                                  ->where('phone', '!=', '')
                                  ->orderBy('id')
                                  ->get(['id', 'name', 'phone']);

            foreach ($candidatos as $proveedor) {

                if (WhatsappPhoneHelper::matches($proveedor->phone, $chat->phone)) {

                    return $proveedor;
                }
            }

        } catch (\Throwable $e) {

            Log::channel('daily')->warning('WhatsappContactoSinVentaHelper: no se pudo buscar el proveedor del chat; el agente contesta como siempre.', [
                'chat_id' => (int) $chat->id,
                'error'   => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * La nota del seguimiento de un proveedor, acotada al largo de la columna (255).
     *
     * @param  \App\Models\Provider  $proveedor
     * @return string
     */
    public static function nota_del_proveedor(Provider $proveedor)
    {
        return mb_substr(self::NOTA_DE_PROVEEDOR . trim((string) $proveedor->name), 0, 200);
    }

    /**
     * true si ya se le contestó al proveedor y el chat sigue como consulta para el comercio: no se vuelve a contestar.
     *
     * Vale si la última saliente del chat es la respuesta neutra, o si el chat ya está marcado como consulta.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return bool
     */
    public static function ya_se_le_contesto_al_proveedor(WhatsappChat $chat)
    {
        if ((string) $chat->follow_up === WhatsappChat::FOLLOW_UP_CONSULTA) {

            return true;
        }

        $ultima = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                                     ->where('direction', 'out')
                                     ->orderBy('id', 'DESC')
                                     ->first();

        return !is_null($ultima) && trim((string) $ultima->body) === self::RESPUESTA_A_PROVEEDOR;
    }

    /**
     * El texto sin acentos, en minúsculas, sin signos ni emojis y con los espacios colapsados.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function normalizar($texto)
    {
        $simple = Str::ascii(mb_strtolower((string) $texto, 'UTF-8'));

        $sin_signos = preg_replace('/[^a-z0-9\s]+/u', ' ', $simple);

        return trim((string) preg_replace('/\s+/u', ' ', (string) $sin_signos));
    }

    /**
     * true si el texto es sólo un cierre de cortesía: «Igualmente», «Perfecto, muchas gracias», «👍», «Gracias a vos, que tengas buen día».
     *
     * Lista cerrada de frases (FRASES_DE_CIERRE), solas o combinadas, sin ninguna otra palabra: «Gracias, ¿tienen envío?» NO es un cierre.
     * Un texto de sólo emojis o signos (con algo escrito) sí.
     *
     * @param  string  $texto
     * @return bool
     */
    public static function es_cierre_de_cortesia($texto)
    {
        $original = trim((string) $texto);

        if ($original === '' || mb_strpos($original, '?') !== false) {

            return false;
        }

        $resto = self::normalizar($original);

        // Sólo emojis o signos: un 👌 o un 👍 es un acuse.
        if ($resto === '') {

            return true;
        }

        while ($resto !== '') {

            $consumio = false;

            foreach (self::FRASES_DE_CIERRE as $frase) {

                if ($resto === $frase || strpos($resto, $frase . ' ') === 0) {

                    $resto = trim(substr($resto, strlen($frase)));
                    $consumio = true;

                    break;
                }
            }

            if (!$consumio) {

                return false;
            }
        }

        return true;
    }

    /**
     * true si el texto que mandó el agente fue un cierre: una cortesía o una despedida que no pregunta nada.
     *
     * @param  string  $texto
     * @return bool
     */
    public static function es_una_despedida($texto)
    {
        $original = trim((string) $texto);

        if ($original === '' || mb_strpos($original, '?') !== false) {

            return false;
        }

        if (self::es_cierre_de_cortesia($original)) {

            return true;
        }

        // Una despedida es corta: «Cualquier cosa avisame, que tengas buen día» sí; un párrafo con precios y «saludos» al final no.
        if (mb_strlen($original) > 140) {

            return false;
        }

        $normalizado = self::normalizar($original);

        foreach (self::FRASES_DE_DESPEDIDA as $frase) {

            if (strpos($normalizado, $frase) !== false) {

                return true;
            }
        }

        return false;
    }

    /**
     * true si lo único que falta contestar son cierres de cortesía del cliente y lo último que dijo el agente fue una despedida (L7).
     *
     * La última saliente tiene que ser del agente (`source` `ia`) y estar enviada (no un borrador `a_confirmar`); todo lo que escribió el
     * cliente desde entonces tiene que ser un cierre. Con una saliente de una persona, o sin entrantes, no aplica.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return bool
     */
    public static function solo_hay_cortesia_tras_una_despedida(WhatsappChat $chat)
    {
        try {

            $ultima_saliente = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                                                  ->where('direction', 'out')
                                                  ->orderBy('id', 'DESC')
                                                  ->first();

            if (is_null($ultima_saliente) || (string) $ultima_saliente->source !== 'ia' || (string) $ultima_saliente->ai_status === 'a_confirmar') {

                return false;
            }

            if (!self::es_una_despedida((string) $ultima_saliente->body)) {

                return false;
            }

            $entrantes = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                                            ->where('direction', 'in')
                                            ->where('id', '>', (int) $ultima_saliente->id)
                                            ->orderBy('id')
                                            ->get(['id', 'body', 'media_type']);

            if (!count($entrantes)) {

                return false;
            }

            foreach ($entrantes as $entrante) {

                // Una foto o un audio no es un cierre aunque no traiga texto.
                if (trim((string) $entrante->media_type) !== '' || !self::es_cierre_de_cortesia((string) $entrante->body)) {

                    return false;
                }
            }

            return true;

        } catch (\Throwable $e) {

            Log::channel('daily')->warning('WhatsappContactoSinVentaHelper: no se pudo revisar el cierre de cortesía; el agente contesta como siempre.', [
                'chat_id' => (int) $chat->id,
                'error'   => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Un rango del horario como «8 a 13» o «8:30 a 13:30».
     *
     * @param  array  $rango  `{desde: 'HH:MM', hasta: 'HH:MM'}`.
     * @return string
     */
    protected static function rango_en_palabras(array $rango)
    {
        $hora = function ($texto) {

            $partes = explode(':', (string) $texto);
            $horas  = (string) (int) $partes[0];
            $minutos = isset($partes[1]) ? $partes[1] : '00';

            return $minutos === '00' ? $horas : $horas . ':' . $minutos;
        };

        return $hora(isset($rango['desde']) ? $rango['desde'] : '') . ' a ' . $hora(isset($rango['hasta']) ? $rango['hasta'] : '');
    }

    /**
     * El horario de un día para decirlo en la nota: «8 a 13 y 16 a 20», «cerrado», o null si no se sabe (un día sin horario cargado NO es cerrado).
     *
     * @param  array  $dia  Lo que devuelve BusinessHoursReader::dia_de_fecha().
     * @return string|null
     */
    protected static function horario_del_dia(array $dia)
    {
        if (!isset($dia['abierto']) || is_null($dia['abierto'])) {

            return null;
        }

        if ($dia['abierto'] === false) {

            return 'cerrado';
        }

        $rangos = [];

        foreach ((isset($dia['rangos']) && is_array($dia['rangos'])) ? $dia['rangos'] : [] as $rango) {

            if (is_array($rango)) {
                $rangos[] = self::rango_en_palabras($rango);
            }
        }

        return count($rangos) ? implode(' y ', $rangos) : null;
    }

    /**
     * true si lo que escribió el cliente habla de un día, de «hoy» o «mañana», de la hora o del horario del comercio.
     *
     * @param  string  $texto
     * @return bool
     */
    public static function habla_de_dias_u_horarios($texto)
    {
        return preg_match(
            '/\b(?:hoy|manana|pasado|horarios?|horas?|abren|abris|abrimos|abre|abierto|cierran|cerrado|cierra|atienden|atiende|lunes|martes|miercoles|jueves|viernes|sabados?|domingos?|semana|feriado|tarde|noche|temprano|entrega|retiro|retirar|pasar|paso)\b/u',
            self::normalizar($texto)
        ) === 1;
    }

    /**
     * La nota interna que va en el último mensaje del turno con la fecha y la hora del comercio (K4).
     *
     * «[Nota interna del sistema] Hoy es miércoles 09/12/2026, 13:25 (hora del comercio). Mañana es jueves 10/12. Horario de hoy: 8 a 13.
     * Horario de mañana: 8 a 13 y 16 a 20.» Los horarios sólo si el comercio los cargó; un día sin horario no se dice cerrado. Va en la parte
     * variable del turno (no en el system) para no romper el caché del prompt.
     *
     * @param  int  $user_id  El dueño del bot.
     * @param  string  $mensajes_del_cliente  Lo que el cliente escribió y falta contestar.
     * @return string  La nota, o '' si no hace falta o no se pudo armar.
     */
    public static function nota_de_fecha_y_horario($user_id, $mensajes_del_cliente = '')
    {
        try {

            // Sólo cuando el cliente habla de días u horarios: en el resto de los turnos el payload queda byte por byte como antes.
            if (!self::habla_de_dias_u_horarios($mensajes_del_cliente)) {

                return '';
            }

            $lector = BusinessHoursReader::for_user_o_instancia((int) $user_id);

            $zona   = $lector->timezone();
            $hoy    = Carbon::now($zona)->locale('es');
            $manana = $hoy->copy()->addDay();

            $nota = '[Nota interna del sistema] Hoy es ' . $hoy->isoFormat('dddd DD/MM/YYYY, HH:mm') . ' (hora del comercio). Mañana es '
                . $manana->isoFormat('dddd DD/MM') . '.';

            if ($lector->hay_dato()) {

                $de_hoy    = self::horario_del_dia($lector->dia_de_fecha($hoy));
                $de_manana = self::horario_del_dia($lector->dia_de_fecha($manana));

                if (!is_null($de_hoy)) {
                    $nota .= ' Horario de hoy: ' . $de_hoy . '.';
                }

                if (!is_null($de_manana)) {
                    $nota .= ' Horario de mañana: ' . $de_manana . '.';
                }
            }

            return $nota . ' Usá estas fechas para decir «hoy», «mañana» o el día de la semana; no los adivines.';

        } catch (\Throwable $e) {

            Log::channel('daily')->warning('WhatsappContactoSinVentaHelper: no se pudo armar la nota de fecha y horario; el turno va sin ella.', ['error' => $e->getMessage()]);

            return '';
        }
    }
}
