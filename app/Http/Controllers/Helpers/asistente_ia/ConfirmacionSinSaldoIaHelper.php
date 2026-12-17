<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use Illuminate\Support\Facades\Log;

/**
 * El «sí» escrito con el saldo de IA agotado (misión asistente-diario-20261217, unidad A1, W5).
 *
 * 🔴 EL CASO REAL. Un negocio superó su tope del plan; el asistente había dejado una tarjeta de alta propuesta dos
 * minutos antes y el dueño contestó «Si». El corte por tope contestaba el texto de límite sin mirar la tarjeta: el
 * «sí» no ejecutaba nada, aunque el botón Confirmar del panel sí funciona con el saldo agotado (no gasta IA). Era el
 * único camino cortado.
 *
 * Acá se reusa el camino determinista de siempre (ConfirmacionDeterministaIaHelper::quizas_confirmar), que sólo
 * confirma un «sí» simple a UNA tarjeta vigente de ESA conversación (y por lo tanto de esa persona), sin llamar a la
 * IA ni despachar ningún job. Con el saldo agotado se excluyen los tipos de tarjeta que gastan IA al ejecutarse.
 * Cualquier duda (sin tarjeta, no es un sí simple, tarjeta de otro tipo) devuelve null y el corte contesta el texto de
 * límite como siempre. Nunca lanza.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class ConfirmacionSinSaldoIaHelper
{
    /**
     * Tipos de tarjeta que gastan IA al ejecutarse: con el saldo agotado no se confirman por un «sí».
     */
    const TIPOS_QUE_GASTAN_IA = [
        AiMessageAction::TIPO_IMAGENES_CATEGORIAS,
        AiMessageAction::TIPO_IMAGEN_CATEGORIA,
        AiMessageAction::TIPO_IMAGENES_ARTICULOS,
        AiMessageAction::TIPO_COMPRA_CON_FACTURA,
        AiMessageAction::TIPO_REINTENTO_ESCANEO,
    ];

    /**
     * Si el mensaje de la persona es un «sí» simple a una tarjeta vigente, la ejecuta y devuelve el texto de
     * respuesta (lo que quedó hecho, o el motivo si se rechazó) con el texto del límite al final. Null si no había
     * nada que confirmar: ahí contesta sólo el límite.
     *
     * Una tarjeta que se ejecutó pasa a `confirmada`, así que un reintento del mismo mensaje no la ejecuta dos veces.
     * Si la ejecución falla, el texto lo dice (nunca se da por hecho).
     *
     * @param  \App\Models\AiConversation  $conversation  La conversación del turno (de la persona que escribe).
     * @param  \App\Models\AiMessage  $assistant  El assistant del turno, todavía vacío.
     * @param  array  $estado_del_tope  Lo que devolvió TopeDeTokensHelper::estado().
     * @return string|null
     */
    public static function respuesta(AiConversation $conversation, AiMessage $assistant, array $estado_del_tope)
    {
        try {

            /*
             * Este assistant nace en el corte y nunca va a llamar a la IA: que la pestaña no sepa pintar tarjetas
             * (acciones_habilitadas en false) no cambia que la tarjeta ya existe. Sólo en memoria, sin guardar.
             */
            $habilitadas_antes = $assistant->acciones_habilitadas;
            $assistant->acciones_habilitadas = true;

            try {

                $confirmacion = ConfirmacionDeterministaIaHelper::quizas_confirmar($conversation, $assistant, self::TIPOS_QUE_GASTAN_IA);

            } finally {

                // Se devuelve el valor original: quien guarda el assistant después no tiene que persistir este cambio.
                $assistant->acciones_habilitadas = $habilitadas_antes;
                $assistant->syncOriginal('acciones_habilitadas');
            }

            if (is_null($confirmacion)) {

                return null;
            }

            $texto = self::texto_del_resultado($conversation, $assistant, $confirmacion);

            return $texto . "\n\n" . TopeDeTokensHelper::mensaje_limite($estado_del_tope);

        } catch (\Throwable $e) {

            Log::warning('ConfirmacionSinSaldoIaHelper: no se pudo confirmar el sí con el saldo agotado.', [
                'ai_conversation_id' => (int) $conversation->id,
                'error'              => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Lo que se le cuenta a la persona de la ejecución: por WhatsApp el texto de siempre del canal; en los otros
     * canales (o si ese texto no se pudo armar) el de respaldo; si se rechazó, el motivo.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant
     * @param  array  $confirmacion  Lo que devolvió quizas_confirmar().
     * @return string
     */
    protected static function texto_del_resultado(AiConversation $conversation, AiMessage $assistant, array $confirmacion)
    {
        $resultado = isset($confirmacion['resultado']) ? $confirmacion['resultado'] : [];

        // Rechazada: el motivo, tal cual (la tarjeta sigue propuesta y nada se da por hecho).
        if (!isset($confirmacion['cadena']) && empty($resultado['ok'])) {

            return ConfirmacionDeterministaIaHelper::respuesta_para_whatsapp($conversation, $assistant, $confirmacion);
        }

        $texto = null;

        if ((string) $assistant->canal === AiMessage::CANAL_WHATSAPP) {

            $texto = ConfirmacionDeterministaIaHelper::respuesta_para_whatsapp($conversation, $assistant, $confirmacion);
        }

        if (is_null($texto)) {

            $texto = ConfirmacionDeterministaIaHelper::texto_de_respaldo($confirmacion);
        }

        return is_null($texto) ? 'No pude confirmar la carga.' : $texto;
    }
}
