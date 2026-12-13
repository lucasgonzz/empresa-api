<?php

namespace App\Http\Controllers\Helpers;

use App\Models\WhatsappChatMessage;
use Carbon\Carbon;

/**
 * Lo último que escribió una PERSONA del negocio en un chat de WhatsApp, y la guarda que impide que el agente de IA lo contradiga
 * (misión asistente-diario-20261213-b, N6).
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 139): el cliente preguntó por un artículo, el agente dijo que no había stock y que lo consultaba con
 * el equipo; 21 minutos después un empleado escribió desde el celular «tenemos cuantos necesitas». Como la pausa por persona es de 10
 * minutos, cuando el cliente repreguntó «¿cuánto salen?» el agente ya estaba activo y contestó «sin stock… lo consulto con el equipo»:
 * contradijo al empleado delante del cliente. El bloque del catálogo («SIN STOCK … decile que no hay stock») va al FINAL del último turno
 * y quedó más cerca de la respuesta que la consigna del prompt, así que ganó.
 *
 * Dos defensas, las dos con la misma ventana (VENTANA_HORAS):
 *  1. una nota al final del último turno del cliente (DESPUÉS del catálogo) con lo que dijo la persona y que eso vale por encima del catálogo;
 *  2. una guarda determinista: si la persona afirmó que hay y la respuesta del modelo niega o deriva el stock, no se contesta (el chat
 *     queda para quien ya lo atiende). Es el lado seguro: callar una respuesta legítima cuesta menos que contradecir al comercio.
 *
 * Los textos no se reescriben nunca: la guarda sólo decide si la respuesta sale o no.
 *
 * IMPORTANTE (PHP 7.4): sin sintaxis de PHP 8.
 */
class WhatsappLoQueDijoElComercioHelper
{
    /**
     * Cuántas horas vale lo que escribió la persona. Es la vuelta atrás de toda la misión: en 0 no hay nota ni guarda.
     */
    const VENTANA_HORAS = 3;

    /** Cuántos caracteres de lo que escribió la persona viajan al modelo. */
    const MAX_CARACTERES = 300;

    /**
     * Palabras con las que una persona afirma que hay mercadería («tenemos», «hay», «lo conseguimos»…).
     */
    const PATRON_AFIRMA_DISPONIBILIDAD = '/\b(tenemos|hay|lo conseguimos|contamos con|tengo)\b/iu';

    /**
     * Frases con las que una respuesta niega el stock o lo deriva al equipo («sin stock», «lo consulto con el equipo»…).
     */
    const PATRON_NIEGA_O_DERIVA = '/sin stock|no (hay|tenemos|tengo) (stock|de ese|ese|esa)|agotad[oa]|no (lo|la|los|las) tenemos|lo consulto con el equipo|te lo consulto|consultarlo con el equipo|ver si se puede conseguir/iu';

    /**
     * ¿El mensaje lo escribió una PERSONA del negocio en este chat (y no el agente de IA ni el cliente)?
     * Sí si es saliente y su origen es manual, del celular o importado del historial, o si es un borrador de la IA que una persona editó
     * (`source = ia` con `sent_by_user_id`).
     *
     * @param  WhatsappChatMessage  $message
     * @return bool
     */
    public static function es_de_una_persona(WhatsappChatMessage $message)
    {
        if ($message->direction !== 'out') {

            return false;
        }

        if (in_array((string) $message->source, ['manual', 'celular', 'historial'], true)) {

            return true;
        }

        return (string) $message->source === 'ia' && !is_null($message->sent_by_user_id);
    }

    /**
     * Lo último que dijo el negocio en el historial del turno, si lo dijo una persona hace poco.
     *
     * Vale sólo si el saliente MÁS RECIENTE del historial es de una persona (si después contestó el agente, la persona ya no es lo último
     * que se le dijo al cliente) y tiene a lo sumo VENTANA_HORAS horas.
     *
     * @param  \Illuminate\Support\Collection  $history  Mensajes del chat, del más viejo al más nuevo.
     * @return array|null  ['texto' => string (hasta MAX_CARACTERES), 'minutos' => int] o null.
     */
    public static function ultimo_dicho($history)
    {
        $ultimo_saliente = null;

        foreach ($history as $message) {

            if ($message->direction === 'out' && trim((string) $message->body) !== '') {

                $ultimo_saliente = $message;
            }
        }

        if (is_null($ultimo_saliente) || !self::es_de_una_persona($ultimo_saliente) || is_null($ultimo_saliente->created_at)) {

            return null;
        }

        $minutos = (int) Carbon::now()->diffInMinutes($ultimo_saliente->created_at);

        if ($minutos > self::VENTANA_HORAS * 60) {

            return null;
        }

        $texto = trim((string) preg_replace('/\s+/u', ' ', (string) $ultimo_saliente->body));

        return ['texto' => mb_substr($texto, 0, self::MAX_CARACTERES, 'UTF-8'), 'minutos' => $minutos];
    }

    /**
     * La nota que va al final del último turno del cliente, después del catálogo. Vacía si nadie del negocio habló hace poco.
     *
     * @param  array|null  $ultimo_dicho  Lo que devolvió ultimo_dicho().
     * @return string
     */
    public static function nota_del_turno($ultimo_dicho)
    {
        if (is_null($ultimo_dicho)) {

            return '';
        }

        return '[Nota interna del sistema, el cliente no la ve] Lo último que escribió una persona del negocio en este chat (hace '
            . $ultimo_dicho['minutos'] . ' min): «' . $ultimo_dicho['texto'] . '». Vale por encima del catálogo: si dijo que hay o que lo consigue, '
            . 'no digas que no hay stock ni que lo consultás con el equipo; seguí desde ahí (precio, cantidad) o no hables del stock.';
    }

    /**
     * ¿El texto afirma que hay mercadería? Cuenta «tenemos», «hay», «lo conseguimos»… salvo cuando una negación («no», «ya no») está
     * en las dos palabras anteriores («no hay», «ya no tenemos»).
     *
     * @param  string  $texto
     * @return bool
     */
    public static function afirma_disponibilidad($texto)
    {
        $texto = (string) $texto;

        if (!preg_match_all(self::PATRON_AFIRMA_DISPONIBILIDAD, $texto, $encontrados, PREG_OFFSET_CAPTURE)) {

            return false;
        }

        foreach ($encontrados[0] as $encontrado) {

            // Las dos palabras que preceden a la que afirma.
            $anterior = substr($texto, 0, $encontrado[1]);

            preg_match_all('/[\p{L}\p{N}]+/u', $anterior, $palabras);

            $previas = array_slice($palabras[0], -2);

            $negada = false;

            foreach ($previas as $palabra) {

                if (mb_strtolower($palabra, 'UTF-8') === 'no') {

                    $negada = true;
                }
            }

            if (!$negada) {

                return true;
            }
        }

        return false;
    }

    /**
     * ¿La respuesta niega el stock o lo deriva al equipo?
     *
     * @param  string  $respuesta
     * @return bool
     */
    public static function niega_o_deriva_el_stock($respuesta)
    {
        return preg_match(self::PATRON_NIEGA_O_DERIVA, (string) $respuesta) === 1;
    }

    /**
     * La guarda: ¿la respuesta del modelo contradice lo que dijo la persona del negocio?
     * Sí cuando la persona afirmó que hay y la respuesta niega o deriva el stock.
     *
     * @param  array|null  $ultimo_dicho  Lo que devolvió ultimo_dicho().
     * @param  string  $respuesta  El texto que iba a salir.
     * @return bool
     */
    public static function contradice($ultimo_dicho, $respuesta)
    {
        if (is_null($ultimo_dicho)) {

            return false;
        }

        return self::afirma_disponibilidad($ultimo_dicho['texto']) && self::niega_o_deriva_el_stock($respuesta);
    }
}
