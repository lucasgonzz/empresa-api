<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

/**
 * «Ya quedó» sin haber mirado (misión asistente-diario-20261215, U5, R5).
 *
 * 🔴 EL CASO REAL (Ferre Total, 14/12/2026, conv 180, msgs 1178–1181): Pablo escribió «06391 necesito poner stock en 0». El asistente contestó «ya quedó
 * en 0» SIN llamar a ninguna herramienta: se apoyó en la tarjeta que Pablo había confirmado tres horas antes y el stock real era 32.266,5. La guarda de las
 * cifras (CifrasDeArticulosIaHelper) no disparó: el 0 lo había escrito la persona, y lo que escribe la persona cuenta como respaldo.
 *
 * Esta guarda SÓLO REINTENTA, y sólo con los cuatro hechos del turno a la vez: la persona pidió FIJAR un stock (la palabra «stock», un verbo de poner/dejar/
 * ajustar y un número o «cero»), el texto dice que ya quedó/está/estaba en N, el turno no pidió NINGUNA herramienta y no hubo una confirmación
 * determinista (ahí el turno cuenta lo que el sistema acaba de hacer). La nota pide consultar el stock actual y, si no coincide con lo pedido, armar el
 * ajuste. Si el reintento insiste, el texto queda como está: no se agrega ningún aviso. Ante la duda no dispara (en corridas anteriores se retiraron
 * guardas de texto por falsos positivos).
 *
 * PHP 7.4: sin match, str_contains ni argumentos nombrados.
 */
class StockYaQuedoIaHelper
{
    /** El verbo con el que se pide dejar un stock en un valor (poner, dejar, ajustar, fijar, cambiar), ya normalizado. */
    const VERBO_DE_FIJAR = '/\b(?:pon\w*|dej\w*|ajust\w*|fij\w*|cambi\w*)\b/';

    /** «Ya quedó / está / estaba / queda en N» y «ya lo dejé / puse / fijé en N», ya normalizado. */
    const YA_QUEDO = '/\bya (?:quedo|queda|esta|estaba|(?:lo|la) (?:deje|puse|fije|ajuste|cambie))\b.{0,40}\ben (?:cero|\d)/';

    /** Lo que vuelve a una oración futura, condicional u ofrecimiento (no cuenta algo ya hecho), ya normalizado. */
    const DESARMA = '/(?:^|\s)(?:si|cuando|queres|puedo|podria|va a|voy a|vas a|quedara|quedaria|para que)\s/';

    /**
     * true si el pedido es fijar el stock de un artículo en un valor: la palabra «stock», un verbo de poner/dejar/ajustar y un número o «cero».
     * Una pregunta no lo es.
     *
     * @param  string  $pedido  Lo que escribió la persona.
     * @return bool
     */
    public static function pidio_fijar_el_stock($pedido): bool
    {
        if (preg_match('/[?¿]/u', (string) $pedido)) {

            return false;
        }

        $normalizado = VeracidadDelTurnoIaHelper::normalizar($pedido);

        return preg_match('/\bstock\b/', $normalizado) === 1
            && preg_match(self::VERBO_DE_FIJAR, $normalizado) === 1
            && preg_match('/\b(?:cero|\d+)\b/', $normalizado) === 1;
    }

    /**
     * true si alguna oración del texto dice que el stock YA quedó / está / estaba en un valor.
     *
     * @param  string  $texto  El texto final, saneado (lo que leería la persona).
     * @return bool
     */
    public static function dice_que_ya_quedo($texto): bool
    {
        return VeracidadDelTurnoIaHelper::alguna_oracion($texto, function ($oracion) {

            if (VeracidadDelTurnoIaHelper::es_pregunta($oracion)) {

                return false;
            }

            $normalizada = VeracidadDelTurnoIaHelper::normalizar($oracion);

            return preg_match(self::DESARMA, ' ' . $normalizada) !== 1 && preg_match(self::YA_QUEDO, $normalizada) === 1;
        });
    }

    /**
     * true si el turno tiene que reintentarse: pidió fijar un stock, el texto dice que ya quedó, el turno no pidió ninguna herramienta y no hubo
     * confirmación determinista.
     *
     * @param  string  $pedido  Lo que escribió la persona.
     * @param  string  $texto  El texto final, saneado.
     * @param  array<int, string>  $herramientas_pedidas  Las herramientas que el modelo pidió en el turno.
     * @param  bool  $hubo_confirmacion_determinista
     * @return bool
     */
    public static function debe_reintentar($pedido, $texto, array $herramientas_pedidas, $hubo_confirmacion_determinista): bool
    {
        return !$hubo_confirmacion_determinista
            && !count($herramientas_pedidas)
            && self::pidio_fijar_el_stock($pedido)
            && self::dice_que_ya_quedo($texto);
    }

    /**
     * La nota que viaja como turno de la persona en el reintento.
     *
     * @return string
     */
    public static function nota_para_reintentar(): string
    {
        return '[El sistema revisó tu respuesta: decís que el stock ya quedó como pidió la persona, pero en este turno no consultaste ni cambiaste nada: eso no lo podés saber '
            . '(puede venir de una tarjeta de antes y el stock real ser otro). Consultá el stock actual del artículo con la herramienta de consulta (consultar_stock_por_deposito o '
            . 'buscar_ficha_de_articulo) y contale el valor real; si no coincide con lo que pidió, armá el ajuste con la herramienta proponer_ que corresponde (proponer_stock_en_deposito). '
            . 'No le menciones este aviso a la persona.]';
    }
}
