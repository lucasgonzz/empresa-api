<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Events\SupportMessageReceived;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\SupportSyncHelper;
use App\Http\Controllers\Helpers\SupportTicketHelper;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\SupportMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Herramienta pedir_ayuda_a_soporte del agente personal (misión agente-mejoras-uso-real, 29/10/2026,
 * §4 E3.3 del plan): el agente le deja el pedido al equipo de ComercioCity en el chat de soporte que ya
 * existe (el de Ayuda del sistema: SupportTicket / SupportMessage, sincronizado al admin).
 *
 * EL CASO REAL (CONV 24 de Ferre Total, 29/10/2026): después de diez vueltas con la promo, el dueño
 * escribió *"Le pedis a lucas que vea este tema"* y el agente contestó *"No puedo escribirle a Lucas:
 * solo puedo mandar mensajes a clientes del negocio"* y le ofreció una tarea en la agenda. El canal para
 * eso existía: el chat de soporte del propio negocio con ComercioCity.
 *
 * CÓMO QUEDA EL PEDIDO. Un SupportMessage del usuario (sender_type 'user', la PERSONA que habla con el
 * agente, igual que cuando escribe a mano en el chat de soporte) en su ticket abierto
 * (SupportTicketHelper::get_or_create_open_ticket), con el cuerpo:
 *
 *     [Pedido desde el agente personal por WhatsApp] <el detalle que redactó el modelo>
 *
 *     Últimas vueltas de la conversación con el agente:
 *     - Pablo (18:12): Si lo tiene ya lo cargue en el sistema
 *     - Agente (18:12): Puede que esté cargado, pero...
 *
 * y se sincroniza al admin con SupportSyncHelper::sync_message_to_admin(). Si la sincronización falla,
 * el mensaje queda guardado con `remote_delivery_status = not_received` (lo mismo que hace el chat de
 * soporte) y el comando `support:retry-pending-syncs` lo reintenta cada 5 minutos: el pedido no se pierde.
 *
 * 🔴 LAS GUARDAS:
 *   - SIN TARJETA, pero solo cuando la persona lo pide o acepta (lo dice la descripción de la herramienta):
 *     es un mensaje a ComercioCity en nombre de la persona, no a un tercero.
 *   - TOPE_POR_DIA pedidos por persona y por día (se cuentan los mensajes del agente en su ticket): un
 *     modelo que se trabe en un loop no le llena el chat de soporte a nadie.
 *   - EXCLUIDA DEL MCP (McpHerramientasHelper::EXCLUIDAS): un agente externo no le escribe a soporte en
 *     nombre del dueño.
 *   - Sin las tablas de soporte (un cliente que todavía no las tiene) contesta el motivo exacto.
 *
 * PHP 7.4: sin match, sin nullsafe, sin argumentos nombrados.
 */
class PedidoDeAyudaASoporteIaHelper
{
    /** Cuántos pedidos al día puede dejar el agente por persona. */
    const TOPE_POR_DIA = 3;

    /** Cuántas vueltas de la conversación (mensaje de la persona + respuesta) viajan con el pedido. */
    const VUELTAS_DE_CONTEXTO = 6;

    /** Largo máximo del detalle que redacta el modelo. */
    const MAX_DETALLE = 2000;

    /** Largo máximo de cada mensaje citado en el contexto. */
    const MAX_POR_MENSAJE = 600;

    /** Cómo empieza el cuerpo de todo pedido del agente: con esto se cuentan para el tope. */
    const PREFIJO = '[Pedido desde el agente personal';

    /** La línea que le dice a soporte que la persona espera un aviso cuando esté resuelto (U5, G7). */
    const LINEA_DE_AVISO = 'La persona pide que le avisen cuando esté resuelto.';

    /*
     * 🔴 P10 DE LA MISIÓN asistente-mejoras-4-dias (16/11/2026, decisión de Lucas): UN PEDIDO POR LA FALLA TÉCNICA
     * DE UNA ACCIÓN DEL ASISTENTE NO CUENTA PARA EL TOPE. Truvari, 13/11: la facturación de las ventas 3102-3104
     * falló («No se pudo registrar») y, con los 3 pedidos del día usados, el asistente mandó al dueño a escribir
     * él mismo la falla. El tope no sube; lo que cambia es que, si en esta conversación hay una tarjeta cuya
     * ejecución falló hace menos de HORAS_DE_LA_FALLA y que todavía no se reportó, el pedido sale marcado con
     * MARCA_DE_FALLA y la tarjeta, y no se cuenta. Una tarjeta, un pedido exento: un modelo trabado no llena el
     * chat de soporte, porque cada exento necesita una falla real distinta.
     */

    /** Lo que marca en el cuerpo un pedido por la falla de una acción (seguido del id de la tarjeta). */
    const MARCA_DE_FALLA = '(falla técnica de la acción #';

    /** Qué tan reciente tiene que ser la falla para que el pedido sea por ella. */
    const HORAS_DE_LA_FALLA = 2;

    /** Cuántos pedidos exentos por fallas puede dejar el agente por persona y por día (un tope aparte). */
    const TOPE_DE_EXENTOS_POR_DIA = 3;

    /** En cuántas de las últimas respuestas del asistente tiene que estar la tarjeta que falló. */
    const MENSAJES_DE_LA_FALLA = 2;

    /** Códigos de los motivos. */
    const CODIGO_SIN_DETALLE = 'sin_detalle';

    const CODIGO_TOPE = 'tope_diario';

    const CODIGO_SIN_SOPORTE = 'soporte_no_disponible';

    /**
     * Crea el pedido en el chat de soporte de la persona y lo manda al admin.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage|null  $assistant_message  El mensaje del agente en curso (para el canal y el contexto).
     * @param  array  $input  detalle, y avisar_cuando_este_resuelto si la persona pide que le avisen cuando esté resuelto.
     * @return array  {ok, ticket, llego_a_soporte, nota} o la respuesta negativa con `codigo`.
     */
    public static function pedir(ContextoDeCargaIa $contexto, $assistant_message, array $input): array
    {
        if (!self::hay_tablas()) {

            return RespuestaDeCargaIa::error_con_codigo(
                self::CODIGO_SIN_SOPORTE,
                'Este sistema todavía no tiene el chat de soporte (falta actualizarlo), así que no puedo dejarle el pedido a ComercioCity desde acá. '
                . 'Decile a la persona que lo pida por el WhatsApp de soporte de ComercioCity.'
            );
        }

        $detalle = trim(preg_replace('/[ \t]+/u', ' ', EntradaDeCargaIa::texto($input, 'detalle')));

        if ($detalle === '') {

            return RespuestaDeCargaIa::error_con_codigo(
                self::CODIGO_SIN_DETALLE,
                'Falta el detalle. Escribilo VOS, en una o dos oraciones, con lo que la persona necesita que vea soporte y lo que ya probaste '
                . '(no se lo pidas a ella), y volvé a llamar.'
            );
        }

        $detalle = mb_substr($detalle, 0, self::MAX_DETALLE);

        // La PERSONA que habla con el agente: el ticket es suyo (como cuando escribe a mano en soporte).
        $persona_id = is_null($contexto->persona) ? (int) $contexto->owner_id : (int) $contexto->persona->id;

        $de_hoy = self::pedidos_de_hoy($persona_id);

        // P10: la falla de una acción del asistente, sin reportar todavía, no cuenta para el tope.
        $falla = self::falla_sin_reportar($contexto, $persona_id, $assistant_message);

        if ($de_hoy >= self::TOPE_POR_DIA && is_null($falla)) {

            /*
             * 🔴 A7 de la misión asistente-truvari-pedidos-fallidos (13/11/2026): este texto decía «Decile a la
             * persona que ya está pedido» y el modelo lo repitió sobre un pedido NUEVO que no salió (Truvari,
             * 12/11 21:52: «Listo el pedido a soporte…» con el tope usado desde las 20:55). Ahora dice la verdad.
             */
            return RespuestaDeCargaIa::error_con_codigo(
                self::CODIGO_TOPE,
                'Hoy ya le dejaste ' . $de_hoy . ' pedidos a soporte desde el agente, que es el máximo por día. NO se mandó este pedido: '
                . 'no digas que quedó pedido ni que lo sumaste a otro. Decile a la persona que hoy desde acá ya no se pueden dejar más pedidos y que, '
                . 'si lo necesita, lo escriba ella en el chat de Ayuda del sistema.'
            );
        }

        // El ticket abierto de la persona, o uno nuevo: el mismo hilo que ve en el chat de soporte.
        $ticket = SupportTicketHelper::get_or_create_open_ticket($persona_id);

        // Misión asistente-diario-20261206 (U5, G7): la persona pidió «avisame cuando esté arreglado»; soporte lo tiene que ver.
        $avisar = isset($input['avisar_cuando_este_resuelto']) && filter_var($input['avisar_cuando_este_resuelto'], FILTER_VALIDATE_BOOLEAN);

        $cuerpo = self::cuerpo($contexto, $assistant_message, $detalle, $falla, $avisar);

        $mensaje = SupportMessage::create([
            'support_ticket_id' => $ticket->id,
            'sender_type'       => 'user',
            'sender_user_id'    => $persona_id,
            'kind'              => 'text',
            'body'              => $cuerpo,
            'delivered_at'      => Carbon::now(),
        ]);

        // U6 de asistente-diario-20261215 (R8): la imagen de la charla que la persona mandó, adjunta al pedido (antes de sincronizar: viaja con él).
        $adjunto = self::adjuntar_la_imagen($contexto, $ticket, $mensaje, $input);

        /*
         * Al admin, como el chat de soporte (SupportMessageController::store). Si no llegó, queda marcado y el
         * comando support:retry-pending-syncs lo reintenta: el pedido quedó guardado igual.
         */
        $llego = SupportSyncHelper::sync_message_to_admin($mensaje);

        // Misión asistente-diario-20261219 (Z1): por qué no llegó. Sin configuración nunca va a salir: no se promete el reenvío.
        $sin_configuracion = !$llego && !SupportSyncHelper::configuracion_completa();

        if (!$llego) {

            $mensaje->remote_delivery_status = 'not_received';
            $mensaje->save();
        }

        if ($sin_configuracion) {

            SupportSyncHelper::registrar_configuracion_faltante($mensaje, 'asistente');
        }

        // El chat de soporte del sistema lo muestra en vivo (Pusher). Un broadcast caído no voltea el pedido.
        try {
            event(new SupportMessageReceived((int) $mensaje->id, $persona_id));
        } catch (\Throwable $e) {
            Log::warning('PedidoDeAyudaASoporteIaHelper: no se pudo avisar el mensaje nuevo por broadcast.', [
                'support_message_id' => (int) $mensaje->id,
                'error'              => $e->getMessage(),
            ]);
        }

        // Lo que se le dice al modelo sobre la imagen (misma frase en todos los casos).
        $nota_de_la_imagen = ($adjunto === 'adjuntada' ? ' Va la imagen que mandó la persona adjunta al pedido.' : '')
            . ($adjunto === 'fallida' ? ' No pude adjuntar la imagen (no es de esta charla o no se pudo leer): el pedido salió sin imagen. Decíselo a la persona y, si hace falta, que la mande ella en el chat de Ayuda del sistema.' : '');

        $respuesta = [
            'ok'              => true,
            'ticket'          => [
                'id'     => (int) $ticket->id,
                'estado' => (string) $ticket->status,
            ],
            'llego_a_soporte' => (bool) $llego,
            'pedidos_de_hoy'  => is_null($falla) ? $de_hoy + 1 : $de_hoy,
        ];

        if ($sin_configuracion) {

            // Falta la conexión con soporte: el pedido quedó guardado, pero nadie de ComercioCity lo va a ver ni se reenvía solo.
            $respuesta['motivo_no_llego'] = 'configuracion_faltante';
            $respuesta['nota'] = 'El pedido quedó guardado en el sistema, pero NO le llegó a ComercioCity: a este sistema le falta la conexión con soporte y no se va a reenviar solo. '
                . 'Decíselo así a la persona, sin decirle que alguien de soporte lo va a mirar ni prometer tiempos, y pedile que lo avise por el WhatsApp de soporte de ComercioCity'
                . self::numero_de_soporte($contexto->owner_id) . '.'
                . $nota_de_la_imagen;

            return $respuesta;
        }

        if (!$llego) {

            $respuesta['motivo_no_llego'] = 'falla_de_conexion';
        }

        $respuesta['nota'] = 'Listo: el pedido quedó en el chat de soporte de la persona con ComercioCity (el mismo de Ayuda del sistema), con lo que '
            . 'charlaron. Decile eso en una oración: que soporte lo va a ver y le contesta por ese chat. No prometas tiempos ni digas que ya está resuelto.'
            . ($llego ? '' : ' Todavía no llegó a ComercioCity por una falla de conexión: queda guardado y se reenvía solo en unos minutos; decíselo así.')
            . $nota_de_la_imagen;

        return $respuesta;
    }

    /**
     * « al <número>» del WhatsApp de soporte de ComercioCity si el sistema lo conoce (el de la prueba gratuita), o '' si no.
     * Nunca lanza: si no se puede leer, no se inventa nada.
     *
     * @param  int|string  $owner_id  Dueño del negocio.
     * @return string  Con espacio adelante (« al 54911…») o vacío.
     */
    protected static function numero_de_soporte($owner_id): string
    {
        try {
            $numero = trim((string) PruebaHelper::whatsapp_soporte($owner_id));
        } catch (\Throwable $e) {
            $numero = '';
        }

        return $numero === '' ? '' : ' al ' . $numero;
    }

    /** Tope de la imagen que se adjunta a un pedido a soporte, en bytes (5 MB). */
    const MAX_BYTES_DE_LA_IMAGEN = 5242880;

    /**
     * Adjunta al pedido la imagen de esta MISMA conversación que indica `imagen_id` (misión asistente-diario-20261215, U6, R8). La copia al disco público,
     * en `support_messages/<ticket>/`, como un `SupportMessageAttachment` (lo mismo que hace el chat de soporte con una imagen subida), así viaja al admin
     * con `SupportSyncHelper`. Una imagen de otra conversación, de otro dueño o ilegible no se adjunta: el pedido sale igual y la nota lo dice.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\SupportTicket  $ticket
     * @param  \App\Models\SupportMessage  $mensaje
     * @param  array  $input
     * @return string  'sin_imagen' (no se pidió ninguna), 'adjuntada' o 'fallida'.
     */
    protected static function adjuntar_la_imagen(ContextoDeCargaIa $contexto, $ticket, $mensaje, array $input): string
    {
        $imagen_id = filter_var(isset($input['imagen_id']) ? $input['imagen_id'] : null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (!isset($input['imagen_id']) || EntradaDeCargaIa::vacio($input['imagen_id'])) {

            return 'sin_imagen';
        }

        if ($imagen_id === false) {

            return 'fallida';
        }

        try {

            $imagen = \App\Models\AiMessageImagen::whereKey($imagen_id)
                ->where('user_id', (int) $contexto->owner_id)
                ->whereHas('message', function ($query) use ($contexto) {
                    $query->where('ai_conversation_id', (int) $contexto->conversation->id)->where('rol', 'user');
                })
                ->first();

            if (is_null($imagen) || (int) $imagen->bytes > self::MAX_BYTES_DE_LA_IMAGEN) {

                return 'fallida';
            }

            $binario = AsistenteImagenHelper::binario($imagen);
            $mime = is_string($binario) ? AsistenteImagenHelper::media_type($binario) : null;

            $extensiones = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];

            if (is_null($mime) || !isset($extensiones[$mime])) {

                return 'fallida';
            }

            $ruta = 'support_messages/' . (int) $ticket->id . '/' . \Illuminate\Support\Str::random(40) . '.' . $extensiones[$mime];

            if (\Illuminate\Support\Facades\Storage::disk('public')->put($ruta, $binario) === false) {

                return 'fallida';
            }

            \App\Models\SupportMessageAttachment::create(\App\Models\SupportMessageAttachment::con_nombre_original([
                'support_message_id' => (int) $mensaje->id,
                'disk'               => 'public',
                'path'               => $ruta,
                'mime'               => $mime,
                'size'               => strlen($binario),
            ], 'imagen-de-la-charla.' . $extensiones[$mime]));

            return 'adjuntada';

        } catch (\Throwable $e) {

            Log::warning('PedidoDeAyudaASoporteIaHelper: no se pudo adjuntar la imagen del pedido.', ['error' => $e->getMessage()]);

            return 'fallida';
        }
    }

    /**
     * Cuántos pedidos dejó hoy el agente en nombre de esta persona.
     *
     * @param  int  $persona_id
     * @return int
     */
    public static function pedidos_de_hoy($persona_id): int
    {
        return (int) SupportMessage::where('sender_type', 'user')
            ->where('sender_user_id', (int) $persona_id)
            ->where('body', 'like', self::PREFIJO . '%')
            ->where('body', 'not like', '%' . self::MARCA_DE_FALLA . '%')
            ->where('created_at', '>=', Carbon::today())
            ->count();
    }

    /**
     * La tarjeta de esta conversación cuya ejecución falló hace poco y que todavía no tiene su pedido a soporte,
     * o null (P10). Falló = sigue `propuesta` con su `error_mensaje` (EjecutorAccionesIaHelper::guardar_error()).
     * Protegido: si la consulta falla, null (el tope de siempre).
     *
     * @param  ContextoDeCargaIa  $contexto
     * Revisión independiente de la rama B (16/11/2026): además, tope propio de TOPE_DE_EXENTOS_POR_DIA, un exento por
     * cada error distinto, y la tarjeta tiene que ser de las últimas MENSAJES_DE_LA_FALLA respuestas del asistente.
     *
     * @param  int  $persona_id
     * @param  \App\Models\AiMessage|null  $assistant_message  El turno que pide: ata la falla a lo reciente.
     * @return \App\Models\AiMessageAction|null
     */
    public static function falla_sin_reportar(ContextoDeCargaIa $contexto, $persona_id, $assistant_message = null)
    {
        try {
            /* Las marcas de los exentos de hoy: el tope propio y lo que ya se reportó. */
            $exentos = SupportMessage::where('sender_type', 'user')
                ->where('sender_user_id', (int) $persona_id)
                ->where('body', 'like', self::PREFIJO . '%')
                ->where('body', 'like', '%' . self::MARCA_DE_FALLA . '%')
                ->where('created_at', '>=', Carbon::today())
                ->pluck('body')
                ->all();

            if (count($exentos) >= self::TOPE_DE_EXENTOS_POR_DIA) {
                return null;
            }

            $query = AiMessageAction::where('ai_conversation_id', (int) $contexto->conversation->id)
                ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
                ->whereNotNull('error_mensaje')
                ->where('error_mensaje', '!=', '')
                ->where('updated_at', '>=', Carbon::now()->subHours(self::HORAS_DE_LA_FALLA));

            /*
             * Atado a la falla: la tarjeta tiene que ser de las últimas respuestas del asistente antes de este pedido
             * (MENSAJES_DE_LA_FALLA), no de una charla de hace una hora sobre otra cosa.
             */
            if ($assistant_message instanceof AiMessage) {
                $recientes = AiMessage::where('ai_conversation_id', (int) $contexto->conversation->id)
                    ->where('rol', 'assistant')
                    ->where('id', '<', (int) $assistant_message->id)
                    ->orderBy('id', 'DESC')
                    ->limit(self::MENSAJES_DE_LA_FALLA)
                    ->pluck('id')
                    ->all();

                $query->whereIn('ai_message_id', array_merge($recientes, [(int) $assistant_message->id]));
            }

            foreach ($query->orderBy('updated_at', 'DESC')->get() as $falla) {

                $marca = self::MARCA_DE_FALLA . (int) $falla->id . ',';
                $error = '): ' . self::error_de_la_falla($falla);
                $reportada = false;

                foreach ($exentos as $cuerpo) {
                    /* Un exento por tarjeta y uno por cada error distinto (la misma falla repetida en otra tarjeta, no). */
                    if (mb_strpos((string) $cuerpo, $marca) !== false || mb_strpos((string) $cuerpo, $error) !== false) {
                        $reportada = true;
                        break;
                    }
                }

                if (! $reportada) {
                    return $falla;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('PedidoDeAyudaASoporteIaHelper: no se pudo buscar la falla de una acción; va el tope de siempre.', [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * El error de la tarjeta tal como va en el cuerpo del pedido.
     *
     * @param  AiMessageAction  $falla
     * @return string
     */
    protected static function error_de_la_falla(AiMessageAction $falla): string
    {
        return mb_substr(trim((string) $falla->error_mensaje), 0, self::MAX_POR_MENSAJE);
    }

    /**
     * El cuerpo del mensaje: el encabezado con el canal, el detalle y las últimas vueltas de la
     * conversación (para que soporte no tenga que preguntar de qué se trata).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @param  string  $detalle
     * @param  AiMessageAction|null  $falla  La falla de una acción que se reporta (P10).
     * @param  bool  $avisar  true si la persona pidió que le avisen cuando esté resuelto (agrega una línea antes de las vueltas).
     * @return string
     */
    protected static function cuerpo(ContextoDeCargaIa $contexto, $assistant_message, $detalle, $falla = null, $avisar = false): string
    {
        $cuerpo = self::PREFIJO . ' por ' . self::nombre_del_canal($assistant_message) . '] ' . $detalle;

        // P10: el pedido por la falla de una acción lleva la tarjeta y el error que dio, y no cuenta para el tope.
        if ($falla instanceof AiMessageAction) {
            $cuerpo .= "

" . self::MARCA_DE_FALLA . (int) $falla->id . ', ' . (string) $falla->tipo . '): '
                . self::error_de_la_falla($falla);
        }

        if ($avisar) {
            $cuerpo .= "\n\n" . self::LINEA_DE_AVISO;
        }

        $vueltas = self::ultimas_vueltas($contexto, $assistant_message);

        if (count($vueltas)) {
            $cuerpo .= "\n\nÚltimas vueltas de la conversación con el agente:\n" . implode("\n", $vueltas);
        }

        return $cuerpo;
    }

    /**
     * El canal del mensaje en criollo.
     *
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @return string
     */
    protected static function nombre_del_canal($assistant_message): string
    {
        $canal = ($assistant_message instanceof AiMessage) ? (string) $assistant_message->canal : '';

        if ($canal === AiMessage::CANAL_WHATSAPP) {
            return 'WhatsApp';
        }

        if ($canal === AiMessage::CANAL_APP) {
            return 'la app ComercioCity IA';
        }

        if ($canal === AiMessage::CANAL_MCP) {
            return 'MCP';
        }

        return 'el chat del sistema';
    }

    /**
     * El pedido de la persona (su último mensaje) y las VUELTAS_DE_CONTEXTO vueltas anteriores (mensaje
     * suyo + respuesta del agente), de la más vieja a la más nueva, sin el mensaje que se está generando.
     * Cada mensaje en un renglón y recortado.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @return array<int, string>
     */
    protected static function ultimas_vueltas(ContextoDeCargaIa $contexto, $assistant_message): array
    {
        $query = AiMessage::where('ai_conversation_id', (int) $contexto->conversation->id)
            ->whereIn('rol', ['user', 'assistant'])
            ->where('estado', 'listo');

        if ($assistant_message instanceof AiMessage) {
            $query->where('id', '<', (int) $assistant_message->id);
        }

        // Dos mensajes por vuelta, más el pedido de la persona que todavía no tiene respuesta.
        $mensajes = $query->orderBy('id', 'DESC')
            ->limit(self::VUELTAS_DE_CONTEXTO * 2 + 1)
            ->get(['id', 'rol', 'contenido', 'created_at'])
            ->reverse();

        $nombre_de_la_persona = is_null($contexto->persona) ? 'Dueño' : trim((string) $contexto->persona->name);

        if ($nombre_de_la_persona === '') {
            $nombre_de_la_persona = 'Dueño';
        }

        $renglones = [];

        foreach ($mensajes as $mensaje) {

            $texto = trim(preg_replace('/\s+/u', ' ', (string) $mensaje->contenido));

            if ($texto === '') {
                continue;
            }

            if (mb_strlen($texto) > self::MAX_POR_MENSAJE) {
                $texto = mb_substr($texto, 0, self::MAX_POR_MENSAJE) . '…';
            }

            $quien = (string) $mensaje->rol === 'user' ? $nombre_de_la_persona : 'Agente';

            $hora = is_null($mensaje->created_at) ? '' : ' (' . $mensaje->created_at->format('d/m H:i') . ')';

            $renglones[] = '- ' . $quien . $hora . ': ' . $texto;
        }

        return $renglones;
    }

    /**
     * true si existen las dos tablas del chat de soporte. Protegido: si la base no contesta, false.
     *
     * @return bool
     */
    protected static function hay_tablas(): bool
    {
        try {
            return Schema::hasTable('support_tickets') && Schema::hasTable('support_messages');
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ------------------------------------------------------------------------------------------
    // La guarda del pedido dado por hecho (A7 de la misión asistente-truvari-pedidos-fallidos)
    // ------------------------------------------------------------------------------------------

    /** El nombre de la herramienta, para el rastro del turno. */
    const HERRAMIENTA = 'pedir_ayuda_a_soporte';

    /** El aviso que reemplaza lo que el texto afirmaba (sin un motivo de la herramienta). */
    const AVISO_SIN_PEDIDO = 'Ojo: el pedido a soporte no quedó hecho desde acá. Si lo necesitás, escribilo en el chat de Ayuda del sistema y lo ven ahí.';

    /** El aviso cuando la herramienta contestó que se llegó al tope del día. */
    const AVISO_TOPE = 'Ojo: hoy ya se usó el máximo de pedidos a soporte desde acá, así que este no se mandó. Si lo necesitás, escribilo en el chat de Ayuda del sistema.';

    /*
     * Lo que afirma un pedido a soporte hecho, normalizado.
     *
     * 🔴 D3 de la revisión independiente (13/11/2026): normalizar() saca las tildes, así que «pedí» y
     * «escribí» (primera persona) se leen igual que el imperativo del voseo («Pedí a soporte que te lo
     * habiliten», «Escribí a soporte por el chat de Ayuda»). Esos dos verbos cuentan solo con «le»/«les»
     * delante («Le pedí a soporte»), que el imperativo no lleva. Y un pedido con día, fecha, «ayer» o
     * «todavía» es un repaso (REPASO_DEL_PEDIDO): «Le pedí a soporte el martes y todavía no contestaron».
     */
    const AFIRMA_UN_PEDIDO = '/\b(?:(?:listo|hecho|ya esta|ya quedo|quedo|queda)\b(?:\s+\S+){0,4}?\s+(?:el\s+)?pedid[oa]s?\b(?:\s+\S+){0,3}?\s+soporte|(?:le|les)\s+(?:pedi|escribi|mande|deje|pase|avise|consulte|hice el pedido)\s+(?:a\s+)?soporte|(?:deje pedid[oa]|deje el pedido|mande el pedido|hice el pedido|pase el pedido)\s+a\s+soporte|deje pedid[oa]\b(?:\s+\S+){0,6}?\s+soporte|dejo pedid[oa]\b(?:\s+\S+){0,6}?\s+soporte|(?:ya\s+)?(?:lo|la|los|las)\s+(?:sume|sumo|agregue|agrego|incluyo|inclui)\s+(?:al|en el|a el)\s+pedido|soporte\s+ya\s+(?:lo|la)\s+(?:tiene|recibio))\b/';

    /** Lo que desarma la afirmación si va antes: un condicional, una oferta, una negación, un repaso. */
    const DESARMA_EL_PEDIDO = '/(?:^|\s)(?:si|cuando|queres que|puedo|podria|podes|te ofrezco|preferis|no|nunca|ni)\s/';

    /** Un pedido de ANTES de este turno contado como tal. */
    const REPASO_DEL_PEDIDO = '/\b(?:antes|hace un rato|hace un momento|ayer|anteayer|mas temprano|esta manana|esta tarde|a las \d|el de las|el anterior|el primero|ya estaba|todavia|aun no|lunes|martes|miercoles|jueves|viernes|sabado|domingo|la semana pasada|el otro dia|\d{1,2} \d{1,2})\b/';

    /**
     * true si el texto da por hecho un pedido a soporte.
     *
     * @param  string  $texto
     * @return bool
     */
    public static function afirma_un_pedido($texto)
    {
        return VeracidadDelTurnoIaHelper::alguna_oracion($texto, function ($oracion) {
            return self::oracion_afirma_un_pedido($oracion);
        });
    }

    /**
     * La nota del reintento.
     *
     * @param  string|null  $codigo  El código del error con el que contestó la herramienta en este turno, si la llamó.
     * @return string
     */
    public static function nota_para_reintentar($codigo = null)
    {
        $motivo = ((string) $codigo === self::CODIGO_TOPE)
            ? 'pedir_ayuda_a_soporte te contestó que hoy ya se usó el máximo de pedidos: NO se mandó. '
            : (is_null($codigo) ? 'No llamaste a pedir_ayuda_a_soporte. ' : 'pedir_ayuda_a_soporte te contestó un error: NO se mandó. ');

        return '[El sistema revisó tu respuesta: decís que el pedido a soporte quedó hecho (o que lo sumaste a uno), pero en este turno NO se creó ningún pedido. '
            . $motivo
            . 'Si la persona pidió o aceptó que le pidas algo a soporte y todavía no lo intentaste, llamá AHORA a pedir_ayuda_a_soporte con el detalle; '
            . 'si te contesta un error, decí ese motivo tal cual y que lo puede escribir ella en el chat de Ayuda del sistema. '
            . 'Nunca digas que quedó pedido sin el ok de la herramienta en esta respuesta. '
            . VeracidadDelTurnoIaHelper::FRASE_DE_LA_RESPUESTA_COMPLETA;
    }

    /**
     * El texto sin las oraciones que dan el pedido por hecho, con el aviso que corresponde.
     *
     * @param  string  $texto
     * @param  string|null  $codigo
     * @return string
     */
    public static function sin_el_pedido_inventado($texto, $codigo = null)
    {
        /* Con el pedido, también lo que cuenta qué va a pasar con él («Te contestan por el chat de Ayuda»). */
        return VeracidadDelTurnoIaHelper::sin_las_oraciones($texto, function ($oracion) {
            return self::oracion_afirma_un_pedido($oracion)
                || (! VeracidadDelTurnoIaHelper::es_pregunta($oracion)
                    && preg_match('/\b(?:te|le|les) (?:contestan|responden|van a (?:contestar|responder|ver|avisar))\b|\bsoporte (?:lo|la) (?:ve|va a ver)\b|\blo van a ver\b/', VeracidadDelTurnoIaHelper::normalizar($oracion)));
        }, (string) $codigo === self::CODIGO_TOPE ? self::AVISO_TOPE : self::AVISO_SIN_PEDIDO);
    }

    /**
     * @param  string  $oracion
     * @return bool
     */
    protected static function oracion_afirma_un_pedido($oracion)
    {
        if (VeracidadDelTurnoIaHelper::es_pregunta($oracion)) {
            return false;
        }

        $n = VeracidadDelTurnoIaHelper::normalizar($oracion);

        if (! preg_match(self::AFIRMA_UN_PEDIDO, $n, $coincidencia, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        if (preg_match(self::REPASO_DEL_PEDIDO, $n)) {
            return false;
        }

        return ! preg_match(self::DESARMA_EL_PEDIDO, ' ' . substr($n, 0, $coincidencia[0][1]));
    }
}
