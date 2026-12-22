<?php

namespace App\Http\Controllers\AdminSync;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\asistente_ia\AccesoDelEmpleadoAlAgenteHelper;
use App\Http\Controllers\Helpers\asistente_ia\AdjuntosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\AsistenteCanalHelper;
use App\Http\Controllers\Helpers\asistente_ia\AsistenteImagenHelper;
use App\Http\Controllers\Helpers\asistente_ia\AvisosDelAsistenteHelper;
use App\Http\Controllers\Helpers\asistente_ia\ReaccionDelAsistenteHelper;
use App\Http\Controllers\Helpers\asistente_ia\AvisosDelDuenoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RecordatoriosDelAsistenteHelper;
use App\Http\Controllers\Helpers\asistente_ia\RespuestaAutomaticaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ConfirmacionSinSaldoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Http\Controllers\Helpers\MostradorHelper;
use App\Http\Controllers\Helpers\asistente_ia\MostradorAccesoHelper;
use App\Jobs\InferirTituloConversacionIaJob;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\MostradorReporte;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * El asistente del negocio, hablado desde WhatsApp (misión asistente-por-whatsapp, §3.2 del plan,
 * 16/9/2026).
 *
 * El dueño le escribe al número de ComercioCity, el admin recibe el webhook de Kapso y empuja el
 * mensaje acá. De este lado es EL MISMO asistente que el del botón flotante: la misma
 * AiConversation, los mismos AiMessage, el mismo ResponderMensajeChatIaJob. Lo único que cambia es
 * `ai_messages.canal`, que adentro del loop decide el prompt y qué herramientas se declaran.
 *
 * Por qué el admin hace polling y no le mandamos un callback: todos los servicios que ya existen
 * van en un solo sentido (admin → cliente) y el `.env` de los 40+ clientes no tiene garantizado ni
 * ADMIN_API_URL ni ADMIN_API_OUTBOUND_KEY. Un callback agregaría una configuración por cliente que
 * puede faltar en silencio — la clase "la URL que un sistema le entrega a otro, armada con
 * APP_URL" de APRENDER_NO_PARCHEAR.md (9/9/2026).
 *
 * 🔴 LA CLAVE SE EXIGE SIEMPRE, AUNQUE `services.admin_api.require_api_key` ESTÉ EN `false`.
 * El middleware AdminApiKey :26 saltea la validación con ese flag y en producción está apagado
 * (medido el 14/9 en el informe del mostrador). Un canal que CARGA COMPRAS, GASTOS Y PAGOS no
 * puede quedar abierto a cualquiera que sepa el dominio del cliente, así que el header se valida
 * acá adentro sin mirar el flag. Si el cliente no tiene ADMIN_API_INBOUND_KEY cargada, el canal no
 * se prende para él — y eso es lo correcto, no un bug a saltear.
 *
 * 🔴 Y el gate de la extensión también va a mano: admin-sync no pasa por `auth:sanctum`, así que
 * `CheckExtencionEmpresa` no tiene de dónde sacar el usuario. Mismo 403, resuelto contra el dueño.
 */
class AsistenteController extends Controller
{
    /** Techo del texto de un mensaje, igual que el del chat de la pantalla (AiConversationController). */
    const MAX_TEXTO = 4000;

    /**
     * Techo del texto cuando el mensaje es un AUDIO (ya transcripto por Kapso), contrato C3 de la misión
     * onboarding-conversacional-whatsapp: una nota de voz de unos 5 minutos son ~4.500 caracteres y con el techo de
     * texto se perdía con un 422. El texto y la imagen siguen en MAX_TEXTO.
     */
    const MAX_TEXTO_AUDIO = 12000;

    private const SEGUNDOS_DE_RESERVA_WHATSAPP = 120;

    /** Los tres tipos de mensaje que manda el admin. `audio` llega ya transcripto por Kapso. */
    const TIPOS = ['texto', 'audio', 'imagen'];

    /**
     * Lo que el admin manda como texto cuando Kapso no pudo transcribir un audio
     * (`WhatsappWebhookController::extract_audio_body()`).
     *
     * 🔴 Ese caso se resuelve ACÁ y de forma determinista, sin gastar una llamada a la IA. Antes el
     * literal se guardaba como si el dueño lo hubiera escrito y quedaba en el historial para
     * siempre, y lo único que lo manejaba era un renglón del prompt: o sea que dependía de que el
     * modelo reconociera ese texto y se acordara de contestar bien. Un audio que no se entendió es
     * un hecho, no una interpretación.
     */
    const AUDIO_SIN_TRANSCRIPCION = '[Audio sin transcripción]';

    /**
     * Lo que se le contesta al dueño cuando el audio llegó sin transcribir.
     *
     * Misión asistente-envios-a-clientes (16/10/2026): suma "o me mandás una nota de voz". El caso
     * real (S19) fue un audio reenviado COMO ARCHIVO, que no se transcribe; la nota de voz grabada en
     * el momento sí. Desde esa misión el admin manda también ese archivo de audio como `tipo=audio`
     * sin texto, así que esta respuesta tiene que ofrecerle al dueño las dos salidas.
     */
    const RESPUESTA_AUDIO_SIN_TRANSCRIPCION = 'No me llegó lo que dijiste en el audio. ¿Me lo escribís o me mandás una nota de voz?';

    /**
     * Cuántos días hacia atrás, contando hoy, se buscan informes sin avisar.
     *
     * 🔴 No es "los de hoy", y el motivo es que el caso de fallo NO es exótico: es el esperado al
     * arrancar. A las 8:30 la ventana de 24 h de WhatsApp está cerrada para casi todos los dueños,
     * así que sin la plantilla de Meta aprobada no sale nada (riesgo §12.1 del plan) — y con la
     * ventana en "hoy", ese informe ya es de ayer en la próxima corrida y no lo agarra nadie nunca.
     * Pasa lo mismo con la skill /mostrador, que se corre A MANO: un informe depositado a las 09:00
     * quedaba fuera de la corrida de esa mañana y de todas las siguientes.
     *
     * Tres días alcanzan para cubrir un fin de semana largo de plantilla trabada sin llegar a
     * mandarle al dueño un informe tan viejo que ya no le sirve. La única marca que saca un informe
     * de la lista sigue siendo `avisado_at`.
     */
    const DIAS_DE_INFORMES_PENDIENTES = 3;

    /** Confirma que el admin puede ofrecer el canal de WhatsApp a este dueño. */
    public function disponibilidad(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_de_acceso($request);
        if ($rechazo !== null) {
            return $rechazo;
        }

        $dueno = AsistenteCanalHelper::dueno();
        if (!(new AsistenteIaService())->hay_credenciales($dueno)) {
            return response()->json(['disponible' => false, 'motivo' => 'ia_sin_credenciales'], 503);
        }

        // Misión producto-sin-anthropic (8/12/2026): el escaneo de facturas también corre con DeepSeek, así que
        // la única clave que hace falta es la que ya se verificó arriba. El motivo
        // `escaneo_factura_sin_credenciales` deja de emitirse (el admin trata cualquier motivo igual).

        // Los embeddings del agente de ventas no condicionan al asistente personal.
        return response()->json(['disponible' => true, 'user_id' => (int) $dueno->id]);
    }

    /**
     * POST admin-sync/asistente/mensajes  (multipart/form-data)
     *
     * Campos: `texto` (obligatorio, hasta MAX_TEXTO), `tipo` (texto|audio|imagen),
     * `ai_conversation_id` (opcional: solo cuando el admin lo dedujo de una cita),
     * `whatsapp_message_id` (opcional), `imagenes[]` (0 a AsistenteImagenHelper::MAX_IMAGENES),
     * `avisos` (opcional, "1": el admin consulta avisos-pendientes) y `spa_url` (opcional: la URL
     * del sistema de este cliente que conoce el admin). Los dos últimos son de la misión
     * asistente-aviso-escaneo-factura y ver AvisosDelAsistenteHelper::anunciar().
     *
     * Guarda el mensaje del dueño, deja el assistant 'pendiente' y despacha el job de siempre.
     * Contesta 202 con los dos ids: el admin hace polling con la ruta 2 y manda el texto por
     * WhatsApp cuando esté.
     *
     * 🔴 A diferencia del chat de la pantalla, acá NO hay 409 `respuesta_en_curso`. En la SPA ese
     * 409 le dice a la persona "esperá a que llegue la anterior" y la persona lo ve; en WhatsApp
     * el mensaje ya se mandó y rebotarlo lo perdería sin que el dueño se entere. Dos mensajes
     * seguidos generan dos respuestas, que es exactamente lo que pasa en cualquier chat.
     *
     * @param  Request  $request
     * @return JsonResponse  202 · 401 sin clave · 403 sin extensión · 409 sin dueño resuelto · 422 validación
     */
    public function mensajes(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_de_acceso($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $dueno = AsistenteCanalHelper::dueno();

        // La ruta del dueño siempre corre el turno como el dueño: ningún campo del request cambia la persona.
        return $this->recibir_turno($request, $dueno, $dueno);
    }

    /**
     * POST admin-sync/asistente/empleados/mensajes  (multipart/form-data)
     *
     * Misión asistente-empleados (3/12/2026, §D3/§D4 del plan). El turno de un EMPLEADO del comercio
     * hablando por WhatsApp: mismos campos que `mensajes()` más `empresa_user_id` (el id del `User`
     * empleado), obligatorio.
     *
     * 🔴 RUTA NUEVA A PROPÓSITO. Un campo opcional en `asistente/mensajes` lo ignoraría un empresa
     * viejo y correría el turno COMO EL DUEÑO, abriéndole todo el negocio al empleado. Con una ruta
     * nueva, el empresa viejo contesta 404 y nunca corre el turno.
     *
     * Con un `empresa_user_id` que no es un empleado de ESTE dueño (ausente, cero, inexistente, el
     * mismo dueño u otro comercio de la base) contesta 422 `empleado_invalido` sin crear nada.
     *
     * @param  Request  $request
     * @return JsonResponse  202 · 401 sin clave · 403 sin extensión · 409 sin dueño resuelto · 422 empleado_invalido o validación
     */
    public function mensajes_de_empleado(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_de_acceso($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $dueno = AsistenteCanalHelper::dueno();

        /** Id pedido por el admin: entero positivo o 0 si falta o no es un número. */
        $empleado_id = (int) $request->input('empresa_user_id');

        /** El empleado, sólo si existe y cuelga de ESTE dueño. */
        $empleado = $empleado_id > 0 ? User::find($empleado_id) : null;

        if (is_null($empleado) || (int) $empleado->owner_id !== (int) $dueno->id) {

            return response()->json([
                'code'    => 'empleado_invalido',
                'message' => 'El usuario no es un empleado de este comercio.',
            ], 422);
        }

        /** Respuesta del turno, corrido con el empleado como persona. */
        $respuesta = $this->recibir_turno($request, $dueno, $empleado);

        /*
         * El 202 de esta ruta devuelve además el id del empleado (contrato §12.2), para que el admin
         * confirme a quién atendió. Las demás respuestas (409, 422) quedan tal cual.
         */
        if ($respuesta->getStatusCode() === 202) {

            $datos = $respuesta->getData(true);
            $datos['empresa_user_id'] = (int) $empleado->id;

            return response()->json($datos, 202);
        }

        return $respuesta;
    }

    /**
     * El cuerpo del turno de WhatsApp, compartido por el dueño y por un empleado.
     *
     * `$dueno` pone el negocio (datos, plan, tope, extensión y credenciales) y `$persona` es quien
     * habla: su hilo, su idempotencia y su `auth_user_id`. Con `$persona = $dueno` es exactamente el
     * comportamiento de siempre.
     *
     * @param  Request  $request
     * @param  \App\Models\User  $dueno  Dueño del comercio.
     * @param  \App\Models\User  $persona  Quien escribe (el dueño o uno de sus empleados).
     * @return JsonResponse
     */
    protected function recibir_turno(Request $request, User $dueno, User $persona): JsonResponse
    {
        /*
         * Misión asistente-aviso-escaneo-factura (16/10/2026): el admin nuevo anuncia en CADA mensaje
         * que consulta los avisos (`avisos = 1`) y con qué URL se abre el sistema de este cliente
         * (`spa_url`). Se guarda por dueño ANTES de cualquier validación: el anuncio es del admin, no
         * del mensaje, y un mensaje rechazado igual dice qué admin está del otro lado. Sin los campos
         * (admin viejo) el anuncio se borra y ningún escaneo promete un aviso por WhatsApp.
         */
        AvisosDelAsistenteHelper::anunciar((int) $dueno->id, $request->input('avisos'), $request->input('spa_url'));

        $texto = trim((string) $request->input('texto'));

        $tipo = (string) $request->input('tipo', 'texto');

        $maximo = $tipo === 'audio' ? self::MAX_TEXTO_AUDIO : self::MAX_TEXTO;

        if (mb_strlen($texto) > $maximo) {

            return response()->json(['message' => 'El mensaje supera los ' . $maximo . ' caracteres.'], 422);
        }

        if (!in_array($tipo, self::TIPOS, true)) {

            return response()->json(['message' => 'El tipo tiene que ser uno de: ' . implode(', ', self::TIPOS) . '.'], 422);
        }

        $imagenes = $this->imagenes_del_request($request);

        $motivo = AsistenteImagenHelper::motivo_de_rechazo($imagenes);

        if (!is_null($motivo)) {

            return response()->json(['message' => $motivo], 422);
        }

        $sin_transcribir = $this->es_audio_sin_transcribir($tipo, $texto, $imagenes);

        /*
         * 🔴 UNA FOTO SIN EPÍGRAFE ES UN MENSAJE VÁLIDO, y de hecho es el caso normal: el dueño saca
         * la foto de la factura, la manda sin escribir nada, y recién en el mensaje siguiente dice
         * de qué proveedor es. Rechazarlo con 422 le devolvía el texto de disculpa por un mensaje
         * perfecto. Sin fotos y sin texto sí es un 422: no hay nada que contestar.
         */
        if ($texto === '' && !count($imagenes) && !$sin_transcribir) {

            return response()->json(['message' => 'El mensaje no puede venir vacío.'], 422);
        }

        $whatsapp_message_id = $this->wamid_del_request($request);

        /*
         * 🔴 IDEMPOTENCIA POR wamid. El admin reintenta el mismo POST ante un timeout o un 5xx, con
         * el mismo wamid de Kapso. Sin esto, ese reintento creaba un segundo AiMessage del dueño, un
         * segundo job y un SEGUNDO WhatsApp con la misma respuesta. Se devuelven los ids de la
         * primera vez, que es lo que el admin necesita para seguir con su polling.
         */
        $ya_estaba = $this->mensaje_ya_recibido($dueno, $persona, $whatsapp_message_id);

        if (!is_null($ya_estaba)) {

            return $this->respuesta_del_turno($ya_estaba);
        }

        /*
         * 🔴 EL TOPE DEL PLAN SE MIDE ACÁ ARRIBA, ANTES DE ELEGIR LA CONVERSACIÓN. Un negocio que
         * se pasó del tope se contesta con el texto de límite SIN gastar una llamada a la API — y
         * la decisión de hilo (HiloPorTemaIaHelper) ES una llamada a la API. Se calcula una sola
         * vez y se reusa más abajo, así que no cuesta una consulta de más.
         *
         * Misión agente-memoria-y-sin-techo (30/10/2026): se guarda el estado entero y no solo `supero`,
         * porque el texto del corte depende de CUÁL tope se pasó (TopeDeTokensHelper::mensaje_limite()).
         * Y medirlo antes de crear los mensajes del turno importa: desde esa misión una interacción es
         * una respuesta del agente, y la de este turno todavía no existe.
         */
        $estado_del_tope = TopeDeTokensHelper::estado($dueno);
        $supero_el_tope = $estado_del_tope['supero'];

        /*
         * Misión agente-empleados-horario-laboral: ¿el agente le puede contestar a esta persona ahora? Se decide una
         * sola vez, acá: después de la idempotencia (un reintento devuelve la primera respuesta aunque el horario haya
         * cambiado) y antes de elegir la conversación, que puede llamar a la IA.
         */
        $corte = AccesoDelEmpleadoAlAgenteHelper::corte($dueno, $persona);

        /*
         * 🔴 Y un audio que Kapso no pudo transcribir NO dice nada del tema: viaja como texto
         * vacío para que HiloPorTemaIaHelper no lo tome por un pedido nuevo (el literal
         * AUDIO_SIN_TRANSCRIPCION tiene 23 caracteres y pasaría el umbral de largo). El mensaje
         * igual se guarda con su texto real unas líneas más abajo: esto es solo con qué se decide
         * el hilo.
         */
        $texto_del_tema = ($sin_transcribir || $supero_el_tope || $corte) ? '' : $texto;

        $cita = (int) $request->input('ai_conversation_id');
        $seleccionada = AsistenteCanalHelper::elegir_conversacion($dueno, $cita, $texto_del_tema, $persona);

        $turno = DB::transaction(function () use ($dueno, $persona, $cita, $seleccionada, $whatsapp_message_id, $texto, $tipo, $imagenes, $corte) {
            // Dos reintentos simultáneos del mismo wamid comparten esta reserva del dueño.
            User::whereKey($dueno->id)->lockForUpdate()->firstOrFail();
            $existente = $this->mensaje_ya_recibido($dueno, $persona, $whatsapp_message_id);
            if ($existente) {
                return $this->respuesta_del_turno($existente);
            }

            $conversation = $seleccionada
                ? AiConversation::whereKey($seleccionada->id)->lockForUpdate()->first()
                : null;
            if ($conversation && $conversation->sistema_exclusivo_at !== null && $cita === (int) $conversation->id) {
                return $this->conversacion_solo_sistema();
            }

            /*
             * 🔴 Misión asistente-diario-20261119 (rama B, A6): la elección de afuera corre SIN el candado, así que
             * dos mensajes del dueño que entran casi juntos podían decidir «nueva» los dos (ninguno veía todavía la
             * conversación del otro) y quedar en dos hilos. Acá, con el dueño ya bloqueado, si la elección dio
             * «nueva» pero ya se está respondiendo una tanda reciente del dueño, el mensaje entra ahí
             * (AsistenteCanalHelper::SEGUNDOS_DE_LA_RAFAGA).
             *
             * Revisión independiente (19/11/2026), punto 2: EN LOS DOS SENTIDOS. Si el mensaje 1 abrió B («nueva») y el
             * 2 eligió afuera A («sigue», antes de que B existiera), también quedaban partidos. Con el candado, la
             * conversación de la ráfaga —la vigente con una tanda reciente que todavía no tiene respuesta— gana sobre lo
             * que se eligió afuera, salvo que lo elegido sea la que CITÓ el admin (la intención explícita del dueño
             * manda siempre).
             */
            $es_la_citada = $conversation && $cita > 0 && $cita === (int) $conversation->id;

            if (!$es_la_citada) {
                $de_la_rafaga = AsistenteCanalHelper::conversacion_de_la_rafaga($dueno, $persona);

                if ($de_la_rafaga && (!$conversation || (int) $de_la_rafaga->id !== (int) $conversation->id)) {
                    $conversation = $de_la_rafaga;
                }
            }
            if (!$conversation || $conversation->sistema_exclusivo_at !== null) {
                $conversation = AsistenteCanalHelper::nueva_conversacion($dueno, $persona);
            }

            return $this->guardar_turno($dueno, $conversation, $whatsapp_message_id, $texto, $tipo, $imagenes, $corte);
        });

        if ($turno instanceof JsonResponse) {
            return $turno;
        }

        [$conversation, $assistant_message, $inferir_titulo] = $turno;

        /*
         * Turno cortado: el assistant ya nació 'listo' con el texto fijo. Ni job, ni IA, ni confirmación de tarjetas.
         * Va antes del audio sin transcribir y del tope porque gana sobre los dos. A un contestador automático no
         * se le contesta: si no, los dos contestadores se responden sin fin.
         */
        if ($corte) {

            if (!count($imagenes) && RespuestaAutomaticaIaHelper::es_respuesta_automatica($texto)) {

                return $this->callar_respuesta_automatica($assistant_message);
            }

            return $this->respuesta_del_turno($assistant_message);
        }

        /*
         * 🔴 Un audio que llegó sin transcribir no sale a la IA: se contesta acá, con un texto fijo.
         * Ver AUDIO_SIN_TRANSCRIPCION. El mensaje del dueño queda igual en el historial (con su
         * `tipo`), así que la conversación no tiene un hueco.
         */
        if ($sin_transcribir) {

            $assistant_message->contenido = self::RESPUESTA_AUDIO_SIN_TRANSCRIPCION;
            $assistant_message->estado = 'listo';
            $assistant_message->save();

            return $this->respuesta_del_turno($assistant_message);
        }

        /*
         * Corte por tope del plan (misión foto-sucursal-y-asistente-configurable): si el dueño ya
         * superó el tope de su plan este mes, se contesta con el texto de límite SIN despachar el
         * job ni gastar una llamada a la API. El assistant nace 'listo' con el wamid ya puesto, así
         * que un reintento del admin con el mismo wamid sigue siendo idempotente, y el admin lee el
         * texto por el polling de siempre. Sin tope configurado no corta.
         *
         * El estado se midió arriba, antes de elegir la conversación (ver el 🔴 de allá): una sola
         * consulta para las dos decisiones.
         */
        if ($supero_el_tope) {

            /*
             * AA8 (asistente-diario-20261222): a un contestador automático de otra empresa no se le contesta «llegaste al
             * límite». Sin saldo el modelo no corre, así que se detecta acá. El assistant queda `listo` con la nota en el
             * panel y la marca, y al admin se le contesta como a una conversación que se sigue desde el sistema (409 /
             * `solo_sistema`), que ya sabe leer como «no mandar nada». Un contenido vacío no sirve: el admin manda la disculpa.
             */
            if (!count($imagenes) && RespuestaAutomaticaIaHelper::es_respuesta_automatica($texto)) {

                return $this->callar_respuesta_automatica($assistant_message);
            }

            /*
             * A1 (asistente-diario-20261217): un «sí» simple a una tarjeta vigente se ejecuta igual (no gasta IA, como el
             * botón Confirmar del panel) y se contesta lo que quedó hecho con el texto del límite al final. Sin
             * tarjeta, o ante cualquier duda, sale sólo el límite como siempre.
             */
            $con_la_confirmacion = ConfirmacionSinSaldoIaHelper::respuesta($conversation, $assistant_message, $estado_del_tope);

            /* El del tope diario («mañana se renueva») o el del mensual, según cuál se pasó. */
            if (is_null($con_la_confirmacion)) {

                /*
                 * Misión asistente-diario-20261221: si el dueño contesta un aviso de pedido de la tienda, el límite sólo se
                 * lee como «se cortaron los avisos». Esos avisos no usan IA: se aclara que siguen llegando.
                 */
                $aclaracion = AvisosDelDuenoIaHelper::aclaracion_sin_saldo($dueno, $conversation, $assistant_message);
                $con_la_confirmacion = TopeDeTokensHelper::mensaje_limite($estado_del_tope) . (is_null($aclaracion) ? '' : "\n\n" . $aclaracion);
            }

            $assistant_message->contenido = $con_la_confirmacion;
            $assistant_message->estado = 'listo';
            $assistant_message->save();

            return $this->respuesta_del_turno($assistant_message);
        }

        /*
         * Misma red de seguridad que el chat de la pantalla: si dispatch() lanza, el assistant no
         * puede quedar 'pendiente' — ningún worker lo va a resolver y el admin estaría 180
         * segundos haciendo polling sobre un mensaje muerto.
         */
        try {

            // Cola propia del turno en shared (null = la cola por defecto, como siempre).
            dispatch((new ResponderMensajeChatIaJob($assistant_message->id))
                ->onQueue(AsistenteCanalHelper::cola_del_turno_whatsapp()));

        } catch (\Throwable $e) {

            $assistant_message->contenido = ResponderMensajeChatIaJob::CONTENIDO_ERROR_AMIGABLE;
            $assistant_message->estado = 'error';
            $assistant_message->error_mensaje = mb_substr('no se pudo encolar el job de respuesta: ' . $e->getMessage(), 0, 5000);
            $assistant_message->save();

            throw $e;
        }

        if ($inferir_titulo && $texto !== '') {

            /* El título es cosmético: si no se puede encolar, no voltea un mensaje ya despachado. */
            try {

                dispatch(new InferirTituloConversacionIaJob($conversation->id, $texto));

            } catch (\Throwable $e) {

                Log::warning('AdminSync\AsistenteController: no se pudo encolar la inferencia del título', [
                    'ai_conversation_id' => $conversation->id,
                    'message'            => $e->getMessage(),
                ]);
            }
        }

        return $this->respuesta_del_turno($assistant_message);
    }

    /**
     * A un contestador automático no se le contesta: el assistant queda 'listo' con la nota para el panel y la marca,
     * y al admin se le responde como a una conversación que se sigue desde el sistema (409), que lee como «no mandar
     * nada». Lo usan el corte por tope y el corte por acceso del empleado.
     *
     * @param  \App\Models\AiMessage  $assistant_message  La respuesta del turno.
     * @return JsonResponse
     */
    private function callar_respuesta_automatica(AiMessage $assistant_message): JsonResponse
    {
        $assistant_message->contenido = RespuestaAutomaticaIaHelper::NOTA;
        $assistant_message->estado = 'listo';
        // Un turno ya cortado conserva su marca: con otra volvería a ser visible para el agente.
        if ((string) $assistant_message->error_mensaje !== AccesoDelEmpleadoAlAgenteHelper::MARCA) {
            $assistant_message->error_mensaje = RespuestaAutomaticaIaHelper::MARCA;
        }
        $assistant_message->save();

        Log::info('AdminSync\AsistenteController: no se contestó a una respuesta automática.', [
            'ai_conversation_id' => $assistant_message->ai_conversation_id,
            'ai_message_id'      => $assistant_message->id,
        ]);

        return $this->conversacion_solo_sistema();
    }

    /**
     * Crea los dos mensajes del turno (el de la persona y el del asistente).
     *
     * @param  \App\Models\User  $dueno
     * @param  \App\Models\AiConversation  $conversation
     * @param  string|null  $whatsapp_message_id
     * @param  string  $texto
     * @param  string  $tipo
     * @param  array  $imagenes
     * @param  array|null  $corte  Lo que devolvió AccesoDelEmpleadoAlAgenteHelper::corte(); con corte el assistant
     *                             nace 'listo' con el texto fijo y los dos mensajes llevan la marca.
     * @return array  [conversación, assistant, si hay que inferir el título]
     */
    private function guardar_turno(User $dueno, AiConversation $conversation, ?string $whatsapp_message_id, string $texto, string $tipo, array $imagenes, ?array $corte = null): array
    {
        /*
         * Mismo criterio que AiConversationController::send_message(): el título se infiere solo
         * en el primer mensaje del dueño de una conversación sin título, y se decide ANTES de
         * crear los mensajes para no contarse a sí mismo.
         */
        $inferir_titulo = is_null($conversation->titulo)
            && !AiMessage::where('ai_conversation_id', $conversation->id)
                ->where('rol', 'user')
                ->exists();

        $user_message = AiMessage::create([
            'ai_conversation_id'  => $conversation->id,
            'rol'                 => 'user',
            /*
             * Una foto sin epígrafe deja el contenido vacío, no un texto inventado. Lo que hace que
             * ese mensaje igual llegue al modelo es que AsistenteIaService::build_messages_payload()
             * incluye los mensajes que tienen fotos aunque no tengan texto.
             */
            'contenido'           => $texto,
            'estado'              => 'listo',
            'canal'               => AiMessage::CANAL_WHATSAPP,
            'tipo'                => $tipo,
            'whatsapp_message_id' => $whatsapp_message_id,
            'error_mensaje'       => $corte ? AccesoDelEmpleadoAlAgenteHelper::MARCA : null,
        ]);

        if (count($imagenes)) {

            /* Después de crear el mensaje: la ruta de la foto lleva su id. */
            AsistenteImagenHelper::guardar($user_message, $imagenes, (int) $dueno->id);
        }

        $assistant_message = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => $corte ? 'listo' : 'pendiente',
            'contenido'            => $corte ? $corte['texto'] : null,
            'error_mensaje'        => $corte ? AccesoDelEmpleadoAlAgenteHelper::MARCA : null,
            'canal'                => AiMessage::CANAL_WHATSAPP,
            /* El mismo wamid en las dos filas del turno: es lo que hace idempotente el reintento. */
            'whatsapp_message_id'  => $whatsapp_message_id,
            /*
             * Siempre con las herramientas de carga. En la pantalla el flag existe porque una
             * pestaña vieja no sabe pintar tarjetas; acá el canal es nuevo entero y la
             * confirmación es por texto (confirmar_carga_pendiente), así que no hay ningún
             * consumidor viejo al que dejarle una tarjeta que no pueda resolver.
             */
            'acciones_habilitadas' => true,
        ]);

        $conversation->last_message_at = now();
        $conversation->save();

        return [$conversation, $assistant_message, $inferir_titulo];
    }

    /**
     * ¿Es la respuesta a un contestador automático, la que no se entrega? Lleva la marca propia o, si además el
     * turno estaba cortado, la marca del corte con la nota como contenido.
     *
     * @param  \App\Models\AiMessage  $message  El assistant del turno.
     * @return bool
     */
    private function es_respuesta_automatica_callada(AiMessage $message): bool
    {
        if ((string) $message->error_mensaje === RespuestaAutomaticaIaHelper::MARCA) {
            return true;
        }

        return (string) $message->error_mensaje === AccesoDelEmpleadoAlAgenteHelper::MARCA
            && (string) $message->contenido === RespuestaAutomaticaIaHelper::NOTA;
    }

    /**
     * El 202 del contrato para un turno.
     *
     * `estado` viaja con el valor REAL del mensaje y no con el literal 'pendiente' del §7: en el
     * camino normal es 'pendiente' igual, pero en los dos caminos que contestan de una —el
     * reintento con el mismo wamid y el audio sin transcribir— decir 'pendiente' sobre un mensaje
     * que ya está 'listo' sería lo único de los dos que puede ser falso. El admin hace polling en
     * todos los casos, así que informar de más nunca lo rompe.
     *
     * @param  \App\Models\AiMessage  $assistant
     * @return JsonResponse
     */
    protected function respuesta_del_turno(AiMessage $assistant): JsonResponse
    {
        if ($assistant->conversation()->whereNotNull('sistema_exclusivo_at')->exists()) {
            return $this->conversacion_solo_sistema();
        }

        // AA8: el reintento del mismo wamid de una respuesta automática sigue sin contestarse.
        if ($this->es_respuesta_automatica_callada($assistant)) {
            return $this->conversacion_solo_sistema();
        }

        return response()->json([
            'ai_conversation_id' => (int) $assistant->ai_conversation_id,
            'ai_message_id'      => (int) $assistant->id,
            'estado'             => (string) $assistant->estado,
            /*
             * Misión asistente-aviso-escaneo-factura (16/10/2026), clave aditiva: esta versión
             * atiende avisos-pendientes y avisos/avisado. El admin la usa para levantar la pausa que
             * pone cuando avisos-pendientes le dio 404 (un cliente que se actualizó después). Un
             * admin viejo la ignora.
             */
            'admite_avisos'      => true,
        ], 202);
    }

    private function conversacion_solo_sistema(): JsonResponse
    {
        return response()->json([
            'code' => 'conversacion_solo_sistema',
            'message' => 'Esta conversación se sigue desde el sistema.',
        ], 409);
    }

    /**
     * El wamid del request, recortado, o null si no vino.
     *
     * @param  Request  $request
     * @return string|null
     */
    protected function wamid_del_request(Request $request)
    {
        $wamid = trim((string) $request->input('whatsapp_message_id'));

        return $wamid === '' ? null : mb_substr($wamid, 0, 128);
    }

    /**
     * El assistant del turno que ya atendió este wamid para este dueño, o null.
     *
     * Sin wamid no hay nada que deduplicar: el admin siempre lo manda, pero un llamador sin él
     * simplemente no tiene idempotencia (mejor eso que colapsar dos mensajes distintos en uno).
     *
     * @param  \App\Models\User  $dueno
     * @param  \App\Models\User  $persona  Quien escribió: el dueño o un empleado (misión asistente-empleados).
     * @param  string|null  $whatsapp_message_id
     * @return \App\Models\AiMessage|null
     */
    protected function mensaje_ya_recibido($dueno, $persona, $whatsapp_message_id)
    {
        if (is_null($whatsapp_message_id)) {

            return null;
        }

        return AiMessage::con_cortados()->where('ai_messages.whatsapp_message_id', $whatsapp_message_id)
                        ->where('ai_messages.rol', 'assistant')
                        ->whereIn('ai_messages.ai_conversation_id', function ($query) use ($dueno, $persona) {
                            $query->select('id')
                                    ->from('ai_conversations')
                                    ->where('user_id', $dueno->id)
                                    ->where('auth_user_id', $persona->id);
                        })
                        ->orderBy('ai_messages.id')
                        ->first();
    }

    /**
     * true si esto es un audio que llegó sin transcripción y no trae nada más con qué contestar.
     *
     * @param  string  $tipo
     * @param  string  $texto
     * @param  array  $imagenes
     * @return bool
     */
    protected function es_audio_sin_transcribir($tipo, $texto, array $imagenes)
    {
        if ($tipo !== 'audio' || count($imagenes)) {

            return false;
        }

        return $texto === '' || $texto === self::AUDIO_SIN_TRANSCRIPCION;
    }

    /**
     * GET admin-sync/asistente/mensajes/{id}
     *
     * El polling del admin. Devuelve el estado del assistant y, cuando está, su texto.
     *
     * 404 si el mensaje no existe, no es del dueño de esta instancia o no es de canal WhatsApp: el
     * admin no tiene por qué poder leer las conversaciones que el dueño tiene abiertas en la
     * pantalla del sistema.
     *
     * `adjuntos` (misión asistente-omnisciente, contrato §2): las imágenes que la respuesta lleva
     * colgadas, como `[{tipo, url, texto}]` —sin `articulo_id`, que el admin no necesita—. El admin
     * manda primero el texto y después una imagen por adjunto con `texto` de epígrafe. Siempre
     * lista: un admin viejo ignora la clave, y un admin nuevo con `[]` no manda ninguna imagen.
     *
     * @param  Request  $request
     * @param  int  $id
     * @return JsonResponse  200 · 401 · 403 · 404 · 409 sin dueño resuelto
     */
    public function mostrar_mensaje(Request $request, $id): JsonResponse
    {
        $rechazo = $this->rechazo_de_acceso($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $mensaje = $this->mensaje_de_whatsapp_del_dueno($id);

        if (is_null($mensaje)) {

            return response()->json(['message' => 'Mensaje no encontrado.'], 404);
        }

        // AA8: una respuesta automática sin contestar no se entrega, ni con reserva ni sin ella.
        if ($this->es_respuesta_automatica_callada($mensaje)) {

            return $this->estado_solo_sistema();
        }

        if ($request->header('X-Reservar-Entrega-Whatsapp') === '1') {
            $estado = DB::transaction(function () use ($mensaje) {
                $hilo = $mensaje->conversation()->lockForUpdate()->first();
                if (!$hilo) {
                    return response()->json(['message' => 'Mensaje no encontrado.'], 404);
                }
                if ($hilo->sistema_exclusivo_at !== null) {
                    return $this->estado_solo_sistema();
                }

                $actual = AiMessage::con_cortados()->whereKey($mensaje->id)->lockForUpdate()->firstOrFail();
                if ($actual->entrega_whatsapp_hasta && $actual->entrega_whatsapp_hasta->isFuture()) {
                    return response()->json(['estado' => 'pendiente', 'contenido' => null, 'adjuntos' => []], 200);
                }
                if ($actual->rol === 'assistant' && in_array($actual->estado, ['listo', 'error'], true)) {
                    $actual->entrega_whatsapp_token = (string) Str::uuid();
                    $actual->entrega_whatsapp_hasta = now()->addSeconds(self::SEGUNDOS_DE_RESERVA_WHATSAPP);
                    $actual->save();

                    return $this->estado_del_mensaje($actual, [
                        'entrega_reservada' => true,
                        'entrega_token' => $actual->entrega_whatsapp_token,
                    ]);
                }

                return $this->estado_del_mensaje($actual);
            });

            return $estado->header('Cache-Control', 'private, no-store');
        }

        if ($mensaje->conversation()->whereNotNull('sistema_exclusivo_at')->exists()) {
            return $this->estado_solo_sistema();
        }

        return $this->estado_del_mensaje($mensaje);
    }

    /**
     * POST admin-sync/asistente/reacciones  (JSON)
     *
     * La reacción del dueño (👍 / 👎 / 😡 …) a una respuesta de su asistente por WhatsApp, que el admin recibe en el
     * número de ComercioCity y reenvía acá (misión asistente-reacciones-wa, 22/11/2026). Cuerpo:
     * `whatsapp_message_id` (obligatorio: wamid reaccionado), `emoji` (obligatorio, '' = quitó la reacción),
     * `ai_message_id` (opcional) y `reaction_message_id` (opcional, sólo log). La lógica vive en
     * ReaccionDelAsistenteHelper; el controlador sólo valida el acceso y arma los datos.
     *
     * 🔴 Una reacción NO es un mensaje: no crea turno, no despacha al asistente. Contesta siempre 200 si el acceso
     * es válido y el cuerpo está bien, aunque la reacción no aplique (`aplicada: false` + `motivo`): el admin
     * no tiene que reintentar nada.
     *
     * @param  Request  $request
     * @return JsonResponse  200 · 401 sin clave · 403 sin extensión · 409 sin dueño resuelto · 422 cuerpo inválido
     */
    public function reaccion(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_de_acceso($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        // `emoji` con array_key_exists: el emoji vacío (quitó la reacción) llega como null por el middleware.
        $datos = [
            'whatsapp_message_id' => $request->input('whatsapp_message_id'),
            'ai_message_id'       => $request->input('ai_message_id'),
            'reaction_message_id' => $request->input('reaction_message_id'),
        ];

        if (array_key_exists('emoji', $request->all())) {
            $datos['emoji'] = $request->input('emoji');
        }

        $error = ReaccionDelAsistenteHelper::error_de_validacion($datos);

        if (!is_null($error)) {

            return response()->json(['message' => $error], 422);
        }

        return response()->json(ReaccionDelAsistenteHelper::aplicar(AsistenteCanalHelper::dueno(), $datos));
    }

    public function liberar_entrega(Request $request, $id): JsonResponse
    {
        $rechazo = $this->rechazo_de_acceso($request);
        if ($rechazo !== null) {
            return $rechazo;
        }

        $datos = $request->validate(['entrega_token' => 'required|uuid']);
        $mensaje = $this->mensaje_de_whatsapp_del_dueno($id);
        abort_unless($mensaje, 404);
        AiMessage::con_cortados()->whereKey($mensaje->id)->where('entrega_whatsapp_token', $datos['entrega_token'])
            ->update(['entrega_whatsapp_token' => null, 'entrega_whatsapp_hasta' => null]);

        return response()->json(['ok' => true]);
    }

    /**
     * El mensaje de WhatsApp del negocio del dueño con ese id, de cualquier persona del comercio.
     *
     * Misión asistente-empleados: ya no exige `auth_user_id = dueño`, así el admin puede hacer polling
     * y liberar la entrega del mensaje de un empleado. Sigue acotado al negocio (`user_id = dueño`).
     *
     * @param  mixed  $id
     * @return \App\Models\AiMessage|null
     */
    private function mensaje_de_whatsapp_del_dueno($id): ?AiMessage
    {
        $dueno = AsistenteCanalHelper::dueno();

        return AiMessage::con_cortados()->whereKey((int) $id)->where('canal', AiMessage::CANAL_WHATSAPP)
            ->whereHas('conversation', function ($consulta) use ($dueno) {
                $consulta->where('user_id', $dueno->id);
            })->first();
    }

    private function estado_solo_sistema(): JsonResponse
    {
        return response()->json(['estado' => 'solo_sistema', 'contenido' => null, 'adjuntos' => []], 200)
            ->header('Cache-Control', 'private, no-store');
    }

    private function estado_del_mensaje(AiMessage $mensaje, array $entrega = []): JsonResponse
    {
        return response()->json([
            'estado'             => (string) $mensaje->estado,
            'contenido'          => is_null($mensaje->contenido) ? null : (string) $mensaje->contenido,
            'error_mensaje'      => is_null($mensaje->error_mensaje) ? null : (string) $mensaje->error_mensaje,
            'ai_conversation_id' => (int) $mensaje->ai_conversation_id,
            'adjuntos'           => AdjuntosIaHelper::para_el_admin($mensaje->adjuntos),
        ] + $entrega, 200)->header('Cache-Control', 'private, no-store');
    }

    /**
     * GET admin-sync/asistente/informes-pendientes
     *
     * Los informes del mostrador listos de los últimos DIAS_DE_INFORMES_PENDIENTES días que
     * todavía no se le avisaron al dueño, del más viejo al más nuevo. Cada uno viaja con su link ya
     * emitido (§3.7) y con el id de SU conversación: el admin arma un solo mensaje de WhatsApp con
     * el título, el resumen y el link de cada uno.
     *
     * 🔴 `ai_conversation_id` es lo que hace que preguntar sobre el informe funcione, que es un
     * pedido textual de Lucas ("que pueda abrirlos desde el celular y también les pueda hacer
     * preguntas acerca de esos informes"). El admin guarda ese id contra el wamid del mensaje que
     * manda; cuando el dueño contesta "¿por qué bajó la caja?", la cita lo resuelve y el mensaje
     * entra en la conversación DEL INFORME — la única que tiene el informe entero como `contexto`
     * de fondo. Sin esto, el asistente contestaba sin saber de qué informe le hablaban.
     *
     * 🔴 `url` puede venir en null, y eso es correcto, no un bug: significa que esta instancia no
     * tiene cargada la SPA_URL del cliente y el admin tiene que mandar el resumen SIN link. Un link
     * armado con `app.url` (que es la URL de la API) daría 404 en el teléfono del dueño.
     *
     * La ventana se mide por `generado_at` y no por `fecha`: `fecha` es el día del que HABLA el
     * informe (para 'dia' y 'tienda' es ayer), y lo que hay que avisar es lo que se escribió.
     *
     * @param  Request  $request
     * @return JsonResponse  200 {informes:[{id, tipo, titulo, resumen, url, token, ai_conversation_id}]} · 401 · 403 · 409
     */
    public function informes_pendientes(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_de_acceso($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $dueno = AsistenteCanalHelper::dueno();

        /*
         * Misión asistente-diario-20261220 (Y3): el dueño puede cortar los informes diarios por WhatsApp («No me mandes más…»). Con la
         * preferencia apagada no se lista nada ni se crean conversaciones: el admin ya trata la lista vacía como «sin informes». Con
         * `desde` (se sella al volver a prender) no salen de golpe los atrasados de los últimos días.
         */
        $preferencia = AvisosDelDuenoIaHelper::informes_por_whatsapp($dueno);

        if (!$preferencia['activo']) {

            return response()->json(['informes' => []], 200);
        }

        $desde = now()->startOfDay()->subDays(self::DIAS_DE_INFORMES_PENDIENTES - 1);

        if (!is_null($preferencia['desde']) && $preferencia['desde']->gt($desde)) {

            $desde = $preferencia['desde'];
        }

        $reportes = MostradorReporte::where('user_id', $dueno->id)
                                    ->listos()
                                    ->whereNull('avisado_at')
                                    ->where('generado_at', '>=', $desde)
                                    /* Del más viejo al más nuevo: el que más esperó sale primero. */
                                    ->orderBy('generado_at')
                                    ->orderBy('id')
                                    ->get();

        $informes = [];

        foreach ($reportes as $reporte) {

            $conversacion = MostradorHelper::asegurar_conversacion($reporte, (int) $dueno->id, (int) $dueno->id);

            /*
             * El acceso viaja con las DOS claves. `url` es el link ya armado, que solo existe si
             * esta instancia tiene `SPA_URL`; `token` va siempre, y es con lo que el admin arma el
             * link desde su lado con `client_apis.spa_url`. Hoy ningún cliente tiene `SPA_URL`
             * cargada (no la escribe ningún seeder ni instalador), así que el camino que de verdad
             * se usa es el del token: si acá se mandara solo la URL, el informe saldría sin link
             * para todos.
             */
            $acceso = MostradorAccesoHelper::emitir($reporte);

            $informes[] = [
                'id'                 => (int) $reporte->id,
                'tipo'               => (string) $reporte->tipo,
                'titulo'             => (string) $reporte->titulo,
                'resumen'            => (string) $reporte->resumen,
                'url'                => $acceso['url'],
                'token'              => $acceso['token'],
                'ai_conversation_id' => (int) $conversacion['model']->id,
            ];
        }

        return response()->json(['informes' => $informes], 200);
    }

    /**
     * POST admin-sync/asistente/informes/{id}/avisado
     *
     * Sella el informe como avisado.
     *
     * 🔴 SON DOS PASOS A PROPÓSITO. El admin lo llama SOLO después de que el WhatsApp salió: si el
     * envío falla (ventana de 24 h cerrada, plantilla no aprobada, Kapso caído), el informe queda
     * sin marcar y el aviso vuelve a salir mientras siga adentro de la ventana de
     * DIAS_DE_INFORMES_PENDIENTES. Marcar al pedir los informes dejaría al dueño sin su informe y
     * sin forma de recuperarlo.
     *
     * Idempotente: un segundo aviso sobre el mismo informe no pisa la marca original.
     *
     * @param  Request  $request
     * @param  int  $id
     * @return JsonResponse  200 {ok:true} · 401 · 403 · 404 · 409 sin dueño resuelto
     */
    public function informe_avisado(Request $request, $id): JsonResponse
    {
        $rechazo = $this->rechazo_de_acceso($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $dueno = AsistenteCanalHelper::dueno();

        $reporte = MostradorReporte::where('user_id', $dueno->id)
                                    ->where('id', (int) $id)
                                    ->first();

        if (is_null($reporte)) {

            return response()->json(['message' => 'Informe no encontrado.'], 404);
        }

        if (is_null($reporte->avisado_at)) {

            $reporte->avisado_at = now();
            $reporte->save();
        }

        return response()->json(['ok' => true], 200);
    }

    /**
     * GET admin-sync/asistente/avisos-pendientes  (query opcional `spa_url`)
     *
     * Los avisos que el asistente le tiene que mandar al dueño por WhatsApp porque terminó algo que
     * corría en segundo plano —hoy, el escaneo de una factura que mandó por WhatsApp—, del más viejo
     * al más nuevo (misión asistente-aviso-escaneo-factura, 16/10/2026). Mismo molde que
     * informes-pendientes: el admin consulta, manda el WhatsApp y recién después marca con
     * avisos/avisado. La lista y los textos los arma AvisosDelAsistenteHelper::pendientes().
     *
     * `texto` viaja SIN el link: lo agrega el admin al mandar (`url`, o su `client_apis.spa_url` +
     * `ruta` si `url` vino en null).
     *
     * @param  Request  $request
     * @return JsonResponse  200 {avisos:[{id, tipo, ai_conversation_id, texto, ruta, url}]} · 401 · 403 · 409
     */
    public function avisos_pendientes(Request $request): JsonResponse
    {
        $solo_soporte = $request->boolean('solo_importaciones_de_soporte');
        $rechazo = $this->rechazo_de_acceso($request, !$solo_soporte);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $dueno = AsistenteCanalHelper::dueno();
        $tickets_soporte = null;
        if ($solo_soporte) {
            $datos = $request->validate([
                'support_ticket_ids' => 'required|array|min:1|max:100',
                'support_ticket_ids.*' => 'required|integer|min:1',
            ]);
            $tickets_soporte = $datos['support_ticket_ids'];
        }

        return response()->json([
            'avisos' => AvisosDelAsistenteHelper::pendientes($dueno, $request->query('spa_url'), $tickets_soporte),
        ], 200);
    }

    /**
     * POST admin-sync/asistente/avisos/avisado  body {id, url?, whatsapp_message_id?}
     *
     * Sella el aviso como mandado y lo deja en su conversación como un mensaje del asistente (ver
     * AvisosDelAsistenteHelper::marcar_avisado). Igual que informes/{id}/avisado, el admin lo llama
     * SOLO después de que el WhatsApp salió: si el envío falla, el aviso sigue pendiente.
     *
     * Idempotente: una segunda llamada no pisa la marca ni duplica el mensaje.
     *
     * @param  Request  $request
     * @return JsonResponse  200 {ok:true} · 401 · 403 · 404 id desconocido o de otro dueño · 409
     */
    public function aviso_avisado(Request $request): JsonResponse
    {
        $solo_soporte = $request->boolean('solo_importaciones_de_soporte');
        $rechazo = $this->rechazo_de_acceso($request, !$solo_soporte);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $dueno = AsistenteCanalHelper::dueno();

        $encontrado = AvisosDelAsistenteHelper::marcar_avisado(
            $dueno,
            $request->input('id'),
            $request->input('url'),
            $request->input('whatsapp_message_id'),
            $solo_soporte
        );

        if (!$encontrado) {

            return response()->json(['message' => 'Aviso no encontrado.'], 404);
        }

        return response()->json(['ok' => true], 200);
    }

    /**
     * GET admin-sync/asistente/recordatorios-pendientes  (query `plantilla=1|0`)
     *
     * Los recordatorios de la Agenda que vencieron y todavía no salieron (misión
     * recordatorios-whatsapp, 16/10/2026): «recordame el viernes a las 10 que…», consultado por el
     * admin cada 5 minutos. Mismo molde que avisos-pendientes: el admin consulta, manda el WhatsApp
     * por el número del asistente y recién después marca con recordatorios/avisado. La lista y los
     * textos los arma RecordatoriosDelAsistenteHelper::pendientes().
     *
     * 🔴 LA CONSULTA ES EL ANUNCIO. Antes de contestar se guarda, por dueño y por dos horas, que el
     * admin consulta y si tiene la plantilla de Meta (`plantilla=1`): es lo único que habilita al
     * asistente a prometerle al dueño que el recordatorio le va a llegar. Un admin viejo nunca pega
     * acá, y entonces no se promete nada.
     *
     * @param  Request  $request
     * @return JsonResponse  200 {recordatorios:[{id, tarea_id, fecha, hora, detalle, texto, ai_conversation_id, ruta}]} · 401 · 403 · 409
     */
    public function recordatorios_pendientes(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_de_acceso($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $dueno = AsistenteCanalHelper::dueno();

        RecordatoriosDelAsistenteHelper::anunciar((int) $dueno->id, $request->query('plantilla'));

        return response()->json([
            'recordatorios' => RecordatoriosDelAsistenteHelper::pendientes($dueno),
        ], 200);
    }

    /**
     * POST admin-sync/asistente/recordatorios/avisado  body {id, whatsapp_message_id?, via?}
     *
     * Sella el recordatorio de ese día como mandado y lo deja en la conversación de WhatsApp del
     * dueño como un mensaje del asistente (ver RecordatoriosDelAsistenteHelper::marcar_avisado). El
     * `id` viaja en el BODY y no en la ruta: lleva `:`. Igual que avisos/avisado, el admin lo llama
     * SOLO después de que el WhatsApp salió.
     *
     * Idempotente: una segunda llamada no pisa la marca ni duplica el mensaje.
     *
     * @param  Request  $request
     * @return JsonResponse  200 {ok:true} · 401 · 403 · 404 id desconocido, mal formado o de otro dueño · 409
     */
    public function recordatorio_avisado(Request $request): JsonResponse
    {
        $rechazo = $this->rechazo_de_acceso($request);

        if (!is_null($rechazo)) {

            return $rechazo;
        }

        $dueno = AsistenteCanalHelper::dueno();

        $encontrado = RecordatoriosDelAsistenteHelper::marcar_avisado(
            $dueno,
            $request->input('id'),
            $request->input('whatsapp_message_id'),
            /* Enmienda 1 de agente-tareas-programadas: «texto» | «plantilla», opcional (el admin viejo no lo manda). */
            $request->input('via')
        );

        if (!$encontrado) {

            return response()->json(['message' => 'Recordatorio no encontrado.'], 404);
        }

        return response()->json(['ok' => true], 200);
    }

    /**
     * La clave y el gate, en un solo lugar: devuelve la respuesta de rechazo o null si puede pasar.
     *
     * El orden importa. Primero la CLAVE (401): sin ella no se le contesta nada a nadie, ni
     * siquiera si existe el dueño. Después el dueño y por último la extensión (403), para
     * que el admin pueda distinguir "este cliente no tiene el módulo" de "no pude resolver a quién
     * le estás hablando" y avisar distinto.
     *
     * 🔴 El dueño no resuelto da **409, no 404**, y la diferencia importa de verdad. Para el admin,
     * un 404 en estas rutas significa una sola cosa: "este cliente todavía no tiene el endpoint",
     * o sea que está en una versión vieja — y con eso le dice al dueño que su sistema no tiene la
     * función y deja de reintentar. Pero un cliente **ya actualizado** puede no poder decidir el
     * dueño si está en una base compartida sin `app.USER_ID` en su `.env`, que es una configuración
     * real de producción. Con 404 se le estaría diciendo a ese dueño que actualice un sistema que
     * ya está actualizado, y el problema verdadero —una variable sin cargar— no lo vería nadie.
     * Lo encontró el revisor de merge del 16/9/2026.
     *
     * @param  Request  $request
     * @return JsonResponse|null
     */
    protected function rechazo_de_acceso(Request $request, bool $requiere_extension = true)
    {
        if (!$this->clave_valida($request)) {

            return response()->json(['error' => 'unauthorized'], 401);
        }

        $dueno = AsistenteCanalHelper::dueno();

        if (is_null($dueno)) {

            return response()->json([
                'message' => 'No se pudo resolver el dueño de esta instancia. '
                           . 'Si la base la comparten varios comercios, falta USER_ID en el .env de este frente.',
            ], 409);
        }

        if ($requiere_extension && !AsistenteCanalHelper::tiene_extension($dueno)) {

            return response()->json([
                'message' => 'No tenés acceso a esta funcionalidad. Extensión requerida: ' . AsistenteCanalHelper::EXTENSION,
            ], 403);
        }

        return null;
    }

    /**
     * Compara el header `X-Admin-Api-Key` contra `services.admin_api.api_key`, SIN mirar
     * `require_api_key`. Ver el 🔴 del docblock de la clase: este canal escribe plata.
     *
     * Una clave no configurada de este lado es un 401, no un pase libre.
     *
     * @param  Request  $request
     * @return bool
     */
    protected function clave_valida(Request $request)
    {
        $recibida = (string) $request->header('X-Admin-Api-Key');
        $esperada = (string) config('services.admin_api.api_key');

        if ($esperada === '' || $recibida === '') {

            return false;
        }

        return hash_equals($esperada, $recibida);
    }

    /**
     * Las fotos del request, siempre como lista (el admin puede mandar una sola sin corchetes).
     *
     * @param  Request  $request
     * @return array  UploadedFile[]
     */
    protected function imagenes_del_request(Request $request)
    {
        /* El mismo camino que la app de IA (misión app-ia-y-memoria): ver AsistenteImagenHelper::del_request(). */
        return AsistenteImagenHelper::del_request($request);
    }
}
