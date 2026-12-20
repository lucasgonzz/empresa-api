<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\User;

/**
 * «NO TE MANDO NADA HASTA QUE ME LO PIDAS» Y EL INFORME SEGUÍA SALIENDO (misión asistente-diario-20261220, Y3).
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 206, mensajes 1271–1272). Sobre el informe diario de Rendimiento que le llega por WhatsApp, el dueño
 * escribió «No me mandes más yo te lo pido cuando lo necesito» y el asistente contestó «Me lo anoto. No te mando nada hasta que me lo pidas.».
 * Anotarlo en la memoria (`guardar_en_contexto`) no frena nada: `informes-pendientes` no consultaba ninguna preferencia y el admin siguió mandando
 * el informe a las 8:30. La promesa era falsa.
 *
 * Ahora el corte existe (la tarjeta `proponer_avisos_por_whatsapp` con `informes_diarios=false`). Esta guarda de veracidad atrapa la promesa que NO
 * va acompañada de esa tarjeta: un único reintento con la nota que pide proponerla (o decir que siguen llegando) y, si insiste, la oración se
 * reemplaza por la verdad.
 *
 * Convive con la guarda `anotacion` («Me lo anoto» sin guardar nada): cada una cambia SÓLO sus oraciones, así que no se duplica texto.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class DejarDeMandarIaHelper
{
    /** Identificador de la guarda en AsistenteIaService::GUARDAS_DE_VERACIDAD. */
    const GUARDA = 'dejar_de_mandar';

    /** El aviso que reemplaza la promesa falsa. */
    const TEXTO_HONESTO = 'Los informes diarios te siguen llegando por WhatsApp: si querés que deje de mandártelos, decime y te dejo la tarjeta para cortarlos.';

    /**
     * «No te mando más», «no te mando nada», «dejo de mandarte», «ya no te llegan los informes», «no te lo mando más», sobre el texto normalizado
     * (minúsculas, sin tildes ni signos).
     */
    const PROMETE_DEJAR_DE_MANDAR = '/\bno te (?:lo |la |los |las )?(?:mando|envio|voy a mandar|voy a enviar) (?:mas|nada)(?=$| hasta\b| salvo\b| mientras\b| cuando\b| mas\b| nada\b| por whatsapp\b| mensajes?\b| (?:los |el |las |la )?(?:informes?|resumenes|resumen|reportes?)\b)|\bdejo de (?:mandarte|enviarte)(?=$| nada\b| mensajes?\b| (?:los |el |las |la )?(?:informes?|resumenes|resumen|reportes?)\b)|\bya no te (?:llega|llegan) (?:nada\b|mas (?:nada|mensajes)\b|(?:los |el |las |la )?(?:informes?|resumenes|resumen|reportes?|mensajes?)\b)|\bno vas a (?:recibir|volver a recibir) (?:mas )?(?:nada|los informes|el informe)\b/';

    /** Lo que, antes en la oración, desarma la promesa: un condicional o una oferta («si querés, no te lo mando más»). */
    const DESARMA = '/(?:^|\s)(?:si|cuando|queres que|quieres que|puedo|podria|para que)\s/';

    /**
     * true si el texto promete dejar de mandar y el turno no dejó la tarjeta que lo hace, y los informes no están ya cortados.
     *
     * @param  string  $saneado  El texto ya saneado.
     * @param  AiMessage  $assistant_message
     * @param  User|null  $dueno  El dueño de la charla (para saber si los informes ya están cortados).
     * @return bool
     */
    public static function promete_sin_cortar($saneado, AiMessage $assistant_message, $dueno)
    {
        if (! self::promete_dejar_de_mandar($saneado)) {
            return false;
        }

        if (self::hay_tarjeta_que_corta($assistant_message)) {
            return false;
        }

        // Con los informes ya apagados, «no te mando nada» es verdad.
        return ! ($dueno instanceof User && ! AvisosDelDuenoIaHelper::informes_por_whatsapp($dueno)['activo']);
    }

    /**
     * true si alguna oración promete dejar de mandar.
     *
     * @param  string  $saneado
     * @return bool
     */
    public static function promete_dejar_de_mandar($saneado)
    {
        return VeracidadDelTurnoIaHelper::alguna_oracion($saneado, function ($oracion) {
            return self::oracion_promete($oracion);
        });
    }

    /**
     * La nota del reintento.
     *
     * @return string
     */
    public static function nota_para_reintentar()
    {
        return '[El sistema revisó tu respuesta: Prometiste dejar de mandar los informes sin hacerlo: anotarlo no los frena. '
            . 'Proponé proponer_avisos_por_whatsapp con informes_diarios=false, o decí que siguen llegando. '
            . VeracidadDelTurnoIaHelper::FRASE_DE_LA_RESPUESTA_COMPLETA;
    }

    /**
     * El texto sin las oraciones que prometen dejar de mandar, con el aviso verdadero.
     *
     * @param  string  $texto
     * @return string
     */
    public static function sin_la_promesa($texto)
    {
        return VeracidadDelTurnoIaHelper::sin_las_oraciones($texto, function ($oracion) {
            return self::oracion_promete($oracion);
        }, self::TEXTO_HONESTO);
    }

    /**
     * true si el mensaje tiene una tarjeta de avisos del dueño que apaga los informes diarios (en cualquier estado: queda esperando el sí).
     *
     * @param  AiMessage  $assistant_message
     * @return bool
     */
    protected static function hay_tarjeta_que_corta(AiMessage $assistant_message)
    {
        foreach (AiMessageAction::where('ai_message_id', $assistant_message->id)->where('tipo', AiMessageAction::TIPO_AVISOS_DEL_DUENO)->get() as $accion) {

            $datos = is_array($accion->datos) ? $accion->datos : [];

            if (isset($datos['cambios']) && is_array($datos['cambios'])
                && array_key_exists('informes_diarios', $datos['cambios']) && $datos['cambios']['informes_diarios'] === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * true si la oración promete dejar de mandar (y no lo ofrece, lo pregunta ni lo condiciona).
     *
     * @param  string  $oracion
     * @return bool
     */
    protected static function oracion_promete($oracion)
    {
        if (VeracidadDelTurnoIaHelper::es_pregunta($oracion)) {
            return false;
        }

        $n = VeracidadDelTurnoIaHelper::normalizar($oracion);

        if (! preg_match(self::PROMETE_DEJAR_DE_MANDAR, $n, $coincidencia, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        return ! preg_match(self::DESARMA, ' ' . substr($n, 0, $coincidencia[0][1]));
    }
}
