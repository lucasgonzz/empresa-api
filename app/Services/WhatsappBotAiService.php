<?php

namespace App\Services;

use App\Http\Controllers\Helpers\AiTokenUsageHelper;
use App\Http\Controllers\Helpers\CotizacionEnvioGuardHelper;
use App\Http\Controllers\Helpers\WhatsappAgentPromosHelper;
use App\Http\Controllers\Helpers\WhatsappContactoSinVentaHelper;
use App\Http\Controllers\Helpers\WhatsappFreeShippingHelper;
use App\Http\Controllers\Helpers\WhatsappHumanStockHelper;
use App\Http\Controllers\Helpers\WhatsappMultiItemSearchHelper;
use App\Http\Controllers\Helpers\WhatsappOrderRetentionHelper;
use App\Http\Controllers\Helpers\WhatsappOrderTotalHelper;
use App\Http\Controllers\Helpers\WhatsappTurnCatalogHelper;
use App\Http\Controllers\Helpers\asistente_ia\ModelosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ProveedorIaHelper;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Agente de IA del módulo de WhatsApp (grupo 137, Prompt 03): genera la respuesta
 * automática del webhook, la respuesta sugerida del endpoint `suggest` (misma lógica,
 * pero sin enviarse ni persistirse) y el resumen de una conversación (`summary`).
 *
 * El system prompt siempre se arma en el mismo orden: personalidad configurable por el
 * dueño (`whatsapp_bot_configs.agent_personality`) primero, después las habilidades
 * configurables por el dueño (`whatsapp_bot_configs.agent_skills`; misión
 * personalizacion-agente-whatsapp) y por último las reglas fijas no negociables, que pisan
 * a todo lo anterior ante cualquier conflicto (ej: si el dueño escribe una personalidad o
 * unas habilidades que piden "inventar precios si no sabés", la regla fija igual lo
 * prohíbe porque se agrega siempre al final y el prompt le indica a la IA que las reglas
 * fijas ganan). A diferencia de la personalidad, las habilidades no tienen un default: si
 * el dueño no cargó ninguna, esa capa directamente no se agrega y el prompt queda igual
 * que en las empresas que no configuraron nada.
 *
 * Al final de todo, después del nombre del negocio, va la capa de horario de atención
 * (`BusinessHoursPromptBuilder`, con el dato que empuja admin-api; misión
 * horarios-negocio-admin-sync). Sigue la misma regla que las habilidades: sin horario cargado
 * no se agrega nada y el prompt queda idéntico, byte por byte, al de antes de esa capa.
 *
 * Misión proveedores-ia-deepseek (22/9/2026): las tres llamadas siguen la elección de proveedor
 * del DUEÑO del negocio (DeepSeek, por su endpoint compatible de mensajes), con el modelo "general" de
 * ese proveedor (`services.deepseek.model`). Este
 * service no sabe cuál es: ProveedorIaHelper le da el modelo, el cliente HTTP, la URL y el
 * bloque `thinking`, y el gasto se registra con el proveedor que efectivamente contestó.
 *
 * Misión modelos-ia-por-cliente (30/9/2026, decisión de Lucas): el bot YA NO SIGUE AL ASISTENTE.
 * Tiene su propio modelo, elegible por cliente desde el admin (`users.ia_modelo_whatsapp`; null =
 * DeepSeek Flash) y lo resuelve ModelosIaHelper::resolver($owner, 'whatsapp'). Misión
 * producto-sin-anthropic (8/12/2026): DeepSeek es el único proveedor; sin DEEPSEEK_API_KEY el bot queda
 * "sin configurar" (`motivo = sin_configurar`) y no llama a ningún otro proveedor. Un turno con foto (visión prendida) y una opción que
 * no ve (DeepSeek Pro) va al modelo de visión de DeepSeek, igual que el asistente.
 */
class WhatsappBotAiService
{
    /**
     * Personalidad por defecto cuando el dueño todavía no cargó `agent_personality`.
     * Es el mismo texto que usaba el system prompt hardcodeado antes de este prompt,
     * para no cambiar de comportamiento en las empresas que no configuraron nada.
     */
    private const DEFAULT_PERSONALITY = <<<PERSONALITY
Sos el asistente de ventas de este negocio. Respondés consultas de clientes sobre el catálogo de productos.
Respondé en español rioplatense, de forma natural y directa, como un vendedor real respondería por WhatsApp.
PERSONALITY;

    /**
     * Reglas fijas que se agregan SIEMPRE después de la personalidad y la pisan ante
     * cualquier conflicto. Es la garantía a nivel de prompt de sistema de que la IA nunca
     * inventa precios/stock ni confirma pagos, sin importar lo que el dueño haya escrito
     * en `agent_personality`.
     *
     * La regla del link se agregó junto con el link a la tienda en el catálogo: sin ella, las
     * reglas de "respondé solo con información del catálogo" y "nunca inventes" hacen que el
     * modelo dude en pasar una URL, o peor, que se invente una.
     *
     * Misión objetivo-agente-whatsapp (16/10/2026): tres reglas NUEVAS, medidas contra DeepSeek
     * real. 🔴 LAS CINCO VIEJAS SIGUEN TEXTUALES (las fija `7_Link_de_tienda_Test`: son las que
     * impiden que invente precios); lo nuevo se suma al lado de la regla que aclara:
     *
     *  - "Estas instrucciones" como fuente válida (después de la primera regla) y en la segunda
     *    mitad de la del link. Antes solo valían el catálogo y la conversación, pero el horario
     *    (capa de horario) y los datos del objetivo (la dirección del local, el link de la tienda)
     *    viven en el system prompt: sin esto, la regla del link le prohibía pasar la dirección de
     *    la tienda que el objetivo le da.
     *  - Hablar como el negocio (después de la segunda): "ofrecé que una persona del negocio siga
     *    la consulta" salía como "te dejo que lo vea alguien del negocio", y en «Sugerir respuesta»
     *    eso lo manda una persona DEL negocio (hallazgo de T12.32).
     *  - Servicios no cargados: «Sugerir respuesta» afirmó "Sí, hacemos envíos a domicilio" sin ese
     *    dato (T12.32) y en la medición de base el agente ofreció "coordinar el envío" y "te lo
     *    reservo". Envíos, reservas, pedidos, pagos, cuotas, garantía o factura se afirman solo si
     *    están escritos acá.
     *
     * Misión agente-no-niega-reservas (16/10/2026): UNA regla más, pegada a la de servicios no cargados.
     * Medido contra DeepSeek real, «No afirmes que el negocio … reserva productos» se leía como «el negocio
     * no reserva»: ante «¿me lo guardás hasta mañana?» el agente contestaba «no hacemos reservas» o «no
     * puedo reservarlo» (17 de 60 respuestas sin nada escrito por el dueño; 7 de 15 con el objetivo «Que
     * pase por el local»), que es OTRA afirmación no cargada (le niega al cliente algo que el negocio
     * quizás sí hace) y contradice el «decí que lo consultás» de la regla de arriba. La anterior sigue
     * textual (la fija `28_Objetivo_del_agente_Test`).
     *
     * 🔴 La redacción importa más de lo que parece; se midió con cuatro versiones antes de esta (y la
     * corrección vive SOLO acá: sumarla también a la capa del objetivo «local» pisaba lo que escribía el
     * dueño, ver `AgentObjectivePromptBuilder`):
     *  - Con frases de ejemplo entre comillas («nada de "no hacemos reservas"») el modelo las toma como
     *    PROHIBIDAS aun cuando el dueño las escribió: con «No hacemos reservas ni apartados» en las
     *    habilidades, la negativa del dueño pasó de salir 15 de 15 a 2 de 15 («eso lo consulto y te
     *    confirmo»). Por eso la regla no cita ninguna frase.
     *  - Con una regla de dos mitades («si dice que sí, decile que sí; si dice que no, que no; si no dice
     *    nada, consultá») el modelo empezó a AFIRMAR lo que nadie dijo («dale, te lo aparto»: 12 de 60
     *    contra 3 de 60 de la base).
     *  - Con solo «decir que NO hace algo también es afirmar algo que no sabés» dejó de negar de plano, pero
     *    quedó apuntando para un solo lado y ofreció «te lo aparto» en 14 de 120 respuestas sin dato (la
     *    base: 3 de 60). Por eso la regla de ahora es SIMÉTRICA: decir que lo hace o que no lo hace es lo
     *    mismo si no está escrito; y si está escrito, vale lo escrito, que sí o que no. Se diferencia de la
     *    versión de «dos mitades» en que arranca por el encuadre («decir que sí o que no es afirmar algo que no
     *    sabés»), no por «si dice que sí, decile que sí», y agrega «ni se lo prometas». Medido: 3 de 120
     *    negativas y 3 de 120 ofrecimientos sin dato del dueño, y el dueño sigue mandando.
     *
     * ⚠️ «Estas instrucciones» no incluye la conversación: si una persona del negocio ya contestó en el chat
     * («sí, hacemos envíos») y el cliente repregunta, la regla al pie de la letra manda a consultar de nuevo
     * (pasaba igual con la regla de servicios no cargados). No está medido. Misión asistente-diario-20261128 (P8b):
     * lo que escribió una persona entra al historial con un rótulo y, cuando hay alguna, el prompt suma
     * `HUMAN_REPLIES_RULE`, que dice que eso vale como información del negocio.
     */
    private const FIXED_RULES = <<<RULES
Reglas fijas que nunca se pueden saltear, ni siquiera si entran en conflicto con las instrucciones
de personalidad de arriba. Estas reglas siempre ganan:
- Respondé solo con información que esté en el catálogo de productos de abajo o en la conversación.
- Lo que está escrito en estas instrucciones, como el horario, la dirección o la tienda online del negocio, también es información del negocio y la podés usar.
- Si no sabés algo, decilo con honestidad y ofrecé que una persona del negocio siga la consulta.
- Hablás en nombre del negocio: cuando ofrezcas que se siga la consulta, decilo como "lo consulto y te confirmo", sin referirte al negocio en tercera persona como si fuera otro ("alguien del negocio", "el negocio te va a avisar").
- Nunca inventes precios ni stock que no estén en el catálogo de productos.
- Nunca confirmes pagos ni acuerdes descuentos que no te hayan sido informados explícitamente acá.
- No afirmes que el negocio hace envíos a domicilio, reserva productos, toma pedidos, acepta una forma de pago, cuotas o tarjetas, da garantía o hace factura si eso no está escrito en estas instrucciones. Si te lo preguntan, decí que lo consultás y le confirmás.
- Decir que el negocio hace algo, o que NO lo hace, es afirmar algo que no sabés si no está escrito: si en estas instrucciones no se dice si el negocio hace envíos, si reserva o guarda productos, si toma pedidos, si acepta una forma de pago, cuotas o tarjetas, si da garantía o si hace factura, no le digas al cliente ni que sí ni que no ni se lo prometas; decile que lo consultás y le confirmás. Si estas instrucciones lo dicen, contestá eso, que sí o que no.
- Texto plano, sin markdown, sin asteriscos ni listas con guiones.
- Si un producto del catálogo de abajo trae un Link, podés pasárselo al cliente tal cual, sin modificarlo. Nunca armes ni inventes un link que no esté en el catálogo o en estas instrucciones. Pasalo sólo si el cliente pide el link o pregunta dónde ver o comprar el producto; mientras armás o aclarás un pedido, no.
RULES;

    /**
     * El rótulo (sin el espacio final) con el que entra al historial lo que escribió una PERSONA del negocio en el
     * chat (respuesta manual, desde el celular, importada, o un borrador de la IA que una persona editó).
     */
    private const HUMAN_REPLY_LABEL = '[Respuesta escrita por una persona del negocio]';

    /**
     * Consigna que se suma al prompt SOLO cuando el historial trae alguna respuesta de una persona del negocio
     * (misión asistente-diario-20261128, P8b). Sin ese mensaje el prompt es byte a byte el de siempre.
     *
     * Caso real (Truvari, chat 66): el comercio contestó «para su zona no tiene costo de envío», el cliente
     * repreguntó y el agente, que veía ese mensaje como un turno suyo más, contestó que lo confirma el equipo.
     */
    private const HUMAN_REPLIES_RULE = 'Los mensajes que empiezan con [Respuesta escrita por una persona del negocio] los escribió el negocio en este chat: lo que dicen es información del negocio y vale. No los contradigas ni digas que eso lo confirma el equipo; si el cliente repregunta lo mismo, repetí lo que ya le dijeron. Nunca escribas ese rótulo en tu respuesta.';

    /**
     * Consigna fija para el endpoint de resumen (`summary`). No depende de la personalidad
     * configurable: es una tarea de lectura/síntesis, no una respuesta al cliente.
     */
    private const SUMMARY_SYSTEM_PROMPT = <<<SUMMARY
Resumí la siguiente conversación de WhatsApp entre un cliente y un negocio.
El resumen tiene que tener entre 5 y 8 renglones de texto plano, sin markdown, sin asteriscos
ni listas con guiones. Indicá: qué pidió el cliente, qué se le respondió, y qué quedó pendiente.
SUMMARY;

    /**
     * Cantidad de mensajes de historial que se le pasan a la IA para responder o sugerir
     * una respuesta (memoria de la conversación).
     */
    private const HISTORY_LIMIT = 20;

    /**
     * Cantidad de artículos del catálogo (RAG) que se incluyen en el mensaje del cliente.
     */
    private const RAG_LIMIT = 8;

    /**
     * Cantidad de mensajes de historial que se usan para el resumen del chat. Es más largo
     * que `HISTORY_LIMIT` porque acá no compite por espacio con el bloque de catálogo.
     */
    private const SUMMARY_HISTORY_LIMIT = 100;

    /**
     * Timeout de cada llamada HTTP al proveedor de IA, en segundos. Es el mismo 60 que tenía el
     * `->timeout(60)` del cliente local antes de que el cliente se armara en ProveedorIaHelper;
     * AsistenteIaService::TIMEOUT_SEGUNDOS está alineado con este número.
     */
    private const TIMEOUT_SEGUNDOS = 60;

    /**
     * Tope duro de imágenes entrantes que viajan al modelo cuando la visión está prendida:
     * las 3 más recientes del historial (D22).
     *
     * Sin tope, una conversación larga con fotos manda TODAS en cada turno: el gasto crece con
     * cada mensaje nuevo y la respuesta no mejora, porque lo que el cliente está preguntando
     * ahora casi siempre es sobre la última foto. El resto del historial sigue entrando como
     * texto, así que el modelo no pierde el hilo: pierde la vista de las fotos viejas.
     */
    private const VISION_IMAGE_LIMIT = 3;

    /**
     * Tope de imágenes que viajan cuando el cliente mandó una RÁFAGA de fotos sin respuesta (mensajes entrantes seguidos hasta el
     * primer mensaje saliente). Misión asistente-diario-20261208 (I6, Ferre Total): con el tope de 3, de una ráfaga de 5 fotos las
     * 2 más viejas viajaban como un texto suelto y el agente dijo que no podía leer imágenes. El tope efectivo es
     * max(VISION_IMAGE_LIMIT, min(VISION_IMAGE_LIMIT_BURST, fotos de la ráfaga)); fuera de la ráfaga sigue valiendo el de 3.
     */
    private const VISION_IMAGE_LIMIT_BURST = 6;

    /**
     * Regla fija del prompt que explica la marca de {@see self::PHOTO_NOT_ATTACHED_MARK}: el agente no puede ver esa foto, pero
     * tampoco debe decir que no lee imágenes ni inventar lo que muestra.
     */
    private const CUSTOMER_PHOTO_RULE = 'Las marcas [foto del cliente que no te llegó adjunta] son fotos que mandó el cliente y no podés ver: nunca digas que no podés leer imágenes ni que viste una foto que no te llegó; decí que la recibiste y preguntale qué producto le interesa.';

    /**
     * Marca que lleva, después de su texto, una foto del cliente que NO viaja como imagen al modelo (visión apagada, fuera del tope
     * o archivo ilegible). Sin ella el modelo veía sólo «[Imagen recibida]» y no sabía que era una foto que él no puede ver.
     */
    private const PHOTO_NOT_ATTACHED_MARK = '[foto del cliente que no te llegó adjunta]';

    /**
     * Traducción del mime guardado al `media_type` que acepta la API de Anthropic.
     *
     * 🔴 NO ES LA LISTA BLANCA DE SEGURIDAD (esa es `WhatsappInboundMediaService::safe_mime()`,
     * y se sigue aplicando antes que esto). Es otra cosa: Anthropic acepta EXACTAMENTE cuatro
     * media types de imagen, y `image/jpg` NO es uno de ellos aunque sea un mime perfectamente
     * válido que el servicio guarda tal cual. Mandarlo hace que la API conteste 400, y el modo
     * de falla es el peor de todos: `generate_response()` se traga el error y devuelve '', o
     * sea que el síntoma no es un error visible sino "el agente dejó de contestar". Por eso se
     * normaliza acá y un mime que no esté en esta tabla degrada a texto en vez de viajar.
     *
     * @var array<string, string>
     */
    private const VISION_MEDIA_TYPES = [
        'image/jpeg' => 'image/jpeg',
        'image/jpg'  => 'image/jpeg',
        'image/png'  => 'image/png',
        'image/gif'  => 'image/gif',
        'image/webp' => 'image/webp',
    ];

    /**
     * Tope de bytes del archivo original de una imagen que viaja con visión.
     *
     * Anthropic corta en 5 MB por imagen, y lo que cuenta es el base64, que infla el archivo
     * un tercio: 3.932.160 bytes crudos son exactamente 5 MB codificados. Una imagen más
     * pesada que eso hace rebotar la llamada entera con 400 — y con `generate_response()`
     * tragándose el error, el negocio ve "el agente dejó de contestar" y no un error. Arriba
     * del tope, ese turno degrada a texto: el agente contesta igual, sin mirar la foto.
     *
     * @var int
     */
    private const VISION_MAX_IMAGE_BYTES = 3932160;

    /**
     * Marcador con el que el agente pide que se le adjunte la foto de un producto: el system
     * prompt le indica que cierre la respuesta con `[FOTO:<código de barras>]` en una línea
     * sola (ver `build_system_prompt()`).
     *
     * Está anclado en `$` porque la consigna es que vaya al final de todo: un `[FOTO:...]`
     * suelto en el medio del texto no es lo que se pidió, y sacarlo de ahí dejaría un hueco en
     * mitad de una oración. `[^\]\n]+` corta el código en el primer `]` o en el fin de línea,
     * así que un modelo que se olvide de cerrar el corchete se lleva puesta una línea y no
     * media respuesta.
     *
     * @var string
     */
    private const PHOTO_MARKER_PATTERN = '/\s*\[FOTO:([^\]\n]+)\]+\s*$/';

    /**
     * La misma marca de foto pero MAL ESCRITA, en una línea propia al final (misión
     * parser-marcas-mal-formadas-del-agente, medida contra DeepSeek el 16/10/2026): `[http://FOTO:7791000000011]`
     * (el modelo la tomó por un link), `FOTO:7791000000011` sin corchetes, `[FOTO]` / `[FOTO:]` sin código, con las
     * letras separadas (`[F O T O:…]`) o envuelta en markdown (`*[FOTO:…]*`). Antes de esto se quedaban a la vista del
     * cliente.
     *
     * Solo cuenta si ocupa una línea entera: la forma sin corchetes exige además un código con al menos seis dígitos,
     * para no llevarse una línea como «Foto: adjunta» o «Foto: IMG2024». Grupo 1 = contenido de la forma con
     * corchetes (después de los dos puntos); grupo 2 = código de la forma sin corchetes.
     *
     * @var string
     */
    private const PHOTO_LOOSE_MARKER_PATTERN = '/(?:^|\n)[ \t]*[*_`]*(?:\[[ \t]*(?:https?:\/\/[ \t]*)?F[ \t]?O[ \t]?T[ \t]?O[ \t]*(?::([^\[\]\n]*))?\]+|F[ \t]?O[ \t]?T[ \t]?O[ \t]*:[ \t]*(?=(?:[\w\-]*?\d){6})([\w\-]{6,40})\.?)[*_`]*[ \t]*$/iu';

    /**
     * Marcas de seguimiento (misión senal-pedidos-y-consultas-del-agente): `[PEDIDO:<detalle>]` cuando el
     * agente dejó armado un pedido para que el negocio lo confirme y `[CONSULTA:<detalle>]` cuando prometió
     * averiguar o confirmar algo («lo consulto y te confirmo»). El detalle es opcional.
     *
     * A diferencia de `[FOTO:...]`, NO está anclada al final: se busca en TODO el texto, y sin el corchete de
     * cierre, en mayúscula o minúscula y hasta envuelta en markdown (`*[PEDIDO:x]*`). 🔴 Es a propósito: la
     * consigna pide la marca al final, pero el prompt es una pedida y no una garantía, y esta marca es basura de
     * implementación que el cliente del negocio no puede ver nunca.
     *
     * Para NO llevarse texto legítimo (`Tu [Pedido #123] está en camino`, `[Pedido mínimo: $5000]`) la palabra
     * tiene que ir seguida de `:` (con detalle) o de `]` enseguida (`[PEDIDO]`): una palabra suelta entre
     * corchetes no es una marca. `\b` evita llevarse `[PEDIDOS]`; el `\s*` del principio se come el espacio de
     * antes para no dejar un hueco en la oración. El detalle admite un nivel de corchetes adentro
     * (`[CONSULTA:precio de [la mecha] de 8 mm]`): si cortara en el primer `]`, el resto quedaría a la vista.
     * Las letras de la palabra pueden venir separadas por espacios (`[C O N S U L T A:…]`): medido contra DeepSeek
     * (16/10/2026), una respuesta salió así y sin esto la marca entera le llegaba al cliente.
     * Grupo 1 = tipo; grupo 2 = detalle (no existe en la forma `[PEDIDO]`).
     *
     * @var string
     */
    private const FOLLOW_UP_MARKER_PATTERN = '/\s*[*_`]*\[\s*(?:(?-i:\p{Lu}{1,3})[ \t]*\n\s*)?(P\s*E\s*D\s*I\s*D\s*O|C\s*O\s*N\s*S\s*U\s*L\s*T\s*A)\b(?:\s*:((?:[^\[\]\n]|\[[^\]\n]*\])*)\]*|\s*\]+)[*_`]*/iu';

    /**
     * Una marca INVENTADA por el modelo al final del texto: una línea que es solo `[MAYÚSCULAS]` o
     * `[MAYÚSCULAS:detalle]` (medido contra DeepSeek el 16/10/2026: ante «lo consulto y te confirmo si aceptamos
     * cuotas» escribió `[CUOTA:confirmar si aceptan tarjeta y pago en 3 cuotas]`, una marca que no existe y que
     * sin esto le llegaba al cliente tal cual). Solo se saca al FINAL y cuando ocupa una línea entera, en
     * mayúsculas: no toca un `[Link]` ni un código entre corchetes dentro de una oración. `[FOTO:…]` queda
     * afuera (la maneja `split_photo_marker`): sin el `(?!FOTO\b)`, una marca inventada pegada después de una
     * foto se llevaba la foto puesta. No cuenta como señal.
     *
     * @var string
     */
    private const INVENTED_MARKER_PATTERN = '/(?:^|\n)[ \t]*[*_`]*\[\s*(?!F\s?O\s?T\s?O\b)(?:[A-ZÁÉÍÓÚÑ_][ ]?){1,}\s*(?::(?:[^\[\]\n]|\[[^\]\n]*\])*)?\][*_`]*[ \t]*$/u';

    /**
     * Un corchete que se abre al FINAL del texto y no se cierra: una marca cortada por el proveedor a mitad de
     * camino (medido: una respuesta terminó en `…las 20:00.\n\n[C`, sin llegar al tope de tokens). Nadie escribe
     * un corchete suelto al final de un mensaje a un cliente, así que se saca (hasta 200 caracteres sin `]`).
     *
     * @var string
     */
    private const TRUNCATED_MARKER_PATTERN = '/\s*\[[^\[\]\n]{0,200}$/u';

    /*
     * Misión parser-marcas-mal-formadas-del-agente (16/10/2026). Medido contra DeepSeek en ~5.400 respuestas, el
     * modelo a veces improvisa en la ÚLTIMA línea del texto algo que parece una marca y no lo es, y el cliente lo
     * recibía tal cual por WhatsApp. Las formas que se vieron, con las reglas de `stray_last_line()` que las sacan:
     *  - una línea ENTERA entre corchetes: `[Carrusel de fotos de productos]`, `[Código de barras: 7791…]`,
     *    `[Nosotros hoy, viernes, cerramos a las 20:00.]`;
     *  - una línea que EMPIEZA con un corchete y sigue con texto: `[COSAS] El vendedor anterior había dicho…` (el
     *    razonamiento interno del modelo), `[CALCULANDO...] no, perdón. Las marcas van exactas…`;
     *  - el código de barras de la foto suelto en su propia línea: `7791000000011`.
     * Solo se mira la última línea (nunca texto del medio) y solo después de sacar las marcas válidas.
     */

    /** Una línea que es solo un código de barras de 13 dígitos (con markdown o un punto pegado). No empieza con 54: es un teléfono. */
    private const BARCODE_LINE_PATTERN = '/^[*_`]*(?!54)(\d{13})(?!\d)[*_`.]*$/u';

    /** Una línea entera entre corchetes, sin corchetes adentro. Grupo 1 = el contenido. */
    private const BRACKET_LINE_PATTERN = '/^\[([^\[\]]+)\]$/u';

    /** Una línea que empieza con un grupo entre corchetes (no `[texto](url)` ni `[a][b]`) y sigue con texto. Grupo 1 = el corchete; grupo 2 = lo que sigue. */
    private const BRACKET_LEAD_LINE_PATTERN = '/^\[([^\[\]]{1,300})\](?![(\[])[ \t]*(\S.*)$/u';

    /** Una etiqueta en mayúsculas (`COSAS`, `CALCULANDO...`): lo que escribe un modelo cuando inventa una marca. */
    private const UPPERCASE_TAG_PATTERN = '/^[A-ZÁÉÍÓÚÑ_][A-ZÁÉÍÓÚÑ_ .…]{0,29}$/u';

    /** Una etiqueta de «estoy trabajando» (`CALCULANDO...`, `PENSANDO…`): termina en puntos suspensivos. Ninguna etiqueta de un negocio lo hace. */
    private const PROGRESS_TAG_PATTERN = '/(?:\.{3}|…)$/u';

    /** Palabras que tiene que tener la prosa que sigue a una etiqueta en mayúsculas para tomarla por razonamiento del modelo y no por un aviso del negocio. */
    private const REASONING_MIN_WORDS = 20;

    /** Un contenido entre corchetes que lleva un DATO (un link, un precio, un número de pedido): no es una marca, no se saca. */
    private const BRACKET_DATA_PATTERN = '/https?:\/\/|\$\s?\d|#\s?\d|(?:n[°º]|nro\.?|n[uú]mero)\s*\d/iu';

    /** Prosa de más de una oración: un punto, signo de cierre o dos puntos seguido de una mayúscula. */
    private const MULTI_SENTENCE_PATTERN = '/[.!?]\s+\p{Lu}/u';

    /** La línea anterior presenta el código («El código de barras es:»): el código suelto de abajo es la respuesta, no basura. */
    private const BARCODE_INTRO_PATTERN = '/:\s*$|c[óo]digo|barras|\bean\b|\bsku\b|n[uú]mero|tel[eé]fono|whatsapp|seguimiento|comprobante|transferencia/iu';

    /**
     * Guarda de coherencia de la marca: se DESCARTA solo cuando la respuesta es pura cortesía («¡De nada! Cualquier
     * cosa, avisame.») y no compromete nada (`FOLLOW_UP_COMMITMENT_PATTERN`). Medida contra DeepSeek (16/10/2026,
     * 380 respuestas con marca): el modelo a veces repite la marca en un «¡De nada!» porque en la conversación quedó
     * una promesa vieja —incluso cuando una persona ya la había atendido—, y eso volvía a prender el chat después de
     * «Ya lo atendí». Con esta guarda se descartan 18 de las 21 marcas de más y se conservan las 268 que
     * correspondían.
     *
     * 🔴 LA GUARDA ERRA HACIA EL LADO SEGURO, Y NO ES UN AJUSTE ESTÉTICO. Una primera versión exigía que el texto
     * trajera ciertas palabras («consult», «pedido», «confirm»…): descartaba marcas legítimas con otras frases
     * («te reservo los 2 taladros», «dejé tu compra lista», «lo hablo con mi jefe y te digo») —perder un pedido sin
     * ningún aviso es justo lo que esta funcionalidad existe para evitar— y dejaba pasar las viejas con palabras
     * sueltas («cualquier consulta, avisame»). Una marca de más cuesta un clic en «Ya lo atendí»; una de menos, un
     * pedido perdido: por eso solo se descarta lo que es CLARAMENTE cortesía.
     *
     * @var string
     */
    private const FOLLOW_UP_COURTESY_PATTERN = '/(?<!\p{L})(?:de nada|gracias|con gusto|un placer|hasta luego|hasta pronto|chau|saludos|que tengas|cualquier cosa|cualquier otra cosa|quedo a disposici|a tu disposici|estoy por ac|ac[aá] estoy|buen d[ií]a|buenas tardes|buenas noches)(?!\p{L})/iu';

    /**
     * Lo que cuenta como un COMPROMISO del agente en el texto (verbos en primera persona o futuro, «te/le/se lo
     * <verbo>», «voy a», o el pase a una persona del negocio). Los sustantivos sueltos NO cuentan («consulta»,
     * «pedido»): «Cualquier consulta, avisame» y «Gracias por tu pedido» son cortesía. «avisame» (un pedido al
     * cliente) tampoco: «te aviso» (un compromiso del agente) sí.
     *
     * @var string
     */
    private const FOLLOW_UP_COMMITMENT_PATTERN = '/(?<!\p{L})(?:consult|averigu|verific|chequ|revis|confirm|avis|contact|escrib|respond|llam|mand|deriv|reserv|separ|dej|arm|anot|asent|habl|pas|trasmit|comunic|cuent)(?:o|ar|aré|aremos|amos|é|aron|ado|ada|ados|adas|ó)(?!\p{L})|(?<!\p{L})(?:te|le|les|se)\s+(?:lo\s+|la\s+|los\s+|las\s+)?(?:consult|averigu|verific|chequ|revis|confirm|avis|contact|escrib|respond|llam|mand|deriv|reserv|separ|dej|arm|anot|asent|habl|pas|trasmit|comunic|cuent)|(?<!\p{L})(?:veo|ver[eé]|hago saber|voy a)(?!\p{L})|due[ñn]o|encargad|asesor|jefe|responsable|equipo|alguien|una persona/iu';

    /**
     * Red de seguridad de la marca de CONSULTA: la frase que las reglas fijas le mandan decir al modelo cuando no
     * sabe algo («lo consulto y te confirmo») y sus variantes directas («lo consulto con el encargado y te
     * confirmo», «voy a averiguar y te aviso»). Si el modelo la escribe en el texto pero se olvida de la marca, la
     * promesa existe igual y el negocio la tiene que atender: sin esto el chat no quedaba marcado justo en el
     * caso que esta funcionalidad existe para cubrir.
     *
     * 🔴 ES ACOTADA A PROPÓSITO. Solo mira «consulto/averiguo/verifico … y te confirmo/aviso», una promesa
     * concreta, y descarta la oración si es un ofrecimiento condicional (`CONSULTA_CONDITIONAL_PATTERN`: «si
     * querés, lo consulto y te confirmo»). Una versión más amplia (cualquier «te confirmo», «te lo confirmamos»,
     * «te armo el pedido») marcaba también los ofrecimientos del objetivo «pedido por WhatsApp» («si querés te
     * armo el pedido y te lo confirmamos»), que no prometen nada. No ampliarla sin volver a medir. Solo marca
     * 'consulta' y sin detalle; el pedido lo marca únicamente el modelo.
     *
     * @var string
     */
    private const CONSULTA_PROMISE_PATTERN = '/\b(consulto|consultar(?:l[oae])?|consultamos|averiguo|averiguar(?:l[oae])?|averiguamos|verifico|verificar(?:l[oae])?|chequeo|chequear(?:l[oae])?)\b[^.!?\n]{0,40}?\by\s+te\s+(confirmo|confirmamos|aviso|avisamos|respondo)\b/iu';

    /**
     * J6 (asistente-diario-20261209). La misma promesa dicha de otra forma, que el patrón de arriba no reconocía: «permítame verificarlo y
     * en la brevedad LE confirmo» (Truvari msj 461, Ferre Total msj 518), con «le/les» en vez de «te» y con «en la brevedad / en breve /
     * luego» antes del verbo. La promesa clásica («lo consulto y te confirmo») es la frase que las reglas fijas le piden al modelo y su
     * mecanismo es la marca [CONSULTA]; ésta, en cambio, nunca dejaba el chat marcado.
     */
    private const CONSULTA_PROMISE_EXTENDED_PATTERN = '/\b(consulto|consultar(?:l[oae])?|consultamos|averiguo|averiguar(?:l[oae])?|averiguamos|verifico|verificar(?:l[oae])?|chequeo|chequear(?:l[oae])?)\b[^.!?\n]{0,40}?\by\s+(?:(?:en\s+la\s+brevedad|a\s+la\s+brevedad|en\s+breve|luego|despu[eé]s|enseguida)\s+)?(?:te|le|les)\s+(confirmo|confirmamos|aviso|avisamos|respondo|respondemos)\b/iu';

    /**
     * Una oración que ofrece en vez de prometer («si querés, lo consulto y te confirmo»): no es una promesa
     * hasta que el cliente acepta, así que la red de seguridad la ignora.
     *
     * @var string
     */
    private const CONSULTA_CONDITIONAL_PATTERN = '/\b(si\s+(quer[eé]s|quer[eé]is|quieres|quiere|gust[aá]s|te\s+(sirve|parece|interesa|gustar[ií]a)|necesit[aá]s|precis[aá]s)|quer[eé]s\s+que|quieres\s+que)\b|¿\s*te\s+(parece|gustar[ií]a)/iu';

    /**
     * Largo máximo del detalle de la marca de seguimiento, en caracteres. La columna es `string(255)`; los
     * 200 dejan margen y alcanzan para «2 taladros Bosch GSB 13 RE, a nombre de Marcos Gómez».
     *
     * @var int
     */
    private const FOLLOW_UP_NOTE_LIMIT = 200;

    /**
     * J6 (asistente-diario-20261209): la consigna de buscar ANTES de prometer. El agente no tiene herramientas: no existe un «después»
     * en el que verifique algo. En Truvari (msj 461) y Ferre Total (msj 518) contestó «permítame verificarlo y en la brevedad le
     * confirmo…» sobre un producto que no estaba en el catálogo del turno. Con la marca el sistema busca y lo vuelve a llamar con el
     * resultado. Va en la parte fija del prompt, junto a las marcas de seguimiento: una capa al final movería el cierre del prompt de
     * todos los negocios.
     */
    private const SEARCH_BEFORE_PROMISING_RULE = 'Si el cliente pide un producto que no está en el catálogo de abajo, no prometas verificarlo ni confirmarlo después (no existe un «después»): respondé sólo con una línea [BUSCAR:<producto>] por cada producto que pidió (hasta 3) y el sistema te vuelve a llamar con lo que encuentre. Es una marca interna: se saca del mensaje, no la menciones.';

    /**
     * K1 (asistente-diario-20261210): el total o subtotal de un presupuesto o pedido lo calcula el SISTEMA. El modelo escribía la lista
     * y la suma de memoria («subtotal $351.000» con 3 de 6 vinos en Truvari) y el filtro de envío borraba el total cuando por fin
     * lo daba. Con esta marca el modelo sólo nombra los renglones (Ref y cantidad) y el sistema escribe el detalle y el subtotal de
     * productos con los precios del catálogo (`WhatsappOrderTotalHelper`). Va en la parte fija, junto a las marcas, por el mismo
     * motivo que la de J6: una capa al final movería el cierre del prompt de todos los negocios.
     */
    private const ORDER_TOTAL_RULE = 'Si el cliente pide el total o un presupuesto, o armás un pedido con productos del catálogo de abajo, no escribas la lista de productos ni sumes vos: escribí una frase corta y terminá con una línea [TOTAL:art<Ref>x<cantidad>, art<Ref>x<cantidad>, ...] con TODOS los productos que lleva el pedido hasta ahora (no sólo los de este mensaje), usando la Ref de cada producto del catálogo. El sistema agrega debajo el detalle con los precios y el subtotal de productos, aunque el envío todavía no esté definido: no escribas ningún total ni subtotal vos. En los productos que dicen «Precio por: caja de N» la cantidad de la marca es en CAJAS; si el cliente pidió unidades sueltas de un producto que sólo se vende por caja, no lo pongas en la marca y dejá esa consulta marcada con [CONSULTA:...]. Si el pedido incluye una promo o un combo, no uses la marca: dejá la cotización marcada con [CONSULTA:cotizar promo o combo]. Si el cliente dice que falta algo o cambia una cantidad, volvé a mandar la marca con el pedido completo. Si un producto del pedido todavía no está definido (por ejemplo falta elegir la variante), no lo inventes ni lo saques: ponelo en la marca como ?<lo que pidió el cliente> y preguntá. Es una marca interna: se saca del mensaje, no la menciones.';

    /** La marca [BUSCAR:<producto>] con la tolerancia de las otras marcas (letras separadas, markdown, cierre faltante). Grupo 1 = lo que se busca. */
    private const SEARCH_MARKER_PATTERN = '/\s*[*_`]*\[\s*B\s*U\s*S\s*C\s*A\s*R\s*:([^\[\]\n]*)\]*[*_`]*/iu';

    /** Cuántos productos se buscan como máximo por turno y cuántos artículos se le muestran al modelo por cada uno. */
    private const SEARCH_TERMS_LIMIT = 3;
    private const SEARCH_RESULTS_PER_TERM = 4;

    /** Tope de llamadas al modelo por turno: la inicial, la que lleva el resultado de la búsqueda y un reintento por promesa. */
    private const MODEL_CALLS_LIMIT = 3;

    /** Lo que se agrega al texto cuando, tras el reintento, sigue prometiendo y el texto no dice que el equipo lo toma. */
    private const ANOTADO_PHRASE = 'Quedó anotado para confirmártelo por este chat.';

    /**
     * Nota de seguimiento cuando el filtro de cotizaciones saca un envío o un total (misión
     * truvari-envio-coherente v2). Sola, abre la consulta; con un pedido o una consulta del modelo, se suma a su
     * detalle con ` · `.
     */
    private const COTIZACION_NOTA = 'Cotizar envío y total';

    /**
     * L6 y L7 de asistente-diario-20261211: quien escribe puede no ser un cliente (un distribuidor, un viajante que ofrece una visita o mercadería) y un
     * cliente que sólo agradece después de la despedida no necesita otra despedida. Parte FIJA del prompt, antes de las capas opcionales (no mueve el
     * prefijo que fijan los tests 21 y 28).
     */
    private const NOT_A_CUSTOMER_RULE = 'Si quien escribe no es un cliente sino alguien que le ofrece algo al comercio (una visita, mercadería, servicios, un viajante o distribuidor), no le ofrezcas productos ni precios: agradecé en una frase y terminá con [CONSULTA:mensaje de proveedor o vendedor]. Si el cliente sólo agradece o se despide y vos ya te despediste, contestá con una sola palabra amable o nada más que un emoji; no vuelvas a despedirte ni preguntes nada.';

    /**
     * R13 de asistente-diario-20261215-b: el agente no dice que un producto sirve si su medida no es la que pidió el cliente. Ferre Total (chat 147,
     * mensaje 794): el cliente pidió una barra de 20 mm y el agente contestó «el rulemán que te sirve es el 6201, que tiene 12 mm… no 20».
     *
     * 🔴 ES SÓLO UNA CONSIGNA, A PROPÓSITO: no hay guarda de texto. El nombre «RULEMAN 6201» no trae el diámetro (haría falta una tabla de medidas por
     * rubro) y frenar las frases con dos medidas cortaría respuestas correctas («no es de 12, es de 20»). Es la misma familia de guardas que se
     * retiraron por falsos positivos (K9-B, K10, N6): no la conviertas en un detector. Parte FIJA del prompt, antes de las capas opcionales.
     */
    private const MEASURE_MATCH_RULE = 'Si el cliente dio una medida (diámetro, largo, rosca, voltaje), no digas que un producto le sirve si su medida no es ésa o si no la sabés: decí que de esa medida no lo encontrás cargado y, si ofrecés otro, aclará primero que es de otra medida.';

    /**
     * Capa de prompt que acompaña al filtro de cotizaciones (sólo con `derivar_cotizacion_envio` prendida). 🔴 Baja
     * la cantidad de recortes, pero no alcanza sola: la red es `CotizacionEnvioGuardHelper`, que mira el
     * texto que sale y no depende de que el modelo obedezca ni de que marque (aun así es un filtro por patrones: no es una garantía absoluta).
     */
    private const COTIZACION_RULE = 'No informes costo de envío, peaje, envío gratis ni totales con envío. Si el cliente lo pide, decile que el costo de envío y el total los confirma el equipo y terminá con [CONSULTA:cotizar envío y total].';

    /**
     * Consigna de alternativas (ticket 172): ante un pedido genérico («una amoladora») el agente ofrece las
     * opciones con stock en vez de elegir una sola. Va después de la consigna de la foto y antes de las
     * marcas internas; el orden por stock de la búsqueda (`BusquedaHibridaDeArticulosHelper`) es su par.
     */
    private const ALTERNATIVES_RULE = 'Si el cliente pide un tipo de producto sin elegir uno en particular (por ejemplo "una amoladora"), ofrecele las opciones del catálogo de abajo que sirven para lo que pidió y tienen stock, hasta 4, cada una con su precio, y preguntale cuál prefiere: no elijas una sola por él. No ofrezcas como disponible un producto con Stock: 0.';

    /**
     * Consigna de las marcas de seguimiento. Va justo después de la consigna de la foto y antes de las capas
     * opcionales (ver `build_system_prompt()`). Cuenta qué es la marca (algo que el sistema saca del mensaje) sin nombrar «una persona del
     * negocio» ni «el negocio»: la regla fija de hablar en nombre del negocio manda, y una frase así es
     * justo la que el modelo repite en el texto al cliente.
     */
    private const FOLLOW_UP_RULE = <<<RULE
Marcas internas para que el sistema deje anotado lo que quedó pendiente. Son líneas que se sacan del mensaje antes de mandárselo al cliente: no las menciones ni las expliques en el texto.
- Si el cliente ya dijo que quiere llevar productos concretos (aunque todavía te falte algún dato, como el nombre) y dejás el pedido armado para que se lo confirmen, terminá tu respuesta con una línea que diga exactamente [PEDIDO:<productos y cantidades, y el nombre del cliente si lo dio>].
- Cada vez que le digas al cliente que vas a consultar, averiguar o confirmar algo que no sabés (por ejemplo "lo consulto y te confirmo"), o si el cliente pide hablar con una persona, esa respuesta tiene que terminar con una línea que diga exactamente [CONSULTA:<qué hay que averiguar, en pocas palabras>].
- La marca va solo si el texto de ESTA respuesta promete eso. Si tu respuesta saluda, agradece ("de nada"), se despide o contesta con la información que tenés, no pongas ninguna marca, aunque antes hayas prometido algo: lo de antes ya quedó anotado o ya lo atendió una persona.
Poné como mucho una marca de [PEDIDO:...] o [CONSULTA:...] por respuesta (las de [FOTO:...] pueden ser varias), siempre después del texto y en una línea sola. Si también corresponde [FOTO:...], cada marca va en su propia línea. Las únicas marcas que existen son [PEDIDO:...], [CONSULTA:...], [FOTO:...] y [TOTAL:...]: no inventes otras.
RULE;

    /**
     * Genera la respuesta del agente de IA para el chat dado: personalidad configurable +
     * reglas fijas + historial de la conversación (últimos 20 mensajes, con memoria real,
     * no solo el último mensaje) + catálogo relevante (RAG sobre artículos, top 5). La usan
     * tanto el webhook (respuesta automática que se envía) como el endpoint `suggest`
     * (respuesta sugerida que el operador edita antes de mandarla) — mismo servicio, mismo
     * resultado, la diferencia de qué se hace con el string queda del lado del caller.
     *
     * 🔴 EL TEXTO QUE SALE DE ACÁ YA VIENE SIN EL MARCADOR `[FOTO:...]`, y esa es la garantía
     * que hace que el cliente del negocio no lo pueda ver nunca. El motivo largo está en
     * `generate_response_with_photo()`, que es donde vive el recorte. Un caller que solo quiera
     * el texto usa este método y no tiene que saber que el marcador existe.
     *
     * @param WhatsappChat      $chat         Chat ya persistido (el mensaje que dispara la
     *                                        respuesta ya debe estar guardado en sus mensajes).
     * @param WhatsappBotConfig $config       Configuración activa del bot del owner del chat.
     * @param string            $proceso      Nombre con el que se imputa el gasto de tokens.
     *                                        Por default 'whatsapp_respuesta' (la automática
     *                                        del agente); el endpoint `suggest` manda
     *                                        'whatsapp_sugerencia' porque es la misma llamada
     *                                        HTTP pero con otro dueño del gasto.
     * @param int|null          $auth_user_id Persona que disparó la llamada, o null si la
     *                                        disparó un job automático.
     *
     * @return string Respuesta generada y ya limpia, o cadena vacía si hubo un error o no hay
     *                historial.
     */
    public function generate_response(WhatsappChat $chat, WhatsappBotConfig $config, $proceso = 'whatsapp_respuesta', $auth_user_id = null): string
    {
        $resultado = $this->generate_response_with_photo($chat, $config, $proceso, $auth_user_id);

        return $resultado['body'];
    }

    /**
     * Lo mismo que `generate_response()`, pero devolviendo aparte el código de barras que el
     * agente marcó con `[FOTO:...]`. Lo usa el único consumidor que puede hacer algo con ese
     * código: `GenerateWhatsappAiReplyJob`, que resuelve el artículo del catálogo y adjunta la
     * foto a la respuesta que persiste.
     *
     * 🔴 EL RECORTE DEL MARCADOR VIVE ACÁ, EN EL ÚNICO LUGAR QUE PRODUCE EL TEXTO, Y NO EN
     * NINGUNO DE SUS CONSUMIDORES. Antes vivía adentro de `GenerateWhatsappAiReplyJob`, o sea
     * en UNO de los dos caminos, y el otro —`WhatsappChatController@suggest()`, el botón
     * "Sugerir respuesta"— devolvía el texto crudo: al operador le caía en el input un borrador
     * que terminaba en `[FOTO:7791234567890]` y, si lo mandaba sin leer hasta abajo, eso le
     * llegaba al cliente por WhatsApp. Y encima por ese camino el marcador no servía para nada,
     * porque `send_message()` manda texto y nunca adjunta una foto: era basura de
     * implementación pura, a la vista del cliente del negocio.
     *
     * Si alguien vuelve a mover el recorte a un solo camino, el bug vuelve tal cual y vuelve
     * silencioso: el agente automático —que es lo que se prueba primero— sigue andando perfecto,
     * y lo que se rompe es el OTRO consumidor. Peor todavía, cada consumidor nuevo que aparezca
     * (otro endpoint, otro job, una integración) nace con la fuga puesta y nadie se entera hasta
     * que la ve un cliente. Con el recorte en el productor, un consumidor nuevo nace limpio sin
     * hacer nada, porque afuera de este service el marcador directamente no existe.
     *
     * La forma del par también es a propósito: el método corto y de nombre obvio
     * (`generate_response()`) es el seguro, y el que devuelve el código de barras es el que hay
     * que ir a buscar. El camino fácil tiene que ser el que no rompe nada.
     *
     * @param WhatsappChat      $chat         Chat ya persistido.
     * @param WhatsappBotConfig $config       Configuración activa del bot del owner del chat.
     * @param string            $proceso      Nombre con el que se imputa el gasto de tokens.
     * @param int|null          $auth_user_id Persona que disparó la llamada, o null si la
     *                                        disparó un job automático.
     *
     * 🔴 LO MISMO VALE PARA LAS MARCAS DE SEGUIMIENTO `[PEDIDO:…]` / `[CONSULTA:…]` (misión
     * senal-pedidos-y-consultas-del-agente): salen del texto acá, siempre, y viajan aparte en
     * `follow_up` / `follow_up_note`. Quien las guarda es el job (respuesta automática) o `suggest()`
     * (sugerencia); ninguno de los dos las ve en el texto.
     *
     * @return array{body: string, bar_code: string, follow_up: string, follow_up_note: string, motivo: string}
     *               `body` es el texto ya sin marcadores; `bar_code` es el código que marcó el
     *               agente, o cadena vacía si no marcó ninguno; `follow_up` es 'pedido', 'consulta'
     *               o cadena vacía (el agente no dejó nada para atender) y `follow_up_note` su
     *               detalle ya acotado; `motivo` viene vacío cuando `body` trae contenido real, y
     *               explica por qué cuando no (ver `empty_response()`).
     */
    public function generate_response_with_photo(WhatsappChat $chat, WhatsappBotConfig $config, $proceso = 'whatsapp_respuesta', $auth_user_id = null): array
    {
        return $this->generar_respuesta($chat, $config, $proceso, $auth_user_id);
    }

    /**
     * Simula un solo mensaje. El chat y el historial viven en memoria, sin teléfono ni envío.
     */
    public function simular_respuesta(int $owner_id, string $pregunta): array
    {
        $config = WhatsappBotConfig::firstOrNew(['user_id' => $owner_id]);
        $chat = new WhatsappChat(['user_id' => $owner_id]);
        $historial = collect([new WhatsappChatMessage(['direction' => 'in', 'body' => $pregunta])]);

        return $this->generar_respuesta($chat, $config, 'whatsapp_simulacion_prueba', $owner_id, $historial);
    }

    /**
     * R4a (asistente-diario-20261215-b): ids de los artículos cuyo stock confirmó una PERSONA del comercio en el chat del turno en curso. Se reinicia al
     * empezar cada `generar_respuesta()` (el servicio puede atender varios chats) y lo lee `format_article_line()` para escribir
     * «Stock: confirmado por una persona del comercio» en lugar de «Stock: 0».
     *
     * @var array<int,int>
     */
    private $human_confirmed_ids = [];

    private function generar_respuesta(
        WhatsappChat $chat,
        WhatsappBotConfig $config,
        $proceso,
        $auth_user_id,
        ?Collection $historial = null
    ): array {
        // R4a: lo confirmado por una persona es de CADA turno; no se arrastra de un chat al siguiente.
        $this->human_confirmed_ids = [];

        try {
            /*
             * El modelo del bot lo elige el admin por cliente (misión modelos-ia-por-cliente):
             * `users.ia_modelo_whatsapp` del DUEÑO, con su fallback de clave. resolver() devuelve
             * null solo si no hay clave de NINGÚN proveedor: ahí no se sale a la red.
             */
            $owner_user = $this->owner_user($config);
            $eleccion   = ModelosIaHelper::resolver($owner_user, ModelosIaHelper::TAREA_WHATSAPP);

            if (is_null($eleccion)) {
                Log::channel('daily')->warning('WhatsappBotAiService: sin clave de ningún proveedor de IA configurada.');
                return $this->empty_response('sin_configurar');
            }

            // Últimos N mensajes del chat, en orden cronológico (el más viejo primero).
            $history = $historial ?? $this->fetch_recent_messages($chat, self::HISTORY_LIMIT);
            if ($history->isEmpty()) {
                return $this->empty_response('sin_historial');
            }

            // El RAG se dispara sobre TODOS los mensajes del cliente que quedaron sin
            // responder, no solo sobre el último: si mandó "hola", "tenés tornillos" y
            // "de 3 pulgadas" en tres mensajes seguidos, buscar en el catálogo solo por el
            // último se lleva puesto el producto que estaba preguntando.
            $pending_customer_messages = $this->pending_customer_messages_body($history);

            $articles = [];
            if ($pending_customer_messages !== '') {
                // Un solo producto: la misma llamada única de siempre. Varios: una búsqueda por ítem y unión
                // en ronda con tope (WhatsappMultiItemSearchHelper), para no perder los últimos productos.
                $multi_item_search = WhatsappMultiItemSearchHelper::search_articles(
                    new ArticleEmbeddingService(),
                    $pending_customer_messages,
                    (int) $chat->user_id,
                    self::RAG_LIMIT
                );
                $articles = $multi_item_search['articles'];
                if ($multi_item_search['items'] >= 2) {
                    Log::info('WhatsappBotAiService: pedido de varios productos, búsqueda por ítem.', ['whatsapp_chat_id' => $chat->id, 'items' => $multi_item_search['items'], 'articles' => count($articles)]);
                }
            }

            // Capa de mixes, combos y promos (ticket 190): modo ('' | 'soft' | 'strict') y bloque de nota del turno.
            // 5.º argumento: opción por negocio de búsqueda estricta de promos (null/ausente = apagada).
            // En modo estricto (el cliente dijo «mix» o «combo») los artículos ajenos al pedido no llegan al modelo.
            $promos_layer = WhatsappAgentPromosHelper::for_turn($history, $pending_customer_messages, (int) $chat->user_id, $owner_user, (bool) $config->ai_promos_search_enabled);
            // Si el modo se heredó del mensaje anterior y el cliente pide otro producto, el turno va sin capa (P6).
            if (WhatsappAgentPromosHelper::changed_topic($articles, $promos_layer)) {
                Log::info('WhatsappBotAiService: el cliente cambió de tema después de un mix o combo; el turno va sin la capa de promos.', ['whatsapp_chat_id' => $chat->id]);
                $promos_layer = ['mode' => '', 'block' => '', 'free_words' => [], 'from_previous' => false, 'topic_words' => []];
            }
            $strict_mode  = $promos_layer['mode'] === 'strict';
            if ($strict_mode) {
                $articles = WhatsappAgentPromosHelper::keep_strict_articles($articles, $promos_layer['free_words']);
            }

            // Productos de los que ya se venía hablando (ticket 172): «¿me pasás la foto?» no trae el producto
            // por sí solo. Van DESPUÉS de la búsqueda actual, sin repetidos, hasta CARRIED_MAX en total.
            //
            // Misión agente-cierre-referencial-articulos-acordados: además se recuperan los productos que ya se le
            // OFRECIERON al cliente en cualquier respuesta anterior (aunque hayan sido varios turnos atrás), cada uno
            // en su sección: con stock («acordados») y sin stock. Así «1 de cada uno» o «los dos» no depende de que la
            // búsqueda de la última frase vuelva a traerlos.
            $agreed_articles   = [];
            $sold_out_articles = [];
            $carried_articles  = [];
            // R4a: nota interna del turno con lo que confirmó una persona del comercio ('' si nada).
            $human_note        = '';
            if ($chat->exists) {
                $agreed_articles = WhatsappTurnCatalogHelper::agreed_articles($history, (int) $chat->user_id);
                // Modo estricto: igual que los arrastrados, sólo lo que es mix o combo (consistencia con el ticket 190).
                if ($strict_mode) {
                    $agreed_articles = WhatsappAgentPromosHelper::keep_strict_articles($agreed_articles, $promos_layer['free_words']);
                }
                list($agreed_articles, $sold_out_articles) = WhatsappTurnCatalogHelper::split_sold_out($agreed_articles);

                // R4a (asistente-diario-20261215-b): lo que una persona del comercio confirmó en este chat («tenemos cuantos necesitas») vale más que el
                // stock del sistema. El artículo sale de la sección SIN STOCK y entra a los acordados; si el catálogo del turno no lo trae, se suma.
                // Ante cualquier falla el turno sigue como siempre.
                try {
                    $human_stock = WhatsappHumanStockHelper::confirmed_stock($chat);

                    if (! empty($human_stock['article_ids'])) {
                        $this->human_confirmed_ids = $human_stock['article_ids'];

                        $moved_articles = [];
                        $still_sold_out = [];
                        foreach ($sold_out_articles as $sold_out_article) {
                            if (in_array((int) $this->article_field($sold_out_article, 'id', 0), $this->human_confirmed_ids, true)) {
                                $moved_articles[] = $sold_out_article;
                            } else {
                                $still_sold_out[] = $sold_out_article;
                            }
                        }
                        $sold_out_articles = $still_sold_out;

                        // Confirmados que el catálogo del turno no trae por ninguna vía (su oferta quedó fuera de los últimos mensajes).
                        // En modo estricto de promos no se suma nada que no estuviera ya.
                        if (! $strict_mode) {
                            $present_ids = array_map(function ($article) {
                                return (int) $this->article_field($article, 'id', 0);
                            }, array_merge($articles, $agreed_articles, $moved_articles));

                            $missing_ids = array_values(array_diff($this->human_confirmed_ids, $present_ids));
                            $moved_articles = array_merge($moved_articles, WhatsappTurnCatalogHelper::carried_articles($missing_ids, [], (int) $chat->user_id));
                        }

                        $agreed_articles = array_merge($moved_articles, $agreed_articles);
                    }

                    $human_note = WhatsappHumanStockHelper::turn_note(array_values($human_stock['names']), $human_stock['quotes']);
                } catch (\Throwable $human_exception) {
                    $this->human_confirmed_ids = [];
                    $human_note                = '';
                    Log::channel('daily')->warning('WhatsappBotAiService: no se pudo aplicar el stock confirmado por una persona; el turno sigue como siempre.', [
                        'chat_id' => $chat->id,
                        'error'   => $human_exception->getMessage(),
                    ]);
                }

                // Ids acordados (con y sin stock): salen de la búsqueda dibujada y de los arrastrados para que cada
                // producto aparezca una sola vez, en su sección.
                $agreed_ids = array_map('intval', array_merge(
                    array_column(array_map(function ($article) {
                        return (array) $article;
                    }, $agreed_articles), 'id'),
                    array_column(array_map(function ($article) {
                        return (array) $article;
                    }, $sold_out_articles), 'id')
                ));

                // Búsqueda a dibujar: la completa menos lo que ya vive en la sección de acordados.
                $articles = array_values(array_filter($articles, function ($article) use ($agreed_ids) {
                    return ! in_array((int) $this->article_field($article, 'id', 0), $agreed_ids, true);
                }));

                // La búsqueda por ítem puede traer más de RAG_LIMIT: se recorta la cola (la unión está en ronda,
                // así que se conserva primero lo de cada ítem) para que búsqueda + acordados + agotados <= CARRIED_MAX.
                $articles = array_slice($articles, 0, max(self::RAG_LIMIT, WhatsappTurnCatalogHelper::CARRIED_MAX - count($agreed_articles) - count($sold_out_articles)));

                $carried_articles = WhatsappTurnCatalogHelper::carried_articles(
                    WhatsappTurnCatalogHelper::previous_catalog_article_ids($history),
                    array_merge($agreed_ids, array_map('intval', array_column(array_map(function ($article) {
                        return (array) $article;
                    }, $articles), 'id'))),
                    (int) $chat->user_id
                );
                // Tope total del catálogo: búsqueda + acordados (con y sin stock) + arrastrados <= CARRIED_MAX.
                $carried_articles = array_slice($carried_articles, 0, max(0, WhatsappTurnCatalogHelper::CARRIED_MAX - count($articles) - count($agreed_articles) - count($sold_out_articles)));
                // Modo estricto: tampoco se arrastran los productos del turno anterior que no son mix ni combo.
                if ($strict_mode) {
                    $carried_articles = WhatsappAgentPromosHelper::keep_strict_articles($carried_articles, $promos_layer['free_words']);
                }
            }

            // Todo lo que ve el modelo este turno y cuáles de esos artículos tienen foto (un solo criterio).
            $catalog_articles = array_merge($articles, $agreed_articles, $sold_out_articles, $carried_articles);
            $catalog_ids      = array_values(array_filter(array_map(function ($article) {
                return (int) $this->article_field($article, 'id', 0);
            }, $catalog_articles)));
            $photo_urls       = WhatsappTurnCatalogHelper::photo_urls_by_article_id($catalog_ids, (int) $chat->user_id);

            $system_prompt = $this->build_system_prompt($config, count(self::human_replies_texts($history)) > 0);
            // El `$config` viaja hasta el armado del payload porque ahí se decide si las
            // imágenes entrantes van como bloques de visión o como texto (`ai_vision_enabled`).
            // K1: el pedido que armó el sistema en su último detalle viaja como nota interna, para que «te faltó el rutini» se rearme desde los renglones.
            $order_note   = WhatsappOrderTotalHelper::previous_order_note($history, (int) $chat->user_id);
            $turn_block   = $order_note === '' ? $promos_layer['block'] : ($promos_layer['block'] === '' ? $order_note : $promos_layer['block'] . "\n\n" . $order_note);
            // K4: qué día y qué hora es en el comercio (y el horario de hoy y de mañana si está cargado), para no decir «mañana sábado» un miércoles.
            $fecha_note   = WhatsappContactoSinVentaHelper::nota_de_fecha_y_horario((int) $config->user_id, (string) $pending_customer_messages);
            $turn_block   = $fecha_note === '' ? $turn_block : ($turn_block === '' ? $fecha_note : $turn_block . "\n\n" . $fecha_note);
            // R4a: lo que confirmó una persona del comercio viaja como nota del turno (sin confirmaciones, el payload es el de siempre).
            $turn_block   = $human_note === '' ? $turn_block : ($turn_block === '' ? $human_note : $turn_block . "\n\n" . $human_note);
            // R12: quien le dijo al comercio que le cotiza y después pide algo como un cliente: se le contesta lo que pide, sin ofrecerle productos por las suyas.
            $cotiza_note  = $chat->exists && WhatsappContactoSinVentaHelper::cotiza_al_comercio($chat) ? WhatsappContactoSinVentaHelper::NOTA_DEL_TURNO_DE_QUIEN_COTIZA : '';
            $turn_block   = $cotiza_note === '' ? $turn_block : ($turn_block === '' ? $cotiza_note : $turn_block . "\n\n" . $cotiza_note);
            // R9: si el cliente pregunta qué sumar para el envío sin cargo y el sistema va a escribir cuánto falta, el modelo no nombra productos ni montos.
            $free_shipping_note = $this->nota_de_envio_sin_cargo($config, $chat, $history, (string) $pending_customer_messages);
            $turn_block   = $free_shipping_note === '' ? $turn_block : ($turn_block === '' ? $free_shipping_note : $turn_block . "\n\n" . $free_shipping_note);
            $messages = $this->build_messages_payload($history, $articles, $owner_user, $config, $carried_articles, $photo_urls, $turn_block, $strict_mode, $agreed_articles, $sold_out_articles);

            /*
             * Si el payload terminó llevando una foto (visión prendida y el cliente mandó una), se
             * vuelve a resolver pidiendo visión: con DeepSeek Pro elegido, ese turno va al modelo
             * que ve. Pro no ve imágenes y DeepSeek no avisa: contestaría sin mirar la foto.
             */
            if ($this->payload_lleva_imagen($messages)) {
                $con_vision = ModelosIaHelper::resolver($owner_user, ModelosIaHelper::TAREA_WHATSAPP, true);

                if (! is_null($con_vision)) {
                    $eleccion = $con_vision;
                }
            }

            $proveedor = $eleccion['proveedor'];
            $model     = $eleccion['modelo'];

            // El mismo payload para los dos proveedores; `thinking` solo viaja con DeepSeek.
            [$response, $model] = ProveedorIaHelper::pedir_mensaje($proveedor, self::TIMEOUT_SEGUNDOS, ProveedorIaHelper::agregar_thinking([
                'model'      => $model,
                'max_tokens' => 500,
                'system'     => $system_prompt,
                'messages'   => $messages,
            ], $eleccion['thinking']));

            if ($response->failed()) {
                Log::channel('daily')->error('WhatsappBotAiService: error HTTP de ' . ProveedorIaHelper::nombre_de($proveedor) . '.', [
                    'status' => $response->status(),
                    'body'   => substr($response->body(), 0, 500),
                ]);
                // Sin respuesta válida no hay consumo que imputar: se sale antes de registrar.
                return $this->empty_response('error_api');
            }

            $body = $response->json();

            // El registro va acá, con el body crudo todavía en la mano: `extract_text()` se
            // queda solo con el texto y descarta el bloque `usage`, así que después de esa
            // línea ya no queda de dónde sacar los contadores de tokens.
            AiTokenUsageHelper::registrar([
                'user_id'       => (int) $chat->user_id,
                'proceso'       => $proceso,
                'body'          => is_array($body) ? $body : [],
                'proveedor'     => $proveedor,
                'modelo'        => $model,
                'auth_user_id'  => $auth_user_id,
                'referencia_id' => $chat->exists ? (int) $chat->id : null,
            ]);

            $texto_del_modelo = $this->extract_text($body);

            // J6 (asistente-diario-20261209): [BUSCAR:…] → buscar y volver a llamar; promesa de verificar → un reintento. Hasta 3 llamadas.
            $reintento_por_promesa = false;
            $estado_de_llamadas = null;
            $texto_del_modelo = $this->completar_busquedas_y_promesas($texto_del_modelo, $messages, $system_prompt, $eleccion, $model, $chat, $proceso, $auth_user_id, $owner_user, $reintento_por_promesa, $estado_de_llamadas);

            // R4b (asistente-diario-20261215-b): el cliente pidió el importe y la respuesta salió sin la marca [TOTAL:…]: UN reintento pidiéndola.
            $texto_del_modelo = $this->reintentar_con_el_importe($texto_del_modelo, $estado_de_llamadas, $system_prompt, $eleccion, $chat, $proceso, $auth_user_id, $history, $catalog_articles, $agreed_articles);

            // K1: la marca [TOTAL:...] se saca ANTES que las demás (split_markers borraría una marca desconocida sin procesarla) y,
            // con marca, el modelo no puede dejar un total suyo escrito: el único número es el del sistema.
            $total_del_pedido = WhatsappOrderTotalHelper::extract_marker($texto_del_modelo);
            if ($total_del_pedido['hubo_marca']) {
                $texto_del_modelo = WhatsappOrderTotalHelper::strip_model_totals($total_del_pedido['texto']);
                // Armando un pedido los enlaces del catálogo sobran: salen salvo que el cliente haya pedido el link (soporte-t190-m64).
                $texto_del_modelo = WhatsappOrderRetentionHelper::strip_unrequested_links($texto_del_modelo, (string) $pending_customer_messages);
            }

            // Regla de venta (misión agente-regla-de-venta): con regla cargada el sistema saca del texto la marca
            // [CONSULTA:regla de venta] ANTES de las marcas de seguimiento (así no deriva); sin regla, el texto es el de siempre.
            $venta = $this->sales_rule_text($config) !== ''
                ? $this->quitar_marca_de_venta($texto_del_modelo)
                : ['texto' => $texto_del_modelo, 'marco' => false, 'otra_marca' => false];
            $resultado        = $this->split_markers($venta['texto']);

            // ¿El modelo escribió la marca de consulta de cotizar envío? Se mira en el texto crudo porque
            // `split_markers` descarta la consulta cuando también hay un [PEDIDO:…] (el pedido gana).
            $modelo_marco_envio = (bool) preg_match('/\[\s*C\s*O\s*N\s*S\s*U\s*L\s*T\s*A\s*:[^\]]*cotizar\s+env[ií]o/iu', $texto_del_modelo);

            // J6: tras el reintento el texto sigue prometiendo: el chat ya queda en consulta (red de seguridad de split_markers) y el texto lo dice.
            if ($reintento_por_promesa && $resultado['follow_up'] === WhatsappChat::FOLLOW_UP_CONSULTA && $this->promises_without_a_later($resultado['body'])
                && mb_strpos($resultado['body'], self::ANOTADO_PHRASE) === false) {
                $resultado['body'] = rtrim($resultado['body']) . "\n\n" . self::ANOTADO_PHRASE;
            }

            // Defensa barata: si el modelo repite el rótulo del historial en su texto, el cliente no lo tiene que ver.
            if (strpos($resultado['body'], self::HUMAN_REPLY_LABEL) !== false) {
                $resultado['body'] = trim((string) preg_replace('/' . preg_quote(self::HUMAN_REPLY_LABEL, '/') . '\s*/u', '', $resultado['body']));
            }

            // Las marcas [FOTO:...] se resuelven contra el catálogo de ESTE turno (art<ID> o bar_code), nunca
            // contra toda la base; un artículo sin foto cargada no pasa (sale como texto, sin inventar).
            $resultado['photo_article_ids'] = array_values(array_filter(
                WhatsappTurnCatalogHelper::resolve_photo_article_ids($resultado['bar_codes'], $catalog_articles),
                function ($article_id) use ($photo_urls) {
                    return isset($photo_urls[$article_id]);
                }
            ));
            $resultado['catalog_article_ids'] = array_slice($catalog_ids, 0, WhatsappTurnCatalogHelper::CARRIED_MAX);

            // Opción por negocio, apagada de fábrica: sin ella no se llama al filtro y el resultado es el de siempre.
            // Va acá, en el único lugar que produce el texto, para cubrir al job, a «Sugerir respuesta» y al
            // simulador sin que ninguno tenga que acordarse.
            if ($this->filters_shipping_quotes($config)) {
                $resultado = $this->derivar_cotizacion($resultado, $chat, self::human_replies_texts($history), $this->shipping_rule_text($config));
            }

            // La derivación deja sus frases en una clave interna: se consume acá para decidir si se habló de envío y no sale del método.
            $frases_derivadas = isset($resultado['frases_derivadas']) ? (array) $resultado['frases_derivadas'] : [];
            unset($resultado['frases_derivadas']);
            $se_hablo_de_envio = WhatsappOrderRetentionHelper::talks_about_shipping($frases_derivadas, (string) $pending_customer_messages);

            // Regla de envío del comercio (misión asistente-diario-20261128-envio): la agrega el SISTEMA, literal y
            // DESPUÉS del filtro (así no se filtra), cuando el cliente pregunta por envío. El modelo no habla de costos.
            // R9: primero se calcula lo que falta para el envío sin cargo y se limpia el texto del modelo (ANTES de cualquier bloque del sistema).
            list($resultado, $envio_sin_cargo) = $this->preparar_envio_sin_cargo($resultado, $config, $chat, $history, $total_del_pedido, (string) $pending_customer_messages);

            // Si ya va el bloque nuevo con la regla, no se repite el bloque «Nuestra regla de envío:».
            if (is_null($envio_sin_cargo)) {
                $resultado = $this->agregar_regla_de_envio($resultado, $config, $history, $modelo_marco_envio, $chat, $se_hablo_de_envio);
            }

            // Regla de venta del comercio (misión agente-regla-de-venta): la agrega el SISTEMA, literal, después del
            // bloque de envío, cuando el modelo marcó que el cliente preguntó cómo se vende.
            $resultado = $this->agregar_regla_de_venta($resultado, $config, $history, $venta['marco'], $venta['otra_marca'], $chat);

            // R9 (asistente-diario-20261215-b): cuánto falta para el envío sin cargo y qué sumar, calculado por el SISTEMA, antes del «Detalle del pedido:».
            if (! is_null($envio_sin_cargo)) {
                $resultado = $this->agregar_envio_sin_cargo($resultado, $envio_sin_cargo);
            }

            // K1: el detalle y el subtotal del pedido, escritos por el sistema DESPUÉS del filtro (no se filtran).
            if ($total_del_pedido['hubo_marca']) {
                $resultado = $this->agregar_total_del_pedido($resultado, $total_del_pedido, (int) $chat->user_id, $owner_user, [
                    'customer'      => (string) $pending_customer_messages,
                    'promos_block'  => (string) $promos_layer['block'],
                    'model'         => (string) $texto_del_modelo,
                    'catalog_names' => array_map(function ($article) {
                        return (string) $this->article_field($article, 'name', '');
                    }, $catalog_articles),
                ], $history, (int) $chat->id);
            }

            if ($resultado['body'] === '') {
                // El modelo contestó, pero la respuesta entera eran marcadores ([FOTO:...] y/o una marca de
                // seguimiento): no queda texto para un consumidor que espera un cuerpo (el botón "Sugerir
                // respuesta"). El bar_code se preserva con el `+`: GenerateWhatsappAiReplyJob sigue pudiendo
                // mandar la foto sola, que para ESE consumidor es un resultado válido y no un error.
                // 'solo_foto' solo si hay foto de verdad; sin foto y sin texto es 'sin_texto' (antes se decía
                // «solo la foto» también cuando lo único que había era una marca de seguimiento).
                $motivo = $resultado['bar_code'] !== '' ? 'solo_foto' : 'sin_texto';
                Log::channel('daily')->warning('WhatsappBotAiService: la respuesta del modelo no trajo texto para el cliente (' . $motivo . ').', [
                    'chat_id' => $chat->id,
                ]);
                return $resultado + ['motivo' => $motivo];
            }

            return $resultado + ['motivo' => ''];
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('WhatsappBotAiService: excepción al generar respuesta.', [
                'chat_id' => $chat->id,
                'error'   => $exception->getMessage(),
            ]);
            return $this->empty_response('excepcion');
        }
    }

    /**
     * 🔴 J6 (asistente-diario-20261209). Buscar ANTES de prometer. El agente es una llamada al modelo sin herramientas: «permítame
     * verificarlo y le confirmo» no tiene un «después» en el que verificar nada. Sobre la primera respuesta del modelo:
     *  1. si trae `[BUSCAR:<producto>]` (hasta 3), se busca cada término con la misma búsqueda híbrida del turno y se vuelve a llamar
     *     con un bloque «Resultado de la búsqueda» (UNA sola ronda de búsqueda: si la segunda vuelve a pedir [BUSCAR], no hay otra);
     *  2. si promete consultar o confirmar más tarde sin marcar una consulta (`promises_consulta`), UN reintento con una nota que le
     *     dice que conteste ahora o deje la consulta marcada.
     * Tope MODEL_CALLS_LIMIT llamadas por turno. Las marcas [BUSCAR…] se sacan siempre del texto que vuelve. Si una llamada falla, se
     * sigue con el texto que ya había.
     *
     * @param string $texto Texto de la primera respuesta del modelo.
     * @param array<int, array> $messages El payload de mensajes del turno (el último es del cliente).
     * @param string $system_prompt
     * @param array $eleccion Proveedor, modelo y thinking elegidos para el turno.
     * @param string $model Modelo de la primera llamada (por si el proveedor lo reemplaza).
     * @param WhatsappChat $chat
     * @param string $proceso Nombre con el que se imputa el gasto de tokens.
     * @param int|null $auth_user_id
     * @param \App\Models\User|null $owner_user
     * @param bool $reintento_por_promesa Salida: true si hubo el reintento por promesa.
     * @param array|null $estado_de_llamadas Salida (R4b): cuántas llamadas al modelo hubo en el turno (`llamadas`), el payload con el que se hizo la última (`mensajes`) y el modelo (`model`); sirve para un reintento más.
     *
     * @return string El texto final del modelo, sin marcas [BUSCAR].
     */
    private function completar_busquedas_y_promesas(string $texto, array $messages, string $system_prompt, array $eleccion, string $model, WhatsappChat $chat, $proceso, $auth_user_id, $owner_user, &$reintento_por_promesa, &$estado_de_llamadas = null): string
    {
        $llamadas          = 1;
        $busqueda_hecha    = false;
        $mensajes_actuales = $messages;

        while ($llamadas < self::MODEL_CALLS_LIMIT) {
            $terminos = $this->search_terms_of($texto);

            if (count($terminos) && ! $busqueda_hecha) {
                $busqueda_hecha = true;
                $nota           = $this->search_result_note($terminos, $chat, $owner_user);
            } elseif (! $reintento_por_promesa && ! preg_match('/\[\s*C\s*O\s*N\s*S\s*U\s*L\s*T\s*A\s*:/iu', $texto)
                && $this->promises_consulta($this->without_search_marks($texto))) {
                $reintento_por_promesa = true;
                $nota                  = self::PROMISE_RETRY_NOTE . ' Tu respuesta anterior fue: «' . mb_substr($this->without_search_marks($texto), 0, 300, 'UTF-8') . '»';
            } else {
                break;
            }

            // La nota va al final del último turno del cliente (el payload tiene que seguir terminando en un turno del cliente).
            $ultimo = count($mensajes_actuales) - 1;

            if ($ultimo < 0 || $mensajes_actuales[$ultimo]['role'] !== 'user') {
                $mensajes_actuales[] = ['role' => 'user', 'content' => $nota];
            } else {
                $mensajes_actuales[$ultimo]['content'] = $this->merge_turn_contents($mensajes_actuales[$ultimo]['content'], $nota, "\n\n");
            }

            [$response, $model] = ProveedorIaHelper::pedir_mensaje($eleccion['proveedor'], self::TIMEOUT_SEGUNDOS, ProveedorIaHelper::agregar_thinking([
                'model'      => $model,
                'max_tokens' => 500,
                'system'     => $system_prompt,
                'messages'   => $mensajes_actuales,
            ], $eleccion['thinking']));

            $llamadas++;

            if ($response->failed()) {
                Log::channel('daily')->warning('WhatsappBotAiService: falló la llamada de seguimiento (búsqueda o promesa); se sigue con la respuesta anterior.', [
                    'chat_id' => $chat->id,
                    'status'  => $response->status(),
                ]);
                break;
            }

            $cuerpo = $response->json();

            AiTokenUsageHelper::registrar([
                'user_id'       => (int) $chat->user_id,
                'proceso'       => $proceso,
                'body'          => is_array($cuerpo) ? $cuerpo : [],
                'proveedor'     => $eleccion['proveedor'],
                'modelo'        => $model,
                'auth_user_id'  => $auth_user_id,
                'referencia_id' => $chat->exists ? (int) $chat->id : null,
            ]);

            $nuevo = $this->extract_text($cuerpo);

            if ($nuevo === '') {
                break;
            }

            $texto = $nuevo;
        }

        $estado_de_llamadas = ['llamadas' => $llamadas, 'mensajes' => $mensajes_actuales, 'model' => $model];

        return $this->without_search_marks($texto);
    }

    /** R4b: la nota del reintento cuando el cliente pidió el importe y el modelo no escribió la marca [TOTAL:…]. */
    private const AMOUNT_RETRY_NOTE = '[Nota interna del sistema, el cliente no la ve] El cliente pidió el importe del pedido y tu respuesta no trae la marca [TOTAL:…]. Contestá lo mismo que antes, terminando con [TOTAL:art<Ref>x<cantidad>, ...] con todo lo que ya está definido del pedido (la Ref de cada producto del catálogo de arriba) y con ?<lo que pidió el cliente> por cada producto que todavía no está definido (la medida o la variante). No escribas importes ni sumes vos: el sistema agrega el detalle.';

    /**
     * R4b (asistente-diario-20261215-b). El cliente pidió el importe del pedido y el modelo contestó sin la marca [TOTAL:…]: el bloque «Detalle del
     * pedido:» lo arma el sistema SÓLO con la marca, y en Ferre Total (chat 139) tres respuestas seguidas salieron sin ningún importe. Si el pedido de
     * importe está abierto (`amount_request_is_open`), no hay marca y hay algún producto acordado o nombrado, se hace UNA llamada más pidiendo la misma
     * respuesta terminada en la marca.
     *
     * Del reintento se toma ÚNICAMENTE la marca, y sólo si trae al menos un renglón `art` activo del dueño; si no, sale la original (un falso positivo
     * del detector cuesta una llamada y nunca cambia el mensaje). Respeta el tope MODEL_CALLS_LIMIT de llamadas por turno. Ante cualquier falla, el texto original.
     *
     * @param string $texto Texto del modelo hasta acá (ya sin [BUSCAR]).
     * @param array|null $estado Lo que dejó `completar_busquedas_y_promesas()`: `llamadas`, `mensajes` y `model`. Null = no hay con qué reintentar.
     * @param string $system_prompt
     * @param array $eleccion Proveedor, modelo y thinking elegidos para el turno.
     * @param WhatsappChat $chat
     * @param string $proceso Nombre con el que se imputa el gasto de tokens.
     * @param int|null $auth_user_id
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history Historial del turno.
     * @param array<int, array|object> $catalog_articles Todo lo que vio el modelo este turno.
     * @param array<int, array|object> $agreed_articles Los productos ya ofrecidos al cliente con stock.
     *
     * @return string El texto original; si el reintento se aceptó, con la marca [TOTAL:…] del reintento al final (sólo la marca).
     */
    private function reintentar_con_el_importe(string $texto, $estado, string $system_prompt, array $eleccion, WhatsappChat $chat, $proceso, $auth_user_id, $history, array $catalog_articles, array $agreed_articles): string
    {
        try {
            if (! $chat->exists || ! is_array($estado) || (int) $estado['llamadas'] >= self::MODEL_CALLS_LIMIT) {
                return $texto;
            }

            // Ya trae la marca (aunque sea mal): el flujo de siempre se encarga.
            if (preg_match('/\[\s*T\s*O\s*T\s*A\s*L\s*:/iu', $texto) || ! WhatsappOrderTotalHelper::amount_request_is_open($history)) {
                return $texto;
            }

            // Algún producto acordado (ya ofrecido con stock) o nombrado en el texto del modelo; si no hay ninguno no hay qué cotizar.
            $hay_producto = ! empty($agreed_articles);
            foreach ($catalog_articles as $catalog_article) {
                if (! $hay_producto && WhatsappTurnCatalogHelper::mentions_article($texto, $catalog_article)) {
                    $hay_producto = true;
                }
            }

            if (! $hay_producto) {
                return $texto;
            }

            // El texto original COMPLETO: el modelo tiene que poder repetirlo tal cual (de su respuesta sólo se toma la marca).
            $nota = self::AMOUNT_RETRY_NOTE . ' Tu respuesta anterior fue: «' . $texto . '»';

            // La nota va al final del último turno del cliente (el payload tiene que seguir terminando en un turno del cliente).
            $mensajes = $estado['mensajes'];
            $ultimo   = count($mensajes) - 1;

            if ($ultimo < 0 || $mensajes[$ultimo]['role'] !== 'user') {
                $mensajes[] = ['role' => 'user', 'content' => $nota];
            } else {
                $mensajes[$ultimo]['content'] = $this->merge_turn_contents($mensajes[$ultimo]['content'], $nota, "\n\n");
            }

            [$response, $model] = ProveedorIaHelper::pedir_mensaje($eleccion['proveedor'], self::TIMEOUT_SEGUNDOS, ProveedorIaHelper::agregar_thinking([
                'model'      => $estado['model'],
                'max_tokens' => 500,
                'system'     => $system_prompt,
                'messages'   => $mensajes,
            ], $eleccion['thinking']));

            if ($response->failed()) {
                Log::channel('daily')->warning('WhatsappBotAiService: falló el reintento por importe pedido sin marca; sale la respuesta original.', [
                    'chat_id' => $chat->id,
                    'status'  => $response->status(),
                ]);

                return $texto;
            }

            $cuerpo = $response->json();

            AiTokenUsageHelper::registrar([
                'user_id'       => (int) $chat->user_id,
                'proceso'       => $proceso,
                'body'          => is_array($cuerpo) ? $cuerpo : [],
                'proveedor'     => $eleccion['proveedor'],
                'modelo'        => $model,
                'auth_user_id'  => $auth_user_id,
                'referencia_id' => (int) $chat->id,
            ]);

            $nuevo = $this->without_search_marks($this->extract_text($cuerpo));
            $marca = WhatsappOrderTotalHelper::extract_marker($nuevo);

            // Se acepta sólo con la marca y al menos un renglón que sea un artículo activo del dueño.
            $ids = array_map(function ($renglon) {
                return (int) $renglon['id'];
            }, $marca['renglones']);

            $validos = empty($ids) ? 0 : \Illuminate\Support\Facades\DB::table('articles')
                ->where('user_id', (int) $chat->user_id)->where('status', 'active')->whereNull('deleted_at')->whereIn('id', $ids)->count();

            Log::channel('daily')->info('WhatsappBotAiService: reintento por importe pedido sin marca.', [
                'chat_id'  => $chat->id,
                'aceptado' => $marca['hubo_marca'] && $validos > 0,
            ]);

            if (! ($marca['hubo_marca'] && $validos > 0)) {
                return $texto;
            }

            // De la respuesta del reintento se toma ÚNICAMENTE la marca [TOTAL:…]: el texto y las demás marcas ([CONSULTA:…], fotos…) son los de la original.
            $piezas = [];
            foreach ($marca['renglones'] as $renglon) {
                $piezas[] = 'art' . (int) $renglon['id'] . 'x' . (int) $renglon['cantidad'];
            }
            foreach ($marca['pendientes'] as $pendiente) {
                $piezas[] = '?' . $pendiente;
            }

            return rtrim($texto) . "\n[TOTAL:" . implode(', ', $piezas) . ']';
        } catch (\Throwable $exception) {
            Log::channel('daily')->warning('WhatsappBotAiService: falló el reintento por importe pedido sin marca; sale la respuesta original.', [
                'chat_id' => $chat->id,
                'error'   => $exception->getMessage(),
            ]);

            return $texto;
        }
    }

    /** La nota que acompaña al reintento por una promesa de verificar (J6). */
    private const PROMISE_RETRY_NOTE = '[Nota interna del sistema, el cliente no la ve] No existe un «después»: no podés volver a escribirle por tu cuenta ni verificar nada más tarde. Si lo que pidió no está en el catálogo de arriba, respondé sólo con [BUSCAR:<producto>] (una línea por producto) y el sistema te vuelve a llamar con lo que encuentre. Si está, contestá AHORA con lo que ves (precio y stock). Si hace falta que una persona lo confirme, decile que «Quedó anotado para confirmártelo por este chat.» y terminá con [CONSULTA:<qué hay que confirmar>]. No prometas verificar, consultar ni confirmar después.';

    /**
     * J6. Los productos que el modelo pidió buscar con [BUSCAR:…] (hasta SEARCH_TERMS_LIMIT, sin repetidos ni vacíos).
     *
     * @param string $texto
     *
     * @return array<int, string>
     */
    private function search_terms_of(string $texto): array
    {
        if (! preg_match_all(self::SEARCH_MARKER_PATTERN, $texto, $encontrados)) {
            return [];
        }

        $terminos = [];

        foreach ($encontrados[1] as $termino) {
            $termino = trim((string) preg_replace('/\s+/u', ' ', $termino));

            if (mb_strlen($termino, 'UTF-8') >= 2 && ! in_array($termino, $terminos, true)) {
                $terminos[] = mb_substr($termino, 0, 80, 'UTF-8');
            }
        }

        return array_slice($terminos, 0, self::SEARCH_TERMS_LIMIT);
    }

    /**
     * J6. El texto sin las marcas [BUSCAR…] (y recortado, que es como queda lo que va al cliente).
     *
     * @param string $texto
     *
     * @return string
     */
    private function without_search_marks(string $texto): string
    {
        $limpio = preg_replace(self::SEARCH_MARKER_PATTERN, '', $texto);

        return is_null($limpio) ? $texto : trim($limpio);
    }

    /**
     * J6. El bloque «Resultado de la búsqueda» con los artículos que encontró la búsqueda híbrida del turno para cada término, más la
     * consigna de qué hacer con ellos.
     *
     * @param array<int, string> $terminos
     * @param WhatsappChat $chat
     * @param \App\Models\User|null $owner_user
     *
     * @return string
     */
    private function search_result_note(array $terminos, WhatsappChat $chat, $owner_user): string
    {
        $secciones = [];

        foreach ($terminos as $termino) {
            $encontrados = (new ArticleEmbeddingService())->search_hybrid_articles($termino, (int) $chat->user_id, self::SEARCH_RESULTS_PER_TERM)->all();

            $secciones[] = 'Buscaste «' . $termino . '»:' . "\n" . $this->build_catalog_block(array_slice($encontrados, 0, self::SEARCH_RESULTS_PER_TERM), $owner_user);
        }

        return '[Nota interna del sistema, el cliente no la ve] Resultado de la búsqueda que pediste:' . "\n" . implode("\n\n", $secciones) . "\n"
            . 'Contestale ahora al cliente: si el producto está, su precio y stock; si hay parecidos que sirven, ofrecelos; si no está, decí que no lo encontrás cargado. Si hace falta que una persona lo confirme, terminá con [CONSULTA:<qué hay que confirmar>]. No uses [BUSCAR] otra vez ni prometas verificar después.';
    }

    /**
     * Saca del cuerpo las oraciones que cotizan un envío o un total (`CotizacionEnvioGuardHelper`) y deja el chat
     * como consulta para el equipo. El pedido gana a la consulta, igual que en `split_markers()`: con un
     * `[PEDIDO]` el seguimiento queda 'pedido' y la nota suma el aviso.
     *
     * 🔴 La nota del modelo se recorta, no el aviso: si el detalle ya llena el tope, lo que se pierde son los
     * últimos caracteres del detalle, nunca «cotizar envío y total».
     *
     * @param array{body: string, bar_code: string, follow_up: string, follow_up_note: string} $resultado
     * @param array<int, string> $human_replies Lo que escribió una persona del negocio en este chat (P8b): lo que
     *                                          el filtro no puede sacar porque ya lo dijo el comercio.
     *
     * @param string $regla La regla de envío del comercio (J5): los montos que ella dice literalmente no se derivan.
     *
     * @return array{body: string, bar_code: string, follow_up: string, follow_up_note: string}
     */
    private function derivar_cotizacion(array $resultado, WhatsappChat $chat, array $human_replies = [], string $regla = ''): array
    {
        $revision = CotizacionEnvioGuardHelper::revisar($resultado['body'], $human_replies, $regla);

        if (! $revision['derivo']) {
            return $resultado;
        }

        Log::channel('daily')->info('WhatsappBotAiService: se derivó una cotización de envío o total al equipo.', [
            'chat_id' => $chat->id,
            'frases'  => $revision['frases'],
        ]);

        // Clave interna: las oraciones que el filtro sacó (las del cuerpo original que ya no están en el nuevo) las consume
        // `generar_respuesta` para decidir si el bloque de envío corresponde, y se quita. `revisar()` sólo informa CUÁNTAS sacó.
        $resultado['frases_derivadas'] = [];
        foreach (preg_split('/(?<=[.!?])\s+|\R/u', (string) $resultado['body'], -1, PREG_SPLIT_NO_EMPTY) as $oracion) {
            if (mb_strpos((string) $revision['body'], trim($oracion)) === false) {
                $resultado['frases_derivadas'][] = trim($oracion);
            }
        }

        $resultado['body'] = $revision['body'];

        if ($resultado['follow_up'] === '') {
            $resultado['follow_up']      = WhatsappChat::FOLLOW_UP_CONSULTA;
            $resultado['follow_up_note'] = self::COTIZACION_NOTA;

            return $resultado;
        }

        $nota = $resultado['follow_up_note'];
        if ($nota === '') {
            $resultado['follow_up_note'] = self::COTIZACION_NOTA;

            return $resultado;
        }

        $sufijo = ' · ' . mb_strtolower(self::COTIZACION_NOTA, 'UTF-8');
        $cupo   = self::FOLLOW_UP_NOTE_LIMIT - mb_strlen($sufijo, 'UTF-8');
        if (mb_strlen($nota, 'UTF-8') > $cupo) {
            $nota = rtrim(mb_substr($nota, 0, $cupo, 'UTF-8')) . '…';
        }
        $resultado['follow_up_note'] = $nota . $sufijo;

        return $resultado;
    }

    /**
     * Parte la respuesta cruda del modelo en el cuerpo que va a leer el cliente y TODO lo que el modelo
     * marcó aparte: el código de barras de `[FOTO:...]` y el seguimiento de `[PEDIDO:…]` /
     * `[CONSULTA:…]` (misión senal-pedidos-y-consultas-del-agente).
     *
     * 🔴 CUALQUIER COSA QUE EL SISTEMA LE PIDIÓ AL MODELO ESCRIBIR COMO MARCA SALE DEL TEXTO, PASE LO QUE
     * PASE. En orden:
     *  1. Las marcas de seguimiento se sacan de CUALQUIER lugar (medio del texto, minúscula, sin cerrar,
     *     envueltas en markdown) y recién después se corta la cola. Pueden venir con `[FOTO:…]` en cualquier
     *     orden: sacarlas primero deja la foto al final en los dos órdenes.
     *  2. La cola se limpia de a una, hasta seis vueltas y en cualquier orden: `[FOTO:…]` (también mal escrita:
     *     `[http://FOTO:…]`, `FOTO:…` sin corchetes), una marca inventada por el modelo (`[CUOTA:…]`, `[CU]`), un
     *     corchete cortado a mitad de camino (`[C`) o una última línea que no es una marca pero tampoco texto para
     *     el cliente (`stray_last_line()`: línea entera entre corchetes, `[COSAS] razonamiento…`, un código de
     *     barras suelto). Una marca inventada pegada después de la foto no se lleva la foto.
     *  3. Guarda de coherencia: si la respuesta es pura cortesía y no compromete nada
     *     (`FOLLOW_UP_COURTESY_PATTERN` sin `FOLLOW_UP_COMMITMENT_PATTERN`), la marca se descarta (igual se saca
     *     del texto). Erra hacia el lado seguro: ante la duda, la marca se conserva.
     *  4. Red de seguridad: si el texto promete «lo consulto y te confirmo» y el modelo no marcó, se marca
     *     'consulta' (`CONSULTA_PROMISE_PATTERN`).
     *
     * Si vienen las dos marcas, gana `pedido` (es lo más caro de perder). Con más de una del mismo tipo se
     * queda la primera. Sin ninguna marca el texto sale byte por byte como antes de esta funcionalidad.
     *
     * @param string $texto Respuesta cruda del modelo, con marcadores o sin ellos.
     *
     * @return array{body: string, bar_code: string, bar_codes: array<int,string>, follow_up: string, follow_up_note: string}
     *         `bar_code` es el código marcado más cercano al final (compatibilidad); `bar_codes` son TODOS, en
     *         el orden en que el modelo los escribió (ticket 172: hasta 4 fotos por respuesta).
     */
    private function split_markers(string $texto): array
    {
        $follow_up      = '';
        $follow_up_note = '';

        // true si se sacó alguna marca de seguimiento: solo entonces se recorta el cuerpo (una marca que iba
        // primera deja un espacio o un salto de línea al principio).
        $saco_marca = false;

        // `preg_replace_callback` devuelve null si el motor de expresiones falla (texto no UTF-8, por
        // ejemplo): en ese caso se sigue con el texto tal cual, sin marcas, que es como andaba antes.
        $cuerpo = preg_replace_callback(
            self::FOLLOW_UP_MARKER_PATTERN,
            function ($matches) use (&$follow_up, &$follow_up_note, &$saco_marca) {
                $saco_marca = true;
                // Sin los espacios entre letras (`C O N S U L T A` → `consulta`).
                $tipo = mb_strtolower((string) preg_replace('/\s+/', '', $matches[1]), 'UTF-8');
                $nota = $this->clean_follow_up_note(isset($matches[2]) ? $matches[2] : '');

                // El pedido gana a la consulta; entre dos del mismo tipo, la primera.
                if ($follow_up === '' || ($follow_up === WhatsappChat::FOLLOW_UP_CONSULTA && $tipo === WhatsappChat::FOLLOW_UP_PEDIDO)) {
                    $follow_up      = $tipo;
                    $follow_up_note = $nota;
                }

                return '';
            },
            $texto
        );

        if (is_null($cuerpo)) {
            $cuerpo = $texto;
        } elseif ($saco_marca) {
            $cuerpo = trim($cuerpo);
        }

        // La cola, de a una y en cualquier orden. `split_photo_marker()` devuelve el texto tal cual (byte por
        // byte) cuando no hay foto, y `strip_tail_marker()` también cuando no hay nada que sacar.
        $bar_code  = '';
        // Todos los códigos de `[FOTO:...]` que se sacaron, del más cercano al final al más lejano (se invierte al terminar).
        $bar_codes = [];
        for ($vuelta = 0; $vuelta < 10; $vuelta++) {
            $foto = $this->split_photo_marker($cuerpo);

            // Se mira si el cuerpo CAMBIÓ y no si hay código: un `[FOTO:   ]` con el código en blanco es una
            // marca igual y tiene que salir del texto (con `bar_code` vacío, sin foto que adjuntar).
            if ($foto['body'] !== $cuerpo) {
                // Si hubiera más de una foto, se queda con la última (la más cercana al final).
                if ($bar_code === '') {
                    $bar_code = $foto['bar_code'];
                }
                if ($foto['bar_code'] !== '') {
                    $bar_codes[] = $foto['bar_code'];
                }
                $cuerpo = $foto['body'];
                continue;
            }

            $limpio = $this->strip_tail_marker($cuerpo, $follow_up, $bar_code);
            if ($limpio === $cuerpo) {
                break;
            }
            $cuerpo = $limpio;
        }

        // Guarda de coherencia: una respuesta que es pura cortesía y no compromete nada no puede dejar una marca.
        if ($follow_up !== '' && preg_match(self::FOLLOW_UP_COURTESY_PATTERN, $cuerpo) && ! preg_match(self::FOLLOW_UP_COMMITMENT_PATTERN, $cuerpo)) {
            Log::channel('daily')->info('WhatsappBotAiService: se descartó una marca de seguimiento en una respuesta que es solo cortesía.', [
                'follow_up' => $follow_up,
            ]);
            $follow_up      = '';
            $follow_up_note = '';
        }

        // Red de seguridad: el texto promete «lo consulto y te confirmo» pero el modelo no puso la marca.
        if ($follow_up === '' && $cuerpo !== '' && $this->promises_consulta($cuerpo)) {
            $follow_up = WhatsappChat::FOLLOW_UP_CONSULTA;
        }

        return [
            'body'           => $cuerpo,
            'bar_code'       => $bar_code,
            // Todos los códigos marcados, en el orden en que el modelo los escribió (el bucle sacó el último primero).
            'bar_codes'      => array_reverse($bar_codes),
            'follow_up'      => $follow_up,
            'follow_up_note' => $follow_up_note,
        ];
    }

    /**
     * Saca UNA marca inventada o un corchete cortado del final del cuerpo (ver `INVENTED_MARKER_PATTERN` y
     * `TRUNCATED_MARKER_PATTERN`). Si no hay ninguna devuelve el texto tal cual, byte por byte. Deja un
     * rastro en el log (acotado: es texto del modelo y puede traer datos del cliente) para poder contar cuán
     * seguido pasa.
     *
     * Y, si no hubo ninguna de las dos, una última línea que no es una marca pero tampoco es texto para el
     * cliente (`stray_last_line()`).
     *
     * @param string $cuerpo
     * @param string $follow_up Tipo de la marca de seguimiento que ya se sacó (o vacío); también va al log.
     * @param string $bar_code  Código de la foto que ya se sacó (o vacío).
     *
     * @return string
     */
    private function strip_tail_marker(string $cuerpo, string $follow_up, string $bar_code = ''): string
    {
        foreach ([self::INVENTED_MARKER_PATTERN, self::TRUNCATED_MARKER_PATTERN] as $patron) {
            if (! preg_match($patron, $cuerpo, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            Log::channel('daily')->info('WhatsappBotAiService: el modelo dejó una marca interna inventada o cortada, se saca del texto.', [
                'marca'     => mb_substr(trim($matches[0][0]), 0, 60, 'UTF-8'),
                'follow_up' => $follow_up,
            ]);

            return rtrim(substr($cuerpo, 0, $matches[0][1]));
        }

        $inicio = $this->stray_last_line($cuerpo, $follow_up !== '' || $bar_code !== '');
        if (! is_null($inicio)) {
            Log::channel('daily')->info('WhatsappBotAiService: el modelo dejó una última línea interna entre corchetes o un código suelto, se saca del texto.', [
                'marca'     => mb_substr(trim(substr($cuerpo, $inicio)), 0, 60, 'UTF-8'),
                'follow_up' => $follow_up,
            ]);

            return rtrim(substr($cuerpo, 0, $inicio));
        }

        return $cuerpo;
    }

    /**
     * Mira SOLO la última línea del cuerpo (ya sin las marcas válidas) y devuelve dónde empieza si es basura
     * interna del modelo que el cliente no tiene que leer, o null si no hay nada que sacar. Nunca toca texto del
     * medio: una línea rara con texto normal después se queda (preferimos dejar pasar una fuga rara a borrarle
     * información al cliente).
     *
     * Qué cuenta como basura (medido contra DeepSeek, ver `BARCODE_LINE_PATTERN` y las demás):
     *  1. Un código de barras de 13 dígitos solo en su línea, salvo que la línea de arriba lo presente
     *     («El código de barras es:», «Tu número de seguimiento es») o sea otro código de una lista que ya empezó con
     *     una presentación. Lo deja suelto un modelo que mezcla la foto con el texto.
     *  2. Una línea ENTERA entre corchetes (`[Carrusel de fotos…]`, `[Código de barras: …]`, `[Nosotros hoy…]`, también
     *     entre asteriscos), salvo que lleve un dato (un link, un precio, un número de pedido: `[Pedido #123]`) o que
     *     la línea de arriba también sea una línea entera entre corchetes (una lista de opciones, no una acotación).
     *  3. Una línea que EMPIEZA con un corchete y sigue con texto, sin datos en el corchete, cuando hay evidencia
     *     de que el modelo estaba improvisando:
     *       - etiqueta en mayúsculas (`[COSAS] El vendedor anterior había dicho… Hay que corregirlo…`): solo si es una
     *         etiqueta de «estoy trabajando» (`[CALCULANDO...]`) o si lo que sigue es razonamiento: prosa de varias
     *         oraciones y de al menos `REASONING_MIN_WORDS` palabras. Una etiqueta así se parece a lo que ponen los
     *         negocios (`[OFERTA]`, `[IMPORTANTE] Los precios no incluyen IVA. Consultá antes de venir.`), así que
     *         esos avisos, cortos, se quedan, haya marcas o no;
     *       - oración de al menos cuatro palabras (`[Hay algo más que estés buscando…?] Cualquier cosa…`): si la
     *         respuesta ya traía una marca válida o lo que sigue es prosa, y lo que sigue no lleva un dato (un link,
     *         un precio: `[Seguí tu pedido desde acá] https://…`). No se parece a nada que escriba un negocio.
     *     Límite conocido y aceptado: un aviso del negocio de 20 palabras o más en varias oraciones, detrás de una
     *     etiqueta en mayúsculas y en la última línea, se saca; el log (`marca`) deja contar cuán seguido pasa.
     *
     * Una respuesta que es UNA sola línea basura queda vacía (sin texto para el cliente): el job no manda nada y el
     * chat queda para que lo atienda una persona. Es preferible a mandarle los corchetes.
     *
     * @param string $cuerpo
     * @param bool   $hay_marcas true si la respuesta traía una marca de seguimiento o de foto válida.
     *
     * @return int|null Posición (en bytes) donde empieza el salto de línea anterior a la última línea, o 0.
     */
    private function stray_last_line(string $cuerpo, bool $hay_marcas)
    {
        $base = rtrim($cuerpo);
        if ($base === '') {
            return null;
        }

        $salto  = strrpos($base, "\n");
        $inicio = $salto === false ? 0 : $salto;
        $linea  = trim(substr($base, $salto === false ? 0 : $salto + 1));
        if ($linea === '') {
            return null;
        }

        // Las líneas de arriba, de la más cercana a la más lejana, para mirar de qué vienen acompañadas.
        $previas = $inicio === 0 ? [] : array_reverse(preg_split('/\n/', rtrim(substr($base, 0, $inicio))));

        if (preg_match(self::BARCODE_LINE_PATTERN, $linea)) {
            // Una lista de códigos: se sube hasta la primera línea que no es otro código para ver si ella los presenta.
            $presenta = '';
            foreach ($previas as $previa) {
                if (trim($previa) === '') {
                    continue;
                }
                if (! preg_match(self::BARCODE_LINE_PATTERN, trim($previa))) {
                    $presenta = $previa;
                    break;
                }
            }

            return preg_match(self::BARCODE_INTRO_PATTERN, $presenta) ? null : $inicio;
        }

        // Una línea entre corchetes envuelta en markdown (`*[Carrusel de fotos]*`) es la misma línea.
        $sin_markdown = preg_replace('/^[*_`]+|[*_`]+$/u', '', $linea);

        if (is_string($sin_markdown) && preg_match(self::BRACKET_LINE_PATTERN, $sin_markdown, $matches)) {
            if (preg_match(self::BRACKET_DATA_PATTERN, $matches[1])) {
                return null;
            }

            // Si la línea de arriba también es una línea entera entre corchetes, es una lista de opciones.
            if (isset($previas[0]) && preg_match(self::BRACKET_LINE_PATTERN, trim($previas[0]))) {
                return null;
            }

            return $inicio;
        }

        if (preg_match(self::BRACKET_LEAD_LINE_PATTERN, $linea, $matches)) {
            $corchete  = trim($matches[1]);
            $resto     = $matches[2];
            $palabras  = preg_split('/\s+/u', $corchete, -1, PREG_SPLIT_NO_EMPTY);
            $del_resto = preg_split('/\s+/u', $resto, -1, PREG_SPLIT_NO_EMPTY);

            if (preg_match(self::BRACKET_DATA_PATTERN, $corchete)) {
                return null;
            }

            $prosa = (bool) preg_match(self::MULTI_SENTENCE_PATTERN, $resto);

            // Una etiqueta en mayúsculas se parece a las que ponen los negocios (`[OFERTA]`, `[IMPORTANTE]`): se saca la
            // línea si es una etiqueta de «estoy trabajando» (`[CALCULANDO...]`) o si lo que sigue es razonamiento
            // largo (prosa de varias oraciones). Una marca válida en la misma respuesta NO alcanza.
            if (preg_match(self::UPPERCASE_TAG_PATTERN, $corchete)) {
                if (preg_match(self::PROGRESS_TAG_PATTERN, $corchete)) {
                    return $inicio;
                }

                return ($prosa && $del_resto !== false && count($del_resto) >= self::REASONING_MIN_WORDS) ? $inicio : null;
            }

            // Una oración entre corchetes no se parece a nada que escriba un negocio: alcanza con que el modelo ya
            // estuviera en modo marcas (o con la prosa), siempre que lo que sigue no lleve un dato (un link, un precio).
            if ($palabras !== false && count($palabras) >= 4 && ! preg_match(self::BRACKET_DATA_PATTERN, $resto)) {
                return ($hay_marcas || $prosa) ? $inicio : null;
            }
        }

        return null;
    }

    /**
     * Indica si el texto PROMETE averiguar y confirmar algo («lo consulto y te confirmo») en alguna oración que
     * no sea un ofrecimiento condicional. Es la red de seguridad de `split_markers()`.
     *
     * @param string $cuerpo Texto ya limpio de marcadores.
     *
     * @return bool
     */
    private function promises_consulta(string $cuerpo): bool
    {
        $oraciones = preg_split('/(?<=[.!?\n])\s+/u', $cuerpo);

        if ($oraciones === false) {
            return false;
        }

        foreach ($oraciones as $oracion) {
            if ((preg_match(self::CONSULTA_PROMISE_PATTERN, $oracion) || preg_match(self::CONSULTA_PROMISE_EXTENDED_PATTERN, $oracion))
                && ! preg_match(self::CONSULTA_CONDITIONAL_PATTERN, $oracion)) {
                return true;
            }
        }

        return false;
    }

    /**
     * J6. ¿El texto promete verificar o confirmar DESPUÉS con una forma que la red de seguridad clásica no reconocía («le confirmo», «en la
     * brevedad»)? Sólo esas se reintentan: la promesa clásica («lo consulto y te confirmo») sigue su camino de siempre (la marca [CONSULTA]).
     *
     * @param string $cuerpo
     *
     * @return bool
     */
    private function promises_without_a_later(string $cuerpo): bool
    {
        $oraciones = preg_split('/(?<=[.!?\n])\s+/u', $cuerpo);

        if ($oraciones === false) {
            return false;
        }

        foreach ($oraciones as $oracion) {
            if (preg_match(self::CONSULTA_PROMISE_EXTENDED_PATTERN, $oracion)
                && ! preg_match(self::CONSULTA_PROMISE_PATTERN, $oracion)
                && ! preg_match(self::CONSULTA_CONDITIONAL_PATTERN, $oracion)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deja el detalle de una marca de seguimiento listo para guardar y mostrar: una sola línea, sin
     * corchetes (que el modelo pudo anidar) y acotado a `FOLLOW_UP_NOTE_LIMIT` caracteres. Es texto que
     * armó un modelo a partir de lo que escribió un cliente: se muestra siempre como texto plano en la
     * pantalla (nunca como HTML) y acá se le saca lo que pueda confundir un renglón.
     *
     * @param string $nota
     *
     * @return string Cadena vacía si no quedó nada.
     */
    private function clean_follow_up_note(string $nota): string
    {
        $nota = trim((string) preg_replace('/\s+/u', ' ', str_replace(['[', ']'], '', $nota)));

        if (mb_strlen($nota, 'UTF-8') > self::FOLLOW_UP_NOTE_LIMIT) {
            $nota = rtrim(mb_substr($nota, 0, self::FOLLOW_UP_NOTE_LIMIT, 'UTF-8')) . '…';
        }

        return $nota;
    }

    /**
     * Parte la respuesta cruda del modelo en el cuerpo que va a leer una persona y el código de
     * barras que el agente marcó con `[FOTO:...]`.
     *
     * 🔴 EL MARCADOR SE SACA SIEMPRE, PASE LO QUE PASE. Este método no sabe si el artículo
     * existe, si tiene foto cargada ni si el texto entra en un epígrafe, y no le importa: la
     * degradación de la foto es "sale como texto normal", NUNCA "sale con el marcador a la
     * vista". Quien decide si la foto se adjunta es el job, y decide sobre el `bar_code` que
     * sale de acá, con el cuerpo ya limpio en la mano — así ningún camino de falla de la foto
     * (código inventado, artículo sin imagen, texto largo, base caída) puede devolver el
     * marcador al texto.
     *
     * El recorte es un `substr` hasta donde arranca el marcador y no un segundo `preg_replace`,
     * justamente porque acá no puede fallar nada: `PREG_OFFSET_CAPTURE` ya devolvió la posición
     * exacta en la misma pasada que encontró el marcador, así que cortar es aritmética y no hay
     * una segunda ejecución del motor de expresiones que pueda devolver null y dejarme sin
     * cuerpo. Los offsets son en bytes igual que `substr`, y `trim` solo saca espacios ASCII,
     * así que no parte un carácter multibyte.
     *
     * @param string $texto Respuesta cruda del modelo, con marcador o sin él.
     *
     * @return array{body: string, bar_code: string} `bar_code` vacío = el modelo no marcó
     *                                               ninguna foto, que es el 100% de las
     *                                               respuestas de antes de esta funcionalidad.
     */
    private function split_photo_marker(string $texto): array
    {
        if (preg_match(self::PHOTO_MARKER_PATTERN, $texto, $matches, PREG_OFFSET_CAPTURE)) {
            return [
                'body'     => trim(substr($texto, 0, $matches[0][1])),
                'bar_code' => trim((string) $matches[1][0]),
            ];
        }

        // La misma marca mal escrita en una línea propia al final (`[http://FOTO:…]`, `FOTO:…` sin corchetes, `[FOTO]`).
        // El código solo se aprovecha si tiene pinta de código: `[FOTO: ver abajo]` sale del texto pero no adjunta nada.
        if (preg_match(self::PHOTO_LOOSE_MARKER_PATTERN, $texto, $matches, PREG_OFFSET_CAPTURE)) {
            $codigo = '';
            foreach ([1, 2] as $grupo) {
                if (isset($matches[$grupo]) && trim((string) $matches[$grupo][0]) !== '') {
                    $codigo = trim((string) $matches[$grupo][0]);
                }
            }

            return [
                'body'     => trim(substr($texto, 0, $matches[0][1])),
                'bar_code' => preg_match('/^[\w\-]{3,40}$/u', $codigo) ? $codigo : '',
            ];
        }

        // Sin marcador no se toca nada: el texto sale byte por byte como lo devolvió el modelo.
        return ['body' => $texto, 'bar_code' => ''];
    }

    /**
     * "No hay respuesta", con la forma que devuelve `generate_response_with_photo()`.
     *
     * Existe para que los cortes tempranos de ese método (sin API key, historial vacío, error
     * HTTP, excepción) no tengan que repetir el literal.
     *
     * 🔴 `motivo` es el tercer campo que este docblock ya anticipaba ("si mañana el par gana un
     * tercer campo, se agrega en un solo lugar"): lo usa `WhatsappChatController::suggest()`
     * para distinguir un problema real (sin configurar, error de la API, excepción) de un
     * `''` legítimo (sin historial todavía) y devolverle al operador un mensaje que diga cuál
     * es, en vez de los dos casos indistinguibles que había antes. `generate_response()` (la
     * firma corta) y `GenerateWhatsappAiReplyJob` —el otro consumidor— siguen leyendo solo
     * `body`/`bar_code` y no se enteran de este campo: es aditivo para los dos.
     *
     * @param string $motivo Vacío en las cinco ramas fuera del array de abajo (no debería
     *                        pasar, pero un string vacío es un motivo inocuo). Valores usados:
     *                        'sin_configurar', 'sin_historial', 'error_api', 'excepcion',
     *                        'solo_foto', 'sin_texto'.
     * @return array{body: string, bar_code: string, follow_up: string, follow_up_note: string, motivo: string}
     */
    private function empty_response(string $motivo = ''): array
    {
        return [
            'body' => '', 'bar_code' => '', 'bar_codes' => [], 'follow_up' => '', 'follow_up_note' => '',
            // Aditivos de la misión del ticket 172: fotos resueltas y artículos que vio el modelo.
            'photo_article_ids' => [], 'catalog_article_ids' => [], 'motivo' => $motivo,
        ];
    }

    /**
     * Genera un resumen de la conversación (últimos 100 mensajes) para el endpoint
     * `summary`. Es una llamada aparte e independiente de `generate_response()`: no usa
     * personalidad, reglas fijas ni catálogo, solo una consigna fija de resumen. No
     * persiste nada — el caller solo devuelve el string al front.
     *
     * @param WhatsappChat $chat         Chat a resumir.
     * @param string       $proceso      Nombre con el que se imputa el gasto de tokens.
     * @param int|null     $auth_user_id Persona que pidió el resumen, o null si lo disparó
     *                                   un job automático.
     *
     * @return string Resumen generado, o cadena vacía si hubo un error o no hay mensajes.
     */
    public function generate_summary(WhatsappChat $chat, $proceso = 'whatsapp_resumen', $auth_user_id = null): string
    {
        try {
            /*
             * Acá no llega `$config`, así que el dueño —cuya elección de modelo del bot manda— se
             * resuelve por el `user_id` del chat. El resumen es texto puro: sin visión.
             */
            $eleccion = ModelosIaHelper::resolver(ModelosIaHelper::dueno_de($chat->user_id), ModelosIaHelper::TAREA_WHATSAPP);

            if (is_null($eleccion)) {
                Log::channel('daily')->warning('WhatsappBotAiService: sin clave de ningún proveedor de IA configurada (resumen).');
                return '';
            }

            $proveedor = $eleccion['proveedor'];

            $history = $this->fetch_recent_messages($chat, self::SUMMARY_HISTORY_LIMIT);
            if ($history->isEmpty()) {
                return '';
            }

            $transcript = $this->build_transcript($history);
            if ($transcript === '') {
                return '';
            }

            $model = $eleccion['modelo'];

            [$response, $model] = ProveedorIaHelper::pedir_mensaje($proveedor, self::TIMEOUT_SEGUNDOS, ProveedorIaHelper::agregar_thinking([
                'model'      => $model,
                'max_tokens' => 400,
                'system'     => self::SUMMARY_SYSTEM_PROMPT,
                'messages'   => [
                    ['role' => 'user', 'content' => "Conversación:\n{$transcript}"],
                ],
            ], $eleccion['thinking']));

            if ($response->failed()) {
                Log::channel('daily')->error('WhatsappBotAiService: error HTTP de ' . ProveedorIaHelper::nombre_de($proveedor) . ' (resumen).', [
                    'status' => $response->status(),
                    'body'   => substr($response->body(), 0, 500),
                ]);
                // Sin respuesta válida no hay consumo que imputar: se sale antes de registrar.
                return '';
            }

            $body = $response->json();

            // Mismo motivo que en generate_response(): el `usage` se lee del body crudo,
            // antes de que `extract_text()` se quede solo con el texto.
            AiTokenUsageHelper::registrar([
                'user_id'       => (int) $chat->user_id,
                'proceso'       => $proceso,
                'body'          => is_array($body) ? $body : [],
                'proveedor'     => $proveedor,
                'modelo'        => $model,
                'auth_user_id'  => $auth_user_id,
                'referencia_id' => (int) $chat->id,
            ]);

            return $this->extract_text($body);
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('WhatsappBotAiService: excepción al generar resumen.', [
                'chat_id' => $chat->id,
                'error'   => $exception->getMessage(),
            ]);
            return '';
        }
    }

    /**
     * ¿El mensaje lo escribió una PERSONA del negocio en este chat (y no el agente de IA ni el cliente)?
     * Sí si es saliente y su origen es manual, del celular o importado del historial, o si es un borrador de la IA
     * que una persona editó (`source = ia` con `sent_by_user_id`). Misión asistente-diario-20261128, P8b.
     *
     * @param WhatsappChatMessage $message
     *
     * @return bool
     */
    private static function is_human_reply(WhatsappChatMessage $message): bool
    {
        if ($message->direction !== 'out') {
            return false;
        }

        if (in_array((string) $message->source, ['manual', 'celular', 'historial'], true)) {
            return true;
        }

        return (string) $message->source === 'ia' && ! is_null($message->sent_by_user_id);
    }

    /**
     * Los textos de las respuestas que escribió una persona del negocio dentro del historial del turno.
     *
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history_messages
     *
     * @return array<int, string>
     */
    private static function human_replies_texts($history_messages): array
    {
        $texts = [];

        foreach ($history_messages as $message) {
            if (self::is_human_reply($message) && trim((string) $message->body) !== '') {
                $texts[] = trim((string) $message->body);
            }
        }

        return $texts;
    }

    /**
     * Le antepone el rótulo de «persona del negocio» al contenido de un turno (un texto, o la lista de bloques si
     * lleva una foto: entonces va como un bloque de texto al principio).
     *
     * @param string|array $content
     *
     * @return string|array
     */
    private function label_human_reply($content)
    {
        if (is_array($content)) {
            array_unshift($content, ['type' => 'text', 'text' => self::HUMAN_REPLY_LABEL]);

            return $content;
        }

        return self::HUMAN_REPLY_LABEL . ' ' . $content;
    }

    /**
     * Trae los últimos `$limit` mensajes del chat, en orden cronológico (el más viejo
     * primero), tal como los necesita el payload de `messages` de Anthropic.
     *
     * Quedan afuera los mensajes con `ai_status = 'a_confirmar'`: son respuestas generadas
     * que todavía esperan el visto bueno de una persona, o sea que el cliente nunca las
     * recibió. Si entraran al historial, la IA leería un 'out' que no existe para el
     * cliente y creería que ya contestó. Cuando se envían pasan a 'enviado' y recién ahí
     * aparecen acá.
     *
     * @param WhatsappChat $chat
     * @param int          $limit
     *
     * @return \Illuminate\Support\Collection<int, WhatsappChatMessage>
     */
    private function fetch_recent_messages(WhatsappChat $chat, int $limit)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where(function ($query) {
                $query->whereNull('ai_status')->orWhere('ai_status', '!=', 'a_confirmar');
            })
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * Junta el texto de todos los mensajes entrantes ('in', del cliente) consecutivos que
     * quedaron sin responder: recorre el historial de atrás para adelante y corta apenas se
     * topa con el primer 'out'. Es el texto que dispara la búsqueda RAG.
     *
     * No alcanza con quedarse con el último 'in' (que es lo que hacía antes): cuando el
     * cliente escribe "hola", "tenés tornillos" y "de 3 pulgadas" en tres mensajes seguidos,
     * el agente los contesta de una sola vez, así que el catálogo tiene que buscarse por los
     * tres juntos. Con solo el último, la consulta al RAG queda sin el producto.
     *
     * Que corte en el primer 'out' es a propósito: si el operador ya contestó a mano, no hay
     * nada pendiente y no tiene sentido traer catálogo para una consulta ya respondida.
     *
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history_messages
     *
     * @return string Vacío si el historial no termina en mensajes del cliente.
     */
    private function pending_customer_messages_body($history_messages): string
    {
        $bodies = [];

        for ($index = $history_messages->count() - 1; $index >= 0; $index--) {
            $message = $history_messages->get($index);

            if ($message->direction !== 'in') {
                break;
            }

            $body = trim((string) $message->body);
            if ($body !== '') {
                // Se recorre al revés, así que cada uno se apila adelante para devolverlos
                // en el orden en que el cliente los escribió.
                array_unshift($bodies, $body);
            }
        }

        if (count($bodies) > 0) {
            return implode("\n", $bodies);
        }

        // Repliegue: no hay entrantes sin responder porque el último mensaje del chat es
        // saliente. El agente automático nunca llega acá (su job se aborta si no hay nada
        // sin responder), pero el botón "Sugerir respuesta" SÍ: el operador lo puede tocar
        // después de haber contestado a mano. Sin este repliegue el RAG se quedaba sin
        // texto de búsqueda y la IA respondía con el catálogo vacío, o sea que agrupar los
        // mensajes habría roto una función que ya andaba. Se cae al último entrante del
        // historial, que es exactamente lo que se usaba antes de la agrupación.
        for ($index = $history_messages->count() - 1; $index >= 0; $index--) {
            $message = $history_messages->get($index);

            if ($message->direction !== 'in') {
                continue;
            }

            $body = trim((string) $message->body);
            if ($body !== '') {
                return $body;
            }
        }

        return '';
    }

    /**
     * Arma el system prompt final: personalidad configurable (o la default) primero,
     * después las habilidades configurables (si el dueño cargó alguna), reglas fijas no
     * negociables después, la consigna del marcador de foto, el nombre del negocio como
     * contexto adicional, el horario (si el admin lo empujó) y por último el objetivo de la
     * conversación (si el dueño eligió uno; `AgentObjectivePromptBuilder`). Entre la consigna de la foto y el
     * nombre del negocio va la consigna de las marcas de seguimiento (`FOLLOW_UP_RULE`, parte fija).
     *
     * 🔴 LA CONSIGNA DE LA FOTO VA DESPUÉS DE LAS REGLAS FIJAS Y NO ADENTRO DE ELLAS, aunque
     * las reglas fijas serían el lugar obvio. Dos motivos: una de esas reglas dice "texto
     * plano, sin markdown", y el marcador es exactamente lo contrario —un token con corchetes
     * que el modelo tiene que escribir literal—, así que meterlo en la misma lista lo deja
     * peleando contra su vecina de arriba; y este bloque explica un mecanismo del sistema
     * (algo que se saca del mensaje antes de mandarlo), no una restricción de qué se le puede
     * decir al cliente, que es de lo que hablan las reglas fijas.
     *
     * ⚠️ QUE EL MARCADOR NO SALGA NUNCA NO DEPENDE DE ESTE TEXTO. El prompt es una pedida, no
     * una garantía: el modelo puede escribir el marcador cuando no corresponde, escribirlo con
     * un código inventado, o no escribirlo nunca. Quien garantiza que el cliente jamás vea un
     * `[FOTO:...]` es `generate_response_with_photo()`, que lo saca del cuerpo SIEMPRE, exista o
     * no el artículo. Acá solo se le pide que lo ponga cuando tiene sentido.
     *
     * Por eso mismo la consigna se le manda igual a los dos consumidores y no solo al agente
     * automático: la sugerencia para el operador tiene que ser LA MISMA respuesta que habría
     * dado el agente (es lo que promete `suggest()`), y de todas formas el marcador nunca
     * sobrevive a la salida del service. Gatearlo por consumidor sería fingir una garantía que
     * no da el prompt y hacer que las dos respuestas dejen de ser comparables.
     *
     * @param WhatsappBotConfig $config
     * @param bool              $has_human_replies true si el historial del turno trae alguna respuesta que
     *                                             escribió una persona del negocio: suma HUMAN_REPLIES_RULE.
     *
     * @return string
     */
    private function build_system_prompt(WhatsappBotConfig $config, bool $has_human_replies = false): string
    {
        $personality = trim((string) $config->agent_personality);
        if ($personality === '') {
            $personality = self::DEFAULT_PERSONALITY;
        }

        // El marcador se pide en una línea sola y al final a propósito: así el texto que le
        // queda al cliente después de sacarlo termina prolijo, sin un corte en medio de una
        // oración. Y se aclara que no lo mencione, porque si no el modelo tiende a explicarle
        // al cliente que "te mando la foto con el código", que es ruido de implementación.
        $photo_rule = 'Cada producto del catálogo de abajo trae su Ref y dice si tiene Foto cargada (Foto: sí o Foto: no).'
            ."\n"
            .'Si el cliente te pide la foto de uno o varios productos, o si le estás recomendando UN producto puntual'
            .' que tiene Foto: sí, terminá tu respuesta con una línea por producto que diga exactamente'
            .' [FOTO:<Ref del producto>], sin ningún otro texto en esa línea. Como mucho 4 líneas así por respuesta.'
            ."\n"
            .'Esa línea es una marca interna del sistema: se saca del mensaje antes de mandárselo al cliente y'
            .' sirve para adjuntarle la foto del producto. No la menciones ni la expliques en el texto.'
            ."\n"
            .'Si el cliente pide la foto de un producto que dice Foto: no, decile que de ese producto no tenés una'
            .' foto cargada, sin prometer que se la mandás. Nunca pongas [FOTO:...] de un producto con Foto: no.';

        $blocks = [$personality];

        // Habilidades del agente IA (rubro, vocabulario, qué preguntar), texto libre del
        // dueño. A diferencia de la personalidad NO tiene default: si viene vacío no se
        // agrega nada al array, y el prompt queda idéntico al de antes de esta capa (garantía
        // de no-regresión para las empresas que no configuren nada).
        $skills = trim((string) $config->agent_skills);
        if ($skills !== '') {
            $blocks[] = $skills;
        }

        $blocks[] = self::FIXED_RULES;
        if ($has_human_replies) {
            $blocks[] = self::HUMAN_REPLIES_RULE;
        }
        $blocks[] = $photo_rule;
        // Fotos del cliente que no llegaron adjuntas (misión asistente-diario-20261208, I6): fija y antes de las capas opcionales.
        $blocks[] = self::CUSTOMER_PHOTO_RULE;
        $blocks[] = self::ALTERNATIVES_RULE;

        // Marcas de seguimiento (misión senal-pedidos-y-consultas-del-agente): es una parte FIJA del prompt, de
        // todos los negocios, con o sin objetivo («lo consulto y te confirmo» lo dice el agente de cualquiera), y
        // por eso va junto a la consigna de la foto y ANTES de las capas opcionales. 🔴 NO AL FINAL: las capas
        // opcionales (nombre del negocio, horario, objetivo) se suman siempre al final para que el prompt de antes
        // quede como prefijo del de después, byte por byte, y eso lo fijan `21_Horario_del_negocio_en_el_prompt_Test`
        // y `28_Objetivo_del_agente_Test`. Un bloque fijo al final los rompe a los dos.
        $blocks[] = self::FOLLOW_UP_RULE;
        // J6: buscar antes de prometer verificar (parte fija, junto a las marcas).
        $blocks[] = self::SEARCH_BEFORE_PROMISING_RULE;
        // K1: el total del pedido lo calcula el sistema (marca [TOTAL:...]).
        $blocks[] = self::ORDER_TOTAL_RULE;
        // L6/L7: a quien no es un cliente no se le vende, y una cortesía después de la despedida no se contesta con otra.
        $blocks[] = self::NOT_A_CUSTOMER_RULE;
        // R13: la medida pedida tiene que coincidir con la del producto que se ofrece (sólo consigna, sin guarda de texto).
        $blocks[] = self::MEASURE_MATCH_RULE;

        $business_name = $this->business_name($config);
        if ($business_name !== '') {
            $blocks[] = 'Nombre del negocio: '.$business_name.'.';
        }

        // Capa de contexto: horario del negocio empujado por admin-api (misión horarios-negocio-admin-sync).
        // Mismo criterio que agent_skills: si no hay dato, la capa NO se agrega y el prompt queda idéntico
        // al de antes. El horario es de la INSTANCIA (lo escribe solo el admin), por eso si el user del bot
        // no tiene fila propia se cae a la del owner de la instancia.
        $horarios = BusinessHoursReader::for_user_o_instancia((int) $config->user_id);

        $capa_horario = (new BusinessHoursPromptBuilder())->capa_de_horario($horarios);
        if ($capa_horario !== '') {
            $blocks[] = $capa_horario;
        }

        // Capa del objetivo de la conversación (misión objetivo-agente-whatsapp): qué tiene que buscar
        // el agente además de asesorar. Mismo criterio que las habilidades y el horario: sin objetivo
        // (NULL, valor desconocido u "Otro objetivo" sin texto) devuelve '' y la capa NO se agrega, así
        // el prompt queda idéntico al de antes. Va AL FINAL porque nombra el horario de arriba y usa sus
        // datos (dirección, tienda); el texto le recuerda que las reglas fijas siguen ganando.
        $capa_objetivo = (new AgentObjectivePromptBuilder())->capa_del_objetivo($config, $this->owner_user($config), $horarios);
        if ($capa_objetivo !== '') {
            $blocks[] = $capa_objetivo;
        }

        // Derivar cotizaciones de envío (misión truvari-envio-coherente v2): opcional, apagada de fábrica y AL
        // FINAL, como las otras capas opcionales, para que el prompt de antes quede como prefijo del de después.
        // Con una regla de envío cargada (misión asistente-diario-20261128-envio) el prompt es el de develop con el flag
        // encendido: COTIZACION_RULE tal cual y NADA de la regla. La regla no viaja al modelo: la agrega el sistema.
        if ($this->filters_shipping_quotes($config)) {
            $blocks[] = self::COTIZACION_RULE;
        }

        // Con regla cargada, una línea más: ante cualquier pregunta de envío el modelo marca la consulta y el sistema
        // le pasa la regla (`agregar_regla_de_envio`). Sin regla, el prompt es el de develop.
        if ($this->shipping_rule_text($config) !== '') {
            $blocks[] = self::SHIPPING_RULE_ASK_MARKER;
        }

        // Con regla de venta cargada, una línea más (la última): el modelo marca la consulta y el sistema agrega la regla.
        // Sin regla, el prompt es idéntico al de antes.
        if ($this->sales_rule_text($config) !== '') {
            $blocks[] = self::SALES_RULE_ASK_MARKER;
        }

        // J5 (asistente-diario-20261209): con una regla de envío que trae importes, la regla viaja al modelo en una capa AL FINAL (después
        // de todo lo de develop, que sigue siendo prefijo) para que diga el monto con su condición. Sin importes, nada cambia.
        $regla_de_envio = $this->shipping_rule_text($config);
        if ($regla_de_envio !== '' && CotizacionEnvioGuardHelper::tiene_importes($regla_de_envio)) {
            $blocks[] = self::SHIPPING_RULE_AMOUNTS_LAYER_HEAD . "\n" . $regla_de_envio . "\n\n" . self::SHIPPING_RULE_AMOUNTS_LAYER_RULES;
        }

        return implode("\n\n", $blocks);
    }

    /**
     * Línea que se suma al prompt cuando el comercio cargó regla de venta: el modelo no responde sobre cómo se vende,
     * marca la consulta y el sistema agrega la regla tal cual.
     */
    private const SALES_RULE_ASK_MARKER = 'Si el cliente pregunta cómo vendemos un producto (por unidad, por caja o bulto, cantidades mínimas o compra mínima), no le digas que sí, que no ni que lo consultás, y no escribas nada sobre eso: terminá con [CONSULTA:regla de venta] (puede ir además de otra marca) y el sistema le pasa nuestra regla de venta.';

    /**
     * Capa (J5, asistente-diario-20261209) que se suma AL FINAL del prompt cuando la regla de envío del comercio trae importes. Truvari
     * (08/12): el cliente preguntaba «¿cuánto sale el envío?» y el modelo nunca veía la regla, así que contestaba «lo confirma el equipo».
     * Revierte a propósito, SÓLO para lo que la regla dice literalmente, la enmienda 2 de la misión asistente-diario-20261128-envio.
     * Ojo: no puede llevar el texto de la capa vieja (los tests 45 y 46 lo niegan).
     */
    private const SHIPPING_RULE_AMOUNTS_LAYER_HEAD = 'Lo que el comercio dice sobre sus envíos (literal, lo escribió el dueño):';

    /** Las consignas de la capa de montos de la regla de envío (J5). */
    private const SHIPPING_RULE_AMOUNTS_LAYER_RULES = 'Si la regla dice cuánto cuesta el envío para el caso del cliente, decilo con el monto y la condición (p. ej. "$7.000, porque el pedido no supera $80.000"; "sin cargo porque supera $80.000"): es la excepción a lo de arriba sobre no informar el costo de envío, y vale sólo para lo que la regla dice. Lo que la regla no dice (el peaje vigente, el interior, otra zona) decí que lo confirmamos y terminá con [CONSULTA:cotizar envío y total]. No sumes totales con envío.';

    /** Encabezado fijo del bloque que el sistema agrega con la regla de venta. */
    private const SALES_RULE_BLOCK_HEADER = 'Nuestra regla de venta:';

    /** Cuántos mensajes salientes recientes se miran para no repetir el bloque de regla de venta. */
    private const SALES_RULE_BLOCK_LOOKBACK = 10;

    /** Marca [CONSULTA:regla de venta] con la misma tolerancia que las marcas de seguimiento (mayúsculas, letras separadas, markdown, cierre faltante). */
    private const SALES_RULE_MARKER_PATTERN = '/\s*[*_`]*\[\s*C\s*O\s*N\s*S\s*U\s*L\s*T\s*A\s*:\s*regla\s+de\s+venta[^\[\]\n]*\]*[*_`]*/iu';

    /**
     * Línea que se suma al prompt cuando el negocio cargó una regla de envío: le pide al modelo que ante cualquier
     * pregunta de envíos, zonas, entregas o costo termine con la marca de consulta de cotizar envío, que es lo que
     * dispara el bloque con la regla literal (misión asistente-diario-20261128-envio, ENMIENDA 2). La regla NO viaja
     * al modelo.
     */
    private const SHIPPING_RULE_ASK_MARKER = 'Si el cliente pregunta por envíos, zonas a las que llegan, entregas o su costo, aunque no pida un número, terminá con [CONSULTA:cotizar envío y total]: el sistema le pasa nuestra regla de envío.';

    /**
     * Encabezado fijo del bloque con que el sistema le pasa al cliente la regla de envío del comercio. Va en una
     * constante para que el texto no se escriba en dos lugares (el bloque y la detección de «ya salió»).
     */
    private const SHIPPING_RULE_BLOCK_HEADER = 'Nuestra regla de envío:';

    /**
     * Cuántos mensajes salientes hacia atrás se mira para saber si el bloque de la regla ya salió.
     */
    private const SHIPPING_RULE_BLOCK_LOOKBACK = 10;

    /**
     * R11 (asistente-diario-20261215-b): el bloque de la regla de ENVÍO idéntico mandado en las últimas 24 horas en ese chat no se repite, aunque
     * hayan pasado más de SHIPPING_RULE_BLOCK_LOOKBACK salientes. Venta usa 0 (apagado): el test 49 fija que su bloque vuelve a salir tras 10 salientes.
     */
    private const SHIPPING_RULE_BLOCK_REPEAT_HOURS = 24;

    /**
     * Con regla de envío cargada, deja la respuesta terminando en el bloque «Nuestra regla de envío:» más la regla
     * tal cual (a lo sumo una vez). Se llama DESPUÉS del filtro de cotizaciones: el bloque no se filtra. Se agrega
     * si (i) el modelo marcó una consulta de cotizar envío (`[CONSULTA:cotizar envío y total]`, que el servicio ya
     * dejó en `follow_up`/`follow_up_note`) o (ii) el filtro derivó una cotización (deja la misma nota). No se agrega si el
     * bloque ya salió en los últimos mensajes salientes del chat. Sin regla, la respuesta queda como está.
     *
     * @param array{body: string, bar_code: string, follow_up: string, follow_up_note: string} $resultado
     * @param WhatsappBotConfig $config Configuración del agente.
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history Historial del turno.
     * @param bool $modelo_marco_envio true si el texto del modelo traía `[CONSULTA:cotizar envío…]` (aunque un
     *                                 `[PEDIDO:…]` haya ganado el seguimiento).
     * @param bool $se_hablo_de_envio Sólo para el camino (ii) (el filtro derivó): false si ni las frases derivadas ni el cliente hablaron
     *                                de envío (una frase de total no es una pregunta por el envío). Por defecto true: comportamiento de siempre.
     *
     * @return array{body: string, bar_code: string, follow_up: string, follow_up_note: string}
     */
    private function agregar_regla_de_envio(array $resultado, WhatsappBotConfig $config, $history, bool $modelo_marco_envio = false, $chat = null, bool $se_hablo_de_envio = true): array
    {
        $regla = $this->shipping_rule_text($config);

        if ($regla === '') {
            return $resultado;
        }

        // (i) y (ii): el modelo marcó la consulta de cotizar envío, o el filtro derivó (deja «cotizar envío y total» en
        // la nota, sea cual sea el seguimiento: consulta, o pedido con la nota sumada).
        $consulta_de_envio = $modelo_marco_envio
            || ($se_hablo_de_envio && (bool) preg_match('/cotizar\s+env[ií]o/iu', (string) $resultado['follow_up_note']));

        if (! $consulta_de_envio) {
            return $resultado;
        }

        $bloque = self::SHIPPING_RULE_BLOCK_HEADER . "\n" . $regla;

        // J8 (asistente-diario-20261209): la regla no se repite aunque el dueño la haya editado entre mensajes (ver el método).
        if ($this->el_bloque_ya_salio_en_el_chat(self::SHIPPING_RULE_BLOCK_HEADER, $bloque, self::SHIPPING_RULE_BLOCK_LOOKBACK, $history, $chat, self::SHIPPING_RULE_BLOCK_REPEAT_HOURS)) {
            return $resultado;
        }

        $resultado['body'] = trim($resultado['body']) === '' ? $bloque : rtrim($resultado['body']) . "\n\n" . $bloque;

        return $resultado;
    }

    /** R9: nota interna del turno cuando el sistema va a escribir lo que falta para el envío sin cargo. */
    private const FREE_SHIPPING_NOTE = '[Nota interna del sistema, el cliente no la ve] El cliente pregunta qué sumar para llegar al envío sin cargo. El sistema le agrega solo a tu respuesta cuánto falta y los productos que lo cubren: no nombres productos, precios ni montos, escribí una frase corta.';

    /**
     * R9. Los renglones del pedido con los que se calcula lo que falta para el envío sin cargo, o null si no se puede calcular con seguridad.
     *
     * Con la marca [TOTAL] de este turno son los de `reconcile()` (el pedido tal como va a quedar en el detalle); sin marca, los del último «Detalle del
     * pedido:» que escribió el sistema. Con renglones pendientes, dados de baja, ilegibles o pedidos que nadie cubrió el subtotal no es confiable: null.
     *
     * @param array $marca Lo que devolvió `WhatsappOrderTotalHelper::extract_marker()` (o `['hubo_marca' => false]` antes de llamar al modelo).
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history Historial del turno.
     * @param int $owner_id Dueño del catálogo.
     * @param int $chat_id Chat del turno (sólo para el log de la fusión).
     * @param string $customer_text Lo que escribió el cliente en este turno (sin marca, un número o un pedido concreto de sumar algo impide calcular).
     *
     * @return array<int, array{id: int, cantidad: int}>|null
     */
    private function lineas_del_pedido_para_el_envio(array $marca, $history, int $owner_id, int $chat_id, string $customer_text = '')
    {
        if (! empty($marca['hubo_marca'])) {
            if ((int) $marca['ilegibles'] > 0) {
                return null;
            }

            $conciliado = WhatsappOrderRetentionHelper::reconcile($marca['renglones'], isset($marca['pendientes']) ? (array) $marca['pendientes'] : [], $history, $owner_id, $chat_id);

            return (empty($conciliado['pending']) && empty($conciliado['undeclared'])) ? $conciliado['lines'] : null;
        }

        $anterior = WhatsappOrderTotalHelper::previous_order_lines($history, $owner_id);

        // El último detalle cerró incompleto (un renglón sin cotizar), con pendientes o con productos dados de baja: el subtotal no es confiable.
        if (! empty($anterior['pending']) || ! empty($anterior['unavailable'])
            || (! is_null($anterior['message']) && strpos((string) $anterior['message']->body, WhatsappOrderTotalHelper::INCOMPLETE_LINE) !== false)) {
            return null;
        }

        // Sin marca en este turno, un número o un pedido concreto de sumar algo («agregame», «quiero»…) cambia el pedido: no se calcula con el detalle viejo.
        $normalized_text = trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(\Illuminate\Support\Str::ascii($customer_text))));
        if (preg_match('/\d|\b(?:agregame|sumame|poneme|quiero|mandame)\b/', $normalized_text)) {
            return null;
        }

        return $anterior['lines'];
    }

    /**
     * R9. La nota que se le pasa al modelo si el sistema va a agregar lo que falta para el envío sin cargo ('' si no).
     *
     * Se calcula ANTES de llamar al modelo con el último detalle del pedido. Sin regla de envío, sin pregunta de «qué sumar», con una regla dudosa o
     * sin un pedido calculable, el turno es el de siempre (no hay nota).
     *
     * @param WhatsappBotConfig $config Configuración del agente.
     * @param WhatsappChat $chat El chat del turno.
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history Historial del turno.
     * @param string $customer_text Lo que escribió el cliente en este turno.
     *
     * @return string
     */
    private function nota_de_envio_sin_cargo(WhatsappBotConfig $config, WhatsappChat $chat, $history, string $customer_text): string
    {
        try {
            $regla = $this->shipping_rule_text($config);

            if (! $chat->exists || $regla === '' || ! WhatsappFreeShippingHelper::asks_to_reach_minimum($customer_text, $this->sales_rule_text($config))) {
                return '';
            }

            $lineas = $this->lineas_del_pedido_para_el_envio(['hubo_marca' => false], $history, (int) $chat->user_id, (int) $chat->id, $customer_text);

            if (empty($lineas)) {
                return '';
            }

            return WhatsappFreeShippingHelper::plan((int) $chat->id, (int) $chat->user_id, $regla, $this->sales_rule_text($config), $customer_text, $lineas) === null ? '' : self::FREE_SHIPPING_NOTE;
        } catch (\Throwable $exception) {
            Log::channel('daily')->warning('WhatsappBotAiService: no se pudo preparar lo del envío sin cargo; el turno sigue como siempre.', [
                'chat_id' => $chat->id,
                'error'   => $exception->getMessage(),
            ]);

            return '';
        }
    }

    /**
     * R9 (asistente-diario-20261215-b), primera mitad. Calcula lo que falta para el envío sin cargo (con los renglones de la marca de este turno si la hay) y,
     * si hay algo que agregar, limpia el TEXTO DEL MODELO: saca sus líneas con importe o enlace y sus fotos (la lista la pone el sistema). Corre ANTES de que se
     * agregue cualquier bloque del sistema (reglas de envío y de venta, detalle del pedido), para que `strip_prices_and_links()` nunca toque un bloque literal.
     * Ante cualquier duda o falla no hay plan y la respuesta queda como está.
     *
     * @param array $resultado Resultado de `generar_respuesta()` hasta acá (sólo con el texto del modelo).
     * @param WhatsappBotConfig $config Configuración del agente.
     * @param WhatsappChat $chat El chat del turno.
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history Historial del turno.
     * @param array $marca Lo que devolvió `WhatsappOrderTotalHelper::extract_marker()` en este turno.
     * @param string $customer_text Lo que escribió el cliente en este turno.
     *
     * @return array{0: array, 1: array|null} [resultado con el texto del modelo limpio, plan de `WhatsappFreeShippingHelper::plan()` o null]
     */
    private function preparar_envio_sin_cargo(array $resultado, WhatsappBotConfig $config, WhatsappChat $chat, $history, array $marca, string $customer_text): array
    {
        try {
            $regla = $this->shipping_rule_text($config);

            if (! $chat->exists || $regla === '' || ! WhatsappFreeShippingHelper::asks_to_reach_minimum($customer_text, $this->sales_rule_text($config))) {
                return [$resultado, null];
            }

            $lineas = $this->lineas_del_pedido_para_el_envio($marca, $history, (int) $chat->user_id, (int) $chat->id, $customer_text);

            if (empty($lineas)) {
                return [$resultado, null];
            }

            $plan = WhatsappFreeShippingHelper::plan((int) $chat->id, (int) $chat->user_id, $regla, $this->sales_rule_text($config), $customer_text, $lineas);

            if (is_null($plan)) {
                return [$resultado, null];
            }

            $resultado['body']              = WhatsappFreeShippingHelper::strip_prices_and_links((string) $resultado['body']);
            $resultado['bar_code']          = '';
            $resultado['bar_codes']         = [];
            $resultado['photo_article_ids'] = [];

            return [$resultado, $plan];
        } catch (\Throwable $exception) {
            Log::channel('daily')->warning('WhatsappBotAiService: no se pudo calcular lo que falta para el envío sin cargo; la respuesta queda como está.', [
                'chat_id' => $chat->id,
                'error'   => $exception->getMessage(),
            ]);

            return [$resultado, null];
        }
    }

    /**
     * R9, segunda mitad. Agrega al final de la respuesta el bloque calculado por `preparar_envio_sin_cargo()` (cuánto falta, la regla literal, los artículos
     * más baratos que lo cubren y la zona del cliente). Va DESPUÉS del filtro de cotizaciones y de los bloques de regla de envío y de venta, y ANTES del
     * «Detalle del pedido:». Los sugeridos entran a `catalog_article_ids` después de los del pedido (para que «sumame el primero» funcione).
     *
     * @param array $resultado Resultado de `generar_respuesta()` hasta acá.
     * @param array $plan El plan de `WhatsappFreeShippingHelper::plan()`.
     *
     * @return array El mismo resultado con el bloque agregado.
     */
    private function agregar_envio_sin_cargo(array $resultado, array $plan): array
    {
        $resultado['body'] = trim((string) $resultado['body']) === '' ? $plan['block'] : rtrim((string) $resultado['body']) . "\n\n" . $plan['block'];

        $resultado['catalog_article_ids'] = array_slice(
            array_values(array_unique(array_merge($plan['order_ids'], $plan['suggested_ids'], (array) $resultado['catalog_article_ids']))),
            0,
            WhatsappTurnCatalogHelper::CARRIED_MAX
        );

        return $resultado;
    }

    /**
     * K1 (asistente-diario-20261210). Agrega al final del mensaje el detalle del pedido y su subtotal de productos, calculados por el
     * sistema con los precios del catálogo. Va después del filtro de cotizaciones y de las reglas de envío y de venta, así que ninguno lo
     * toca. Los artículos cotizados pasan a ser los PRIMEROS de `catalog_article_ids` para que el turno siguiente los recuerde.
     * Si algún renglón no se pudo cotizar, no hay subtotal y el chat queda con seguimiento «Cotizar renglón del pedido».
     *
     * @param array $resultado Resultado de `generar_respuesta()` hasta acá (body, follow_up, follow_up_note, catalog_article_ids...).
     * @param array $marca Lo que devolvió `WhatsappOrderTotalHelper::extract_marker()`.
     * @param int $owner_id Dueño del catálogo.
     * @param \App\Models\User|null $owner_user Dueño del bot (para saber qué artículos se venden por caja).
     * @param array{customer: string, model: string, promos_block: string, catalog_names: array<int,string>} $promo_context Lo que escribió el cliente, el texto del modelo, el bloque de promos y los nombres del catálogo del turno: de ahí se detecta si el pedido menciona una promo o combo (R10: del texto del modelo se sacan los nombres de los artículos).
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage>|null $history Historial del turno: de ahí salen el detalle anterior y lo que pidió el cliente (soporte-t190-m64). Sin historial no hay fusión.
     * @param int $chat_id Chat del turno (sólo para el log).
     *
     * @return array El mismo resultado con el bloque agregado.
     */
    private function agregar_total_del_pedido(array $resultado, array $marca, int $owner_id, $owner_user = null, array $promo_context = [], $history = null, int $chat_id = 0): array
    {
        // Renglones y pendientes tal cual los marcó el modelo; si la fusión falla, el bloque sale así pero marcado incompleto.
        $renglones = $marca['renglones'];
        $pendientes = isset($marca['pendientes']) ? (array) $marca['pendientes'] : [];
        $sin_declarar = [];
        $fallo_la_fusion = false;

        // soporte-t190-m64: el detalle anterior es el estado del pedido. Se fusiona con la marca y se cruza con lo que pidió el cliente
        // (lógica en WhatsappOrderRetentionHelper). Nunca puede dejar la respuesta vacía: ante cualquier falla, bloque incompleto.
        if ($history !== null) {
            try {
                $conciliado      = WhatsappOrderRetentionHelper::reconcile($renglones, $pendientes, $history, $owner_id, $chat_id);
                $renglones       = $conciliado['lines'];
                $pendientes      = $conciliado['pending'];
                $sin_declarar    = $conciliado['undeclared'];
            } catch (\Throwable $exception) {
                $fallo_la_fusion = true;
                Log::channel('daily')->error('WhatsappBotAiService: falló la fusión del pedido con el detalle anterior.', [
                    'chat_id' => $chat_id,
                    'error'   => $exception->getMessage(),
                ]);
            }
        }

        // Artículos por caja (su renglón lo dice) y promos o combos (no tienen Ref: el subtotal quedaría sin ellas).
        $boxes     = $this->box_presentations_for_catalog(array_map(function ($line) {
            return ['id' => $line['id']];
        }, $renglones), $owner_user);
        // R10 (asistente-diario-20261215-b, ronda 2): como en develop, salvo que del texto del modelo se sacan los nombres de los artículos del catálogo.
        // Si el último detalle cerró incompleto, lo que se pidió justo antes también cuenta (una promo pedida un turno antes no se pierde).
        $has_promo = WhatsappOrderTotalHelper::order_mentions_promo(
            (string) (isset($promo_context['customer']) ? $promo_context['customer'] : '') . "\n" . ($history !== null ? WhatsappOrderTotalHelper::previous_incomplete_requests($history) : ''),
            (string) (isset($promo_context['model']) ? $promo_context['model'] : ''),
            (string) (isset($promo_context['promos_block']) ? $promo_context['promos_block'] : ''),
            isset($promo_context['catalog_names']) ? (array) $promo_context['catalog_names'] : []
        );

        // Con la fusión caída el subtotal no es confiable: se fuerza incompleto (sin subtotal) por el mismo camino que una promo.
        $pedido = WhatsappOrderTotalHelper::build_block($renglones, $owner_id, (int) $marca['ilegibles'], $boxes, $has_promo || $fallo_la_fusion, $pendientes);

        $resultado['body'] = trim($resultado['body']) === '' ? $pedido['block'] : rtrim($resultado['body']) . "\n\n" . $pedido['block'];

        $resultado['catalog_article_ids'] = array_slice(
            array_values(array_unique(array_merge($pedido['article_ids'], (array) $resultado['catalog_article_ids']))),
            0,
            WhatsappTurnCatalogHelper::CARRIED_MAX
        );

        if ($pedido['incompleto']) {
            list($resultado['follow_up'], $resultado['follow_up_note']) = WhatsappOrderTotalHelper::follow_up_for_incomplete($resultado['follow_up'], $resultado['follow_up_note'], self::FOLLOW_UP_NOTE_LIMIT);
        }

        // Un renglón que el cliente pidió y el modelo no declaró lo tiene que mirar una persona; uno declarado (variante a elegir) no: el agente ya está preguntando.
        if (! empty($sin_declarar)) {
            list($resultado['follow_up'], $resultado['follow_up_note']) = WhatsappOrderTotalHelper::follow_up_with_note($resultado['follow_up'], $resultado['follow_up_note'], self::FOLLOW_UP_NOTE_LIMIT, WhatsappOrderTotalHelper::PENDING_FOLLOW_UP_NOTE);
        }

        return $resultado;
    }

    /**
     * J8 (asistente-diario-20261209). ¿Ya recibió el cliente el bloque de la regla («Nuestra regla de envío:» o «Nuestra regla de venta:»)?
     * Sí si (1) el bloque de hoy está en los últimos salientes (como siempre), o (2) en cualquier punto del chat hay un saliente con el
     * MISMO encabezado y otro texto: una versión anterior de la regla que el dueño editó después. Truvari (chat 77): el dueño editó la regla
     * entre mensajes, la comparación era sólo por el texto de hoy y el bloque salió cuatro veces.
     *
     * @param string $encabezado El encabezado fijo del bloque.
     * @param string $bloque El bloque de HOY (encabezado y regla actual).
     * @param int $ventana Cuántos salientes recientes se miran para el bloque idéntico.
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history Historial del turno (sirve cuando el chat no está guardado).
     * @param WhatsappChat|null $chat El chat del turno.
     * @param int $horas_sin_repetir R11 (asistente-diario-20261215-b): si es mayor que 0, el bloque idéntico mandado en ese chat en las últimas N horas
     *                               tampoco se repite, aunque haya más de `$ventana` salientes de por medio (0 = apagado, como siempre).
     *
     * 🔴 R11: las fotos sueltas NO cuentan para la ventana. Cada foto que manda el agente es un mensaje saliente más, y en Truvari (chat 81) cuatro fotos
     * empujaron el bloque al puesto 11 de los últimos salientes: la regla de envío salió dos veces. No cuenta un saliente de la IA con imagen cuyo
     * mensaje anterior también es saliente (una foto que sigue a otro mensaje de la misma respuesta). No «simplifiques» este salto: es lo que arregla el caso.
     *
     * @return bool
     */
    private function el_bloque_ya_salio_en_el_chat(string $encabezado, string $bloque, int $ventana, $history, $chat = null, int $horas_sin_repetir = 0): bool
    {
        // (1) El bloque de HOY (idéntico) dentro de los últimos mensajes salientes: lo de siempre (tests 46 y 49).
        $vistos = 0;
        for ($index = $history->count() - 1; $index >= 0 && $vistos < $ventana; $index--) {
            $message = $history->get($index);

            if ($message->direction !== 'out') {
                continue;
            }

            // R11: una foto suelta (saliente de la IA con imagen que sigue a otro saliente) no corre la ventana.
            $anterior = $index > 0 ? $history->get($index - 1) : null;
            $es_foto_suelta = (string) $message->media_type === 'image' && (string) $message->source === 'ia'
                && ! is_null($anterior) && $anterior->direction === 'out';

            if (! $es_foto_suelta) {
                $vistos++;
            }

            if (strpos((string) $message->body, $bloque) !== false) {
                return true;
            }
        }

        // (2) Una versión ANTERIOR de la regla (el encabezado con otro texto) en cualquier punto del chat: el dueño la editó y el cliente ya
        // la recibió una vez. Sin esto el bloque salió cuatro veces en el chat 77 de Truvari.
        if ($chat instanceof WhatsappChat && $chat->exists) {

            $con_encabezado = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                ->where('direction', 'out')
                ->where('body', 'like', '%' . $encabezado . '%')
                ->pluck('body');

            foreach ($con_encabezado as $cuerpo) {
                if (strpos((string) $cuerpo, $bloque) === false) {
                    return true;
                }
            }

            // (3) R11: el bloque IDÉNTICO mandado en las últimas N horas (sólo envío). Sólo cuentan los que el cliente recibió: un borrador sin confirmar no.
            if ($horas_sin_repetir > 0) {
                $recientes = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                    ->where('direction', 'out')
                    ->where('created_at', '>=', now()->subHours($horas_sin_repetir))
                    ->where(function ($query) {
                        $query->whereNull('ai_status')->orWhere('ai_status', '!=', 'a_confirmar');
                    })
                    ->where('body', 'like', '%' . $encabezado . '%')
                    ->pluck('body');

                foreach ($recientes as $cuerpo) {
                    if (strpos((string) $cuerpo, $bloque) !== false) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * La regla de venta que cargó el dueño, recortada ('' si no hay).
     *
     * @param WhatsappBotConfig $config Configuración del agente.
     *
     * @return string
     */
    private function sales_rule_text(WhatsappBotConfig $config): string
    {
        return trim((string) $config->sales_rule);
    }

    /**
     * Saca del texto del modelo la marca [CONSULTA:regla de venta] (en cualquiera de sus variantes toleradas) y avisa
     * si estaba y si quedó otra marca [PEDIDO]/[CONSULTA] explícita. Se corre ANTES de `split_markers`: así la marca
     * de venta no ocupa el lugar del seguimiento ni deriva.
     *
     * @param string $texto Texto crudo del modelo.
     *
     * @return array{texto: string, marco: bool, otra_marca: bool}
     */
    private function quitar_marca_de_venta(string $texto): array
    {
        // Texto sin las marcas de venta; si la expresión falla (null) se deja el texto tal cual y no se marca nada.
        $sin_marca = preg_replace(self::SALES_RULE_MARKER_PATTERN, '', $texto);

        if ($sin_marca === null) {
            return ['texto' => $texto, 'marco' => false, 'otra_marca' => false];
        }

        // Si no sacó nada, el texto queda exactamente como vino.
        if ($sin_marca === $texto) {
            return ['texto' => $texto, 'marco' => false, 'otra_marca' => false];
        }

        $sin_marca = trim($sin_marca);

        return [
            'texto'      => $sin_marca,
            'marco'      => true,
            'otra_marca' => (bool) preg_match(self::FOLLOW_UP_MARKER_PATTERN, $sin_marca),
        ];
    }

    /**
     * Con regla de venta cargada y la marca del modelo, deja la respuesta terminando en «Nuestra regla de venta:» más
     * la regla tal cual. Se agrega si el cuerpo quedó vacío (nunca silencio) o si el bloque no salió en los últimos
     * mensajes salientes. Si el bloque se agregó y la única consulta pendiente era la red de seguridad «lo consulto y
     * te confirmo», se descarta: el bloque ya contesta y derivar sería un aviso de más.
     *
     * @param array{body: string, bar_code: string, follow_up: string, follow_up_note: string} $resultado
     * @param WhatsappBotConfig $config Configuración del agente.
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history Historial del turno.
     * @param bool $modelo_marco_venta true si el modelo escribió [CONSULTA:regla de venta].
     * @param bool $hubo_otra_marca true si además quedó una marca [PEDIDO]/[CONSULTA] explícita.
     *
     * @return array{body: string, bar_code: string, follow_up: string, follow_up_note: string}
     */
    private function agregar_regla_de_venta(array $resultado, WhatsappBotConfig $config, $history, bool $modelo_marco_venta, bool $hubo_otra_marca, $chat = null): array
    {
        $regla = $this->sales_rule_text($config);

        if ($regla === '' || ! $modelo_marco_venta) {
            return $resultado;
        }

        $bloque = self::SALES_RULE_BLOCK_HEADER . "\n" . $regla;

        // J8: ¿el bloque ya salió alguna vez en este chat (con la regla de hoy o con una anterior)?
        $ya_salio = $this->el_bloque_ya_salio_en_el_chat(self::SALES_RULE_BLOCK_HEADER, $bloque, self::SALES_RULE_BLOCK_LOOKBACK, $history, $chat);

        $cuerpo_vacio = trim($resultado['body']) === '';

        // Ya salió y hay texto para el cliente: no se repite.
        if ($ya_salio && ! $cuerpo_vacio) {
            return $resultado;
        }

        // Se evalúa sobre el texto del modelo, antes de sumarle el bloque.
        $promesa_generica = $this->consulta_promise_is_generic((string) $resultado['body']);

        $resultado['body'] = $cuerpo_vacio ? $bloque : rtrim($resultado['body']) . "\n\n" . $bloque;

        // Sólo la consulta de la red de seguridad (nota vacía) y de promesa genérica se descarta; si la promesa
        // nombra otro tema («lo del Rosé lo consulto…») se conserva: ante la duda, derivar.
        if (! $hubo_otra_marca && $promesa_generica && $resultado['follow_up'] === 'consulta' && (string) $resultado['follow_up_note'] === '') {
            $resultado['follow_up']      = '';
            $resultado['follow_up_note'] = '';
        }

        return $resultado;
    }

    /**
     * ¿La promesa «lo consulto y te confirmo» es genérica, o sea que el texto del modelo no dice nada más? Es genérica
     * SÓLO si TODO el cuerpo (todas las oraciones, no sólo las que prometen) tiene al menos una promesa de
     * `CONSULTA_PROMISE_PATTERN` no condicional y, tras sacar de todo el cuerpo el verbo prometido, el «y te
     * confirmo/aviso/respondo» y unas pocas palabras vacías, no queda ninguna palabra con contenido. Cualquier otra
     * frase («Del Rosé no tengo precio.», «Dale,», «con el encargado») la vuelve no genérica: ante la duda, derivar.
     *
     * @param string $cuerpo Texto del modelo, sin marcas.
     *
     * @return bool true sólo si hay promesa y no queda nada más con contenido; sin promesa devuelve false.
     */
    private function consulta_promise_is_generic(string $cuerpo): bool
    {
        // Verbos prometidos, tomados del mismo patrón de detección (sólo la alternativa de verbos).
        $verbos = '(consulto|consultar(?:l[oae])?|consultamos|averiguo|averiguar(?:l[oae])?|averiguamos|verifico|verificar(?:l[oae])?|chequeo|chequear(?:l[oae])?)';

        // Hace falta al menos una promesa no condicional en alguna oración.
        $hay_promesa = false;
        foreach ((array) preg_split('/(?<=[.!?\n])\s+/u', $cuerpo) as $oracion) {
            if (preg_match(self::CONSULTA_PROMISE_PATTERN, $oracion) && ! preg_match(self::CONSULTA_CONDITIONAL_PATTERN, $oracion)) {
                $hay_promesa = true;
                break;
            }
        }

        if (! $hay_promesa) {
            return false;
        }

        // Palabras vacías que no cambian de qué trata la promesa.
        $palabras_vacias = ['lo', 'la', 'eso', 'ya', 'te', 'me', 'voy', 'a', 'un', 'momento', 'entonces', 'igual', 'y', 'que', 'tambien', 'también', 'dejame', 'déjame', 'mismo'];

        // Se saca de TODO el cuerpo la frase prometida: el verbo y el «y te confirmo/aviso/respondo».
        $resto = preg_replace('/\b' . $verbos . '\b/iu', ' ', $cuerpo);
        $resto = preg_replace('/\by\s+te\s+(confirmo|confirmamos|aviso|avisamos|respondo)\b/iu', ' ', (string) $resto);

        // Palabras (letras y números) que quedan, sin las vacías.
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower((string) $resto, 'UTF-8'), $palabras);

        return count(array_diff($palabras[0], $palabras_vacias)) === 0;
    }

    /**
     * La regla de envío que cargó el dueño, recortada ('' si no hay).
     *
     * @param WhatsappBotConfig $config Configuración del agente.
     *
     * @return string
     */
    private function shipping_rule_text(WhatsappBotConfig $config): string
    {
        return trim((string) $config->shipping_rule);
    }

    /**
     * ¿Hay que correr el filtro de cotizaciones en este negocio? Sí si el dueño prendió
     * `derivar_cotizacion_envio` o si cargó una regla de envío: con regla y flag apagado, nada más haría cumplir
     * «únicamente con la regla» (misión asistente-diario-20261128-envio).
     *
     * @param WhatsappBotConfig $config Configuración del agente.
     *
     * @return bool
     */
    private function filters_shipping_quotes(WhatsappBotConfig $config): bool
    {
        return (bool) $config->derivar_cotizacion_envio || $this->shipping_rule_text($config) !== '';
    }

    /**
     * Nombre del negocio (dueño del bot), usado como contexto adicional del system prompt.
     *
     * @param WhatsappBotConfig $config
     *
     * @return string Vacío si no se pudo resolver el usuario o no tiene nombre cargado.
     */
    private function business_name(WhatsappBotConfig $config): string
    {
        $owner_user = $this->owner_user($config);

        return trim((string) ($owner_user->name ?? ''));
    }

    /**
     * Usuario dueño del bot (el negocio). Se resuelve una sola vez y se reusa: hoy lo
     * necesitan el nombre del negocio en el system prompt y la URL de la tienda (`online`)
     * de cada línea del catálogo. Si cada uno lo pidiera por su lado serían dos queries
     * para traer la misma fila, por eso la carga vive acá y no en cada consumidor.
     *
     * @param WhatsappBotConfig $config
     *
     * @return \App\Models\User|null Null si la config quedó huérfana de usuario.
     */
    private function owner_user(WhatsappBotConfig $config)
    {
        if (! $config->relationLoaded('user')) {
            $config->load('user');
        }

        return $config->user;
    }

    /**
     * Convierte el historial de mensajes y los artículos del RAG en el array `messages`
     * que espera la API de Anthropic. Mapea `direction` a rol ('in' => user, 'out' =>
     * assistant) y funde turnos consecutivos del mismo rol en uno solo, porque la API
     * exige que los turnos alternen estrictamente y el historial real puede tener dos
     * mensajes 'in' o dos 'out' seguidos (ej: el cliente manda dos mensajes seguidos, o el
     * operador contesta y después lo hace también la IA). El bloque de catálogo se agrega
     * siempre al final del último turno de usuario para no romper la alternancia.
     *
     * 🔴 EL CONTENIDO DE UN TURNO PUEDE SER UN STRING O UN ARRAY DE BLOQUES, Y ESA ES LA PARTE
     * MÁS FÁCIL DE ROMPER DE TODO EL BACKEND (D23). Cuando la visión está prendida y el turno
     * trae una imagen, el contenido deja de ser texto y pasa a ser
     * `[{type:image,source:{...}}, {type:text,text:…}]`, que es lo que la API de Anthropic
     * acepta. La fusión de turnos consecutivos —que ANTES era un `.=` sobre un string— revienta
     * con eso: concatenar un array con un string es un fatal. Por eso toda la unión de contenido
     * pasa ahora por `merge_turn_contents()`, que mantiene el `.=` de siempre cuando los dos
     * lados son string y concatena bloques cuando alguno no lo es. Lo mismo vale para el bloque
     * de catálogo que se pega al final del último turno de usuario: es otro `.=` y falla igual.
     *
     * Y el modo de falla no se ve: `generate_response()` se traga el `\Throwable` y devuelve
     * '', así que lo que ve el negocio no es un error sino "el agente dejó de contestar" en
     * cualquier conversación con dos imágenes seguidas.
     *
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history_messages
     * @param array                                                    $articles
     * @param \App\Models\User|null                                    $owner_user Dueño del
     *                                        bot; se usa para armar el link a su tienda online.
     * @param WhatsappBotConfig|null                                   $config Config del bot;
     *                                        de acá sale `ai_vision_enabled`. Null = sin visión
     *                                        (o sea, exactamente el comportamiento previo).
     *
     * @param array                                                    $carried_articles Productos del turno
     *                                        anterior (ticket 172), van después de la búsqueda actual.
     * @param array<int,string>                                        $photo_urls id => URL de los artículos
     *                                        con foto cargada, para la marca `Foto: sí|no` de cada línea.
     * @param string                                                   $promos_block Nota de mixes, combos y
     *                                        promos del turno (ticket 190); vacía = sin capa (payload de siempre).
     * @param bool                                                     $strict En modo estricto, sin artículos ni
     *                                        arrastrados no se manda `CATALOG_EMPTY` (contradiría «no ofrezcas otro producto»).
     * @param array                                                    $agreed_articles Productos ya ofrecidos al cliente
     *                                        en la conversación y con stock (misión agente-cierre-referencial), con su propia sección.
     * @param array                                                    $sold_out_articles Productos de la conversación sin stock
     *                                        (sección aparte, marcados AGOTADO).
     *
     * @return array<int, array{role: string, content: string|array}>
     */
    private function build_messages_payload($history_messages, array $articles, $owner_user = null, $config = null, array $carried_articles = [], array $photo_urls = [], string $promos_block = '', bool $strict = false, array $agreed_articles = [], array $sold_out_articles = []): array
    {
        // Con el interruptor apagado (el default) no se lee un solo archivo del disco y el
        // payload sale idéntico al de antes de esta misión: la imagen entra como el texto de su
        // epígrafe (o el literal '[Imagen recibida]'), el modelo se entera de que llegó una foto
        // y no se gasta un token de visión.
        $vision_message_ids = [];
        if (! is_null($config) && (bool) $config->ai_vision_enabled) {
            $vision_message_ids = $this->recent_vision_message_ids($history_messages);
        }

        $turns = [];

        // Misión asistente-diario-20261205 (U5, F4): a qué mensaje del chat responde cada entrante que cita (una sola consulta).
        $reply_lines = $this->reply_context_lines($history_messages);

        foreach ($history_messages as $message) {
            $body = trim((string) $message->body);

            $content = null;
            if (in_array((int) $message->id, $vision_message_ids, true)) {
                // Devuelve null si el archivo no está, no se puede leer o el mime no le sirve a
                // Anthropic: ese turno degrada a texto y la conversación sigue.
                $content = $this->build_vision_content($message, $body);
            }

            if (is_null($content)) {
                // Una foto del cliente que no viaja como imagen lleva la marca (después de su texto, si lo tiene): el
                // `body` guardado no cambia, sólo lo que viaja al modelo.
                if ($message->direction === 'in' && (string) $message->media_type === 'image') {
                    $body = trim($body . ' ' . self::PHOTO_NOT_ATTACHED_MARK);
                }

                if ($body === '') {
                    continue;
                }
                $content = $body;
            }

            $role = $message->direction === 'in' ? 'user' : 'assistant';

            // El cliente respondió a un mensaje o a una foto: el modelo tiene que saber a cuál.
            if (isset($reply_lines[(int) $message->id])) {
                $content = $this->prefix_turn_content($content, $reply_lines[(int) $message->id]);
            }

            // Lo que escribió una persona del negocio entra rotulado: sin eso el modelo lo leía como un turno suyo más.
            if (self::is_human_reply($message)) {
                $content = $this->label_human_reply($content);
            }

            $last_index = count($turns) - 1;

            if ($last_index >= 0 && $turns[$last_index]['role'] === $role) {
                // Mismo rol que el turno anterior: se funde en un solo mensaje.
                $turns[$last_index]['content'] = $this->merge_turn_contents($turns[$last_index]['content'], $content, "\n");
            } else {
                $turns[] = ['role' => $role, 'content' => $content];
            }
        }

        // La conversación tiene que arrancar en 'user' para la API de Anthropic; si el
        // historial (recortado a los últimos N) arranca con un turno 'assistant', se
        // descarta para no romper la alternancia.
        while (! empty($turns) && $turns[0]['role'] !== 'user') {
            array_shift($turns);
        }

        // Bloque final del turno: catálogo de artículos (salvo estricto sin nada que mostrar) y, después,
        // la nota de promos y combos. Se unen sólo los que no están vacíos.
        $catalog_block = '';
        if (! ($strict && empty($articles) && empty($carried_articles) && empty($agreed_articles) && empty($sold_out_articles))) {
            $catalog_block = $this->build_catalog_block($articles, $owner_user, $carried_articles, $photo_urls, $agreed_articles, $sold_out_articles);
        }
        if ($promos_block !== '') {
            $catalog_block = $catalog_block === '' ? $promos_block : $catalog_block . "\n\n" . $promos_block;
        }
        $last_index = count($turns) - 1;

        if ($last_index >= 0 && $turns[$last_index]['role'] === 'user') {
            // Mismo cuidado que en la fusión de arriba: si el último turno terminó siendo
            // bloques (porque el cliente mandó una foto como último mensaje, que es el caso
            // NORMAL cuando la visión está prendida), este `.=` sería un fatal.
            $turns[$last_index]['content'] = $this->merge_turn_contents($turns[$last_index]['content'], $catalog_block, "\n\n");
        } else {
            // No hay ningún turno de usuario (caso borde: historial vacío tras el filtro
            // de arriba); se agrega el catálogo como único mensaje para poder llamar a la API.
            $turns[] = ['role' => 'user', 'content' => $catalog_block];
        }

        return $turns;
    }

    /**
     * Las líneas «[Responde a …]» de los entrantes del historial que citan un mensaje (misión asistente-diario-20261205,
     * U5, F4: el cliente contesta «este cuál es?» con el «Responder» de WhatsApp sobre una de las fotos).
     *
     * Busca de una vez, en el MISMO chat, las filas cuyo `wa_message_id` es alguno de los citados:
     *  - una foto (la que mandó el agente): «[Responde a la foto que mandaste: <pie de la foto o "sin nombre">]»;
     *  - un texto del agente: «[Responde a tu mensaje: "<hasta 200 caracteres>"]»;
     *  - un mensaje del propio cliente: «[Responde a un mensaje suyo anterior: "<hasta 200 caracteres>"]»;
     *  - un wamid que no está en el chat: «[Responde a un mensaje anterior que no está en este historial]».
     * Un entrante sin cita no aparece en el resultado y su contenido queda exactamente como antes.
     *
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history_messages Historial en orden cronológico.
     *
     * @return array<int,string> id de la fila entrante => línea que se antepone a su contenido.
     */
    private function reply_context_lines($history_messages): array
    {
        // Wamids citados por los entrantes del historial.
        $cited_ids = [];

        foreach ($history_messages as $message) {
            if ($message->direction === 'in' && trim((string) $message->reply_to_wa_message_id) !== '') {
                $cited_ids[] = trim((string) $message->reply_to_wa_message_id);
            }
        }

        if (empty($cited_ids)) {
            return [];
        }

        // Filas citadas, por wamid, buscadas en el mismo chat que el historial.
        $first = $history_messages->first();
        $cited_rows = [];

        foreach (WhatsappChatMessage::where('whatsapp_chat_id', $first->whatsapp_chat_id)
            ->whereIn('wa_message_id', array_values(array_unique($cited_ids)))
            ->get(['id', 'direction', 'body', 'media_type', 'wa_message_id']) as $row) {
            $cited_rows[(string) $row->wa_message_id] = $row;
        }

        $lines = [];

        foreach ($history_messages as $message) {
            $cited_id = $message->direction === 'in' ? trim((string) $message->reply_to_wa_message_id) : '';

            if ($cited_id === '') {
                continue;
            }

            if (! isset($cited_rows[$cited_id])) {
                $lines[(int) $message->id] = '[Responde a un mensaje anterior que no está en este historial]';
                continue;
            }

            $cited = $cited_rows[$cited_id];
            $cited_body = trim((string) $cited->body);

            if ((string) $cited->media_type === 'image') {
                $lines[(int) $message->id] = $cited->direction === 'out'
                    ? '[Responde a la foto que mandaste: ' . ($cited_body !== '' ? $cited_body : 'sin nombre') . ']'
                    : '[Responde a una foto que él mismo mandó antes]';
            } else {
                $lines[(int) $message->id] = '[Responde a ' . ($cited->direction === 'out' ? 'tu mensaje' : 'un mensaje suyo anterior') . ': "' . mb_substr($cited_body, 0, 200) . '"]';
            }
        }

        return $lines;
    }

    /**
     * Antepone una línea de contexto al contenido de un turno, sea texto o bloques de visión.
     *
     * @param string|array $content Contenido del turno.
     * @param string       $prefix  Línea que va adelante.
     *
     * @return string|array
     */
    private function prefix_turn_content($content, string $prefix)
    {
        if (is_string($content)) {
            return $prefix . ' ' . $content;
        }

        // Con visión el contenido son bloques: la línea entra como un bloque de texto al principio.
        return array_merge([['type' => 'text', 'text' => $prefix]], $this->as_content_blocks($content));
    }

    /**
     * Ids de los mensajes entrantes con imagen que van a viajar como bloques de visión: los
     * `VISION_IMAGE_LIMIT` más recientes del historial (D22).
     *
     * Se recorre de atrás para adelante y se corta al llegar al tope. Los candidatos se eligen
     * mirando solo las columnas (`direction`, `media_type`, `media_path`), sin tocar el disco:
     * si después el archivo no se puede leer, ese turno degrada a texto y NO se promueve un
     * cuarto candidato en su lugar. Es a propósito — el tope es de fotos que el cliente mandó
     * recién, no de fotos que efectivamente se pudieron cargar, y así el resultado no depende
     * del estado del disco.
     *
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history_messages
     *
     * @return array<int, int>
     */
    private function recent_vision_message_ids($history_messages): array
    {
        $ids = [];

        // Tope efectivo: 3 como siempre, o hasta 6 si la ráfaga final sin responder trae más fotos.
        $limit = $this->vision_image_limit($history_messages);

        for ($index = $history_messages->count() - 1; $index >= 0; $index--) {
            if (count($ids) >= $limit) {
                break;
            }

            $message = $history_messages->get($index);

            if ($message->direction !== 'in') {
                continue;
            }
            if ((string) $message->media_type !== 'image') {
                continue;
            }
            if (trim((string) $message->media_path) === '') {
                continue;
            }

            $ids[] = (int) $message->id;
        }

        return $ids;
    }

    /**
     * Cuántas imágenes pueden viajar en este turno: `VISION_IMAGE_LIMIT`, o más (hasta `VISION_IMAGE_LIMIT_BURST`) cuando el cliente
     * mandó una ráfaga de fotos sin respuesta.
     *
     * La ráfaga son los mensajes entrantes seguidos desde el final del historial hasta el primer saliente (el mismo criterio que
     * `pending_customer_messages_body`). Se cuentan las fotos con archivo de esa ráfaga; las de antes de la respuesta no suman.
     *
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history_messages
     *
     * @return int
     */
    private function vision_image_limit($history_messages): int
    {
        // Fotos con archivo dentro de la ráfaga final.
        $burst_photos = 0;

        for ($index = $history_messages->count() - 1; $index >= 0; $index--) {
            $message = $history_messages->get($index);

            // El primer mensaje saliente corta la ráfaga.
            if ($message->direction !== 'in') {
                break;
            }

            if ((string) $message->media_type === 'image' && trim((string) $message->media_path) !== '') {
                $burst_photos++;
            }
        }

        return max(self::VISION_IMAGE_LIMIT, min(self::VISION_IMAGE_LIMIT_BURST, $burst_photos));
    }

    /**
     * Arma el contenido de un turno como bloques, con la imagen en base64 adelante y el texto
     * (el epígrafe, o el literal de relleno) atrás.
     *
     * 🔴 LA IMAGEN VIAJA EN BASE64 Y NO POR URL, y no es por gusto: el archivo vive en el disco
     * `local`, fuera del docroot, justamente para que una conversación privada no quede abierta
     * a cualquiera que adivine una URL. No hay URL que Anthropic pueda bajar, y crear una sería
     * deshacer esa decisión.
     *
     * 🔴 NUNCA LANZA. Cualquier problema (archivo borrado, disco caído, mime que la API no
     * acepta, imagen demasiado pesada) devuelve null y el turno sigue viaje como texto. Una
     * excepción acá sería el agente entero mudo: `generate_response()` la atrapa y devuelve '',
     * o sea que el negocio vería "dejó de contestar" sin ningún error a la vista.
     *
     * @param WhatsappChatMessage $message
     * @param string              $body  Cuerpo ya trimeado del mensaje.
     *
     * @return array|null Array de bloques, o null para que el turno degrade a texto.
     */
    private function build_vision_content(WhatsappChatMessage $message, string $body): ?array
    {
        try {
            // La misma lista blanca con la que se guardó el archivo y con la que se sirve.
            $mime = WhatsappInboundMediaService::safe_mime($message->media_mime);
            if (is_null($mime) || ! isset(self::VISION_MEDIA_TYPES[$mime])) {
                return null;
            }

            $path = trim((string) $message->media_path);
            $disk = Storage::disk('local');

            if ($path === '' || ! $disk->exists($path)) {
                return null;
            }

            if ((int) $disk->size($path) > self::VISION_MAX_IMAGE_BYTES) {
                Log::channel('daily')->warning('WhatsappBotAiService: imagen demasiado pesada para visión, va como texto.', [
                    'message_id' => $message->id,
                    'path'       => $path,
                ]);

                return null;
            }

            $binary = $disk->get($path);
            if ($binary === null || $binary === '') {
                return null;
            }

            $blocks = [[
                'type'   => 'image',
                'source' => [
                    'type'       => 'base64',
                    'media_type' => self::VISION_MEDIA_TYPES[$mime],
                    'data'       => base64_encode($binary),
                ],
            ]];

            // El texto va DESPUÉS de la imagen: es el orden que recomienda Anthropic para que el
            // modelo lea la consigna con la foto ya vista. Si el mensaje no trae texto, el
            // bloque de imagen viaja solo, que la API acepta sin problema.
            if ($body !== '') {
                $blocks[] = ['type' => 'text', 'text' => $body];
            }

            return $blocks;
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('WhatsappBotAiService: no se pudo adjuntar la imagen al turno, sigue como texto.', [
                'message_id' => $message->id,
                'error'      => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Une el contenido de dos turnos consecutivos del mismo rol (D23).
     *
     * 🔴 LA REGLA, Y NO SE PUEDE SIMPLIFICAR A UN `.=`: si los dos lados son string se
     * concatenan como siempre (el comportamiento previo, byte por byte); si alguno de los dos
     * es un array de bloques, los dos se normalizan a bloques y se concatenan. Un `.=` con un
     * array de un lado es un fatal, y con `generate_response()` tragándose la excepción el
     * síntoma sería "el agente dejó de contestar" en toda conversación con dos imágenes
     * seguidas — sin un solo error visible.
     *
     * @param string|array $current   Contenido que ya tenía el turno.
     * @param string|array $incoming  Contenido que se le suma.
     * @param string       $separator Separador entre textos, solo cuando los dos son string.
     *
     * @return string|array
     */
    private function merge_turn_contents($current, $incoming, string $separator)
    {
        if (is_string($current) && is_string($incoming)) {
            return $current.$separator.$incoming;
        }

        return array_merge($this->as_content_blocks($current), $this->as_content_blocks($incoming));
    }

    /**
     * Normaliza un contenido de turno a array de bloques: si ya lo es, lo devuelve tal cual;
     * si es texto, lo envuelve en un bloque `text`.
     *
     * @param string|array $content
     *
     * @return array<int, array>
     */
    private function as_content_blocks($content): array
    {
        if (is_array($content)) {
            return $content;
        }

        $text = (string) $content;

        return trim($text) === '' ? [] : [['type' => 'text', 'text' => $text]];
    }

    /**
     * Encabezado del bloque de catálogo cuando la búsqueda trajo artículos.
     *
     * 🔴 DICE QUE ES UNA NOTA INTERNA QUE EL CLIENTE NO VE, y no es estilo (misión
     * objetivo-agente-whatsapp, 16/10/2026). El bloque se pega al final del último turno del
     * cliente (`build_messages_payload()`), así que el modelo lo leía como algo que el cliente
     * escribió o estaba mirando: en T12.22 contestó "las sopapas que aparecen ahí son para
     * destapar cañerías", hablándole al cliente de productos que el cliente nunca vio. La búsqueda
     * devuelve siempre los N más parecidos aunque no sirvan, así que también se le pide que no
     * mencione los que no tienen que ver con lo que pidió.
     */
    private const CATALOG_HEADER = '[Nota interna del sistema, el cliente no la ve] Resultado de buscar la consulta'
        .' del cliente en el catálogo del negocio. Usá solo los productos que sirven para lo que pidió. Los que'
        .' no sirven no los nombres, ni siquiera para decir que no sirven: el cliente no ve esta lista y para'
        .' él no existen. No hables de la búsqueda ni de "los productos que aparecen".'
        // Misión agente-busqueda-hibrida: la lista es una selección (producto por nombre + los más parecidos),
        // no el catálogo entero. La fórmula es la de CATALOG_EMPTY y FIXED_RULES ("lo consultás y le confirmás"),
        // que es la que detecta CONSULTA_PROMISE_PATTERN: va AL FINAL para no romper el comienzo que fija el test 28.
        .' Es una selección del catálogo, no el catálogo completo: si lo que pidió no está en la lista, no digas'
        .' que no lo tienen ni prometas verificarlo después: respondé sólo con [BUSCAR:<producto>] y el sistema te vuelve a llamar con lo que encuentre.';

    /**
     * Bloque de catálogo cuando la búsqueda no trajo nada.
     *
     * La búsqueda devuelve siempre los más parecidos si el catálogo está indexado; vuelve vacía
     * cuando el negocio no tiene el catálogo indexado (sin WhatsApp con IA, o todavía generándose).
     * O sea que "no encontró" NO quiere decir "no lo tienen", y el texto viejo ("no se encontraron
     * productos relevantes") empujaba al modelo a contestar que no hay.
     */
    private const CATALOG_EMPTY = '[Nota interna del sistema, el cliente no la ve] La búsqueda en el catálogo no'
        .' trajo productos para esta consulta. Eso no quiere decir que el negocio no los tenga: no digas que no'
        .' hay ni prometas verificarlo después. Si pregunta por un producto, respondé sólo con [BUSCAR:<producto>] y el sistema te vuelve a llamar con lo que encuentre.';

    /**
     * Arma el bloque de texto del catálogo relevante (RAG) con nombre, precio y stock de
     * cada artículo, tal como lo consume el system/user prompt.
     *
     * @param array                 $articles   Artículos devueltos por `search_similar_articles`
     *                                          (stdClass).
     * @param \App\Models\User|null $owner_user Dueño del bot, para el link a su tienda online.
     * @param array                 $carried_articles Productos del turno anterior (van bajo su propio encabezado).
     * @param array<int,string>     $photo_urls id => URL de los artículos con foto cargada.
     * @param array                 $agreed_articles Productos ya ofrecidos al cliente con stock (sección propia, antes de los arrastrados).
     * @param array                 $sold_out_articles Productos de la conversación sin stock (sección propia, cada línea marcada AGOTADO).
     *
     * @return string
     */
    private function build_catalog_block(array $articles, $owner_user = null, array $carried_articles = [], array $photo_urls = [], array $agreed_articles = [], array $sold_out_articles = []): string
    {
        if (empty($articles) && empty($carried_articles) && empty($agreed_articles) && empty($sold_out_articles)) {
            return self::CATALOG_EMPTY;
        }

        // Misión asistente-diario-20261206 (U8, G12): los artículos cuyo precio es el de la CAJA, una consulta para todo el catálogo.
        $boxes = $this->box_presentations_for_catalog(array_merge($articles, $carried_articles, $agreed_articles, $sold_out_articles), $owner_user);

        $lines = [];
        foreach ($articles as $article) {
            $lines[] = $this->format_article_line($article, $owner_user, $photo_urls, $boxes);
        }

        // Productos que ya se le ofrecieron al cliente (con stock), en su propia sección.
        if (! empty($agreed_articles)) {
            $lines[] = WhatsappTurnCatalogHelper::AGREED_HEADER;
            foreach ($agreed_articles as $article) {
                $lines[] = $this->format_article_line($article, $owner_user, $photo_urls, $boxes);
            }
        }

        // Productos de la conversación sin stock: no se ofrecen ni se anotan; cada línea lleva el sufijo AGOTADO.
        if (! empty($sold_out_articles)) {
            $lines[] = WhatsappTurnCatalogHelper::SOLD_OUT_HEADER;
            foreach ($sold_out_articles as $article) {
                $lines[] = $this->format_article_line($article, $owner_user, $photo_urls, $boxes) . WhatsappTurnCatalogHelper::SOLD_OUT_SUFFIX;
            }
        }

        // Con productos arrastrados el bloque abre igual con el encabezado normal (no con CATALOG_EMPTY).
        if (! empty($carried_articles)) {
            $lines[] = WhatsappTurnCatalogHelper::CARRIED_HEADER;
            foreach ($carried_articles as $article) {
                $lines[] = $this->format_article_line($article, $owner_user, $photo_urls, $boxes);
            }
        }

        return self::CATALOG_HEADER."\n".implode("\n", $lines);
    }

    /**
     * Qué artículos del catálogo se venden por CAJA: id => unidades de la caja (Truvari, chat 75: el agente dio como precio por
     * unidad el de la caja, porque la línea no decía la unidad de venta).
     *
     * Usa la misma regla que el asistente del dueño (`ArticleHelper::presentacion_multiplica_el_precio()`: vinoteca + presentación +
     * precio calculado). Sin el módulo Vinoteca no hace ninguna consulta. Una sola consulta por lote para todo el catálogo.
     *
     * @param  array                 $articles   Los artículos de todas las secciones del catálogo (stdClass o array).
     * @param  \App\Models\User|null $owner_user Dueño del bot.
     *
     * @return array<int,string>  id del artículo => unidades de la caja, ya dicho («6»). Sólo los de caja de 2 o más.
     */
    private function box_presentations_for_catalog(array $articles, $owner_user = null): array
    {
        if (is_null($owner_user) || ! \App\Http\Controllers\Helpers\UserHelper::hasExtencion('vinoteca', $owner_user)) {
            return [];
        }

        $ids = [];
        foreach ($articles as $article) {
            $id = (int) $this->article_field($article, 'id', 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        if (empty($ids)) {
            return [];
        }

        $boxes = [];

        foreach (\App\Models\Article::whereIn('id', array_unique($ids))->with('provider')->get() as $row) {
            if ((float) $row->presentacion < 2) {
                continue;
            }

            if (\App\Http\Controllers\Helpers\ArticleHelper::presentacion_multiplica_el_precio($row, $owner_user)) {
                $boxes[(int) $row->id] = rtrim(rtrim(number_format((float) $row->presentacion, 2, '.', ''), '0'), '.');
            }
        }

        return $boxes;
    }

    /**
     * Formatea un artículo del RAG como línea de texto plano ("- nombre | Precio: $x |
     * Stock: y | Link: https://..."), aceptando tanto stdClass (lo que devuelve
     * `search_similar_articles`) como array, de forma defensiva.
     *
     * @param array|object          $article
     * @param \App\Models\User|null $owner_user Dueño del bot, para el link a su tienda online.
     * @param array<int,string>     $photo_urls id => URL de los artículos con foto cargada.
     * @param array<int,string>     $boxes      id => unidades de la caja (box_presentations_for_catalog()): esos llevan « | Precio por: caja de N» al final.
     *
     * @return string
     */
    private function format_article_line($article, $owner_user = null, array $photo_urls = [], array $boxes = []): string
    {
        $name  = (string) $this->article_field($article, 'name', '');
        $price = $this->article_field($article, 'final_price', null);
        $stock = $this->article_field($article, 'stock', null);

        $line = '- '.$name;

        if ($price !== null && $price !== '') {
            $line .= ' | Precio: $'.number_format((float) $price, 2, ',', '.');
        }

        if ($stock !== null && $stock !== '') {
            // R4a: una persona del comercio confirmó en el chat que hay; el cero del sistema no es lo que tiene que leer el modelo.
            $line .= in_array((int) $this->article_field($article, 'id', 0), $this->human_confirmed_ids, true)
                ? ' | '.WhatsappHumanStockHelper::CONFIRMED_LABEL
                : ' | Stock: '.(int) $stock;
        }

        $url = $this->article_url($article, $owner_user);
        if ($url !== '') {
            $line .= ' | Link: '.$url;
        }

        // 🔴 SIN ESTE CAMPO LA FOTO DEL PRODUCTO NO SE PUEDE MANDAR NUNCA. El system prompt le
        // pide al modelo que cierre con `[FOTO:<código de barras>]`, y `GenerateWhatsappAiReplyJob`
        // resuelve el artículo por `bar_code`. Si la línea del catálogo no trae el código, el
        // modelo no tiene de dónde sacarlo: o se lo inventa (y no resuelve nada) o no escribe el
        // marcador. La consulta del RAG ya lo selecciona desde siempre
        // (`ArticleEmbeddingService::search_similar_articles`), pero se perdía acá.
        //
        // Va último a propósito: lo primero que lee el modelo tiene que ser lo que le sirve al
        // cliente (nombre, precio, stock, link). El código es maquinaria interna.
        $bar_code = trim((string) $this->article_field($article, 'bar_code', ''));
        if ($bar_code !== '') {
            $line .= ' | Código: '.$bar_code;
        }

        // Ticket 172: la Ref interna (`art<ID>`) es la llave con la que el modelo marca la foto (el `bar_code`
        // es nullable y no sirve de llave) y `Foto: sí|no` le dice si hay algo que mandar. Sin id no hay Ref.
        $article_id = (int) $this->article_field($article, 'id', 0);
        if ($article_id > 0) {
            $line .= ' | Foto: '.(isset($photo_urls[$article_id]) ? 'sí' : 'no').' | Ref: art'.$article_id;
        }

        // El precio es el de la caja, no el de la unidad (U8, G12). Va al FINAL: lo que viene antes no cambia.
        if ($article_id > 0 && isset($boxes[$article_id])) {
            $line .= ' | Precio por: caja de '.$boxes[$article_id];
        }

        return $line;
    }

    /**
     * Arma el link público del artículo en la tienda online del negocio, con el mismo
     * formato que usa App\Mail\Advise.
     *
     * OJO: a propósito NO se replica la condición `APP_ENV == 'production'` que tiene el
     * mail, y no hay que "corregirlo" agregándola:
     * (a) en el mail la condición existe porque una campaña disparada desde una máquina de
     *     desarrollo le llegaría igual a un cliente real con un link roto; el agente, en
     *     cambio, solo contesta conversaciones que entraron por un número de Kapso real con
     *     firma HMAC válida — si el bot está respondiendo, el entorno es productivo de hecho;
     * (b) con la condición puesta, esta funcionalidad sería imposible de probar fuera de
     *     producción, que es justo el agujero que vino a tapar la simulación de entrantes;
     * (c) el gate real y suficiente es que el negocio tenga tienda cargada (`users.online`).
     *
     * 🔴 OJO CON LAS DOS COLUMNAS QUE SE LLAMAN `online`, QUE NO SON LO MISMO:
     * `users.online` es un string con la URL de la tienda del negocio; `articles.online` es un
     * booleano (0/1, default 1) que dice si ESE artículo está publicado en la tienda. Hacen
     * falta las dos: sin la primera no hay dominio al que apuntar, y sin la segunda se arma un
     * link a un 404, porque el ecommerce lista con `->where('online', 1)` y un artículo
     * despublicado no tiene página. Un negocio puede tener miles de artículos en el ERP y solo
     * unos cientos publicados, así que el caso es la norma y no el borde.
     *
     * El artículo despublicado SÍ sigue apareciendo en el catálogo que ve la IA, con su precio
     * y su stock: se vende en el mostrador aunque no esté en la web, y contestar eso está bien.
     * Lo único que se le saca es el link.
     *
     * @param array|object          $article
     * @param \App\Models\User|null $owner_user
     *
     * @return string Vacío si no se puede armar el link (sin dueño, sin tienda, sin slug, o
     *                artículo no publicado en la tienda).
     */
    private function article_url($article, $owner_user): string
    {
        if (is_null($owner_user)) {
            return '';
        }

        // `articles.online`: si el artículo no está publicado, su URL pública da 404. Se corta
        // acá, antes de armar nada. El default de la columna es 1, así que un artículo viejo
        // sin el dato explícito se sigue tratando como publicado, igual que en la tienda.
        $article_online = $this->article_field($article, 'online', 1);
        if (! $article_online) {
            return '';
        }

        $online = trim((string) ($owner_user->online ?? ''));
        $slug   = trim((string) $this->article_field($article, 'slug', ''));

        if ($online === '' || $slug === '') {
            return '';
        }

        return $online.'/articulos/'.$slug.'/'.$owner_user->id;
    }

    /**
     * Lee un campo de un artículo del RAG sin importar si llegó como array o como objeto
     * (stdClass). `search_similar_articles` devuelve stdClass; se mantiene el soporte a
     * array por compatibilidad con el código anterior a este refactor.
     *
     * @param array|object $article
     * @param string       $key
     * @param mixed        $default
     *
     * @return mixed
     */
    private function article_field($article, string $key, $default)
    {
        if (is_array($article)) {
            return array_key_exists($key, $article) ? $article[$key] : $default;
        }

        if (is_object($article)) {
            return isset($article->$key) ? $article->$key : $default;
        }

        return $default;
    }

    /**
     * Arma el texto plano "Cliente: ..." / "Negocio: ..." por renglón, usado como
     * transcripción de la conversación para el endpoint de resumen.
     *
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history_messages
     *
     * @return string
     */
    private function build_transcript($history_messages): string
    {
        $lines = [];

        foreach ($history_messages as $message) {
            $body = trim((string) $message->body);
            if ($body === '') {
                continue;
            }

            $speaker = $message->direction === 'in' ? 'Cliente' : 'Negocio';
            $lines[] = $speaker.': '.$body;
        }

        return implode("\n", $lines);
    }

    /**
     * true si algún turno del payload lleva un bloque `image` (visión prendida y el cliente mandó
     * una foto que se pudo adjuntar). Decide si el modelo tiene que ver (ModelosIaHelper::resolver
     * con `$necesita_vision`).
     *
     * @param array<int, array{role: string, content: string|array}> $messages
     *
     * @return bool
     */
    private function payload_lleva_imagen(array $messages): bool
    {
        foreach ($messages as $turno) {
            if (! isset($turno['content']) || ! is_array($turno['content'])) {
                continue;
            }

            foreach ($turno['content'] as $bloque) {
                if (is_array($bloque) && ($bloque['type'] ?? '') === 'image') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Extrae el texto de la respuesta del proveedor (concatena todos los bloques `text`
     * del array `content`, forma de Anthropic que DeepSeek también devuelve), igual que el
     * comportamiento previo a este refactor.
     *
     * Misión modelos-ia-por-cliente: NO pasa a ModelosIaHelper::texto_de_respuesta() (el primer
     * bloque `text`) a propósito. Este método ya filtra por `type === 'text'`, así que un bloque
     * `thinking` adelante (DeepSeek Pro) no le molesta, y cambiarlo a "solo el primero" sería un
     * cambio de comportamiento para una respuesta de varios bloques de texto sin ningún beneficio.
     *
     * @param array|null $body Body decodificado de la respuesta HTTP.
     *
     * @return string
     */
    private function extract_text($body): string
    {
        $text = '';

        if (is_array($body) && isset($body['content']) && is_array($body['content'])) {
            foreach ($body['content'] as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'text' && isset($block['text'])) {
                    $text .= (string) $block['text'];
                }
            }
        }

        return trim($text);
    }

    /*
     * Acá vivía build_http_client(): el cliente HTTP hacia Anthropic con la configuración TLS de
     * config/services.php y un timeout de 60 segundos. Desde la misión proveedores-ia-deepseek lo
     * arma ProveedorIaHelper::cliente_http() para el proveedor que corresponda (con
     * TIMEOUT_SEGUNDOS, el mismo 60).
     */
}
