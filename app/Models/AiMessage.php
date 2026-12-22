<?php

namespace App\Models;

use App\Exceptions\AsistenteIaException;
use App\Http\Controllers\Helpers\asistente_ia\AccesoDelEmpleadoAlAgenteHelper;
use App\Http\Controllers\Helpers\asistente_ia\AdjuntosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ArchivosAdjuntosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\AudioDelMensajeIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\AvisosDeTurnosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\BloquesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ColumnasDeLaAppIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\FotosDelMensajeIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\MencionesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ProgresoIaHelper;
use Illuminate\Database\Eloquent\Model;

/**
 * Mensaje de una conversación del asistente de IA.
 *
 * rol: 'user' (lo escribió la persona) | 'assistant' (lo generó la IA).
 *
 * estado (relevante para rol 'assistant'):
 * - 'listo': tiene `contenido` definitivo.
 * - 'pendiente': el job de respuesta todavía no terminó; `contenido` es null
 *   y la SPA muestra el indicador de "pensando".
 * - 'error': la generación falló. `contenido` lleva un texto amigable que el
 *   usuario SÍ ve en la conversación y `error_mensaje` el detalle técnico.
 *
 * Los mensajes 'user' nacen directamente 'listo'.
 *
 * `acciones_habilitadas` (misión asistente-ia-acciones): true si el assistant
 * se generó con las herramientas de carga (la SPA nueva manda `acciones: true`
 * en el POST). Sin el flag, la respuesta es de solo lectura como siempre.
 *
 * `menciones` (misión agente-ia-mano-derecha): los clientes y artículos que la
 * respuesta nombró, con el literal exacto con que los nombró, para que la SPA
 * los pinte clickeables. Ver MencionesIaHelper.
 *
 * `adjuntos` (misión asistente-omnisciente): las imágenes que la respuesta lleva
 * colgadas —hoy, las fotos de los artículos que el dueño pidió ver—, para que la
 * SPA las pinte debajo del texto y el admin las mande por WhatsApp. Ver
 * AdjuntosIaHelper. Solo los mensajes del asistente las tienen con contenido.
 *
 * `canal` (misión asistente-por-whatsapp): 'sistema' (el panel del chat, el
 * default de la columna y lo que era todo hasta hoy) | 'whatsapp' (el dueño
 * escribiendo al número de ComercioCity, empujado por el admin). El canal
 * cambia el prompt y qué herramientas se declaran: en WhatsApp no hay tarjeta
 * que tocar, así que la confirmación es por texto (confirmar_carga_pendiente).
 * `whatsapp_message_id` guarda el wamid del entrante que originó el turno. Va en
 * las DOS filas del turno (el 'user' y el 'assistant') y es lo que vuelve
 * idempotente el reintento del admin: si ese wamid ya entró, se devuelven los
 * ids de la primera vez en vez de crear un segundo turno y mandarle al dueño dos
 * veces la misma respuesta.
 * Misión asistente-mcp (22/9/2026): tercer canal, 'mcp' — la tool la pidió un cliente
 * MCP externo (Claude Desktop, Claude Code, la API de Anthropic) conectado al servidor
 * MCP de este API con un token. Es un canal SIN BOTONES, igual que WhatsApp: la
 * confirmación de una carga es por texto (confirmar_carga_pendiente), y por eso las
 * guardas de canal miran confirma_por_texto() y no es_de_whatsapp(). Lo que sí es
 * exclusivo de WhatsApp (fotos, prompt del canal) sigue preguntando por es_de_whatsapp().
 *
 * `tipo`: 'texto' | 'audio' | 'imagen' — con qué lo mandó la persona. Un audio
 * llega ya transcripto por Kapso; el que llega SIN transcribir se contesta de
 * forma determinista y sin salir a la IA (ver AdminSync\AsistenteController).
 *
 * `imagenes` (misión asistente-capacidades-y-hilos, P5): las fotos que mandó el
 * DUEÑO —al revés que `adjuntos`, que son las que manda el asistente—, con el
 * recorte `{id, orden, url}` y siempre como lista. Lo inyecta toArray(); ver el
 * 🔴 de ese método por qué no va en $appends como las otras dos.
 *
 * Misión app-ia-y-memoria (29/10/2026): cuarto canal, 'app' — la app «ComercioCity IA»
 * (ia.comerciocity.com), con un token `ia-app`. Se comporta como 'sistema' (hay tarjetas con botón:
 * NO confirma por texto) salvo el formato del prompt y las herramientas de bloques. Suma:
 *   - `modelo_pedido` (en el assistant): `rapido` | `pensamiento` para ESE turno, o null.
 *   - `audio` (json, en el user): la nota de voz; hacia afuera `{url, duracion_seg, transcripcion}`.
 *   - `archivos` (json, en el user): PDF/Excel/CSV con su texto; hacia afuera `[{orden, nombre, tipo, tamano, url}]`.
 * Los dos últimos tienen datos internos (la ruta del disco, el texto extraído) y salen recortados por
 * toArray(), igual que `imagenes`.
 *   - `bloques` (json, en el assistant): los gráficos, tablas e imágenes generadas que la app dibuja
 *     debajo del texto (BloquesIaHelper). Se guarda normalizado; null si no hay.
 *   - `progreso` (string, en el assistant): mientras está 'pendiente', qué está haciendo el loop
 *     («Buscando las ventas…»). Vuelve a null al terminar (ProgresoIaHelper).
 */
class AiMessage extends Model
{
    /** Canal de un mensaje escrito desde el panel del chat del sistema (default de la columna). */
    const CANAL_SISTEMA = 'sistema';

    /** Canal de un mensaje que entró por WhatsApp, empujado por el admin. */
    const CANAL_WHATSAPP = 'whatsapp';

    /** Canal de un mensaje que entró por el servidor MCP (misión asistente-mcp): un cliente MCP externo con token. */
    const CANAL_MCP = 'mcp';

    /** Canal de un mensaje que entró por la app «ComercioCity IA» (misión app-ia-y-memoria): un token `ia-app`. */
    const CANAL_APP = 'app';

    /**
     * Los canales donde NO hay tarjeta que tocar y una carga se confirma por texto (WhatsApp y
     * MCP). El panel del chat ('sistema') no está: ahí la confirmación es el botón, y una IA que
     * pueda confirmar sola lo que propuso le sacaría la decisión a la persona.
     */
    const CANALES_QUE_CONFIRMAN_POR_TEXTO = [self::CANAL_WHATSAPP, self::CANAL_MCP];

    /** Con qué lo mandó la persona. 'texto' es el default de la columna y lo único que hay en la pantalla. */
    const TIPO_TEXTO = 'texto';

    const TIPO_AUDIO = 'audio';

    const TIPO_IMAGEN = 'imagen';

    /**
     * El mensaje sintético que arma una tarea programada del asistente al despertarse (misión
     * agente-tareas-programadas): no lo escribió el dueño, lo disparó el reloj. El turno que lo responde es
     * desatendido (sin cargas ni memoria). Cabe en string(20).
     */
    const TIPO_TAREA_PROGRAMADA = 'tarea_programada';

    protected $guarded = [];

    // Contexto estructurado del agente; no forma parte de las burbujas ni del contrato público.
    protected $hidden = ['busquedas_de_productos', 'renglones_resueltos', 'prueba_mensaje_id', 'entrega_whatsapp_token', 'entrega_whatsapp_hasta'];

    /**
     * @var array<string,string>
     */
    protected $casts = [
        'entrega_whatsapp_hasta' => 'datetime',
        'acciones_habilitadas' => 'boolean',
        'busquedas_de_productos' => 'array',
        // Renglones del presupuesto en armado que ya se resolvieron (misión asistente-diario-20261205, U6).
        'renglones_resueltos' => 'array',
        'audio' => 'array',
        'archivos' => 'array',
        // Cuándo valoró el dueño la respuesta (misión agente-mejoras-uso-real).
        'valorado_at' => 'datetime',
        'respuesta_publicada_at' => 'datetime',
        'demora_respuesta_seg' => 'integer',
    ];

    /** Nombre del scope que oculta los turnos cortados por acceso u horario. */
    const SCOPE_CORTADOS = 'sin_cortados';

    /**
     * Una consulta que SÍ ve los turnos cortados. Sólo para lo que la persona ve en pantalla, el polling y la
     * idempotencia del admin, y el borrado. Para el agente, un turno cortado no existió.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function con_cortados()
    {
        return static::withoutGlobalScope(self::SCOPE_CORTADOS);
    }

    /**
     * La condición que deja afuera los turnos cortados. La usan el global scope y las subconsultas crudas sobre
     * `ai_messages`, que no pasan por el modelo. Conserva los `error_mensaje` en null.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    public static function excluir_cortados($query)
    {
        return $query->where(function ($visible) {
            $visible->whereNull('ai_messages.error_mensaje')
                ->orWhere('ai_messages.error_mensaje', '!=', AccesoDelEmpleadoAlAgenteHelper::MARCA);
        });
    }

    protected static function booted()
    {
        static::addGlobalScope(self::SCOPE_CORTADOS, function ($query) {
            self::excluir_cortados($query);
        });

        static::updating(function (AiMessage $message) {
            if ($message->rol !== 'assistant'
                || !$message->isDirty('estado') || $message->getOriginal('estado') !== 'pendiente'
                || !in_array($message->estado, ['listo', 'error'], true)
                || !ColumnasDeLaAppIaHelper::hay_columna('ai_messages', 'respuesta_publicada_at')) {
                return;
            }

            // En todos los canales la hora visible se toma cuando termina la respuesta.
            $publicada_at = now();
            $message->respuesta_publicada_at = $publicada_at;

            if ($message->canal !== self::CANAL_SISTEMA) {
                return;
            }

            // El mensaje del dueño que originó el turno, con el mismo criterio que usa el job.
            $pedido = static::where('ai_conversation_id', $message->ai_conversation_id)
                ->where('rol', 'user')
                ->where('id', '<', $message->id)
                ->latest('id')
                ->first(['created_at']);

            if ($pedido && $pedido->created_at
                && ColumnasDeLaAppIaHelper::hay_columna('ai_messages', 'demora_respuesta_seg')) {
                $message->demora_respuesta_seg = max(0, $publicada_at->timestamp - $pedido->created_at->timestamp);
            }
        });
    }

    /**
     * 🔴 `menciones` va en $appends ADEMÁS de ser una columna, y no es redundante: el
     * `assistant_message` que devuelve el POST es un modelo recién creado, y un modelo recién
     * creado SOLO tiene en $attributes lo que se le pasó al create(). Sin el append, la clave no
     * viajaba en ese tercero de los tres lugares —justo el que la SPA usa para pintar el globo
     * optimista— y el contrato dice "nunca ausente". Es el mismo problema que en este mismo módulo
     * resolvió el refresh() de AiConversationController::store(), acá resuelto sin una consulta de
     * más en el camino caliente del POST.
     *
     * `adjuntos` va por la misma razón y con el mismo contrato (§1 de asistente-omnisciente:
     * siempre lista, nunca null y nunca ausente).
     *
     * @var array<int, string>
     */
    protected $appends = ['menciones', 'adjuntos'];

    /**
     * Las menciones SIEMPRE como lista (contrato §1: si no hay va `[]`, nunca null y nunca
     * ausente, igual que `acciones`).
     *
     * 🔴 POR QUÉ UN ACCESSOR Y NO UN CAST NI UN ARMADO EN EL CONTROLLER. Un mensaje viaja por TRES
     * lugares —el índice paginado, show_message y el `assistant_message` del POST— y la SPA usa los
     * tres. Con el accessor, cualquier serialización de un AiMessage sale con `menciones`: no hay
     * una cuarta punta que se pueda olvidar mañana. Con el cast 'array' la columna en null saldría
     * como null, que es justo lo que el contrato prohíbe.
     *
     * ⚠️ Lee de $attributes y NO del argumento: por el append, Laravel llama a este accessor una
     * segunda vez con null (Model::attributesToArray()), y si se usara el argumento esa pasada
     * pisaría las menciones reales con [].
     *
     * @param  mixed  $valor  Ignorado a propósito (ver arriba).
     * @return array<int, array<string, mixed>>
     */
    public function getMencionesAttribute($valor = null)
    {
        $crudo = array_key_exists('menciones', $this->attributes) ? $this->attributes['menciones'] : null;

        return MencionesIaHelper::normalizar($crudo);
    }

    /**
     * Guarda las menciones como JSON. Una lista vacía se guarda como null: es lo mismo que "no
     * tiene" y deja la columna igual a la de todos los mensajes anteriores a la misión.
     *
     * @param  mixed  $valor
     * @return void
     */
    public function setMencionesAttribute($valor)
    {
        $menciones = MencionesIaHelper::normalizar($valor);

        $this->attributes['menciones'] = empty($menciones)
            ? null
            : json_encode($menciones, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Los adjuntos SIEMPRE como lista (misión asistente-omnisciente, contrato §1: si no hay va
     * `[]`, nunca null y nunca ausente), con la forma exacta que la SPA y el admin saben pintar.
     *
     * Misma disciplina que `menciones`, y por los mismos motivos: es un accessor y no un cast
     * porque un mensaje viaja por TRES lugares y con el accessor no hay una cuarta punta que se
     * pueda olvidar; y lee de $attributes y NO del argumento porque, por el append, Laravel lo
     * llama una segunda vez con null.
     *
     * @param  mixed  $valor  Ignorado a propósito (ver getMencionesAttribute).
     * @return array<int, array<string, mixed>>
     */
    public function getAdjuntosAttribute($valor = null)
    {
        $crudo = array_key_exists('adjuntos', $this->attributes) ? $this->attributes['adjuntos'] : null;

        return AdjuntosIaHelper::normalizar($crudo);
    }

    /**
     * Guarda los adjuntos como JSON, ya normalizados (lo que no cumple el contrato no entra a la
     * columna). Una lista vacía se guarda como null: es lo mismo que "no tiene" y deja la columna
     * igual a la de todos los mensajes anteriores a la misión.
     *
     * @param  mixed  $valor
     * @return void
     */
    public function setAdjuntosAttribute($valor)
    {
        $adjuntos = AdjuntosIaHelper::normalizar($valor);

        $this->attributes['adjuntos'] = empty($adjuntos)
            ? null
            : json_encode($adjuntos, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Los bloques de la respuesta (misión app-ia-y-memoria, formato del §3 del plan) como lista, o null
     * si no tiene. Lee de $attributes por el mismo motivo que getMencionesAttribute().
     *
     * @param  mixed  $valor  Ignorado a propósito.
     * @return array<int, array<string, mixed>>|null
     */
    public function getBloquesAttribute($valor = null)
    {
        $crudo = array_key_exists('bloques', $this->attributes) ? $this->attributes['bloques'] : null;

        if (is_null($crudo) || $crudo === '') {
            return null;
        }

        $bloques = is_array($crudo) ? $crudo : json_decode((string) $crudo, true);

        return is_array($bloques) && count($bloques) ? array_values($bloques) : null;
    }

    /**
     * Guarda los bloques ya normalizados (lo que no cumple el formato no entra a la columna; más de 6,
     * los primeros). Una lista vacía se guarda como null.
     *
     * @param  mixed  $valor
     * @return void
     */
    public function setBloquesAttribute($valor)
    {
        $bloques = BloquesIaHelper::normalizar($valor);

        $this->attributes['bloques'] = empty($bloques)
            ? null
            : json_encode($bloques, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Suma `imagenes` —las fotos que mandó el dueño— a TODA serialización del mensaje, con el
     * contrato de P5: `[{id, orden, url}]`, siempre lista, nunca null y nunca ausente.
     *
     * 🔴 POR QUÉ NO VA EN $appends COMO `menciones` Y `adjuntos`, QUE ES LO QUE PARECERÍA OBVIO.
     * Un append se sirve con un accessor `getImagenesAttribute()`, y un accessor con ese nombre
     * GANA sobre la relación `imagenes()` en Model::getAttribute() — o sea que `$message->imagenes`
     * dejaría de devolver la colección de AiMessageImagen y devolvería este array. Eso rompe el
     * camino que le manda las fotos al modelo (AsistenteIaService::build_messages_payload usa
     * `$message->imagenes->isEmpty()`, `->count()` y recorre los modelos), que es justamente lo
     * ÚNICO que hoy funciona bien de las fotos del dueño.
     *
     * Y hay un segundo motivo, independiente: toArray() es `attributesToArray() +
     * relationsToArray()`, en ese orden. Con la relación cargada con `with('imagenes')` —que es lo
     * que hacen los controllers del chat para no pagar N+1—, `relationsToArray()` pisaría el append
     * con las filas CRUDAS de la tabla, `path` del disco privado incluido. Inyectando acá, después
     * del merge, lo que sale es siempre el recorte del contrato.
     *
     * @return array<string, mixed>
     */
    public function toArray()
    {
        $array = parent::toArray();

        $array['imagenes'] = FotosDelMensajeIaHelper::del_mensaje($this);

        /*
         * Misión app-ia-y-memoria (contrato C5): los campos nuevos viajan SIEMPRE (null si no hay), y
         * `audio` y `archivos` con el recorte público —sin la ruta del disco ni el texto extraído, que
         * parent::toArray() trae crudos por el cast—. Una SPA vieja los ignora.
         */
        $array['bloques']       = $this->bloques;
        $array['progreso']      = array_key_exists('progreso', $this->attributes) ? $this->attributes['progreso'] : null;
        $array['modelo_pedido'] = array_key_exists('modelo_pedido', $this->attributes) ? $this->attributes['modelo_pedido'] : null;
        $array['audio']         = AudioDelMensajeIaHelper::para_la_respuesta($this);
        $array['archivos']      = ArchivosAdjuntosIaHelper::para_la_respuesta($this);

        if ($this->rol === 'assistant' && $this->canal === self::CANAL_SISTEMA) {
            $array['detalle_fallo'] = $this->detalle_fallo_para_la_persona();
        }

        return $array;
    }

    protected function detalle_fallo_para_la_persona(): ?string
    {
        if ($this->estado === 'pendiente') {
            return ProgresoIaHelper::DETALLES_REINTENTO[$this->progreso] ?? null;
        }

        if ($this->estado !== 'error') {
            if ($this->estado === 'listo' && $this->error_mensaje
                && strpos((string) $this->contenido, AvisosDeTurnosIaHelper::CIERRE_SIN_TERMINAR) !== false) {
                return 'La generación se interrumpió antes de completar la respuesta.';
            }

            return null;
        }

        // Las excepciones y los cuerpos HTTP se conservan para soporte. Acá solo salen textos fijos.
        $motivos = [
            'pendiente vencido:' => 'La generación quedó pendiente y venció el tiempo de espera.',
            'no se pudo encolar el job de respuesta:' => 'El sistema no pudo iniciar la generación de la respuesta.',
            'extension agentes_ia no activa' => 'El asistente estaba deshabilitado para esta cuenta.',
            'sin clave de ' => 'La cuenta no tenía configurado un proveedor de IA.',
            'cURL error 28:' => 'El proveedor de IA tardó demasiado en responder.',
            'cURL error ' => 'No se pudo completar la conexión con el proveedor de IA.',
        ];
        foreach ($motivos as $prefijo => $detalle) {
            if (strpos((string) $this->error_mensaje, $prefijo) === 0) {
                return $detalle;
            }
        }

        $motivos = [
            AsistenteIaException::MOTIVO_TIEMPO_AGOTADO => 'Se agotó el tiempo para completar la respuesta.',
            AsistenteIaException::MOTIVO_SOBRECARGADO => 'El proveedor de IA estaba sobrecargado o no estaba disponible.',
            AsistenteIaException::MOTIVO_SIN_RESPUESTA => 'El proveedor de IA terminó sin devolver un texto de respuesta.',
            AsistenteIaException::MOTIVO_SIN_SALDO => 'El proveedor de IA rechazó la llamada por falta de saldo de la cuenta.',
        ];
        foreach ($motivos as $motivo => $detalle) {
            if (strpos((string) $this->contenido, AsistenteIaException::MENSAJES[$motivo]) === 0) {
                return $detalle;
            }
        }

        return 'Ocurrió una falla técnica durante la generación de la respuesta.';
    }

    /**
     * Conversación a la que pertenece el mensaje.
     */
    public function conversation()
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    /**
     * Tarjetas de carga que propuso este mensaje, en el orden en que se crearon.
     * Qué se muestra de cada mensaje lo decide AccionesIaHelper::cargar_en_mensajes():
     * un mensaje que no está 'listo' nunca muestra tarjetas.
     */
    public function acciones()
    {
        return $this->hasMany(AiMessageAction::class, 'ai_message_id')->orderBy('id');
    }

    /**
     * Fotos que trajo este mensaje, en el orden en que llegaron (misión asistente-por-whatsapp).
     * Solo las tienen los mensajes 'user' de canal 'whatsapp'.
     */
    public function imagenes()
    {
        // Sin el scope: las fotos de un mensaje que ya se tiene en la mano se muestran, cortado o no.
        return $this->hasMany(AiMessageImagen::class, 'ai_message_id')
            ->withoutGlobalScope(AiMessageImagen::SCOPE_CORTADOS)
            ->orderBy('orden');
    }

    /**
     * true si el mensaje entró por WhatsApp.
     *
     * @return bool
     */
    public function es_de_whatsapp()
    {
        return (string) $this->canal === self::CANAL_WHATSAPP;
    }

    /**
     * true si el mensaje entró por un canal sin botones (WhatsApp o MCP), donde una carga se
     * confirma con confirmar_carga_pendiente y no con la tarjeta.
     *
     * 🔴 Es lo que preguntan las DOS guardas de canal (HerramientasDeCarga::ejecutar() para
     * despachar confirmar_/cancelar_carga_pendiente, y ConfirmacionPorTextoIaHelper::rechazo()
     * para "por texto solo se confirma lo que se propuso por texto"). Antes preguntaban
     * es_de_whatsapp(), y con el canal MCP eso habría dejado a un cliente MCP sin forma de
     * confirmar lo que él mismo propuso. es_de_whatsapp() queda para lo que ES de WhatsApp.
     *
     * @return bool
     */
    public function confirma_por_texto()
    {
        return in_array((string) $this->canal, self::CANALES_QUE_CONFIRMAN_POR_TEXTO, true);
    }

    /**
     * true si el mensaje entró por la app «ComercioCity IA» (misión app-ia-y-memoria).
     *
     * @return bool
     */
    public function es_de_la_app()
    {
        return (string) $this->canal === self::CANAL_APP;
    }
}
