<?php

namespace App\Http\Controllers\Helpers;

use App\Jobs\DistillWhatsappAgentCorrectionJob;
use App\Models\WhatsappAgentCorrection;
use App\Models\WhatsappAgentRule;
use App\Models\WhatsappAgentRuleEvent;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Aprendizajes del agente de WhatsApp (misión aprendizajes-agente-wpp).
 *
 * Etapa 1, captura: guarda el «antes / después» cada vez que alguien del negocio corrige al agente (edita su
 * borrador, lo descarta y contesta a mano, o toca «Corregir» en una respuesta ya enviada).
 * Etapa 2, aprendizaje: la IA clasifica cada corrección (estilo | politica | dato | puntual) y propone una regla;
 * el dueño la acepta y desde ahí entra como última capa del prompt del agente.
 *
 * 🔴 TODA LA CAPTURA ES A PRUEBA DE FALLAS: va envuelta en try/catch y se saltea si las tablas todavía no se
 * migraron (`learning_available()`). Una falla del aprendizaje JAMÁS cambia el status ni el cuerpo de la respuesta
 * de un envío o un descarte.
 */
class WhatsappAgentLearningHelper
{
    /** Horas dentro de las cuales una respuesta manual completa el par «borrador descartado / respuesta». */
    const REPLY_WINDOW_HOURS = 24;

    /** Tope de reglas activas por negocio (las que entran al prompt). */
    const ACTIVE_RULES_LIMIT = 30;

    /** Largo máximo de una regla. */
    const RULE_MAX_LENGTH = 300;

    /** Largo máximo del texto de una corrección hecha con el botón «Corregir». */
    const CORRECTION_MAX_LENGTH = 2000;

    /** Largo máximo del último mensaje del cliente que se guarda como contexto. */
    const CUSTOMER_TEXT_MAX_LENGTH = 1000;

    /** Cuántas reglas existentes se le muestran a la IA para que agrupe. */
    const CANDIDATE_RULES_LIMIT = 60;

    /** Minutos tras los cuales una corrección «destilando» se considera trabada y se puede reclamar de nuevo. */
    const STALE_DISTILLING_MINUTES = 10;

    /** Encabezado de la capa del prompt. */
    const LEARNED_RULES_LAYER_HEAD = 'Aprendizajes del negocio (correcciones del equipo que el dueño aprobó):';

    /** Cierre de la capa del prompt: las reglas fijas del sistema siempre ganan. */
    const LEARNED_RULES_LAYER_TAIL = 'Seguí estos aprendizajes cuando respondas. Si alguno contradice las reglas fijas de arriba, ganan siempre las reglas fijas.';

    /** @var bool|null Memo de «las tablas existen». Sólo se memoiza el sí (ver `learning_available()`). */
    private static $learning_available = null;

    // ------------------------------------------------------------------------------------------
    // Guarda de esquema
    // ------------------------------------------------------------------------------------------

    /**
     * Limpia el memo de disponibilidad. Lo usan los tests antes de cada caso.
     *
     * @return void
     */
    public static function reset_cache()
    {
        self::$learning_available = null;
    }

    /**
     * ¿Están las tablas y la columna de esta función? Sirve para que el código nuevo conviva con una
     * instalación que ya tiene la API pero todavía no corrió las migraciones.
     *
     * 🔴 Se memoiza sólo el SÍ, nunca el NO: un worker de larga vida que evalúe esto entre el deploy del código y la
     * migración y guardara el `false` se quedaría sin aprendizaje hasta reiniciarlo (mismo criterio que
     * `WhatsappChat::follow_up_available()`).
     *
     * @return bool
     */
    public static function learning_available()
    {
        if (self::$learning_available === true) {
            return true;
        }

        try {

            if (
                Schema::hasTable('whatsapp_agent_corrections')
                && Schema::hasTable('whatsapp_agent_rules')
                && Schema::hasTable('whatsapp_agent_rule_events')
                && Schema::hasColumn('whatsapp_chat_messages', 'ai_original_body')
            ) {
                self::$learning_available = true;
            }

        } catch (\Throwable $e) {

            return false;
        }

        return self::$learning_available === true;
    }

    // ------------------------------------------------------------------------------------------
    // Captura (etapa 1)
    // ------------------------------------------------------------------------------------------

    /**
     * Si una persona cambió el texto del borrador del agente y se acaba de enviar, guarda la corrección
     * `edicion`. La llama `WhatsappChatHelper::mark_ai_message_sent()` después de guardar el mensaje.
     * No crea nada si no se editó, o si lo editado quedó igual al original. Nunca lanza.
     *
     * @param  WhatsappChatMessage  $message  Mensaje ya marcado `enviado`.
     * @return void
     */
    public static function capture_edit(WhatsappChatMessage $message)
    {
        try {

            if (! self::learning_available()) {
                return;
            }

            $original = (string) $message->ai_original_body;

            if (trim($original) === '' || is_null($message->sent_by_user_id) || trim($original) === trim((string) $message->body)) {
                return;
            }

            $chat = WhatsappChat::find($message->whatsapp_chat_id);

            if (is_null($chat)) {
                return;
            }

            $correction = WhatsappAgentCorrection::create([
                'user_id'                  => (int) $chat->user_id,
                'created_by_user_id'       => (int) $message->sent_by_user_id,
                'whatsapp_chat_id'         => (int) $chat->id,
                'whatsapp_chat_message_id' => (int) $message->id,
                'kind'                     => 'edicion',
                'scope'                    => 'siempre',
                'customer_text'            => self::last_customer_text((int) $chat->id, (int) $message->id),
                'agent_text'               => $original,
                'human_text'               => (string) $message->body,
                'status'                   => 'pendiente',
            ]);

            self::dispatch_distill($correction->id);

        } catch (\Throwable $e) {

            self::log_failure('capture_edit', $e);
        }
    }

    /**
     * Guarda un descarte explícito del borrador (botón «Cancelar envío»): queda `esperando_respuesta` hasta que la
     * persona conteste a mano en ese chat. Cualquier otra corrección que siguiera esperando en el chat se cierra
     * como `sin_respuesta`. Nunca lanza.
     *
     * @param  WhatsappChat|null  $chat  Chat del borrador.
     * @param  string  $agent_text  Texto del borrador, leído ANTES de borrarlo.
     * @param  int|null  $user_id  Persona que descartó.
     * @return void
     */
    public static function capture_discard($chat, $agent_text, $user_id)
    {
        try {

            if (! self::learning_available() || is_null($chat) || trim((string) $agent_text) === '') {
                return;
            }

            // Un descarte nuevo cierra al anterior que seguía esperando: ya no hay forma de vincularlo.
            WhatsappAgentCorrection::where('whatsapp_chat_id', $chat->id)
                ->where('status', 'esperando_respuesta')
                ->update(['status' => 'sin_respuesta']);

            WhatsappAgentCorrection::create([
                'user_id'            => (int) $chat->user_id,
                'created_by_user_id' => is_null($user_id) ? null : (int) $user_id,
                'whatsapp_chat_id'   => (int) $chat->id,
                'kind'               => 'descarte',
                'scope'              => 'siempre',
                'customer_text'      => self::last_customer_text((int) $chat->id, null),
                'agent_text'         => (string) $agent_text,
                'status'             => 'esperando_respuesta',
            ]);

        } catch (\Throwable $e) {

            self::log_failure('capture_discard', $e);
        }
    }

    /**
     * Completa el par de un descarte explícito: la persona contestó a mano en ese chat (y el mensaje SALIÓ).
     * Toma la corrección `esperando_respuesta` más reciente del MISMO chat creada hace menos de
     * `REPLY_WINDOW_HOURS`, le pone la respuesta y la manda a destilar. Nunca lanza.
     *
     * @param  WhatsappChat  $chat  Chat donde se contestó.
     * @param  string  $body  Texto que se mandó.
     * @return void
     */
    public static function link_manual_reply(WhatsappChat $chat, $body)
    {
        try {

            if (! self::learning_available()) {
                return;
            }

            $correction = WhatsappAgentCorrection::where('whatsapp_chat_id', $chat->id)
                ->where('status', 'esperando_respuesta')
                ->where('created_at', '>=', Carbon::now()->subHours(self::REPLY_WINDOW_HOURS))
                ->orderBy('id', 'desc')
                ->first();

            if (is_null($correction)) {
                return;
            }

            $correction->human_text = (string) $body;
            $correction->status = 'pendiente';
            $correction->save();

            self::dispatch_distill($correction->id);

        } catch (\Throwable $e) {

            self::log_failure('link_manual_reply', $e);
        }
    }

    /**
     * Descarte implícito: la persona contestó a mano teniendo un borrador del agente pendiente en pantalla.
     * Guarda el par (borrador, respuesta) directo, listo para destilar. Nunca lanza.
     *
     * @param  WhatsappChat  $chat  Chat donde se contestó.
     * @param  string  $draft_text  Texto del borrador que se descartó, leído ANTES del descarte.
     * @param  string  $body  Texto que se mandó a mano.
     * @param  int|null  $user_id  Persona que contestó.
     * @return void
     */
    public static function capture_manual_reply_over_draft(WhatsappChat $chat, $draft_text, $body, $user_id)
    {
        try {

            if (! self::learning_available() || trim((string) $draft_text) === '') {
                return;
            }

            $correction = WhatsappAgentCorrection::create([
                'user_id'            => (int) $chat->user_id,
                'created_by_user_id' => is_null($user_id) ? null : (int) $user_id,
                'whatsapp_chat_id'   => (int) $chat->id,
                'kind'               => 'descarte',
                'scope'              => 'siempre',
                'customer_text'      => self::last_customer_text((int) $chat->id, null),
                'agent_text'         => (string) $draft_text,
                'human_text'         => (string) $body,
                'status'             => 'pendiente',
            ]);

            self::dispatch_distill($correction->id);

        } catch (\Throwable $e) {

            self::log_failure('capture_manual_reply_over_draft', $e);
        }
    }

    /**
     * Texto del borrador del agente que está esperando confirmación en el chat (el más reciente), o null.
     * Se lee ANTES de que `discard_pending_ai_messages()` lo borre. Nunca lanza.
     *
     * @param  WhatsappChat  $chat
     * @return string|null
     */
    public static function pending_draft_text(WhatsappChat $chat)
    {
        try {

            if (! self::learning_available()) {
                return null;
            }

            $draft = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
                ->where('ai_status', 'a_confirmar')
                ->orderBy('id', 'desc')
                ->first();

            return is_null($draft) ? null : self::draft_agent_text($draft);

        } catch (\Throwable $e) {

            self::log_failure('pending_draft_text', $e);

            return null;
        }
    }

    /**
     * Lo que escribió el AGENTE en un borrador: el texto original si una persona ya lo había editado, y si no el
     * cuerpo actual. (Un borrador editado y después descartado sigue siendo un «antes» del agente.)
     *
     * @param  WhatsappChatMessage  $draft  Borrador del agente.
     * @return string
     */
    public static function draft_agent_text(WhatsappChatMessage $draft)
    {
        return trim((string) $draft->ai_original_body) !== '' ? (string) $draft->ai_original_body : (string) $draft->body;
    }

    /**
     * Botón «Corregir» de una respuesta del agente que YA salió. Valida y guarda la corrección: «para siempre» queda
     * `pendiente` y se destila; «sólo este caso» queda `solo_este_caso` y no llama a la IA. No toca el mensaje ni
     * le manda nada al cliente.
     *
     * @param  WhatsappChatMessage  $message  Mensaje del negocio (ya validado como propio por el controller).
     * @param  mixed  $text  Cómo le hubiese gustado la respuesta o qué estuvo mal.
     * @param  mixed  $scope  'siempre' | 'caso'.
     * @param  int|null  $user_id  Persona que corrige (sin resolver al dueño).
     * @return array  `['model' => WhatsappAgentCorrection]` o `['error' => code, 'http' => status, 'message' => string]`.
     */
    public static function create_correction(WhatsappChatMessage $message, $text, $scope, $user_id)
    {
        if (! self::learning_available()) {
            return self::failure('no_disponible', 409, 'Esta función todavía no está disponible en tu instalación.');
        }

        // Sólo una respuesta del agente que ya salió (o que viene de antes de los estados) se puede corregir.
        $es_del_agente = $message->direction === 'out'
            && $message->source === 'ia'
            && (is_null($message->ai_status) || (string) $message->ai_status === 'enviado');

        if (! $es_del_agente) {
            return self::failure('no_es_del_agente', 422, 'Sólo se pueden corregir las respuestas del agente que ya se enviaron.');
        }

        $text = trim((string) $text);

        if ($text === '') {
            return self::failure('texto_vacio', 422, 'Escribí cómo te hubiese gustado la respuesta o qué estuvo mal.');
        }

        if (mb_strlen($text) > self::CORRECTION_MAX_LENGTH) {
            return self::failure('texto_largo', 422, 'El texto es demasiado largo (máximo ' . self::CORRECTION_MAX_LENGTH . ' caracteres).');
        }

        if (! in_array($scope, ['siempre', 'caso'], true)) {
            return self::failure('alcance_invalido', 422, 'Elegí si es para siempre o sólo para este caso.');
        }

        $chat = WhatsappChat::find($message->whatsapp_chat_id);

        $correction = WhatsappAgentCorrection::create([
            'user_id'                  => (int) $chat->user_id,
            'created_by_user_id'       => is_null($user_id) ? null : (int) $user_id,
            'whatsapp_chat_id'         => (int) $chat->id,
            'whatsapp_chat_message_id' => (int) $message->id,
            'kind'                     => 'correccion',
            'scope'                    => $scope,
            'customer_text'            => self::last_customer_text((int) $chat->id, (int) $message->id),
            'agent_text'               => (string) $message->body,
            'human_text'               => $text,
            'status'                   => $scope === 'caso' ? 'solo_este_caso' : 'pendiente',
        ]);

        if ($scope === 'siempre') {
            self::dispatch_distill($correction->id);
        }

        return ['model' => $correction];
    }

    /**
     * Último mensaje del cliente antes del mensaje dado (o el último del chat si no hay mensaje), recortado.
     *
     * @param  int  $chat_id
     * @param  int|null  $before_message_id  Sólo cuentan los entrantes con id menor a éste.
     * @return string|null
     */
    private static function last_customer_text($chat_id, $before_message_id)
    {
        $query = WhatsappChatMessage::where('whatsapp_chat_id', $chat_id)->where('direction', 'in');

        if (! is_null($before_message_id)) {
            $query->where('id', '<', $before_message_id);
        }

        $last = $query->orderBy('id', 'desc')->first();

        if (is_null($last) || trim((string) $last->body) === '') {
            return null;
        }

        return mb_substr(trim((string) $last->body), 0, self::CUSTOMER_TEXT_MAX_LENGTH);
    }

    // ------------------------------------------------------------------------------------------
    // Destilación (etapa 2)
    // ------------------------------------------------------------------------------------------

    /**
     * Despacha la destilación de una corrección sin frenar al request. Fuera de consola corre sincrónica
     * DESPUÉS de devolver la respuesta (sin depender de que haya un worker); en consola (tests, comandos) usa el
     * `dispatch` normal. Nunca lanza.
     *
     * @param  int  $correction_id
     * @return void
     */
    public static function dispatch_distill($correction_id)
    {
        try {

            if (app()->runningInConsole()) {
                DistillWhatsappAgentCorrectionJob::dispatch((int) $correction_id);

                return;
            }

            DistillWhatsappAgentCorrectionJob::dispatch((int) $correction_id)->onConnection('sync')->afterResponse();

        } catch (\Throwable $e) {

            self::log_failure('dispatch_distill', $e);
        }
    }

    /**
     * Destila una corrección: la reclama, se la pide a la IA y aplica el resultado. Tolerante a fallos: si algo sale
     * mal la deja en `error` con el motivo. Nunca lanza.
     *
     * @param  int  $correction_id
     * @return void
     */
    public static function distill($correction_id)
    {
        try {

            if (! self::learning_available()) {
                return;
            }

            // Reclamo atómico: sólo un proceso destila una corrección a la vez (job y reintento a la vez).
            $claimed = DB::table('whatsapp_agent_corrections')
                ->where('id', $correction_id)
                ->where(function ($query) {
                    $query->whereIn('status', ['pendiente', 'error'])
                        ->orWhere(function ($stale) {
                            $stale->where('status', 'destilando')
                                ->where('updated_at', '<', Carbon::now()->subMinutes(self::STALE_DISTILLING_MINUTES));
                        });
                })
                ->update([
                    'status'           => 'destilando',
                    'distill_attempts' => DB::raw('distill_attempts + 1'),
                    'updated_at'       => Carbon::now(),
                ]);

            if ($claimed === 0) {
                return;
            }

            $correction = WhatsappAgentCorrection::find($correction_id);

            if (is_null($correction)) {
                return;
            }

            // Sin saldo de IA no se gasta ni una llamada: queda en error y se reintenta cuando haya.
            if (WhatsappSaldoAgotadoHelper::saldo_agotado_del_dueno((int) $correction->user_id)) {
                self::mark_distill_error($correction, 'saldo_agotado');

                return;
            }

            $candidates = self::candidate_rules((int) $correction->user_id);

            $result = WhatsappAgentLearningAiHelper::classify($correction, $candidates);

            if (! $result['ok']) {
                self::mark_distill_error($correction, $result['error']);

                return;
            }

            self::apply_classification($correction, $result['data'], $candidates);

        } catch (\Throwable $e) {

            self::log_failure('distill', $e);

            try {

                $correction = WhatsappAgentCorrection::find($correction_id);

                if (! is_null($correction)) {
                    self::mark_distill_error($correction, 'excepcion: ' . mb_substr($e->getMessage(), 0, 200));
                }

            } catch (\Throwable $inner) {

                self::log_failure('distill (marcar error)', $inner);
            }
        }
    }

    /**
     * Reglas existentes del dueño (cualquier estado) que se le muestran a la IA para que agrupe.
     *
     * @param  int  $user_id  Dueño.
     * @return array  `[['id' => int, 'text' => string], ...]`
     */
    private static function candidate_rules($user_id)
    {
        $rules = WhatsappAgentRule::where('user_id', $user_id)
            ->whereIn('status', ['propuesta', 'activa', 'desactivada', 'rechazada'])
            ->orderBy('id', 'desc')
            ->limit(self::CANDIDATE_RULES_LIMIT)
            ->get(['id', 'text']);

        $candidates = [];

        foreach ($rules as $rule) {
            $candidates[] = ['id' => (int) $rule->id, 'text' => (string) $rule->text];
        }

        return $candidates;
    }

    /**
     * Aplica lo que contestó la IA a la corrección: regla nueva, agrupación, aviso de dato o nada.
     *
     * @param  WhatsappAgentCorrection  $correction  Corrección en `destilando`.
     * @param  array  $data  `clasificacion`, `regla`, `misma_regla_id`, `aviso_dato`.
     * @param  array  $candidates  Reglas del mismo dueño que vio la IA (el id agrupable tiene que estar acá).
     * @return void
     */
    private static function apply_classification(WhatsappAgentCorrection $correction, array $data, array $candidates)
    {
        $classification = $data['clasificacion'];
        $rule_id = null;
        $data_notice = null;

        if (in_array($classification, ['estilo', 'politica'], true)) {

            // Un id que la IA devuelva pero que no esté entre las candidatas del mismo dueño NO agrupa.
            $same_rule_id = null;

            foreach ($candidates as $candidate) {
                if (! is_null($data['misma_regla_id']) && (int) $candidate['id'] === (int) $data['misma_regla_id']) {
                    $same_rule_id = (int) $candidate['id'];
                }
            }

            if (! is_null($same_rule_id)) {

                // Agrupa: suma al contador sin cambiar el estado ni el texto de la regla.
                WhatsappAgentRule::where('id', $same_rule_id)->increment('times_corrected');
                self::add_event((int) $correction->user_id, $same_rule_id, $correction->created_by_user_id, 'agrupada');
                $rule_id = $same_rule_id;

            } else {

                $text = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $data['regla'])), 0, self::RULE_MAX_LENGTH);

                if ($text === '') {
                    self::mark_distill_error($correction, 'regla_vacia');

                    return;
                }

                $rule = WhatsappAgentRule::create([
                    'user_id'              => (int) $correction->user_id,
                    'text'                 => $text,
                    'classification'       => $classification,
                    'status'               => 'propuesta',
                    'times_corrected'      => 1,
                    'proposed_by_user_id'  => $correction->created_by_user_id,
                    'source_correction_id' => (int) $correction->id,
                ]);

                self::add_event((int) $correction->user_id, (int) $rule->id, $correction->created_by_user_id, 'propuesta');
                $rule_id = (int) $rule->id;
            }

        } elseif ($classification === 'dato') {

            $data_notice = trim((string) $data['aviso_dato']) !== ''
                ? trim((string) $data['aviso_dato'])
                : 'Una corrección indica que el agente dio un dato incorrecto: revisalo en el sistema.';
        }

        $correction->status = 'destilada';
        $correction->classification = $classification;
        $correction->data_notice = $data_notice;
        $correction->whatsapp_agent_rule_id = $rule_id;
        $correction->distill_error = null;
        $correction->distilled_at = Carbon::now();
        $correction->save();
    }

    /**
     * Deja la corrección en `error` con el motivo (se puede reintentar).
     *
     * @param  WhatsappAgentCorrection  $correction
     * @param  string  $reason
     * @return void
     */
    private static function mark_distill_error(WhatsappAgentCorrection $correction, $reason)
    {
        $correction->status = 'error';
        $correction->distill_error = mb_substr((string) $reason, 0, 500);
        $correction->save();
    }

    // ------------------------------------------------------------------------------------------
    // Capa del prompt
    // ------------------------------------------------------------------------------------------

    /**
     * Capa que se agrega AL FINAL del prompt del agente con las reglas activas del negocio, o '' si no hay ninguna
     * (en ese caso el prompt queda idéntico byte por byte). Las reglas van por orden de aceptación, hasta el tope.
     *
     * @param  int  $user_id  Dueño del negocio.
     * @return string
     */
    public static function prompt_layer($user_id)
    {
        try {

            if (! self::learning_available()) {
                return '';
            }

            $rules = WhatsappAgentRule::where('user_id', (int) $user_id)
                ->where('status', 'activa')
                ->orderBy('decided_at')
                ->orderBy('id')
                ->limit(self::ACTIVE_RULES_LIMIT)
                ->get(['text']);

            if ($rules->isEmpty()) {
                return '';
            }

            $lines = [self::LEARNED_RULES_LAYER_HEAD];

            foreach ($rules as $rule) {
                $lines[] = '- ' . trim((string) $rule->text);
            }

            $lines[] = self::LEARNED_RULES_LAYER_TAIL;

            return implode("\n", $lines);

        } catch (\Throwable $e) {

            self::log_failure('prompt_layer', $e);

            return '';
        }
    }

    // ------------------------------------------------------------------------------------------
    // Gestión (sólo dueño)
    // ------------------------------------------------------------------------------------------

    /**
     * Todo lo que muestra la pantalla de Aprendizajes del dueño: reglas por estado, avisos de datos,
     * correcciones sin procesar e historial.
     *
     * @param  int  $user_id  Dueño.
     * @return array
     */
    public static function overview($user_id)
    {
        $rules = WhatsappAgentRule::where('user_id', $user_id)->withAll()->orderBy('id', 'desc')->get();

        // Cada regla muestra sólo sus últimos casos (la relación no lleva `limit` porque en un eager load lo
        // aplicaría al total y no por regla).
        foreach ($rules as $rule) {
            $rule->setRelation('cases', $rule->cases->take(5)->values());
        }

        $by_status = function ($statuses) use ($rules) {
            return $rules->filter(function ($rule) use ($statuses) {
                return in_array($rule->status, $statuses, true);
            })->values();
        };

        $notices = WhatsappAgentCorrection::where('user_id', $user_id)
            ->where('classification', 'dato')
            ->whereNotNull('data_notice')
            ->whereNull('data_notice_resolved_at')
            ->withAll()
            ->orderBy('id', 'desc')
            ->get();

        $unprocessed = WhatsappAgentCorrection::where('user_id', $user_id)
            ->where(function ($query) {
                // Error, pendiente, o trabada en `destilando` más de STALE_DISTILLING_MINUTES (se puede reintentar).
                $query->whereIn('status', ['error', 'pendiente'])
                    ->orWhere(function ($stale) {
                        $stale->where('status', 'destilando')
                            ->where('updated_at', '<', Carbon::now()->subMinutes(self::STALE_DISTILLING_MINUTES));
                    });
            })
            ->withAll()
            ->orderBy('id', 'desc')
            ->get();

        $history = WhatsappAgentRuleEvent::where('user_id', $user_id)
            ->withAll()
            ->orderBy('id', 'desc')
            ->limit(100)
            ->get();

        $proposed = $by_status(['propuesta']);
        $active = $by_status(['activa']);

        return [
            'propuestas'       => $proposed,
            'activas'          => $active,
            'inactivas'        => $by_status(['desactivada', 'rechazada']),
            'avisos_de_datos'  => $notices,
            'sin_procesar'     => $unprocessed,
            'historial'        => $history,
            'tope'             => self::ACTIVE_RULES_LIMIT,
            'activas_count'    => $active->count(),
            'pendientes_count' => $proposed->count(),
        ];
    }

    /**
     * Cambia el texto de una regla (propuesta, activa o desactivada) y deja el evento `editada`.
     *
     * @param  int  $user_id  Dueño.
     * @param  int  $rule_id
     * @param  mixed  $text  Texto nuevo.
     * @param  int  $actor_id  Quién edita.
     * @return array  `['model' => WhatsappAgentRule]` o error.
     */
    public static function update_rule_text($user_id, $rule_id, $text, $actor_id)
    {
        $rule = WhatsappAgentRule::where('id', $rule_id)->where('user_id', $user_id)->first();

        if (is_null($rule)) {
            return self::failure('no_encontrada', 404, 'Regla no encontrada.');
        }

        $text = trim((string) $text);

        if ($text === '') {
            return self::failure('texto_vacio', 422, 'La regla no puede quedar vacía.');
        }

        if (mb_strlen($text) > self::RULE_MAX_LENGTH) {
            return self::failure('texto_largo', 422, 'La regla es demasiado larga (máximo ' . self::RULE_MAX_LENGTH . ' caracteres).');
        }

        if (! in_array($rule->status, ['propuesta', 'activa', 'desactivada'], true)) {
            return self::failure('transicion_invalida', 422, 'Esta regla no se puede editar.');
        }

        $previous = (string) $rule->text;

        $rule->text = $text;
        $rule->save();

        self::add_event((int) $user_id, (int) $rule->id, $actor_id, 'editada', $previous, $text);

        return ['model' => $rule];
    }

    /**
     * Cambia el estado de una regla: propuesta→activa|rechazada, activa→desactivada, desactivada→activa,
     * rechazada→activa. Activar respeta el tope de reglas activas. Deja el evento correspondiente.
     *
     * @param  int  $user_id  Dueño.
     * @param  int  $rule_id
     * @param  mixed  $new_status  activa | rechazada | desactivada.
     * @param  int  $actor_id  Quién decide.
     * @return array  `['model' => WhatsappAgentRule]` o error.
     */
    public static function set_rule_status($user_id, $rule_id, $new_status, $actor_id)
    {
        $rule = WhatsappAgentRule::where('id', $rule_id)->where('user_id', $user_id)->first();

        if (is_null($rule)) {
            return self::failure('no_encontrada', 404, 'Regla no encontrada.');
        }

        // Transiciones válidas: estado actual => estados a los que puede ir.
        $allowed = [
            'propuesta'   => ['activa', 'rechazada'],
            'activa'      => ['desactivada'],
            'desactivada' => ['activa'],
            'rechazada'   => ['activa'],
        ];

        if (! isset($allowed[$rule->status]) || ! in_array($new_status, $allowed[$rule->status], true)) {
            return self::failure('transicion_invalida', 422, 'No se puede pasar la regla a ese estado.');
        }

        if ($new_status === 'activa') {

            $active_count = WhatsappAgentRule::where('user_id', $user_id)->where('status', 'activa')->count();

            if ($active_count >= self::ACTIVE_RULES_LIMIT) {
                return self::failure('tope_de_reglas', 422, 'Ya tenés ' . self::ACTIVE_RULES_LIMIT . ' reglas activas. Desactivá alguna para poder activar otra.');
            }
        }

        // Qué evento deja cada transición.
        $action = $new_status === 'rechazada'
            ? 'rechazada'
            : ($new_status === 'desactivada' ? 'desactivada' : ($rule->status === 'propuesta' ? 'aceptada' : 'reactivada'));

        $rule->status = $new_status;
        $rule->decided_by_user_id = (int) $actor_id;
        $rule->decided_at = Carbon::now();
        $rule->save();

        self::add_event((int) $user_id, (int) $rule->id, $actor_id, $action);

        return ['model' => $rule];
    }

    /**
     * Da por resuelto un aviso de dato («corregí este dato en el sistema»).
     *
     * @param  int  $user_id  Dueño.
     * @param  int  $correction_id
     * @return array  `['model' => WhatsappAgentCorrection]` o error.
     */
    public static function resolve_notice($user_id, $correction_id)
    {
        $correction = WhatsappAgentCorrection::where('id', $correction_id)->where('user_id', $user_id)->first();

        if (is_null($correction)) {
            return self::failure('no_encontrada', 404, 'Corrección no encontrada.');
        }

        $correction->data_notice_resolved_at = Carbon::now();
        $correction->save();

        return ['model' => $correction];
    }

    /**
     * Reintenta destilar una corrección que quedó en error (o sin procesar). Una ya destilada, o que no es de
     * «para siempre», no se reintenta.
     *
     * @param  int  $user_id  Dueño.
     * @param  int  $correction_id
     * @return array  `['model' => WhatsappAgentCorrection]` o error.
     */
    public static function retry_correction($user_id, $correction_id)
    {
        $correction = WhatsappAgentCorrection::where('id', $correction_id)->where('user_id', $user_id)->first();

        if (is_null($correction)) {
            return self::failure('no_encontrada', 404, 'Corrección no encontrada.');
        }

        $stale_distilling = $correction->status === 'destilando'
            && $correction->updated_at < Carbon::now()->subMinutes(self::STALE_DISTILLING_MINUTES);

        if (! in_array($correction->status, ['error', 'pendiente'], true) && ! $stale_distilling) {
            return self::failure('no_reintentable', 422, 'Esta corrección no se puede reintentar.');
        }

        self::dispatch_distill($correction->id);

        return ['model' => $correction];
    }

    // ------------------------------------------------------------------------------------------
    // Utilidades
    // ------------------------------------------------------------------------------------------

    /**
     * Agrega un renglón al historial de una regla.
     *
     * @param  int  $user_id  Dueño.
     * @param  int  $rule_id
     * @param  int|null  $actor_id  Quién hizo la acción.
     * @param  string  $action
     * @param  string|null  $previous_text
     * @param  string|null  $new_text
     * @return void
     */
    private static function add_event($user_id, $rule_id, $actor_id, $action, $previous_text = null, $new_text = null)
    {
        WhatsappAgentRuleEvent::create([
            'user_id'                => $user_id,
            'whatsapp_agent_rule_id' => $rule_id,
            'actor_user_id'          => is_null($actor_id) ? null : (int) $actor_id,
            'action'                 => $action,
            'previous_text'          => $previous_text,
            'new_text'               => $new_text,
            'created_at'             => Carbon::now(),
        ]);
    }

    /**
     * Arma el resultado de error que el controller convierte en JSON.
     *
     * @param  string  $code  Código estable que lee la SPA y los tests.
     * @param  int  $http  Status HTTP.
     * @param  string  $message  Mensaje en español.
     * @return array
     */
    private static function failure($code, $http, $message)
    {
        return ['error' => $code, 'http' => $http, 'message' => $message];
    }

    /**
     * Deja un warning en el log diario: una falla del aprendizaje nunca interrumpe el flujo del chat.
     *
     * @param  string  $where  Método que falló.
     * @param  \Throwable  $e
     * @return void
     */
    private static function log_failure($where, \Throwable $e)
    {
        Log::channel('daily')->warning('WhatsappAgentLearningHelper: falló ' . $where . '.', ['error' => $e->getMessage()]);
    }
}
