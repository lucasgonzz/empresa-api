<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageImagen;

/**
 * No cargar un stock que nadie dijo (misión asistente-diario-20261217, unidad A5, W7).
 *
 * 🔴 EL CASO REAL. Un dueño pidió dar de alta dos vinos («Exactamente igual que el malbec», «Es el mismo costo»). Nadie
 * habló de stock, pero el modelo armó el alta con `cajas: 2, cajas_confirmadas: true` y el artículo quedó con
 * existencias inventadas.
 *
 * Es una guarda ANGOSTA y del lado de dejar pasar: rechaza (con un error que el modelo lee y corrige en el mismo
 * turno, sin preguntarle nada a la persona) SÓLO si el stock es nuevo y en NINGÚN mensaje de la persona de esta
 * conversación aparece el número (en dígitos o en palabras), una palabra de stock ni un archivo adjunto. Ante la
 * duda, deja pasar. No corre en MCP, en turnos desatendidos ni sin mensajes de la persona. Nunca lanza.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class StockInicialDichoIaHelper
{
    /** Lo que se le dice al modelo: que rearme la tarjeta sin stock y se lo avise a la persona. */
    const MENSAJE = 'La persona no dijo stock: volvé a proponerla sin stock y avisale que queda sin stock cargado.';

    /** Palabras que hablan de stock (normalizadas, sin tildes). */
    const PALABRAS_DE_STOCK = '/\b(?:stock|cantidad\w*|unidad\w*|cajas?|botellas?|deposit\w*|bultos?|existencia\w*|docena\w*)\b/';

    /** Cantidades escritas en palabras. */
    const NUMEROS_EN_PALABRAS = [
        'un' => 1, 'uno' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7,
        'ocho' => 8, 'nueve' => 9, 'diez' => 10, 'once' => 11, 'doce' => 12, 'trece' => 13, 'catorce' => 14, 'quince' => 15,
        'dieciseis' => 16, 'diecisiete' => 17, 'dieciocho' => 18, 'diecinueve' => 19, 'veinte' => 20, 'veintiuno' => 21,
        'veintidos' => 22, 'veintitres' => 23, 'veinticuatro' => 24, 'veinticinco' => 25, 'veintiseis' => 26,
        'treinta' => 30, 'cuarenta' => 40, 'cincuenta' => 50, 'sesenta' => 60, 'setenta' => 70, 'ochenta' => 80,
        'noventa' => 90, 'cien' => 100, 'ciento' => 100, 'docena' => 12, 'media docena' => 6,
    ];

    /**
     * El error para el modelo si el alta trae un stock NUEVO que la persona no dijo; null si pasa.
     *
     * @param  \App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que está proponiendo.
     * @param  array  $extras  Los extras recibidos de la propuesta (stock_inicial, descripción, etc.).
     * @param  array  $bebida  La parte `bebida` de la propuesta (cajas, botellas_por_caja, stock_unidades).
     * @return array|null  RespuestaDeCargaIa::error(...) o null.
     */
    public static function rechazo(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $extras, array $bebida)
    {
        try {

            if (is_null($contexto->conversation) || (string) $mensaje->canal === AiMessage::CANAL_MCP) {

                return null;
            }

            if (DespertadorDeTareasIaHelper::es_turno_desatendido($contexto->conversation, $mensaje)) {

                return null;
            }

            $cantidades = self::cantidades_nuevas($extras, $bebida);

            if (!count($cantidades)) {

                return null;
            }

            $mensajes = AiMessage::where('ai_conversation_id', (int) $contexto->conversation->id)
                                    ->where('rol', 'user')
                                    ->where('id', '<', (int) $mensaje->id)
                                    ->get(['id', 'contenido', 'archivos']);

            // Sin mensajes de la persona no hay con qué comparar: pasa como hoy.
            if (!count($mensajes)) {

                return null;
            }

            foreach ($mensajes as $de_la_persona) {

                if (self::lo_dijo($de_la_persona, $cantidades)) {

                    return null;
                }
            }

            return RespuestaDeCargaIa::error(self::MENSAJE);

        } catch (\Throwable $e) {

            // Ante cualquier falla, la guarda no actúa: es lo que pasaba antes.
            return null;
        }
    }

    /**
     * Las cantidades de stock NUEVO de la propuesta (cajas y unidades), mayores a cero. Vacío si no hay stock nuevo.
     *
     * @param  array  $extras
     * @param  array  $bebida
     * @return array<int, float>
     */
    protected static function cantidades_nuevas(array $extras, array $bebida)
    {
        $cantidades = [];

        if (isset($bebida['cajas']) && is_numeric($bebida['cajas']) && (float) $bebida['cajas'] > 0) {

            $cajas = (float) $bebida['cajas'];
            $cantidades[] = $cajas;

            if (isset($bebida['botellas_por_caja']) && is_numeric($bebida['botellas_por_caja']) && (float) $bebida['botellas_por_caja'] > 0) {

                $cantidades[] = $cajas * (float) $bebida['botellas_por_caja'];
            }
        }

        if (isset($bebida['stock_unidades']) && is_numeric($bebida['stock_unidades']) && (float) $bebida['stock_unidades'] > 0) {

            $cantidades[] = (float) $bebida['stock_unidades'];
        }

        // El stock inicial de un alta común puede venir como número o como «20 unidades».
        if (isset($extras['stock_inicial'])) {

            $crudo = $extras['stock_inicial'];

            if (is_array($crudo) && isset($crudo['cantidad'])) {
                $crudo = $crudo['cantidad'];
            }

            if (is_numeric($crudo) && (float) $crudo > 0) {

                $cantidades[] = (float) $crudo;

            } elseif (is_string($crudo) && preg_match('/\d+(?:[.,]\d+)?/', $crudo, $m) && (float) str_replace(',', '.', $m[0]) > 0) {

                $cantidades[] = (float) str_replace(',', '.', $m[0]);
            }
        }

        return $cantidades;
    }

    /**
     * true si el mensaje de la persona dice alguna de las cantidades, habla de stock o trae un adjunto.
     *
     * @param  \App\Models\AiMessage  $de_la_persona
     * @param  array<int, float>  $cantidades
     * @return bool
     */
    protected static function lo_dijo(AiMessage $de_la_persona, array $cantidades)
    {
        // Un adjunto (foto o archivo): el stock puede venir ahí.
        if (is_array($de_la_persona->archivos) && count($de_la_persona->archivos)) {

            return true;
        }

        if (AiMessageImagen::where('ai_message_id', (int) $de_la_persona->id)->exists()) {

            return true;
        }

        $n = self::normalizar((string) $de_la_persona->contenido);

        if ($n === '') {

            return false;
        }

        if (preg_match(self::PALABRAS_DE_STOCK, $n)) {

            return true;
        }

        // El número en dígitos («12», «12,5», «1.200»).
        if (preg_match_all('/\d[\d.,]*/', $n, $numeros)) {

            foreach ($numeros[0] as $numero) {

                $simple = (float) str_replace(',', '.', str_replace('.', '', rtrim($numero, '.,')));
                $con_punto = (float) str_replace(',', '.', rtrim($numero, '.,'));

                foreach ($cantidades as $cantidad) {

                    if (abs($simple - $cantidad) < 0.005 || abs($con_punto - $cantidad) < 0.005) {

                        return true;
                    }
                }
            }
        }

        // El número en palabras («doce», «media docena»).
        foreach (self::NUMEROS_EN_PALABRAS as $palabra => $valor) {

            if (preg_match('/\b' . $palabra . '\b/', $n)) {

                foreach ($cantidades as $cantidad) {

                    if (abs($valor - $cantidad) < 0.005) {

                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Minúsculas, sin tildes y con los espacios colapsados.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function normalizar($texto)
    {
        $texto = strtr(mb_strtolower(trim($texto)), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        return trim(preg_replace('/\s+/', ' ', $texto));
    }
}
