<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

/**
 * Cuándo un mensaje de la persona se refiere a la foto de un listado que mandó antes (misión
 * asistente-diario-20261217, unidad A2, W2 y W3). Es un helper PURO: sólo mira el texto.
 *
 * 🔴 EL CASO REAL. En una carga por listado el dueño dijo «Vamos con otro artículo» y el clasificador de temas abrió un
 * hilo nuevo, donde el modelo ya no tenía la foto; otro día preguntó «Cual articulo sigue?» seis mensajes y 16 minutos
 * después de la foto, que ya había dejado de viajar. En los dos casos el modelo completó de memoria.
 *
 * Dos formas de referirse al listado:
 *  - mencionar la foto: «la imagen / foto / listado / planilla que te pasé», «fijate en la imagen», «del listado»,
 *    «la columna…»;
 *  - pedir el siguiente: «cuál (artículo) sigue», «el que sigue», «vamos / sigamos / pasemos con otro / el siguiente /
 *    el próximo (artículo / producto / renglón)».
 * Quedan afuera a propósito «otro tema», «otra cosa» y «otra consulta»: eso es cambiar de asunto.
 *
 * Una frase que no es ninguna de las dos no cambia nada de lo que ya se hacía (es el lado seguro).
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class ReferenciaALaFotoIaHelper
{
    /**
     * true si el texto nombra la foto, imagen, listado o planilla que la persona mandó antes.
     *
     * @param  string|null  $texto
     * @return bool
     */
    public static function menciona_la_foto($texto)
    {
        $n = self::normalizar($texto);

        if ($n === '') {

            return false;
        }

        $formas = [
            // «la imagen que te pasé», «el listado que te mandé», «las fotos que te envié».
            '/\b(?:imagen|imagenes|foto|fotos|listado|planilla)\b[^.?!]{0,40}\bque te (?:pase|paso|mande|mando|envie|envio)\b/',
            // «fijate en la imagen», «mirá la foto».
            '/\b(?:fijate|mira|miralo|mirala)\b[^.?!]{0,12}\b(?:la|el|esa|esta) (?:imagen|foto|listado|planilla)\b/',
            // «del listado», «en el listado», «de la planilla».
            '/\b(?:del|en el|de la|en la) (?:listado|planilla)\b/',
            // «la columna donde…».
            '/\bla columna\b/',
        ];

        foreach ($formas as $forma) {

            if (preg_match($forma, $n)) {

                return true;
            }
        }

        return false;
    }

    /**
     * true si el texto pide seguir con el que viene en el listado: «cuál artículo sigue», «el que sigue»,
     * «vamos con otro artículo», «pasemos con el siguiente».
     *
     * @param  string|null  $texto
     * @return bool
     */
    public static function pide_el_siguiente($texto)
    {
        $n = self::normalizar($texto);

        if ($n === '') {

            return false;
        }

        $formas = [
            // «cuál sigue», «cuál artículo sigue», «cuáles siguen».
            '/\bcual(?:es)? (?:(?:articulo|producto|renglon|item|vino)s? )?sigu(?:e|en)\b/',
            // «el que sigue», «la que sigue».
            '/\b(?:el|la) que sigue\b/',
            // «vamos con otro artículo», «sigamos con el siguiente», «pasemos con el próximo» (o sin el sustantivo).
            '/^(?:(?:bueno|dale|ok|listo|ahora) )?(?:vamos|sigamos|seguimos|pasemos|pasamos|continuemos) (?:con|al|a) (?:(?:el|la) )?(?:otro|otra|siguiente|proximo|proxima)(?: (?:articulo|producto|renglon|item))?$/',
        ];

        foreach ($formas as $forma) {

            if (preg_match($forma, $n)) {

                return true;
            }
        }

        return false;
    }

    /**
     * true si el texto es cualquiera de las dos referencias.
     *
     * @param  string|null  $texto
     * @return bool
     */
    public static function se_refiere_al_listado($texto)
    {
        return self::menciona_la_foto($texto) || self::pide_el_siguiente($texto);
    }

    /**
     * El texto en minúsculas, sin tildes, sin signos y con los espacios colapsados.
     *
     * @param  string|null  $texto
     * @return string
     */
    protected static function normalizar($texto)
    {
        $texto = strtr(mb_strtolower(trim((string) $texto)), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        $texto = preg_replace('/[^a-z0-9.?!]+/u', ' ', $texto);

        // Los signos de cierre se sacan del final para poder anclar la frase corta.
        $texto = preg_replace('/[.?!\s]+$/', '', (string) $texto);

        return trim(preg_replace('/\s+/', ' ', (string) $texto));
    }
}
