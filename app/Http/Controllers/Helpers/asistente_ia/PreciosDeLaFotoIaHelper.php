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
    const MAXIMO_DE_MENSAJES = 12;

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
     * Los ids de las tarjetas de artículo (alta o edición) de ESTE turno con un costo o precio que la persona no
     * escribió ni aceptó, en una conversación donde llegó una foto. Sin foto en la conversación no hay nada «leído de
     * una foto»: devuelve vacío y nada cambia para los demás casos.
     *
     * Un número vale si la persona lo escribió en cualquier mensaje de esta conversación (con o sin separador de
     * miles) o si estaba en el mensaje anterior del asistente y ella contestó un «sí» simple.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant  El assistant del turno.
     * @return array<int, array{tarjeta_id: int, campos: array<string, float>}>
     */
    public static function costos_sin_decir(AiConversation $conversation, AiMessage $assistant)
    {
        if (!self::hay_una_foto_en_la_conversacion($conversation)) {

            return [];
        }

        $tarjetas = AiMessageAction::where('ai_conversation_id', $conversation->id)
                                    ->where('ai_message_id', $assistant->id)
                                    ->whereIn('tipo', [AiMessageAction::TIPO_ALTA, AiMessageAction::TIPO_EDICION])
                                    ->get();

        $dichos = null;
        $encontradas = [];

        foreach ($tarjetas as $tarjeta) {

            $datos = is_array($tarjeta->datos) ? $tarjeta->datos : [];

            if (!isset($datos['entidad']) || $datos['entidad'] !== 'article' || !isset($datos['pedidos']) || !is_array($datos['pedidos'])) {

                continue;
            }

            $campos = [];

            foreach (['cost', 'price'] as $campo) {

                if (isset($datos['pedidos'][$campo]) && is_numeric($datos['pedidos'][$campo]) && (float) $datos['pedidos'][$campo] > 0) {

                    $campos[$campo] = (float) $datos['pedidos'][$campo];
                }
            }

            if (!count($campos)) {

                continue;
            }

            if (is_null($dichos)) {

                $dichos = self::numeros_dichos_por_la_persona($conversation, $assistant);
            }

            $sin_decir = [];

            foreach ($campos as $campo => $valor) {

                if (!self::esta_entre($valor, $dichos)) {

                    $sin_decir[$campo] = $valor;
                }
            }

            if (count($sin_decir)) {

                $encontradas[] = ['tarjeta_id' => (int) $tarjeta->id, 'campos' => $sin_decir];
            }
        }

        return $encontradas;
    }

    /**
     * Lo que se agrega al final del texto cuando el modelo no mostró el número leído de la foto: «Leído de la foto:
     * <artículo>, costo $ X.». Vacío si no hay nada que agregar (no hay tarjetas sin decir o el número ya está).
     *
     * @param  string  $texto  El texto final.
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant
     * @return string  El texto final, con el agregado si hacía falta.
     */
    public static function con_lo_leido_a_la_vista($texto, AiConversation $conversation, AiMessage $assistant)
    {
        $lineas = [];

        foreach (self::costos_sin_decir($conversation, $assistant) as $sin_decir) {

            $tarjeta = AiMessageAction::find($sin_decir['tarjeta_id']);

            if (is_null($tarjeta) || $tarjeta->estado !== AiMessageAction::ESTADO_PROPUESTA) {

                continue;
            }

            $partes = [];

            foreach ($sin_decir['campos'] as $campo => $valor) {

                if (!self::el_texto_trae_el_numero($texto, $valor)) {

                    $partes[] = ($campo === 'cost' ? 'costo ' : 'precio ') . FormatoIaHelper::monto($valor);
                }
            }

            if (count($partes)) {

                $lineas[] = 'Leído de la foto: ' . self::nombre_del_articulo($tarjeta, (int) $conversation->user_id) . ', ' . implode(', ', $partes) . '.';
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
     * true si en las últimas 24 horas la persona mandó una foto en esta conversación o en una hermana (misma persona,
     * mismo dueño y mismo canal: ahí puede venir la foto que el asistente vuelve a leer, ver A2).
     *
     * @param  \App\Models\AiConversation  $conversation
     * @return bool
     */
    protected static function hay_una_foto_en_la_conversacion(AiConversation $conversation)
    {
        $ids = [(int) $conversation->id];

        foreach (FotosDeLaConversacionIaHelper::conversaciones_del_mismo_canal(ContextoDeCargaIa::de_la_conversacion($conversation)) as $id) {

            $ids[] = (int) $id;
        }

        return AiMessageImagen::where('user_id', (int) $conversation->user_id)
                                ->where('created_at', '>=', Carbon::now()->subHours(FotosDeLaConversacionIaHelper::HORAS))
                                ->whereIn('ai_message_id', function ($q) use ($ids) {
                                    $q->select('id')->from('ai_messages')
                                      ->whereIn('ai_conversation_id', $ids)
                                      ->where('rol', 'user');
                                })
                                ->exists();
    }

    /**
     * Todos los números que la persona escribió en esta conversación, más los del mensaje anterior del asistente si
     * su último mensaje es un «sí» simple.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant
     * @return array<int, float>
     */
    protected static function numeros_dichos_por_la_persona(AiConversation $conversation, AiMessage $assistant)
    {
        $mensajes = AiMessage::where('ai_conversation_id', $conversation->id)
                                ->where('rol', 'user')
                                ->where('id', '<', $assistant->id)
                                ->orderBy('id')
                                ->get(['id', 'contenido']);

        $numeros = [];

        foreach ($mensajes as $mensaje) {

            $numeros = array_merge($numeros, self::numeros_de((string) $mensaje->contenido));
        }

        $ultimo = count($mensajes) ? $mensajes[count($mensajes) - 1] : null;

        if (!is_null($ultimo) && ConfirmacionDeterministaIaHelper::es_afirmacion($ultimo->contenido)) {

            $anterior = AiMessage::where('ai_conversation_id', $conversation->id)
                                    ->where('rol', 'assistant')
                                    ->where('id', '<', $ultimo->id)
                                    ->whereNotNull('contenido')
                                    ->orderBy('id', 'DESC')
                                    ->value('contenido');

            if (!is_null($anterior)) {

                $numeros = array_merge($numeros, self::numeros_de((string) $anterior));
            }
        }

        return $numeros;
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
