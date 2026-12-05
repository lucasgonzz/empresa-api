<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

/**
 * «Ahí va la foto» sin foto adjunta (misión asistente-diario-20261205, unidad U10, problema F12).
 *
 * 🔴 EL CASO REAL (San Blas, conv 67-68). La persona pidió la foto de un artículo y el asistente contestó «Ahí va la foto del
 * Nataclor», pero esa respuesta no llevaba ninguna imagen: la foto de un artículo sólo sale si el turno llama a
 * `mostrar_imagenes_de_articulos` (o el artículo no tiene foto, y `adjuntos` queda vacío). `ImagenPrometidaIaHelper` sólo
 * cubre `pedir_imagen` (imágenes generadas) y excluye a propósito «foto del artículo»: nada atajaba esta promesa.
 *
 * Misma mecánica que las demás guardas de veracidad (ver AsistenteIaService::GUARDAS_DE_VERACIDAD): si la respuesta dice que
 * manda una foto y el turno no tiene ningún adjunto, un único reintento con una nota que manda llamar a
 * `mostrar_imagenes_de_articulos` (o decir que no hay foto); y si el reintento tampoco la adjunta, esas oraciones se cambian por
 * un texto verdadero. Los patrones son acotados a propósito: sólo afirmaciones («ahí va», «te paso», «te mando»… + foto), nunca
 * preguntas («¿te paso la foto?») ni negaciones («no tengo foto»).
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class FotoPrometidaIaHelper
{
    /** Identificador de la guarda en AsistenteIaService::GUARDAS_DE_VERACIDAD. */
    const GUARDA = 'foto_prometida';

    /** Lo que se le dice a la persona cuando la respuesta prometió una foto y no hay ninguna adjunta. */
    const TEXTO_HONESTO = 'No te adjunté ninguna foto en este mensaje: puede que ese artículo no tenga foto cargada. Pedímela de nuevo nombrando el artículo.';

    /**
     * Cómo se dice que se manda una foto, sobre el texto normalizado (minúsculas, sin tildes ni signos): un verbo de entrega
     * («ahí va», «acá va», «acá tenés», «acá está», «te paso/mando/dejo/envío/adjunto», «te la/las paso/mando») y, hasta tres
     * palabras después, foto o imagen.
     */
    const PROMETE = '/\b(?:ahi va|aca va|aca tenes|aca esta|te (?:paso|mando|dejo|envio|adjunto)|te las? (?:paso|mando))\b(?: [a-z0-9]+){0,3} (?:fotos?|imagenes|imagen)\b/';

    /**
     * true si alguna oración AFIRMA que manda una foto o una imagen (las preguntas y las negaciones no cuentan).
     *
     * @param  string  $saneado  El texto ya saneado.
     * @return bool
     */
    public static function dice_que_manda_una_foto($saneado)
    {
        return VeracidadDelTurnoIaHelper::alguna_oracion($saneado, function ($oracion) {
            return self::oracion_promete_una_foto($oracion);
        });
    }

    /**
     * La nota del reintento: la respuesta dice que manda una foto y no lleva ninguna.
     *
     * @return string
     */
    public static function nota_para_reintentar()
    {
        return '[Dijiste que mandás una foto pero esta respuesta no lleva ninguna. Si la persona pidió la foto de un artículo, '
            . 'llamá a mostrar_imagenes_de_articulos con su id; si el artículo no tiene foto, decíselo. '
            . VeracidadDelTurnoIaHelper::FRASE_DE_LA_RESPUESTA_COMPLETA;
    }

    /**
     * El texto con las oraciones que prometen la foto cambiadas por el aviso verdadero.
     *
     * @param  string  $texto
     * @return string
     */
    public static function sin_la_foto_prometida($texto)
    {
        return VeracidadDelTurnoIaHelper::sin_las_oraciones($texto, function ($oracion) {
            return self::oracion_promete_una_foto($oracion);
        }, self::TEXTO_HONESTO);
    }

    /**
     * true si la oración afirma (no pregunta ni niega) que manda una foto.
     *
     * @param  string  $oracion
     * @return bool
     */
    protected static function oracion_promete_una_foto($oracion)
    {
        if (VeracidadDelTurnoIaHelper::es_pregunta($oracion)) {

            return false;
        }

        $normalizada = VeracidadDelTurnoIaHelper::normalizar($oracion);

        // «No te paso la foto», «no tengo foto»: una negación nunca es una promesa.
        if (preg_match('/\bno\b/', $normalizada)) {

            return false;
        }

        return (bool) preg_match(self::PROMETE, $normalizada);
    }
}
