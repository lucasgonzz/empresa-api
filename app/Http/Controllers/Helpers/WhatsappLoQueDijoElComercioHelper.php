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
 * Dos defensas, las dos con la misma ventana (VENTANA_MINUTOS, ronda 2: 60 minutos):
 *  1. una nota al final del último turno del cliente (DESPUÉS del catálogo) con lo que dijo la persona y que eso vale por encima del catálogo;
 *  2. una guarda determinista: si la persona afirmó que hay y la respuesta del modelo niega o deriva el stock SOBRE EL MISMO ARTÍCULO (ronda
 *     2, revisión 1: medidas en común —3 1/2, 14x2— o, sin medidas, palabras de producto), no se contesta y el chat queda para quien ya lo
 *     atiende. Una frase que no afirma stock («hay que esperar», «tengo que fijarme»), otro artículo, un comprobante de Ventas o el paso de
 *     la hora no callan al agente.
 *
 * Los textos no se reescriben nunca: la guarda sólo decide si la respuesta sale o no.
 *
 * IMPORTANTE (PHP 7.4): sin sintaxis de PHP 8.
 */
class WhatsappLoQueDijoElComercioHelper
{
    /**
     * Cuántos minutos vale lo que escribió la persona (ronda 2: eran 3 horas y callaba de más). Es la vuelta atrás de toda la misión: en
     * 0 no hay nota ni guarda.
     */
    const VENTANA_MINUTOS = 60;

    /** Palabras de conversación que no identifican un producto. */
    const PALABRAS_QUE_NO_SON_PRODUCTO = [
        'hola', 'genial', 'tenemos', 'tienen', 'tenes', 'tengo', 'cuantos', 'cuanto', 'necesitas', 'necesito', 'gracias', 'buen', 'buenas',
        'dias', 'tarde', 'noche', 'para', 'como', 'pero', 'todo', 'todos', 'esta', 'este', 'ese', 'esa', 'eso', 'algo', 'sale', 'salen',
        'precio', 'stock', 'quiero', 'queria', 'favor', 'disponible', 'consulto', 'consultar', 'equipo', 'confirmo', 'figura', 'cargado',
        'ahora', 'articulo', 'modelo', 'dale', 'avisame', 'aviso', 'queres', 'puedo', 'podes', 'hace', 'hay', 'que', 'con', 'por',
    ];

    /** Cuántos caracteres de lo que escribió la persona viajan al modelo. */
    const MAX_CARACTERES = 300;

    /**
     * Palabras con las que una persona afirma que hay mercadería («tenemos», «hay», «lo conseguimos»…).
     */
    const PATRON_AFIRMA_DISPONIBILIDAD = '/\b(tenemos|hay(?!\s+que\b)|lo conseguimos|contamos con|tengo(?!\s+que\b))\b/iu';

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
     * que se le dijo al cliente) y tiene a lo sumo VENTANA_MINUTOS minutos. No cuentan los mensajes sin texto ni un comprobante mandado
     * desde Ventas (`manual` con `media_type = document`, como lo excluye la pausa por persona en WhatsappChatHelper).
     *
     * @param  \Illuminate\Support\Collection  $history  Mensajes del chat, del más viejo al más nuevo.
     * @return array|null  ['texto', 'minutos', 'tema' (lo que preguntó el cliente antes de que la persona hablara), 'pendiente' (lo que el
     *                     cliente escribió después)] o null.
     */
    public static function ultimo_dicho($history)
    {
        $mensajes = array_values($history instanceof \Illuminate\Support\Collection ? $history->all() : (array) $history);

        $posicion = null;

        foreach ($mensajes as $i => $message) {

            if ($message->direction === 'out' && trim((string) $message->body) !== '' && !self::es_comprobante($message)) {

                $posicion = $i;
            }
        }

        if (is_null($posicion)) {

            return null;
        }

        $ultimo_saliente = $mensajes[$posicion];

        if (!self::es_de_una_persona($ultimo_saliente) || is_null($ultimo_saliente->created_at)) {

            return null;
        }

        $minutos = (int) Carbon::now()->diffInMinutes($ultimo_saliente->created_at);

        if ($minutos > self::VENTANA_MINUTOS) {

            return null;
        }

        $texto = trim((string) preg_replace('/\s+/u', ' ', (string) $ultimo_saliente->body));

        // Lo que el cliente venía preguntando: el bloque de entrantes más cercano ANTES de lo que dijo la persona.
        $tema = [];

        for ($i = $posicion - 1; $i >= 0; $i--) {

            if ($mensajes[$i]->direction === 'in') {

                array_unshift($tema, (string) $mensajes[$i]->body);

            } elseif (count($tema)) {

                break;
            }
        }

        // Lo que escribió el cliente después y todavía no tiene respuesta.
        $pendiente = [];

        for ($i = $posicion + 1; $i < count($mensajes); $i++) {

            if ($mensajes[$i]->direction === 'in') {

                $pendiente[] = (string) $mensajes[$i]->body;
            }
        }

        return [
            'texto'     => mb_substr($texto, 0, self::MAX_CARACTERES, 'UTF-8'),
            'minutos'   => $minutos,
            'tema'      => implode(' ', $tema),
            'pendiente' => implode(' ', $pendiente),
        ];
    }

    /**
     * ¿Es un comprobante (PDF) mandado desde el modal de Ventas? Queda `manual` con `media_type = document`: no es atender el chat.
     *
     * @param  WhatsappChatMessage  $message
     * @return bool
     */
    protected static function es_comprobante(WhatsappChatMessage $message)
    {
        return (string) $message->source === 'manual' && (string) $message->media_type === 'document';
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
     * Sí cuando la persona afirmó que hay, la respuesta niega o deriva el stock Y las dos hablan del MISMO artículo (mismo_articulo()).
     *
     * @param  array|null  $ultimo_dicho  Lo que devolvió ultimo_dicho().
     * @param  string  $respuesta  El texto que iba a salir.
     * @param  array<int, string>  $nombres_del_catalogo  Los nombres de los artículos que vio el modelo en este turno.
     * @return bool
     */
    public static function contradice($ultimo_dicho, $respuesta, array $nombres_del_catalogo = [])
    {
        if (is_null($ultimo_dicho)) {

            return false;
        }

        return self::afirma_disponibilidad($ultimo_dicho['texto'])
            && self::niega_o_deriva_el_stock($respuesta)
            && self::mismo_articulo($ultimo_dicho, $respuesta, $nombres_del_catalogo);
    }

    /**
     * ¿Lo que dijo la persona y lo que iba a contestar el agente hablan del mismo artículo?
     *
     *  - Con MEDIDAS (tokens con dígitos que no son un precio: «3», «1/2», «14x2») de los dos lados, deciden las medidas: tienen que coincidir
     *    alguna («tornillo 3 1/2» y «tornillo 8x1» son artículos distintos aunque los dos sean tornillos).
     *  - Si el agente no nombra ninguna medida (contesta «ese artículo… sin stock»), se compara con los artículos del catálogo del turno.
     *  - Sin medidas en lo que dijo la persona y su pregunta, deciden las palabras de producto en común (con el catálogo).
     *
     * @param  array  $ultimo_dicho
     * @param  string  $respuesta
     * @param  array<int, string>  $nombres_del_catalogo
     * @return bool
     */
    public static function mismo_articulo($ultimo_dicho, $respuesta, array $nombres_del_catalogo = [])
    {
        $de_la_persona = $ultimo_dicho['texto'] . ' ' . (isset($ultimo_dicho['tema']) ? $ultimo_dicho['tema'] : '');
        $del_agente = $respuesta . ' ' . (isset($ultimo_dicho['pendiente']) ? $ultimo_dicho['pendiente'] : '');
        $del_catalogo = implode(' ', $nombres_del_catalogo);

        $medidas_persona = self::medidas($de_la_persona);
        $medidas_agente = self::medidas($del_agente);

        if (count($medidas_persona) && count($medidas_agente)) {

            return count(array_intersect($medidas_persona, $medidas_agente)) > 0;
        }

        if (count($medidas_persona)) {

            return count(array_intersect($medidas_persona, self::medidas($del_catalogo))) > 0;
        }

        return count(array_intersect(self::palabras_de_producto($de_la_persona), array_merge(self::palabras_de_producto($del_agente), self::palabras_de_producto($del_catalogo)))) > 0;
    }

    /**
     * Los tokens de un texto: minúscula, sin tildes, «14 × 2» como «14x2», sin puntuación en los bordes. Cada uno con su marca de precio.
     *
     * @param  string  $texto
     * @return array<int, array{token: string, precio: bool}>
     */
    protected static function tokens($texto)
    {
        $texto = strtr(mb_strtolower((string) $texto, 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);

        $texto = (string) preg_replace('/(\d)\s*[x×]\s*(?=\d)/u', '$1x', $texto);

        $tokens = [];

        foreach (preg_split('/\s+/u', $texto, -1, PREG_SPLIT_NO_EMPTY) as $crudo) {

            $con_pesos = strpos($crudo, '$') === 0;

            $token = trim($crudo, "\"'.,;:!?¿¡()[]«»\$");

            if ($token === '') {

                continue;
            }

            $es_precio = $con_pesos || preg_match('/^\d{1,3}(?:[.,]\d{3})+(?:[.,]\d+)?$|^\d+[.,]\d{1,2}$/', $token) === 1;

            $tokens[] = ['token' => $token, 'precio' => $es_precio];
        }

        return $tokens;
    }

    /**
     * Las medidas de un texto: tokens con dígitos que no son un precio.
     *
     * @param  string  $texto
     * @return array<int, string>
     */
    protected static function medidas($texto)
    {
        $medidas = [];

        foreach (self::tokens($texto) as $fila) {

            if (!$fila['precio'] && preg_match('/\d/', $fila['token'])) {

                $medidas[] = $fila['token'];
            }
        }

        return array_values(array_unique($medidas));
    }

    /**
     * Las palabras de producto de un texto: sólo letras, de 4 o más, sin las de conversación, con el plural recortado.
     *
     * @param  string  $texto
     * @return array<int, string>
     */
    protected static function palabras_de_producto($texto)
    {
        $palabras = [];

        foreach (self::tokens($texto) as $fila) {

            $token = $fila['token'];

            if (preg_match('/^[a-zñ]{4,}$/u', $token) !== 1 || in_array($token, self::PALABRAS_QUE_NO_SON_PRODUCTO, true)) {

                continue;
            }

            $palabras[] = mb_strlen($token) > 4 && substr($token, -1) === 's' ? substr($token, 0, -1) : $token;
        }

        return array_values(array_unique($palabras));
    }
}
