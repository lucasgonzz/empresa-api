<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use Illuminate\Support\Facades\Log;

/**
 * EL «SEGUÍ» DESPUÉS DE UN TURNO CORTADO RETOMA LO QUE QUEDÓ PENDIENTE (misión asistente-diario-20261119, rama B, M1).
 *
 * 🔴 EL CASO REAL (Ferre Total, conv 72, 18/11/2026, 723-725). El asistente dijo «Primero confirmame la activación en
 * la tienda de los 145, y después te confirmo el alta de fotos»; Pablo dijo «Si» y el turno registró la masiva…
 * y se cortó con «cURL error 28 … 60000 ms» contra el proveedor de IA. Al dueño le llegó «Quedó hecho: … No llegué a
 * terminar esta respuesta. Escribime «seguí» y sigo con lo que falta.». Las dos fotos (principal y paleta) nunca se
 * cargaron. Con un «seguí», el modelo solo veía ese texto: nada le decía qué era «lo que falta».
 *
 * Lo que hace este helper:
 *   - aplica(): el mensaje que se contesta es un «seguí» corto («seguí», «continuá», «dale, seguí con lo que
 *     falta»), y la respuesta anterior del asistente quedó CORTADA: su `error_mensaje` empieza con «turno sin
 *     terminar» (lo escribe AsistenteIaService::respuesta_sin_terminar() vía el job) o su texto trae el cierre de un
 *     turno sin terminar.
 *   - nota(): le dice al modelo que el turno anterior se cortó, cuál era el pedido que estaba resolviendo (el mensaje
 *     de la persona anterior al corte) y que retome lo anunciado y no hecho, mirando las líneas [Tarjeta …] para no
 *     repetir lo registrado.
 *
 * No ejecuta nada: es una nota. Lo que necesita el sí lo sigue necesitando.
 *
 * Nunca lanza: si algo falla, no hay nota y el turno sigue como antes.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class SeguiTrasUnCorteIaHelper
{
    /** Largo máximo, ya normalizado, de un «seguí». Uno de más casi siempre trae otro pedido adentro. */
    const LARGO_MAXIMO = 40;

    /** Cómo empieza un «seguí», ya normalizado (sin tildes ni signos). */
    const COMIENZOS = ['segui', 'sigue', 'segui nomas', 'continua', 'continuá', 'proseguí', 'segui por favor', 'dale segui', 'dale continua', 'ok segui', 'si segui'];

    /** Lo que identifica en el TEXTO un turno que no terminó (los dos cierres que existen). */
    const MARCAS_DE_CORTE = ['No llegué a terminar esta respuesta', self::MARCA_DE_RECORTE_POR_LARGO];

    /**
     * El comienzo del aviso con el que TextoFinalIaHelper::AVISO_DE_RESPUESTA_RECORTADA cierra una respuesta recortada por largo
     * (misión asistente-diario-20261214-b, Q1: el «seguí» posterior no recibía ayuda y el modelo volvía a escribir las filas).
     */
    const MARCA_DE_RECORTE_POR_LARGO = 'La respuesta era más larga y la recorté';

    /** El prefijo con el que el job deja el detalle técnico de un turno sin terminar (respuesta_sin_terminar()). */
    const PREFIJO_DEL_DETALLE = 'turno sin terminar';

    /** Largo máximo del pedido que se cita en la nota. */
    const LARGO_DEL_PEDIDO = 400;

    /**
     * La nota para pegarle al «seguí», o null si no corresponde.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant_message  El assistant que se está generando.
     * @return string|null
     */
    public static function nota(AiConversation $conversation, AiMessage $assistant_message)
    {
        try {

            $pedido = AiMessage::where('ai_conversation_id', $conversation->id)
                                ->where('rol', 'user')
                                ->where('id', '<', $assistant_message->id)
                                ->orderBy('id', 'DESC')
                                ->first();

            // Un «seguí» o, después de un recorte por largo, el pedido del archivo («NECESITO EL EXCEL»): los dos retoman lo que quedó.
            $pide_el_archivo = !is_null($pedido) && !self::es_segui($pedido->contenido) && self::pide_el_archivo($pedido->contenido);

            if (is_null($pedido) || (!self::es_segui($pedido->contenido) && !$pide_el_archivo)) {

                return null;
            }

            $cortado = AiMessage::where('ai_conversation_id', $conversation->id)
                                ->where('rol', 'assistant')
                                ->where('id', '<', $pedido->id)
                                ->orderBy('id', 'DESC')
                                ->first();

            if (is_null($cortado) || !self::quedo_cortado($cortado)) {

                return null;
            }

            // El pedido del archivo sólo vale después de un recorte por LARGO (no de una falla de conexión).
            if ($pide_el_archivo && !self::fue_recorte_por_largo($cortado)) {

                return null;
            }

            $original = AiMessage::where('ai_conversation_id', $conversation->id)
                                    ->where('rol', 'user')
                                    ->where('id', '<', $cortado->id)
                                    ->orderBy('id', 'DESC')
                                    ->value('contenido');

            $original = trim((string) $original);

            // Un recorte por LARGO (no por una falla): lo consultado en ese turno no viaja en el historial y las filas no se escriben.
            if (self::fue_recorte_por_largo($cortado)) {

                return '[El sistema: tu respuesta anterior se cortó por LARGO (la conexión anduvo bien) y la persona te pide que sigas.'
                    . ($original === '' ? '' : ' Lo que estabas resolviendo era su mensaje «' . mb_substr($original, 0, self::LARGO_DEL_PEDIDO) . '».')
                    . ' Lo que consultaste en ese turno no está en el historial: volvé a consultarlo. Un listado largo o un archivo no lo '
                    . 'escribas ni mandes sus filas: armalo con la herramienta del servidor (exportar_compras_excel, exportar_pedido_de_reposicion, '
                    . 'exportar_articulos_excel, exportar_ventas_excel). 🔴 Un «seguí» NO confirma ninguna tarjeta: lo que estaba esperando el '
                    . 'sí sigue esperando un sí explícito de la persona; no llames a confirmar_carga_pendiente por este mensaje.]';
            }

            return '[El sistema: tu respuesta anterior se CORTÓ antes de terminar (una falla de conexión con el proveedor de IA o el '
                . 'tiempo del turno) y la persona te pide que sigas.'
                . ($original === '' ? '' : ' Lo que estabas resolviendo era su mensaje «' . mb_substr($original, 0, self::LARGO_DEL_PEDIDO) . '».')
                . ' Retomá desde donde quedó: hacé lo que le habías anunciado y todavía no está hecho (por ejemplo, una carga que '
                . 'dijiste que ibas a armar «en un segundo paso»). Mirá las líneas [Tarjeta …] para no repetir lo que ya quedó '
                . 'registrado, y no le vuelvas a preguntar lo que ya te contestó. Si lo que falta necesita su sí, armá la propuesta '
                . 'en ESTE turno y pedíselo una sola vez. 🔴 Un «seguí» NO confirma ninguna tarjeta: lo que estaba esperando el sí '
                . 'sigue esperando un sí explícito de la persona; no llames a confirmar_carga_pendiente por este mensaje.]';

        } catch (\Throwable $e) {

            Log::warning('SeguiTrasUnCorteIaHelper: no se pudo revisar el «seguí»; sigue sin nota.', [
                'ai_conversation_id' => (int) $conversation->id,
                'error'              => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** Largo máximo (normalizado) de un pedido de archivo para tomarlo como retomar lo que quedó. */
    const LARGO_MAXIMO_DEL_PEDIDO_DE_ARCHIVO = 120;

    /**
     * true si el mensaje del asistente quedó recortado por LARGO (no por una falla de conexión).
     *
     * @param  \App\Models\AiMessage  $mensaje
     * @return bool
     */
    public static function fue_recorte_por_largo(AiMessage $mensaje)
    {
        return mb_strpos((string) $mensaje->contenido, self::MARCA_DE_RECORTE_POR_LARGO) !== false
            && mb_strpos((string) $mensaje->contenido, 'No llegué a terminar esta respuesta') === false
            && mb_strpos((string) $mensaje->error_mensaje, self::PREFIJO_DEL_DETALLE) !== 0;
    }

    /**
     * true si el texto es un pedido corto del archivo («NECESITO EL EXCEL», «quiero el archivo de excel», «pasame la planilla»).
     *
     * @param  string|null  $texto
     * @return bool
     */
    public static function pide_el_archivo($texto)
    {
        $normalizado = VeracidadDelTurnoIaHelper::normalizar((string) $texto);

        if ($normalizado === '' || mb_strlen($normalizado) > self::LARGO_MAXIMO_DEL_PEDIDO_DE_ARCHIVO || preg_match('/[?¿]/u', (string) $texto)) {

            return false;
        }

        return preg_match('/\b(?:excel|archivo|planilla|xlsx)\b/', $normalizado) === 1;
    }

    /**
     * true si el texto invita a la persona a escribir «seguí» («Escribime «seguí» y continúo desde acá.»): lo escribe el aviso fijo del recorte
     * por largo y, desde el 14/12/2026, también el modelo imitándolo.
     *
     * @param  string|null  $texto
     * @return bool
     */
    public static function invita_a_segui($texto)
    {
        $normalizado = VeracidadDelTurnoIaHelper::normalizar((string) $texto);

        return preg_match('/\b(?:escribime|escribi|decime|pedime|mandame|contestame)\s+(?:la palabra\s+)?segui\b/', $normalizado) === 1;
    }

    /**
     * true si el texto es un «seguí» corto y nada más.
     *
     * @param  string|null  $texto
     * @return bool
     */
    public static function es_segui($texto)
    {
        if (preg_match('/[?¿]/u', (string) $texto)) {

            return false;
        }

        $normalizado = VeracidadDelTurnoIaHelper::normalizar((string) $texto);

        if ($normalizado === '' || mb_strlen($normalizado) > self::LARGO_MAXIMO) {

            return false;
        }

        foreach (self::COMIENZOS as $comienzo) {

            $comienzo = VeracidadDelTurnoIaHelper::normalizar($comienzo);

            if ($normalizado === $comienzo || mb_strpos($normalizado, $comienzo . ' ') === 0) {

                return true;
            }
        }

        return false;
    }

    /**
     * true si el mensaje del asistente es un turno que no terminó.
     *
     * @param  \App\Models\AiMessage  $mensaje
     * @return bool
     */
    public static function quedo_cortado(AiMessage $mensaje)
    {
        if (mb_strpos((string) $mensaje->error_mensaje, self::PREFIJO_DEL_DETALLE) === 0) {

            return true;
        }

        foreach (self::MARCAS_DE_CORTE as $marca) {

            if (mb_strpos((string) $mensaje->contenido, $marca) !== false) {

                return true;
            }
        }

        return false;
    }
}
