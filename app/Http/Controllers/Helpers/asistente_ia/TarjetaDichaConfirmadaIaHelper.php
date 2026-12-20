<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageAction;

/**
 * «YA DEJÉ CONFIRMADA UNA TARJETA» CON LA TARJETA TODAVÍA EN `propuesta` (misión asistente-diario-20261220, Y2).
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 210, mensajes 1241–1244). El asistente dejó la tarjeta del gasto (en `propuesta`: espera el sí del
 * dueño) y escribió «Ya dejé confirmada una tarjeta». Después la tarjeta quedó `reemplazada` por la corrección de Pablo. Dos palabras
 * contradictorias («dejé» y «confirmada») en una persona que lee «confirmada» y no toca nada: el gasto no se cargó.
 *
 * La guarda de carga (`afirma_una_carga_que_no_se_hizo`) salía con '' en cuanto el texto nombraba la tarjeta con alguna propuesta en el mensaje:
 * la palabra «tarjeta» abría la puerta aunque el texto dijera «confirmada» (clase §6112, el escape de la guarda era la puerta).
 *
 * A diferencia de las demás guardas de veracidad, ESTA NO REINTENTA: la verdad se sabe (la acción está en `propuesta`) y la corrección es una
 * sustitución determinista de dos o tres palabras, así que no gasta el único reintento del turno. Corrige sólo en el texto final.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class TarjetaDichaConfirmadaIaHelper
{
    /** Identificador de la guarda en AsistenteIaService::GUARDAS_DE_VERACIDAD. */
    const GUARDA = 'tarjeta_dicha_confirmada';

    /** «Dejé confirmada una tarjeta», sobre el texto original (insensible a mayúsculas y a la tilde de «dejé»). */
    const DEJE_CONFIRMADA = '/\b(dej[eé]) confirmad([ao])s? (una|la|esa|esta|las|esas|estas|dos|tres) (tarjetas?)\b/iu';

    /** «La tarjeta quedó confirmada», «la tarjeta ya quedó confirmada», «la tarjeta está confirmada». */
    const TARJETA_QUEDO_CONFIRMADA = '/\b(tarjetas?) (?:ya )?(qued[oó]|quedaron|est[aá]|est[aá]n) (?:ya )?confirmad[ao]s?\b/iu';

    /** «Ya confirmé la tarjeta». */
    const CONFIRME_LA_TARJETA = '/\b(?:ya )?confirm[eé] (una|la|esa|esta|las|esas|estas) (tarjetas?)\b/iu';

    /**
     * true si el texto dice que una tarjeta quedó confirmada y el mensaje tiene alguna acción en `propuesta` y ninguna confirmada ni en curso.
     *
     * @param  string  $saneado  El texto ya saneado.
     * @param  AiMessage  $assistant_message
     * @return bool
     */
    public static function dice_confirmada_una_propuesta($saneado, AiMessage $assistant_message)
    {
        if (self::sin_lo_confirmado($saneado) === (string) $saneado) {
            return false;
        }

        $estados = AiMessageAction::where('ai_message_id', $assistant_message->id)->pluck('estado')->all();

        if (in_array(AiMessageAction::ESTADO_CONFIRMADA, $estados, true) || in_array(AiMessageAction::ESTADO_EN_CURSO, $estados, true)) {
            return false;
        }

        return in_array(AiMessageAction::ESTADO_PROPUESTA, $estados, true);
    }

    /**
     * El texto con «confirmada» cambiado por la verdad: «dejé confirmada una tarjeta» → «dejé una tarjeta para confirmar»;
     * «la tarjeta quedó confirmada» → «la tarjeta quedó para confirmar»; «ya confirmé la tarjeta» → «dejé la tarjeta para confirmar».
     *
     * @param  string  $texto
     * @return string
     */
    public static function sin_lo_confirmado($texto)
    {
        $texto = (string) $texto;

        $texto = (string) preg_replace(self::DEJE_CONFIRMADA, '$1 $3 $4 para confirmar', $texto);
        $texto = (string) preg_replace(self::TARJETA_QUEDO_CONFIRMADA, '$1 $2 para confirmar', $texto);

        // «Ya confirmé la tarjeta» → «Dejé la tarjeta para confirmar» (la mayúscula del comienzo de la oración se conserva).
        return (string) preg_replace_callback(self::CONFIRME_LA_TARJETA, function ($coincidencia) {

            $arranque = mb_substr($coincidencia[0], 0, 1);

            return (mb_strtoupper($arranque) === $arranque ? 'Dejé' : 'dejé') . ' ' . $coincidencia[1] . ' ' . $coincidencia[2] . ' para confirmar';
        }, $texto);
    }
}
