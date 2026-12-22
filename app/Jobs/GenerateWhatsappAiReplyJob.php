<?php

namespace App\Jobs;

use App\Http\Controllers\Helpers\AgentesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\AvisoDeSaldoAgotadoIaHelper;
use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Http\Controllers\Helpers\WhatsappContactoSinVentaHelper;
use App\Http\Controllers\Helpers\WhatsappErrorEventHelper;
use App\Http\Controllers\Helpers\WhatsappSaldoAgotadoHelper;
use App\Http\Controllers\Helpers\WhatsappTurnCatalogHelper;
use App\Models\Article;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use App\Services\WhatsappAiAutoSendScheduler;
use App\Services\WhatsappBotAiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Genera la respuesta del agente de WhatsApp después de la demora configurada, y solo si
 * mientras tanto el cliente no siguió escribiendo (debounce por token, ver
 * `WhatsappAgentScheduler`).
 *
 * Hasta esta misión esto corría inline adentro del request del webhook de Kapso: la llamada
 * a Anthropic (y antes el RAG, que en MySQL carga todos los artículos en memoria) se comía
 * varios segundos del pedido HTTP que Kapso espera contestado. Ahora vive acá.
 */
class GenerateWhatsappAiReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Tope de caracteres del texto para que la respuesta pueda viajar como epígrafe de la
     * imagen (D20).
     *
     * Meta corta el `caption` de una imagen en 1024 caracteres, y no lo trunca: rechaza el
     * mensaje entero. Los 1000 dejan margen y se miden sobre el texto YA limpio de marcador,
     * que es exactamente lo que viaja como epígrafe. Arriba de ese tope la respuesta sale como
     * texto plano y sin foto: perder la foto es muchísimo más barato que perder la respuesta.
     */
    private const PHOTO_CAPTION_LIMIT = 1000;

    /**
     * @var int ID del chat al que hay que responder.
     */
    private $chat_id;

    /**
     * @var int Token de debounce; tiene que seguir siendo el vigente al ejecutarse.
     */
    private $schedule_token;

    /**
     * @param int $chat_id
     * @param int $schedule_token
     */
    public function __construct(int $chat_id, int $schedule_token)
    {
        $this->chat_id = $chat_id;
        $this->schedule_token = $schedule_token;
    }

    /**
     * Genera la respuesta si el token sigue vigente y todavía hay algo sin contestar.
     *
     * @param WhatsappAgentScheduler $scheduler Inyectado por el container.
     *
     * @return void
     */
    public function handle(WhatsappAgentScheduler $scheduler): void
    {
        try {
            // ESTO ES LA AGRUPACIÓN: de los tres jobs que despacharon los tres mensajes
            // seguidos del cliente, solo el último trae el token vigente. Los dos primeros
            // se auto-descartan acá sin gastar una llamada a Anthropic.
            if (! $scheduler->is_token_current($this->chat_id, $this->schedule_token)) {
                Log::channel('daily')->debug('GenerateWhatsappAiReplyJob: omitido (token de debounce obsoleto).', [
                    'chat_id'        => $this->chat_id,
                    'schedule_token' => $this->schedule_token,
                ]);

                return;
            }

            $chat = WhatsappChat::find($this->chat_id);
            if (is_null($chat)) {
                Log::channel('daily')->warning('GenerateWhatsappAiReplyJob: chat no encontrado.', [
                    'chat_id' => $this->chat_id,
                ]);

                return;
            }

            // Misión agentes-ia-extension-unica (22/10/2026): el bot de WhatsApp es de `agentes_ia`. Se revalida
            // con el dueño del chat (no con Auth) y se sale en silencio si ya no la tiene.
            if (! AgentesIaHelper::tiene_el_comercio_de($chat->user_id)) {
                return;
            }

            $config = $chat->bot_config();
            if (is_null($config)) {
                Log::channel('daily')->warning('GenerateWhatsappAiReplyJob: sin configuración de WhatsApp para la empresa.', [
                    'chat_id' => $this->chat_id,
                    'user_id' => $chat->user_id,
                ]);

                return;
            }

            // Se vuelve a chequear porque durante la espera pudieron apagar el bot de la
            // empresa o la IA de este chat puntual.
            if (! $chat->can_generate_ai($config)) {
                Log::channel('daily')->debug('GenerateWhatsappAiReplyJob: omitido (bot inactivo o IA apagada en el chat).', [
                    'chat_id' => $this->chat_id,
                ]);

                return;
            }

            // Guard de la ventana de 24 h de Meta: con una demora configurada larga (o con la
            // cola atrasada) la ventana se pudo cerrar entre el mensaje entrante y este job.
            // Mandar texto libre fuera de ventana falla en Meta, así que ni se genera.
            if (! $chat->is_within_service_window()) {
                Log::channel('daily')->warning('GenerateWhatsappAiReplyJob: omitido (ventana de 24 h cerrada).', [
                    'chat_id'         => $this->chat_id,
                    'last_inbound_at' => (string) $chat->last_inbound_at,
                ]);

                return;
            }

            if (! $this->has_unanswered_inbound($chat)) {
                Log::channel('daily')->debug('GenerateWhatsappAiReplyJob: omitido (no hay mensajes del cliente sin responder).', [
                    'chat_id' => $this->chat_id,
                ]);

                return;
            }

            // 🔴 J7 (asistente-diario-20261209): si una persona del comercio contestó este chat en los últimos 10 minutos, el agente
            // se calla: sin llamar al modelo y sin dejar borrador. Ferre Total (chat 120): el vendedor atendía desde el celular y el agente
            // contestaba encima. El eco del celular sólo cancelaba el job en curso; el próximo mensaje del cliente reagendaba al agente.
            if (WhatsappChatHelper::una_persona_atendio_hace_poco($chat)) {
                Log::channel('daily')->debug('GenerateWhatsappAiReplyJob: omitido (una persona del comercio está atendiendo).', [
                    'chat_id' => $this->chat_id,
                ]);

                return;
            }

            // 🔴 L6 (asistente-diario-20261211): si el teléfono del chat es el de un PROVEEDOR del comercio («Mañana andamos por la zona avisame si
            // necesitan algo»), no es un cliente: sin llamar al modelo se deja una respuesta neutra y el chat queda como consulta para el comercio.
            // Una vez: si ya se le contestó (o el chat ya está en consulta) el agente se calla.
            $proveedor = WhatsappContactoSinVentaHelper::proveedor_del_chat($chat);

            // R12 (asistente-diario-20261215-b): quien le dice al comercio «ya te lo cotizo» es un proveedor aunque no esté cargado como tal (Ferre Total,
            // chat 126). Se lo trata igual que a uno de L6, con otra nota para que el comercio sepa que falta cargarlo.
            // Si el mismo mensaje además pide como un cliente (precio, pedido, «quiero»…), se lo atiende normal.
            $cotiza_sin_estar_cargado = is_null($proveedor) && WhatsappContactoSinVentaHelper::cotiza_al_comercio($chat) && ! WhatsappContactoSinVentaHelper::pide_como_un_cliente($chat);

            // AA6 (asistente-diario-20261222): el comercio le pidió la lista de precios desde el celular y ahora contesta: es un proveedor.
            // Sin la exclusión de `pide_como_un_cliente`: la contestación habla de «precios» y esa palabra la daría por cliente.
            if (is_null($proveedor) && ! $cotiza_sin_estar_cargado && WhatsappContactoSinVentaHelper::el_comercio_le_pidio_precios($chat)) {
                $cotiza_sin_estar_cargado = true;
            }

            if (! is_null($proveedor) || $cotiza_sin_estar_cargado) {
                if (! WhatsappContactoSinVentaHelper::ya_se_le_contesto_al_proveedor($chat)) {
                    $this->responder_sin_modelo(
                        $config,
                        WhatsappContactoSinVentaHelper::RESPUESTA_A_PROVEEDOR,
                        is_null($proveedor) ? WhatsappContactoSinVentaHelper::NOTA_DE_PROVEEDOR_NO_CARGADO : WhatsappContactoSinVentaHelper::nota_del_proveedor($proveedor)
                    );

                    return;
                }

                // R1: un proveedor ya atendido que después pide productos o precios recibe respuesta normal; si sólo insiste, sigue callado.
                if (! WhatsappContactoSinVentaHelper::pide_como_un_cliente($chat)) {
                    return;
                }
            }

            // 🔴 L7: si el agente ya se despidió y el cliente sólo contesta otra cortesía («Igualmente», «Perfecto, muchas gracias»), no se vuelve a contestar.
            if (WhatsappContactoSinVentaHelper::solo_hay_cortesia_tras_una_despedida($chat)) {
                Log::channel('daily')->debug('GenerateWhatsappAiReplyJob: omitido (el cliente sólo cierra con una cortesía después de la despedida del agente).', [
                    'chat_id' => $this->chat_id,
                ]);

                return;
            }

            // 🔴 SI YA HAY UNA PENDIENTE, EL AGENTE NO SE METE (misión sugerencia-ia-como-borrador,
            // bug encontrado por el chequeo independiente, 29/9/2026). Toda `a_confirmar` que sea
            // ANTERIOR al último entrante ya la borró `WhatsappAgentScheduler::schedule_after_inbound()`
            // al programar este mismo job (discard corre al PROGRAMAR, no al ejecutar). Así que si
            // cuando el job por fin corre sigue habiendo una `a_confirmar`, es porque una persona la
            // creó DESPUÉS de ese entrante —apretó "Sugerir respuesta", o cualquier otro camino
            // humano que persista un borrador— mientras el job esperaba su demora. Hay alguien
            // interviniendo el chat en este momento, y el agente automático no puede pisarle el
            // borrador ni, peor, mandar una respuesta que nadie aprobó por encima suyo.
            //
            // Va ACÁ, antes de gastar una llamada a Anthropic, y de nuevo más abajo justo antes de
            // `store_pending_ai_message()`: la sugerencia se puede crear durante los segundos que
            // dura la llamada a la IA, después de este primer chequeo.
            //
            // No rompe el reintento de un envío fallido (`WhatsappChatHelper::mark_ai_message_send_failed()`
            // deja la fila en 'a_confirmar' con `delivery_status = 'fallido'`): ese mensaje fallado
            // es justamente una `a_confirmar` que YA EXISTÍA antes de cualquier entrante nuevo, así
            // que si el cliente vuelve a escribir, `schedule_after_inbound()` la descarta al
            // programar el job siguiente, igual que a cualquier otra pendiente vieja — nunca llega
            // a convivir con un job que la vea todavía viva.
            if ($chat->is_esperando_aprobacion()) {
                Log::channel('daily')->info('GenerateWhatsappAiReplyJob: omitido (ya hay una respuesta a_confirmar esperando aprobación: alguien está interviniendo el chat).', [
                    'chat_id' => $this->chat_id,
                ]);

                return;
            }

            // Saldo de IA del mes agotado: no se llama al modelo ni se crea borrador; el chat queda como consulta
            // para atención humana y se avisa al dueño una vez por mes (misión whatsapp-corte-saldo-agotado).
            if (WhatsappSaldoAgotadoHelper::corta($chat, $config)) {
                Log::channel('daily')->info('GenerateWhatsappAiReplyJob: omitido (saldo de IA del mes agotado: el chat queda para atención humana).', [
                    'chat_id' => $this->chat_id,
                ]);
                WhatsappSaldoAgotadoHelper::dejar_para_atencion_humana((int) $this->chat_id, (int) $this->schedule_token);
                AvisoDeSaldoAgotadoIaHelper::registrar((int) $chat->user_id);

                return;
            }

            // 🔴 RECIÉN ACÁ EL AGENTE ESTÁ POR ARMAR LA RESPUESTA: pasaron todos los guards de arriba, así que se anuncia
            // «generando» a la viñeta de la conversación. Antes no se anuncia nada: un worker que todavía no empezó
            // (o que se va a abstener) no puede mostrar un spinner.
            //
            // El UPDATE compara el token, o sea que si el cliente escribió de nuevo entre el chequeo del principio y
            // esta línea (token viejo) no se marca nada y se corta sin gastar la llamada al modelo. Si no se pudo
            // marcar pero el token SIGUE vigente (instalación a mitad de migración, job encolado antes del
            // despliegue), se genera igual y simplemente no hay viñeta: la respuesta nunca depende del progreso.
            $marcado = WhatsappChat::marcar_progreso_ia($this->chat_id, WhatsappChat::PROGRESS_GENERANDO, now(), $this->schedule_token);
            if (! $marcado && ! $scheduler->is_token_current($this->chat_id, $this->schedule_token)) {
                return;
            }

            // 🔴 Re-chequeo entre la escritura de «generando» y el aviso/la llamada al modelo: una persona pudo
            // contestar en ese hueco. Si ya no hay nada sin responder se sale SIN anunciar la generación; el
            // `finally` apaga el estado recién escrito y avisa que la viñeta se fue. (`has_unanswered_inbound`
            // consulta la base, no el `$chat` cargado al arrancar.)
            if (! $this->has_unanswered_inbound($chat)) {
                Log::channel('daily')->debug('GenerateWhatsappAiReplyJob: omitido (alguien respondió justo antes de generar).', [
                    'chat_id' => $this->chat_id,
                ]);

                return;
            }

            if ($marcado) {
                $scheduler->publicar_progreso($this->chat_id);
            }

            // Se pide la variante con foto porque este es el ÚNICO consumidor que puede hacer
            // algo con el código de barras marcado. El texto que devuelve ya viene sin el
            // marcador: el recorte lo hace el service, que es el único que produce el texto, y
            // así ningún otro consumidor (hoy `suggest()`, mañana lo que aparezca) puede
            // filtrarlo.
            $proceso = $chat->is_test ? 'whatsapp_simulacion_prueba' : 'whatsapp_respuesta';
            $respuesta = (new WhatsappBotAiService())->generate_response_with_photo($chat, $config, $proceso);
            $texto     = $respuesta['body'];

            // El corte es contra la respuesta ENTERA, cuerpo y marcador: si el modelo contestó
            // solamente `[FOTO:123]`, el cuerpo limpio queda vacío pero la respuesta no lo
            // estaba, y esa sí hay que seguir procesándola (más abajo se ve si el producto se
            // pudo resolver). Mirando solo `$texto` se descartaría acá una respuesta con foto
            // válida.
            if ($texto === '' && $respuesta['bar_code'] === '') {
                // Mismo comportamiento que tenía el controller: si la IA no devolvió nada
                // (error HTTP, sin API key, historial vacío) no se manda ni se persiste nada.
                Log::channel('daily')->warning('GenerateWhatsappAiReplyJob: respuesta IA vacía, no se persiste nada.', [
                    'chat_id' => $this->chat_id,
                ]);

                // Errores de WhatsApp (misión errores-whatsapp-resumen): sólo las fallas técnicas. `sin_historial`, `sin_texto` y
                // `solo_foto` no lo son (es criterio del modelo o no había nada que contestar) y quedan sólo en el log.
                $motivo_vacio = isset($respuesta['motivo']) ? (string) $respuesta['motivo'] : '';
                if (in_array($motivo_vacio, ['error_api', 'excepcion', 'sin_configurar'], true)) {
                    WhatsappErrorEventHelper::registrar([
                        'chat_id' => $this->chat_id,
                        'type'    => WhatsappErrorEventHelper::TIPO_AGENTE_FALLO,
                        'message' => 'El agente no pudo generar la respuesta',
                        'context' => ['motivo' => $motivo_vacio, 'job' => 'generar'],
                    ]);
                }

                return;
            }

            // 🔴 Re-chequeo del token DESPUÉS de la llamada a Anthropic, y no es opcional: la
            // API tarda segundos y el cliente puede haber mandado otro mensaje mientras tanto.
            // Si pasó eso, esta respuesta ya está desactualizada — se tira y el job del token
            // nuevo va a generar una que sí contemple todo lo que escribió.
            if (! $scheduler->is_token_current($this->chat_id, $this->schedule_token)) {
                Log::channel('daily')->info('GenerateWhatsappAiReplyJob: respuesta descartada (llegaron mensajes nuevos mientras respondía la IA).', [
                    'chat_id'        => $this->chat_id,
                    'schedule_token' => $this->schedule_token,
                ]);

                return;
            }

            // La foto del producto se resuelve ACÁ ABAJO y no apenas llega la respuesta, aunque
            // el código de barras ya estuviera en la mano: entre las dos posiciones está el
            // re-chequeo del token, que descarta la respuesta entera si el cliente siguió
            // escribiendo. Resolviéndola antes, cada respuesta descartada se llevaría puesta una
            // query al catálogo para nada. Después del re-chequeo, todo lo que se consulta se usa.
            $extra = $this->resolve_product_photo($chat, $texto, $respuesta);

            if ($texto === '' && empty($extra)) {
                // Caso de borde real: el modelo contestó SOLO el marcador y encima no se pudo
                // resolver el producto. Con el marcador sacado no queda nada que decir, y una
                // fila con el cuerpo vacío se le dibujaría al operador como una burbuja en
                // blanco esperando que la confirme. Mismo criterio que la respuesta vacía de
                // más arriba: no se persiste nada.
                Log::channel('daily')->warning('GenerateWhatsappAiReplyJob: la respuesta era solo el marcador de foto y el producto no se pudo resolver, no se persiste nada.', [
                    'chat_id' => $this->chat_id,
                ]);

                return;
            }

            // 🔴 SEGUNDO CHEQUEO, MISMO MOTIVO QUE EL DE ARRIBA: entre el primer chequeo y esta
            // línea pasó toda la llamada a Anthropic (segundos) más la resolución de la foto del
            // producto, y en ese hueco una persona pudo haber pedido una sugerencia. Sin este
            // re-chequeo, el `store_pending_ai_message()` de acá abajo dejaría DOS borradores
            // conviviendo en el chat, y el de la persona quedaría enterrado debajo del que generó
            // el agente sin que nadie lo haya aprobado.
            if ($chat->is_esperando_aprobacion()) {
                Log::channel('daily')->info('GenerateWhatsappAiReplyJob: respuesta descartada (apareció una a_confirmar mientras la IA generaba la suya).', [
                    'chat_id' => $this->chat_id,
                ]);

                return;
            }

            // Misión senal-pedidos-y-consultas-del-agente: si el agente armó un pedido o prometió «lo consulto
            // y te confirmo», la marca viaja con el borrador (columnas del propio mensaje) y el CHAT recién
            // queda marcado cuando la respuesta efectivamente sale (`WhatsappChatHelper::mark_ai_message_sent`).
            // Se mezcla DESPUÉS del chequeo de arriba a propósito: ese chequeo pregunta si la foto del producto
            // se resolvió, y una marca de seguimiento no es una foto. Sin marca (el caso normal) esto es [].
            $extra = array_merge($extra, WhatsappChatHelper::follow_up_columns($respuesta['follow_up'], $respuesta['follow_up_note']));

            // Ticket 172: la respuesta recuerda qué artículos vio el modelo, para que el turno siguiente («¿me pasás
            // la foto?») no pierda de qué producto se venía hablando. Después del chequeo de arriba: no es una foto.
            if (! empty($respuesta['catalog_article_ids'])) {
                $extra['ai_catalog_article_ids'] = array_values($respuesta['catalog_article_ids']);
            }

            // El chat se cargó al arrancar el job y la llamada a la IA pudo tardar hasta 60 segundos: en ese lapso una
            // persona pudo apagar el seguimiento («Ya lo atendí») o contestarle al cliente. `store_pending_ai_message()`
            // emite el broadcast con el chat que tiene en la mano, así que sin releerlo reenviaría un `follow_up` viejo
            // y la pantalla volvería a mostrar lo que la persona ya había dado por atendido.
            $message = DB::transaction(function () use ($chat, $config, $texto, $extra) {
                $chat = WhatsappChat::whereKey($chat->id)->lockForUpdate()->first();
                if (! $chat || $chat->ai_schedule_token !== $this->schedule_token || ! $chat->can_generate_ai($config)
                    || $chat->is_esperando_aprobacion() || ! $this->has_unanswered_inbound($chat)) {
                    return null;
                }

                return WhatsappChatHelper::store_pending_ai_message($chat, $texto, $extra);
            });

            // El auto-envío decide si sale al instante (ai_confirm_delay_seconds = 0) o si
            // espera la confirmación de una persona.
            if ($message) {
                (new WhatsappAiAutoSendScheduler())->schedule_for_message($message, $config);
            }
        } catch (\Throwable $exception) {
            // No se re-lanza: el job no declara $tries, así que re-lanzar solo lo marcaría
            // como fallido sin reintentar nada. Todo lo caro (Anthropic, Kapso) ya tiene su
            // propio manejo de errores adentro de los services.
            Log::channel('daily')->error('GenerateWhatsappAiReplyJob: excepción al generar la respuesta del agente.', [
                'chat_id' => $this->chat_id,
                'error'   => $exception->getMessage(),
            ]);

            // Errores de WhatsApp (misión errores-whatsapp-resumen): el cliente se queda sin respuesta y el dueño se entera.
            WhatsappErrorEventHelper::registrar([
                'chat_id'   => $this->chat_id,
                'type'      => WhatsappErrorEventHelper::TIPO_AGENTE_FALLO,
                'message'   => 'Se cayó el trabajo que genera la respuesta del agente',
                'context'   => ['job' => 'generar'],
                'exception' => $exception,
            ]);
        } finally {
            // 🔴 SALGA POR DONDE SALGA (guard temprano, respuesta vacía, token que cambió, borrador humano,
            // excepción o publicación del borrador) el turno termina y la viñeta se apaga.
            $this->cerrar_progreso($scheduler);
        }
    }

    /**
     * Deja una respuesta del agente que NO sale del modelo (la neutra para un proveedor, L6), marcada como consulta para el comercio, por el mismo
     * camino de siempre: borrador `a_confirmar` con el lock del chat y las mismas condiciones, y el auto-envío respeta la demora y el modo
     * borrador de cada comercio.
     *
     * @param \App\Models\WhatsappBotConfig $config
     * @param string $texto La respuesta.
     * @param string $nota El detalle del seguimiento («Mensaje de proveedor: <nombre>»).
     *
     * @return void
     */
    private function responder_sin_modelo($config, string $texto, string $nota): void
    {
        $extra = WhatsappChatHelper::follow_up_columns(WhatsappChat::FOLLOW_UP_CONSULTA, $nota);

        $message = DB::transaction(function () use ($config, $texto, $extra) {
            $chat = WhatsappChat::whereKey($this->chat_id)->lockForUpdate()->first();
            if (! $chat || $chat->ai_schedule_token !== $this->schedule_token || ! $chat->can_generate_ai($config)
                || $chat->is_esperando_aprobacion() || ! $this->has_unanswered_inbound($chat)) {
                return null;
            }

            return WhatsappChatHelper::store_pending_ai_message($chat, $texto, $extra);
        });

        if ($message) {
            (new WhatsappAiAutoSendScheduler())->schedule_for_message($message, $config);
        }
    }

    /**
     * Apaga la viñeta de progreso del turno de este job y avisa en vivo, si había algo que apagar.
     *
     * 🔴 La limpieza compara el token en el mismo UPDATE (`ai_progress_token <= token del job`): el final de un turno
     * viejo no borra la espera ni la generación de un turno más nuevo. Y si el borrador ya limpió el estado dentro de
     * `store_outbound_message()` (en el mismo evento que trae el mensaje) no hay nada que apagar, así que no se
     * emite un evento de más.
     *
     * Nunca lanza: es el cierre de un `finally` y un fallo acá no puede tapar la excepción original ni romper el job.
     *
     * @param WhatsappAgentScheduler $scheduler
     *
     * @return void
     */
    private function cerrar_progreso(WhatsappAgentScheduler $scheduler): void
    {
        try {
            if (WhatsappChat::limpiar_progreso_ia_de($this->chat_id, $this->schedule_token)) {
                $scheduler->publicar_progreso($this->chat_id);
            }
        } catch (\Throwable $exception) {
            Log::channel('daily')->warning('GenerateWhatsappAiReplyJob: no se pudo apagar el progreso del agente.', [
                'chat_id' => $this->chat_id,
                'error'   => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Resuelve la foto del producto que el agente marcó con `[FOTO:<Ref o código de barras>]`, para
     * que la respuesta salga como UNA imagen con epígrafe en lugar de dos mensajes sueltos (D20). Desde el
     * ticket 172 puede marcar hasta 4: la primera viaja en `media_url` y las demás en `ai_extra_media_urls`
     * (se mandan como imágenes sueltas al enviar el borrador).
     *
     * 🔴 ACÁ NO SE RECORTA NADA, Y NO ES UN OLVIDO: el marcador ya vino sacado del texto por
     * `WhatsappBotAiService::generate_response_with_photo()`, que es el único lugar que produce
     * la respuesta y por eso el único que puede garantizar que ningún consumidor la vea con el
     * marcador puesto. Este método recibe el cuerpo ya limpio y el código por separado, así que
     * decida lo que decida —que el artículo no existe, que no tiene foto, que el texto es
     * larguísimo, que se cayó la base— el texto que se persiste sale limpio igual. La
     * degradación de esta funcionalidad es "sale como texto normal", NUNCA "sale con el marcador
     * a la vista": es basura de implementación y quien la leería es el cliente del negocio.
     *
     * Si alguien vuelve a meter el recorte acá adentro, que es lo que hacía antes, el marcador
     * se le filtra otra vez al otro consumidor del service (hoy el botón "Sugerir respuesta")
     * y encima nadie se entera, porque el agente automático sigue andando igual de bien.
     *
     * Ningún camino de falla lanza: todos devuelven un array vacío de columnas, y el `catch`
     * final está para lo que no se previó (la query, el modelo, el disco). Un problema con la
     * foto no puede costar la respuesta.
     *
     * El artículo se busca acotado a `user_id` del chat y no solo por `bar_code`: el código de
     * barras se repite entre negocios (es del fabricante, no del comercio), así que sin ese
     * filtro un cliente podría terminar viendo la foto que cargó otra empresa del sistema.
     *
     * @param WhatsappChat $chat      Chat que se está respondiendo; de acá sale el dueño del catálogo.
     * @param string       $texto     Cuerpo de la respuesta YA sin marcador; es lo que va a viajar
     *                                como epígrafe, y por eso es lo que se mide contra el tope.
     * @param array        $respuesta Respuesta del service: `bar_code` (el último código marcado, o vacío) y
     *                                `photo_article_ids` (artículos del catálogo del turno con foto, en orden).
     *
     * @return array Columnas de medio para `store_pending_ai_message()`. Vacío = la respuesta
     *               sale como texto.
     */
    private function resolve_product_photo(WhatsappChat $chat, string $texto, array $respuesta): array
    {
        // Código de barras que marcó el agente (camino de compatibilidad) y artículos ya resueltos contra el
        // catálogo del turno (camino nuevo: sirve aunque el artículo no tenga código de barras).
        $bar_code          = isset($respuesta['bar_code']) ? (string) $respuesta['bar_code'] : '';
        $photo_article_ids = isset($respuesta['photo_article_ids']) ? (array) $respuesta['photo_article_ids'] : [];

        // Sin marcador no hay nada que resolver: es el 100% de las respuestas de antes de esta
        // misión y tienen que seguir saliendo byte por byte iguales.
        if ($bar_code === '' && empty($photo_article_ids)) {
            return [];
        }

        try {
            // El tope se mide en caracteres y no en bytes porque es lo que cuenta Meta, y una
            // respuesta en español lleva acentos: con `strlen` el mismo texto mediría más de lo
            // que mide para ellos y se perderían fotos que entraban bien.
            if (mb_strlen($texto, 'UTF-8') > self::PHOTO_CAPTION_LIMIT) {
                Log::channel('daily')->info('GenerateWhatsappAiReplyJob: respuesta demasiado larga para epígrafe, la foto del producto no se adjunta.', [
                    'chat_id'    => $this->chat_id,
                    'caracteres' => mb_strlen($texto, 'UTF-8'),
                ]);

                return [];
            }

            // Sin ids resueltos se prueba el camino de siempre: el artículo del dueño con ese `bar_code`.
            if (empty($photo_article_ids)) {
                $article = Article::where('user_id', $chat->user_id)
                    ->where('bar_code', $bar_code)
                    ->first();

                if (is_null($article)) {
                    // Pasa y no es un error del sistema: el modelo puede inventar un código, o copiar mal uno
                    // del catálogo (o poner la Ref de otro dueño). Se loguea en info para poder contar cuán
                    // seguido el agente marca un producto que no existe.
                    Log::channel('daily')->info('GenerateWhatsappAiReplyJob: el agente marcó una foto de un artículo que no existe en el catálogo del negocio.', [
                        'chat_id'  => $this->chat_id,
                        'bar_code' => $bar_code,
                    ]);

                    return [];
                }

                $photo_article_ids = [(int) $article->id];
            }

            // Una sola query y un solo criterio de «tiene foto» (el mismo que `Foto: sí|no` del catálogo): la
            // imagen marcada `first`, con la URL normalizada. Los que no tienen quedan afuera y el resto sale en
            // el orden en que el modelo los marcó. `hosting_url` es una URL pública absoluta del catálogo y por
            // eso sale por `link` en vez de subirse por multipart (D1).
            $urls_by_id = WhatsappTurnCatalogHelper::photo_urls_by_article_id($photo_article_ids, (int) $chat->user_id);
            $urls       = [];
            foreach ($photo_article_ids as $article_id) {
                if (isset($urls_by_id[(int) $article_id])) {
                    $urls[] = $urls_by_id[(int) $article_id];
                }
            }

            if (empty($urls)) {
                Log::channel('daily')->info('GenerateWhatsappAiReplyJob: el artículo marcado no tiene foto cargada, la respuesta sale como texto.', [
                    'chat_id'     => $this->chat_id,
                    'bar_code'    => $bar_code,
                    'article_ids' => $photo_article_ids,
                ]);

                return [];
            }

            // La primera foto viaja como siempre; las otras (hasta 3) se guardan para mandarlas al enviar.
            $columns = [
                'media_type' => 'image',
                'media_url'  => $urls[0],
            ];

            if (count($urls) > 1) {
                $columns['ai_extra_media_urls'] = array_slice($urls, 1, WhatsappTurnCatalogHelper::PHOTOS_MAX - 1);
            }

            return $columns;
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('GenerateWhatsappAiReplyJob: excepción al resolver la foto del producto, la respuesta sale como texto.', [
                'chat_id' => $this->chat_id,
                'error'   => $exception->getMessage(),
            ]);
        }

        // Solo se llega acá desde el `catch`: cualquier cosa que no se previó deja la respuesta
        // saliendo como texto, que ya está limpio desde el service.
        return [];
    }

    /**
     * Indica si el último mensaje del chat es uno entrante del cliente, o sea si todavía hay
     * algo sin responder.
     *
     * Los mensajes `a_confirmar` se excluyen a propósito: todavía no se dijeron (nadie los
     * envió), así que no cuentan como respuesta. Es el mismo criterio que usa el historial
     * que ve la IA.
     *
     * 🔴 MISMO CRITERIO, A PROPÓSITO DUPLICADO, que `WhatsappChat::is_sin_responder()`
     * (misión whatsapp-tablero-clientes, tarjeta y resaltado "sin responder" de la
     * bandeja). No se centralizó acá porque este Job dispara respuestas reales a clientes
     * reales: si el criterio cambia alguna vez, cambiarlo en los dos lugares.
     *
     * @param WhatsappChat $chat
     *
     * @return bool
     */
    private function has_unanswered_inbound(WhatsappChat $chat): bool
    {
        $last_message = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where(function ($query) {
                $query->whereNull('ai_status')->orWhere('ai_status', '!=', 'a_confirmar');
            })
            // El historial importado (coexistencia) no cuenta: el agente nunca responde mensajes viejos.
            ->where(function ($query) {
                $query->whereNull('source')->orWhere('source', '!=', 'historial');
            })
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->first();

        if (is_null($last_message)) {
            return false;
        }

        return $last_message->direction === 'in';
    }
}
