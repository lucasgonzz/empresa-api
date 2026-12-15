<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\AgentesIaHelper;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\WhatsappBotConexionHelper;
use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Http\Controllers\Helpers\WhatsappCoexistenciaHelper;
use App\Http\Controllers\Helpers\WhatsappErrorEventHelper;
use App\Http\Controllers\Helpers\WhatsappPhoneHelper;
use App\Http\Controllers\Helpers\WhatsappReactionHelper;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Services\AgentObjectivePromptBuilder;
use App\Services\BusinessHoursReader;
use App\Services\WhatsappAgentScheduler;
use App\Services\WhatsappInboundMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class WhatsappBotController extends Controller
{
    /**
     * Eventos de estado de entrega que Kapso reenvía desde Meta para un mensaje ya
     * enviado por el bot o por el módulo (Prompt 02, grupo 137).
     *
     * @var array<int, string>
     */
    private const DELIVERY_STATUS_EVENTS = [
        'whatsapp.message.sent',
        'whatsapp.message.delivered',
        'whatsapp.message.read',
        'whatsapp.message.failed',
    ];

    /**
     * Webhook público que Kapso llama al recibir un mensaje de WhatsApp del cliente final,
     * o al reportar un cambio de estado de entrega de un mensaje ya enviado.
     * No requiere autenticación Sanctum (Kapso no manda un token Sanctum); la seguridad
     * la da la firma HMAC verificada en `verify_signature()`.
     *
     * Siempre devuelve 200 a Kapso (salvo firma inválida) para que no reintente indefinidamente;
     * cualquier error de procesamiento interno se loguea pero no cambia la respuesta HTTP.
     *
     * 🔴 Misión agentes-ia-extension-unica (22/10/2026): el bot de WhatsApp es de la extensión `agentes_ia`.
     * Acá NO hay sesión, así que el dueño se resuelve sin `Auth`: es el dueño de la configuración resuelta por
     * `phone_number_id` (`$config->user_id`, el mismo comercio para el que `process_inbound()` persiste el chat). En una
     * instancia normal es idéntico a `config('app.USER_ID')`; si la base fuera compartida, es el comercio
     * correcto y no el primero que aparezca. Sin la extensión se responde **200 sin procesar y sin encolar nada**
     * (Kapso reintenta ante cualquier otro código; un 403 o un 404 lo dejaría reintentando para siempre). La
     * firma inválida sigue contestando 401 como siempre: la extensión se mira DESPUÉS de autenticar a Kapso.
     *
     * 🔴 Misión whatsapp-canal-independiente (27/11/2026): `is_active` = el AGENTE contesta solo; el canal SIEMPRE recibe.
     * Con el agente apagado igual se persisten entrantes, estados, ecos y reacciones y se emite `WhatsappChatUpdated`;
     * no se agenda ni se manda nada de IA (lo frenan el scheduler y los jobs). La firma se exige siempre y un
     * `webhook_secret` vacío nunca autentica.
     */
    public function receive(Request $request): JsonResponse
    {
        // 🔴 La config se resuelve por `phone_number_id`, NUNCA por `is_active` (misión whatsapp-canal-independiente):
        // con el agente apagado el canal tiene que seguir recibiendo entrantes y estados de entrega. Quien frena al
        // agente es `WhatsappAgentScheduler`/`can_generate_ai()`, no esta puerta. Se decodifica acá sólo para leer
        // el número; la firma se valida sobre el cuerpo crudo antes de procesar nada.
        $payload_crudo = json_decode($request->getContent(), true);
        $config = WhatsappBotConexionHelper::config_del_webhook(is_array($payload_crudo) ? $payload_crudo : []);
        if (! $config) {
            return response()->json(['ok' => true], 200);
        }

        // Una fila sin secreto no puede autenticar a nadie (una firma calculada con clave vacía sería válida). Se
        // contesta 200 y no 401 para que Kapso no reintente para siempre (mismo criterio que el docblock de arriba).
        if (trim((string) $config->webhook_secret) === '') {
            Log::channel('daily')->warning('WhatsappBotController: conexión sin webhook_secret, se descarta el evento.');
            // Errores de WhatsApp (misión errores-whatsapp-resumen): el dueño se entera de que se están descartando sus mensajes.
            WhatsappErrorEventHelper::registrar([
                'user_id' => $config->user_id,
                'type'    => WhatsappErrorEventHelper::TIPO_CONEXION_WEBHOOK,
                'message' => 'La conexión no tiene clave de webhook: se descartan los mensajes',
            ]);

            return response()->json(['ok' => true], 200);
        }

        if (! $this->verify_signature($request, $config)) {
            Log::channel('daily')->warning('WhatsappBotController: firma inválida.', [
                'ip' => $request->ip(),
            ]);
            // Errores de WhatsApp (misión errores-whatsapp-resumen): una firma inválida sostenida suele ser una clave mal cargada.
            WhatsappErrorEventHelper::registrar([
                'user_id' => $config->user_id,
                'type'    => WhatsappErrorEventHelper::TIPO_CONEXION_WEBHOOK,
                'message' => 'Llegó un aviso de WhatsApp con firma inválida',
            ]);
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        // Sin `agentes_ia` el comercio no tiene el módulo de WhatsApp ni el bot: se descarta el evento (mensajes
        // entrantes y estados de entrega) sin persistir nada, sin agendar al agente y sin encolar jobs.
        if (! AgentesIaHelper::tiene_el_comercio_de($config->user_id)) {
            return response()->json(['ok' => true], 200);
        }

        $raw_body = $request->getContent();
        $payload  = json_decode($raw_body, true);
        if (! is_array($payload)) {
            return response()->json(['ok' => true], 200);
        }

        $event_type = $this->resolve_event_type($request, $payload);

        // Todo el procesamiento nuevo (persistencia, estados) va protegido: un error acá
        // nunca debe hacer perder el 200 hacia Kapso ni frenar el reintento de otros eventos.
        try {
            // 🔴 Coexistencia (misión whatsapp-coexistencia-ecos): se rutea por `message.kapso.origin` ANTES de todo
            // lo demás. `business_app` = eco de lo que el dueño escribió desde el celular; `history_sync` = historial
            // importado. Ninguno puede entrar como entrante nuevo: el agente contestaría mensajes viejos y una
            // reacción vieja valoraría una respuesta del agente. Sólo `received`/`sent`: los estados siguen su camino de siempre.
            $origin = isset($payload['message']['kapso']['origin']) ? strtolower(trim((string) $payload['message']['kapso']['origin'])) : '';
            $es_mensaje = in_array($event_type, ['whatsapp.message.received', 'whatsapp.message.sent'], true);

            if ($es_mensaje && $origin === 'business_app') {
                WhatsappCoexistenciaHelper::registrar_eco($config, $payload);
            } elseif ($es_mensaje && $origin === 'history_sync') {
                WhatsappCoexistenciaHelper::registrar_historial($config, $payload, $event_type);
            } elseif ($event_type === 'whatsapp.message.received') {
                $this->handle_message_received($config, $payload);
            } elseif (in_array($event_type, self::DELIVERY_STATUS_EVENTS, true)) {
                WhatsappChatHelper::handle_delivery_status_event($event_type, $payload);
            }
        } catch (\Throwable $e) {
            Log::channel('daily')->error('WhatsappBotController: excepción no controlada procesando el webhook.', [
                'event' => $event_type,
                'error' => $e->getMessage(),
            ]);

            // Errores de WhatsApp (misión errores-whatsapp-resumen): lo que ya registró un enganche más específico (a2: el
            // INSERT del entrante) no se duplica. Un entrante que explotó es un mensaje no guardado; cualquier otro evento,
            // un problema de conexión. Sólo agrega el registro: la respuesta sigue siendo 200.
            if (! WhatsappErrorEventHelper::fue_registrada($e)) {
                $es_entrante = $event_type === 'whatsapp.message.received';
                WhatsappErrorEventHelper::registrar([
                    'user_id'   => $config->user_id,
                    'type'      => $es_entrante ? WhatsappErrorEventHelper::TIPO_MENSAJE_NO_GUARDADO : WhatsappErrorEventHelper::TIPO_CONEXION_WEBHOOK,
                    'message'   => $es_entrante ? 'No se pudo guardar un mensaje entrante' : 'No se pudo procesar un aviso de WhatsApp',
                    'phone'     => $es_entrante && isset($payload['message']['from']) ? (string) $payload['message']['from'] : null,
                    'context'   => ['event' => $event_type, 'direction' => $es_entrante ? 'in' : null],
                    'exception' => $e,
                ]);
            }
        }

        return response()->json(['ok' => true], 200);
    }

    /**
     * Procesa un mensaje entrante del webhook: lo parsea y delega en `process_inbound()`.
     *
     * 🔴 EL CORTE POR CUERPO VACÍO MIRA TAMBIÉN SI HAY ADJUNTO, y ese "y" es la mitad del
     * arreglo de la misión whatsapp-sidebar-multimedia. Hasta acá el guard era
     * `body === ''  →  return`, así que una imagen SIN epígrafe moría en esta línea aunque
     * `parse_inbound_message()` la hubiera dejado pasar: son dos guards distintos y hay que
     * tocar los dos. El síntoma no era un error sino silencio — la foto no aparecía en la
     * conversación y, peor, no se abría la ventana de 24 h, así que el operador no le podía
     * contestar al cliente que le acababa de mandar una foto (D14).
     *
     * @param  WhatsappBotConfig  $config
     * @param  array  $payload  Payload completo del webhook.
     * @return void
     */
    private function handle_message_received(WhatsappBotConfig $config, array $payload): void
    {
        // 🔴 Misión asistente-reacciones-wa (22/11/2026): una reacción (👍 / 👎 / 😡 a una respuesta del agente) NO
        // es un mensaje. Se desvía acá, ANTES de parsear y de persistir: no crea entrante, no toca `last_inbound_at`
        // ni `unread_count` y no despierta al agente. Incluye el formato legado de Kapso (texto «Reacted with 👎 to
        // message wamid.…»), que sin este desvío se guardaba como mensaje del cliente y disparaba una respuesta.
        $reaction = WhatsappReactionHelper::extract_reaction($payload);
        if (! is_null($reaction)) {
            WhatsappReactionHelper::apply_to_agent_message($config, $reaction);

            return;
        }

        $parsed = $this->parse_inbound_message($payload);
        if ($parsed === null) {
            return;
        }

        $body  = trim((string) ($parsed['body'] ?? ''));
        $media = (isset($parsed['media']) && is_array($parsed['media'])) ? $parsed['media'] : null;

        // Solo se descarta cuando no hay NADA: ni texto ni adjunto.
        if ($body === '' && is_null($media)) {
            return;
        }

        $this->process_inbound($config, $parsed['from'], $body, $payload, false, $media);
    }

    /**
     * Persiste un mensaje entrante (chat + mensaje 'in') y programa la respuesta del agente.
     *
     * Es público y está extraído a propósito: lo usan el webhook real de Kapso y el endpoint
     * de simulación (`simulate_inbound`), y el punto de la simulación es justamente que
     * recorra EXACTAMENTE el mismo camino — misma ventana de 24 h, mismo debounce, mismo agente.
     *
     * 🔴 Acá ya NO se genera ni se envía la respuesta de IA. Hasta la misión whatsapp-agente,
     * este método llamaba a Anthropic y a Kapso de forma sincrónica adentro del request del
     * webhook: Kapso quedaba esperando varios segundos por una llamada a un tercero. Ahora eso
     * vive en `GenerateWhatsappAiReplyJob`, y `WhatsappAgentScheduler` decide si corre después
     * de la respuesta HTTP (demora 0) o diferido en la cola (demora configurada). No volver a
     * meterlo inline acá.
     *
     * @param  WhatsappBotConfig  $config  Config del dueño al que pertenece el chat.
     * @param  string  $from  Teléfono del cliente, sin normalizar.
     * @param  string  $body  Texto (o transcripción del audio) del mensaje entrante.
     * @param  array  $payload  Payload completo, para extraer el nombre de contacto.
     * @param  bool  $is_simulated  True solo cuando el mensaje vino de `simulate_inbound()`.
     *                              Es lo ÚNICO que diferencia los dos caminos: se propaga a la
     *                              fila del mensaje y al chat, y de ahí lo lee el freno de
     *                              `WhatsappBotSendService` para no salir a Kapso.
     * @param  array|null  $media  Descriptor del adjunto que armó `parse_inbound_message()`, o
     *                             null si el mensaje es de texto. Va ÚLTIMO y con default a
     *                             propósito: `simulate_inbound()` llama con cinco argumentos
     *                             posicionales y PHP 7.4 no tiene argumentos nombrados, así que
     *                             cualquier otra posición obligaría a tocar ese caller.
     * @param  WhatsappChatMessage|null  $stored_message  PARÁMETRO DE SALIDA: queda con el mensaje
     *                             que este llamado acaba de crear. Lo usa `simulate_inbound()`
     *                             para devolvérselo a la SPA, que lo agrega a la conversación
     *                             abierta sin depender del broadcast. Se propaga por referencia y
     *                             no se busca después con un `ORDER BY id DESC` porque eso tiene
     *                             una carrera real: si entra otro entrante del mismo chat en el
     *                             medio, se devuelve el equivocado, con 201 y sin ningún error a
     *                             la vista.
     * @return void
     */
    public function process_inbound(WhatsappBotConfig $config, $from, $body, array $payload, $is_simulated = false, $media = null, &$stored_message = null, ?WhatsappChat $test_chat = null): void
    {
        $user_id = (int) $config->user_id;

        Log::channel('daily')->info('WhatsappBotController: mensaje entrante.', [
            'from'      => $from,
            'type'      => isset($payload['message']['type']) ? strtolower((string) $payload['message']['type']) : 'text',
            'body'      => mb_substr((string) $body, 0, 120),
            'media'     => (isset($media['media_type']) ? (string) $media['media_type'] : null),
            'user_id'   => $user_id,
            'simulado'  => (bool) $is_simulated,
        ]);

        // Persiste el chat (con auto-vinculación de cliente si corresponde) y el mensaje 'in'.
        $chat = WhatsappChatHelper::store_inbound_message($user_id, $from, (string) $body, $payload, $config, (bool) $is_simulated, $media, $stored_message, $test_chat);

        // El scheduler aplica el debounce configurado: descarta lo que quedó pendiente de
        // confirmación, bumpea el token y encola el job que genera la respuesta.
        (new WhatsappAgentScheduler())->schedule_after_inbound($chat, $config);
    }

    /**
     * Devuelve la configuración del bot para el usuario autenticado.
     *
     * Solo el dueño. 🔴 Misión kapso-secretos-fuera-del-navegador (17/11/2026): el modelo NO serializa
     * `kapso_api_key` ni `webhook_secret` (`$hidden`); viajan solo los derivados `kapso_api_key_configurada`,
     * `webhook_secret_configurado` y `conexion_configurada`. Esos valores los carga el equipo de ComercioCity
     * por `admin-sync/whatsapp-bot/conexion`.
     */
    public function get_config(): JsonResponse
    {
        if (! $this->is_owner()) {
            return response()->json(['message' => 'Solo el dueño puede ver la configuración de WhatsApp.'], 403);
        }

        $config = WhatsappBotConfig::where('user_id', $this->userId())->first();
        return response()->json([
            'model'             => $config,
            'objective_context' => $this->objective_context(),
        ], 200);
    }

    /**
     * Los datos reales que usa el agente para cumplir un objetivo de la conversación (misión
     * objetivo-agente-whatsapp): el link de la tienda online, las sucursales con domicilio y si hay
     * horario de atención. Sale del MISMO armado que la capa del prompt
     * (`AgentObjectivePromptBuilder::contexto()`), así la pantalla de configuración le muestra al dueño
     * exactamente lo que el agente va a usar —y qué le falta cargar— en vez de una aproximación.
     *
     * Viaja en una clave aparte de `model` a propósito: es derivado (no se guarda) y opcional para la
     * SPA. Una SPA vieja no la lee; una SPA nueva contra una API vieja no la recibe y la pantalla se
     * arma sin la vista previa.
     *
     * @return array{tienda_online: string|null, sucursales: array<int, string>, hay_horario: bool}
     */
    private function objective_context(): array
    {
        $owner_id = (int) $this->userId();

        return (new AgentObjectivePromptBuilder())->contexto(
            $owner_id,
            User::find($owner_id),
            BusinessHoursReader::for_user_o_instancia($owner_id)
        );
    }

    /**
     * Crea o actualiza la configuración del bot para el usuario autenticado.
     *
     * 🔴 Misión kapso-secretos-fuera-del-navegador (17/11/2026): `kapso_api_key`, `webhook_secret` y
     * `phone_number_id` ya NO los escribe el dueño: los provisiona el admin por
     * `admin-sync/whatsapp-bot/conexion`. Si el dueño manda una clave o un secreto con valor, o un
     * `phone_number_id` distinto del guardado, se contesta 403 y NO se guarda nada del request; vacíos u
     * omitidos se ignoran (nunca se borra ni se persiste una máscara). `is_active` sí lo edita el dueño. Los campos de
     * configuración funcional del agente (agent_personality, agent_skills,
     * ai_enabled_default, auto_send_sale_pdf, ai_vision_enabled, chat_simulation_enabled,
     * derivar_cotizacion_envio, ai_promos_search_enabled, agent_objective, agent_objective_detail, shipping_rule, sales_rule; grupo 137, Prompt 07, más las misiones
     * personalizacion-agente-whatsapp y objetivo-agente-whatsapp) se editan desde
     * la pantalla de Configuración del módulo WhatsApp, solo visible para el dueño. Ambas
     * pantallas pegan al mismo endpoint pero cada una manda solo sus propios campos: cada campo
     * se arma con `$request->has(...)` para no pisar con `null`/`false` lo que la otra
     * pantalla ya tiene guardado.
     */
    public function update_config(Request $request): JsonResponse
    {
        if (! $this->is_owner()) {
            return response()->json(['message' => 'Solo el dueño puede editar la configuración de WhatsApp.'], 403);
        }

        $config_previa = WhatsappBotConfig::where('user_id', $this->userId())->first();

        // Primero el TIPO de los tres campos técnicos: un array (`kapso_api_key[]=x`) llegaría al `trim((string) ...)` de
        // abajo y en PHP 7.4 eso es un 500 por "Array to string conversion" en vez de un 422. La regla es la misma que
        // la validación completa de más abajo; no guarda nada.
        $request->validate([
            'kapso_api_key'   => 'sometimes|nullable|string|max:191',
            'phone_number_id' => 'sometimes|nullable|string|max:191',
            'webhook_secret'  => 'sometimes|nullable|string|max:191',
        ]);

        // Credenciales: solo las carga el equipo de ComercioCity. Se corta ANTES de validar y de guardar
        // cualquier cosa, para que un request con una credencial no deje a medias el resto de los campos.
        foreach (['kapso_api_key', 'webhook_secret'] as $secreto) {
            if (trim((string) $request->input($secreto)) !== '') {
                return response()->json(['message' => WhatsappBotConexionHelper::MENSAJE_SOLO_COMERCIOCITY], 403);
            }
        }

        // El número se puede reenviar igual al guardado (una SPA vieja manda lo que leyó); uno distinto no.
        $numero_enviado  = trim((string) $request->input('phone_number_id'));
        $numero_guardado = is_null($config_previa) ? '' : trim((string) $config_previa->phone_number_id);

        if ($numero_enviado !== '' && $numero_enviado !== $numero_guardado) {
            return response()->json(['message' => WhatsappBotConexionHelper::MENSAJE_SOLO_COMERCIOCITY], 403);
        }

        // `sometimes` en todas las reglas es la clave de que las dos pantallas (ABM →
        // Integraciones y el modal del módulo) puedan seguir mandando payloads parciales sin
        // pisarse: si el campo no vino, no se valida ni se toca.
        $request->validate([
            // Credenciales: ya no se escriben desde acá (ver arriba); se aceptan vacías para no romper una SPA vieja.
            'kapso_api_key'            => 'sometimes|nullable|string|max:191',
            'phone_number_id'          => 'sometimes|nullable|string|max:191',
            'webhook_secret'           => 'sometimes|nullable|string|max:191',
            'is_active'                => 'sometimes|boolean',
            'agent_personality'        => 'sometimes|nullable|string|max:5000',
            'agent_personality_template' => 'sometimes|nullable|string|in:amigable,profesional,cordial',
            'ai_enabled_default'       => 'sometimes|boolean',
            // Modo con el que nacen las conversaciones NUEVAS (misión whatsapp-progreso-modo-inicial): lista cerrada,
            // o null = el comportamiento de siempre (`ai_enabled_default`, chat legacy).
            'ai_mode_default'          => 'sometimes|nullable|in:automatic,semi_automatic,manual',
            'auto_send_sale_pdf'       => 'sometimes|boolean',
            // Techos elegidos: 10 min para la espera de respuesta y 1 h para la de
            // confirmación. Más que eso y el problema real pasa a ser la ventana de 24 h de
            // Meta, no la espera.
            'ai_reply_delay_seconds'   => 'sometimes|integer|min:0|max:600',
            'ai_confirm_delay_seconds' => 'sometimes|integer|min:0|max:3600',
            // Si el agente mira las fotos que manda el cliente (misión whatsapp-sidebar-multimedia).
            'ai_vision_enabled'        => 'sometimes|boolean',
            // Habilidades del agente IA (rubro, vocabulario, qué preguntar), texto libre del
            // dueño (misión personalizacion-agente-whatsapp).
            'agent_skills'             => 'sometimes|nullable|string|max:5000',
            // Si el dueño habilitó el botón de simular mensajes del cliente en la conversación
            // y en la bandeja (misión personalizacion-agente-whatsapp, addendum Parte B).
            'chat_simulation_enabled'  => 'sometimes|boolean',
            // Si el agente deja de informar envíos y totales y los deriva al equipo (misión
            // truvari-envio-coherente v2). Apagado de fábrica.
            'derivar_cotizacion_envio' => 'sometimes|boolean',
            // Búsqueda estricta de mixes y promos de vinoteca (misión soporte-t190-m51). Apagada de fábrica.
            'ai_promos_search_enabled' => 'sometimes|boolean',
            // Objetivo de la conversación (misión objetivo-agente-whatsapp): una clave de la lista
            // cerrada, o null/'' para "sin objetivo". El detalle son indicaciones libres del dueño.
            'agent_objective'          => 'sometimes|nullable|string|in:' . implode(',', WhatsappBotConfig::OBJETIVOS),
            'agent_objective_detail'   => 'sometimes|nullable|string|max:1000',
            // Regla de envío del comercio (misión asistente-diario-20261128-envio): texto libre, el agente la copia tal cual.
            'shipping_rule'            => 'sometimes|nullable|string|max:2000',
            // Regla de venta del comercio (misión agente-regla-de-venta): texto libre, el sistema lo copia tal cual
            // cuando el cliente pregunta cómo se vende. Mismo patrón de validación que la regla de envío.
            'sales_rule'               => 'sometimes|nullable|string|max:2000',
        ]);

        // Se arranca vacío y se agrega cada campo solo si vino en el request.
        $data = [];

        // 🔴 Las credenciales NO entran a `$data`: nunca se persiste lo que manda el dueño (ni un vacío ni una máscara).
        if ($request->has('is_active')) {
            $data['is_active'] = (bool) $request->is_active;
        }

        // Personalidad del agente IA (texto libre definido por el dueño).
        if ($request->has('agent_personality')) {
            $data['agent_personality'] = $request->agent_personality;
        }
        if ($request->has('agent_personality_template')) {
            $data['agent_personality_template'] = $request->agent_personality_template ?: null;
        }

        // Si los chats nuevos nacen con la respuesta automática de IA prendida.
        if ($request->has('ai_enabled_default')) {
            $data['ai_enabled_default'] = (bool) $request->ai_enabled_default;
        }

        // Modo inicial de las conversaciones nuevas (misión whatsapp-progreso-modo-inicial). Sólo si la migración ya
        // corrió: sin la columna no se escribe nada (y el booleano de arriba sigue funcionando como siempre).
        if (Schema::hasColumn('whatsapp_bot_configs', 'ai_mode_default')) {
            $modo_inicial = $request->input('ai_mode_default');

            if ($request->has('ai_mode_default')) {
                // El campo explícito manda, aunque venga también `ai_enabled_default`. Con un modo elegido el booleano
                // viejo se sincroniza (true sólo en Automático) para que una versión anterior de la API lea algo
                // coherente: manual y semiautomático no responden solos. Con null sólo se limpia el modo y el
                // booleano no se toca.
                $data['ai_mode_default'] = $modo_inicial === '' ? null : $modo_inicial;

                if (! is_null($data['ai_mode_default'])) {
                    $data['ai_enabled_default'] = $data['ai_mode_default'] === WhatsappChat::MODE_AUTOMATIC;
                }
            } elseif (isset($data['ai_enabled_default']) && ! is_null($config_previa) && ! is_null($config_previa->ai_mode_default)
                && (bool) $config_previa->ai_enabled_default !== $data['ai_enabled_default']) {
                // Cliente legado (la SPA anterior) que manda SÓLO el booleano y lo CAMBIÓ: está eligiendo el
                // comportamiento de antes, así que se limpia el modo explícito. Si reenvía el mismo valor que ya
                // estaba guardado (guardó otro ajuste y el booleano viaja de relleno) el modo elegido se conserva.
                $data['ai_mode_default'] = null;
            }
        }

        // Si se envía el comprobante PDF de la venta automáticamente por WhatsApp.
        if ($request->has('auto_send_sale_pdf')) {
            $data['auto_send_sale_pdf'] = (bool) $request->auto_send_sale_pdf;
        }

        // Segundos que espera el agente antes de responder (agrupa mensajes seguidos del cliente).
        if ($request->has('ai_reply_delay_seconds')) {
            $data['ai_reply_delay_seconds'] = (int) $request->ai_reply_delay_seconds;
        }

        // Segundos que la respuesta generada espera confirmación humana antes de auto-enviarse.
        if ($request->has('ai_confirm_delay_seconds')) {
            $data['ai_confirm_delay_seconds'] = (int) $request->ai_confirm_delay_seconds;
        }

        // Si el agente interpreta las fotos que manda el cliente (apagado de fábrica: cada foto
        // que analiza tiene un costo extra de tokens de visión).
        //
        // 🔴 VA EN SU PROPIO `if ($request->has(...))`, COMO TODOS LOS DE ARRIBA, Y NO ADENTRO
        // DE UN BLOQUE COMPARTIDO CON LOS OTROS TOGGLES DEL AGENTE. Las dos pantallas de
        // configuración (Conexión y Agente) pegan a este mismo endpoint y cada una manda solo
        // sus campos: agrupar dos campos en un `has()` hace que la pantalla que manda uno le
        // escriba `false` al otro. El switch quedaría apagándose solo al guardar cualquier otra
        // cosa, sin ningún error a la vista.
        if ($request->has('ai_vision_enabled')) {
            $data['ai_vision_enabled'] = (bool) $request->ai_vision_enabled;
        }

        // Habilidades del agente IA (texto libre definido por el dueño: rubro, vocabulario,
        // qué preguntar). Mismo motivo que arriba: va en su propio `if`, nunca agrupado.
        if ($request->has('agent_skills')) {
            $data['agent_skills'] = $request->agent_skills;
        }

        // Si el botón de simular mensajes del cliente está habilitado (en la conversación y en
        // la bandeja). Apagado de fábrica: ver la migración que lo agrega.
        //
        // 🔴 MISMO MOTIVO QUE `ai_vision_enabled` ARRIBA: va en su propio `if`, nunca agrupado
        // con otro campo. Las dos pantallas de configuración pegan a este mismo endpoint.
        if ($request->has('chat_simulation_enabled')) {
            $data['chat_simulation_enabled'] = (bool) $request->chat_simulation_enabled;
        }

        // Derivar cotizaciones de envío y totales al equipo (misión truvari-envio-coherente v2). Su propio `if`,
        // por el mismo motivo que los de arriba: las pantallas que pegan a este endpoint no mandan este campo
        // y no tienen que pisarlo con `false`.
        if ($request->has('derivar_cotizacion_envio')) {
            $data['derivar_cotizacion_envio'] = (bool) $request->derivar_cotizacion_envio;
        }

        // Búsqueda estricta de promos (misión soporte-t190-m51). Su propio `if` (las otras pantallas no mandan el campo
        // y no tienen que pisarlo) y con guard de columna por si la API se despliega antes que la migración.
        if ($request->has('ai_promos_search_enabled')
            && Schema::hasColumn('whatsapp_bot_configs', 'ai_promos_search_enabled')) {
            $data['ai_promos_search_enabled'] = (bool) $request->ai_promos_search_enabled;
        }

        // Objetivo de la conversación (misión objetivo-agente-whatsapp). Cada uno en su propio `if`,
        // por el mismo motivo que todos los de arriba: la pantalla de Conexión pega a este endpoint sin
        // estos campos y no los puede pisar. '' se guarda como NULL: "sin objetivo" es una sola cosa en
        // la base, y NULL es lo que deja el prompt idéntico al de antes.
        if ($request->has('agent_objective')) {
            $objetivo = trim((string) $request->agent_objective);
            $data['agent_objective'] = $objetivo === '' ? null : $objetivo;
        }

        // Regla de envío: propio `has()` (la pantalla de Conexión no la manda y no se debe pisar). Vacío = sin regla.
        if ($request->has('shipping_rule')) {
            $regla_de_envio = trim((string) $request->shipping_rule);
            $data['shipping_rule'] = $regla_de_envio === '' ? null : $regla_de_envio;
        }

        // Regla de venta: propio `has()` (la pantalla de Conexión no la manda y no se debe pisar). Vacío = sin regla.
        if ($request->has('sales_rule')) {
            $regla_de_venta = trim((string) $request->sales_rule);
            $data['sales_rule'] = $regla_de_venta === '' ? null : $regla_de_venta;
        }

        if ($request->has('agent_objective_detail')) {
            $detalle = trim((string) $request->agent_objective_detail);
            $data['agent_objective_detail'] = $detalle === '' ? null : $detalle;
        }

        // 🔴 `envio_simulado` NO ESTÁ ACÁ, Y NO SE AGREGA (misión whatsapp-envio-simulado-demos,
        // 15/10/2026). Es el modo en que `WhatsappBotSendService` NO le habla a Kapso y da los
        // mensajes por enviados: existe para las instancias de demo, y en un negocio real es el
        // peor modo de falla de este módulo (comprobantes y recordatorios de cobro que la
        // pantalla muestra como enviados y nunca salen, sin ningún error). Por eso no hay campo en
        // el validate ni `$request->has()` para él: lo siembra `WhatsappDemoHelper` o se prende a
        // mano en la base. Hay un test que manda `envio_simulado` por este endpoint y exige que no
        // se escriba. Si una pantalla lo necesita algún día, es una decisión de Lucas, no un
        // campo más de este formulario.

        $user_id = $this->userId();

        // Guard de coherencia (compartido con la puerta del admin): el bot no se puede dejar activo sin
        // las tres credenciales finales. Como el dueño no las cambia, son las ya guardadas.
        $rechazo = WhatsappBotConexionHelper::error_de_activacion($config_previa, $data);

        if (! is_null($rechazo)) {
            return response()->json(['message' => $rechazo], 422);
        }

        // En el alta, el helper rellena con '' las tres columnas técnicas (NOT NULL sin default); solo
        // en el alta, para no pisar nunca lo ya guardado.
        $config = WhatsappBotConexionHelper::guardar((int) $user_id, $config_previa, $data);

        return response()->json([
            'model'             => $config,
            'objective_context' => $this->objective_context(),
        ], 200);
    }

    /**
     * Inyecta un mensaje entrante como si lo hubiera mandado el cliente por WhatsApp (misión
     * whatsapp-agente). Sirve para probar el agente de punta a punta sin depender de que
     * alguien escriba de verdad a un número de Kapso.
     *
     * Recorre EXACTAMENTE el mismo camino interno que el webhook real —persistencia del chat y
     * del mensaje, ventana de 24 h, agrupación con su demora, generación de la respuesta,
     * estado de confirmación y registro de tokens—, pero con dos diferencias que no son
     * cosméticas y que son todo el punto de este endpoint:
     *
     *  1. El mensaje queda marcado con `is_simulated = 1`, y el chat con
     *     `last_inbound_simulated = 1`. `direction = 'in'` y `source = 'cliente'` siguen
     *     siendo idénticos a los de un mensaje real a propósito (el flujo tiene que ser el
     *     mismo), así que sin esa marca el registro comercial quedaba falseado: un empleado
     *     leía mañana un mensaje que el cliente nunca escribió y no tenía cómo distinguirlo.
     *  2. La respuesta que genera el agente NUNCA sale hacia Kapso: la frena
     *     `WhatsappBotSendService::chat_en_simulacion()` (leer el comentario de ese método
     *     antes de tocar nada). Se persiste igual y se ve en la conversación, así que Lucas
     *     lee lo que el agente contestó sin que se le haya mandado nada a nadie.
     *
     * 🔴 La config se resuelve SIEMPRE por el usuario autenticado, nunca con el atajo
     * mono-tenant del webhook (`WhatsappBotConexionHelper::config_del_webhook()`). Eso es lo único que
     * impide que el dueño de una empresa inyecte mensajes en la cuenta de otra.
     *
     * La ruta lleva además un `throttle` propio y bajo (ver `routes/api.php`): cada llamada
     * gasta un embedding de OpenAI más una respuesta de Anthropic, y con el límite genérico
     * de 300/min eso eran 300 llamadas pagas por minuto sin techo.
     *
     * 🔴 Gateado también por `chat_simulation_enabled` (misión personalizacion-agente-whatsapp,
     * addendum Parte B), apagado de fábrica: sin este guard, el checkbox de la pantalla de
     * Configuración sería puramente cosmético y cualquiera con Postman podría simular igual
     * con el toggle "apagado".
     *
     * @param  Request  $request  Espera `phone` y `body`.
     * @return JsonResponse
     */
    public function simulate_inbound(Request $request): JsonResponse
    {
        if (! $this->is_owner()) {
            return response()->json(['message' => 'Solo el dueño puede simular mensajes entrantes.'], 403);
        }

        $request->validate([
            'phone' => 'required_without:chat_id|nullable|string|max:40',
            'chat_id' => 'nullable|integer',
            'body'  => 'required|string|max:2000',
        ]);

        $user_id = (int) $this->userId();

        $chat = null;
        if ($request->filled('chat_id')) {
            $chat = WhatsappChat::where('user_id', $user_id)->find($request->input('chat_id'));
            if (is_null($chat)) {
                return response()->json(['message' => 'Chat no encontrado.'], 404);
            }
        }

        $test_chat = $chat && $chat->is_test ? $chat : null;
        if ($test_chat && PruebaHelper::vencida_para($request->user())) {
            return response()->json(['message' => 'La prueba gratuita ya terminó.'], 403);
        }

        $config = $chat ? $chat->bot_config() : WhatsappBotConfig::where('user_id', $user_id)->first();
        if (is_null($config)) {
            return response()->json(['message' => 'Todavía no hay una configuración de WhatsApp para esta empresa.'], 422);
        }

        // El checkbox de la pantalla de Configuración solo esconde el botón: si el endpoint
        // igual aceptara la llamada, cualquiera con Postman podría simular con el toggle
        // "apagado". Este guard es lo que hace que el checkbox sea honesto.
        if (! $test_chat && ! $config->chat_simulation_enabled) {
            return response()->json([
                'message' => 'La simulación de mensajes está desactivada. Activala en Configuración del agente.',
            ], 422);
        }

        $phone = $chat ? $chat->phone : trim((string) $request->phone);
        if (! $test_chat && WhatsappPhoneHelper::normalize($phone) === '') {
            return response()->json(['message' => 'Teléfono inválido.'], 422);
        }
        $body  = trim((string) $request->body);

        if ($body === '') {
            return response()->json(['message' => 'El mensaje no puede estar vacío.'], 422);
        }

        // Payload mínimo con la misma forma que el de Kapso, para que `store_inbound_message`
        // reciba lo mismo que recibiría en un mensaje real.
        $payload = [
            'message' => [
                'from' => $phone,
                'type' => 'text',
                'text' => ['body' => $body],
            ],
        ];

        Log::channel('daily')->info('WhatsappBotController: mensaje entrante SIMULADO.', [
            'user_id'      => $user_id,
            'auth_user_id' => $this->userId(false),
            'phone'        => $phone,
            'body'         => mb_substr($body, 0, 120),
        ]);

        // Mismo camino que el webhook real: persiste el chat y el mensaje 'in', abre la
        // ventana de 24 h (store_inbound_message setea last_inbound_at = now()) y dispara el
        // agente con su debounce. El `true` final marca el mensaje y el chat como simulados:
        // es lo que hace que esa ventana forzada no se pueda usar para enviar de verdad.
        // `$mensaje` sale por referencia con la fila que este llamado acaba de crear. Se hace asi
        // y no buscandola despues con un `ORDER BY id DESC` porque eso tiene una carrera real: el
        // throttle del endpoint es de 10 por minuto, no de 1, y ademas puede entrar un webhook de
        // Kapso de verdad para el mismo chat en el medio. Ahi se le devolveria a la SPA un mensaje
        // que no es el que se simulo, con 201 y sin ningun error a la vista.
        $mensaje = null;
        $this->process_inbound($config, $phone, $body, $payload, true, null, $mensaje, $test_chat);

        return response()->json([
            'model'   => $mensaje ? $this->fullModel('WhatsappChat', $mensaje->whatsapp_chat_id) : null,
            'message' => $mensaje,
        ], 201);
    }

    /**
     * Verifica la firma HMAC-SHA256 del cuerpo del request contra el webhook_secret.
     */
    private function verify_signature(Request $request, WhatsappBotConfig $config): bool
    {
        // Defensa en profundidad: con secreto vacío `hash_hmac` igual calcula una firma «válida».
        if (trim((string) $config->webhook_secret) === '') {
            return false;
        }

        $signature = (string) ($request->header('X-Kapso-Signature') ?: $request->header('X-Webhook-Signature'));
        if ($signature === '') {
            return false;
        }

        $signature = str_replace('sha256=', '', $signature);
        $raw_body  = $request->getContent();
        $expected  = hash_hmac('sha256', $raw_body, (string) $config->webhook_secret);

        return hash_equals($expected, $signature);
    }

    /**
     * Resuelve el tipo de evento desde el header o el payload.
     */
    private function resolve_event_type(Request $request, array $payload): ?string
    {
        $header_event = $request->header('X-Webhook-Event');
        if ($header_event !== null && $header_event !== '') {
            return (string) $header_event;
        }

        if (isset($payload['event']) && is_string($payload['event'])) {
            return $payload['event'];
        }

        if (isset($payload['message']) && is_array($payload['message'])) {
            return 'whatsapp.message.received';
        }

        return null;
    }

    /**
     * Extrae from, type, body y el descriptor del adjunto del payload de Kapso.
     *
     * Tipos soportados: `text`, `audio`/`ptt`/`voice` e `image` (D15). `document`, `video` y
     * `sticker` siguen devolviendo `null` a propósito: cada tipo nuevo necesita además una
     * forma de dibujarse en la burbuja de la conversación, y el alcance de la misión son
     * audios e imágenes. Queda anotado como limitación conocida.
     *
     * ⚠️ Este es UNO de los dos guards que descartaban las imágenes. El otro es el corte por
     * cuerpo vacío de `handle_message_received()`: agregar `'image'` acá sin tocar aquél deja
     * pasar la foto con epígrafe y sigue perdiendo la foto sin epígrafe, que es el caso normal.
     *
     * @return array{from: string, type: string, body: string|null, media: array|null}|null
     */
    private function parse_inbound_message(array $payload): ?array
    {
        $message = $payload['message'] ?? null;
        if (! is_array($message)) {
            return null;
        }

        $from = $message['from'] ?? null;
        if (($from === null || $from === '') && isset($payload['conversation']['phone_number'])) {
            $from = $payload['conversation']['phone_number'];
        }

        if ($from === null || $from === '') {
            return null;
        }

        $raw_type = isset($message['type']) ? strtolower((string) $message['type']) : 'text';

        // Texto, nota de voz e imagen (D15).
        if (! in_array($raw_type, ['text', 'audio', 'ptt', 'voice', 'image'], true)) {
            return null;
        }

        // El descriptor del adjunto se resuelve ANTES del cuerpo porque el epígrafe de la
        // imagen sale de ahí: la clave del nodo donde vive el adjunto no siempre es el `type`
        // del mensaje (una nota de voz puede llegar como `type: ptt` con nodo `audio`), y esa
        // traducción vive en un solo lugar, adentro del servicio.
        $media = null;
        if ($raw_type !== 'text') {
            $media = (new WhatsappInboundMediaService())->extract_inbound_media($message, $raw_type);
        }

        $body = null;
        if ($raw_type === 'text') {
            $body = isset($message['text']['body']) ? trim((string) $message['text']['body']) : null;
        } elseif ($raw_type === 'image') {
            // Una imagen sin epígrafe NO tiene cuerpo, y antes eso alcanzaba para que el
            // mensaje se descartara entero. El literal la deja existir en la conversación y en
            // el historial que ve el agente ("llegó una foto"). La burbuja lo esconde cuando
            // hay miniatura, así que el operador no ve el relleno.
            $caption = (isset($media['caption'])) ? trim((string) $media['caption']) : '';
            $body = $caption !== '' ? $caption : '[Imagen recibida]';
        } else {
            // audio / ptt / voice: transcripción Kapso
            if (isset($message['kapso']['transcript']['text'])) {
                $transcript = trim((string) $message['kapso']['transcript']['text']);
                $body = $transcript !== '' ? $transcript : '[Audio sin transcripción]';
            } else {
                $body = '[Audio sin transcripción]';
            }
        }

        return [
            'from'  => (string) $from,
            'type'  => $raw_type,
            'body'  => $body,
            'media' => $media,
        ];
    }
}
