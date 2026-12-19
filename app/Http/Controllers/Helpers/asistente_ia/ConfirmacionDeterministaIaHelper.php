<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiMessageImagen;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * EL "SÍ" DEL DUEÑO CONFIRMA LA TARJETA SIN PREGUNTARLE AL MODELO (misión
 * asistente-fotos-barras-y-compras, 24/9/2026).
 *
 * 🔴 POR QUÉ ESTO NO SE LE DEJA AL MODELO, Y ES POR UN CASO REAL. En demo3 (conv 10, 24/9/2026) el
 * dueño contestó "Dale" a la tarjeta de la foto de un artículo. El turno fue UNA sola vuelta de 28
 * tokens con el modelo Ágil: no llamó a confirmar_carga_pendiente ni a ninguna otra herramienta, y
 * escribió "la foto quedó asignada". La tarjeta siguió en `propuesta` y la foto sin asignar: el
 * dueño leyó que estaba hecho y no lo estaba. El prompt ya decía, con 🔴, que nunca diga que algo
 * quedó cargado sin que confirmar_carga_pendiente se lo conteste; el modelo chico igual lo dijo.
 *
 * Cuando el pedido es inequívoco —una afirmación corta, sin foto, contestándole a UNA tarjeta que
 * el asistente acaba de proponer— la confirmación se hace ACÁ, en código, antes de llamar al
 * modelo, por el MISMO camino que confirmar_carga_pendiente (ConfirmacionPorTextoIaHelper::
 * confirmar(): las mismas guardas, la persona autenticada, el mismo ejecutor). En WhatsApp el
 * sistema contesta con el resultado; en los demás canales se lo pasa al modelo. Si alguien viene a
 * "simplificarlo" devolviéndoselo al modelo, vuelve el "quedó asignada" sin que nada se asigne.
 *
 * Desde las correcciones del 24/9/2026 vale también en el panel del chat (canal 'sistema'), donde
 * la ejecución es la del botón Confirmar; la tarjeta tiene que tener menos de MINUTOS_MAXIMOS; un
 * "sí" con signo de pregunta no es un sí; y si la confirmación por texto la rechazaría, no se
 * intenta. Si el modelo falla DESPUÉS de una confirmación hecha acá, al dueño le llega el resultado
 * (AsistenteIaService::responder()), no el error.
 *
 * Lo que NO se toca, y sigue decidiendo el modelo: un "no", una duda ("sí pero cambiale el monto"),
 * un "sí" con foto adjunta (puede ser OTRA carga), cualquier "sí" cuando hay dos o más tarjetas
 * pendientes (no se sabe a cuál contesta) y las tarjetas que no se deshacen (un borrado, una masiva).
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class ConfirmacionDeterministaIaHelper
{
    /**
     * Largo máximo, ya normalizado, de un mensaje que se toma como "sí". Un "sí" real es corto; uno
     * de más de 40 caracteres casi siempre trae algo más adentro ("dale, pero ponele 5000").
     */
    const LARGO_MAXIMO = 40;

    /**
     * Las afirmaciones que confirman solas. Se comparan YA NORMALIZADAS (minúsculas, sin tildes, sin
     * signos y con las letras repetidas colapsadas: "Siii!!" es "si"), frase por frase: el mensaje
     * entero tiene que estar cubierto por estas frases y las de ACOMPANANTES, con al menos una de
     * éstas. Por eso "no", "pero", "cambiá" o un número dejan el mensaje afuera y decide el modelo.
     *
     * 🔴 Es una lista CERRADA a propósito. Sumar algo acá es decir "esto ejecuta una carga sin que
     * lo lea nadie": una palabra ambigua ("bueno", que también es "bueno... no sé") no entra sola.
     */
    const AFIRMACIONES = [
        'si', 'dale', 'ok', 'okey', 'okay', 'oka', 'listo', 'confirmo', 'confirmado', 'confirmada',
        'confirmalo', 'confirmala', 'confirma', 'de una', 'hacelo', 'hacela', 'cargalo', 'cargala',
        'registralo', 'registrala', 'perfecto', 'perfecta', 'va', 'joya', 'claro', 'correcto',
        'exacto', 'obvio', 'adelante', 'mandale', 'asignala', 'asignalo', 'ponela', 'ponele',
        /*
         * Misión asistente-mejoras-4-dias (P4, 16/11/2026): «Si  te confirmo» (Truvari, 13/11, mensaje 230)
         * quedaba afuera por el «te». «Encendelo» o «Activalo» NO entran: con una tarjeta de avisos a la
         * vista pueden ser «prendé también el otro», un pedido distinto de lo que dice la tarjeta.
         */
        'te confirmo',
    ];

    /**
     * Palabras que pueden acompañar a una afirmación pero que SOLAS no confirman nada: un "gracias"
     * suelto no es un sí, y "dale, gracias" sí.
     */
    const ACOMPANANTES = ['gracias', 'por favor', 'porfa', 'bueno', 'che', 'nomas', 'nada mas', 'eso'];

    /**
     * Antigüedad máxima de la tarjeta que un "sí" confirma solo (correcciones del 24/9/2026). Un
     * "dale" que llega una hora después de la pregunta puede estar contestando otra cosa que el
     * dueño charló por otro lado; pasado este tope decide el modelo, que lee la conversación.
     */
    const MINUTOS_MAXIMOS = 30;

    /**
     * Si el mensaje que se está contestando es un "sí" inequívoco a UNA tarjeta pendiente, la
     * confirma y devuelve lo que devolvió la confirmación; si no, null y el turno sigue como siempre.
     *
     * Nunca lanza: si algo falla al mirar o al confirmar, el turno sigue por el modelo, que es como
     * funcionaba antes de esta misión.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant_message  El assistant que se está generando.
     * @param  array<int, string>  $tipos_excluidos  Tipos de tarjeta que NO se confirman por este camino (misión
     *         asistente-diario-20261217, A1: con el saldo de IA agotado no se ejecuta lo que gasta IA). Con tipos
     *         excluidos tampoco corre la cadena «ok a todo»: sólo un «sí» simple a UNA tarjeta. Sin el parámetro,
     *         el comportamiento es el de siempre.
     * @return array|null  ['tarjeta_id' => int, 'resultado' => array] o null.
     */
    public static function quizas_confirmar(AiConversation $conversation, AiMessage $assistant_message, array $tipos_excluidos = [])
    {
        try {

            /*
             * Rama C, 31/10 #10: «ok a todo» confirma la CADENA de tarjetas pendientes. Ver
             * tarjetas_de_la_cadena() y confirmar_la_cadena().
             */
            $cadena = count($tipos_excluidos) ? null : self::tarjetas_de_la_cadena($conversation, $assistant_message);

            if (!is_null($cadena)) {

                return self::confirmar_la_cadena($conversation, $assistant_message, $cadena);
            }

            $accion = self::tarjeta_a_confirmar($conversation, $assistant_message);

            if (is_null($accion)) {

                return null;
            }

            // A1 (asistente-diario-20261217): una tarjeta de un tipo excluido no se ejecuta, antes de tocar nada.
            if (in_array((string) $accion->tipo, $tipos_excluidos, true)) {

                return null;
            }

            /*
             * Por WhatsApp y MCP, el mismo camino que confirmar_carga_pendiente. En el panel del
             * chat (canal 'sistema'), el mismo camino que el botón Confirmar: ahí el modelo no tiene
             * confirmar_carga_pendiente, y un "Dale" TIPEADO quedaba en manos de un modelo que podía
             * contestar "quedó hecho" sin hacer nada — el bug de demo3, en el otro canal
             * (correcciones del 24/9/2026, Lucas escribe también desde el panel).
             */
            $resultado = $assistant_message->confirma_por_texto()
                ? ConfirmacionPorTextoIaHelper::confirmar($conversation, $assistant_message, (int) $accion->id)
                : ConfirmacionPorTextoIaHelper::confirmar_como_el_boton($conversation, (int) $accion->id);

            /*
             * ⚠️ LA CARRERA CON EL BOTÓN (segundo chequeo adversarial, 24/9/2026). En el panel la
             * persona puede tocar Confirmar y tipear "dale" casi a la vez: el botón gana, y esta
             * confirmación vuelve con el 409 de "ya resuelta". Eso NO es un "no se pudo": la carga
             * quedó hecha. Si la tarjeta está confirmada, la nota es de éxito, con SU resultado.
             */
            if (empty($resultado['ok'])) {

                $resultado = self::resultado_si_ya_quedo_confirmada((int) $accion->id, $resultado);
            }

            return [
                'tarjeta_id' => (int) $accion->id,
                'resultado'  => $resultado,
            ];

        } catch (\Throwable $e) {

            Log::warning('ConfirmacionDeterministaIaHelper: no se pudo confirmar el sí del dueño; sigue el modelo', [
                'ai_conversation_id' => (int) $conversation->id,
                'ai_message_id'      => (int) $assistant_message->id,
                'error'              => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Si la tarjeta ya está CONFIRMADA (la confirmó otro camino —el botón— un instante antes), el
     * resultado de éxito con lo que guardó esa ejecución; si no, el rechazo tal cual vino.
     *
     * @param  int  $accion_id
     * @param  array  $rechazo  Lo que devolvió la confirmación que perdió la carrera.
     * @return array
     */
    protected static function resultado_si_ya_quedo_confirmada($accion_id, array $rechazo)
    {
        $accion = AiMessageAction::find((int) $accion_id);

        if (is_null($accion) || $accion->estado_guardado() !== AiMessageAction::ESTADO_CONFIRMADA) {

            return $rechazo;
        }

        $texto = is_object($accion->resultado) && isset($accion->resultado->texto) ? (string) $accion->resultado->texto : '';

        $exito = [
            'ok'         => true,
            'tarjeta_id' => (int) $accion_id,
            'estado'     => AiMessageAction::ESTADO_CONFIRMADA,
            'resultado'  => $texto,
            'nota'       => ConfirmacionPorTextoIaHelper::NOTA_EJECUTADA,
        ];
        $exito = ConfirmacionPorTextoIaHelper::con_resultado_fiscal($exito, $accion->resultado);

        /* El mismo `detalle` que arma traducir() para la confirmación que ganó: el aviso tiene que llegar igual. */
        $detalle = ConfirmacionPorTextoIaHelper::detalle_del_resultado($accion->resultado, (string) $accion->tipo);

        if (count($detalle)) {

            $exito['detalle'] = $detalle;
        }

        return $exito;
    }

    /**
     * La nota que viaja pegada al mensaje de la persona en el payload, para que el modelo cuente lo
     * que pasó de verdad en vez de volver a confirmar (o de inventar el resultado).
     *
     * @param  array  $confirmacion  Lo que devolvió quizas_confirmar().
     * @return string
     */
    public static function nota(array $confirmacion)
    {
        if (isset($confirmacion['cadena'])) {

            return self::nota_de_la_cadena($confirmacion['cadena']);
        }

        $id = (int) $confirmacion['tarjeta_id'];
        $resultado = $confirmacion['resultado'];

        if (!empty($resultado['ok'])) {

            $texto = isset($resultado['resultado']) ? trim((string) $resultado['resultado']) : '';

            return '[El sistema ya confirmó la tarjeta #' . $id . ' por el sí de la persona. Resultado: '
                . ($texto === '' ? 'quedó registrada (sin número que decir)' : $texto)
                . '. Contale el resultado con esas palabras y seguí con lo que haya quedado pendiente del pedido; '
                . 'no la vuelvas a confirmar.' . self::aviso_del_resultado($resultado) . ']';
        }

        $error = isset($resultado['error']) ? trim((string) $resultado['error']) : '';

        return '[El sistema intentó confirmar la tarjeta #' . $id . ' por el sí de la persona y NO se pudo: '
            . ($error === '' ? EjecutorAccionesIaHelper::MENSAJE_ERROR_GENERICO : $error)
            . '. Contale ese motivo tal cual y no digas que quedó cargado.]';
    }

    /**
     * " Aviso de esta carga: …" con el `aviso` que trae el resultado de la ejecución, o "".
     *
     * 🔴 SIN ESTO EL «DALE» SE COMÍA EL AVISO (chequeo independiente de la misión
     * recordatorios-whatsapp, 16/10/2026). confirmar_carga_pendiente le devuelve al modelo el
     * `detalle` entero de traducir(), y ahí viene el `aviso` del resultado; esta nota leía solo el
     * texto. Hoy el único resultado de ejecución que trae `aviso` es el de la Agenda (tarea nueva y
     * cambios): es lo que dice si a esa hora le llega un recordatorio por WhatsApp o que no se lo
     * prometa. Sin él, el «dale» que confirma «recordame el viernes a las 10» dejaba al modelo
     * prometiendo —o negando— un aviso a ciegas.
     *
     * @param  array  $resultado  Lo que devolvió la confirmación.
     * @return string
     */
    protected static function aviso_del_resultado(array $resultado)
    {
        $aviso = isset($resultado['detalle']['aviso']) && is_scalar($resultado['detalle']['aviso'])
            ? trim((string) $resultado['detalle']['aviso'])
            : '';

        return $aviso === '' ? '' : ' Aviso de esta carga, para vos: ' . $aviso;
    }

    /**
     * Contesta el sí inequívoco de WhatsApp con el resultado real de cada tarjeta intentada.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant_message  Turno que se está contestando.
     * @param  array  $confirmacion  Resultado de quizas_confirmar(), con una tarjeta o una cadena.
     * @return string|null  Null si quedó un pedido previo que tiene que seguir por el modelo.
     */
    public static function respuesta_para_whatsapp(AiConversation $conversation, AiMessage $assistant_message, array $confirmacion): ?string
    {
        // La cadena ya está ordenada y termina en el primer rechazo, si hubo alguno.
        if (isset($confirmacion['cadena'])) {
            $textos = array_map(static function (array $eslabon): string {
                return self::texto_del_resultado_whatsapp($eslabon['resultado']);
            }, $confirmacion['cadena']);

            if (! empty($confirmacion['cadena_sin_intentar'])) {
                $textos[] = 'Las cargas siguientes quedaron pendientes.';
            }

            return implode("\n", $textos);
        }

        // Si la ejecución fue rechazada, lo único que queda es contar el motivo.
        $resultado = $confirmacion['resultado'];
        $texto = self::texto_del_resultado_whatsapp($resultado);
        if (empty($resultado['ok'])) {
            return $texto;
        }

        // Sólo se toma el pedido que acompañaba a esta tarjeta.
        $action_id = (int) $confirmacion['tarjeta_id'];
        $action = AiMessageAction::where('ai_conversation_id', $conversation->id)->find($action_id);
        if (is_null($action)) {
            return $texto;
        }

        // La facturación posterior a una venta o la conversión de un presupuesto tiene otra tarjeta.
        $puede_quedar_factura = $action->tipo === AiMessageAction::TIPO_VENTA
            || ($action->tipo === AiMessageAction::TIPO_ACCION_PANTALLA && ($action->datos['ruta'] ?? null) === 'api/budget/{id}/confirmar');
        $puede_quedar_pdf_propio = in_array($action->tipo, [AiMessageAction::TIPO_VENTA, AiMessageAction::TIPO_PRESUPUESTO], true);
        if (! $puede_quedar_factura && ! $puede_quedar_pdf_propio && $action->tipo !== AiMessageAction::TIPO_PAGO) {
            return $texto;
        }

        // Se resuelve el PDF propio por código. Para otro comprobante o una factura pendiente sigue el modelo.
        $pendiente = self::pedido_pendiente_en_whatsapp($conversation, $assistant_message, $action, $puede_quedar_factura);
        if ($pendiente === 'modelo' || ($pendiente === 'pdf' && (! $puede_quedar_pdf_propio || empty($resultado['detalle']['numero'])))) {
            return null;
        }

        if ($pendiente !== 'pdf') {
            return $texto;
        }

        // Un fallo al preparar un enlace no invalida una operación que ya se registró.
        try {
            $link = LinkDePdfIaHelper::link((int) $conversation->user_id, $conversation, $action->tipo, (int) $resultado['detalle']['numero']);

            return ! empty($link['ok'])
                ? $texto . "\nTe dejo el PDF.\n" . $link['link']
                : $texto . "\n" . $link['error'];
        } catch (\Throwable $error) {
            Log::warning('ConfirmacionDeterministaIaHelper: no se pudo preparar el PDF de la confirmación.', [
                'ai_message_id' => (int) $assistant_message->id,
                'tarjeta_id'    => $action_id,
            ]);

            return $texto . "\nNo pude preparar el enlace al PDF.";
        }
    }

    /**
     * Presenta el resultado del ejecutor, con el importe y los avisos que quedaron guardados.
     *
     * @param  array  $resultado  Resultado de confirmar una tarjeta.
     * @return string
     */
    protected static function texto_del_resultado_whatsapp(array $resultado): string
    {
        if (empty($resultado['ok'])) {
            // El ejecutor devuelve el rechazo de negocio, que se conserva tal como salió.
            $error = trim((string) ($resultado['error'] ?? ''));
            return $error === '' ? EjecutorAccionesIaHelper::MENSAJE_ERROR_GENERICO : $error;
        }

        // El respaldo conserva el texto fiscal exacto cuando hay un resultado de facturación.
        $texto = self::texto_de_respaldo(['resultado' => $resultado]);
        $detalle = $resultado['detalle'] ?? [];

        foreach (['total' => 'Total ', 'precio_de_venta_texto' => ''] as $campo => $etiqueta) {
            if (isset($detalle[$campo]) && is_string($detalle[$campo]) && strpos($texto, $detalle[$campo]) === false) {
                $texto .= "\n" . $etiqueta . rtrim($detalle[$campo], '. ') . '.';
            }
        }

        // Las ediciones pueden guardar sólo algunos campos y tienen que explicarlo.
        foreach ($detalle['campos_que_no_quedaron'] ?? [] as $campo) {
            $texto .= "\n" . 'No se aplicó el cambio en ' . $campo['etiqueta'] . '. Quedó ' . $campo['quedo'] . '.';
        }

        if (! empty($detalle['aviso'])) {
            $texto .= "\n" . $detalle['aviso'];
        }

        return $texto;
    }

    /**
     * Identifica el pedido de comprobante que quedó ligado a la propuesta confirmada.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant_message
     * @param  AiMessageAction  $action  Tarjeta que acaba de quedar confirmada.
     * @param  bool  $puede_quedar_factura  La operación pudo crear una venta.
     * @return string|null  'pdf' propio, 'modelo' si queda por interpretar, null si no hay pendiente.
     */
    protected static function pedido_pendiente_en_whatsapp(AiConversation $conversation, AiMessage $assistant_message, AiMessageAction $action, bool $puede_quedar_factura): ?string
    {
        // Una tarjeta anterior da por terminado otro pedido. El tramo de esta propuesta puede incluir aclaraciones.
        $previous_proposal_id = AiMessageAction::where('ai_conversation_id', $conversation->id)
            ->where('ai_message_id', '<', $action->ai_message_id)
            ->max('ai_message_id');

        // Se mira hacia atrás para que una entrega previa al pedido no lo cancele.
        $mensajes = AiMessage::where('ai_conversation_id', $conversation->id)
            ->where('canal', AiMessage::CANAL_WHATSAPP)
            ->where('id', '>', (int) $previous_proposal_id)
            ->where('id', '<', $assistant_message->id)
            ->where('created_at', '>=', $action->created_at->copy()->subMinutes(self::MINUTOS_MAXIMOS))
            ->orderByDesc('id')
            ->limit(12)
            ->get(['rol', 'contenido']);

        // Sólo el enlace del comprobante de esta tarjeta puede dejar su entrega saldada.
        $pdf_id = (int) ($action->tipo === AiMessageAction::TIPO_VENTA
            ? ($action->resultado->venta_id ?? 0) : ($action->resultado->presupuesto_id ?? 0));
        $pdf_route = $action->tipo === AiMessageAction::TIPO_VENTA ? 'sale' : 'budget';

        // Facturar tiene prioridad sobre entregar un PDF de la venta sin factura.
        $quedo_pdf = null;
        foreach ($mensajes as $mensaje) {
            if ($mensaje->rol !== 'user') {
                if ($quedo_pdf === null && $pdf_id > 0 && preg_match('~/' . $pdf_route . '/pdf/' . $pdf_id . '(?![0-9])~', (string) $mensaje->contenido)) {
                    $quedo_pdf = '';
                }
                continue;
            }

            $pedido = self::normalizar((string) $mensaje->contenido);

            if ($puede_quedar_factura && preg_match('/\b(?:y|despues|tambien)(?: (?:y|despues|tambien))* (?:factural[oa]|facturar(?:l[oa])?|(?:emiti(?:le|me)?|haceme|generame) (?:la |una )?factura)\b/', $pedido)) {
                return 'modelo';
            }

            // No revivir un pedido de PDF que la persona retiró en una aclaración posterior.
            if ($quedo_pdf === null && preg_match('/\b(?:sin|(?:no|tampoco|ni) (?:me )?(?:pases|envies|mandes|compartas|quiero|necesito|hace falta))(?: (?:el|un|en|link|del|enlace|comprobante)){0,4} (?:pdf|comprobante|link|enlace)\b/', $pedido)) {
                $quedo_pdf = '';
            }

            // El enlace propio sólo sale ante una petición directa, sin identificar otro comprobante.
            if ($quedo_pdf === null && preg_match('/\b(?:pasame|pasamelo|mandame|mandamelo|enviame|enviamelo|dame|compartime)(?: (?:el|un|en|link|del|enlace|comprobante)){0,4} (?:pdf|comprobante|link|enlace)\b/', $pedido, $entrega, PREG_OFFSET_CAPTURE)) {
                $frase = $entrega[0][0];
                $referencia = substr($pedido, $entrega[0][1] + strlen($frase));
                $otro = preg_match('/\b(?:anterior|viejo|vieja|otra|otro|del primero|de la primera)\b/', $pedido)
                    || ! preg_match('/^(?: (?:por favor|porfa|gracias))*$/', $referencia);
                $quedo_pdf = $otro ? 'modelo' : 'pdf';
            }
        }

        return $quedo_pdf === '' ? null : $quedo_pdf;
    }

    /**
     * Lo que se le contesta al dueño si el modelo falla DESPUÉS de una confirmación hecha acá: el
     * resultado de la carga, tal cual lo devolvió la ejecución. Null si la confirmación no salió
     * bien (ahí no hay nada registrado que contar y el error del modelo sigue su camino).
     *
     * @param  array  $confirmacion  Lo que devolvió quizas_confirmar().
     * @return string|null
     */
    public static function texto_de_respaldo(array $confirmacion)
    {
        if (isset($confirmacion['cadena'])) {

            return self::respaldo_de_la_cadena($confirmacion['cadena']);
        }

        $resultado = $confirmacion['resultado'];

        if (empty($resultado['ok'])) {

            return null;
        }

        $texto = isset($resultado['resultado']) ? trim((string) $resultado['resultado']) : '';

        if (!empty($resultado['estado_fiscal'])) {
            return $texto === '' ? 'No se pudo confirmar el resultado fiscal. Revisá la venta.' : $texto;
        }
        return $texto === '' ? 'Listo, quedó registrado.' : 'Listo: ' . rtrim($texto, '. ') . '.';
    }

    /**
     * true si el texto es una afirmación corta y nada más (ver AFIRMACIONES).
     *
     * @param  string|null  $texto
     * @return bool
     */
    public static function es_afirmacion($texto)
    {
        /*
         * 🔴 Con un signo de pregunta no es un sí: "¿ok?", "¿dale?" o "¿lo cargaste?" preguntan.
         * Se mira ANTES de normalizar, porque normalizar saca los signos (correcciones del
         * 24/9/2026: "¿ok?" confirmaba).
         */
        if (preg_match('/[?¿]/u', (string) $texto)) {

            return false;
        }

        $normalizado = self::normalizar((string) $texto);

        if ($normalizado === '' || mb_strlen($normalizado) > self::LARGO_MAXIMO) {

            return false;
        }

        $palabras = explode(' ', $normalizado);

        $afirmaciones = self::frases(self::AFIRMACIONES);
        $acompanantes = self::frases(self::ACOMPANANTES);

        $hubo_afirmacion = false;
        $i = 0;
        $total = count($palabras);

        while ($i < $total) {

            $avance = 0;

            /* Primero las frases de dos palabras ("de una", "por favor"), después las de una. */
            foreach ([2, 1] as $largo) {

                if ($i + $largo > $total) {

                    continue;
                }

                $frase = implode(' ', array_slice($palabras, $i, $largo));

                if (in_array($frase, $afirmaciones, true)) {

                    $hubo_afirmacion = true;
                    $avance = $largo;
                    break;
                }

                if (in_array($frase, $acompanantes, true)) {

                    $avance = $largo;
                    break;
                }
            }

            if ($avance === 0) {

                return false;
            }

            $i += $avance;
        }

        return $hubo_afirmacion;
    }

    /**
     * El VOCABULARIO CERRADO de un sí a un ENVÍO A CLIENTES (segundo chequeo del 16/10/2026). Ver
     * es_si_para_envio(): CADA palabra del mensaje tiene que estar acá, y al menos una tiene que ser
     * una afirmación o un verbo de mandar.
     */
    const AFIRMACIONES_DE_ENVIO = [
        'si', 'sisi', 'dale', 'confirmo', 'de una',
    ];

    /**
     * Las afirmaciones DÉBILES (revisión de merge, 16/10/2026): valen como sí a un envío SOLO con un
     * verbo de mandar al lado ("ok mandalo", "listo, mandá"). Solas no: un recordatorio de tarea o el
     * aviso de un escaneo pueden salir por WhatsApp sin quedar como último mensaje del asistente, y el
     * "listo"/"ok" del dueño a ESO no puede mandar una promo.
     */
    const AFIRMACIONES_DEBILES_DE_ENVIO = [
        'ok', 'okey', 'oka', 'listo', 'va', 'joya', 'perfecto', 'claro', 'obvio', 'de acuerdo',
    ];

    /** Los verbos de mandar que valen como sí (ya normalizados: sin tildes). */
    const VERBOS_DE_ENVIO = [
        'mandalo', 'mandala', 'mandalos', 'mandalas', 'mandale', 'mandales', 'mandaselo', 'mandaselos',
        'mandasela', 'mandaselas', 'manda', 'envialo', 'enviala', 'envialos', 'envialas', 'envia',
        'enviale', 'enviales',
    ];

    /**
     * Lo que puede acompañar al sí sin cambiarlo. 🔴 "gracias" NO está, a propósito: "listo, gracias"
     * cierra la charla, no autoriza un envío (decisión fijada en el test 78).
     */
    const ACOMPANANTES_DE_ENVIO = ['nomas', 'ya', 'a todos', 'todo', 'porfa', 'por favor'];

    /** Largo máximo de un sí a un envío: más que eso ya es otra cosa (una corrección, un pedido). */
    const LARGO_MAXIMO_DE_SI_PARA_ENVIO = 60;

    /**
     * true si el mensaje del dueño es un SÍ EXPLÍCITO a un envío a clientes (misión
     * asistente-envios-a-clientes, correcciones del 16/10/2026).
     *
     * 🔴 COBERTURA TOTAL CON LISTA CERRADA, como es_afirmacion(). La primera versión miraba solo cómo
     * EMPEZABA el mensaje y aceptaba correcciones que el dueño escribía arrancando con un sí: "mandale
     * solo a Pérez", "sí, sacá a Pérez", "si, sin el link", "sí, mañana", "dale, mandalo después de las
     * 18", "listo, ya lo mandé yo". Un WhatsApp que salió no se desmanda, así que acá vale lo contrario:
     * TODAS las palabras tienen que ser de AFIRMACIONES_DE_ENVIO, AFIRMACIONES_DEBILES_DE_ENVIO,
     * VERBOS_DE_ENVIO o ACOMPANANTES_DE_ENVIO, y tiene que haber una afirmación fuerte o un verbo de
     * mandar (las débiles solas no alcanzan). Cualquier otra palabra
     * (un nombre, una hora, "después", "solo", "sin", "gracias") y no es un sí. Un emoji solo tampoco:
     * normalizado queda vacío. Con un signo de pregunta, tampoco.
     *
     * @param  string|null  $texto
     * @return bool
     */
    public static function es_si_para_envio($texto)
    {
        $texto = (string) $texto;

        // Una pregunta no es un sí ("¿y a cuántos?", "¿dale?"). Antes de normalizar: saca los signos.
        if (preg_match('/[?¿]/u', $texto)) {

            return false;
        }

        if (mb_strlen(trim($texto)) > self::LARGO_MAXIMO_DE_SI_PARA_ENVIO) {

            return false;
        }

        $normalizado = self::normalizar($texto);

        if ($normalizado === '') {

            return false;
        }

        $si = array_merge(self::frases(self::AFIRMACIONES_DE_ENVIO), self::frases(self::VERBOS_DE_ENVIO));
        // Las débiles se aceptan como palabras, pero no alcanzan solas para el sí.
        $acompanantes = array_merge(self::frases(self::ACOMPANANTES_DE_ENVIO), self::frases(self::AFIRMACIONES_DEBILES_DE_ENVIO));

        $palabras = explode(' ', $normalizado);
        $total = count($palabras);
        $hubo_si = false;
        $i = 0;

        while ($i < $total) {

            $avance = 0;

            // Primero las frases de dos palabras ("de acuerdo", "a todos"), después las de una.
            foreach ([2, 1] as $largo) {

                if ($i + $largo > $total) {
                    continue;
                }

                $frase = implode(' ', array_slice($palabras, $i, $largo));

                if (in_array($frase, $si, true)) {
                    $hubo_si = true;
                    $avance = $largo;
                    break;
                }

                if (in_array($frase, $acompanantes, true)) {
                    $avance = $largo;
                    break;
                }
            }

            // Una palabra fuera del vocabulario: no es un sí.
            if ($avance === 0) {
                return false;
            }

            $i += $avance;
        }

        return $hubo_si;
    }

    /**
     * true si el mensaje del dueño es un «CASI SÍ» a un envío a clientes: una afirmación corta que NO
     * alcanza como sí para mandar (es_si_para_envio() la rechaza) — «ok», «listo», «perfecto», «va»,
     * «joya», «de acuerdo», «hacelo», «listo, gracias», «sí, gracias»… (misión
     * asistente-arreglos-segunda-prueba, N2, 19/10/2026).
     *
     * 🔴 NO MANDA NADA, Y POR ESO PUEDE SER MÁS ANCHO QUE EL SÍ. Lo usa PedidoDelSiParaEnvioIaHelper para
     * que el SISTEMA le pida el «sí» al dueño (con el bloque otra vez a la vista) en vez de dejárselo al
     * modelo. El caso real es el A8 de la segunda prueba contra demo3 (19/10): «ok» a los recordatorios
     * de cobro → el modelo contestó «necesito un sí» en un mensaje nuevo, sin el bloque → el «sí, mandalo»
     * siguiente rebotó con MENSAJE_ENVIO_NO_VISTO → tres «sí» y unos cinco minutos para mandar. Que un
     * «ok» no mande sigue siendo la decisión de B1 (test 78): esto solo cambia QUIÉN pide el sí.
     *
     * Cobertura total, como las otras dos: CADA palabra tiene que ser una afirmación (las de las cargas,
     * las fuertes y las débiles de envío, los verbos de mandar) o un acompañante (los de las cargas y los
     * de envío), con al menos una afirmación. Con signo de pregunta no ("¿ok?" pregunta), ni con una
     * palabra de más ("ok pero sacá a Pérez" es una corrección: decide el modelo), ni más largo que
     * LARGO_MAXIMO ya normalizado. Un "gracias" o un "bueno" solos no son nada. Un 👍, 👌 o ✅ solos sí son
     * un casi sí (es_solo_un_gesto_de_ok(), segunda revisión del 19/10).
     *
     * @param  string|null  $texto
     * @return bool  false también si ES un sí para envío (ése lo resuelve la confirmación, no esto).
     */
    public static function es_casi_si_para_envio($texto)
    {
        $texto = (string) $texto;

        // Una pregunta no es un sí, ni un casi sí. Antes de normalizar: normalizar saca los signos.
        if (preg_match('/[?¿]/u', $texto)) {

            return false;
        }

        // El sí de verdad no es un "casi": ése va por confirmar_carga_pendiente.
        if (self::es_si_para_envio($texto)) {

            return false;
        }

        $normalizado = self::normalizar($texto);

        /*
         * 👍, 👌 o ✅ solos (segunda revisión independiente, 19/10): normalizados quedan vacíos, y sin esto
         * el pulgar del dueño volvía al modelo y al círculo de A8. Es un casi sí: la respuesta fija, que
         * NO manda nada (para mandar sigue haciendo falta el sí de es_si_para_envio()).
         */
        if ($normalizado === '' && self::es_solo_un_gesto_de_ok($texto)) {

            return true;
        }

        if ($normalizado === '' || mb_strlen($normalizado) > self::LARGO_MAXIMO) {

            return false;
        }

        $afirmaciones = self::frases(array_merge(
            self::AFIRMACIONES,
            self::AFIRMACIONES_DE_ENVIO,
            self::AFIRMACIONES_DEBILES_DE_ENVIO,
            self::VERBOS_DE_ENVIO
        ));

        $acompanantes = self::frases(array_merge(self::ACOMPANANTES, self::ACOMPANANTES_DE_ENVIO));

        $palabras = explode(' ', $normalizado);
        $total = count($palabras);
        $hubo_afirmacion = false;
        $i = 0;

        while ($i < $total) {

            $avance = 0;

            // Primero las frases de dos palabras ("de acuerdo", "por favor"), después las de una.
            foreach ([2, 1] as $largo) {

                if ($i + $largo > $total) {
                    continue;
                }

                $frase = implode(' ', array_slice($palabras, $i, $largo));

                if (in_array($frase, $afirmaciones, true)) {
                    $hubo_afirmacion = true;
                    $avance = $largo;
                    break;
                }

                if (in_array($frase, $acompanantes, true)) {
                    $avance = $largo;
                    break;
                }
            }

            // Una palabra fuera del vocabulario: ya no es un casi sí, es otra cosa (decide el modelo).
            if ($avance === 0) {
                return false;
            }

            $i += $avance;
        }

        return $hubo_afirmacion;
    }

    /**
     * true si el mensaje es SOLO 👍, 👌 o ✅ (uno o varios, con espacios), sin ningún texto ni otro emoji.
     * Antes de comparar se sacan el selector de variante (U+FE0F) y los tonos de piel (U+1F3FB a
     * U+1F3FF) que agregan los teclados: «👍🏻» es el mismo pulgar. Lo usa es_casi_si_para_envio() (misión
     * asistente-arreglos-segunda-prueba, segunda revisión independiente del 19/10).
     *
     * 🔴 Lista CERRADA, como las de las afirmaciones: un ❤️, un 🙏 o un 🙂 no dicen «ok» a un envío.
     *
     * @param  string  $texto
     * @return bool
     */
    protected static function es_solo_un_gesto_de_ok($texto)
    {
        $sin_adornos = preg_replace('/[\s\x{FE0F}\x{1F3FB}-\x{1F3FF}]+/u', '', (string) $texto);

        if (!is_string($sin_adornos) || $sin_adornos === '') {

            return false;
        }

        return (bool) preg_match('/^(?:\x{1F44D}|\x{1F44C}|\x{2705})+$/u', $sin_adornos);
    }

    /**
     * true si el último mensaje del asistente dejó una tarjeta que sigue pendiente (de menos de
     * MINUTOS_MAXIMOS) y el mensaje de la persona NO la confirmó: es el turno en el que la persona
     * CORRIGE la carga ("sí, pero cambiale el nombre", "ponele otro precio").
     *
     * Misión asistente-deepseek-pro-razona (24/9/2026): ese turno lo contestaba el modelo rápido sin
     * pensar —no trae foto nueva, así que no arrancaba escalado— y en las pruebas reales con DeepSeek
     * falló 4 de 4: dijo "cambié el nombre" sin llamar a ninguna herramienta, o armó la tarjeta nueva
     * cambiando la foto de internet por la del dueño y cortando la descripción. Rearmar una carga es
     * decidir una carga: arranca escalado como un turno con foto.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant_message  El assistant que se está generando.
     * @return bool
     */
    public static function la_persona_corrige_una_tarjeta_pendiente(AiConversation $conversation, AiMessage $assistant_message)
    {
        try {
            if (!$assistant_message->acciones_habilitadas) {

                return false;
            }

            $ultimo_del_asistente = AiMessage::where('ai_conversation_id', $conversation->id)
                                                ->where('rol', 'assistant')
                                                ->where('id', '<', $assistant_message->id)
                                                ->orderBy('id', 'DESC')
                                                ->value('id');

            if (is_null($ultimo_del_asistente)) {

                return false;
            }

            /*
             * Una PREGUNTA no corrige la carga ("¿cuánto vendí hoy?" con la tarjeta todavía abierta):
             * escalarla era pagar Pro —u Opus con Anthropic— por una consulta (chequeo adversarial,
             * 24/9/2026).
             */
            $pedido = AiMessage::where('ai_conversation_id', $conversation->id)
                                ->where('rol', 'user')
                                ->where('id', '<', $assistant_message->id)
                                ->orderBy('id', 'DESC')
                                ->value('contenido');

            if (is_null($pedido) || mb_strpos((string) $pedido, '?') !== false || mb_strpos((string) $pedido, '¿') !== false) {

                return false;
            }

            return AiMessageAction::where('ai_conversation_id', $conversation->id)
                                    ->where('ai_message_id', (int) $ultimo_del_asistente)
                                    ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
                                    ->where('created_at', '>=', Carbon::now()->subMinutes(self::MINUTOS_MAXIMOS))
                                    ->exists();

        } catch (\Throwable $e) {

            return false;
        }
    }

    /**
     * La única tarjeta que este "sí" confirma, o null si no hay una sola cosa que confirmar.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant_message
     * @return \App\Models\AiMessageAction|null
     */
    protected static function tarjeta_a_confirmar(AiConversation $conversation, AiMessage $assistant_message)
    {
        /*
         * (a) Con las herramientas de carga. Desde las correcciones del 24/9/2026 vale en TODOS los
         * canales: también en el panel del chat, donde la persona puede tipear "dale" en vez de
         * tocar el botón (ver quizas_confirmar()).
         */
        if (!$assistant_message->acciones_habilitadas) {

            return null;
        }

        $pedido = AiMessage::where('ai_conversation_id', $conversation->id)
                            ->where('rol', 'user')
                            ->where('id', '<', $assistant_message->id)
                            ->orderBy('id', 'DESC')
                            ->first();

        /* (b) Un "sí" corto y nada más, sin foto: con foto puede ser el pedido de OTRA carga. */
        if (is_null($pedido) || !self::es_afirmacion($pedido->contenido)) {

            return null;
        }

        if (AiMessageImagen::where('ai_message_id', $pedido->id)->exists()) {

            return null;
        }

        /* (c) Exactamente UNA tarjeta pendiente en toda la conversación... */
        $pendientes = AiMessageAction::where('ai_conversation_id', $conversation->id)
                                        ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
                                        ->orderBy('id')
                                        ->get()
                                        ->filter(function ($accion) {
                                            return !$accion->vencio();
                                        })
                                        ->values();

        if (count($pendientes) !== 1) {

            return null;
        }

        $accion = $pendientes[0];

        /*
         * 🔴 Lo que no se deshace (borrar, las masivas, unificar bancos, los permisos de un empleado:
         * HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES) no se confirma por un "dale" suelto que el
         * código interpretó: eso lo sigue haciendo el modelo, llamando a confirmar_carga_pendiente
         * con la pregunta y la respuesta a la vista. Un "sí" mal leído en una foto se corrige con
         * otra carga; un borrado, no.
         */
        if (in_array((string) $accion->tipo, HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES, true)) {

            return null;
        }

        /* Ver MINUTOS_MAXIMOS. */
        if (is_null($accion->created_at) || $accion->created_at->lt(Carbon::now()->subMinutes(self::MINUTOS_MAXIMOS))) {

            return null;
        }

        /*
         * ...y propuesta por el ÚLTIMO mensaje del asistente antes de este "sí": el sí contesta la
         * pregunta que acaba de leer, no una tarjeta de hace media hora que quedó colgada.
         */
        $ultimo_del_asistente = AiMessage::where('ai_conversation_id', $conversation->id)
                                            ->where('rol', 'assistant')
                                            ->where('id', '<', $pedido->id)
                                            ->orderBy('id', 'DESC')
                                            ->value('id');

        if (is_null($ultimo_del_asistente)) {

            return null;
        }

        if ((int) $ultimo_del_asistente !== (int) $accion->ai_message_id
            && !self::es_aclaracion_sobre_la_tarjeta($conversation, $accion, (int) $ultimo_del_asistente, (int) $pedido->id)) {

            return null;
        }

        /*
         * 🔴 Si confirmar por texto la RECHAZARÍA (la pregunta todavía no le llegó a la persona, la
         * propusieron en la pantalla...), no se intenta: decide el modelo. Antes se intentaba y la
         * nota le hacía contarle al dueño el rechazo técnico ("No podés confirmar una carga que la
         * persona todavía no vio"), que no le dice nada (correcciones del 24/9/2026).
         */
        if ($assistant_message->confirma_por_texto()) {

            return ConfirmacionPorTextoIaHelper::se_puede_confirmar_por_texto($conversation, $assistant_message, $accion->id) ? $accion : null;
        }

        /*
         * En el panel, las guardas del botón: la pregunta ya se terminó de escribir (el mensaje que la
         * propuso está 'listo'). Que el "sí" sea posterior ya lo garantiza que la tarjeta sea del
         * último mensaje del asistente ANTERIOR al "sí".
         */
        $propuso = AiMessage::find($accion->ai_message_id);

        return (!is_null($propuso) && $propuso->estado === 'listo') ? $accion : null;
    }

    /**
     * Cuántos mensajes del asistente como máximo pueden haber pasado entre la tarjeta y el «sí» para que una
     * aclaración de la persona no le quite el sí a la tarjeta (ver es_aclaracion_sobre_la_tarjeta()).
     */
    const MAXIMO_DE_ACLARACIONES = 2;

    /**
     * true si, entre el mensaje que propuso la tarjeta y este «sí», lo único que pasó fueron ACLARACIONES: la
     * persona escribió algo, el asistente contestó sin armar ninguna tarjeta ni acción nueva y volvió a
     * preguntar, y ahora el «sí» contesta esa pregunta, que sigue siendo la de la tarjeta.
     *
     * 🔴 EL CASO REAL (misión asistente-diario-20261118, A1; Truvari conv 42, 17/11/2026). La tarjeta de
     * reemplazar una foto estaba esperando el sí. Fernando contestó «sí, hacelo, pero respetá el tamaño», el
     * asistente le volvió a preguntar «¿confirmás?» en texto (sin tarjeta nueva) y el «Si» siguiente ya no
     * confirmaba nada: la regla de «la tarjeta es del ÚLTIMO mensaje del asistente» la dejaba afuera y
     * decidía el modelo, que se negó, volvió a preguntar y falló. Tres «sí» y nada hecho.
     *
     * Es deliberadamente estrecha: a lo sumo MAXIMO_DE_ACLARACIONES mensajes del asistente en el medio, NINGUNO
     * con una acción propia (si propuso otra cosa, el sí podría ser de la otra), el último termina preguntando
     * (es la pregunta a la que el «sí» contesta), y la tarjeta sigue siendo la única pendiente y reciente
     * (lo exige el que llama).
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessageAction  $accion  La única tarjeta pendiente.
     * @param  int  $ultimo_del_asistente  Id del último mensaje del asistente antes del «sí».
     * @param  int  $pedido_id  Id del «sí».
     * @return bool
     */
    protected static function es_aclaracion_sobre_la_tarjeta(AiConversation $conversation, AiMessageAction $accion, $ultimo_del_asistente, $pedido_id)
    {
        /* Revisión independiente (18/11/2026): la tolerancia queda acotada a la foto de artículo. Una tarjeta
         * de plata (gasto, pago, venta) no se confirma con un «sí» que pudo ser a otra pregunta de texto. */
        if ($accion->tipo !== AiMessageAction::TIPO_FOTO_ARTICULO) {

            return false;
        }

        try {

            $en_el_medio = AiMessage::where('ai_conversation_id', $conversation->id)
                                    ->where('rol', 'assistant')
                                    ->where('id', '>', (int) $accion->ai_message_id)
                                    ->where('id', '<', (int) $pedido_id)
                                    ->orderBy('id')
                                    ->get();

            if (!count($en_el_medio) || count($en_el_medio) > self::MAXIMO_DE_ACLARACIONES) {

                return false;
            }

            foreach ($en_el_medio as $mensaje) {

                if ($mensaje->estado !== 'listo'
                    || AiMessageAction::where('ai_message_id', $mensaje->id)->exists()) {

                    return false;
                }
            }

            $ultimo = $en_el_medio->last();

            if ((int) $ultimo->id !== (int) $ultimo_del_asistente) {

                return false;
            }

            $texto = (string) $ultimo->contenido;

            return mb_strpos($texto, '?') !== false || mb_strpos($texto, '¿') !== false;

        } catch (\Throwable $e) {

            return false;
        }
    }

    // -------------------------------------------------------------------------------------------
    // «Ok a todo»: la cadena (misión asistente-diario-20261116, rama C, 31/10 #10)
    // -------------------------------------------------------------------------------------------

    /**
     * Lo que convierte un sí en un sí A TODO, ya normalizado. Se saca del mensaje y lo que queda tiene que ser
     * una afirmación de AFIRMACIONES («ok a todo» → «ok», «confirmo todo» → «confirmo», «sí a los dos» → «si»).
     */
    const A_TODO = ['a todo', 'a todos', 'a todas', 'con todo', 'todo', 'todos', 'todas', 'a los dos', 'a las dos', 'los dos', 'las dos', 'a ambos', 'a ambas', 'ambos', 'ambas'];

    /**
     * Los ÚNICOS tipos de tarjeta que confirma un «ok a todo» (revisión de la rama C, pedido del coordinador):
     * altas y ediciones de registros (clientes, proveedores, artículos, categorías, localidades…). Una venta,
     * un pago, un gasto, un cobro, una compra, un movimiento de stock o de caja NUNCA se confirman en cadena:
     * si hay alguna pendiente, no se confirma ninguna y decide el modelo, como siempre.
     */
    const TIPOS_DE_LA_CADENA = [AiMessageAction::TIPO_ALTA, AiMessageAction::TIPO_EDICION];

    /**
     * Las entidades de una alta o edición que mueven plata, caja o stock: tampoco van en cadena (proponer_edicion
     * edita ventas y gastos por su número; los turnos de caja y los métodos por caja son de caja).
     */
    const ENTIDADES_FUERA_DE_LA_CADENA = ['sale', 'expense', 'pending', 'turno_caja', 'default_payment_method_caja', 'cuota'];

    /** Cuántas tarjetas confirma un «ok a todo» como mucho: una cadena de altas, no un lote. */
    const MAXIMO_DE_LA_CADENA = 6;

    /**
     * true si el texto es un «sí a todo»: una afirmación corta (es_afirmacion()) más una de A_TODO.
     *
     * @param  string|null  $texto
     * @return bool
     */
    public static function es_si_a_todo($texto)
    {
        if (preg_match('/[?¿]/u', (string) $texto)) {

            return false;
        }

        $normalizado = ' '.self::normalizar((string) $texto).' ';

        if (mb_strlen(trim($normalizado)) > self::LARGO_MAXIMO) {

            return false;
        }

        // De la frase más larga a la más corta: «a todo» antes que «todo».
        $frases = self::frases(self::A_TODO);

        usort($frases, function ($a, $b) {
            return mb_strlen($b) - mb_strlen($a);
        });

        foreach ($frases as $frase) {

            if (mb_strpos($normalizado, ' '.$frase.' ') !== false) {

                $resto = trim(preg_replace('/\s+/', ' ', str_replace(' '.$frase.' ', ' ', $normalizado)));

                return $resto !== '' && self::es_afirmacion($resto);
            }
        }

        return false;
    }

    /**
     * Las tarjetas que confirma un «ok a todo», en orden, o null si no corresponde (y el turno sigue por el
     * camino de siempre: la tarjeta única, o el modelo).
     *
     * 🔴 EL CASO REAL (Ferre Total, conversación 33, 31/10/2026, mensajes 265-268): Pablo contestó «OK a todo»
     * y el agente le pidió confirmar el alta dos veces seguidas. Las reglas, las MISMAS del sí de una tarjeta
     * aplicadas a cada una, y ninguna más amplia:
     *
     *   - el mensaje es un sí a todo (es_si_a_todo()), sin foto, en un turno con herramientas de carga;
     *   - 🔴 solo ALTAS y EDICIONES de registros (TIPOS_DE_LA_CADENA, sin ENTIDADES_FUERA_DE_LA_CADENA): con
     *     una venta, un pago, un gasto, una compra, stock o caja pendiente, no se confirma ninguna;
     *   - 🔴 tampoco un alta de artículo con `stock_inicial` (mueve stock al confirmarse);
     *   - 🔴 solo entran las tarjetas pendientes propuestas DESDE EL ÚLTIMO MENSAJE DE LA PERSONA anterior al
     *     sí (revisión de la rama C, B2): las que el dueño tiene a la vista, las mismas que un «sí» hoy
     *     confirmaría. Una tarjeta vieja que quedó colgada más atrás no entra (y sigue pendiente);
     *   - si alguna de esas no se puede confirmar con un sí —🔴 NUNCA_AUTO_CONFIRMABLES (plata sin factura,
     *     borrados, masivas, envíos a clientes…), de más de MINUTOS_MAXIMOS, o que confirmar por texto
     *     rechazaría—, NO se confirma ninguna y decide el modelo. «A todo» nunca ensancha lo que un sí puede;
     *   - a lo sumo MAXIMO_DE_LA_CADENA.
     *
     * Con una sola tarjeta también vale: «ok a todo» a una sola tarjeta es su sí.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant_message
     * @return array<int, \App\Models\AiMessageAction>|null
     */
    protected static function tarjetas_de_la_cadena(AiConversation $conversation, AiMessage $assistant_message)
    {
        if (!$assistant_message->acciones_habilitadas) {

            return null;
        }

        $pedido = AiMessage::where('ai_conversation_id', $conversation->id)
                            ->where('rol', 'user')
                            ->where('id', '<', $assistant_message->id)
                            ->orderBy('id', 'DESC')
                            ->first();

        if (is_null($pedido) || !self::es_si_a_todo($pedido->contenido)) {

            return null;
        }

        if (AiMessageImagen::where('ai_message_id', $pedido->id)->exists()) {

            return null;
        }

        /* El mensaje anterior de la persona: solo cuentan las tarjetas propuestas después de él (B2). */
        $persona_antes = (int) AiMessage::where('ai_conversation_id', $conversation->id)
                                        ->where('rol', 'user')
                                        ->where('id', '<', $pedido->id)
                                        ->max('id');

        $pendientes = AiMessageAction::where('ai_conversation_id', $conversation->id)
                                        ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
                                        ->where('ai_message_id', '>', $persona_antes)
                                        ->where('ai_message_id', '<', $pedido->id)
                                        ->orderBy('id')
                                        ->get()
                                        ->filter(function ($accion) {
                                            return !$accion->vencio();
                                        })
                                        ->values();

        if (!count($pendientes) || count($pendientes) > self::MAXIMO_DE_LA_CADENA) {

            return null;
        }

        $ultimo_del_asistente = AiMessage::where('ai_conversation_id', $conversation->id)
                                            ->where('rol', 'assistant')
                                            ->where('id', '<', $pedido->id)
                                            ->orderBy('id', 'DESC')
                                            ->value('id');

        $hay_una_del_ultimo = false;

        foreach ($pendientes as $accion) {

            // 🔴 Solo altas y ediciones de registros: nada de plata, stock ni caja en cadena.
            if (!in_array((string) $accion->tipo, self::TIPOS_DE_LA_CADENA, true)
                || in_array(self::entidad_de_la_tarjeta($accion), self::ENTIDADES_FUERA_DE_LA_CADENA, true)
                || self::trae_stock_inicial($accion)) {

                return null;
            }

            // 🔴 Lo que un sí no confirma solo, un «a todo» tampoco.
            if (in_array((string) $accion->tipo, HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES, true)
                || in_array((string) $accion->tipo, HerramientasDeCarga::TIPOS_DE_ENVIO, true)) {

                return null;
            }

            if (is_null($accion->created_at) || $accion->created_at->lt(Carbon::now()->subMinutes(self::MINUTOS_MAXIMOS))) {

                return null;
            }

            if ($assistant_message->confirma_por_texto()) {

                if (!ConfirmacionPorTextoIaHelper::se_puede_confirmar_por_texto($conversation, $assistant_message, $accion->id)) {

                    return null;
                }

            } else {

                $propuso = AiMessage::find($accion->ai_message_id);

                if (is_null($propuso) || $propuso->estado !== 'listo' || (int) $propuso->id > (int) $pedido->id) {

                    return null;
                }
            }

            if (!is_null($ultimo_del_asistente) && (int) $accion->ai_message_id === (int) $ultimo_del_asistente) {

                $hay_una_del_ultimo = true;
            }
        }

        return $hay_una_del_ultimo ? $pendientes->all() : null;
    }

    /**
     * true si la tarjeta es un alta de artículo que carga stock inicial al confirmarse (`datos.extras.stock_inicial`).
     *
     * @param  \App\Models\AiMessageAction  $accion
     * @return bool
     */
    protected static function trae_stock_inicial(AiMessageAction $accion)
    {
        $datos = json_decode(json_encode($accion->datos), true);

        return is_array($datos)
            && isset($datos['extras']) && is_array($datos['extras'])
            && !empty($datos['extras'][AltaDeArticuloConFotoIaHelper::STOCK_INICIAL]);
    }

    /**
     * La entidad de una tarjeta de alta o edición (`datos.entidad`), o '' si no la tiene.
     *
     * @param  \App\Models\AiMessageAction  $accion
     * @return string
     */
    protected static function entidad_de_la_tarjeta(AiMessageAction $accion)
    {
        $datos = json_decode(json_encode($accion->datos), true);

        return is_array($datos) && isset($datos['entidad']) && is_scalar($datos['entidad']) ? (string) $datos['entidad'] : '';
    }

    /**
     * Confirma las tarjetas de la cadena en orden, por el MISMO camino que el sí de una (confirmar() por texto,
     * o el del botón en el panel). Si una no se puede, las siguientes NO se intentan (pueden depender de ella:
     * la venta al cliente que se iba a crear). Devuelve la forma de quizas_confirmar() con `cadena`.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant_message
     * @param  array<int, \App\Models\AiMessageAction>  $acciones
     * @return array{tarjeta_id: int, resultado: array, cadena: array}
     */
    protected static function confirmar_la_cadena(AiConversation $conversation, AiMessage $assistant_message, array $acciones)
    {
        $cadena = [];
        $alguna_ok = false;
        $textos = [];

        foreach ($acciones as $accion) {

            $resultado = $assistant_message->confirma_por_texto()
                ? ConfirmacionPorTextoIaHelper::confirmar($conversation, $assistant_message, (int) $accion->id)
                : ConfirmacionPorTextoIaHelper::confirmar_como_el_boton($conversation, (int) $accion->id);

            if (empty($resultado['ok'])) {

                $resultado = self::resultado_si_ya_quedo_confirmada((int) $accion->id, $resultado);
            }

            $cadena[] = ['tarjeta_id' => (int) $accion->id, 'resultado' => $resultado];

            if (empty($resultado['ok'])) {

                break;
            }

            $alguna_ok = true;

            $texto = isset($resultado['resultado']) ? trim((string) $resultado['resultado']) : '';

            if ($texto !== '') {

                $textos[] = $texto;
            }
        }

        /*
         * El `resultado` de afuera es el resumen, para los que leen solo eso (el respaldo si el modelo falla,
         * sin_la_pregunta_de_confirmar()): ok si se hizo al menos una.
         */
        return [
            'tarjeta_id' => (int) $acciones[0]->id,
            'resultado'  => [
                'ok'         => $alguna_ok,
                'tarjeta_id' => (int) $acciones[0]->id,
                'resultado'  => implode('; ', $textos),
                'nota'       => ConfirmacionPorTextoIaHelper::NOTA_EJECUTADA,
            ],
            'cadena'     => $cadena,
            'cadena_sin_intentar' => count($acciones) - count($cadena),
        ];
    }

    /**
     * La nota para el modelo de una cadena: qué quedó hecho, qué no y por qué, y qué no se intentó.
     *
     * @param  array  $cadena
     * @return string
     */
    protected static function nota_de_la_cadena(array $cadena)
    {
        $partes = [];

        foreach ($cadena as $eslabon) {

            $id = (int) $eslabon['tarjeta_id'];
            $resultado = $eslabon['resultado'];

            if (!empty($resultado['ok'])) {

                $texto = isset($resultado['resultado']) ? trim((string) $resultado['resultado']) : '';

                $partes[] = 'tarjeta #'.$id.': '.($texto === '' ? 'quedó registrada (sin número que decir)' : $texto).self::aviso_del_resultado($resultado);

            } else {

                $error = isset($resultado['error']) ? trim((string) $resultado['error']) : '';

                $partes[] = 'tarjeta #'.$id.': NO se pudo ('.($error === '' ? EjecutorAccionesIaHelper::MENSAJE_ERROR_GENERICO : $error).'); las que seguían no se intentaron';
            }
        }

        return '[El sistema confirmó las cargas pendientes por el «sí a todo» de la persona, en orden. '.implode(' | ', $partes)
            .'. Contale cada resultado con esas palabras, no las vuelvas a confirmar, y si algo no se pudo, contá ese motivo tal cual '
            .'y no digas que quedó cargado.]';
    }

    /**
     * El respaldo de una cadena si el modelo falla después: cada resultado hecho, y el motivo del que no, o
     * null si no se hizo nada.
     *
     * @param  array  $cadena
     * @return string|null
     */
    protected static function respaldo_de_la_cadena(array $cadena)
    {
        $renglones = [];
        $alguna = false;

        foreach ($cadena as $eslabon) {

            $resultado = $eslabon['resultado'];

            if (!empty($resultado['ok'])) {

                $alguna = true;

                $texto = isset($resultado['resultado']) ? trim((string) $resultado['resultado']) : '';

                $renglones[] = $texto === '' ? 'Listo, quedó registrado.' : 'Listo: '.rtrim($texto, '. ').'.';

            } else {

                $error = isset($resultado['error']) ? trim((string) $resultado['error']) : '';

                $renglones[] = 'No se pudo: '.($error === '' ? EjecutorAccionesIaHelper::MENSAJE_ERROR_GENERICO : rtrim($error, '. ')).'.';
            }
        }

        return $alguna ? implode("\n", $renglones) : null;
    }

    /**
     * Minúsculas, sin tildes, sin signos ni emojis, un solo espacio entre palabras y las letras
     * repetidas colapsadas ("Siiii" → "si", "Daleee!!" → "dale").
     *
     * @param  string  $texto
     * @return string
     */
    protected static function normalizar($texto)
    {
        $texto = mb_strtolower(trim($texto));

        $texto = strtr($texto, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        /* Todo lo que no sea letra o número pasa a espacio: signos, emojis, puntos suspensivos. */
        $texto = preg_replace('/[^a-z0-9]+/u', ' ', $texto);

        $texto = preg_replace('/([a-z])\1+/', '$1', (string) $texto);

        return trim(preg_replace('/\s+/', ' ', (string) $texto));
    }

    /**
     * Una lista de frases pasada por la misma normalización que el mensaje, para que "okey" y
     * "correcto" se comparen igual de los dos lados.
     *
     * @param  array<int, string>  $frases
     * @return array<int, string>
     */
    protected static function frases(array $frases)
    {
        $normalizadas = [];

        foreach ($frases as $frase) {

            $normalizadas[] = self::normalizar($frase);
        }

        return $normalizadas;
    }
}
