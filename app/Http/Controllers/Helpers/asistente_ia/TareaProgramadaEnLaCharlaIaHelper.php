<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiTareaDelAsistente;
use App\Models\AiTareaDelAsistenteEjecucion;
use Illuminate\Support\Facades\Log;

/**
 * LAS TAREAS PROGRAMADAS DEL ASISTENTE EN LA CHARLA (misión asistente-diario-20261211: L5 y K3).
 *
 * 🔴 EL CASO REAL DE L5 (San Cayetano, conversación 153-154): la tarea «Control de efectivo por sucursal» tenía un plan B en su instrucción
 * («si no se puede por sucursal, dame el total»). El modelo dio el total y terminó «Para ver el efectivo por sucursal te lo puedo sacar de las
 * ventas de cada local. ¿Querés que lo consulte ahora?»: un turno desatendido, a un dueño que no estaba mirando. Nadie iba a contestar, y el
 * plan B quedó sin hacer. `ofrece_hacer()` reconoce ese cierre y la guarda `tarea_que_ofrece` (AsistenteIaService) reintenta una vez con la
 * nota de acá; si el reintento tampoco, `sin_el_ofrecimiento()` saca la oración que ofrece y deja el resto.
 *
 * 🔴 EL CASO REAL DE K3: el dueño contestó «Si» a «¿Querés que sume el detalle por método de pago al aviso de las 21:00?» —la pregunta con que
 * terminó el resultado de una tarea— y el sistema volvió a entregar la misma pregunta guardada (el atajo de P4a trataba el «Si» como un saludo),
 * o el modelo volvió a correr la tarea entera. `nota_del_si_a_la_tarea()` le dice al modelo de qué tarea venía la pregunta y que, si proponía
 * cambiar lo que hace la tarea, la edite con `reprogramar_tarea_del_asistente` (las tareas del asistente no tienen tarjeta: el «sí» del dueño ES
 * la confirmación, como cuando las reprograma él mismo).
 *
 * Nunca lanza: si algo falla, no hay nota y el turno sigue como antes.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class TareaProgramadaEnLaCharlaIaHelper
{
    /** Nombre de la guarda de veracidad: el turno desatendido termina ofreciendo en vez de hacer. */
    const GUARDA_TAREA_QUE_OFRECE = 'tarea_que_ofrece';

    /**
     * Cómo empieza (normalizada, sin signos de apertura) la oración que OFRECE hacer una consulta: «¿Querés que lo consulte ahora?», «¿Te lo
     * busco?». Verbos de consulta nada más: «¿Querés que sume el detalle al aviso?» propone CAMBIAR la tarea y eso sí es del dueño.
     */
    const OFRECIMIENTO = '/^(?:(?:queres|quieres) que (?:te |lo |la |los |las )*(?:consulte|busque|traiga|revise|fije|mire|calcule|saque|separe|averigue|muestre|detalle|desglose)\b|(?:te )?(?:lo|la|los|las) (?:consulto|busco|traigo|reviso|saco|calculo|averiguo)\b)/u';

    /**
     * true si la ÚLTIMA oración del texto es una pregunta que ofrece hacer una consulta («¿Querés que lo consulte ahora?»).
     *
     * @param  string  $texto  El texto final, saneado.
     * @return bool
     */
    public static function ofrece_hacer($texto)
    {
        $ultima = self::ultima_oracion($texto);

        if (is_null($ultima) || !VeracidadDelTurnoIaHelper::es_pregunta($ultima)) {

            return false;
        }

        // Sin los signos de apertura ni las comillas: «¿Querés que lo consulte ahora?» → «queres que lo consulte ahora?».
        $normalizada = ltrim(PedidosCortosIaHelper::normalizar($ultima), " ¿¡\"'“‘*_-");

        return preg_match(self::OFRECIMIENTO, $normalizada) === 1;
    }

    /**
     * La última oración con contenido del texto, o null si no hay.
     *
     * @param  string  $texto
     * @return string|null
     */
    protected static function ultima_oracion($texto)
    {
        $oraciones = VeracidadDelTurnoIaHelper::oraciones($texto);

        for ($i = count($oraciones) - 1; $i >= 0; $i--) {

            if (trim((string) $oraciones[$i]) !== '') {

                return (string) $oraciones[$i];
            }
        }

        return null;
    }

    /**
     * La nota del reintento cuando una tarea programada termina ofreciendo hacer algo: nadie va a contestar, hay que hacerlo.
     *
     * @return string
     */
    public static function nota_para_reintentar()
    {
        return '[El sistema: estás corriendo una tarea programada y nadie va a contestar. No ofrezcas: hacelo ahora con las herramientas de consulta '
            . '(si la primera no alcanzó, probá otra: por sucursal, por caja, por ventas) y escribí el resultado. No le menciones este aviso.]';
    }

    /**
     * El texto sin la oración que ofrece (la última), con el resto como estaba. Si no queda nada, el texto tal cual (nunca vacío).
     *
     * @param  string  $texto
     * @return string
     */
    public static function sin_el_ofrecimiento($texto)
    {
        $texto = (string) $texto;

        $ultima = self::ultima_oracion($texto);

        if (is_null($ultima) || !self::ofrece_hacer($texto)) {

            return $texto;
        }

        $posicion = mb_strrpos($texto, trim($ultima));

        if ($posicion === false) {

            return $texto;
        }

        $resto = rtrim(mb_substr($texto, 0, $posicion));

        return $resto === '' ? $texto : $resto;
    }

    /**
     * La nota para un «sí» que contesta la pregunta con que terminó el resultado de una tarea programada, o null.
     *
     * Aplica si el último mensaje de la persona es una afirmación corta y el mensaje del asistente anterior a él (salteando el mensaje de tipo
     * `tarea_programada` que lo precede, si está en el medio) es el que guardó una ejecución de una tarea del asistente y termina en una
     * pregunta. Lee la tarea de la base: el id, el título y la instrucción son los reales.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant  El assistant que se está generando.
     * @return string|null
     */
    public static function nota_del_si_a_la_tarea(AiConversation $conversation, AiMessage $assistant)
    {
        try {

            $ultimo = AiMessage::where('ai_conversation_id', $conversation->id)
                               ->where('rol', 'user')
                               ->where('id', '<', $assistant->id)
                               ->orderBy('id', 'DESC')
                               ->first();

            if (is_null($ultimo) || !ConfirmacionDeterministaIaHelper::es_afirmacion($ultimo->contenido)) {

                return null;
            }

            // El mensaje anterior al «sí» que no es el aviso de la tarea (un `tarea_programada` en el medio no cuenta como respuesta).
            $anterior = AiMessage::where('ai_conversation_id', $conversation->id)
                                 ->where('id', '<', $ultimo->id)
                                 ->where(function ($sin_el_aviso) {
                                     $sin_el_aviso->whereNull('tipo')->orWhere('tipo', '!=', 'tarea_programada');
                                 })
                                 ->orderBy('id', 'DESC')
                                 ->first();

            if (is_null($anterior) || $anterior->rol !== 'assistant' || mb_strpos((string) $anterior->contenido, '?') === false) {

                return null;
            }

            $ejecucion = AiTareaDelAsistenteEjecucion::where('ai_message_id', $anterior->id)->orderBy('id', 'DESC')->first();

            if (is_null($ejecucion)) {

                return null;
            }

            $tarea = AiTareaDelAsistente::where('id', $ejecucion->tarea_id)->where('owner_id', $conversation->user_id)->first();

            if (is_null($tarea)) {

                return null;
            }

            return '[El sistema: tu mensaje anterior fue el resultado de tu tarea programada [id ' . (int) $tarea->id . '] «' . $tarea->titulo
                . '» (instrucción: ' . mb_substr((string) $tarea->instruccion, 0, 400) . '). El «sí» contesta la pregunta con que terminaste. '
                . 'Si proponías cambiar lo que hace la tarea, llamá a reprogramar_tarea_del_asistente con tarea_id ' . (int) $tarea->id
                . ' y la instrucción nueva completa; si ofrecías un dato, consultalo ahora. No vuelvas a ejecutar la tarea entera ni repitas su resultado.]';

        } catch (\Throwable $e) {

            Log::warning('TareaProgramadaEnLaCharlaIaHelper: no se pudo armar la nota del sí a la tarea; el turno sigue sin ella.', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
