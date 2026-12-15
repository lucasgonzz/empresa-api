<?php

namespace App\Http\Controllers\Helpers;

use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Models\WhatsappErrorEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de errores del módulo de WhatsApp (misión errores-whatsapp-resumen).
 *
 * Origen: un cliente (Ferretotal) estuvo dos semanas sin guardar mensajes entrantes y nadie se enteró, porque
 * `WhatsappBotController::receive()` capturaba la excepción, la dejaba en el log y contestaba 200. Todo punto donde
 * WhatsApp falla en silencio llama ahora a `registrar()`, que deja (o suma a) una fila de `whatsapp_error_events`.
 * Esas filas alimentan el grupo «Errores» del Resumen de WhatsApp y la marca roja del menú.
 *
 * 🔴 `registrar()` NUNCA lanza. Se llama desde catch de flujos que ya estaban fallando (webhook, jobs, envíos): si
 * registrar el error rompiera, se perdería además el comportamiento que esos flujos tenían (devolver 200 a Kapso,
 * relanzar la excepción original, devolver null). Todo su cuerpo va en un try/catch que deja la falla propia en el log.
 *
 * Agrupación: una ráfaga de fallas del mismo dueño, tipo y teléfono dentro de `VENTANA_AGRUPACION_MINUTOS` es UNA fila
 * con `occurrences` en aumento (50 mensajes que no se guardan de un mismo chat no llenan la pantalla). Una fila
 * resuelta no se reabre: la ocurrencia siguiente abre una nueva.
 *
 * Saneo: el texto pasa por un filtro que oculta `api_key=`, `token:`, `secret`, `authorization` y `password`, y
 * `context` sólo admite una lista blanca de claves escalares. Nunca se guardan claves de Kapso, secretos del webhook,
 * cuerpos de mensajes ni payloads.
 */
class WhatsappErrorEventHelper
{
    /** Mensajes que no se pudieron guardar en la base (entrantes o salientes). */
    const TIPO_MENSAJE_NO_GUARDADO = 'mensaje_no_guardado';

    /** Mensajes que no se pudieron enviar a Kapso/Meta. */
    const TIPO_ENVIO_FALLIDO = 'envio_fallido';

    /** Mensajes que Meta aceptó pero después informó como no entregados. */
    const TIPO_ENTREGA_FALLIDA = 'entrega_fallida';

    /** Respuestas del agente de IA que fallaron antes de poder enviarse. */
    const TIPO_AGENTE_FALLO = 'agente_fallo';

    /** Adjuntos de un entrante que no se pudieron descargar. */
    const TIPO_ADJUNTO_NO_DESCARGADO = 'adjunto_no_descargado';

    /** Problemas con la conexión o el webhook (sin clave, firma inválida, evento que explotó). */
    const TIPO_CONEXION_WEBHOOK = 'conexion_webhook';

    /**
     * Tipos válidos con su etiqueta en español. EL ORDEN ES CONTRATO: es el orden en que la SPA arma las tarjetas.
     *
     * @var array<string, string>
     */
    const TIPOS = [
        self::TIPO_MENSAJE_NO_GUARDADO   => 'Mensajes que no se guardaron',
        self::TIPO_ENVIO_FALLIDO         => 'Mensajes que no se pudieron enviar',
        self::TIPO_ENTREGA_FALLIDA       => 'Mensajes que WhatsApp no entregó',
        self::TIPO_AGENTE_FALLO          => 'Respuestas del agente que fallaron',
        self::TIPO_ADJUNTO_NO_DESCARGADO => 'Adjuntos que no se pudieron bajar',
        self::TIPO_CONEXION_WEBHOOK      => 'Problemas de conexión con WhatsApp',
    ];

    /** Ventana (en minutos) dentro de la cual una falla repetida se suma a la fila abierta en vez de abrir otra. */
    const VENTANA_AGRUPACION_MINUTOS = 10;

    /** Días que se conserva un error ya resuelto antes de que lo purgue `whatsapp:purgar-errores`. */
    const DIAS_RETENCION_RESUELTOS = 60;

    /** Tope de filas que devuelve `listar()`. */
    const TOPE_LISTA = 100;

    /** Largo máximo de la columna `message`. */
    const LARGO_MENSAJE = 255;

    /** Largo máximo de cada valor de texto guardado en `context`. */
    const LARGO_VALOR_CONTEXTO = 120;

    /** Cuántas excepciones ya registradas recuerda `fue_registrada()` (la más vieja se descarta). */
    const TOPE_EXCEPCIONES_RECORDADAS = 50;

    /** Segundos tras los cuales se vuelve a preguntar si la tabla existe cuando la última respuesta fue «no». */
    const SEGUNDOS_REINTENTO_TABLA = 60;

    /**
     * Únicas claves que se conservan de `context`. Todo lo demás (claves, secretos, cuerpos, payloads) se descarta.
     *
     * @var array<int, string>
     */
    const CLAVES_DE_CONTEXTO = ['direction', 'event', 'canal', 'status', 'motivo', 'wamid_length', 'job', 'http_status'];

    /**
     * Excepciones ya registradas, indexadas por su hash de objeto. Se guarda el objeto (no sólo el hash) para que el
     * hash no se reutilice con otra excepción mientras la entrada siga viva.
     *
     * @var array<string, \Throwable>
     */
    protected static $excepciones_registradas = [];

    /**
     * Resultado cacheado de «¿existe la tabla?»: [bool, momento en que se midió]. Null = todavía no se midió.
     *
     * @var array|null
     */
    protected static $tabla_disponible_cache = null;

    /**
     * Etiqueta en español de un tipo; el tipo mismo si no se conoce.
     *
     * @param  string  $type
     * @return string
     */
    public static function etiqueta_del_tipo($type)
    {
        return isset(self::TIPOS[$type]) ? self::TIPOS[$type] : (string) $type;
    }

    /**
     * ¿Existe la tabla `whatsapp_error_events`? El código puede llegar antes que la migración; en ese caso el registro
     * no hace nada. Un «sí» se cachea para siempre; un «no» se vuelve a preguntar cada `SEGUNDOS_REINTENTO_TABLA`, así
     * un worker de larga vida empieza a registrar apenas se migra.
     *
     * @return bool
     */
    public static function tabla_disponible()
    {
        $cache = self::$tabla_disponible_cache;

        if (! is_null($cache) && ($cache[0] === true || (time() - $cache[1]) < self::SEGUNDOS_REINTENTO_TABLA)) {
            return $cache[0];
        }

        try {
            $existe = Schema::hasTable('whatsapp_error_events');
        } catch (\Throwable $e) {
            $existe = false;
        }

        self::$tabla_disponible_cache = [$existe, time()];

        return $existe;
    }

    /**
     * Registra (o suma a la fila abierta) un error de WhatsApp. NUNCA lanza.
     *
     * Claves de `$datos`:
     *  - `type` (obligatoria): uno de `TIPOS`; otro valor no se registra.
     *  - `message`: texto en español de qué pasó. Si viene `exception`, se le agrega `': '` + el texto de la excepción.
     *  - `user_id` | `chat_id` | `message_id`: de dónde sale el dueño (en ese orden; el chat y el mensaje lo resuelven).
     *  - `phone`: teléfono del contacto (se normaliza a dígitos; si no hay chat se lo busca por dueño y teléfono).
     *  - `context`: array; sólo sobreviven las claves de `CLAVES_DE_CONTEXTO`.
     *  - `exception`: `\Throwable` opcional; queda marcada para `fue_registrada()`.
     *
     * @param  array  $datos
     * @return void
     */
    public static function registrar(array $datos)
    {
        try {
            // Se marca ANTES de intentar: aunque guardar la fila falle, el catch general del webhook no debe reintentarlo.
            if (isset($datos['exception']) && $datos['exception'] instanceof \Throwable) {
                self::recordar_excepcion($datos['exception']);
            }

            if (! self::tabla_disponible()) {
                return;
            }

            $type = isset($datos['type']) ? (string) $datos['type'] : '';
            if (! isset(self::TIPOS[$type])) {
                Log::channel('daily')->warning('WhatsappErrorEventHelper: tipo de error desconocido, no se registra.', ['type' => $type]);

                return;
            }

            $chat_id = isset($datos['chat_id']) ? (int) $datos['chat_id'] : 0;
            $user_id = isset($datos['user_id']) ? (int) $datos['user_id'] : 0;

            // Dueño: el dado, o el del chat, o el del chat del mensaje.
            if (! $user_id && ! $chat_id && ! empty($datos['message_id'])) {
                $mensaje = WhatsappChatMessage::find((int) $datos['message_id']);
                $chat_id = $mensaje ? (int) $mensaje->whatsapp_chat_id : 0;
            }
            $chat = $chat_id ? WhatsappChat::find($chat_id) : null;
            if (! $user_id && $chat) {
                $user_id = (int) $chat->user_id;
            }
            if (! $user_id) {
                Log::channel('daily')->warning('WhatsappErrorEventHelper: no se pudo resolver el dueño del error, no se registra.', ['type' => $type]);

                return;
            }

            // Teléfono sólo con dígitos; si no vino, el del chat. Con teléfono y sin chat, se busca el chat del dueño.
            $phone = isset($datos['phone']) ? WhatsappPhoneHelper::normalize($datos['phone']) : '';
            if ($phone === '' && $chat) {
                $phone = WhatsappPhoneHelper::normalize($chat->phone);
            }
            $phone = $phone === '' ? null : mb_substr($phone, 0, 30);
            if (! $chat && $phone) {
                $chat = WhatsappChat::where('user_id', $user_id)->where('phone', $phone)->first();
            }

            $message = self::armar_mensaje(
                isset($datos['message']) ? (string) $datos['message'] : '',
                isset($datos['exception']) && $datos['exception'] instanceof \Throwable ? $datos['exception'] : null
            );
            $context = self::sanear_contexto(isset($datos['context']) && is_array($datos['context']) ? $datos['context'] : []);
            $ahora = now();

            // Fila abierta del mismo problema dentro de la ventana: se le suma la ocurrencia.
            $abierta = WhatsappErrorEvent::where('user_id', $user_id)
                ->where('type', $type)
                ->whereNull('resolved_at')
                ->where('last_occurred_at', '>=', $ahora->copy()->subMinutes(self::VENTANA_AGRUPACION_MINUTOS));
            if (is_null($phone)) {
                $abierta->whereNull('phone');
            } else {
                $abierta->where('phone', $phone);
            }
            $fila = $abierta->orderBy('id', 'desc')->first();

            if ($fila) {
                $fila->occurrences = ((int) $fila->occurrences) + 1;
                $fila->last_occurred_at = $ahora;
                $fila->message = $message;
                // Si el problema sigue pasando, vuelve a «sin ver»: el número rojo se tiene que volver a encender.
                $fila->seen_at = null;
                if (is_null($fila->whatsapp_chat_id) && $chat) {
                    $fila->whatsapp_chat_id = $chat->id;
                }
                if (! empty($context)) {
                    $fila->context = $context;
                }
                $fila->save();

                return;
            }

            WhatsappErrorEvent::create([
                'user_id'           => $user_id,
                'type'              => $type,
                'message'           => $message,
                'whatsapp_chat_id'  => $chat ? $chat->id : null,
                'phone'             => $phone,
                'context'           => empty($context) ? null : $context,
                'occurrences'       => 1,
                'first_occurred_at' => $ahora,
                'last_occurred_at'  => $ahora,
            ]);
        } catch (\Throwable $e) {
            // Registrar un error nunca puede romper al que lo llama: la falla del registro va sólo al log.
            try {
                Log::channel('daily')->error('WhatsappErrorEventHelper: no se pudo registrar el error de WhatsApp.', [
                    'type'  => isset($datos['type']) ? $datos['type'] : null,
                    'error' => $e->getMessage(),
                ]);
            } catch (\Throwable $ignorado) {
                // Ni el log respondió: no hay nada más que hacer.
            }
        }
    }

    /**
     * ¿Esta excepción ya la registró un enganche más específico? Lo usa el catch general del webhook para no duplicar
     * lo que ya registró `store_inbound_message()`. La marca se vacía al consultarla.
     *
     * @param  \Throwable  $e
     * @return bool
     */
    public static function fue_registrada(\Throwable $e)
    {
        $hash = spl_object_hash($e);

        if (isset(self::$excepciones_registradas[$hash])) {
            unset(self::$excepciones_registradas[$hash]);

            return true;
        }

        return false;
    }

    /**
     * Resumen para el tablero de WhatsApp: cuántos errores hay sin ver y por tipo (sólo tipos con pendientes, en el
     * orden fijo). Si la tabla todavía no existe o la consulta falla devuelve «no disponible» en vez de romper el
     * resumen que la pantalla pide en cada carga.
     *
     * @param  int  $owner_id
     * @return array{errores_disponible: bool, errores_sin_ver: int, errores_por_tipo: array}
     */
    public static function resumen($owner_id)
    {
        $vacio = ['errores_disponible' => false, 'errores_sin_ver' => 0, 'errores_por_tipo' => []];

        try {
            if (! self::tabla_disponible()) {
                return $vacio;
            }

            $filas = WhatsappErrorEvent::where('user_id', $owner_id)
                ->whereNull('resolved_at')
                ->selectRaw('type, COUNT(*) as sin_resolver, SUM(CASE WHEN seen_at IS NULL THEN 1 ELSE 0 END) as sin_ver')
                ->groupBy('type')
                ->get()
                ->keyBy('type');

            $por_tipo = [];
            $sin_ver_total = 0;
            foreach (self::TIPOS as $type => $label) {
                if (! isset($filas[$type]) || (int) $filas[$type]->sin_resolver <= 0) {
                    continue;
                }
                $sin_ver = (int) $filas[$type]->sin_ver;
                $sin_ver_total += $sin_ver;
                $por_tipo[] = [
                    'type'         => $type,
                    'label'        => $label,
                    'sin_ver'      => $sin_ver,
                    'sin_resolver' => (int) $filas[$type]->sin_resolver,
                ];
            }

            return ['errores_disponible' => true, 'errores_sin_ver' => $sin_ver_total, 'errores_por_tipo' => $por_tipo];
        } catch (\Throwable $e) {
            Log::channel('daily')->warning('WhatsappErrorEventHelper: no se pudo armar el resumen de errores.', ['error' => $e->getMessage()]);

            return $vacio;
        }
    }

    /**
     * Lista de errores del dueño, el último primero, con el chat vinculado.
     *
     * @param  int          $owner_id
     * @param  string|null  $type                Un tipo, o null para todos.
     * @param  bool         $incluir_resueltos   Con false (por defecto) sólo los pendientes.
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public static function listar($owner_id, $type = null, $incluir_resueltos = false)
    {
        $consulta = WhatsappErrorEvent::where('user_id', $owner_id);

        if (! empty($type)) {
            $consulta->where('type', $type);
        }
        if (! $incluir_resueltos) {
            $consulta->whereNull('resolved_at');
        }

        return $consulta->orderBy('last_occurred_at', 'desc')->orderBy('id', 'desc')->limit(self::TOPE_LISTA)->withAll()->get();
    }

    /**
     * Marca como vistos los errores del dueño que todavía no lo estaban, elegidos por ids y/o por tipo. Sin ids ni
     * tipo no toca nada. Nunca alcanza filas de otro dueño.
     *
     * @param  int          $owner_id
     * @param  array|null   $ids
     * @param  string|null  $type
     * @return int  Cantidad de filas marcadas.
     */
    public static function marcar_vistos($owner_id, $ids = null, $type = null)
    {
        $consulta = self::seleccion($owner_id, $ids, $type);
        if (is_null($consulta)) {
            return 0;
        }

        return (int) $consulta->whereNull('seen_at')->update(['seen_at' => now()]);
    }

    /**
     * Resuelve los errores pendientes del dueño elegidos por ids y/o por tipo: les pone `resolved_at`, quién lo
     * resolvió, y los da por vistos si no lo estaban. Nunca alcanza filas de otro dueño.
     *
     * @param  int          $owner_id
     * @param  array|null   $ids
     * @param  string|null  $type
     * @param  int|null     $actor_id  Usuario que resuelve.
     * @return int  Cantidad de filas resueltas.
     */
    public static function resolver($owner_id, $ids = null, $type = null, $actor_id = null)
    {
        $consulta = self::seleccion($owner_id, $ids, $type);
        if (is_null($consulta)) {
            return 0;
        }

        $consulta->whereNull('resolved_at');

        // Primero se completa `seen_at` de los que no lo tenían, después se los resuelve.
        (clone $consulta)->whereNull('seen_at')->update(['seen_at' => now()]);

        return (int) $consulta->update([
            'resolved_at'         => now(),
            'resolved_by_user_id' => $actor_id,
        ]);
    }

    /**
     * Borra los errores del dueño resueltos hace más de `$dias` días (los pendientes no vencen nunca).
     *
     * @param  int  $owner_id
     * @param  int  $dias
     * @return int  Cantidad de filas borradas.
     */
    public static function purgar_resueltos($owner_id, $dias = self::DIAS_RETENCION_RESUELTOS)
    {
        return (int) WhatsappErrorEvent::where('user_id', $owner_id)
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '<', now()->subDays((int) $dias))
            ->delete();
    }

    /**
     * Consulta base de `marcar_vistos()` / `resolver()`: siempre del dueño, filtrada por ids y/o tipo. Null si no se
     * pidió ninguna selección (no se marca «todo» por accidente).
     *
     * @param  int          $owner_id
     * @param  array|null   $ids
     * @param  string|null  $type
     * @return \Illuminate\Database\Eloquent\Builder|null
     */
    protected static function seleccion($owner_id, $ids, $type)
    {
        $ids = is_array($ids) ? array_values(array_filter(array_map('intval', $ids))) : [];
        $type = is_string($type) ? trim($type) : '';

        if (empty($ids) && $type === '') {
            return null;
        }

        $consulta = WhatsappErrorEvent::where('user_id', $owner_id);
        if (! empty($ids)) {
            $consulta->whereIn('id', $ids);
        }
        if ($type !== '') {
            $consulta->where('type', $type);
        }

        return $consulta;
    }

    /**
     * Texto final de la columna `message`: el texto en español + `': '` + la excepción, sin secretos y cortado a 255.
     * Se oculta ANTES de cortar para que el corte no deje un secreto a medias.
     *
     * @param  string           $texto
     * @param  \Throwable|null  $exception
     * @return string
     */
    protected static function armar_mensaje($texto, $exception = null)
    {
        $completo = trim($texto);
        if ($exception) {
            $completo = ($completo === '' ? '' : $completo . ': ') . $exception->getMessage();
        }
        if ($completo === '') {
            $completo = 'Falla sin detalle';
        }

        return mb_substr(self::ocultar_secretos($completo), 0, self::LARGO_MENSAJE);
    }

    /**
     * Reemplaza por `[oculto]` el valor que sigue a `api_key`, `token`, `secret`, `authorization` o `password`
     * (con `:` o `=`, y un `Bearer` opcional en el medio).
     *
     * @param  string  $texto
     * @return string
     */
    protected static function ocultar_secretos($texto)
    {
        $limpio = preg_replace('/(api[_-]?key|token|secret|authorization|password)\s*[:=]\s*(?:Bearer\s+)?\S+/i', '$1=[oculto]', $texto);

        return is_null($limpio) ? '' : $limpio;
    }

    /**
     * Deja en `context` sólo las claves de la lista blanca, con valores escalares (los de texto sin secretos y
     * cortados a 120). Un valor no escalar se descarta.
     *
     * @param  array  $context
     * @return array
     */
    protected static function sanear_contexto(array $context)
    {
        $limpio = [];

        foreach (self::CLAVES_DE_CONTEXTO as $clave) {
            if (! array_key_exists($clave, $context) || ! is_scalar($context[$clave])) {
                continue;
            }
            $valor = $context[$clave];
            if (is_string($valor)) {
                $valor = mb_substr(self::ocultar_secretos($valor), 0, self::LARGO_VALOR_CONTEXTO);
            }
            $limpio[$clave] = $valor;
        }

        return $limpio;
    }

    /**
     * Recuerda una excepción ya registrada para `fue_registrada()`. Con más de `TOPE_EXCEPCIONES_RECORDADAS` se
     * descarta la más vieja, así un worker de larga vida no acumula.
     *
     * @param  \Throwable  $e
     * @return void
     */
    protected static function recordar_excepcion(\Throwable $e)
    {
        self::$excepciones_registradas[spl_object_hash($e)] = $e;

        while (count(self::$excepciones_registradas) > self::TOPE_EXCEPCIONES_RECORDADAS) {
            reset(self::$excepciones_registradas);
            unset(self::$excepciones_registradas[key(self::$excepciones_registradas)]);
        }
    }
}
