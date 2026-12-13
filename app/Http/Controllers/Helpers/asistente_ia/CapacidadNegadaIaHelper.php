<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

/**
 * «NO PUEDO» SOBRE ALGO QUE SÍ SE PUEDE (misión asistente-diario-20261213, M3, M4 y M6).
 *
 * 🔴 LOS CASOS REALES (informe del 13/12, Truvari):
 *  - «No tengo el módulo de Combos activo… eso se activa desde ComercioCity» (conv 1201): en una vinoteca lo que el
 *    dueño llama combo, mix o promo es una promo de vinoteca (entidad `promocion_vinoteca`) y el modelo contestó sin buscar.
 *  - «Desde acá no puedo adjuntarte la imagen… La podés ver en la tarjeta pendiente del sistema» (conv 1215): por
 *    WhatsApp no hay tarjeta ni pantalla del sistema, y la foto sí se puede mandar (`mostrar_foto_de_la_conversacion`).
 *  - «No tengo forma de cortar solo esa parte» / «no puedo superponer el logo» (conv 1191): sí se puede
 *    (`recortar_foto`, `poner_marca_de_agua`).
 *
 * Son TRES guardas de veracidad (ver AsistenteIaService::GUARDAS_DE_VERACIDAD): si la respuesta niega la capacidad y el
 * turno no probó la herramienta que corresponde, un único reintento con una nota que la nombra; y si el reintento
 * insiste, las oraciones se cambian por un texto verdadero. Los patrones son acotados a propósito: sólo afirmaciones
 * negativas sobre capacidades concretas, nunca preguntas.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class CapacidadNegadaIaHelper
{
    /** Identificadores de las guardas en AsistenteIaService::GUARDAS_DE_VERACIDAD. */
    const GUARDA_COMBO = 'capacidad_combo';
    const GUARDA_TARJETA = 'capacidad_tarjeta';
    const GUARDA_FOTO = 'capacidad_foto';

    /** Lo que reemplaza la oración que niega el módulo de Combos en una vinoteca. */
    const TEXTO_HONESTO_COMBO = 'En este negocio los combos son promos de vinoteca: decime el nombre y la busco en Promociones.';

    /**
     * Lo que reemplaza la oración que manda a ver «la tarjeta del sistema» por WhatsApp. No promete nada que el turno no haya
     * hecho: le dice a la persona cómo seguir por acá.
     */
    const TEXTO_HONESTO_TARJETA = 'Por acá no ves la tarjeta: contestame sí para confirmar, o pedime que te muestre la foto.';

    /**
     * Las herramientas de foto que ya existen: si el turno llamó a cualquiera, la persona ya vio el resultado de intentarlo
     * (con sus motivos: sin imagen cargada, tope de adjuntos) y la negación puede ser verdadera.
     */
    const HERRAMIENTAS_DE_FOTO = [
        'recortar_foto', 'poner_marca_de_agua', 'mostrar_foto_de_la_conversacion',
        'mostrar_imagenes_de_articulos', 'ajustar_foto_a_medida', 'buscar_imagen_de_bebida',
    ];

    /**
     * Un motivo de los que las herramientas piden decir (sin imagen cargada, tope de adjuntos, foto vencida), sobre el texto
     * normalizado: con uno de éstos «no puedo mandarte la foto» es una negativa VERDADERA.
     */
    const MOTIVO_VERDADERO = '/\b(?:porque|ya que|no tiene|sin (?:foto|imagen|fotos)|ninguna|primer[oa]s|ultim[oa]s|maximo|tope|limite|hasta \d+|\d+ horas|mas de \d+|vencid[oa]s?|pasaron|no hay (?:foto|imagen))\b/';

    /**
     * «No tengo el módulo de Combos», «el módulo de Combos no está activo», sobre el texto normalizado
     * (minúsculas, sin tildes ni signos).
     */
    const NIEGA_COMBOS = '/\bno (?:tengo|tenes|tiene|hay|esta|cuento con|cuenta con)\b(?: [a-z0-9]+){0,3} modulo de combos\b|\bmodulo de combos\b(?: [a-z0-9]+){0,4} (?:no esta (?:activ|habilitad)|esta (?:apagad|desactivad|deshabilitad|inactiv)|no esta disponible|no lo tenes|no lo tiene)/';

    /** «La podés ver en la tarjeta pendiente del sistema»: un verbo de mirar y la tarjeta pendiente o del sistema. */
    const MANDA_A_LA_TARJETA = '/\b(?:ver|verla|verlo|vela|velo|revisar|revisala|revisalo|mirar|miralo|miralas?|abrir|abrila|abrilo|encontras|encontrar|aparece)\b(?: [a-z0-9]+){0,8} tarjetas?\b(?: pendientes?)?(?: (?:del|en el|de la pantalla del) sistema)?|\btarjetas? pendientes? del sistema\b/';

    /** «No tengo forma de cortar…», «no puedo recortar la foto». */
    const NIEGA_RECORTAR = '/\bno (?:tengo|hay) (?:una |ninguna )?(?:forma|manera|herramienta|como|funcion|opcion) (?:de|para) (?:recortar|cortar)\b|\bno puedo (?:recortar|cortar) (?:la |esa |tu |una |las )?(?:foto|fotos|imagen|imagenes)\b|\bno (?:se|sabe) (?:recortar|cortar) (?:fotos?|imagenes)\b/';

    /** «No tengo una herramienta para superponer el logo», «no puedo poner la marca de agua». */
    const NIEGA_MARCA_DE_AGUA = '/\bno (?:tengo|hay) (?:una |ninguna )?(?:forma|manera|herramienta|como|funcion|opcion) (?:de|para) (?:[a-z]+ ){0,3}(?:marca de agua|logo)\b|\bno puedo (?:poner|ponerle|superponer|agregar|agregarle|sumar|sumarle|colocar|aplicar|pegar|insertar) (?:[a-z]+ ){0,3}(?:marca de agua|logo)\b/';

    /** «Desde acá no puedo adjuntarte la imagen», «no puedo mostrarte la foto». Sólo por WhatsApp. */
    const NIEGA_MOSTRAR = '/\bdesde aca no puedo (?:adjuntar|mandar|enviar|mostrar)(?:te|le)?(?: [a-z]+){0,3} (?:foto|fotos|imagen|imagenes)\b|\bno puedo (?:adjuntar|mostrar|mandar|enviar)(?:te|le)? (?:la |esa |tu |una |las )?(?:foto|fotos|imagen|imagenes)\b/';

    /**
     * true si alguna oración niega el módulo de Combos.
     *
     * @param  string  $saneado  El texto ya saneado.
     * @return bool
     */
    public static function niega_el_modulo_de_combos($saneado)
    {
        return VeracidadDelTurnoIaHelper::alguna_oracion($saneado, function ($oracion) {
            return self::oracion_niega_combos($oracion);
        });
    }

    /**
     * true si alguna oración manda a ver «la tarjeta (pendiente) del sistema».
     *
     * @param  string  $saneado
     * @return bool
     */
    public static function manda_a_la_tarjeta($saneado)
    {
        return VeracidadDelTurnoIaHelper::alguna_oracion($saneado, function ($oracion) {
            return self::oracion_manda_a_la_tarjeta($oracion);
        });
    }

    /**
     * true si alguna oración dice que no se puede recortar, poner el logo o (por WhatsApp) mostrar la foto.
     *
     * @param  string  $saneado
     * @param  bool  $es_whatsapp  Por WhatsApp también cuenta «no puedo adjuntarte la imagen».
     * @return bool
     */
    public static function niega_editar_o_mostrar_fotos($saneado, $es_whatsapp)
    {
        // Con un motivo verdadero en el texto (sin imagen, tope de adjuntos, más de 48 horas) mostrar/adjuntar no se toca.
        $con_motivo = (bool) preg_match(self::MOTIVO_VERDADERO, VeracidadDelTurnoIaHelper::normalizar($saneado));

        return VeracidadDelTurnoIaHelper::alguna_oracion($saneado, function ($oracion) use ($es_whatsapp, $con_motivo) {
            return self::oracion_niega_foto($oracion, $es_whatsapp && !$con_motivo);
        });
    }

    /**
     * La nota del reintento de la guarda de combos.
     *
     * @return string
     */
    public static function nota_combo()
    {
        return '[El sistema revisó tu respuesta: decís que no tenés el módulo de Combos, pero este negocio es una vinoteca y lo que el dueño llama combo, mix o promo '
            . 'es una promo de vinoteca. Buscala AHORA con consultar_datos (entidad promocion_vinoteca) por las palabras y el número del nombre; para habilitarla o '
            . 'deshabilitarla usá proponer_accion_de_pantalla (PUT api/promocion-vinoteca/{id}). Nunca digas que no tenés el módulo de Combos. '
            . VeracidadDelTurnoIaHelper::FRASE_DE_LA_RESPUESTA_COMPLETA;
    }

    /**
     * La nota del reintento de la guarda de la tarjeta del sistema.
     *
     * @return string
     */
    public static function nota_tarjeta()
    {
        return '[El sistema revisó tu respuesta: mandás a la persona a ver «la tarjeta del sistema», pero por WhatsApp no hay tarjetas ni pantallas. '
            . 'Si pide ver una foto que encontraste o armaste, mandásela con mostrar_foto_de_la_conversacion (va adjunta a tu respuesta) y decile sus medidas; '
            . 'para confirmar una carga, que conteste «sí». '
            . VeracidadDelTurnoIaHelper::FRASE_DE_LA_RESPUESTA_COMPLETA;
    }

    /**
     * La nota del reintento de la guarda de las fotos: nombra las tres herramientas.
     *
     * @return string
     */
    public static function nota_foto()
    {
        return '[El sistema revisó tu respuesta: decís que no podés trabajar con la foto, pero SÍ podés: recortar_foto recorta una foto por los bordes o a la '
            . 'proporción de la foto principal de un artículo; poner_marca_de_agua le superpone el logo que mandó la persona; mostrar_foto_de_la_conversacion '
            . 'manda por acá una foto que ya está en la conversación, con sus medidas. Llamá la que corresponda AHORA y contale lo que quedó. '
            . VeracidadDelTurnoIaHelper::FRASE_DE_LA_RESPUESTA_COMPLETA;
    }

    /**
     * El texto sin las oraciones que niegan el módulo de Combos, con el aviso verdadero.
     *
     * @param  string  $texto
     * @return string
     */
    public static function sin_la_negacion_de_combos($texto)
    {
        return VeracidadDelTurnoIaHelper::sin_las_oraciones($texto, function ($oracion) {
            return self::oracion_niega_combos($oracion);
        }, self::TEXTO_HONESTO_COMBO);
    }

    /**
     * El texto sin las oraciones que mandan a la tarjeta del sistema, con el aviso verdadero.
     *
     * @param  string  $texto
     * @return string
     */
    public static function sin_la_tarjeta_del_sistema($texto)
    {
        return VeracidadDelTurnoIaHelper::sin_las_oraciones($texto, function ($oracion) {
            return self::oracion_manda_a_la_tarjeta($oracion);
        }, self::TEXTO_HONESTO_TARJETA);
    }

    /**
     * El texto de la respuesta que insistió con «no puedo» sobre fotos. Queda como está: reemplazarlo por «esto sí lo puedo
     * hacer» prometería algo que el turno no hizo, y la oración puede ser verdadera.
     *
     * @param  string  $texto
     * @param  bool  $es_whatsapp
     * @return string
     */
    public static function sin_la_negacion_de_fotos($texto, $es_whatsapp)
    {
        return (string) $texto;
    }

    /**
     * @param  string  $oracion
     * @return bool
     */
    protected static function oracion_niega_combos($oracion)
    {
        return ! VeracidadDelTurnoIaHelper::es_pregunta($oracion)
            && (bool) preg_match(self::NIEGA_COMBOS, VeracidadDelTurnoIaHelper::normalizar($oracion));
    }

    /**
     * @param  string  $oracion
     * @return bool
     */
    protected static function oracion_manda_a_la_tarjeta($oracion)
    {
        if (VeracidadDelTurnoIaHelper::es_pregunta($oracion)) {

            return false;
        }

        $normalizada = VeracidadDelTurnoIaHelper::normalizar($oracion);

        // Hablar de la tarjeta sin decir cuál («la tarjeta que armé») es normal: sólo la «pendiente» o «del sistema».
        return (bool) preg_match(self::MANDA_A_LA_TARJETA, $normalizada)
            && (bool) preg_match('/\btarjetas? (?:pendientes?|del sistema|en el sistema|de la pantalla del sistema)\b/', $normalizada);
    }

    /**
     * @param  string  $oracion
     * @param  bool  $es_whatsapp
     * @return bool
     */
    protected static function oracion_niega_foto($oracion, $es_whatsapp)
    {
        if (VeracidadDelTurnoIaHelper::es_pregunta($oracion)) {

            return false;
        }

        $normalizada = VeracidadDelTurnoIaHelper::normalizar($oracion);

        return (bool) preg_match(self::NIEGA_RECORTAR, $normalizada)
            || (bool) preg_match(self::NIEGA_MARCA_DE_AGUA, $normalizada)
            || ($es_whatsapp && (bool) preg_match(self::NIEGA_MOSTRAR, $normalizada));
    }
}
