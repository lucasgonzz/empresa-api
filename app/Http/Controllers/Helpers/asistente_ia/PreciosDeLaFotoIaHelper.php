<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiMessageImagen;
use App\Models\Article;
use Carbon\Carbon;

/**
 * Los precios de la foto de una factura o un listado (misión asistente-diario-20261217, unidad A3, W1).
 *
 * 🔴 EL CASO REAL. Un dueño mandó la foto de una factura de proveedor y pidió dar de alta los productos nuevos y
 * actualizar los precios con la columna de precio unitario. El asistente contestó «no veo los precios»: la lectura de
 * comprobantes tiene prohibido anotar montos (nació para que nadie tome un número leído por el chat como dato de una
 * COMPRA, que lee el escaneo) y la de listas no tiene columna de precio.
 *
 * Este helper decide dos cosas:
 *  1. `se_piden()`: si la persona quiere los precios de la foto para altas o costos (no para la compra); recién ahí se
 *     hace la lectura con precios.
 *  2. `costos_sin_decir()`: qué tarjetas de artículo traen un costo o precio que la persona NO escribió ni aceptó. Un
 *     número leído de una foto puede estar mal: esas tarjetas no se autoconfirman nunca, en ningún modo de confianza, y
 *     el texto final tiene que mostrar el número antes del «sí».
 *
 * Todo se acota a la conversación de la persona. PHP 7.4: sin match, sin str_contains, sin argumentos nombrados.
 */
class PreciosDeLaFotoIaHelper
{
    /** Cuántos mensajes de la persona anteriores a la foto se miran, y hasta cuántos minutos antes. */
    const MENSAJES_ANTERIORES = 3;

    const MINUTOS_ANTERIORES = 15;

    /** Cuántos mensajes de la persona se miran como máximo (la foto y los de después, o los últimos si no hay foto). */
    const MAXIMO_DE_MENSAJES = 30;

    /** La decisión de leer con precios dura lo mismo que la foto de A2: 180 minutos. */
    const MINUTOS_DE_LA_DECISION = 180;

    /**
     * true si la persona quiere usar los precios de la foto para dar de alta o actualizar artículos. Mira sus
     * mensajes desde el de la foto (y los 3 anteriores de hasta 15 minutos antes): la decisión vale para los turnos
     * siguientes. «Cargá la compra de este proveedor» sin negación NO cuenta: la compra la lee el escaneo.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  int  $hasta_id  Id del mensaje (del assistant o del último del dueño) hasta el que se mira.
     * @return bool
     */
    public static function se_piden(AiConversation $conversation, $hasta_id)
    {
        $mensajes = self::mensajes_de_la_persona($conversation, (int) $hasta_id);

        foreach ($mensajes as $mensaje) {

            if (self::pide_los_precios((string) $mensaje->contenido)) {

                return true;
            }
        }

        // Un «sí» simple a la oferta de leer los precios que hizo el asistente en su mensaje anterior.
        $ultimo = count($mensajes) ? $mensajes[count($mensajes) - 1] : null;

        if (!is_null($ultimo) && ConfirmacionDeterministaIaHelper::es_afirmacion($ultimo->contenido)) {

            $oferta = AiMessage::where('ai_conversation_id', $conversation->id)
                                ->where('rol', 'assistant')
                                ->where('id', '<', $ultimo->id)
                                ->whereNotNull('contenido')
                                ->orderBy('id', 'DESC')
                                ->value('contenido');

            if (!is_null($oferta) && self::ofrece_leer_los_precios((string) $oferta)) {

                return true;
            }
        }

        return false;
    }

    /**
     * true si el texto de UN mensaje de la persona pide los precios de la foto para altas o costos.
     *
     * @param  string  $texto
     * @return bool
     */
    public static function pide_los_precios($texto)
    {
        $n = self::normalizar($texto);

        if ($n === '') {

            return false;
        }

        /*
         * Ronda 2: «Cargá la compra…» / «Cargá la factura…» / «Pasá la factura a compras» SIN negación va por el escaneo, sin
         * lectura con precios, salvo que la misma frase también pida actualizar costos o dar de alta artículos.
         */
        $es_cargar_la_compra = preg_match('/\b(?:carga\w*|registra\w*|pasa\w*)\b[^.?!]{0,30}\b(?:compras?|factura|remito)\b/', $n)
            && !preg_match('/\bno (?:la|lo|las|los) (?:cargues|registres|pases)\b/', $n);

        if ($es_cargar_la_compra && !preg_match('/\b(?:actualiza\w*|alta|dar de alta)\b/', $n)) {

            return false;
        }

        // «No la cargues a la compra»: lo que se quiere es otra cosa que la compra.
        if (preg_match('/\bno (?:la|lo|las|los) (?:cargues|cargues|registres|pases)\b[^.?!]{0,25}\bcompra/', $n)) {

            return true;
        }

        foreach (preg_split('/[.?!]+/', $n) as $oracion) {

            $oracion = trim($oracion);

            if ($oracion === '') {
                continue;
            }

            $de_la_foto = '(?:foto|imagen|columna|figura|listado|factura|planilla|remito)';

            // «el precio unitario … figura en la columna», «los costos de la foto».
            if (preg_match('/\b(?:precio|precios|costo|costos|importe|importes|unitario)\b[^.?!]{0,70}\b' . $de_la_foto . '\b/', $oracion)
                || preg_match('/\b' . $de_la_foto . '\b[^.?!]{0,70}\b(?:precio|precios|costo|costos|importe|importes|unitario)\b/', $oracion)) {

                return true;
            }

            // Alta o actualización de artículos / productos / precios a partir de la foto, el listado o la factura.
            if (preg_match('/\b(?:alta|actualiza\w*|actualizar)\b/', $oracion)
                && preg_match('/\b(?:articulos?|productos?|precios?|costos?)\b/', $oracion)
                && preg_match('/\b' . $de_la_foto . '\b/', $oracion)) {

                return true;
            }
        }

        return false;
    }

    /**
     * true si el mensaje del asistente ofrece leer los precios de la foto («¿querés que lea los precios…?»).
     *
     * @param  string  $texto
     * @return bool
     */
    public static function ofrece_leer_los_precios($texto)
    {
        $n = self::normalizar($texto);

        return (bool) preg_match('/\b(?:lea|leo|leer|leas|leyera|lei)\b[^.?!]{0,50}\b(?:precios?|costos?|importes?)\b/', $n);
    }

    /**
     * La columna de precio que nombró la persona («la columna que dice Pr.Un.F.») en el último mensaje de la ventana donde la
     * nombró, o '' si no nombró ninguna. Es parte de la clave de caché de la lectura con precios.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  int  $hasta_id
     * @return string
     */
    public static function columna_pedida(AiConversation $conversation, $hasta_id)
    {
        $mensajes = array_reverse(self::mensajes_de_la_persona($conversation, (int) $hasta_id));

        foreach ($mensajes as $mensaje) {

            if (preg_match('/columna\s+(?:que\s+dice|llamada|titulada|rotulada|de)\s+["«\']?([^"»\',;?!\n]{2,40}?)["»\']?\s*(?:[,;?!\n]|\s+(?:de la|del|para|que|y)\b|$)/iu', (string) $mensaje->contenido, $m)) {

                return trim(rtrim(trim($m[1]), ' '));
            }
        }

        return '';
    }

    /** @var array<int, bool> Ids de assistant cuyo turno llevó al modelo una transcripción CON precios. */
    protected static $turnos_con_precios = [];

    /**
     * Anota que en el turno de este assistant viajó al modelo una transcripción con precios.
     *
     * @param  int  $assistant_id
     * @return void
     */
    public static function marcar_turno_con_precios($assistant_id)
    {
        self::$turnos_con_precios[(int) $assistant_id] = true;
    }

    /**
     * true si en el turno de este assistant viajó una transcripción con precios. Con eso NINGUNA acción del turno se
     * autoconfirma, del tipo que sea y en cualquier modo de confianza (ronda 2 de A3, decisión del coordinador): queda
     * propuesta y espera el sí de la persona. Sin esa transcripción el modo directo queda como siempre.
     *
     * @param  \App\Models\AiMessage|null  $assistant
     * @return bool
     */
    public static function el_turno_leyo_precios($assistant)
    {
        return !is_null($assistant) && !empty(self::$turnos_con_precios[(int) $assistant->id]);
    }

    /**
     * Agrega al final del texto los importes de las tarjetas de artículo (alta o edición) que este turno dejó esperando el
     * sí, si el modelo no los escribió. «Leído de la foto: …» SÓLO si esa cifra está en la transcripción con precios de este
     * turno; si no, «Importe que se va a guardar: …» (nunca se le atribuye a la foto un número que no está ahí). Sin lectura con
     * precios en el turno, el texto queda como está.
     *
     * @param  string  $texto  El texto final.
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant
     * @return string
     */
    public static function con_lo_leido_a_la_vista($texto, AiConversation $conversation, AiMessage $assistant)
    {
        if (!self::el_turno_leyo_precios($assistant)) {

            return $texto;
        }

        $de_la_transcripcion = [];

        foreach (TranscripcionDeFotosIaHelper::ultima_lectura()['textos'] as $leido) {

            $de_la_transcripcion = array_merge($de_la_transcripcion, self::numeros_de((string) $leido));
        }

        $tarjetas = AiMessageAction::where('ai_conversation_id', $conversation->id)
                                    ->where('ai_message_id', $assistant->id)
                                    ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
                                    ->whereIn('tipo', [AiMessageAction::TIPO_ALTA, AiMessageAction::TIPO_EDICION])
                                    ->get();

        $lineas = [];

        foreach ($tarjetas as $tarjeta) {

            $datos = is_array($tarjeta->datos) ? $tarjeta->datos : [];

            if (!isset($datos['entidad']) || $datos['entidad'] !== 'article' || !isset($datos['pedidos']) || !is_array($datos['pedidos'])) {

                continue;
            }

            foreach (['cost' => 'costo', 'price' => 'precio'] as $campo => $rotulo) {

                if (!isset($datos['pedidos'][$campo]) || !is_numeric($datos['pedidos'][$campo]) || (float) $datos['pedidos'][$campo] <= 0) {

                    continue;
                }

                $valor = (float) $datos['pedidos'][$campo];

                if (self::el_texto_trae_el_numero($texto, $valor)) {

                    continue;
                }

                $lineas[] = (self::esta_entre($valor, $de_la_transcripcion) ? 'Leído de la foto: ' : 'Importe que se va a guardar: ')
                    . self::nombre_del_articulo($tarjeta, (int) $conversation->user_id) . ', ' . $rotulo . ' ' . FormatoIaHelper::monto($valor) . '.';
            }
        }

        if (!count($lineas)) {

            return $texto;
        }

        return rtrim($texto) . "\n\n" . implode("\n", $lineas);
    }

    /**
     * true si el texto ya trae el número (con o sin separador de miles).
     *
     * @param  string  $texto
     * @param  float  $valor
     * @return bool
     */
    protected static function el_texto_trae_el_numero($texto, $valor)
    {
        return self::esta_entre($valor, self::numeros_de($texto));
    }

    /**
     * El nombre del artículo de una tarjeta (el del alta, o el que ya existe en la edición).
     *
     * @param  \App\Models\AiMessageAction  $tarjeta
     * @param  int  $owner_id
     * @return string
     */
    protected static function nombre_del_articulo(AiMessageAction $tarjeta, $owner_id)
    {
        $datos = is_array($tarjeta->datos) ? $tarjeta->datos : [];

        if (isset($datos['pedidos']['name']) && trim((string) $datos['pedidos']['name']) !== '') {

            return (string) $datos['pedidos']['name'];
        }

        if (isset($datos['id'])) {

            $nombre = Article::where('user_id', (int) $owner_id)->where('id', (int) $datos['id'])->value('name');

            if (!is_null($nombre)) {

                return (string) $nombre;
            }
        }

        return 'el artículo';
    }

    /**
     * Los valores numéricos que puede significar cada número escrito en el texto («16.900», «$16.900», «16900»,
     * «16.900,50»): se toman las dos lecturas posibles (punto de miles o de decimales).
     *
     * @param  string  $texto
     * @return array<int, float>
     */
    protected static function numeros_de($texto)
    {
        $valores = [];

        if (!preg_match_all('/\d[\d.,]*\d|\d/u', (string) $texto, $coincidencias)) {

            return [];
        }

        foreach ($coincidencias[0] as $numero) {

            // Lectura argentina: el punto separa miles y la coma los decimales.
            $valores[] = (float) str_replace(',', '.', str_replace('.', '', $numero));

            // Lectura simple: la coma separa miles y el punto los decimales.
            $valores[] = (float) str_replace(',', '', $numero);

            // Lectura con la coma decimal y sin miles.
            $valores[] = (float) str_replace(',', '.', $numero);
        }

        return $valores;
    }

    /**
     * true si el valor figura entre los números (con una tolerancia de medio centavo).
     *
     * @param  float  $valor
     * @param  array<int, float>  $numeros
     * @return bool
     */
    protected static function esta_entre($valor, array $numeros)
    {
        foreach ($numeros as $numero) {

            if (abs((float) $numero - (float) $valor) < 0.005) {

                return true;
            }
        }

        return false;
    }

    /**
     * Los mensajes de la persona que cuentan para decidir si pidió los precios: desde el de la foto (y los 3
     * anteriores de hasta 15 minutos antes) o, si en esta conversación no hay foto, los últimos.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  int  $hasta_id
     * @return array<int, \App\Models\AiMessage>
     */
    protected static function mensajes_de_la_persona(AiConversation $conversation, $hasta_id)
    {
        $recientes = AiMessage::where('ai_conversation_id', $conversation->id)
                                ->where('rol', 'user')
                                ->where('id', '<=', $hasta_id > 0 ? $hasta_id : PHP_INT_MAX)
                                ->where('created_at', '>=', Carbon::now()->subMinutes(self::MINUTOS_DE_LA_DECISION))
                                ->orderBy('id', 'DESC')
                                ->withCount('imagenes')
                                ->limit(self::MAXIMO_DE_MENSAJES)
                                ->get(['id', 'contenido', 'created_at'])
                                ->all();

        // El más viejo con foto dentro de lo reciente.
        $indice_de_la_foto = null;

        foreach ($recientes as $i => $mensaje) {

            if ((int) $mensaje->imagenes_count > 0) {

                $indice_de_la_foto = $i;
            }
        }

        if (is_null($indice_de_la_foto)) {

            $elegidos = array_slice($recientes, 0, self::MENSAJES_ANTERIORES + 1);

        } else {

            // Desde la foto hasta ahora, más los 3 anteriores de hasta 15 minutos antes de ella.
            $elegidos = array_slice($recientes, 0, $indice_de_la_foto + 1);
            $de_la_foto = $recientes[$indice_de_la_foto];

            for ($j = $indice_de_la_foto + 1; $j <= $indice_de_la_foto + self::MENSAJES_ANTERIORES && isset($recientes[$j]); $j++) {

                $cerca = !is_null($de_la_foto->created_at) && !is_null($recientes[$j]->created_at)
                    && $recientes[$j]->created_at->diffInMinutes($de_la_foto->created_at) <= self::MINUTOS_ANTERIORES;

                if (!$cerca) {
                    break;
                }

                $elegidos[] = $recientes[$j];
            }
        }

        // En orden cronológico (el último es el más nuevo).
        return array_reverse($elegidos);
    }

    /**
     * Minúsculas, sin tildes y con los espacios colapsados; los puntos y signos de cierre se conservan para partir
     * en oraciones.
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

        return trim(preg_replace('/\s+/', ' ', (string) $texto));
    }
}
