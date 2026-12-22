<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use Illuminate\Support\Str;

/**
 * Reconocer el contestador automático de otra empresa SIN llamar a la IA (misión asistente-diario-20261222, AA8).
 *
 * 🔴 EL CASO REAL (mensajes 1379 y 1380): al aviso de un pedido le respondió el contestador de otra empresa y, con el
 * saldo del plan agotado, se le contestó «Llegaste al límite de tu plan». Con saldo lo resuelve el modelo (la consigna
 * ya lo pide); sin saldo el modelo no corre, así que hace falta una detección determinística.
 *
 * Es CONSERVADORA: se piden al menos DOS frases distintas de una lista cerrada de contestador. Una sola («nuestro
 * horario de atención es de 9 a 18») puede ser el dueño escribiendo algo para cargar.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados ni union types.
 */
class RespuestaAutomaticaIaHelper
{
    /** Lo que va en `error_mensaje` del assistant que no se contestó; con esto el admin lo lee como `solo_sistema`. */
    const MARCA = 'respuesta_automatica_sin_contestar';

    /** Lo que queda anotado en el panel del asistente. */
    const NOTA = 'No se contestó: era una respuesta automática de otra empresa.';

    /** Un contestador es corto; un texto más largo que esto no se toma como tal. */
    const LARGO_MAXIMO = 600;

    /** Cuántas señales distintas hacen falta. */
    const SENALES_MINIMAS = 2;

    /** Las frases de contestador, sobre el texto en minúsculas y sin tildes. Cada patrón cuenta una sola vez. */
    const SENALES = [
        '/gracias\s+por\s+(?:contactarte|contactarnos|comunicarte|comunicarse|escribirnos|tu\s+mensaje|su\s+mensaje)/',
        '/horario\s+de\s+atencion/',
        '/nos\s+pondremos\s+en\s+contacto/',
        '/a\s+la\s+brevedad/',
        '/en\s+cuanto\s+(?:volvamos|podamos|estemos)/',
        '/respuesta\s+automatica/',
        '/mensaje\s+automatico/',
        '/fuera\s+(?:del|de)\s+horario/',
        '/en\s+este\s+momento\s+no\s+(?:podemos|estamos)/',
    ];

    /**
     * ¿El texto es una respuesta automática de otra empresa? El llamador ya descarta los mensajes con imágenes.
     *
     * @param  string  $texto
     * @return bool
     */
    public static function es_respuesta_automatica($texto): bool
    {
        $texto = trim((string) $texto);

        if ($texto === '' || mb_strlen($texto, 'UTF-8') > self::LARGO_MAXIMO) {

            return false;
        }

        $simple = Str::ascii(mb_strtolower($texto, 'UTF-8'));
        $senales = 0;

        foreach (self::SENALES as $patron) {

            if (preg_match($patron, $simple) === 1) {

                $senales++;
            }
        }

        return $senales >= self::SENALES_MINIMAS;
    }
}
