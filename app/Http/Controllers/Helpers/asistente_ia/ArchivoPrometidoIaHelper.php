<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

/**
 * El archivo que el texto da por entregado tiene que existir (misión asistente-diario-20261215, U2, R1).
 *
 * 🔴 EL CASO REAL (Ferre Total, 14/12/2026, conv 170, msg 1143): «Te dejo el Excel con el detalle por renglón» sin ningún archivo: el modelo no tenía
 * herramienta para armarlo y el verificador diario tampoco lo detectó. Una persona que lee «te dejo el Excel» espera un link.
 *
 * Esta guarda SÓLO REINTENTA (nunca reemplaza el texto): el servicio la dispara si una oración afirma la entrega, el texto no trae ningún link
 * a `/asistente/archivo/` y ninguna herramienta `exportar_*` contestó ok en el turno. Ante la duda no dispara: una guarda de texto que se
 * equivoca cuesta una llamada de más al modelo (en corridas anteriores se retiraron guardas por falsos positivos).
 *
 * No afirman la entrega: las preguntas, los ofrecimientos y las condiciones («Si querés, te paso el Excel», «Cuando tenga el período te paso el
 * archivo», «Decime y te lo paso»), las negaciones y lo que no tiene un verbo de entrega.
 *
 * PHP 7.4: sin match, str_contains ni argumentos nombrados.
 */
class ArchivoPrometidoIaHelper
{
    /** La palabra de un archivo, ya normalizada (minúscula y sin tildes). */
    const ARCHIVO = '(?:excel|archivo|planilla|xlsx)';

    /** Lo que vuelve condicional, ofrecido o negado a una oración, ya normalizado. */
    const DESARMA = '/(?:^|\s)(?:si|cuando|en cuanto|apenas|una vez|decime|avisame|confirmame|pasame|no puedo|no te puedo|no pude|no hay|no tengo|sin|queres|puedo|podria|podes)\s/';

    /**
     * true si alguna oración del texto afirma que el archivo se entrega ahora.
     *
     * @param  string  $texto  El texto final, saneado (lo que leería la persona).
     * @return bool
     */
    public static function afirma_la_entrega($texto)
    {
        return VeracidadDelTurnoIaHelper::alguna_oracion($texto, function ($oracion) {
            return self::oracion_afirma_la_entrega($oracion);
        });
    }

    /**
     * La nota que viaja como turno de la persona en el reintento.
     *
     * @return string
     */
    public static function nota_para_reintentar()
    {
        return '[El sistema revisó tu respuesta: decís que mandás un archivo, pero en este turno NO se armó ni se entregó ninguno (no hay ningún link). '
            . 'Si lo que pidió la persona es un archivo, llamá AHORA a la herramienta del servidor que lo arma (exportar_compras_excel, exportar_articulos_excel, '
            . 'exportar_ventas_excel, exportar_pedido_de_reposicion) y pasá su link tal cual; no escribas las filas. Si no se puede, decíselo sin prometerlo. '
            . 'No le menciones este aviso a la persona.]';
    }

    /**
     * @param  string  $oracion
     * @return bool
     */
    protected static function oracion_afirma_la_entrega($oracion): bool
    {
        if (VeracidadDelTurnoIaHelper::es_pregunta($oracion)) {

            return false;
        }

        $normalizada = VeracidadDelTurnoIaHelper::normalizar($oracion);

        if ($normalizada === '' || preg_match(self::DESARMA, ' ' . $normalizada . ' ') === 1) {

            return false;
        }

        /*
         * Revisión 1 (ronda 2): el objeto va PEGADO al verbo («te dejo|paso|mando|adjunto [acá|ahí|ahora] el|la|un|una Excel|archivo|planilla») y no lo sigue «que»,
         * «de la factura» ni «pdf» (ahí habla de otro documento). Lo que está a media oración no cuenta.
         */
        $objeto = '(?:el|la|un|una)\s+' . self::ARCHIVO . '\b(?!\s+(?:que|de la factura|pdf)\b)';

        if (preg_match('/\bte (?:dejo|paso|mando|adjunto)\s+(?:(?:aca|ahi|ahora)\s+)?' . $objeto . '/', $normalizada) === 1) {

            return true;
        }

        // «Acá tenés el Excel», «ahí va el archivo».
        return preg_match('/\b(?:aca|ahi|aqui)\s+(?:te\s+)?(?:tenes|va|dejo)\s+' . $objeto . '/', $normalizada) === 1;
    }
}
