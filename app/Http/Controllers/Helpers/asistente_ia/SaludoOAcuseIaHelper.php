<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

/**
 * ¿El mensaje de la persona es SÓLO una cortesía (un saludo, un acuse de recibo, un «gracias», un emoji)?
 * Misión asistente-diario-20261201 (P4).
 *
 * 🔴 EL CASO REAL (San Blas, WhatsApp): el dueño contestó «Buenas» a una pregunta del onboarding que había salido por
 * plantilla; el turno le entregó la pregunta guardada y el modelo la volvió a escribir entera, y a cada «Bueno» o «Que
 * bueno» siguiente la repreguntaba. Un detector compartido: lo usan la entrega de resultados de tareas (no llamar
 * al modelo) y el onboarding (no repreguntar).
 *
 * Es una lista cerrada y conservadora: apenas hay una palabra que no es de cortesía («Dale, cargale 4», «Si, con
 * Ferrum», «Hola, perdón la demora») NO es sólo una cortesía.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class SaludoOAcuseIaHelper
{
    /** Largo máximo (en caracteres) de un mensaje que puede ser sólo una cortesía. */
    const LARGO_MAXIMO = 40;

    /**
     * Las cortesías, normalizadas (minúscula, sin tildes). Las más largas primero: la expresión prueba en orden.
     *
     * @var array<int, string>
     */
    const CORTESIAS = [
        'muchas gracias', 'mil gracias', 'buenas tardes', 'buenas noches', 'buenos dias', 'buen dia', 'como estas',
        'como andas', 'como va', 'que tal', 'que bueno', 'ah bueno', 'entendido', 'buenisimo', 'excelente', 'perfecto',
        'barbaro', 'gracias', 'genial', 'de una', 'buenas', 'holis', 'hola', 'okey', 'okis', 'oka', 'ok', 'dale', 'bueno',
        'joya', 'listo', 'siii', 'sii', 'si',
    ];

    /**
     * true si TODO el texto es una secuencia de cortesías (o sólo emojis).
     *
     * @param  string  $texto  Lo que escribió la persona.
     * @return bool
     */
    public static function es_saludo_o_acuse($texto)
    {
        $texto = trim((string) $texto);

        if ($texto === '' || mb_strlen($texto, 'UTF-8') > self::LARGO_MAXIMO) {
            return false;
        }

        $normalizado = mb_strtolower($texto, 'UTF-8');

        $normalizado = strtr($normalizado, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);

        /* Sin puntuación ni emojis: sólo letras y números, con un solo espacio entre palabras. */
        $normalizado = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^a-z0-9ñ]+/u', ' ', $normalizado)));

        /* Sólo emojis (un 👍): no queda ninguna letra, pero había un emoji y ninguna pregunta. */
        if ($normalizado === '') {
            return preg_match('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}]/u', $texto) === 1
                && mb_strpos($texto, '?') === false;
        }

        $alternativas = implode('|', array_map(function ($cortesia) {
            return preg_quote($cortesia, '/');
        }, self::CORTESIAS));

        return preg_match('/^(?:' . $alternativas . ')(?: (?:' . $alternativas . '))*$/u', $normalizado) === 1;
    }
}
