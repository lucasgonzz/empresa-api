<?php

namespace App\Http\Controllers\Helpers;

use App\Events\WhatsappChatUpdated;
use App\Http\Controllers\Helpers\asistente_ia\EnviosFallidosDelAsistenteHelper;
use App\Models\Client;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\LocalActividad;
use App\Services\WhatsappAiAutoSendScheduler;
use App\Services\WhatsappBotSendService;
use App\Services\WhatsappInboundMediaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lógica de negocio del módulo de chats de WhatsApp con clientes (grupo 137, Prompt 02):
 * persistencia de mensajes entrantes/salientes del webhook, auto-vinculación de cliente
 * por teléfono, estados de entrega y broadcast en tiempo real. Los controllers
 * (`WhatsappBotController@receive` y `WhatsappChatController`) solo orquestan; toda la
 * lógica vive acá para no repetirla entre el webhook y los endpoints manuales.
 *
 * 🔴 MÁQUINA DE ESTADOS DE `ai_status` (eje de confirmación humana del agente). Es un ciclo
 * de vida, no una etiqueta suelta, y hay exactamente un lugar donde se pasa de cada estado
 * al siguiente:
 *
 *   null          → el mensaje no salió del agente (entrantes, manuales, plantillas). No aplica.
 *   'a_confirmar' → generado, TODAVÍA NO SE ENVIÓ. Se puede descartar y no entra al historial
 *                   que ve la IA (`WhatsappBotAiService::fetch_recent_messages()`).
 *   'enviando'    → alguien (el operador desde el endpoint de confirmación, o el job de
 *                   auto-envío) ganó el derecho a mandarlo y el POST a Kapso está en vuelo.
 *                   Ya NO se puede descartar ni volver a tomar.
 *   'enviado'     → Kapso lo aceptó y devolvió `wa_message_id`. Recién acá cuenta como dicho.
 *
 * Y desde 'enviando' se vuelve a 'a_confirmar' si el envío falla, con
 * `delivery_status = 'fallido'` + `send_error`, para que el operador lo pueda reintentar y
 * para que la IA no crea que contestó algo que el cliente nunca recibió.
 */
class WhatsappChatHelper
{
    /** Resultado de `send_pending_ai_message()`: salió por WhatsApp y quedó marcado 'enviado'. */
    const ENVIO_HECHO = 'enviado';

    /**
     * Resultado de `send_pending_ai_message()`: la otra punta (el operador o el job de
     * auto-envío) ganó la transición de estado y lo está mandando ella. El que recibe esto
     * NO tiene que mandar nada: se retira.
     */
    const ENVIO_YA_TOMADO = 'ya_tomado';

    /**
     * Resultado de `send_pending_ai_message()`: se intentó y WhatsApp no lo aceptó. La fila
     * quedó en 'a_confirmar' con `delivery_status = 'fallido'` y el motivo en `send_error`.
     */
    const ENVIO_FALLIDO = 'fallido';

    /**
     * Cuántos minutos se calla el agente automático después de que una persona del comercio contestó el chat (J7, misión
     * asistente-diario-20261209). Vuelta atrás: subir o bajar esta constante.
     */
    const MINUTOS_PAUSA_POR_PERSONA = 10;

    /** Las fuentes de un saliente que son UNA PERSONA del comercio: desde el sistema (`manual`) o desde el celular (`celular`). */
    const FUENTES_DE_UNA_PERSONA = ['manual', 'celular'];

    /**
     * 🔴 J7 (asistente-diario-20261209). ¿Una persona del comercio atendió este chat hace poco? Es true si hay un mensaje saliente con
     * fuente `manual` o `celular` creado en los últimos MINUTOS_PAUSA_POR_PERSONA minutos. Ferre Total (chat 120): el vendedor contestaba
     * desde el celular y el cliente respondía, pero el agente contestó igual encima suyo, porque el eco del celular sólo cancelaba el job
     * que estaba en curso y el próximo mensaje del cliente lo reagendaba. Un saliente de la IA no cuenta como persona.
     *
     * @param  WhatsappChat  $chat
     * @return bool
     */
    public static function una_persona_atendio_hace_poco(WhatsappChat $chat)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
            ->where('direction', 'out')
            ->whereIn('source', self::FUENTES_DE_UNA_PERSONA)
            // Un comprobante (PDF) mandado desde el modal de Ventas queda con source `manual` y media_type `document`: no es atender el chat.
            ->where(function ($sin_comprobante) {
                $sin_comprobante->where('source', '!=', 'manual')->orWhereNull('media_type')->orWhere('media_type', '!=', 'document');
            })
            ->where('created_at', '>=', now()->subMinutes(self::MINUTOS_PAUSA_POR_PERSONA))
            ->exists();
    }

    /**
     * Orden de "avance" de los estados de entrega: un estado nunca retrocede
     * (ej: si ya está `leido`, un evento `delivered` tardío no lo vuelve a `entregado`).
     *
     * 🔴 `fallido` LE GANA A `enviado` Y PIERDE CONTRA `entregado`/`leido` (corrección de la misión
     * asistente-arreglos-segunda-prueba, 19/10/2026). Hasta acá valían lo mismo, y como el webhook
     * descarta todo evento que no avance, un `failed` que llegaba DESPUÉS del `sent` —el orden normal
     * cuando Meta acepta el mensaje y lo rechaza al intentar entregarlo (número sin WhatsApp, plantilla
     * pausada)— se tiraba: la burbuja quedaba "enviado" para siempre sobre un mensaje que nunca llegó, y
     * el asistente no tenía cómo enterarse para avisarle al dueño. Con `fallido` en el medio, el `failed`
     * después de un `sent` se guarda, y un `failed` fuera de orden sigue sin pisar un `entregado` o un
     * `leido` ya confirmados.
     *
     * @var array<string, int>
     */
    private static $status_rank = [
        'pendiente' => 0,
        'enviado'   => 1,
        'fallido'   => 2,
        'entregado' => 3,
        'leido'     => 4,
    ];

    /**
     * Minutos después de los cuales un mensaje trabado en `ai_status = 'enviando'` se
     * considera huérfano y se puede volver a tomar (ver `claim_ai_message_for_send()`).
     *
     * El número sale del peor caso real, no de la intuición: el cliente HTTP hacia Kapso
     * corta a los 15 segundos, así que a los 5 minutos no queda ningún proceso legítimo
     * que pueda estar enviando ese mensaje. Es holgado a propósito — bajarlo acerca el
     * riesgo de que dos puntas manden el mismo mensaje, que es peor que esperar un rato.
     */
    private const STALE_SENDING_MINUTES = 5;

    /**
     * Largo máximo del epígrafe de una imagen de WhatsApp. Si el texto del agente más el pie de la primera foto lo pasan,
     * la primera foto sale sólo con el texto (misión asistente-diario-20261205, U5).
     */
    private const MAX_CAPTION_LENGTH = 1024;

    /**
     * Largo de las columnas que guardan un wamid (`wa_message_id`, `reply_to_wa_message_id`) desde la migración
     * `2026_12_15_100000`. Meta manda ids de hasta ~106 caracteres; el recorte sólo es la última red de seguridad.
     */
    private const MAX_WAMID_LENGTH = 191;

    /** Campos del chat que mueve un entrante y que se restauran si el mensaje no se puede guardar. */
    private const CAMPOS_QUE_MUEVE_UN_ENTRANTE = ['display_name', 'last_message_at', 'last_inbound_at', 'last_inbound_simulated', 'unread_count', 'updated_at'];

    /**
     * Busca o crea el `WhatsappChat` del teléfono entrante, guarda el mensaje `in`,
     * actualiza los timestamps/contador de no leídos, auto-vincula el cliente (solo si
     * matchea EXACTAMENTE uno) y emite el broadcast del mensaje nuevo.
     *
     * @param  int  $user_id  Owner dueño del bot (config->user_id).
     * @param  string  $from  Teléfono del cliente tal como lo manda Kapso.
     * @param  string  $body  Texto (o transcripción de audio) del mensaje entrante.
     * @param  array  $payload  Payload completo del webhook, para extraer el nombre de contacto.
     * @param  WhatsappBotConfig  $config  Configuración activa del bot de ese owner.
     * @param  bool  $is_simulated  True solo cuando el mensaje lo inyectó el endpoint de
     *                              simulación (`WhatsappBotController@simulate_inbound`) y no
     *                              lo escribió nadie. Queda grabado en la fila del mensaje y,
     *                              denormalizado, en el chat: es lo que impide que la respuesta
     *                              del agente salga por Kapso hacia un número que nunca escribió.
     * @param  array|null  $media  Descriptor del adjunto (`media_type`, `media_url`, `media_id`,
     *                             `mime`, `caption`) que armó `parse_inbound_message()`, o null
     *                             si el mensaje es de texto. Va último y con default porque los
     *                             callers existentes pasan seis argumentos posicionales y PHP 7.4
     *                             no tiene argumentos nombrados.
     * @param  WhatsappChatMessage|null  $stored_message  PARAMETRO DE SALIDA: queda con el mensaje
     *                             que este llamado acaba de crear. Existe porque el endpoint de
     *                             simulacion necesita devolverle ese mensaje a la SPA, y buscarlo
     *                             despues con un `ORDER BY id DESC` tiene una carrera real: si
     *                             entra un entrante de verdad para el mismo chat en el medio, se
     *                             devuelve el equivocado, con 201 y sin ningun error a la vista.
     *                             Va ultimo y con default para no romper a los callers que pasan
     *                             seis o siete argumentos posicionales.
     * @return WhatsappChat  El chat (nuevo o existente) ya persistido con el mensaje aplicado.
     */
    public static function store_inbound_message($user_id, $from, $body, array $payload, WhatsappBotConfig $config, $is_simulated = false, $media = null, &$stored_message = null, ?WhatsappChat $test_chat = null)
    {
        // Teléfono siempre normalizado (solo dígitos) al persistirlo, así el listado y el
        // matching de auto-vinculación son consistentes.
        $phone = WhatsappPhoneHelper::normalize($from);

        $chat = $test_chat ?? WhatsappChat::where('user_id', $user_id)
            ->where('phone', $phone)
            ->first();

        if (is_null($chat)) {
            $chat = new WhatsappChat();
            $chat->user_id = $user_id;
            $chat->phone = $phone;
            // Nace en el modo que definió el dueño para chats nuevos (modo inicial, o `ai_enabled_default` si no
            // eligió ninguno). Sólo acá, en el alta: un chat que ya existe conserva el suyo.
            $chat->fill(WhatsappChat::atributos_de_modo_inicial($config));
            $chat->unread_count = 0;
            // Auto-vinculación: solo si hay un único cliente del owner cuyo teléfono matchea;
            // con 0 o más de 1 coincidencia se deja sin vincular (el usuario lo hace a mano).
            $chat->client_id = self::find_unique_matching_client_id($user_id, $phone);
        }

        // Si Kapso mandó nombre de contacto y todavía no tenemos uno cargado, lo usamos.
        // Estado previo del chat (si ya existía), para devolverlo tal cual si guardar el mensaje falla más abajo.
        $chat_existia = $chat->exists;
        $estado_previo = $chat_existia ? array_intersect_key($chat->getAttributes(), array_flip(self::CAMPOS_QUE_MUEVE_UN_ENTRANTE)) : [];

        $contact_name = self::extract_contact_name($payload);
        if (! is_null($contact_name) && empty($chat->display_name)) {
            $chat->display_name = $contact_name;
        }

        $chat->last_message_at = now();
        // Único campo que define la ventana de 24 h de Meta (WhatsappChat::is_within_service_window()).
        $chat->last_inbound_at = now();
        // Denormalización del último entrante: mientras esto valga 1, la ventana de 24 h que
        // muestra el chat está FORZADA por una simulación y no se puede confiar en ella para
        // enviar (lo frena `WhatsappBotSendService`). Se escribe siempre, en los dos caminos,
        // así que un mensaje real posterior la apaga sola y el chat vuelve a operar normal.
        $chat->last_inbound_simulated = $is_simulated ? 1 : 0;
        $chat->unread_count = ((int) $chat->unread_count) + 1;
        $chat->save();

        // 🔴 EL ADJUNTO SE BAJA DESPUÉS DEL `save()` DEL CHAT, Y EL ORDEN ES TODO EL PUNTO DE
        // LA UNIDAD. Arriba ya quedó escrito `last_inbound_at`, que es el único campo que abre
        // la ventana de 24 h de Meta. Recién ahí se sale a la red a buscar el archivo, que es
        // lo que puede tardar o fallar: si el CDN de Kapso se cae, la ventana ya está abierta y
        // el operador le puede contestar al cliente igual. Bajar primero y guardar después
        // ataría la ventana —lo importante— al éxito de una descarga de un tercero, que es
        // exactamente el bug que esta misión viene a arreglar. No dar vuelta estas dos cosas.
        $media_columns = [];

        // Misión whatsapp-coexistencia-ecos: el wamid del entrante vivo SE PERSISTE para que el historial
        // importado después (`origin: history_sync`) detecte que ese mensaje ya entró y no lo duplique. Es
        // seguro desde que `handle_delivery_status_event()` filtra `direction = out` (ver ahí). Nulo si
        // Kapso no lo mandó o si el mensaje es simulado.
        $wa_message_id = isset($payload['message']['id']) && trim((string) $payload['message']['id']) !== ''
            ? mb_substr(trim((string) $payload['message']['id']), 0, self::MAX_WAMID_LENGTH)
            : null;

        // Misión asistente-diario-20261205 (U5, F4): wamid del mensaje que el cliente está respondiendo con el «Responder» de
        // WhatsApp (`message.context.id`, la forma de Meta Cloud API que Kapso reenvía). Null si no cita nada.
        $reply_to_wa_message_id = self::extract_reply_to_wa_message_id($payload);

        if (is_array($media)) {
            // `media_type` va SIEMPRE, con archivo o sin él: es lo que le dice a la
            // conversación "acá llegó una foto" aunque no se haya podido bajar (D14).
            $media_columns['media_type'] = isset($media['media_type']) ? $media['media_type'] : null;

            // El id del mensaje (leído arriba) se le pasa al servicio para armar el nombre determinista del archivo.
            $stored = (new WhatsappInboundMediaService())->store_inbound_media(
                $media,
                (int) $chat->id,
                $wa_message_id,
                (string) $body,
                $config
            );

            // `null` significa "no hay archivo", no "no hay mensaje". El servicio nunca lanza.
            if (is_array($stored)) {
                $media_columns['media_path'] = $stored['media_path'];
                $media_columns['media_mime'] = $stored['media_mime'];
                $media_columns['media_size'] = $stored['media_size'];
            }
        }

        try {
            $message = WhatsappChatMessage::create(array_merge([
                'whatsapp_chat_id' => $chat->id,
                'direction' => 'in',
                'source' => 'cliente',
                'body' => $body,
                'wa_message_id' => $wa_message_id,
                'reply_to_wa_message_id' => $reply_to_wa_message_id,
                // Lo único que distingue en la base este mensaje de uno que el cliente escribió
                // de verdad: `direction` y `source` son idénticos a propósito (la simulación tiene
                // que recorrer el mismo camino), así que sin esta columna el registro comercial
                // quedaba falseado y la única traza era una línea de log.
                'is_simulated' => $is_simulated ? 1 : 0,
            ], $media_columns));
        } catch (\Throwable $e) {
            // El mensaje no se pudo guardar: el chat NO puede quedar con la ventana de 24 h y el contador de no leídos
            // movidos sin mensaje (el agente nunca se entera y el operador ve un chat vacío). Se deshace lo del `save()`.
            self::deshacer_chat_de_entrante($chat, $chat_existia, $estado_previo);

            Log::channel('daily')->error('WhatsappChatHelper: NO se pudo guardar el mensaje entrante; se deshizo el cambio del chat.', [
                'user_id'       => $user_id,
                'phone'         => $phone,
                'chat_id'       => $chat->id,
                'wa_message_id' => $wa_message_id,
                'wamid_largo'   => is_null($wa_message_id) ? 0 : strlen($wa_message_id),
                'body'          => mb_substr((string) $body, 0, 200),
                'error'         => $e->getMessage(),
            ]);

            // Errores de WhatsApp (misión errores-whatsapp-resumen): el dueño se entera de que un entrante no se guardó.
            // Lo simulado lo dispara el dueño a mano y no es un problema del canal. Se registra con el teléfono y no con
            // el chat: si el chat era nuevo, `deshacer_chat_de_entrante()` ya lo borró.
            if (! $is_simulated) {
                WhatsappErrorEventHelper::registrar([
                    'user_id'   => $user_id,
                    'type'      => WhatsappErrorEventHelper::TIPO_MENSAJE_NO_GUARDADO,
                    'message'   => 'No se pudo guardar un mensaje entrante',
                    'phone'     => $phone,
                    'context'   => ['direction' => 'in', 'wamid_length' => is_null($wa_message_id) ? 0 : strlen($wa_message_id)],
                    'exception' => $e,
                ]);
            }

            throw $e;
        }

        self::broadcast_update($user_id, $chat, $message);

        $stored_message = $message;

        return $chat;
    }

    /**
     * Deshace lo que `store_inbound_message()` escribió en el chat antes de que fallara el guardado del mensaje: un chat
     * nuevo se borra; uno existente recupera los campos que movió el entrante. Nunca lanza (ya hay un error en curso).
     *
     * @param  WhatsappChat  $chat  Chat ya guardado por `store_inbound_message()`.
     * @param  bool  $existia  Si el chat ya existía antes del entrante.
     * @param  array  $estado_previo  Valores previos de `CAMPOS_QUE_MUEVE_UN_ENTRANTE`.
     * @return void
     */
    protected static function deshacer_chat_de_entrante(WhatsappChat $chat, $existia, array $estado_previo)
    {
        try {
            if (! $existia) {
                $chat->delete();
                return;
            }

            WhatsappChat::where('id', $chat->id)->update($estado_previo);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('WhatsappChatHelper: no se pudo deshacer el chat tras un entrante fallido.', [
                'chat_id' => $chat->id,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * El wamid del mensaje que el cliente está citando, o null (misión asistente-diario-20261205, U5, F4).
     *
     * Lee `message.context.id` del payload del webhook. Sólo acepta un string no vacío y lo acota a 191 caracteres (el
     * largo de la columna): cualquier otra forma, o su ausencia, es «no cita nada».
     *
     * @param  array  $payload  Payload completo del webhook.
     * @return string|null
     */
    public static function extract_reply_to_wa_message_id(array $payload): ?string
    {
        $id = isset($payload['message']['context']['id']) ? $payload['message']['context']['id'] : null;

        if (! is_string($id) || trim($id) === '') {
            return null;
        }

        return mb_substr(trim($id), 0, self::MAX_WAMID_LENGTH);
    }

    /**
     * Guarda la respuesta del agente de IA como mensaje `out` YA ENVIADO y emite el
     * broadcast. `delivery_status` nace en `pendiente`: se actualiza más adelante con los
     * eventos `whatsapp.message.sent/delivered/read/failed` (ver `handle_delivery_status_event`).
     *
     * ⚠️ Desde la misión whatsapp-agente el flujo automático NO pasa más por acá: el agente
     * crea la respuesta con `store_pending_ai_message()` y recién cuando sale de verdad la
     * marca con `mark_ai_message_sent()`. El método se deja porque sigue siendo el camino
     * correcto para cualquier caller que envíe primero y persista después, y se le pasa
     * `ai_status = 'enviado'` para que la fila quede coherente con el eje nuevo.
     *
     * @param  WhatsappChat  $chat  Chat al que pertenece la respuesta.
     * @param  string  $body  Texto generado por la IA.
     * @param  string|null  $wa_message_id  Id que devolvió Kapso al enviar (puede no venir).
     * @return WhatsappChatMessage
     */
    public static function store_outbound_ai_message(WhatsappChat $chat, $body, $wa_message_id)
    {
        return self::store_outbound_message($chat, $body, $wa_message_id, 'ia', null, null, null, null, 'enviado');
    }

    /**
     * Guarda una respuesta del agente que TODAVÍA NO SE ENVIÓ, esperando la confirmación de
     * una persona (misión whatsapp-agente). Nace con `ai_status = 'a_confirmar'` y sin
     * `wa_message_id`, porque no pasó por Kapso: la manda después
     * `AutoSendWhatsappAiMessageJob` (si vence la espera) o el endpoint de confirmación.
     *
     * Sí mueve `last_message_at` y broadcastea a propósito: el chat tuvo actividad y el
     * operador necesita verlo flotar arriba de la lista para poder confirmarlo o descartarlo.
     *
     * @param  WhatsappChat  $chat  Chat al que pertenece la respuesta.
     * @param  string  $body  Texto generado por la IA.
     * @param  array  $extra  Columnas del medio cuando el agente recomendó un producto puntual y
     *                        se le adjunta la foto (misión whatsapp-sidebar-multimedia, D20):
     *                        `media_type = 'image'` + `media_url` con la `hosting_url` del
     *                        catálogo. Vacío cuando la respuesta es texto, que es el caso normal.
     *
     *   Las columnas del medio se escriben ACÁ, junto con el resto de la fila, y no con un
     *   `save()` después: la respuesta nace esperando confirmación y el broadcast del `create()`
     *   es el que le dibuja la burbuja al operador. Escribiéndolas en un segundo paso, el
     *   operador vería primero un mensaje de texto y la foto le aparecería después, o —peor— la
     *   confirmaría en el medio y saldría sin la foto.
     * @return WhatsappChatMessage
     */
    public static function store_pending_ai_message(WhatsappChat $chat, $body, array $extra = [])
    {
        return self::store_outbound_message($chat, $body, null, 'ia', null, null, null, null, 'a_confirmar', $extra);
    }

    /**
     * ÚNICO camino para mandarle al cliente una respuesta del agente que estaba esperando
     * confirmación. Lo usan las dos puntas que pueden querer mandarla: el endpoint de
     * confirmación (`WhatsappChatController::confirm_ai_message()`, el "mandalo ahora" del
     * operador) y `AutoSendWhatsappAiMessageJob` (venció el plazo y sale sola).
     *
     * 🔴 ESTÁ CENTRALIZADO ACÁ A PROPÓSITO, Y ES EL PUNTO DELICADO DE TODO EL FLUJO. Las dos
     * puntas corren en procesos distintos y pueden pisarse: el job se despierta, hace su POST
     * a Kapso —que tarda SEGUNDOS— y mientras tanto el operador aprieta "confirmar". Cancelar
     * el token del auto-envío no alcanza para evitarlo: el job ya lo leyó al arrancar, mucho
     * antes de llegar al POST. Si esto viviera duplicado en el controller y en el job, el
     * cliente recibiría el mismo mensaje dos veces.
     *
     * Lo que serializa las dos puntas es la transición condicional de `claim_ai_message_for_send()`:
     * el que la gana manda, el que la pierde se retira sin tocar nada.
     *
     * @param  WhatsappChatMessage  $message  Mensaje con `ai_status = 'a_confirmar'`.
     * @param  WhatsappChat  $chat  Chat al que pertenece (ya validado por el caller).
     * @param  WhatsappBotConfig  $config  Configuración del bot del dueño del chat.
     * @param  int|null  $auto_send_token  Token vigente si el envío lo ejecuta un job.
     * @return string  Una de las constantes ENVIO_HECHO | ENVIO_YA_TOMADO | ENVIO_FALLIDO.
     */
    public static function send_pending_ai_message(WhatsappChatMessage $message, WhatsappChat $chat, WhatsappBotConfig $config, ?int $auto_send_token = null)
    {
        if ($auto_send_token === null) {
            $claimed = self::claim_ai_message_for_send($message);
        } else {
            // El cambio de modo y el autoenvío compiten por el mismo lock del chat.
            $claimed = DB::transaction(function () use ($message, $chat, $config, $auto_send_token) {
                $current_chat = WhatsappChat::whereKey($chat->id)->lockForUpdate()->first();

                return $current_chat && $current_chat->ai_mode === WhatsappChat::MODE_AUTOMATIC
                    && $current_chat->can_generate_ai($config) && self::claim_ai_message_for_send($message, $auto_send_token);
            });
        }

        if (! $claimed) {
            Log::channel('daily')->info('WhatsappChatHelper: envío omitido, la respuesta del agente ya la estaba mandando otro.', [
                'message_id' => $message->id,
                'chat_id'    => $chat->id,
            ]);

            return self::ENVIO_YA_TOMADO;
        }

        // Chat en simulación: el último entrante lo inyectó `simulate-inbound` y no lo escribió
        // nadie, así que esta respuesta NO puede salir a WhatsApp. El freno duro está igual en
        // `WhatsappBotSendService::chat_en_simulacion()` (y ahí está escrito el porqué
        // completo); el corte acá es para que la fila quede bien: si dejáramos que llegue al
        // `send_text()` de abajo, el null volvería por la rama de fallo y el operador vería un
        // "WhatsApp rechazó el envío, revisá la clave de Kapso" que es mentira — no falló nada.
        //
        // Se marca 'enviado' sin `wa_message_id` a propósito: la respuesta queda visible en la
        // conversación, que es todo el punto de simular, y `is_simulated = 1` (que ya trae la
        // fila desde `store_outbound_message()`) deja claro que el cliente nunca la recibió.
        //
        // En modo demostración (misión whatsapp-envio-simulado-demos) este corte no aplica: el
        // `send_text()` de abajo no sale a Kapso, devuelve un id ficticio y la respuesta queda
        // enviada y entregada (con la etiqueta «Simulado», porque responde a un entrante simulado).
        if ($chat->is_test) {
            self::mark_ai_message_sent($message, WhatsappBotSendService::id_de_prueba());
            self::send_extra_ai_photos($message, $chat, $config);

            return self::ENVIO_HECHO;
        }

        if ($chat->last_inbound_simulated && ! $config->esta_en_modo_demostracion()) {
            Log::channel('daily')->info('WhatsappChatHelper: respuesta del agente NO enviada, el chat está en modo simulación.', [
                'message_id' => $message->id,
                'chat_id'    => $chat->id,
            ]);

            self::mark_ai_message_sent($message, null);
            self::send_extra_ai_photos($message, $chat, $config);

            return self::ENVIO_HECHO;
        }

        try {
            if ($message->media_type === 'image' && trim((string) $message->media_url) !== '') {
                // La respuesta trae la foto del producto que recomendó el agente (D20): sale
                // como UNA imagen con el texto de epígrafe, no como dos mensajes.
                //
                // Va por `link` y no por `upload_media()` porque `media_url` es la `hosting_url`
                // del catálogo, una URL pública absoluta que Meta puede bajar sola. Es la única
                // excepción del módulo: todo lo demás vive en el disco privado y se sube.
                //
                // 🔴 LA BIFURCACIÓN VA ACÁ ADENTRO Y NO ANTES DEL EMBUDO. Todo lo de arriba —el
                // claim que serializa al operador contra el job de auto-envío, el corte por
                // simulación, y abajo el manejo del null— vale igual mande texto o mande foto, y
                // duplicarlo en dos ramas es exactamente cómo se llega a que el cliente reciba
                // el mismo mensaje dos veces. Lo único que cambia es con qué se manda.
                //
                // Misión asistente-diario-20261205 (U5, F4): con 2 a 4 fotos, el epígrafe de la primera es el texto y debajo
                // el pie de ESA foto («NOMBRE — $ precio»); con una sola, el texto entero, como siempre.
                $wa_message_id = (new WhatsappBotSendService())->send_image($chat->phone, ['link' => $message->media_url], self::first_photo_caption($message, $chat), $config);
            } else {
                $wa_message_id = (new WhatsappBotSendService())->send_text($chat->phone, (string) $message->body, $config);
            }
        } catch (\Throwable $exception) {
            // Hoy `send_text()` se traga todas sus excepciones y devuelve null, pero si alguna
            // se le escapara la fila quedaría clavada en 'enviando' para siempre: nadie la
            // podría mandar ni descartar nunca más. Por eso el catch la devuelve a
            // 'a_confirmar' antes de propagar el resultado.
            self::mark_ai_message_send_failed($message, 'No se pudo enviar por WhatsApp: '.$exception->getMessage());

            // Errores de WhatsApp (misión errores-whatsapp-resumen): una excepción que se escapó del service de envío.
            WhatsappErrorEventHelper::registrar([
                'chat_id'   => $chat->id,
                'type'      => WhatsappErrorEventHelper::TIPO_ENVIO_FALLIDO,
                'message'   => 'No se pudo enviar la respuesta del agente por WhatsApp',
                'context'   => ['canal' => 'agente'],
                'exception' => $exception,
            ]);

            return self::ENVIO_FALLIDO;
        }

        if (is_null($wa_message_id)) {
            // `send_text()` devuelve null cuando Kapso contestó con error o hubo una excepción
            // adentro del service. NO se puede marcar 'enviado': el cliente no recibió nada, y
            // un 'enviado' mentiroso entra al historial que ve la IA y la deja creyendo que ya
            // contestó el tema (nunca más vuelve sobre él).
            self::mark_ai_message_send_failed($message, 'WhatsApp rechazó el envío. Revisá la clave de Kapso y el número de la empresa, y volvé a intentarlo.');

            return self::ENVIO_FALLIDO;
        }

        self::mark_ai_message_sent($message, $wa_message_id);

        // Las fotos 2 a 4 de la respuesta (ticket 172) salen DESPUÉS de que la principal quedó enviada.
        self::send_extra_ai_photos($message, $chat, $config);

        // «El local» del admin (misión el-local-fase-2, 3/11/2026): el agente del negocio contestó. Va acá, en el embudo
        // único de la respuesta del agente, y solo si salió de verdad: ni la simulación de arriba ni el modo demostración
        // le contestaron a nadie. Sin teléfono ni texto: el panel solo necesita saber que pasó.
        if (! WhatsappBotSendService::es_id_simulado($wa_message_id)) {
            LocalActividad::registrar('agente_negocio', $chat->user_id, null, [
                'chat_id'    => $chat->id,
                'message_id' => $message->id,
            ]);
        }

        return self::ENVIO_HECHO;
    }

    /**
     * Manda las fotos 2 a 4 de una respuesta del agente (ticket 172: «pasame la foto de las cajas»).
     *
     * La respuesta principal ya salió con la primera foto y el texto como epígrafe; las demás viajan en
     * `ai_extra_media_urls` y salen acá, en orden, cada una como imagen suelta sin texto y como fila
     * saliente propia (`source = 'ia'`, ya enviada) para que la conversación las muestre. Se llama UNA sola
     * vez por mensaje porque cuelga de `send_pending_ai_message()`, después de ganar el claim: no hay doble
     * envío. En el chat de prueba y en simulación no se llama a Kapso. Si Kapso rechaza una foto la fila
     * queda con `delivery_status = 'fallido'` y su `send_error`; no se reintenta (el texto ya salió).
     *
     * @param  WhatsappChatMessage  $message  Respuesta principal, ya marcada como enviada.
     * @param  WhatsappChat  $chat  Chat al que se le responde.
     * @param  WhatsappBotConfig  $config  Configuración del bot del dueño.
     * @return void
     */
    private static function send_extra_ai_photos(WhatsappChatMessage $message, WhatsappChat $chat, WhatsappBotConfig $config)
    {
        // Sólo las URLs con valor: una lista vacía o nula (el 100% de las respuestas de antes) no hace nada.
        $urls = array_values(array_filter((array) $message->ai_extra_media_urls, function ($url) {
            return trim((string) $url) !== '';
        }));

        // Misión asistente-diario-20261205 (U5, F4): el pie de cada foto («NOMBRE — $ precio»). Sin pie resoluble, ''.
        $captions = self::photo_captions_of($message, $chat);

        foreach ($urls as $url) {
            // Pie de esta foto: va como epígrafe y se guarda como cuerpo de su fila (así entra al historial del agente).
            $photo_caption = isset($captions[$url]) ? $captions[$url] : '';

            try {
                // Prueba y simulación (sin demostración) no salen a Kapso; el id ficticio las deja enviadas.
                if ($chat->is_test || ($chat->last_inbound_simulated && ! $config->esta_en_modo_demostracion())) {
                    $wa_message_id = $chat->is_test ? WhatsappBotSendService::id_de_prueba() : null;
                    $error         = null;
                } else {
                    $wa_message_id = (new WhatsappBotSendService())->send_image($chat->phone, ['link' => $url], $photo_caption, $config);
                    $error         = is_null($wa_message_id) ? 'WhatsApp rechazó el envío de la foto.' : null;
                }
            } catch (\Throwable $exception) {
                $wa_message_id = null;
                $error         = 'No se pudo enviar la foto por WhatsApp: '.$exception->getMessage();
            }

            // Fila saliente de la foto: enviada si Kapso la aceptó (o si no hacía falta mandarla); con el
            // error a la vista si no. `ai_status` queda 'enviado' en ambos casos: no hay borrador que confirmar.
            $photo_message = self::store_outbound_message($chat, $photo_caption, $wa_message_id, 'ia', null, null, 'image', $url, 'enviado', is_null($error) ? [] : [
                'delivery_status' => 'fallido',
                'send_error'      => $error,
            ]);

            if (is_null($error) && is_null($wa_message_id)) {
                // Simulación sin id: igual que la principal, queda enviada sin `wa_message_id`.
                $photo_message->delivery_status = 'entregado';
                $photo_message->save();
            }
        }
    }

    /**
     * Los pies de las fotos de una respuesta del agente que sale con 2 a 4 fotos (misión asistente-diario-20261205, U5, F4).
     *
     * Se derivan de `ai_catalog_article_ids` (los artículos que el modelo vio en el turno) y de la URL de cada foto, así que
     * no hace falta guardarlos en ninguna columna. Con una sola foto, sin fotos extra o ante cualquier falla devuelve [] y
     * todo sale como antes: el pie es un agregado, nunca algo que pueda trabar el envío.
     *
     * @param  WhatsappChatMessage  $message  Respuesta principal del agente.
     * @param  WhatsappChat  $chat  Chat al que se le responde (de ahí sale el dueño del catálogo).
     * @return array<string,string>  URL de la foto => pie «NOMBRE — $ precio».
     */
    private static function photo_captions_of(WhatsappChatMessage $message, WhatsappChat $chat): array
    {
        // Sólo cuando hay fotos extra: con una sola foto el epígrafe es el texto entero y nada cambia.
        $extra_urls = array_values(array_filter((array) $message->ai_extra_media_urls, function ($url) {
            return trim((string) $url) !== '';
        }));

        if (empty($extra_urls) || empty($message->ai_catalog_article_ids)) {
            return [];
        }

        try {
            return WhatsappTurnCatalogHelper::photo_captions_by_url((array) $message->ai_catalog_article_ids, (int) $chat->user_id);
        } catch (\Throwable $exception) {
            Log::channel('daily')->warning('WhatsappChatHelper: no se pudieron armar los pies de las fotos, salen sin pie.', [
                'message_id' => $message->id,
                'error'      => $exception->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * El epígrafe de la PRIMERA foto de una respuesta del agente (misión asistente-diario-20261205, U5, F4).
     *
     * Con 2 a 4 fotos es el texto del agente y, debajo, el pie de esa foto; si juntos pasan el límite de 1024 caracteres del
     * epígrafe de WhatsApp, queda sólo el texto (como antes de la misión). Con una sola foto, o si la foto no tiene pie
     * resoluble, es el texto entero sin cambios.
     *
     * @param  WhatsappChatMessage  $message  Respuesta principal del agente (con `media_url` de la primera foto).
     * @param  WhatsappChat  $chat  Chat al que se le responde.
     * @return string
     */
    private static function first_photo_caption(WhatsappChatMessage $message, WhatsappChat $chat): string
    {
        $text = (string) $message->body;

        $captions = self::photo_captions_of($message, $chat);

        if (! isset($captions[(string) $message->media_url])) {
            return $text;
        }

        $with_caption = $text === '' ? $captions[(string) $message->media_url] : $text . "\n\n" . $captions[(string) $message->media_url];

        return mb_strlen($with_caption) <= self::MAX_CAPTION_LENGTH ? $with_caption : $text;
    }

    /**
     * Gana el derecho a mandar una respuesta del agente, con una TRANSICIÓN DE ESTADO
     * CONDICIONAL en la base: pasa la fila de 'a_confirmar' a 'enviando' y solo devuelve
     * `true` si ese UPDATE afectó exactamente una fila.
     *
     * 🔴 ESTO NO ES UN `$message->save()` CON PASOS DE MÁS, Y NO SE PUEDE "SIMPLIFICAR" A UNO.
     * Un `save()` escribe siempre, sin preguntar en qué estado estaba la fila, así que dos
     * procesos que leyeron el mismo 'a_confirmar' ganarían los dos y el cliente recibiría el
     * mensaje dos veces. El `WHERE ai_status = 'a_confirmar'` es lo que hace que gane uno
     * solo: MySQL toma el lock de la fila durante el UPDATE y el segundo, cuando le toca, ya
     * la encuentra en 'enviando' y afecta 0 filas.
     *
     * El estado intermedio 'enviando' además es lo que protege al mensaje de que lo borren
     * mientras el POST a Kapso está en vuelo: los descartes solo borran filas en
     * 'a_confirmar' (ver `delete_pending_ai_messages()`).
     *
     * @param  WhatsappChatMessage  $message
     * @return bool  true si esta punta se quedó con el envío; false si lo agarró la otra.
     */
    private static function claim_ai_message_for_send(WhatsappChatMessage $message, ?int $auto_send_token = null)
    {
        $claimed = WhatsappChatMessage::where('id', $message->id)
            ->when($auto_send_token !== null, function ($query) use ($auto_send_token) {
                $query->where('ai_auto_send_token', $auto_send_token);
            })
            ->where(function ($query) {
                $query->where('ai_status', 'a_confirmar')
                    // 🔴 RESCATE DE HUÉRFANOS. Sin esta rama, un worker que se muere de golpe
                    // (kill, reinicio del server, OOM) entre el claim y la marca deja la fila
                    // clavada en 'enviando' PARA SIEMPRE: no se puede mandar porque el claim
                    // exige 'a_confirmar', y no se puede descartar porque los borrados solo
                    // tocan 'a_confirmar'. Y lo peor no es el mensaje trabado: `has_unanswered_inbound()`
                    // lo cuenta como respondido, así que el agente NUNCA vuelve a contestarle a
                    // ese cliente. Pasados los minutos de STALE_SENDING_MINUTES no hay ningún
                    // proceso vivo que pueda estar enviándolo — el timeout hacia Kapso es de 15
                    // segundos —, así que tomarlo de nuevo es seguro y el sistema se recupera solo.
                    ->orWhere(function ($stale_query) {
                        $stale_query->where('ai_status', 'enviando')
                            ->where('updated_at', '<', now()->subMinutes(self::STALE_SENDING_MINUTES));
                    });
            })
            ->update(['ai_status' => 'enviando']);

        if ((int) $claimed !== 1) {
            return false;
        }

        // La transición fue por query builder, así que el modelo en memoria quedó viejo y hay
        // que ponerlo al día.
        //
        // 🔴 EL `syncOriginalAttribute()` NO SOBRA, aunque parezca ruido al lado de la línea de
        // arriba. Eloquent decide qué escribe un `save()` comparando el valor actual contra el
        // ORIGINAL con el que se cargó el modelo, que acá sigue siendo 'a_confirmar'. Sin
        // sincronizarlo, `mark_ai_message_send_failed()` pone 'a_confirmar' de vuelta, Eloquent
        // ve que coincide con el original, decide que no cambió nada y NO lo escribe: la fila
        // se queda clavada en 'enviando' para siempre, imposible de mandar y de descartar.
        // Pasó de verdad al probar esto.
        $message->ai_status = 'enviando';
        $message->syncOriginalAttribute('ai_status');

        return true;
    }

    /**
     * Marca como enviada una respuesta del agente: le carga el `wa_message_id` que devolvió
     * Kapso, le saca la fecha de auto-envío (ya no hay contador que mostrar) y la pasa a
     * `ai_status = 'enviado'`, que es el valor con el que entra al historial que ve la IA.
     *
     * Solo se llama desde `send_pending_ai_message()` y SIEMPRE después de haber ganado
     * `claim_ai_message_for_send()`. Por eso acá un `save()` común alcanza: con la fila en
     * 'enviando' nadie más la puede tomar ni borrar, así que no hay con quién correr.
     *
     * `delivery_status` NO se toca: sigue en `pendiente` hasta que llegue el evento de Meta.
     * La única excepción es un envío del modo demostración (id `SIMULADO.…`): no hay webhook de
     * Meta que lo avance, así que se deja `entregado` (ver el cuerpo del método).
     * Son dos ejes distintos ("¿lo aprobó un humano?" vs "¿lo entregó Meta?") y mezclarlos
     * rompería el rankeo anti-retroceso de `handle_delivery_status_event()`.
     *
     * @param  WhatsappChatMessage  $message  Mensaje con `ai_status = 'enviando'`.
     * @param  string|null  $wa_message_id  Id que devolvió Kapso al enviar.
     * @return WhatsappChatMessage
     */
    public static function mark_ai_message_sent(WhatsappChatMessage $message, $wa_message_id)
    {
        $message->ai_status = 'enviado';
        $message->wa_message_id = $wa_message_id;
        $message->ai_auto_send_at = null;
        // Mismo criterio que en `store_outbound_message()`: un envío del modo demostración no
        // tiene webhook de Meta que lo avance, así que se da por entregado.
        if (WhatsappBotSendService::es_id_simulado($wa_message_id)) {
            $message->delivery_status = 'entregado';
        }
        $message->save();

        // Aprendizajes del agente: si una persona editó el borrador antes de mandarlo, queda la corrección
        // (nunca lanza ni cambia el resultado del envío).
        WhatsappAgentLearningHelper::capture_edit($message);

        $chat = WhatsappChat::find($message->whatsapp_chat_id);
        if (! is_null($chat)) {
            $chat->last_message_at = now();

            // 🔴 EL SEGUIMIENTO SE MARCA ACÁ, CUANDO EL MENSAJE SALIÓ, Y NO CUANDO SE GENERÓ (misión
            // senal-pedidos-y-consultas-del-agente). Un borrador que el operador descarta, o que se
            // borra porque el cliente siguió escribiendo, no le prometió nada a nadie. Este método es
            // el único por el que pasa todo envío de una respuesta del agente (auto-envío, «mandalo
            // ahora» y sugerencia confirmada), así que no hay un camino que se escape. Lo que la
            // marca no hace es apagarse sola con un envío del agente: solo la apaga una persona.
            //
            // Y si una PERSONA reescribió el texto del borrador antes de mandarlo (`update_pending_ai_message()` deja
            // su id en `sent_by_user_id`), esa persona le escribió al cliente: el seguimiento que el chat ya tuviera
            // se da por atendido, igual que cuando manda un mensaje propio. Se apaga ANTES de marcar, así el mensaje
            // no apaga lo que él mismo acaba de marcar.
            if (! is_null($message->sent_by_user_id)) {
                $chat->clear_follow_up();
            }

            if (! empty($message->ai_follow_up)) {
                $chat->mark_follow_up($message->ai_follow_up, $message->ai_follow_up_note);
            }

            $chat->save();

            self::broadcast_update((int) $chat->user_id, $chat, $message);
        }

        return $message;
    }

    /**
     * Deja anotado que el envío se intentó y WhatsApp no lo aceptó: devuelve el mensaje a
     * 'a_confirmar' y lo marca con `delivery_status = 'fallido'` + el motivo en `send_error`,
     * que es como el resto del módulo representa un envío que no llegó
     * (ver `handle_delivery_status_event()` con el evento `whatsapp.message.failed`).
     *
     * Por qué vuelve a 'a_confirmar' y no queda en un estado terminal:
     *  - el cliente NO recibió nada, así que el mensaje sigue siendo algo que falta decir;
     *  - 'a_confirmar' es el único estado que el historial de la IA descarta
     *    (`WhatsappBotAiService::fetch_recent_messages()`), y es justo lo que hace falta acá:
     *    si contara como dicho, la IA nunca volvería sobre un tema que el cliente nunca leyó;
     *  - deja el mensaje reintentable: el operador ve el error y puede confirmarlo de nuevo.
     *
     * Igual que en `mark_ai_message_sent()`, acá alcanza un `save()`: se llega con la fila en
     * 'enviando', o sea con el envío ganado y sin nadie más pudiendo tocarla.
     *
     * @param  WhatsappChatMessage  $message  Mensaje con `ai_status = 'enviando'`.
     * @param  string  $error  Motivo, tal cual se lo muestra al operador.
     * @return WhatsappChatMessage
     */
    private static function mark_ai_message_send_failed(WhatsappChatMessage $message, $error)
    {
        $message->ai_status = 'a_confirmar';
        $message->delivery_status = 'fallido';
        $message->send_error = $error;
        // Sin fecha de auto-envío: el job de este mensaje ya corrió (o el operador ya lo
        // confirmó), así que no queda ningún temporizador que pueda vencer. Mostrar un
        // contador regresivo sería mentirle al operador.
        $message->ai_auto_send_at = null;
        $message->save();

        Log::channel('daily')->error('WhatsappChatHelper: falló el envío de una respuesta del agente, queda sin enviar.', [
            'message_id' => $message->id,
            'chat_id'    => $message->whatsapp_chat_id,
            'error'      => $error,
        ]);

        $chat = WhatsappChat::find($message->whatsapp_chat_id);
        if (! is_null($chat)) {
            self::broadcast_update((int) $chat->user_id, $chat, $message);
        }

        return $message;
    }

    /**
     * Borra las respuestas del agente que están esperando confirmación en un chat, cancelando
     * antes su job de auto-envío. Se llama cuando el cliente vuelve a escribir y cuando una
     * persona interviene en el chat (contesta a mano, manda una plantilla o apaga la IA).
     *
     * Se BORRAN, no se marcan (decisión D2 del plan), por dos motivos: el historial que ve la
     * IA leería un `direction = 'out'` que nunca se envió y creería que ya contestó; y el
     * operador vería en la conversación un mensaje que el cliente jamás recibió.
     *
     * @param  WhatsappChat  $chat
     * @return int  Cantidad de mensajes efectivamente borrados.
     */
    public static function discard_pending_ai_messages(WhatsappChat $chat)
    {
        $pending_ids = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where('ai_status', 'a_confirmar')
            ->pluck('id');

        if ($pending_ids->isEmpty()) {
            return 0;
        }

        // Primero se cancelan los tokens y después se borra: al revés no serviría de nada,
        // porque `cancel_for_message()` bumpea un contador que vive en la propia fila. Esto es
        // lo que hace que un job de auto-envío que TODAVÍA NO ARRANCÓ se descarte solo.
        $auto_send_scheduler = new WhatsappAiAutoSendScheduler();
        foreach ($pending_ids as $pending_id) {
            $auto_send_scheduler->cancel_for_message((int) $pending_id);
        }

        $deleted = self::delete_pending_ai_messages($pending_ids->all());

        Log::channel('daily')->info('WhatsappChatHelper: respuestas del agente descartadas.', [
            'chat_id'     => $chat->id,
            'message_ids' => $pending_ids->all(),
            'borrados'    => $deleted,
        ]);

        // Sin mensaje: el front no puede "actualizar" una fila que ya no existe, tiene que
        // recargar los mensajes del chat. Se emite aunque no se haya borrado nada, porque el
        // `cancel_for_message()` de arriba ya le sacó la fecha de auto-envío al mensaje y el
        // contador que muestra el front quedó desactualizado igual.
        self::broadcast_update((int) $chat->user_id, $chat);

        return $deleted;
    }

    /**
     * Descarta UNA respuesta puntual del agente (endpoint `DELETE whatsapp-chats/messages/{id}`,
     * el "no la mandes" del operador), cancelando antes su job de auto-envío.
     *
     * @param  WhatsappChatMessage  $message
     * @return bool  false si no se borró porque el envío ya había arrancado.
     */
    public static function discard_pending_ai_message(WhatsappChatMessage $message)
    {
        (new WhatsappAiAutoSendScheduler())->cancel_for_message((int) $message->id);

        return self::delete_pending_ai_messages([(int) $message->id]) === 1;
    }

    /**
     * Edita el cuerpo de una respuesta pendiente y/o pausa su auto-envío (misión
     * sugerencia-ia-como-borrador, contrato 2: `PUT whatsapp-chats/messages/{message_id}`).
     * Con `$body` no nulo reemplaza el texto; con `$body` null solo cancela el temporizador
     * (D5: entrar en modo edición pausa el auto-envío para que no mande el texto viejo
     * mientras el operador escribe el nuevo).
     *
     * 🔴 EL AUTO-ENVÍO SE CANCELA SIEMPRE, ANTES DE MIRAR SI EL MENSAJE SIGUE EN
     * 'a_confirmar'. Mismo orden que `discard_pending_ai_messages()`: una persona ya tomó el
     * mensaje con solo entrar a editarlo, así que el temporizador no tiene más razón para
     * seguir vivo, gane o pierda la carrera contra un auto-envío que ya arrancó.
     *
     * 🔴 LA CONDICIÓN "SIGUE EN 'a_confirmar'" SE VERIFICA CON `lockForUpdate()` ADENTRO DE
     * UNA TRANSACCIÓN, NO CONTANDO FILAS AFECTADAS COMO `claim_ai_message_for_send()`. Es la
     * misma garantía (nadie más puede tocar la fila entre que se lee el estado y se escribe:
     * el lock la bloquea hasta el commit) pero por OTRO camino, y no es antojo: acá el UPDATE
     * puede no cambiar ningún valor (pausar sin `body` un mensaje al que `cancel_for_message()`
     * -que corre arriba, sin condición- ya le dejó `ai_auto_send_at` en null). MySQL informa
     * "filas afectadas" como filas REALMENTE MODIFICADAS, no filas que matchearon el WHERE: un
     * `UPDATE ... SET ai_auto_send_at = NULL` sobre una fila que YA tiene `ai_auto_send_at`
     * null actualiza 0 filas aunque el WHERE haya encontrado la fila, así que contar filas
     * acá daría un 422 falso en el caso más común (pausar sin editar el texto). Medido
     * armando esta misión: por eso el mismo criterio de `claim_ai_message_for_send()` (que
     * SÍ sirve ahí porque `ai_status` cambia de valor de verdad, de 'a_confirmar' a
     * 'enviando') no se puede copiar tal cual acá.
     *
     * `delivery_status` y `send_error` no se tocan: siguen siendo información de un intento de
     * envío anterior, y editar el texto no los borra ni los confirma.
     *
     * @param  WhatsappChatMessage  $message  Mensaje con `ai_status = 'a_confirmar'` (ya
     *                                         validado por el caller).
     * @param  string|null  $body  Texto nuevo (ya trimeado y no vacío), o null para solo pausar.
     * @param  int|null  $editor_id  Empleado que reescribió el texto (misión
     *                               senal-pedidos-y-consultas-del-agente): con `$body` se guarda en
     *                               `sent_by_user_id`, que en una respuesta del agente solo vale algo cuando una
     *                               persona la tocó. El remitente que se muestra sigue siendo «IA» (la SPA mira
     *                               `source` primero); lo usa `mark_ai_message_sent()` para dar por atendido el
     *                               seguimiento del chat.
     * @return WhatsappChatMessage|null  El mensaje actualizado, o null si perdió la condición
     *                                   (ya no estaba en 'a_confirmar' al momento del UPDATE).
     */
    public static function update_pending_ai_message(WhatsappChatMessage $message, $body = null, $editor_id = null)
    {
        (new WhatsappAiAutoSendScheduler())->cancel_for_message((int) $message->id);

        return DB::transaction(function () use ($message, $body, $editor_id) {
            $estado_actual = WhatsappChatMessage::where('id', $message->id)
                ->lockForUpdate()
                ->value('ai_status');

            if ((string) $estado_actual !== 'a_confirmar') {
                return null;
            }

            $columns = ['ai_auto_send_at' => null];
            if (! is_null($body)) {
                $columns['body'] = $body;

                // Aprendizajes del agente (misión aprendizajes-agente-wpp): la PRIMERA vez que una persona cambia
                // el texto se guarda el original del agente; sirve para registrar el «antes / después» al enviar.
                if (WhatsappAgentLearningHelper::learning_available()) {
                    $actual = WhatsappChatMessage::where('id', $message->id)->first(['body', 'ai_original_body']);

                    if (! is_null($actual) && is_null($actual->ai_original_body) && trim((string) $actual->body) !== trim((string) $body)) {
                        $columns['ai_original_body'] = $actual->body;
                    }
                }

                // Una persona reescribió el texto: se hizo cargo del contenido, y la marca del modelo
                // («pedido», «consulta») describía el texto VIEJO. Solo pausar (sin `body`) NO la
                // toca, y confirmar el borrador tal cual tampoco: la promesa sigue en pie.
                if (WhatsappChat::follow_up_available()) {
                    $columns['ai_follow_up'] = null;
                    $columns['ai_follow_up_note'] = null;
                }

                if (! is_null($editor_id)) {
                    $columns['sent_by_user_id'] = (int) $editor_id;
                }
            }

            WhatsappChatMessage::where('id', $message->id)->update($columns);

            // El UPDATE fue por query builder: el modelo en memoria queda viejo y hay que
            // releerlo antes de devolverlo (lo va a servir `fullModel()` en la respuesta).
            return $message->refresh();
        });
    }

    /**
     * Versión EN LOTE de `WhatsappChat::is_esperando_aprobacion()`: ids de `$chat_ids` que
     * tienen al menos un mensaje esperando aprobación humana (misión
     * whatsapp-tablero-clientes). Una sola consulta, sin importar cuántos chats haya —
     * la usa `attach_estados_pendientes()` para no pagar una consulta por chat al armar
     * la bandeja completa.
     *
     * @param  array<int>  $chat_ids
     * @return array<int>
     */
    public static function chat_ids_esperando_aprobacion(array $chat_ids)
    {
        if ($chat_ids === []) {
            return [];
        }

        return WhatsappChatMessage::whereIn('whatsapp_chat_id', $chat_ids)
            ->where('ai_status', 'a_confirmar')
            ->pluck('whatsapp_chat_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Números para la campanita del menú lateral y para el "resumen" del módulo (misión
     * sugerencia-ia-como-borrador, contrato 3: `GET whatsapp-chats/resumen`), acotados a un
     * owner puntual — nunca a la base entera, que es justo el tipo de fuga que ya costó un
     * hallazgo en otros lugares del sistema (ver `APRENDER_NO_PARCHEAR.md`).
     *
     * 🔴 LOS DOS NÚMEROS SE CALCULAN POR SEPARADO A PROPÓSITO, aunque hoy en la práctica
     * coincidan (D6 del plan: mientras valga D2 —nunca dos borradores en el mismo chat a la
     * vez—, "cuántos mensajes" y "en cuántos chats" son el mismo número). No se deriva uno del
     * otro porque nada en esta función garantiza D2: es una decisión de otro lugar del código
     * (`suggest()` descarta el pendiente viejo antes de guardar el nuevo), y si ese lugar
     * cambiara el día de mañana, esta cuenta no tiene por qué enterarse mal.
     *
     * Misión senal-pedidos-y-consultas-del-agente: se suman los chats con seguimiento (un pedido o una
     * consulta que el agente dejó para que una persona atienda). El menú muestra
     * `mensajes_por_aprobar + chats_con_seguimiento`; el tablero usa los dos números por tipo. Se
     * cuentan CHATS y no mensajes: un cliente con tres promesas sin atender es una persona esperando.
     * Una SPA vieja ignora las claves nuevas; una SPA nueva contra una API vieja no las recibe y lee 0.
     *
     * @param  int  $owner_id
     * @return array{mensajes_por_aprobar: int, chats_esperando_aprobacion: int, chats_con_seguimiento: int, pedidos_para_confirmar: int, consultas_pendientes: int}
     */
    public static function resumen_pendientes($owner_id)
    {
        $resumen = [
            'mensajes_por_aprobar'       => 0,
            'chats_esperando_aprobacion' => 0,
            'chats_con_seguimiento'      => 0,
            'pedidos_para_confirmar'     => 0,
            'consultas_pendientes'       => 0,
        ];

        $chat_ids = WhatsappChat::where('user_id', $owner_id)->realContacts()->pluck('id')->all();

        // Errores de WhatsApp (misión errores-whatsapp-resumen): se suman también cuando no hay chats, porque un
        // problema de conexión del webhook es justo lo que deja a un comercio sin chats.
        $errores = WhatsappErrorEventHelper::resumen($owner_id);

        if ($chat_ids === []) {
            return array_merge($resumen, $errores);
        }

        $resumen['mensajes_por_aprobar'] = WhatsappChatMessage::whereIn('whatsapp_chat_id', $chat_ids)
            ->where('ai_status', 'a_confirmar')
            ->count();

        $resumen['chats_esperando_aprobacion'] = count(self::chat_ids_esperando_aprobacion($chat_ids));

        // Sin las columnas (el código llegó antes que la migración) se queda en 0 y no rompe el resumen
        // que pide la SPA en cada pantalla.
        if (WhatsappChat::follow_up_available()) {
            $por_tipo = WhatsappChat::where('user_id', $owner_id)->realContacts()
                ->whereNotNull('follow_up')
                ->selectRaw('follow_up, COUNT(*) as total')
                ->groupBy('follow_up')
                ->pluck('total', 'follow_up');

            $resumen['pedidos_para_confirmar'] = (int) $por_tipo->get(WhatsappChat::FOLLOW_UP_PEDIDO, 0);
            $resumen['consultas_pendientes'] = (int) $por_tipo->get(WhatsappChat::FOLLOW_UP_CONSULTA, 0);
            $resumen['chats_con_seguimiento'] = $resumen['pedidos_para_confirmar'] + $resumen['consultas_pendientes'];
        }

        return array_merge($resumen, $errores);
    }

    /**
     * Columnas de la marca de seguimiento para guardar JUNTO con la respuesta del agente
     * (`store_pending_ai_message($chat, $body, $extra)`): la fila nace ya marcada, así el broadcast del
     * `create()` y el envío posterior ven lo mismo. Vacío cuando el modelo no marcó nada (el 100% de las
     * respuestas de antes de esta funcionalidad), cuando el tipo no es uno válido o cuando las columnas
     * todavía no existen (ventana del deploy: ver `WhatsappChat::follow_up_available()`).
     *
     * @param  string|null  $tipo  'pedido' | 'consulta' | '' | null.
     * @param  string|null  $nota  Detalle ya acotado que escribió el modelo.
     * @return array<string, string|null>
     */
    public static function follow_up_columns($tipo, $nota = null)
    {
        if (! WhatsappChat::follow_up_available()) {
            return [];
        }

        if (! in_array($tipo, [WhatsappChat::FOLLOW_UP_PEDIDO, WhatsappChat::FOLLOW_UP_CONSULTA], true)) {
            return [];
        }

        $nota = trim((string) $nota);

        return [
            'ai_follow_up'      => $tipo,
            'ai_follow_up_note' => $nota === '' ? null : $nota,
        ];
    }

    /**
     * Versión EN LOTE de `WhatsappChat::is_sin_responder()`: ids de `$chat_ids` cuyo
     * último mensaje real (excluyendo `a_confirmar`) es entrante (misión
     * whatsapp-tablero-clientes). Dos consultas en total, no una por chat: primero el id
     * del último mensaje real de cada chat (agrupado), después cuáles de esos son
     * entrantes.
     *
     * 🔴 `MAX(id)` Y NO `MAX(created_at)` PARA DESEMPATAR EL "ÚLTIMO", a diferencia del
     * criterio de a-un-chat-por-vez (que ordena por `created_at` con `id` como desempate).
     * Es una simplificación deliberada, no gratis: asume que el id más alto de un chat es
     * su mensaje real más reciente, lo cual vale mientras los inserts se hagan en orden
     * cronológico. Cubre con margen el caso que importa (nadie inserta este módulo con
     * fecha manipulada ni en bulk fuera de orden) pero no una carrera teórica entre dos
     * requests concurrentes del MISMO chat cuyo orden de `INSERT` termine invertido
     * respecto del de su propio `now()` — ahí el batch y el criterio de a-un-chat-por-vez
     * podrían elegir mensajes distintos como "el último real". Se acepta el margen porque
     * hacerlo con una subquery correlacionada por `created_at` cuesta una query por chat en
     * vez de dos para toda la colección, y esta suma nunca decide un envío real, solo el
     * color de una fila.
     *
     * @param  array<int>  $chat_ids
     * @return array<int>
     */
    public static function chat_ids_sin_responder(array $chat_ids)
    {
        if ($chat_ids === []) {
            return [];
        }

        $last_real_message_ids = WhatsappChatMessage::whereIn('whatsapp_chat_id', $chat_ids)
            ->where(function ($query) {
                $query->whereNull('ai_status')->orWhere('ai_status', '!=', 'a_confirmar');
            })
            // Misión whatsapp-coexistencia-ecos: el historial importado es contexto, no un pendiente (se
            // inserta hoy con fecha vieja y su id sería el MAX). Mismo criterio en las otras dos copias.
            ->where(function ($query) {
                $query->whereNull('source')->orWhere('source', '!=', 'historial');
            })
            ->selectRaw('MAX(id) as id')
            ->groupBy('whatsapp_chat_id')
            ->pluck('id');

        if ($last_real_message_ids->isEmpty()) {
            return [];
        }

        return WhatsappChatMessage::whereIn('id', $last_real_message_ids)
            ->where('direction', 'in')
            ->pluck('whatsapp_chat_id')
            ->values()
            ->all();
    }

    /**
     * Decora cada chat de `$chats` con `->estado_pendiente` (atributo dinámico, no
     * columna: no se guarda, solo viaja en la respuesta JSON) usando la misma prioridad
     * que `WhatsappChat::estado_pendiente()`, pero calculada EN LOTE para el índice
     * completo de la bandeja (misión whatsapp-tablero-clientes) — dos consultas para
     * toda la colección, no dos por chat.
     *
     * @param  \Illuminate\Support\Collection|\Illuminate\Database\Eloquent\Collection  $chats
     * @return void
     */
    public static function attach_estados_pendientes($chats)
    {
        $chat_ids = $chats->pluck('id')->all();
        if ($chat_ids === []) {
            return;
        }

        $esperando_aprobacion_ids = self::chat_ids_esperando_aprobacion($chat_ids);
        $sin_responder_ids = self::chat_ids_sin_responder($chat_ids);

        foreach ($chats as $chat) {
            if (in_array($chat->id, $esperando_aprobacion_ids)) {
                $chat->estado_pendiente = 'esperando_aprobacion';
            } elseif (in_array($chat->id, $sin_responder_ids)) {
                $chat->estado_pendiente = 'sin_responder';
            } else {
                $chat->estado_pendiente = null;
            }
        }
    }

    /**
     * Borrado CONDICIONAL de respuestas pendientes: solo se van las filas que siguen en
     * 'a_confirmar'.
     *
     * 🔴 EL `WHERE ai_status = 'a_confirmar'` NO ES DECORATIVO Y NO SE PUEDE SACAR. Sin él,
     * un cliente que escribe justo cuando el job de auto-envío está en el POST a Kapso borra
     * la fila mientras el mensaje YA VA EN CAMINO: el cliente lo recibe, el `save()` posterior
     * del job actualiza cero filas sin quejarse, y el chat se queda sin ningún registro de lo
     * que se le dijo — con lo cual la próxima respuesta del agente se lo repite. Con el WHERE,
     * una fila que ya pasó a 'enviando' o 'enviado' sobrevive al descarte, que es lo correcto:
     * lo que ya salió no se puede deshacer.
     *
     * @param  array<int, int>  $message_ids
     * @return int  Cantidad de filas efectivamente borradas.
     */
    private static function delete_pending_ai_messages(array $message_ids)
    {
        if ($message_ids === []) {
            return 0;
        }

        return (int) WhatsappChatMessage::whereIn('id', $message_ids)
            ->where('ai_status', 'a_confirmar')
            ->delete();
    }

    /**
     * Guarda un mensaje `out` enviado a mano por un empleado desde el módulo (endpoint
     * `POST whatsapp-chats/{id}/messages`) y emite el broadcast.
     *
     * @param  WhatsappChat  $chat  Chat al que pertenece el mensaje.
     * @param  string  $body  Texto escrito por el operador.
     * @param  string|null  $wa_message_id  Id que devolvió Kapso al enviar (puede no venir).
     * @param  int|null  $sent_by_user_id  Empleado autenticado que lo mandó.
     * @return WhatsappChatMessage
     */
    public static function store_outbound_manual_message(WhatsappChat $chat, $body, $wa_message_id, $sent_by_user_id)
    {
        return self::store_outbound_message($chat, $body, $wa_message_id, 'manual', $sent_by_user_id);
    }

    /**
     * Guarda un mensaje `out` enviado como plantilla de Meta (endpoint
     * `POST whatsapp-chats/{id}/send-template`, grupo 137 Prompt 04) y emite el
     * broadcast. Es el único camino para responder cuando la ventana de 24 h está
     * cerrada. `$body` ya debe venir con las variables reemplazadas
     * (`WhatsappTemplate::render_body()`), no con los placeholders `{{1}}`, `{{2}}`...
     *
     * @param  WhatsappChat  $chat  Chat al que pertenece el mensaje.
     * @param  string  $body  Preview de la plantilla con las variables ya reemplazadas.
     * @param  string|null  $wa_message_id  Id que devolvió Kapso al enviar (puede no venir).
     * @param  int|null  $sent_by_user_id  Empleado autenticado que lo mandó.
     * @param  string  $template_meta_name  Nombre técnico de la plantilla usada en Meta.
     * @return WhatsappChatMessage
     */
    public static function store_outbound_template_message(WhatsappChat $chat, $body, $wa_message_id, $sent_by_user_id, $template_meta_name)
    {
        return self::store_outbound_message($chat, $body, $wa_message_id, 'plantilla', $sent_by_user_id, $template_meta_name);
    }

    /**
     * Guarda un mensaje `out` con un documento adjunto (grupo 137, Prompt 05: comprobante
     * de venta enviado por el agente, manual o automático) y emite el broadcast. `$source`
     * distingue el origen: 'sistema' (job automático), 'manual' (botón del modal de Ventas)
     * o 'plantilla' (ventana cerrada, se mandó como header DOCUMENT de `cc_cli_comprobante`).
     *
     * @param  WhatsappChat  $chat  Chat al que pertenece el mensaje.
     * @param  string  $body  Caption o preview de la plantilla ya con las variables reemplazadas.
     * @param  string|null  $wa_message_id  Id que devolvió Kapso al enviar (puede no venir).
     * @param  int|null  $sent_by_user_id  Empleado autenticado que lo mandó (null si fue automático).
     * @param  string  $source  'sistema' | 'manual' | 'plantilla'.
     * @param  string  $media_url  URL pública del documento enviado.
     * @param  string|null  $template_meta_name  Solo aplica cuando `$source` = 'plantilla'.
     * @return WhatsappChatMessage
     */
    public static function store_outbound_document_message(WhatsappChat $chat, $body, $wa_message_id, $sent_by_user_id, $source, $media_url, $template_meta_name = null)
    {
        return self::store_outbound_message($chat, $body, $wa_message_id, $source, $sent_by_user_id, $template_meta_name, 'document', $media_url);
    }

    /**
     * Guarda un mensaje `out` del recordatorio de cobro por WhatsApp que sale del módulo de
     * alertas (misión recordatorio-cobro-whatsapp) y emite el broadcast.
     *
     * 🔴 EXISTE POR EL `source`, Y ESE `source` ES EL FRENO ANTI-DUPLICADO. La regla de "no
     * reenviarle a un cliente dentro de las 24 h" se resuelve contando filas con
     * `source = 'recordatorio_cobro'`, así que la fila TIENE que quedar marcada con ese valor
     * en los DOS caminos (texto libre y plantilla). Sin eso el freno no ve nada y el masivo le
     * manda el mismo recordatorio al mismo cliente cada vez que alguien aprieta el botón.
     *
     * Por qué no alcanzaba ninguno de los wrappers que ya había:
     * - `store_outbound_manual_message()` clava `source = 'manual'`.
     * - `store_outbound_document_message()` clava `media_type = 'document'`, y en el camino de
     *   texto libre no hay adjunto: dejaría una fila con `media_type` seteado y `media_url`
     *   null, que es una burbuja rota en la conversación.
     * - `store_outbound_template_message()` clava `source = 'plantilla'`, que es justo el valor
     *   que el freno no puede distinguir de cualquier otra plantilla mandada a mano.
     *
     * Y por qué un wrapper nuevo y no un parámetro más: `store_outbound_message()` son 10
     * parámetros posicionales con 5 callers, y PHP 7.4 no tiene argumentos nombrados. Meter
     * algo en el medio obligaba a tocar los cinco. Así no cambia ninguna firma existente.
     *
     * @param  WhatsappChat  $chat  Chat del cliente deudor.
     * @param  string  $body  El mensaje tal cual salió (texto libre armado, o la plantilla ya renderizada).
     * @param  string|null  $wa_message_id  Id que devolvió Kapso. Nunca null acá: el service corta antes si no hubo envío.
     * @param  int|null  $sent_by_user_id  Empleado que lo disparó; null si lo mandó el job sin dueño puntual.
     * @param  string|null  $template_meta_name  Solo en el camino de plantilla (`cc_cli_recordatorio_cobro`).
     * @param  string|null  $media_url  URL del PDF de cuenta corriente adjunto, solo en el camino de plantilla.
     * @return WhatsappChatMessage
     */
    public static function store_outbound_recordatorio_message(WhatsappChat $chat, $body, $wa_message_id, $sent_by_user_id, $template_meta_name = null, $media_url = null)
    {
        // `media_type` acompaña al `media_url`: si no hay adjunto, los dos van null y la
        // burbuja se dibuja como un mensaje de texto común.
        $media_type = is_null($media_url) ? null : 'document';

        return self::store_outbound_message($chat, $body, $wa_message_id, 'recordatorio_cobro', $sent_by_user_id, $template_meta_name, $media_type, $media_url);
    }

    /**
     * Guarda un mensaje `out` de una PROMOCIÓN que el asistente le mandó a un cliente con el sí del
     * dueño (misión asistente-envios-a-clientes, 16/10/2026) y emite el broadcast.
     *
     * 🔴 EXISTE POR EL `source`, IGUAL QUE store_outbound_recordatorio_message(): los dos topes de la
     * promoción —250 por negocio en 24 horas y una por cliente cada 7 días— se cuentan con las filas
     * `source = 'promocion'`, así que la fila TIENE que quedar marcada en los dos caminos (texto libre
     * y plantilla). Con `'plantilla'` o `'manual'` el tope no vería nada y el dueño podría mandarle la
     * misma promo a todos sus clientes cada vez que lo pide. `'promocion'` son 9 caracteres: entra en
     * el `string(20)` de la columna.
     *
     * Wrapper nuevo y no un parámetro más, por el mismo motivo que el del recordatorio: no cambia
     * ninguna firma existente.
     *
     * @param  WhatsappChat  $chat  Chat del cliente.
     * @param  string  $body  El mensaje tal cual salió (texto libre, o la plantilla ya renderizada).
     * @param  string|null  $wa_message_id  Id que devolvió Kapso. Nunca null acá: el que llama corta antes si no hubo envío.
     * @param  int|null  $sent_by_user_id  La persona que lo pidió al asistente.
     * @param  string|null  $template_meta_name  Solo en el camino de plantilla (`cc_cli_promocion`).
     * @return WhatsappChatMessage
     */
    public static function store_outbound_promocion_message(WhatsappChat $chat, $body, $wa_message_id, $sent_by_user_id, $template_meta_name = null)
    {
        return self::store_outbound_message($chat, $body, $wa_message_id, 'promocion', $sent_by_user_id, $template_meta_name);
    }

    /**
     * Guarda un mensaje `out` con una foto o un audio que mandó el operador desde el composer
     * (endpoint `POST whatsapp-chats/{id}/media`, misión whatsapp-sidebar-multimedia) y emite
     * el broadcast.
     *
     * 🔴 EL `$extra` LLEGA CON EL ESTADO DE ENTREGA YA RESUELTO, Y ESE ES TODO EL PUNTO DE QUE
     * ESTE MÉTODO EXISTA. Cuando el envío falló, el caller mete `delivery_status = 'fallido'` y
     * `send_error` ADENTRO del `$extra`, o sea que la fila NACE fallada: el broadcast que sale
     * en el `create()` de abajo ya lleva la verdad a la pantalla del operador. Si en vez de eso
     * se guardara primero y se corrigiera después con un `save()`, entre las dos escrituras sale
     * un broadcast que dibuja el mensaje como pendiente, y el operador ve un envío que nunca
     * salió como si estuviera en camino. Es el bug #4 de la misión whatsapp-agente ("un envío
     * fallido se marcaba como enviado"), que ya costó un hallazgo.
     *
     * @param  WhatsappChat  $chat  Chat al que pertenece el mensaje.
     * @param  string  $body  Epígrafe de la imagen, o el literal de relleno que la burbuja oculta.
     * @param  string|null  $wa_message_id  Id que devolvió Kapso al enviar; null si no salió.
     * @param  int|null  $sent_by_user_id  Empleado autenticado que lo mandó.
     * @param  array  $extra  Columnas del medio (`media_type`, `media_path`, `media_mime`,
     *                        `media_size`) y, si el envío falló, `delivery_status` + `send_error`.
     * @return WhatsappChatMessage
     */
    public static function store_outbound_media_message(WhatsappChat $chat, $body, $wa_message_id, $sent_by_user_id, array $extra = [])
    {
        return self::store_outbound_message($chat, $body, $wa_message_id, 'manual', $sent_by_user_id, null, null, null, null, $extra);
    }

    /**
     * Lógica común de persistencia de un mensaje saliente (compartida entre la respuesta
     * de IA, el envío manual, el envío de plantilla y el envío de documentos desde el módulo).
     *
     * @param  WhatsappChat  $chat
     * @param  string  $body
     * @param  string|null  $wa_message_id
     * @param  string  $source  'ia' | 'manual' | 'plantilla' | 'sistema' | 'recordatorio_cobro'.
     *                          🔴 La columna es `string(20)`: cualquier valor nuevo tiene que
     *                          entrar en 20 caracteres ('recordatorio_cobro' son 18).
     * @param  int|null  $sent_by_user_id
     * @param  string|null  $template_meta_name  Solo aplica a source 'plantilla'.
     * @param  string|null  $media_type  'document' si el mensaje trae un adjunto (Prompt 05), null si es texto plano.
     * @param  string|null  $media_url  URL del adjunto, solo si `$media_type` no es null.
     * @param  string|null  $ai_status  Eje de confirmación humana del agente (misión whatsapp-agente):
     *                                  null = no aplica (todo lo que no salga del agente),
     *                                  'a_confirmar' = generado y esperando que una persona lo apruebe,
     *                                  'enviado' = ya salió. Es independiente de `delivery_status`.
     * @param  array  $extra  Columnas extra que se mergean sobre las fijas de abajo
     *                        (misión whatsapp-sidebar-multimedia).
     *
     *   🔴 `$extra` ES SOLO PARA CAMPOS DE MEDIO (`media_type`, `media_path`, `media_mime`,
     *   `media_size`), ESTADO DE ENTREGA (`delivery_status`), ERROR (`send_error`) Y LA MARCA DE
     *   SEGUIMIENTO DEL AGENTE (`ai_follow_up`, `ai_follow_up_note`; las arma
     *   `follow_up_columns()`). No es una
     *   puerta de atrás para escribir cualquier columna: el `array_merge` lo pone ÚLTIMO, así
     *   que una clave de más —o un typo que coincida con una clave fija— pisa en silencio lo
     *   que este método garantiza. `is_simulated`, `direction` y `source` en particular son
     *   invariantes del módulo y no se tocan desde acá.
     *
     *   Por qué un parámetro suelto y no cambiar la firma: son 9 parámetros posicionales con 5
     *   callers y PHP 7.4 no tiene argumentos nombrados, así que meter las cuatro columnas del
     *   medio en el medio de la lista obligaba a tocar los cinco callers para no cambiar nada.
     *   Yendo último y con default, ningún caller existente cambia.
     *
     * @return WhatsappChatMessage
     */
    private static function store_outbound_message(WhatsappChat $chat, $body, $wa_message_id, $source, $sent_by_user_id, $template_meta_name = null, $media_type = null, $media_url = null, $ai_status = null, array $extra = [])
    {
        // Errores de WhatsApp (misión errores-whatsapp-resumen): si guardar el saliente falla se deja registro y se
        // RELANZA la misma excepción, como antes: el caller sigue viendo el mismo error. (El cuerpo del `try` queda sin
        // reindentar a propósito: el diff sólo agrega el registro y no reescribe el `create` de siempre.)
        try {
        $message = WhatsappChatMessage::create(array_merge([
            'whatsapp_chat_id' => $chat->id,
            'direction' => 'out',
            'source' => $source,
            'sent_by_user_id' => $sent_by_user_id,
            'body' => $body,
            'wa_message_id' => $wa_message_id,
            // Un envío del modo demostración (`SIMULADO.…`) nace `entregado`: no hay webhook de
            // Meta que lo vaya a avanzar, y en `pendiente` se quedaría para siempre con el
            // relojito. Cualquier otro id (o null) nace `pendiente`, como siempre.
            'delivery_status' => WhatsappBotSendService::es_id_simulado($wa_message_id) ? 'entregado' : 'pendiente',
            'template_meta_name' => $template_meta_name,
            'media_type' => $media_type,
            'media_url' => $media_url,
            'ai_status' => $ai_status,
            // Hereda la marca del chat: si el último entrante fue simulado, todo lo que salga
            // en respuesta también es parte de la simulación. Vale para la respuesta del
            // agente y para cualquier otra cosa que se mande en ese chat, así que la fila
            // nunca miente sobre si el cliente recibió algo o no.
            'is_simulated' => $chat->last_inbound_simulated ? 1 : 0,
        ], $extra));
        } catch (\Throwable $e) {
            WhatsappErrorEventHelper::registrar([
                'chat_id'   => $chat->id,
                'type'      => WhatsappErrorEventHelper::TIPO_MENSAJE_NO_GUARDADO,
                'message'   => 'No se pudo guardar un mensaje saliente',
                'context'   => ['direction' => 'out', 'canal' => $source],
                'exception' => $e,
            ]);

            throw $e;
        }

        // 🔴 UNA PERSONA ESCRIBIÓ EN EL CHAT: el pedido o la consulta que el agente dejó marcados se dan
        // por atendidos (misión senal-pedidos-y-consultas-del-agente). Es el ÚNICO lugar por el que
        // pasa todo mensaje saliente, así que cubre texto, foto, audio, plantilla y comprobante a mano
        // sin que cada endpoint se acuerde. «Una persona» = hay un empleado que lo mandó
        // (`sent_by_user_id`) y el origen es manual o plantilla: NO la apagan el agente, el comprobante
        // automático ni el recordatorio de cobro (aunque lo dispare un empleado, no es contestarle al
        // cliente por su pedido). Va antes del `save()` y del broadcast para que el broadcast ya lleve
        // el chat limpio.
        //
        // 🔴 SOLO SI EL MENSAJE SALIÓ (`$wa_message_id` con valor). Los tres endpoints manuales guardan la fila
        // aunque Kapso falle (para que se vea marcada como no enviada): si ese intento fallido apagara la
        // señal, un pedido desaparecería del tablero y del menú con el cliente sin haber recibido nada.
        if (! is_null($sent_by_user_id) && in_array($source, ['manual', 'plantilla'], true) && trim((string) $wa_message_id) !== '') {
            $chat->clear_follow_up();
        }

        // 🔴 CUALQUIER SALIENTE GUARDADO TERMINA EL TURNO DEL AGENTE (misión whatsapp-progreso-modo-inicial): el
        // borrador que arma el agente, un envío manual, un medio, una plantilla, el comprobante, el recordatorio o la
        // sugerencia. Es coherente con lo que ya hace el job, que se abstiene cuando el último mensaje es saliente o
        // hay un borrador. Se limpia ANTES del `save()` y del broadcast para que el mismo evento que trae el mensaje
        // ya lleve `ai_progress = null` y la viñeta no parpadee entre «Armando la respuesta…» y el mensaje.
        //
        // La limpieza compara el token del chat en el mismo UPDATE: si ya entró un entrante más nuevo, su espera no se
        // toca.
        $chat->limpiar_progreso_ia((int) $chat->ai_schedule_token);

        $chat->last_message_at = now();
        $chat->save();

        self::broadcast_update($chat->user_id, $chat, $message);

        return $message;
    }

    /**
     * Procesa un evento de estado de entrega de Kapso/Meta (`whatsapp.message.sent`,
     * `.delivered`, `.read` o `.failed`): busca el mensaje por `wa_message_id` y avanza
     * `delivery_status` sin retroceder. En `failed` guarda el motivo de forma defensiva
     * (el payload de error puede traer cualquier subconjunto de code/title/message).
     *
     * @param  string  $event_type  Uno de los cuatro eventos de estado soportados.
     * @param  array  $payload  Payload completo del webhook.
     * @return void
     */
    public static function handle_delivery_status_event($event_type, array $payload)
    {
        $new_status = self::map_event_to_status($event_type);
        if (is_null($new_status)) {
            return;
        }

        $wa_message_id = self::extract_status_message_id($payload);
        if (empty($wa_message_id)) {
            Log::channel('daily')->warning('WhatsappChatHelper: evento de estado sin wa_message_id.', [
                'event' => $event_type,
            ]);
            return;
        }

        // 🔴 Sólo filas SALIENTES (misión whatsapp-coexistencia-ecos): desde que los entrantes guardan su wamid
        // (D17 cerrado), un evento de entrega no puede caer sobre la fila `in` de un mensaje del cliente.
        $message = WhatsappChatMessage::where('wa_message_id', $wa_message_id)
            ->where('direction', 'out')
            ->first();
        if (is_null($message)) {
            // Puede pasar si el mensaje se mandó desde otro canal, o si el estado llega
            // antes de que termine de persistirse la respuesta de send_text (orden de red).
            Log::channel('daily')->warning('WhatsappChatHelper: no se encontró mensaje para el estado recibido.', [
                'event' => $event_type,
                'wa_message_id' => $wa_message_id,
            ]);
            return;
        }

        $current_rank = self::$status_rank[$message->delivery_status] ?? 0;
        $new_rank = self::$status_rank[$new_status] ?? 0;
        if ($new_rank <= $current_rank) {
            // Nunca retroceder (ej: leido no vuelve a entregado; un failed tardío no pisa un entregado/leido ya confirmado).
            return;
        }

        // El estado de antes, para saber si un `delivered`/`read` viene a desmentir un `failed` (abajo).
        $estado_anterior = (string) $message->delivery_status;

        $message->delivery_status = $new_status;
        if ($new_status === 'fallido') {
            $message->send_error = self::extract_failure_reason($payload);
        }
        $message->save();

        // Errores de WhatsApp (misión errores-whatsapp-resumen): Meta aceptó el mensaje y después dijo que no lo entregó.
        // Sólo cuando la fila PASA a fallido (el rango de arriba ya descartó un `failed` repetido).
        if ($new_status === 'fallido') {
            WhatsappErrorEventHelper::registrar([
                'chat_id' => $message->whatsapp_chat_id,
                'type'    => WhatsappErrorEventHelper::TIPO_ENTREGA_FALLIDA,
                'message' => 'WhatsApp no entregó el mensaje' . (trim((string) $message->send_error) !== '' ? ': ' . $message->send_error : ''),
                'context' => ['direction' => 'out', 'event' => $event_type],
            ]);
        }

        /*
         * 🔴 UN WHATSAPP DEL ASISTENTE QUE META RECHAZÓ DESPUÉS DEL SÍ DEL DUEÑO (misión
         * asistente-arreglos-segunda-prueba, 19/10/2026). La fila trae la tarjeta que lo mandó
         * (`ai_message_action_id`, la escriben el comprobante, el recordatorio y la promo): se registra el
         * envío fallido para que el aviso vuelva al dueño. Solo cuando la fila PASA a fallido (el rango
         * de arriba ya descartó un `failed` repetido), y sin poder romper el webhook: el helper nunca lanza.
         */
        if ($new_status === 'fallido' && ! empty($message->ai_message_action_id)) {
            EnviosFallidosDelAsistenteHelper::registrar_whatsapp_rechazado($message);
        }

        /*
         * Y al revés (revisión del 19/10/2026): un `failed` que después Meta desmiente con un `delivered`
         * o un `read` (le gana en el rango) no era un fallo. Si el dueño todavía no recibió el aviso, se
         * neutraliza: no se le dice "no le llegó" sobre algo que el cliente recibió. Tampoco puede romper
         * el webhook.
         */
        if ($estado_anterior === 'fallido' && in_array($new_status, ['entregado', 'leido'], true) && ! empty($message->ai_message_action_id)) {
            EnviosFallidosDelAsistenteHelper::deshacer_whatsapp_rechazado($message);
        }

        $chat = WhatsappChat::find($message->whatsapp_chat_id);
        if (! is_null($chat)) {
            self::broadcast_update((int) $chat->user_id, $chat, $message);
        }
    }

    /**
     * Emite el broadcast `WhatsappChatUpdated` en el canal `whatsapp.{owner_id}`.
     * Nunca deja que un fallo del broadcast rompa el flujo (persistencia ya ocurrió).
     *
     * @param  int  $owner_id
     * @param  WhatsappChat  $chat
     * @param  WhatsappChatMessage|null  $message
     * @return void
     */
    public static function broadcast_update($owner_id, WhatsappChat $chat, $message = null)
    {
        try {
            event(new WhatsappChatUpdated((int) $owner_id, $chat, $message));
        } catch (\Throwable $e) {
            Log::channel('daily')->warning('WhatsappChatHelper: broadcast falló.', [
                'owner_id' => $owner_id,
                'chat_id' => $chat->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Busca, entre los clientes del owner con teléfono cargado, cuántos matchean el
     * teléfono entrante (últimos 10 dígitos). Devuelve el id solo si hay exactamente uno.
     *
     * @param  int  $user_id
     * @param  string  $phone  Ya normalizado (solo dígitos).
     * @return int|null
     */
    public static function find_unique_matching_client_id($user_id, $phone)
    {
        if ($phone === '') {
            return null;
        }

        $clients = Client::where('user_id', $user_id)
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->get(['id', 'phone']);

        $matching_ids = [];
        foreach ($clients as $client) {
            if (WhatsappPhoneHelper::matches($client->phone, $phone)) {
                $matching_ids[] = $client->id;
            }
        }

        return count($matching_ids) === 1 ? $matching_ids[0] : null;
    }

    /**
     * Extrae el nombre de contacto del payload de Kapso, si viene. Se revisan varias
     * rutas posibles porque no hay documentación cerrada del formato exacto (defensivo).
     *
     * @param  array  $payload
     * @return string|null
     */
    public static function extract_contact_name(array $payload)
    {
        $candidates = [
            isset($payload['contact']['name']) ? $payload['contact']['name'] : null,
            isset($payload['message']['contact']['name']) ? $payload['message']['contact']['name'] : null,
            isset($payload['conversation']['contact_name']) ? $payload['conversation']['contact_name'] : null,
            isset($payload['conversation']['contact']['name']) ? $payload['conversation']['contact']['name'] : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * Mapea el nombre del evento de webhook al valor de `delivery_status` de la tabla.
     *
     * @param  string  $event_type
     * @return string|null
     */
    private static function map_event_to_status($event_type)
    {
        switch ($event_type) {
            case 'whatsapp.message.sent':
                return 'enviado';
            case 'whatsapp.message.delivered':
                return 'entregado';
            case 'whatsapp.message.read':
                return 'leido';
            case 'whatsapp.message.failed':
                return 'fallido';
            default:
                return null;
        }
    }

    /**
     * Extrae el `wa_message_id` de un evento de estado. Se revisan varias rutas posibles
     * del payload (defensivo, formato no documentado de forma cerrada).
     *
     * @param  array  $payload
     * @return string|null
     */
    private static function extract_status_message_id(array $payload)
    {
        $candidates = [
            isset($payload['message']['id']) ? $payload['message']['id'] : null,
            isset($payload['message']['wa_message_id']) ? $payload['message']['wa_message_id'] : null,
            isset($payload['status']['id']) ? $payload['status']['id'] : null,
            isset($payload['status']['message_id']) ? $payload['status']['message_id'] : null,
            isset($payload['id']) ? $payload['id'] : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
            if (is_int($candidate)) {
                return (string) $candidate;
            }
        }

        return null;
    }

    /**
     * Arma el texto de `send_error` a partir del objeto de error del payload de `failed`,
     * uniendo código + título + detalle (cualquier subconjunto presente; nunca rompe si
     * falta alguno).
     *
     * @param  array  $payload
     * @return string|null
     */
    private static function extract_failure_reason(array $payload)
    {
        $error = null;
        if (isset($payload['message']['errors'][0]) && is_array($payload['message']['errors'][0])) {
            $error = $payload['message']['errors'][0];
        } elseif (isset($payload['errors'][0]) && is_array($payload['errors'][0])) {
            $error = $payload['errors'][0];
        } elseif (isset($payload['error']) && is_array($payload['error'])) {
            $error = $payload['error'];
        }

        if (is_null($error)) {
            return null;
        }

        $parts = [];
        if (! empty($error['code'])) {
            $parts[] = 'Código: '.$error['code'];
        }
        if (! empty($error['title'])) {
            $parts[] = $error['title'];
        }
        if (! empty($error['message'])) {
            $parts[] = $error['message'];
        } elseif (! empty($error['detail'])) {
            $parts[] = $error['detail'];
        }

        return $parts === [] ? null : implode(' — ', $parts);
    }
}
