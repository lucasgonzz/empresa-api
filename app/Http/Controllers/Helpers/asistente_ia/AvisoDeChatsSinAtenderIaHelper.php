<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiAvisoDelAsistente;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\BusinessHoursReader;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Aviso al dueño «tenés clientes esperando que les contestes por WhatsApp» (misión asistente-diario-20261219, Z2).
 *
 * El agente de WhatsApp deja un chat con seguimiento (`whatsapp_chats.follow_up` = pedido|consulta, desde `follow_up_at`)
 * cuando le dice al cliente «lo consulto y te confirmo» o le arma un pedido. Si nadie del negocio lo atiende, el chat
 * esperaba días sin que nadie se enterara. Este helper arma UN aviso por dueño y por corrida con los chats que esperan hace
 * más de HORAS_SIN_ATENDER, y viaja por el canal de recordatorios del asistente (`recordatorios-pendientes` /
 * `recordatorios/avisado`), el mismo del aviso de saldo agotado: el admin lo trata con un `id` opaco, así que no hace falta
 * ningún cambio allá.
 *
 * Una fila de `ai_avisos_del_asistente` (tipo `chats_sin_atender`, `uuid` = `YYYY-MM-DD-HH` de la corrida) es a la vez la marca
 * de «hay que avisar» (nace sin sellar) y el sello (se completa `avisado_por_whatsapp_at`). El tope de «una vez por chat y por
 * día» lo lleva `whatsapp_chats.follow_up_avisado_at`, que se escribe al REGISTRAR (no al sellar).
 *
 * Todo lo público nunca lanza: un fallo se loguea como warning y el comando sigue con el próximo dueño.
 *
 * PHP 7.4.
 */
class AvisoDeChatsSinAtenderIaHelper
{
    /** Prefijo del id del ítem; el id completo es el prefijo más el uuid `YYYY-MM-DD-HH`. */
    const PREFIJO_ID = 'recordatorio:chats_sin_atender:';

    /** Cuántas horas tiene que esperar un chat con seguimiento para que se avise. */
    const HORAS_SIN_ATENDER = 2;

    /** Ruta de la app a la que lleva el aviso. */
    const RUTA = '/whatsapp';

    /** Respaldo de horario comercial cuando el negocio no cargó el suyo: desde esta hora (inclusive)... */
    const HORA_DESDE = 9;

    /** ...hasta esta hora (exclusive), de lunes a sábado. */
    const HORA_HASTA = 20;

    /** Zona horaria del respaldo (la del negocio si cargó horario). */
    const ZONA_DE_RESPALDO = 'America/Argentina/Buenos_Aires';

    /** Cuántos clientes se nombran en el texto; el resto va como «y N clientes más». */
    const CHATS_NOMBRADOS = 8;

    /** Largo máximo de «qué pidió» (nota del agente o último mensaje del cliente). */
    const LARGO_DE_LO_QUE_PIDIO = 80;

    /** Cuántos nombres lleva el detalle (la variable de una sola línea de la plantilla). */
    const NOMBRES_EN_EL_DETALLE = 3;

    /** Largo máximo del detalle (Meta limita las variables de plantilla). */
    const LARGO_DEL_DETALLE = 200;

    /** Una fila sin sellar más vieja que esto no se ofrece (mismas horas de gracia que los recordatorios). */
    const HORAS_DE_GRACIA = RecordatoriosDelAsistenteHelper::HORAS_DE_GRACIA;

    /** Días de la semana en castellano, por índice de `Carbon::dayOfWeek` (0 = domingo). */
    const DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    /**
     * Registra el aviso de esta corrida para el dueño, si corresponde. Nunca lanza.
     *
     * Sale con null, sin escribir nada, si: el dueño no tiene la extensión del asistente, no tiene el agente de clientes activo,
     * tiene el saldo de IA del mes agotado, el canal del asistente no está vivo (el admin no consultó los recordatorios: no se
     * gasta la marca del día en un aviso que no va a salir), está fuera del horario comercial o no hay chats para avisar.
     *
     * @param  \App\Models\User  $dueno  El dueño (owner_id null).
     * @param  \Carbon\Carbon|null  $ahora  El momento de la corrida (null = ahora).
     * @return \App\Models\AiAvisoDelAsistente|null  La fila creada, o null si no se avisó.
     */
    public static function registrar(User $dueno, ?Carbon $ahora = null): ?AiAvisoDelAsistente
    {
        try {

            // Momento de la corrida.
            $ahora = is_null($ahora) ? Carbon::now() : $ahora->copy();

            if (!AsistenteCanalHelper::tiene_extension($dueno)) {

                return null;
            }

            if (is_null(WhatsappBotConfig::getForUser((int) $dueno->id))) {

                return null;
            }

            if (TopeDeTokensHelper::saldo_agotado($dueno)) {

                return null;
            }

            if (!RecordatoriosDelAsistenteHelper::admin_avisa((int) $dueno->id)) {

                return null;
            }

            // El horario del negocio (o el respaldo) y el momento en SU zona horaria.
            $lector = BusinessHoursReader::for_user_o_instancia((int) $dueno->id);
            $zona = $lector->hay_dato() ? $lector->timezone() : self::ZONA_DE_RESPALDO;
            $local = $ahora->copy()->setTimezone($zona);

            if (!self::en_horario($lector, $local)) {

                return null;
            }

            return DB::transaction(function () use ($dueno, $ahora, $local) {

                // Serializa dos corridas casi juntas del mismo dueño.
                User::whereKey($dueno->id)->lockForUpdate()->first();

                // Una corrida por hora: si ya hay fila con este uuid, no se repite.
                $uuid = $local->format('Y-m-d-H');

                $existe = AiAvisoDelAsistente::where('owner_id', (int) $dueno->id)
                    ->where('tipo', AiAvisoDelAsistente::TIPO_CHATS_SIN_ATENDER)
                    ->where('uuid', $uuid)
                    ->exists();

                if ($existe) {

                    return null;
                }

                // Chats elegibles: con seguimiento hace más de 2 horas y no avisados todavía hoy (en la zona del negocio).
                $espera_desde = $ahora->copy()->subHours(self::HORAS_SIN_ATENDER);
                $inicio_de_hoy = $local->copy()->startOfDay()->setTimezone(config('app.timezone'));

                $chats = WhatsappChat::where('user_id', (int) $dueno->id)
                    ->realContacts()
                    ->whereNotNull('follow_up')
                    ->whereNotNull('follow_up_at')
                    ->where('follow_up_at', '<=', $espera_desde)
                    ->where(function ($consulta) use ($inicio_de_hoy) {
                        $consulta->whereNull('follow_up_avisado_at')->orWhere('follow_up_avisado_at', '<', $inicio_de_hoy);
                    })
                    ->with('client')
                    ->orderBy('follow_up_at')
                    ->orderBy('id')
                    ->get();

                if ($chats->isEmpty()) {

                    return null;
                }

                $fila = AiAvisoDelAsistente::create([
                    'uuid'                    => $uuid,
                    'owner_id'                => (int) $dueno->id,
                    'tipo'                    => AiAvisoDelAsistente::TIPO_CHATS_SIN_ATENDER,
                    'texto'                   => self::texto($chats, $local),
                    'avisado_por_whatsapp_at' => null,
                ]);

                // Todos los elegibles quedan marcados (también los del «y N más»). Sin tocar `updated_at` del chat.
                WhatsappChat::whereIn('id', $chats->pluck('id')->all())
                    ->toBase()
                    ->update(['follow_up_avisado_at' => $ahora]);

                return $fila;
            });

        } catch (\Throwable $e) {

            Log::warning('AvisoDeChatsSinAtenderIaHelper: no se pudo registrar el aviso.', [
                'owner_id' => $dueno->id,
                'error'    => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Dice si el momento cae dentro del horario comercial.
     *
     * Con el horario del negocio cargado manda el dato: hoy cerrado = no; hoy abierto con rangos = sí si la hora cae en alguno
     * (desde inclusive, hasta exclusive). «Sin dato» NO es cerrado: cualquier otro caso (sin horario, día sin configurar, sin
     * rangos) usa el respaldo, de lunes a sábado entre HORA_DESDE y HORA_HASTA.
     *
     * @param  \App\Services\BusinessHoursReader  $lector  El horario del negocio.
     * @param  \Carbon\Carbon  $local  El momento, ya en la zona horaria del negocio.
     * @return bool
     */
    protected static function en_horario(BusinessHoursReader $lector, Carbon $local): bool
    {
        if ($lector->hay_dato()) {

            $dia = $lector->dia_de_fecha($local);

            if ($dia['abierto'] === false) {

                return false;
            }

            if ($dia['abierto'] === true && !empty($dia['rangos'])) {

                // Hora del momento como HH:MM, comparable con los rangos del horario.
                $hora = $local->format('H:i');

                foreach ($dia['rangos'] as $rango) {

                    if (isset($rango['desde'], $rango['hasta']) && (string) $rango['desde'] <= $hora && $hora < (string) $rango['hasta']) {

                        return true;
                    }
                }

                return false;
            }
        }

        // Respaldo: lunes a sábado (el domingo no) y entre HORA_DESDE y HORA_HASTA.
        if ((int) $local->dayOfWeek === 0) {

            return false;
        }

        return (int) $local->format('G') >= self::HORA_DESDE && (int) $local->format('G') < self::HORA_HASTA;
    }

    /**
     * El texto del aviso (queda congelado en la fila y es lo que se manda y se guarda en la conversación del dueño).
     *
     * @param  \Illuminate\Support\Collection  $chats  Los chats elegibles, del que espera hace más al que espera hace menos.
     * @param  \Carbon\Carbon  $local  El momento de la corrida en la zona del negocio.
     * @return string
     */
    protected static function texto($chats, Carbon $local): string
    {
        $cantidad = $chats->count();

        $encabezado = $cantidad === 1
            ? '⏰ Tenés 1 cliente esperando que alguien del negocio le conteste por WhatsApp:'
            : '⏰ Tenés ' . $cantidad . ' clientes esperando que alguien del negocio les conteste por WhatsApp:';

        $lineas = [$encabezado];

        foreach ($chats->take(self::CHATS_NOMBRADOS) as $chat) {

            $linea = '• ' . self::nombre_del_contacto($chat)
                . ' (' . ($chat->follow_up === 'pedido' ? 'pedido' : 'consulta') . ', desde ' . self::desde_cuando($chat, $local) . ')';

            $que_pidio = self::que_pidio($chat);

            $lineas[] = $que_pidio === '' ? $linea : $linea . ': ' . $que_pidio;
        }

        if ($cantidad > self::CHATS_NOMBRADOS) {

            $resto = $cantidad - self::CHATS_NOMBRADOS;

            $lineas[] = '• … y ' . $resto . ($resto === 1 ? ' cliente más' : ' clientes más');
        }

        $lineas[] = 'Contestales desde WhatsApp en el sistema, o tocá «Ya lo atendí» si ya lo resolviste por otro lado.';

        return implode("\n", $lineas);
    }

    /**
     * Quién es: el nombre del cliente vinculado, si no el nombre del contacto, si no «el contacto que termina en NNNN»
     * (los últimos 4 dígitos; nunca el teléfono entero).
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return string
     */
    protected static function nombre_del_contacto(WhatsappChat $chat): string
    {
        if (!is_null($chat->client) && trim((string) $chat->client->name) !== '') {

            return self::en_una_linea((string) $chat->client->name);
        }

        if (trim((string) $chat->display_name) !== '') {

            return self::en_una_linea((string) $chat->display_name);
        }

        return 'el contacto que termina en ' . substr(preg_replace('/\D/', '', (string) $chat->phone), -4);
    }

    /**
     * Desde cuándo espera: «hoy HH:MM» si es de hoy, si no «el <día> DD/MM HH:MM», en la zona del negocio.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @param  \Carbon\Carbon  $local  Ahora, en la zona del negocio.
     * @return string
     */
    protected static function desde_cuando(WhatsappChat $chat, Carbon $local): string
    {
        // Momento de la marca, en la zona del negocio.
        $desde = Carbon::parse($chat->follow_up_at)->setTimezone($local->getTimezone());

        if ($desde->isSameDay($local)) {

            return 'hoy ' . $desde->format('H:i');
        }

        return 'el ' . self::DIAS[(int) $desde->dayOfWeek] . ' ' . $desde->format('d/m H:i');
    }

    /**
     * Qué pidió: la nota del agente (recortada), o el último mensaje entrante del cliente; vacío si no hay ninguno.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return string
     */
    protected static function que_pidio(WhatsappChat $chat): string
    {
        $nota = self::en_una_linea((string) $chat->follow_up_note);

        if ($nota === '') {

            $ultimo = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
                ->where('direction', 'in')
                ->whereNotNull('body')
                ->orderBy('id', 'DESC')
                ->first();

            $nota = is_null($ultimo) ? '' : self::en_una_linea((string) $ultimo->body);
        }

        if (mb_strlen($nota) > self::LARGO_DE_LO_QUE_PIDIO) {

            $nota = rtrim(mb_substr($nota, 0, self::LARGO_DE_LO_QUE_PIDIO - 1)) . '…';
        }

        return $nota;
    }

    /**
     * Junta los espacios, saltos de línea y tabs en uno solo.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function en_una_linea(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $texto));
    }

    /**
     * El detalle de una sola línea (la variable de la plantilla del admin), armado desde el texto congelado de la fila.
     *
     * @param  string  $texto  El `texto` de la fila.
     * @return string  «Tenés N clientes esperando respuesta en WhatsApp: A, B y 1 más» (hasta 3 nombres, ≤ 200 caracteres).
     */
    protected static function detalle_de_texto(string $texto): string
    {
        // Nombres de las líneas «• Nombre (consulta|pedido, desde …)» y cuántos hay en total (con el «y N más»).
        preg_match_all('/^• (.+?) \((?:consulta|pedido), desde /mu', $texto, $coincidencias);
        $nombres = $coincidencias[1];
        $total = count($nombres);

        if (preg_match('/^• … y (\d+) clientes? más$/mu', $texto, $resto)) {

            $total += (int) $resto[1];
        }

        $nombrados = array_slice($nombres, 0, self::NOMBRES_EN_EL_DETALLE);
        $faltan = $total - count($nombrados);

        if ($faltan > 0) {

            $lista = implode(', ', $nombrados) . ' y ' . $faltan . ' más';
        } elseif (count($nombrados) > 1) {

            $ultimo = array_pop($nombrados);
            $lista = implode(', ', $nombrados) . ' y ' . $ultimo;
        } else {

            $lista = implode('', $nombrados);
        }

        $detalle = 'Tenés ' . $total . ($total === 1 ? ' cliente esperando respuesta' : ' clientes esperando respuesta') . ' en WhatsApp: ' . $lista;

        if (mb_strlen($detalle) > self::LARGO_DEL_DETALLE) {

            $detalle = rtrim(mb_substr($detalle, 0, self::LARGO_DEL_DETALLE - 1)) . '…';
        }

        return $detalle;
    }

    /**
     * Los ítems a ofrecer al admin: las filas sin sellar dentro de la hora de gracia, sólo si el saldo de IA no se agotó.
     * Nunca lanza.
     *
     * @param  \App\Models\User  $dueno
     * @return array<int, array{momento: \Carbon\Carbon, item: array}>
     */
    public static function pendientes(User $dueno): array
    {
        try {

            $filas = AiAvisoDelAsistente::where('owner_id', (int) $dueno->id)
                ->where('tipo', AiAvisoDelAsistente::TIPO_CHATS_SIN_ATENDER)
                ->whereNull('avisado_por_whatsapp_at')
                ->where('created_at', '>=', Carbon::now()->subHours(self::HORAS_DE_GRACIA))
                ->orderBy('id')
                ->get();

            if ($filas->isEmpty()) {

                return [];
            }

            // Con el saldo agotado el agente ya no atiende y el aviso no se manda.
            if (TopeDeTokensHelper::saldo_agotado($dueno)) {

                return [];
            }

            $conversacion = AsistenteCanalHelper::conversacion_vigente($dueno);

            $items = [];

            foreach ($filas as $fila) {

                $momento = Carbon::parse($fila->created_at);

                $items[] = [
                    'momento' => $momento,
                    'item'    => [
                        'id'                 => self::PREFIJO_ID . $fila->uuid,
                        'tarea_id'           => null,
                        'fecha'              => $momento->format('Y-m-d'),
                        'hora'               => $momento->format('H:i'),
                        'detalle'            => self::detalle_de_texto((string) $fila->texto),
                        'texto'              => (string) $fila->texto,
                        'ai_conversation_id' => is_null($conversacion) ? null : (int) $conversacion->id,
                        'ruta'               => self::RUTA,
                    ],
                ];
            }

            return $items;

        } catch (\Throwable $e) {

            Log::warning('AvisoDeChatsSinAtenderIaHelper: no se pudo armar el aviso pendiente.', [
                'owner_id' => $dueno->id,
                'error'    => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Dice si el id es de este canal.
     *
     * @param  mixed  $id
     * @return bool
     */
    public static function es_id_propio($id): bool
    {
        return strpos((string) $id, self::PREFIJO_ID) === 0;
    }

    /**
     * Sella el aviso como mandado y deja el texto en la conversación de WhatsApp del dueño, una sola vez.
     *
     * @param  \App\Models\User  $dueno
     * @param  mixed  $id  El id del contrato (`recordatorio:chats_sin_atender:YYYY-MM-DD-HH`).
     * @param  mixed  $whatsapp_message_id  El wamid que salió, o null.
     * @return bool  false (el 404 del contrato) si el id está mal formado o esa corrida no tiene fila.
     */
    public static function marcar(User $dueno, $id, $whatsapp_message_id = null): bool
    {
        if (!self::es_id_propio($id)) {

            return false;
        }

        $uuid = substr((string) $id, strlen(self::PREFIJO_ID));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}-\d{2}$/', $uuid)) {

            return false;
        }

        return DB::transaction(function () use ($dueno, $uuid, $whatsapp_message_id) {

            // El dueño bloqueado serializa dos sellos casi juntos (un reintento del admin).
            User::whereKey($dueno->id)->lockForUpdate()->first();

            $fila = AiAvisoDelAsistente::where('owner_id', (int) $dueno->id)
                ->where('tipo', AiAvisoDelAsistente::TIPO_CHATS_SIN_ATENDER)
                ->where('uuid', $uuid)
                ->first();

            if (is_null($fila)) {

                return false;
            }

            // Ya sellado: idempotente.
            if (!is_null($fila->avisado_por_whatsapp_at)) {

                return true;
            }

            $conversacion = AsistenteCanalHelper::conversacion_vigente($dueno, true);

            if (is_null($conversacion)) {

                $conversacion = AiConversation::create([
                    'user_id'      => $dueno->id,
                    'auth_user_id' => $dueno->id,
                    'origen'       => AiConversation::ORIGEN_WHATSAPP,
                    'titulo'       => 'Clientes esperando respuesta',
                ]);
            }

            $wamid = trim((string) $whatsapp_message_id);
            $wamid = $wamid === '' ? null : mb_substr($wamid, 0, 128);
            $ahora = Carbon::now();

            $fila->avisado_por_whatsapp_at = $ahora;
            $fila->whatsapp_message_id = $wamid;
            $fila->ai_conversation_id = (int) $conversacion->id;
            $fila->save();

            AiMessage::create([
                'ai_conversation_id'  => $conversacion->id,
                'rol'                 => 'assistant',
                'contenido'           => (string) $fila->texto,
                'estado'              => 'listo',
                'canal'               => AiMessage::CANAL_WHATSAPP,
                'whatsapp_message_id' => $wamid,
            ]);

            $conversacion->last_message_at = $ahora;
            $conversacion->save();

            return true;
        });
    }
}
