<?php

namespace App\Services\Meta;

/**
 * Las reglas de la LISTA BLANCA de escrituras a Graph (misión meta-campanas-agente, 14/12/2026, etapa E1).
 *
 * Clase PURA: no habla con Meta ni con la base. Dado `(método, ruta, cuerpo, autorización)` dice si la escritura
 * puede salir; si no, devuelve el motivo y `MetaGraphClient` lanza `MetaOperacionNoPermitidaException` ANTES de
 * mandar nada.
 *
 * 🔴 LO QUE NO SE NEGOCIA (plan §6):
 *   - Todo lo que se CREA (campaña, conjunto, anuncio) sale con `status=PAUSED`.
 *   - Una campaña lleva `spend_cap` entero > 0 y NO lleva presupuesto (el presupuesto vive en el conjunto).
 *   - Activar y tocar `daily_budget`, `lifetime_budget`, `spend_cap`, `bid_amount` o `end_time` de un objeto que
 *     ya existe sólo se puede con una `AutorizacionDeGastoMeta` (que sale de una tarjeta confirmada).
 *   - Las rutas se comparan con expresiones ANCLADAS y cerradas (sin `.*`, `.+` ni `[^/]+`).
 *   - Con el interruptor `services.meta.anuncios_disponibles` apagado, ninguna ruta de anuncios pasa.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaReglasDeEscritura
{
    /** Creación de objetos de la cuenta publicitaria: `act_<n>/<recurso>`. */
    const PATRON_DE_CREACION = '#^act_[0-9]+/(campaigns|adsets|ads|adcreatives|advideos|customaudiences)$#';

    /** Subida de datos de clientes (cifrados) a un público: `<id>/users`. */
    const PATRON_DE_USUARIOS = '#^[0-9]+/users$#';

    /**
     * Publicar un video por URL en una Página (misión meta-campanas-agente, etapa E4): `<id de la Página>/videos`. Anclada y sin
     * comodines: el id es numérico y no hay ningún otro segmento.
     */
    const PATRON_DE_VIDEO_DE_PAGINA = '#^[0-9]+/videos$#D';

    /** Las únicas claves de un video publicado en una Página. */
    const CLAVES_DE_VIDEO_DE_PAGINA = ['file_url', 'description'];

    /** Edición de un objeto existente: sólo el id. */
    const PATRON_DE_OBJETO = '#^[0-9]+$#';

    /** Objetivos permitidos para una campaña (el de WhatsApp es Interacción; Ventas, para E2). */
    const OBJETIVOS_PERMITIDOS = ['OUTCOME_SALES', 'OUTCOME_ENGAGEMENT'];

    /** Las únicas claves que puede llevar una campaña al crearse. */
    const CLAVES_DE_CAMPANA = [
        'name', 'objective', 'status', 'special_ad_categories', 'spend_cap', 'buying_type',
        'is_adset_budget_sharing_enabled', 'start_time', 'stop_time',
    ];

    /** Claves que mueven plata de un conjunto y que no se crean con puja manual. */
    const CLAVES_DE_PUJA_PROHIBIDAS = ['bid_amount', 'bid_constraints', 'spend_cap', 'daily_spend_cap'];

    /** Claves de un objeto existente que se pueden tocar sin autorización (no mueven plata). */
    const CLAVES_LIBRES_DE_EDICION = ['name', 'targeting', 'creative'];

    /** Las únicas claves de la subida de un video. */
    const CLAVES_DE_VIDEO = ['file_url', 'name'];

    /** Esquemas de datos de clientes permitidos (siempre cifrados con SHA-256). */
    const ESQUEMAS_DE_CLIENTES = ['EMAIL', 'PHONE'];

    /** Subtipos de público permitidos al crear (WEBSITE, sólo con una regla de píxel bien formada: ver motivo_de_publico_web()). */
    const SUBTIPOS_DE_PUBLICO = ['CUSTOM', 'ENGAGEMENT'];

    /** Retención máxima de un público del sitio web (segundos): 180 días. */
    const RETENCION_MAXIMA_DE_PUBLICO_WEB = 15552000;

    /**
     * Decide si un POST puede salir.
     *
     * @param  string  $ruta  Ruta ya normalizada (sin barras de los bordes).
     * @param  array  $datos  Cuerpo del pedido.
     * @param  \App\Services\Meta\AutorizacionDeGastoMeta|null  $autorizacion  Permiso de gasto de una tarjeta confirmada.
     * @return string|null  null si puede salir; si no, el motivo del rechazo.
     */
    public static function motivo_de_rechazo_del_post($ruta, array $datos, AutorizacionDeGastoMeta $autorizacion = null)
    {
        if (!config('services.meta.anuncios_disponibles')) {

            return 'los anuncios están apagados';
        }

        if (preg_match(self::PATRON_DE_CREACION, $ruta, $partes) === 1) {

            return self::motivo_de_creacion($partes[1], $datos);
        }

        if (preg_match(self::PATRON_DE_USUARIOS, $ruta) === 1) {

            return self::motivo_de_usuarios($datos);
        }

        if (preg_match(self::PATRON_DE_OBJETO, $ruta) === 1) {

            return self::motivo_de_edicion($ruta, $datos, $autorizacion);
        }

        if (preg_match(self::PATRON_DE_VIDEO_DE_PAGINA, $ruta) === 1) {

            return self::motivo_de_video_de_pagina($datos);
        }

        return 'la ruta no está en la lista blanca';
    }

    /**
     * Reglas de cada recurso que se crea en la cuenta publicitaria.
     *
     * @param  string  $recurso  campaigns, adsets, ads, adcreatives, advideos o customaudiences.
     * @param  array  $datos
     * @return string|null
     */
    protected static function motivo_de_creacion($recurso, array $datos)
    {
        if ($recurso === 'campaigns') {

            return self::motivo_de_campana($datos);
        }

        if ($recurso === 'adsets') {

            return self::motivo_de_conjunto($datos);
        }

        if ($recurso === 'ads') {

            if (!isset($datos['status']) || $datos['status'] !== 'PAUSED') {
                return 'un anuncio se crea siempre en pausa';
            }

            if (!isset($datos['creative']) || !is_array($datos['creative']) || empty($datos['creative']['creative_id'])) {
                return 'el anuncio necesita un creativo (creative_id)';
            }

            return null;
        }

        if ($recurso === 'adcreatives') {

            return array_key_exists('status', $datos) ? 'un creativo no lleva status' : null;
        }

        if ($recurso === 'advideos') {

            return self::motivo_de_video($datos);
        }

        // customaudiences.
        if (array_key_exists('subtype', $datos) && $datos['subtype'] !== 'WEBSITE' && !in_array($datos['subtype'], self::SUBTIPOS_DE_PUBLICO, true)) {

            return 'ese tipo de público no está permitido';
        }

        // Un público del sitio se reconoce por la FORMA de su regla (una fuente de tipo píxel), con o sin `subtype`: así no se
        // lo puede colar sin subtype para esquivar la validación.
        if ((array_key_exists('subtype', $datos) && $datos['subtype'] === 'WEBSITE') || self::regla_usa_pixel($datos)) {

            return self::motivo_de_publico_web($datos);
        }

        return null;
    }

    /**
     * true si la regla del pedido (arreglo o texto JSON) tiene alguna fuente de eventos de tipo `pixel`.
     *
     * @param  array  $datos
     * @return bool
     */
    protected static function regla_usa_pixel(array $datos)
    {
        $regla = isset($datos['rule']) ? $datos['rule'] : null;

        if (is_string($regla)) {
            $regla = json_decode($regla, true);
        }

        if (!is_array($regla) || !isset($regla['inclusions']['rules']) || !is_array($regla['inclusions']['rules'])) {

            return false;
        }

        foreach ($regla['inclusions']['rules'] as $parte) {

            if (!is_array($parte) || empty($parte['event_sources']) || !is_array($parte['event_sources'])) {
                continue;
            }

            foreach ($parte['event_sources'] as $fuente) {

                if (is_array($fuente) && isset($fuente['type']) && $fuente['type'] === 'pixel') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Reglas de un público del sitio web (`subtype=WEBSITE`, misión meta-campanas-agente E2): un público de píxel no gasta
     * plata, pero la regla tiene que ser PRECISA: al menos una parte, cada una con fuentes de tipo `pixel` de id numérico
     * y una retención de 1 a 180 días. Sin comodines: una regla vacía o de otra fuente se corta antes de salir. La regla
     * puede venir como arreglo o como texto JSON.
     *
     * @param  array  $datos  Cuerpo del pedido.
     * @return string|null
     */
    protected static function motivo_de_publico_web(array $datos)
    {
        $regla = isset($datos['rule']) ? $datos['rule'] : null;

        if (is_string($regla)) {
            $regla = json_decode($regla, true);
        }

        if (!is_array($regla) || !isset($regla['inclusions']['rules']) || !is_array($regla['inclusions']['rules']) || !count($regla['inclusions']['rules'])) {

            return 'un público del sitio necesita una regla de píxel';
        }

        foreach ($regla['inclusions']['rules'] as $parte) {

            if (!is_array($parte) || empty($parte['event_sources']) || !is_array($parte['event_sources'])) {
                return 'la regla del público del sitio necesita el píxel como fuente';
            }

            foreach ($parte['event_sources'] as $fuente) {

                if (!is_array($fuente) || !isset($fuente['type']) || $fuente['type'] !== 'pixel'
                    || !isset($fuente['id']) || preg_match('/^[0-9]{8,20}$/', (string) $fuente['id']) !== 1) {

                    return 'un público del sitio sólo puede usar un píxel (id numérico) como fuente';
                }
            }

            $retencion = isset($parte['retention_seconds']) ? $parte['retention_seconds'] : null;

            if (!is_int($retencion) || $retencion < 1 || $retencion > self::RETENCION_MAXIMA_DE_PUBLICO_WEB) {

                return 'la retención de un público del sitio va de 1 a 180 días';
            }
        }

        return null;
    }

    /**
     * Reglas de una campaña nueva: en pausa, con tope, sin presupuesto y sólo con las claves de la lista.
     *
     * @param  array  $datos
     * @return string|null
     */
    protected static function motivo_de_campana(array $datos)
    {
        if (!isset($datos['status']) || $datos['status'] !== 'PAUSED') {
            return 'una campaña se crea siempre en pausa';
        }

        if (!isset($datos['spend_cap']) || !self::es_entero_positivo($datos['spend_cap'])) {
            return 'una campaña necesita un tope de gasto (spend_cap) mayor a cero';
        }

        if (array_key_exists('daily_budget', $datos) || array_key_exists('lifetime_budget', $datos)) {
            return 'el presupuesto va en el conjunto, no en la campaña';
        }

        if (!isset($datos['objective']) || !in_array($datos['objective'], self::OBJETIVOS_PERMITIDOS, true)) {
            return 'el objetivo de la campaña no está permitido';
        }

        if (!array_key_exists('special_ad_categories', $datos) || !is_array($datos['special_ad_categories'])) {
            return 'falta special_ad_categories';
        }

        if (!array_key_exists('is_adset_budget_sharing_enabled', $datos)) {
            return 'falta is_adset_budget_sharing_enabled';
        }

        foreach (array_keys($datos) as $clave) {

            if (!in_array($clave, self::CLAVES_DE_CAMPANA, true)) {
                return 'la clave ' . $clave . ' no está permitida en una campaña';
            }
        }

        return null;
    }

    /**
     * Reglas de un conjunto nuevo: en pausa y con presupuesto (diario, o de por vida con fecha de fin).
     *
     * @param  array  $datos
     * @return string|null
     */
    protected static function motivo_de_conjunto(array $datos)
    {
        if (!isset($datos['status']) || $datos['status'] !== 'PAUSED') {
            return 'un conjunto se crea siempre en pausa';
        }

        foreach (self::CLAVES_DE_PUJA_PROHIBIDAS as $clave) {

            if (array_key_exists($clave, $datos)) {
                return 'la clave ' . $clave . ' no se manda al crear un conjunto';
            }
        }

        $diario = isset($datos['daily_budget']) && self::es_entero_positivo($datos['daily_budget']);
        $de_por_vida = isset($datos['lifetime_budget']) && self::es_entero_positivo($datos['lifetime_budget'])
            && !empty($datos['end_time']);

        if (!$diario && !$de_por_vida) {
            return 'el conjunto necesita un presupuesto diario (o de por vida con fecha de fin)';
        }

        return null;
    }

    /**
     * Reglas de la subida de un video: sólo la dirección https y el nombre.
     *
     * @param  array  $datos
     * @return string|null
     */
    protected static function motivo_de_video(array $datos)
    {
        foreach (array_keys($datos) as $clave) {

            if (!in_array($clave, self::CLAVES_DE_VIDEO, true)) {
                return 'la clave ' . $clave . ' no está permitida al subir un video';
            }
        }

        if (!isset($datos['file_url']) || !is_string($datos['file_url']) || strpos($datos['file_url'], 'https://') !== 0) {
            return 'el video se sube desde una dirección https';
        }

        return null;
    }

    /**
     * Reglas de un video publicado en la Página por URL (el reel de la etapa E4): sólo `file_url` (https) y `description`
     * (texto). Nada de `published`, `scheduled_publish_time`, `targeting` ni ninguna otra clave.
     *
     * @param  array  $datos
     * @return string|null
     */
    protected static function motivo_de_video_de_pagina(array $datos)
    {
        foreach (array_keys($datos) as $clave) {

            if (!in_array($clave, self::CLAVES_DE_VIDEO_DE_PAGINA, true)) {
                return 'la clave ' . $clave . ' no está permitida al publicar un video en la Página';
            }
        }

        if (!isset($datos['file_url']) || !is_string($datos['file_url']) || strpos($datos['file_url'], 'https://') !== 0
            || filter_var($datos['file_url'], FILTER_VALIDATE_URL) === false) {
            return 'el video se publica desde una dirección https';
        }

        if (isset($datos['description']) && !is_string($datos['description'])) {
            return 'la descripción tiene que ser texto';
        }

        return null;
    }

    /**
     * Reglas de la subida de clientes a un público: esquema EMAIL/PHONE y sólo valores cifrados (SHA-256 en hex)
     * o vacíos. El payload y la sesión pueden venir como arrays o como texto JSON.
     *
     * @param  array  $datos
     * @return string|null
     */
    protected static function motivo_de_usuarios(array $datos)
    {
        $payload = isset($datos['payload']) ? $datos['payload'] : null;

        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }

        if (!is_array($payload) || empty($payload['schema']) || !is_array($payload['schema'])
            || !isset($payload['data']) || !is_array($payload['data'])) {

            return 'la subida de clientes no tiene la forma esperada';
        }

        foreach ($payload['schema'] as $columna) {

            if (!in_array($columna, self::ESQUEMAS_DE_CLIENTES, true)) {
                return 'sólo se suben email y teléfono';
            }
        }

        foreach ($payload['data'] as $fila) {

            if (!is_array($fila)) {
                return 'cada fila de clientes tiene que ser una lista';
            }

            foreach ($fila as $valor) {

                if (!is_string($valor) || ($valor !== '' && preg_match('/^[0-9a-f]{64}$/', $valor) !== 1)) {
                    return 'los datos de clientes tienen que ir cifrados con SHA-256';
                }
            }
        }

        return null;
    }

    /**
     * Reglas de la edición de un objeto existente: nombre, segmentación y creativo son libres; `status` sólo
     * PAUSED; todo lo demás (activar, plata, fechas) exige que la autorización lo cubra clave por clave.
     *
     * @param  string  $objeto_id
     * @param  array  $datos
     * @param  \App\Services\Meta\AutorizacionDeGastoMeta|null  $autorizacion
     * @return string|null
     */
    protected static function motivo_de_edicion($objeto_id, array $datos, AutorizacionDeGastoMeta $autorizacion = null)
    {
        if (!count($datos)) {
            return 'no hay nada que editar';
        }

        foreach ($datos as $clave => $valor) {

            if (in_array($clave, self::CLAVES_LIBRES_DE_EDICION, true)) {
                continue;
            }

            if ($clave === 'status' && $valor === 'PAUSED') {
                continue;
            }

            if (!is_null($autorizacion) && $autorizacion->permite($objeto_id, $clave, $valor)) {
                continue;
            }

            return 'cambiar ' . $clave . ' de un objeto que ya existe necesita la confirmación del dueño';
        }

        return null;
    }

    /**
     * true si es un entero (o un texto de dígitos) mayor a cero. Los decimales y los booleanos no valen.
     *
     * @param  mixed  $valor
     * @return bool
     */
    protected static function es_entero_positivo($valor)
    {
        if (is_int($valor)) {
            return $valor > 0;
        }

        return is_string($valor) && preg_match('/^[0-9]+$/', $valor) === 1 && (int) $valor > 0;
    }
}
