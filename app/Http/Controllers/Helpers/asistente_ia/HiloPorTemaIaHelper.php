<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\AiTokenUsageHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageImagen;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Un hilo por tarea en el canal de WhatsApp (misión asistente-capacidades-y-hilos, P4, 22/9/2026).
 *
 * El pedido de Lucas, textual: "quiero que con cada nuevo mensaje la IA detecte si el usuario ya
 * está hablando de otra tarea para crear una nueva conversación y no tener toda una conversación
 * demasiado larga. Ya que el usuario le va a hablar siempre desde WhatsApp, es decir, desde una
 * única conversación."
 *
 * El caso real que lo motivó: la conversación 7 de demo3 juntó 76 mensajes y OCHO tareas sin
 * relación entre sí (mover stock, aumentar costos, asignar una foto, permisos de una empleada, un
 * pago con cheque, una venta, un presupuesto y una compra), con el título de lo primero que se
 * pidió. Y no es solo prolijidad: con 70 mensajes encima, el asistente dijo que no podía leer una
 * foto que él mismo había recibido 20 mensajes antes.
 *
 * Esto NO reemplaza el corte por tiempo de AsistenteCanalHelper::HORAS_CORTE: se suma entre el
 * paso 2 (hay conversación vigente) y el 3 (abrir una nueva). Con conversación vigente, un llamado
 * corto al modelo general del proveedor del dueño decide si el mensaje nuevo SIGUE el tema o es
 * OTRO; con `nueva` se abre conversación y el título sale solo por el camino de siempre
 * (InferirTituloConversacionIaJob).
 *
 * 🔴 LA CONVERSACIÓN NUNCA SE PIERDE POR UN PROBLEMA DE IA. Cualquier falla del llamado —sin
 * credenciales, timeout, HTTP de error, respuesta ilegible, excepción— devuelve false, que es el
 * comportamiento de hoy: se sigue en la conversación vigente. Cortar de más rompe una tarea en dos
 * hilos; no cortar solo deja la conversación un poco más larga, que es exactamente donde estamos.
 *
 * Las confirmaciones explícitas y los mensajes que completan una tanda conservan su hilo.
 * Una propuesta sin confirmar no impide clasificar un pedido independiente: queda disponible en
 * su conversación para cuando la persona vuelva a ese tema.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class HiloPorTemaIaHelper
{
    /** Cuántos mensajes de la conversación vigente se le muestran al modelo para que compare. */
    const MENSAJES_DE_CONTEXTO = 6;

    /** Recorte de cada mensaje del contexto. Para reconocer un tema sobra con el arranque. */
    const MAX_LARGO_MENSAJE = 300;

    /**
     * Techo de tokens de la respuesta. Se contesta UNA palabra; 10 deja lugar para que el modelo
     * arranque con un salto de línea o una comilla sin quedarse sin techo.
     */
    const MAX_TOKENS = 10;

    /**
     * Timeout de la llamada, en segundos.
     *
     * 🔴 Es MÁS CORTO que el de InferirTituloConversacionIaJob (30 s) a propósito: aquel corre en
     * la cola y no lo espera nadie; este corre en el camino del webhook, con el admin esperando el
     * 202 para seguir con su polling. Diez segundos es el techo del peor caso; una respuesta de
     * una palabra con el modelo general tarda alrededor de un segundo.
     */
    const TIMEOUT_SEGUNDOS = 10;

    /** La palabra con la que el modelo pide abrir conversación nueva. Cualquier otra cosa no corta. */
    const RESPUESTA_NUEVA = 'nueva';

    /** Con qué se registra el gasto de esta llamada en ai_token_usages. */
    const PROCESO = 'chat_hilo';

    /**
     * Lo único que se le pide al modelo. Sin system, sin tools y con el contexto justo.
     *
     * "Ante la duda, sigue" está escrito adentro del prompt además de estar en el código: el
     * default del parseo ya es no cortar, pero decírselo baja los cortes falsos en vez de
     * taparlos después.
     */
    const PROMPT = 'Un comerciante escribe a su asistente por WhatsApp y hace varios pedidos en el mismo chat.'
        . "\n\n" . 'Clasificá el mensaje nuevo por el objetivo concreto que pide ahora. Guiate por lo que acaba de '
        . 'pedir el comerciante y lo que respondió el asistente: el título puede ser de una tarea más antigua.'
        . "\n\n" . 'Respondé UNA sola palabra:'
        . "\n" . '- sigue: aporta datos, responde, confirma, cancela o corrige el mismo pedido, pide verificar '
        . 'el resultado o usa los productos o datos que acaba de pasar para terminar la tarea.'
        . "\n" . '- nueva: introduce otro pedido que se puede atender por separado, aunque sea breve, '
        . 'haya una propuesta esperando confirmación o sea del mismo rubro.'
        . "\n\n" . 'Ejemplos de nueva: después de corregir códigos de proveedor pregunta el precio de un tanque; '
        . 'después de consultar un precio dice «Cargar compra»; después de cargar una compra pide un presupuesto; '
        . 'después de preparar un presupuesto pide otro para otros productos. Si agrega un renglón al mismo '
        . 'presupuesto, confirma una propuesta o manda el cliente para la lista que acaba de pasar, sigue.'
        . "\n" . 'Si no hay un pedido independiente claro, respondé sigue.';

    /**
     * true si este mensaje arranca otra tarea y hay que abrirle conversación nueva.
     *
     * @param  \App\Models\AiConversation  $vigente  La conversación que el corte por tiempo eligió.
     * @param  string  $texto  El texto del mensaje nuevo (vacío si vino una foto sola).
     * @param  mixed  $ai_conversation_id_del_admin  Lo que mandó el admin, o null.
     * @return bool
     */
    public static function abre_otro_hilo(AiConversation $vigente, $texto, $ai_conversation_id_del_admin = null)
    {
        $texto = trim((string) $texto);

        $motivo = self::motivo_para_no_cortar($vigente, $texto, $ai_conversation_id_del_admin);

        if (!is_null($motivo)) {

            return false;
        }

        $contexto = self::contexto_de($vigente);

        /*
         * Sin título y sin un solo mensaje con texto no hay CONTRA QUÉ comparar: una conversación
         * recién abierta por el corte de 6 h, o una que solo tiene fotos sin epígrafe. Preguntarle
         * a la IA "¿esto sigue el tema?" sin tema es pagar una llamada para que adivine.
         */
        if (is_null($vigente->titulo) && $contexto === '') {

            return false;
        }

        return self::el_modelo_dice_que_es_otro_tema($vigente, $contexto, $texto);
    }

    /**
     * Por qué este mensaje NO se puede cortar, o null si se le puede preguntar a la IA.
     *
     * Devuelve el MOTIVO como texto y no un booleano a propósito: el día que Lucas pregunte "esto
     * tendría que haber abierto un hilo nuevo", la respuesta es una línea que ya está escrita y
     * lista para loguear. Hoy el llamador solo mira si es null, porque un log por turno con el
     * motivo de cada mensaje que NO cortó sería ruido: la mayoría de los mensajes no cortan.
     *
     * @param  \App\Models\AiConversation  $vigente
     * @param  string  $texto  Ya recortado.
     * @param  mixed  $ai_conversation_id_del_admin
     * @return string|null
     */
    protected static function motivo_para_no_cortar(AiConversation $vigente, $texto, $ai_conversation_id_del_admin)
    {
        /*
         * GUARDA 2 del plan — la intención explícita manda sobre cualquier inferencia. El admin
         * manda `ai_conversation_id` SOLO cuando lo dedujo de una cita o de un informe que él mismo
         * mandó: el dueño respondió citando algo, y eso ya dice en qué hilo quiere estar.
         *
         * Se mira el valor CRUDO y no la conversación resuelta: si el id era de una conversación
         * borrada o de otro dueño, AsistenteCanalHelper lo ignora y cae acá — pero el dueño citó
         * igual, y abrirle un hilo nuevo por un id que no se pudo honrar sería lo peor de los dos
         * mundos.
         *
         * `(int) > 0` es el MISMO criterio de AsistenteCanalHelper::conversacion_pedida(): un solo
         * significado de "el admin citó algo" en los dos lados. Con un `!== ''` pelado, un
         * `ai_conversation_id` en 0 o vacío contaría como cita y apagaría el corte para siempre.
         */
        if ((int) $ai_conversation_id_del_admin > 0) {

            return 'el admin mandó ai_conversation_id (el dueño citó un mensaje)';
        }

        /*
         * GUARDA 3 del plan, primera mitad — una foto sola. Pasó en demo3: el mensaje #97 vino sin
         * epígrafe y el "cargá la compra" recién llegó después. Sin texto no hay tema que leer.
         * (Un audio que Kapso no pudo transcribir llega acá como texto vacío por decisión del
         * llamador, y por el mismo motivo: no dice nada del tema.)
         */
        if ($texto === '') {

            return 'el mensaje no trae texto';
        }

        // Un gesto breve o una confirmación explícita no aportan un objetivo nuevo al clasificador.
        if (!preg_match('/[\p{L}\p{N}]+[^\p{L}\p{N}]+[\p{L}\p{N}]+/u', $texto)
            || ConfirmacionDeterministaIaHelper::es_afirmacion($texto)
            || ConfirmacionDeterministaIaHelper::es_si_para_envio($texto)
            || ConfirmacionDeterministaIaHelper::es_si_a_todo($texto)) {

            return 'el mensaje es una confirmación o no identifica un pedido';
        }

        /*
         * Misión asistente-diario-20261213 (M2): el dueño contesta la pregunta que el asistente acaba de hacer
         * («¿o querés que te los busque yo?» → «Exactamente, eso sería espectacular… y además…»). El clasificador
         * lo leyó como tema nuevo y partió el hilo: la primera mitad nunca se contestó. Es determinista (sin
         * llamar a la IA) y sólo evita partir, que es el lado seguro de este helper (ver el comentario de la clase).
         */
        if (self::contesta_la_pregunta_del_asistente($vigente, $texto)) {

            return 'el mensaje contesta la pregunta que el asistente acaba de hacer';
        }

        // Si el asistente sigue contestando, conservamos la lista, la foto y su aclaración juntas.
        if (AsistenteCanalHelper::es_de_la_rafaga($vigente)) {

            return 'la tanda reciente del dueño todavía no tiene respuesta';
        }

        /*
         * Misión asistente-diario-20261217 (A2): «Vamos con otro artículo» o «Cuál artículo sigue» en medio de la carga de
         * un listado NO son un tema nuevo: abrir otro hilo dejaba al modelo sin la foto y completaba de memoria. Sólo se
         * evita partir (el lado seguro de este helper) y se ahorra la llamada al clasificador; «otro tema» y «otra cosa»
         * no están en esas frases.
         */
        if (ReferenciaALaFotoIaHelper::se_refiere_al_listado($texto) && self::la_charla_sigue_viva($vigente)) {

            return 'el mensaje sigue con el listado de la foto y la charla es reciente';
        }

        /*
         * 🔴 GUARDA EXTRA, que no está en el plan y se suma por lo que se midió en demo3: la foto
         * de la factura y el "cargá la compra de tal proveedor" llegan en DOS mensajes distintos
         * (#97 y #98). La foto viaja en su AiMessage y el modelo la ve por el payload de la
         * conversación (AsistenteIaService::build_messages_payload), que está scopeado a la
         * conversación: si el segundo mensaje abriera un hilo nuevo, la foto quedaría en el
         * anterior y el asistente volvería a decir "no puedo leer la imagen" — el defecto exacto
         * que esta misión vino a arreglar.
         *
         * Se mira SOLO el último mensaje del dueño y solo si su foto sigue sin gestionar: acotado
         * así, una foto que nadie usó nunca no deja la conversación sin poder cortarse para
         * siempre.
         */
        if (self::el_ultimo_mensaje_dejo_una_foto_sin_usar($vigente)) {

            return 'el mensaje anterior trajo una foto que todavía no usó ninguna carga';
        }

        return null;
    }

    /** Palabras (ya normalizadas, ver normalizar_para_respuesta) que, además de las afirmaciones, son una respuesta a una pregunta. */
    const RESPUESTAS_A_UNA_PREGUNTA = [
        'exactamente', 'exacto', 'eso', 'si', 'no', 'claro', 'obvio', 'buscalos', 'buscamelos', 'pasamelos', 'mandamelos',
    ];

    /**
     * true si el mensaje nuevo EMPIEZA con una respuesta («exactamente», «sí», «dale»…) y el último mensaje con
     * texto de la conversación es del asistente, está listo, termina en pregunta y se escribió hace no más de
     * ConversacionesAnterioresIaHelper::MINUTOS_DE_CONTINUACION minutos.
     *
     * @param  \App\Models\AiConversation  $vigente
     * @param  string  $texto  Ya recortado.
     * @return bool
     */
    protected static function contesta_la_pregunta_del_asistente(AiConversation $vigente, $texto)
    {
        $ultimo = AiMessage::where('ai_conversation_id', $vigente->id)
                            ->whereNotNull('contenido')
                            ->where('contenido', '!=', '')
                            ->orderBy('id', 'DESC')
                            ->first();

        if (is_null($ultimo) || $ultimo->rol !== 'assistant' || $ultimo->estado !== 'listo' || is_null($ultimo->created_at)) {

            return false;
        }

        // Fuera de la ventana de continuación la pregunta ya es vieja: decide el clasificador como siempre.
        if ($ultimo->created_at->diffInMinutes(Carbon::now(), false) > ConversacionesAnterioresIaHelper::MINUTOS_DE_CONTINUACION) {

            return false;
        }

        // «Termina en pregunta»: el último signo útil es «?» (se ignoran comillas, asteriscos y emojis finales).
        if (!preg_match('/\?[\s"\'”’*_)\p{So}\p{Sk}]*$/u', trim((string) $ultimo->contenido))) {

            return false;
        }

        $palabras = explode(' ', self::normalizar_para_respuesta($texto));

        $respuestas = [];

        foreach (array_merge(ConfirmacionDeterministaIaHelper::AFIRMACIONES, self::RESPUESTAS_A_UNA_PREGUNTA) as $respuesta) {

            $respuestas[] = self::normalizar_para_respuesta($respuesta);
        }

        // La primera palabra o las dos primeras («de una», «te confirmo») son una respuesta.
        return in_array($palabras[0], $respuestas, true)
            || (count($palabras) > 1 && in_array($palabras[0] . ' ' . $palabras[1], $respuestas, true));
    }

    /**
     * true si el último mensaje de la conversación se escribió hace no más de
     * ConversacionesAnterioresIaHelper::MINUTOS_DE_CONTINUACION minutos.
     *
     * @param  \App\Models\AiConversation  $vigente
     * @return bool
     */
    protected static function la_charla_sigue_viva(AiConversation $vigente)
    {
        $ultimo = AiMessage::where('ai_conversation_id', $vigente->id)->orderBy('id', 'DESC')->first(['id', 'created_at']);

        if (is_null($ultimo) || is_null($ultimo->created_at)) {

            return false;
        }

        return $ultimo->created_at->diffInMinutes(Carbon::now(), false) <= ConversacionesAnterioresIaHelper::MINUTOS_DE_CONTINUACION;
    }

    /**
     * Minúsculas, sin tildes ni signos y con las letras repetidas colapsadas: la misma forma en que
     * ConfirmacionDeterministaIaHelper compara las afirmaciones.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function normalizar_para_respuesta($texto)
    {
        $texto = strtr(mb_strtolower(trim((string) $texto)), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        $texto = preg_replace('/[^a-z0-9]+/u', ' ', $texto);

        $texto = preg_replace('/([a-z])\1+/', '$1', (string) $texto);

        return trim(preg_replace('/\s+/', ' ', (string) $texto));
    }

    /**
     * true si el último mensaje del dueño en esta conversación trajo una foto que todavía no usó
     * ninguna carga.
     *
     * @param  \App\Models\AiConversation  $vigente
     * @return bool
     */
    protected static function el_ultimo_mensaje_dejo_una_foto_sin_usar(AiConversation $vigente)
    {
        $ultimo = AiMessage::where('ai_conversation_id', $vigente->id)
                            ->where('rol', 'user')
                            ->orderBy('id', 'DESC')
                            ->first();

        if (is_null($ultimo)) {

            return false;
        }

        return AiMessageImagen::where('ai_message_id', $ultimo->id)
                                ->sinGestionar()
                                ->exists();
    }

    /**
     * Los últimos mensajes de la conversación, del más viejo al más nuevo, ya recortados y
     * etiquetados con quién habló. Vacío si no hay ninguno con texto.
     *
     * Solo se miran los que TIENEN texto: un assistant 'pendiente' tiene `contenido` null y un
     * mensaje de foto sola no aporta nada a la comparación de temas.
     *
     * @param  \App\Models\AiConversation  $vigente
     * @return string
     */
    protected static function contexto_de(AiConversation $vigente)
    {
        $mensajes = AiMessage::where('ai_conversation_id', $vigente->id)
                                ->whereNotNull('contenido')
                                ->where('contenido', '!=', '')
                                ->orderBy('id', 'DESC')
                                ->limit(self::MENSAJES_DE_CONTEXTO)
                                ->get()
                                ->reverse();

        $lineas = [];

        foreach ($mensajes as $mensaje) {

            $texto = trim((string) $mensaje->contenido);

            if ($texto === '') {

                continue;
            }

            $quien = (string) $mensaje->rol === 'user' ? 'Comerciante' : 'Asistente';

            $lineas[] = $quien . ': ' . mb_substr($texto, 0, self::MAX_LARGO_MENSAJE);
        }

        return implode("\n", $lineas);
    }

    /**
     * El llamado corto: modelo general del proveedor del dueño, max_tokens chico, sin tools y sin
     * system. Devuelve true SOLO si la respuesta es exactamente la palabra `nueva`.
     *
     * @param  \App\Models\AiConversation  $vigente
     * @param  string  $contexto
     * @param  string  $texto
     * @return bool
     */
    protected static function el_modelo_dice_que_es_otro_tema(AiConversation $vigente, $contexto, $texto)
    {
        $eleccion  = ProveedorIaHelper::modelo_general(User::find($vigente->user_id));
        $proveedor = $eleccion['proveedor'];

        /* Sin clave no se sale a la red: se sigue en la conversación vigente, como hasta hoy. */
        if (!ProveedorIaHelper::hay_credenciales($proveedor)) {

            return false;
        }

        try {

            $prompt = self::PROMPT
                . "\n\n<titulo_de_la_conversacion>\n"
                . (is_null($vigente->titulo) ? '(todavía sin título)' : (string) $vigente->titulo)
                . "\n</titulo_de_la_conversacion>"
                . "\n\n<ultimos_mensajes>\n" . $contexto . "\n</ultimos_mensajes>"
                . "\n\n<mensaje_nuevo>\n" . mb_substr($texto, 0, self::MAX_LARGO_MENSAJE) . "\n</mensaje_nuevo>";

            /* El mismo payload para los dos proveedores; `thinking` solo viaja con DeepSeek. */
            $payload = ProveedorIaHelper::agregar_thinking([
                'model'      => $eleccion['modelo'],
                'max_tokens' => self::MAX_TOKENS,
                'messages'   => [['role' => 'user', 'content' => $prompt]],
            ], $eleccion['thinking']);
            [$response, $modelo] = ProveedorIaHelper::pedir_mensaje($proveedor, self::TIMEOUT_SEGUNDOS, $payload);

            if (!$response->successful()) {

                Log::info('HiloPorTemaIaHelper: la API devolvió error, se sigue en la conversación vigente', [
                    'ai_conversation_id' => $vigente->id,
                    'status'             => $response->status(),
                ]);

                return false;
            }

            $body = is_array($response->json()) ? $response->json() : [];

            /* Esta decisión también se paga: una fila de consumo por llamada, como el título. */
            AiTokenUsageHelper::registrar([
                'user_id'            => $vigente->user_id,
                'auth_user_id'       => $vigente->auth_user_id,
                'proceso'            => self::PROCESO,
                'proveedor'          => $proveedor,
                'modelo'             => $modelo,
                'body'               => $body,
                'ai_conversation_id' => $vigente->id,
            ]);

            $corta = self::es_respuesta_de_corte(
                isset($body['content'][0]['text']) ? (string) $body['content'][0]['text'] : ''
            );

            if ($corta) {

                Log::info('HiloPorTemaIaHelper: el mensaje arranca otro tema, se abre conversación nueva', [
                    'ai_conversation_id' => $vigente->id,
                    'titulo'             => $vigente->titulo,
                ]);
            }

            return $corta;

        } catch (\Throwable $e) {

            /* Un timeout o un problema de red NO parten la conversación: se sigue en la vigente. */
            Log::info('HiloPorTemaIaHelper: falló la decisión de hilo, se sigue en la conversación vigente -- ' . $e->getMessage());

            return false;
        }
    }

    /**
     * true si la respuesta del modelo es la palabra `nueva`, y nada más.
     *
     * Se tolera puntuación exterior. Una respuesta con más palabras conserva el hilo.
     *
     * @param  string  $respuesta
     * @return bool
     */
    protected static function es_respuesta_de_corte($respuesta)
    {
        $limpia = mb_strtolower(trim((string) $respuesta));

        /*
         * Comillas, guiones, backticks y puntuación afuera: los modelos contestan `nueva`, "nueva"
         * o - nueva con la misma intención. preg_replace con /u porque las comillas tipográficas
         * son multibyte.
         */
        $limpia = (string) preg_replace('/[^\p{L}\s]+/u', ' ', $limpia);

        return trim($limpia) === self::RESPUESTA_NUEVA;
    }
}
