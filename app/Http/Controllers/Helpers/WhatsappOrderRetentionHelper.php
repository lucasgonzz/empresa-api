<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\asistente_ia\BusquedaHibridaDeArticulosHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * El pedido del agente de clientes de WhatsApp CONSERVA sus renglones entre turnos (misión soporte-t190-m64, ticket #190, Truvari).
 *
 * 🔴 POR QUÉ EXISTE. K1 (`WhatsappOrderTotalHelper`) calcula el subtotal desde la marca `[TOTAL:...]`, pero confía en que el modelo
 * repita TODOS los renglones del pedido en cada turno. En el caso real el cliente pidió seis cosas; tras aclarar la variante de
 * Nicasia el modelo marcó cuatro y el sistema mostró un subtotal que parecía completo sin Rutini ni Fernet; con «te faltó el rutini»
 * el modelo acusó recibo y volvió a omitirlo. Ahora el SISTEMA es el dueño del estado del pedido:
 *
 *  - El último «Detalle del pedido» que escribió el sistema es el estado anterior (`previous_order_lines`).
 *  - `merge_with_previous` FUSIONA: lo que la marca omite del detalle anterior se re-agrega con su cantidad anterior, salvo que el
 *    cliente haya nombrado ese producto después (sacá / cambiame): ahí manda el cliente.
 *  - `uncovered_requests` CRUZA lo que el cliente pidió contra los renglones finales: lo pedido que no quedó cubierto pasa a ser un
 *    renglón pendiente («Falta confirmar») en vez de desaparecer en silencio.
 *
 * Todo es determinista (sin IA) y sin migraciones: el estado ya está persistido en el cuerpo del saliente y en
 * `ai_catalog_article_ids`. Cada re-agregado y cada pendiente detectado se loguea para que el análisis diario mida falsos positivos.
 *
 * Además concentra dos compuertas del mismo turno de armado de pedido: los enlaces que el cliente no pidió y el bloque de envío que
 * nadie preguntó.
 *
 * PHP 7.4 (empresa-api en producción): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 */
class WhatsappOrderRetentionHelper
{
    /**
     * Palabras (ya sin tildes y en minúsculas, como las devuelve `tokens()`) que describen el envase o el acto de pedir y no
     * identifican un producto: «una caja de Rutini» se distingue por «rutini», no por «caja». Se suman a las unidades de
     * `WhatsappMultiItemSearchHelper::UNIT_WORDS`.
     */
    const GENERIC_WORDS = [
        'caja', 'cajas', 'botella', 'botellas', 'bot', 'pack', 'packs', 'paquete', 'paquetes', 'bolsa', 'bolsas', 'lata', 'latas',
        'quiero', 'queria', 'quisiera', 'sumame', 'sumale', 'suma', 'agregame', 'agrega', 'anotame', 'mandame', 'pasame', 'dame',
        'necesito', 'llevo', 'falto', 'falta', 'faltaron', 'faltan', 'tambien', 'ademas', 'pedido', 'total', 'subtotal',
        'presupuesto', 'cambiame', 'sacame', 'sacalo', 'mejor', 'sean',
    ];

    /** Palabras cortas (3 letras) que nunca nombran un producto aunque estén en su nombre («con», «los», «sin»). */
    const SHORT_STOP_WORDS = ['con', 'sin', 'los', 'las', 'del', 'por', 'para', 'una', 'uno', 'mas', 'muy'];

    /** Palabras genéricas de nombre de artículo que no nombran un producto concreto. */
    const RAW_GENERIC_WORDS = ['vino', 'vinos', 'tinto', 'blanco', 'rosado', 'litro', 'litros', 'cc'];

    /** Verbos de pedido (sin tildes): una palabra de esta lista marca el mensaje como un pedido de productos. */
    const ORDER_VERBS = [
        'quiero', 'queria', 'quisiera', 'mandame', 'anotame', 'agregame', 'agrega', 'suma', 'sumame', 'sumale', 'pasame', 'dame',
        'necesito', 'llevo',
    ];

    /** Cantidades escritas con letras (sin tildes): «una caja», «dos botellas». */
    const NUMBER_WORDS = ['un', 'una', 'uno', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve', 'diez', 'docena', 'media'];

    /** Señales de que el cliente quiere QUITAR algo (sobre el texto ya sin tildes y con los tokens unidos por espacio). */
    const REMOVE_PATTERN = '/\b(?:saca|sacar|sacalo|sacame|saque|quita|quitar|quitalo|quitame|borra|borrar|borralo|elimina|eliminar|cancela|cancelar)\b|\bya no\b|\bno quiero\b|\bmejor no\b|\bsin (?:el|la|los|las)\b/u';

    /**
     * Raíces de verbos de quitar (ronda 8): la señal se detecta por RAÍZ y no por conjugación («sacás», «sacarme», «sacarías», «sacamos»,
     * «quitás», «cancelalo»...). Se aplica por palabra (token sin tildes) y no cuenta si la palabra es también parte del nombre de un
     * renglón del pedido. «olvid» sólo en imperativo («olvidate», «olvidalo»): «me olvidé el rutini» es un recordatorio, no una orden.
     */
    const REMOVE_ROOT_PATTERN = '/^(?:sac|saqu|quit|borr|elimin|cancel|anul|descont)\w*$|^olvid(?:a|ate|alo|ala|alos|alas|ese|elo)$/u';

    /**
     * Frases de quitar sin verbo de quitar (ronda 8): «no hace falta», «no me hace falta», «dejalo afuera», «no lo pongas», «no me mandes».
     * Mismo formato que REMOVE_PATTERN (sin tildes, tokens unidos por espacio).
     */
    const REMOVE_PHRASE_PATTERN = '/\b(?:' . self::NEGATORS . ') (?:(?:me|te|nos|le|les) )?hacen? falta\b|\bdeja\w* (?:afuera|fuera)\b|\bno (?:lo |la |los |las )?pong(?:as|ues)\b|\bno (?:me |nos )?mandes\b/u';

    /**
     * Negadores que dan vuelta un «hace falta» / «falt…» (ronda 9): «no», «ni», «tampoco», «nunca», «nada» («ya no» queda cubierto por «no»).
     * Única fuente de la lista: la usan REMOVE_PHRASE_PATTERN y NEGATED_MISSING_PATTERN.
     */
    const NEGATORS = 'no|ni|tampoco|nunca|nada';

    /** «falt…» negado («no hace falta», «tampoco me falta», «ni falta»): no es un recordatorio de que se olvidó algo. */
    const NEGATED_MISSING_PATTERN = '/\b(?:' . self::NEGATORS . ')\b(?: \w+){0,2}? falt\w*/u';

    /**
     * Señales DÉBILES de quitar (ronda 5): «sin gin», «mejor sin gin», «el gin no», «el gin no va», «ni el fernet». Valen para decidir si el
     * cliente quitó un renglón que NOMBRA, pero no para el chequeo de «quitar sin atribuir» (un «sin cargo» o un «no» suelto no deben mandar
     * todo a pendientes). El «no» sólo cuenta al final del segmento y si el segmento no es una pregunta.
     */
    const WEAK_REMOVE_PATTERN = '/\bsin\b|\bni (?:el|la|los|las)\b/u';

    /** «<producto> no» / «<producto> no va»: «no» al final del segmento (sin tildes, tokens unidos por espacio). */
    const TRAILING_NO_PATTERN = '/\bno(?: va| entra| lo quiero)?$/u';

    /** Primera palabra (sin tildes) con la que empieza una pregunta: «qué», «cuál», «cuánto», «es», «tenés»... */
    const QUESTION_STARTERS = ['que', 'cual', 'cuales', 'cuanto', 'cuanta', 'cuantos', 'cuantas', 'es', 'son', 'tenes', 'tienen', 'tiene', 'hay', 'como', 'donde', 'cuando', 'por', 'viene', 'vienen', 'puedo', 'podes', 'podria'];

    /**
     * Señales de que el cliente quiere CAMBIAR algo (mismo formato que REMOVE_PATTERN: texto sin tildes, tokens unidos por espacio).
     * Junto con REMOVE_PATTERN decide si una mención de un producto es una orden (quitar/cambiar) o sólo un comentario.
     */
    const CHANGE_PATTERN = '/\bcambi\w*|\ben vez de\b|\ben lugar de\b|\breemplaz\w*|\bmejor (?:no|sin|la|el|los|las)\b/u';

    /**
     * Señales de que el cliente SUMA algo al pedido (mismo formato que REMOVE_PATTERN: sin tildes, tokens unidos por espacio):
     * «sumame también un Rutini Malbec», «agregá otro», «y dos gin», «más fernet». OJO: los verbos de pedido (ORDER_VERBS: quiero,
     * dame, mandame, necesito, llevo...) NO son señal de sumar: «quiero la de malbec» o «dame la nicasia malbec» suelen ser el cliente
     * eligiendo una variante, no pidiendo algo extra (revisión 3). Sirven para distinguir «sumé una variante parecida» (el renglón
     * anterior se queda) de «cambié de variante» (el renglón anterior se reemplaza).
     */
    const ADD_PATTERN = '/\b(?:suma|sumame|sumale|agrega|agregame|agregale|anotame|tambien|ademas|otro|otra|otros|otras|mas)\b|\by (?:un|una|uno|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|media|docena|\d+)\b/u';

    /** Largo máximo (en caracteres) del texto de un pendiente por duda entre sumar y cambiar. */
    const DOUBT_PENDING_MAX_LENGTH = 60;

    /** Sufijo del pendiente cuando no se sabe si el producto nuevo va además o en lugar del renglón anterior. */
    const DOUBT_PENDING_SUFFIX = '(confirmá si va además o en lugar del nuevo)';

    /** Sufijo del pendiente cuando el cliente pidió quitar algo sin decir qué y se omitió este renglón: no se sabe si es el que quiso quitar. */
    const REMOVAL_PENDING_SUFFIX = '(confirmá si sigue en el pedido)';

    /** Palabras que se sacan del principio de una pieza antes de mostrarla como pendiente («quiero una caja de Rutini» → «una caja de Rutini»). */
    const LEADING_WORDS = [
        'quiero', 'queria', 'quisiera', 'me', 'te', 'falto', 'falta', 'faltaron', 'faltan', 'el', 'la', 'los', 'las', 'y', 'e',
        'tambien', 'ademas', 'sumame', 'sumale', 'agregame', 'anotame', 'mandame', 'pasame', 'dame', 'necesito', 'llevo', 'tambien',
    ];

    /** El cliente pidió ver un enlace: entonces los links del texto del modelo se conservan. */
    const LINK_REQUEST_PATTERN = '/\b(?:links?|enlaces?|p[aá]ginas?|web|tienda\s+online|comprar\s+online|d[oó]nde\s+(?:lo\s+)?veo)\b/iu';

    /** Oraciones que traen un enlace. */
    const LINK_PATTERN = '/https?:\/\//iu';

    /** Habla de envío (frases derivadas por el filtro o mensajes del cliente). */
    const SHIPPING_PATTERN = '/\benv[ií]o|\benviar\b|\bflete\b|\bdomicilio\b|\bdelivery\b|\breparto\b/iu';

    /** Forma de preguntar por el envío sin nombrarlo: «¿me lo llevan a La Calera?». Sólo se mira en lo que escribió el cliente. */
    const SHIPPING_CUSTOMER_PATTERN = '/\bllev(?:ar|an|[aá]s)\s+a\b|\bllega(?:n)?\s+a\b/iu';

    /** Cantidades en letras con su valor, para el renglón que se toma del texto del modelo (R1). */
    const NUMBER_VALUES = [
        'un' => 1, 'una' => 1, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7,
        'ocho' => 8, 'nueve' => 9, 'diez' => 10, 'docena' => 12,
    ];

    /**
     * Oraciones del modelo que NO enumeran el pedido (texto sin tildes, tokens unidos por espacio): niegan, difieren, ofrecen o
     * condicionan algo (R1). Ante la duda la oración entera no cuenta: perder un renglón lo deja en «Falta confirmar»; sumar uno
     * de más le muestra al cliente un precio de algo que no pidió.
     */
    const MODEL_NOT_AN_ORDER_PATTERN = '/\b(?:no|sin|menos|salvo|excepto|si|cuando|despues|luego|adelante|todavia|aparte|pendiente|falta|faltan|vemos|consulto|consultamos|confirmo|confirmamos|sumo|sumamos|sumar|agrego|agregamos|agregar|queres|quieras|puedo|podemos)\b/u';

    /** Palabras que pueden ir delante del producto y no lo cambian (R1): artículos, «sería» y el «te paso» de la enumeración. */
    const ORDER_ITEM_LEAD_WORDS = ['el', 'la', 'los', 'las', 'y', 'e', 'o', 'seria', 'serian', 'entonces', 'dale', 'te', 'tambien', 'ademas'];

    /** Frases de consulta del principio de una pieza, que no son parte del pedido (R4): «consultar el precio de», «cuánto sale». */
    const QUERY_PREFIX_PATTERN = '/^(?:(?:te\s+)?(?:quer[ií]a\s+)?(?:consultar|saber|preguntar)(?:\s+(?:el|los))?\s+precios?\s+de(?:l)?|precio\s+de(?:l)?|cu[aá]nto\s+(?:sale|salen|cuesta|cuestan|est[aá]|est[aá]n))\s+/iu';

    /** Afirmaciones y muletillas sueltas del final de una pieza (R4): «lijas de mano sisi» → «lijas de mano». */
    const TRAILING_FILLER_PATTERN = '/(?<=\S)[\s,.]+(?:s[ií]|sisi|sii|dale|ok|oka|porfa|gracias|maso)[\s.,!]*$/iu';

    /**
     * Reconcilia la marca del modelo con el estado que el sistema ya tenía del pedido y con lo que el cliente pidió.
     *
     * Orquesta `merge_with_previous` y `uncovered_requests` y arma la lista final de pendientes: primero los que declaró el modelo,
     * después los del detalle anterior que nada cubrió, los productos dados de baja y, al final, los pedidos que nadie cubrió.
     *
     * @param  array<int,array{id: int, cantidad: int}>  $marker_lines  Renglones de la marca (`extract_marker`).
     * @param  array<int,string>  $marker_pending  Pendientes declarados por el modelo (`?texto`).
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history  Historial en orden cronológico.
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  int  $chat_id  Chat (sólo para el log).
     * @param  string  $model_text  Texto del modelo de este turno (R1); vacío = no se suma ningún renglón desde el texto.
     * @param  array<int,string>  $turn_catalog  id => nombre de los artículos con stock que vio el modelo este turno (R1).
     * @return array{lines: array<int,array{id: int, cantidad: int}>, pending: array<int,string>, undeclared: array<int,string>, kept: array<int,int>}
     *         `lines` renglones finales; `pending` todos los pendientes; `undeclared` los que detectó el sistema y el modelo no
     *         declaró (piden una consulta para una persona); `kept` ids re-agregados desde el detalle anterior.
     */
    public static function reconcile(array $marker_lines, array $marker_pending, $history, int $owner_id, int $chat_id, string $model_text = '', array $turn_catalog = []): array
    {
        // Estado anterior del pedido: el último detalle que escribió el sistema.
        $previous = WhatsappOrderTotalHelper::previous_order_lines($history, $owner_id);

        // Lo que el cliente escribió DESPUÉS de ese detalle, mensaje por mensaje: si pidió quitar o cambiar un producto, manda su pedido.
        $customer_messages_after_block = self::customer_messages_after($history, (int) $previous['index']);

        $merged = self::merge_with_previous($marker_lines, $previous, $customer_messages_after_block, $owner_id);
        $lines  = $merged['lines'];

        // Pendientes que ya están declarados: los de la marca primero (son los más nuevos).
        $pending = array_values($marker_pending);

        // Renglones del detalle anterior que el modelo omitió y que no se sabe si el cliente cambió o sumó: se avisan, no se pierden.
        foreach ($merged['doubtful'] as $doubtful_text) {
            if (! self::contains_text($pending, $doubtful_text)) {
                $pending[] = $doubtful_text;
            }
        }

        // Tokens de lo que ya cubre el pedido (nombres de los renglones finales y textos de los pendientes de la marca).
        $names_by_id   = self::names_by_id(array_map(function ($line) {
            return (int) $line['id'];
        }, $lines), $owner_id);
        $cache         = [];
        $covering      = self::tokens_of(array_merge(array_values($names_by_id), $pending));

        // Pendientes del detalle anterior: siguen mientras nada los cubra (un renglón nuevo, por ejemplo la variante elegida, los resuelve).
        foreach ($previous['pending'] as $previous_pending) {
            $words = self::distinctive_words_cached($previous_pending, $owner_id, $cache);
            if (! empty($words) && (self::covered($words, $covering) || self::covered_by_a_line($words, $names_by_id))) {
                continue;
            }
            if (! self::contains_text($pending, $previous_pending)) {
                $pending[] = $previous_pending;
            }
        }

        // Productos del detalle anterior que ya no están disponibles: se avisan en vez de descartarse en silencio.
        foreach ($previous['unavailable'] as $unavailable_name) {
            $text = $unavailable_name . ' (no está disponible ahora)';
            if (! self::contains_text($pending, $text)) {
                $pending[] = $text;
            }
        }

        // R1 (asistente-diario-20261225, chat 186): lo que el texto del modelo suma y la marca omitió entra como renglón.
        $from_the_text = self::add_lines_named_by_the_model($history, $previous, $lines, $pending, $owner_id, $model_text, $turn_catalog, $chat_id);
        $lines         = $from_the_text['lines'];

        // Lo que el cliente pidió y ningún renglón ni pendiente cubre.
        $undeclared = self::uncovered_requests($history, $previous, $lines, $pending, $owner_id, $from_the_text['resolved']);
        foreach ($undeclared as $text) {
            $pending[] = $text;
        }

        if (! empty($merged['kept'])) {
            Log::channel('daily')->info('WhatsappOrderRetentionHelper: renglones re-agregados desde el detalle anterior.', [
                'chat_id' => $chat_id,
                'ids'     => $merged['kept'],
            ]);
        }

        if (! empty($merged['doubtful'])) {
            Log::channel('daily')->info('WhatsappOrderRetentionHelper: renglones omitidos con duda entre sumar y cambiar pasan a pendientes.', [
                'chat_id'    => $chat_id,
                'pendientes' => $merged['doubtful'],
            ]);
        }

        if (! empty($merged['replaced'])) {
            Log::channel('daily')->info('WhatsappOrderRetentionHelper: renglones del detalle anterior reemplazados por una variante nueva de la marca.', [
                'chat_id'   => $chat_id,
                'reemplazo' => $merged['replaced'],
            ]);
        }

        if (! empty($undeclared)) {
            Log::channel('daily')->info('WhatsappOrderRetentionHelper: pedidos del cliente sin cubrir pasan a pendientes.', [
                'chat_id'    => $chat_id,
                'pendientes' => $undeclared,
            ]);
        }

        return ['lines' => $lines, 'pending' => $pending, 'undeclared' => $undeclared, 'kept' => $merged['kept']];
    }

    /**
     * Fusiona los renglones de la marca con los del detalle anterior.
     *
     * Regla: un renglón del detalle anterior que la marca OMITE se re-agrega con su cantidad anterior, salvo dos excepciones:
     *
     *  (a) REEMPLAZO: la marca trae un renglón NUEVO (un id que no estaba en el detalle anterior) que comparte con el omitido una
     *      palabra que lo identifica («nicasia»). Compartir una palabra NO alcanza: puede ser un cambio de variante o una suma de
     *      un producto parecido («sumame un Rutini Malbec» con una caja de Rutini Cabernet Malbec ya pedida). Se decide mirando
     *      cada mensaje del cliente posterior al detalle que nombra a alguno de los dos (ver `decide_shared_word_line()`):
     *      cambio/quitar -> reemplazo; agregar -> el renglón viejo se re-agrega; sólo la variante, sin cantidad ni verbo («la de
     *      malbec») -> reemplazo; cualquier otro caso (cantidad sin verbo: «una rutini malbec») -> el renglón viejo va a
     *      PENDIENTES («confirmá si va además o en lugar del nuevo»). Principio: ante la duda el renglón viejo no se pierde en silencio.
     *      Cada renglón nuevo reemplaza a lo sumo uno.
     *  (b) OMISIÓN RESPETADA SÓLO CON SEÑAL: algún mensaje del cliente posterior al detalle nombra el producto Y en ese mismo
     *      mensaje pide quitarlo o cambiarlo (sacá el fernet, cambiame la nicasia, mejor sin el gin). Una mención sin esa señal
     *      («el fernet es branca?») es una pregunta o un comentario: no es una orden y el renglón se re-agrega.
     *
     * Ronda 4 (revisión 3): las señales se evalúan por SEGMENTO del mensaje (coma, «;», salto de línea, « y »), los verbos de pedido
     * (quiero, dame, mandame) no cuentan como «sumar», el renglón se nombra también con tokens de 3 letras («gin») y un «dale» o
     * «si, ese» que no nombra al renglón nuevo NO es un reemplazo (va a pendientes). Todo camino no clasificado termina en pendiente.
     *
     * Si el id está en los dos, gana la cantidad de la marca (es la más nueva). Orden: primero los del detalle anterior en su
     * orden, después los nuevos en el orden de la marca (los que reemplazaron a uno viejo quedan igual entre los nuevos).
     *
     * «Nombrado» = alguna de las palabras que IDENTIFICAN al renglón (las poco comunes en el catálogo: «rutini», «enemigo»; no
     * «malbec», que está en muchos nombres) aparece en el mensaje. Sin esto «la de malbec» impediría re-agregar tres vinos que
     * sólo comparten esa palabra.
     *
     * @param  array<int,array{id: int, cantidad: int}>  $marker_lines  Renglones de la marca.
     * @param  array  $previous  Salida de `WhatsappOrderTotalHelper::previous_order_lines()`.
     * @param  array<int,string>  $customer_messages_after  Mensajes del cliente posteriores al detalle anterior, uno por elemento.
     * @param  int  $owner_id  Dueño del catálogo.
     * @return array{lines: array<int,array{id: int, cantidad: int}>, kept: array<int,int>, replaced: array<int,array{old: int, new: int}>, doubtful: array<int,string>}
     */
    public static function merge_with_previous(array $marker_lines, array $previous, array $customer_messages_after, int $owner_id): array
    {
        // Cantidad de cada Ref de la marca, por id.
        $marker_quantities = [];
        foreach ($marker_lines as $line) {
            $marker_quantities[(int) $line['id']] = (int) $line['cantidad'];
        }

        // Ids que ya estaban en el detalle anterior: lo que la marca trae fuera de ellos es un renglón nuevo (candidato a reemplazo).
        $previous_ids = [];
        foreach ($previous['lines'] as $previous_line) {
            $previous_ids[(int) $previous_line['id']] = true;
        }

        $new_ids = [];
        foreach ($marker_lines as $line) {
            if (! isset($previous_ids[(int) $line['id']])) {
                $new_ids[] = (int) $line['id'];
            }
        }

        // Tokens del nombre de cada renglón nuevo, para buscar la palabra compartida con un renglón omitido.
        $new_names = self::names_by_id($new_ids, $owner_id);
        $new_tokens = [];
        foreach ($new_names as $new_id => $new_name) {
            $new_tokens[$new_id] = BusquedaHibridaDeArticulosHelper::tokens($new_name);
        }

        // Todos los SEGMENTOS de los mensajes del cliente posteriores al detalle, con sus señales. Cada mensaje se parte en segmentos
        // («sacá el gin» / «y sumame un rutini malbec»): la señal de quitar, cambiar o sumar sólo vale para lo que nombra el MISMO segmento.
        // Palabras crudas de todo lo que el pedido conoce (renglones anteriores, pendientes anteriores y renglones nuevos de la marca):
        // un segmento de quitar que no toca ninguna de ellas («sacá eso») no se puede atribuir a un renglón.
        $known_words = [];
        foreach ($previous['lines'] as $previous_line) {
            $known_words = array_merge($known_words, self::raw_name_tokens((string) $previous_line['name']));
        }
        foreach ($previous['pending'] as $previous_pending) {
            $known_words = array_merge($known_words, self::raw_name_tokens((string) $previous_pending));
        }
        foreach ($new_names as $new_name) {
            $known_words = array_merge($known_words, self::raw_name_tokens((string) $new_name));
        }
        $signal_messages = self::segment_signals($customer_messages_after, $known_words);

        // Segmentos que piden quitar o cambiar algo (sólo esos pueden justificar una omisión), ya tokenizados.
        $order_messages  = [];
        // Segmentos que piden QUITAR: ahí cualquier palabra cruda del nombre del renglón cuenta como «lo nombró» (sin filtro de rareza).
        $remove_messages = [];
        // Segmentos de quitar que NO se atribuyen por palabra: sólo los de verbo explícito y propios (no heredados ni débiles).
        $strong_remove_messages = [];
        // Segmentos que mencionan sin ninguna señal (ni quitar, cambiar o agregar), no son pregunta ni recordatorio: salvaguarda de mención.
        $mention_messages = [];
        // Segmentos que piden SUMAR (propio, heredado o por conector «también/además») sin quitar ni cambiar, no son pregunta ni recordatorio.
        // Si nombran un renglón que el modelo omitió, es contradictorio (el cliente pide sumar algo que ya estaba): salvaguarda final.
        $add_messages = [];
        foreach ($signal_messages as $signals) {
            if ($signals['add'] && ! $signals['remove'] && ! $signals['change'] && ! $signals['question'] && ! $signals['reminder']) {
                $add_messages[] = $signals['tokens'];
            }
            if ($signals['change']) {
                $order_messages[] = $signals['tokens'];
            }
            if ($signals['remove']) {
                $remove_messages[] = $signals['tokens'];
                if (! $signals['weak_only'] && ! $signals['inherited']) {
                    $strong_remove_messages[] = $signals['tokens'];
                }
            } elseif (! $signals['change'] && ! $signals['add'] && ! $signals['reminder'] && (! $signals['question'] || $signals['negated_question'])) {
                // Una pregunta con «no» sobre el producto y sin verbo claro («¿el gin no?») no es una pregunta limpia: es una mención muda.
                $mention_messages[] = $signals['tokens'];
            }
        }

        $unattributed_removal = false;
        foreach ($strong_remove_messages as $remove_tokens) {
            if (! self::covered_by_any($known_words, $remove_tokens)) {
                $unattributed_removal = true;
                break;
            }
        }

        // Palabras de producto de cada renglón nuevo, para ver si un mensaje del cliente lo nombra.
        $new_words = [];
        $word_cache = [];
        foreach ($new_names as $new_id => $new_name) {
            $new_words[$new_id] = self::distinctive_words_cached($new_name, $owner_id, $word_cache);
        }

        $cache    = [];
        $lines    = [];
        $kept     = [];
        $replaced = [];
        $doubtful = [];
        $seen     = [];
        $consumed = [];

        foreach ($previous['lines'] as $previous_line) {
            $id = (int) $previous_line['id'];

            if (isset($marker_quantities[$id])) {
                // Está en los dos: gana la cantidad de la marca.
                $lines[] = ['id' => $id, 'cantidad' => $marker_quantities[$id]];
                $seen[$id] = true;
                continue;
            }

            $identifying = self::identifying_words((string) $previous_line['name'], $owner_id, $cache);

            // Palabras con las que el cliente puede NOMBRAR el renglón: las que lo identifican más los tokens cortos («gin», «ron»).
            $naming = self::naming_words((string) $previous_line['name'], $identifying, $owner_id, $cache);

            // (a) Un renglón nuevo de la marca con la misma palabra identificadora es el reemplazo de este (cambio de variante).
            $replacement = 0;
            foreach ($new_tokens as $new_id => $tokens) {
                if (! isset($consumed[$new_id]) && self::covered_by_any($identifying, $tokens)) {
                    $replacement = (int) $new_id;
                    break;
                }
            }
            if ($replacement > 0) {
                $decision = self::decide_shared_word_line($naming, isset($new_words[$replacement]) ? $new_words[$replacement] : [], $signal_messages);

                Log::channel('daily')->info('WhatsappOrderRetentionHelper: renglón omitido que comparte palabra con uno nuevo de la marca.', [
                    'omitido'  => $id,
                    'nuevo'    => $replacement,
                    'decision' => $decision,
                ]);

                if ($decision === 'replace') {
                    $consumed[$replacement] = true;
                    $replaced[] = ['old' => $id, 'new' => $replacement];
                    continue;
                }

                if ($decision === 'doubt') {
                    // No se sabe si va además o en lugar: el renglón viejo sale de la cuenta pero se avisa como pendiente.
                    $doubtful[] = self::doubt_pending_text((string) $previous_line['name']);
                    continue;
                }

                // 'keep': el cliente sumó; sigue de largo y el renglón viejo se re-agrega más abajo con su cantidad anterior.
            }

            // (b) El cliente lo nombró en un mensaje que pide quitar o cambiar: es decisión suya (o del modelo con su aval).
            $ordered_by_customer = false;
            foreach ($order_messages as $message_tokens) {
                if (self::covered_by_any($naming, $message_tokens)) {
                    $ordered_by_customer = true;
                    break;
                }
            }
            // (b') Con señal de QUITAR en el mismo segmento, vale cualquier palabra cruda del nombre («gin» aunque haya cuatro gin).
            if (! $ordered_by_customer) {
                $raw_words = self::raw_name_tokens((string) $previous_line['name']);
                foreach ($remove_messages as $message_tokens) {
                    if (self::covered_by_any($raw_words, $message_tokens)) {
                        $ordered_by_customer = true;
                        break;
                    }
                }
            }
            if ($ordered_by_customer) {
                continue;
            }

            // Salvaguarda de mención (ronda 5): el cliente nombró este renglón en un segmento sin señal (ni quitar, ni cambiar, ni agregar)
            // y que no es pregunta («el gin dejalo, gracias»). Puede ser un «déjalo» (quitar) o un «dejalo» (mantener): no se sabe, va a
            // pendientes en vez de re-agregarse con un total completo. Una palabra compartida con otro renglón («malbec») no identifica.
            // Ronda 7: lo mismo si el cliente lo nombró en un segmento que pide SUMAR («y el gin también») y el modelo lo omitió: el pedido
            // es contradictorio, no se re-agrega como completo; lo resuelve una persona. Cuenta sólo la palabra propia del renglón (no la que
            // comparte con otro del pedido), así «sumame un Rutini Malbec» no toca al Rutini Cabernet omitido.
            if (self::is_silently_mentioned((string) $previous_line['name'], $id, $previous['lines'], $new_names, array_merge($mention_messages, $add_messages))) {
                $doubtful[] = self::doubt_pending_text((string) $previous_line['name'], self::REMOVAL_PENDING_SUFFIX);
                continue;
            }

            // Salvaguarda: el cliente pidió quitar algo que no se pudo atribuir a ningún renglón. No se re-agrega con un total
            // completo: este renglón omitido va a pendientes para confirmar si sigue.
            if ($unattributed_removal) {
                $doubtful[] = self::doubt_pending_text((string) $previous_line['name'], self::REMOVAL_PENDING_SUFFIX);
                continue;
            }

            $lines[]   = ['id' => $id, 'cantidad' => (int) $previous_line['cantidad']];
            $kept[]    = $id;
            $seen[$id] = true;
        }

        // Renglones nuevos de la marca, en su orden.
        foreach ($marker_lines as $line) {
            if (! isset($seen[(int) $line['id']])) {
                $lines[] = ['id' => (int) $line['id'], 'cantidad' => (int) $line['cantidad']];
            }
        }

        return ['lines' => $lines, 'kept' => $kept, 'replaced' => $replaced, 'doubtful' => $doubtful];
    }

    /**
     * Señales de un mensaje del cliente: ya tokenizado, si pide cambiar/quitar, si pide sumar y si trae una cantidad.
     *
     * «no quiero» y «ya no» son una orden de quitar, no un pedido: se sacan antes de buscar el verbo de pedido para que «no quiero
     * la nicasia» no cuente también como «agregar».
     *
     * @param  string  $body  Mensaje del cliente.
     * @param  array<int,string>  $product_words  Palabras (sin tildes) de los nombres de los renglones del pedido: una raíz de quitar que sea
     *                                            una de ellas es un producto y no un verbo.
     * @return array{tokens: array<int,string>, change: bool, remove: bool, add: bool, quantity: bool}
     */
    protected static function message_signals(string $body, array $product_words = []): array
    {
        $tokens = BusquedaHibridaDeArticulosHelper::tokens($body);
        $joined = implode(' ', $tokens);

        // ¿Es una pregunta? Termina en «?» o empieza con una palabra interrogativa. Una pregunta nunca es una orden débil ni una mención muda.
        $question = substr(rtrim($body), -1) === '?' || (! empty($tokens) && in_array($tokens[0], self::QUESTION_STARTERS, true));

        // Verbo de quitar por raíz: cualquier palabra que empiece con sac/quit/borr... que no sea parte del nombre de un renglón.
        $root_remove = false;
        foreach ($tokens as $token) {
            if (preg_match(self::REMOVE_ROOT_PATTERN, $token) && ! in_array($token, $product_words, true)) {
                $root_remove = true;
                break;
            }
        }

        $strong_remove = (bool) preg_match(self::REMOVE_PATTERN, $joined) || $root_remove || (bool) preg_match(self::REMOVE_PHRASE_PATTERN, $joined);
        $weak_remove   = (bool) preg_match(self::WEAK_REMOVE_PATTERN, $joined)
            || (! $question && (bool) preg_match(self::TRAILING_NO_PATTERN, $joined));
        $remove        = $strong_remove || $weak_remove;
        $change        = $remove || (bool) preg_match(self::CHANGE_PATTERN, $joined);

        // Sin las órdenes de quitar: lo que queda decide si hay un verbo de pedido o de agregar.
        $without_removal = trim(preg_replace('/\bno quiero\b|\bya no\b|\bmejor no\b/u', ' ', $joined));
        $add             = (bool) preg_match(self::ADD_PATTERN, $without_removal);
        // «también/además» son conectores: si al sacarlos ya no queda ninguna señal de sumar, el segmento sólo suma por el conector
        // (y no pide algo con un verbo de pedido como «quiero/dame», que sí es un pedido propio).
        $add_without_connector = (bool) preg_match(self::ADD_PATTERN, preg_replace('/\b(?:tambien|ademas)\b/u', ' ', $without_removal));
        $connector_only = $add && ! $add_without_connector && ! $remove && ! $change
            && ! (bool) preg_match('/\b(?:quiero|quisiera|queria|dame|damelo|mandame|pasame|necesito|pon\w*)\b/u', $without_removal);
        $quantity        = false;

        foreach (explode(' ', $without_removal) as $token) {
            if ($token === '') {
                continue;
            }
            if (preg_match('/^\d/', $token) || in_array($token, self::NUMBER_WORDS, true)) {
                $quantity = true;
            }
        }

        return [
            'tokens' => $tokens, 'change' => $change, 'remove' => $remove, 'add' => $add, 'quantity' => $quantity,
            'question' => $question, 'weak_only' => $remove && ! $strong_remove, 'inherited' => false, 'connector_only' => $connector_only,
            // «falto el rutini»: el cliente avisa que se olvidó algo; es un pedido de incluirlo, no una mención muda.
            // Ronda 8: sólo si «falt…» NO está negado («el gin no hace falta» quita; «no me falta nada» no recuerda nada).
            'reminder' => (bool) preg_match('/\bfalt\w*/u', $joined) && ! preg_match(self::NEGATED_MISSING_PATTERN, $joined),
            // Pregunta con «no» sobre el producto (sin señal de quitar: ésas ya son quitar): no es una pregunta limpia.
            'negated_question' => $question && ! $remove && in_array('no', $tokens, true),
        ];
    }

    /**
     * Segmentos de TODOS los mensajes del cliente con sus señales, aplicando la herencia de las enumeraciones: un segmento que no
     * tiene señal propia (ni quitar, ni cambiar, ni agregar), no es pregunta y no es un recordatorio («te faltó…») hereda la señal
     * del segmento anterior del MISMO mensaje: «sacá el fernet y el gin» → «y el gin» también quita. «sacá el gin y sumame un rutini»
     * no hereda en el segundo: tiene señal propia de agregar.
     *
     * @param  array<int,string>  $customer_messages  Mensajes del cliente posteriores al detalle, uno por elemento.
     * @param  array<int,string>  $product_words  Palabras de los nombres de los renglones del pedido (ver `message_signals`).
     * @return array<int,array>  Una entrada por segmento (ver `message_signals`), con `inherited` = true si la señal es heredada.
     */
    protected static function segment_signals(array $customer_messages, array $product_words = []): array
    {
        $all = [];

        // Último segmento (ya resuelto) del mensaje anterior del cliente: de ahí hereda un «y el gin también» que abre un mensaje nuevo.
        $last_of_previous_message = null;

        foreach ($customer_messages as $body) {
            $previous      = null;
            $is_first      = true;

            foreach (self::split_message_segments((string) $body) as $segment) {
                $signals = self::message_signals($segment, $product_words);

                $has_own_signal = $signals['remove'] || $signals['change'] || $signals['add'];
                if (! $has_own_signal && ! $signals['question'] && ! $signals['reminder'] && $previous !== null
                    && ($previous['remove'] || $previous['change'] || $previous['add'])) {
                    $signals['remove']    = $previous['remove'];
                    $signals['change']    = $previous['change'];
                    $signals['add']       = $previous['add'];
                    $signals['inherited'] = true;
                } elseif ($signals['connector_only'] && ! $signals['question']) {
                    // Segmento cuya única señal es «también/además»: hereda la señal del segmento anterior (del mismo mensaje, o del
                    // último del mensaje anterior si éste abre con «y/también/además» o es sólo «<producto> también»). Sin anterior con
                    // señal queda como sumar (add = true), como siempre.
                    $source = $previous;
                    if ($is_first) {
                        $source = self::opens_as_continuation($signals['tokens']) ? $last_of_previous_message : null;
                    }
                    if ($source !== null && ($source['remove'] || $source['change'] || $source['add'])) {
                        $signals['remove']    = $source['remove'];
                        $signals['change']    = $source['change'];
                        $signals['add']       = $source['add'];
                        $signals['inherited'] = true;
                    }
                }

                $previous = $signals;
                $is_first = false;
                $all[]    = $signals;
            }

            $last_of_previous_message = $previous;
        }

        return $all;
    }

    /**
     * ¿Un segmento de un mensaje nuevo continúa lo que dijo el cliente en el mensaje anterior? Sí si abre con «y», «también» o «además», o
     * si es sólo «<producto> también» (termina en el conector).
     *
     * @param  array<int,string>  $tokens  Tokens del segmento (sin tildes).
     * @return bool
     */
    protected static function opens_as_continuation(array $tokens): bool
    {
        if (empty($tokens)) {
            return false;
        }

        return in_array($tokens[0], ['y', 'tambien', 'ademas'], true)
            || in_array($tokens[count($tokens) - 1], ['tambien', 'ademas'], true);
    }

    /**
     * Decide qué pasa con un renglón del detalle anterior que el modelo omitió y que comparte una palabra identificadora con un
     * renglón NUEVO de la marca. Sólo cuentan los SEGMENTOS del cliente (posteriores al detalle) que nombran al renglón viejo o al
     * nuevo (uno que habla de otra cosa no dice nada de este caso), cada uno por separado:
     *
     *  1. alguno pide cambiar o quitar (y no suma en el mismo segmento) -> 'replace': el cliente cambió de variante;
     *  2. si no, alguno pide agregar de forma EXPLÍCITA (sumame, también, otro, «y un»...; no vale «quiero» ni «dame») -> 'keep':
     *     el cliente sumó, el renglón viejo se re-agrega con su cantidad anterior;
     *  3. si no, alguno mezcla cambiar y sumar -> 'doubt' (no se sabe qué quiso);
     *  4. si no, alguno trae cantidad sin verbo de agregar ni de cambiar («una rutini malbec») -> 'doubt';
     *  5. si no, 'replace' SÓLO si algún segmento nombra una palabra del renglón NUEVO («la de malbec», «quiero la nicasia malbec»):
     *     es la respuesta corta que elige la variante;
     *  6. todo lo demás («dale», «si, ese», ningún segmento nombra al renglón nuevo) -> 'doubt'. Salvaguarda general: un camino que
     *     no se pudo clasificar con claridad NUNCA reemplaza ni re-agrega; va a pendientes con subtotal parcial.
     *
     * Los 'doubt' van a pendientes («confirmá si va además o en lugar del nuevo»): subtotal parcial, nunca un total completo que
     * oculte un renglón que el cliente quizá quiere.
     *
     * @param  array<int,string>  $old_naming  Palabras con las que el cliente nombra al renglón omitido.
     * @param  array<int,string>  $new_words  Palabras de producto del renglón nuevo.
     * @param  array<int,array{tokens: array<int,string>, change: bool, add: bool, quantity: bool}>  $messages  Señales de cada segmento posterior al detalle.
     * @return string  'replace' | 'keep' | 'doubt'
     */
    protected static function decide_shared_word_line(array $old_naming, array $new_words, array $messages): string
    {
        $pure_change = false;
        $pure_add    = false;
        $mixed       = false;
        $quantity    = false;
        $names_new   = false;

        foreach ($messages as $message) {
            $names_old = self::covered_by_any($old_naming, $message['tokens']);
            $names_new_here = self::covered_by_any($new_words, $message['tokens']);

            if (! $names_old && ! $names_new_here) {
                continue;
            }

            if ($message['change'] && $message['add']) {
                $mixed = true;
            } elseif ($message['change']) {
                $pure_change = true;
            } elseif ($message['add']) {
                $pure_add = true;
            } elseif ($message['quantity']) {
                $quantity = true;
            } elseif ($names_new_here) {
                // Respuesta corta sin cantidad ni verbo de sumar que nombra al renglón nuevo.
                $names_new = true;
            }
        }

        if ($pure_change) {
            return 'replace';
        }
        if ($pure_add) {
            return 'keep';
        }
        if ($mixed || $quantity) {
            return 'doubt';
        }
        if ($names_new) {
            return 'replace';
        }

        return 'doubt';
    }

    /**
     * Parte un mensaje del cliente en segmentos para evaluar las señales (quitar, cambiar, sumar) por separado: por salto de línea,
     * coma, punto y coma y antes de « y » (la «y» queda al principio del segmento siguiente, porque «y un gin» es señal de sumar).
     *
     * @param  string  $body  Mensaje del cliente.
     * @return array<int,string>  Segmentos no vacíos (el mensaje entero si no hay separadores).
     */
    protected static function split_message_segments(string $body): array
    {
        $segments = [];

        foreach (preg_split('/[\n;,]+|\s+(?=[yY]\s)/u', $body, -1, PREG_SPLIT_NO_EMPTY) as $segment) {
            $segment = trim($segment);
            if ($segment !== '') {
                $segments[] = $segment;
            }
        }

        return empty($segments) ? [$body] : $segments;
    }

    /**
     * ¿Algún segmento sin señal nombra a este renglón con una palabra cruda que sólo él tiene entre los renglones del pedido?
     *
     * Se excluyen las palabras que comparte con otro renglón (anterior o nuevo de la marca): «la de malbec» no nombra a «El Enemigo
     * Malbec» en particular. «gin» sí identifica al Gin Bombay si es el único gin del pedido, aunque haya cuatro en el catálogo.
     *
     * @param  string  $name  Nombre del renglón omitido.
     * @param  int  $id  Id del renglón omitido.
     * @param  array<int,array>  $previous_lines  Renglones del detalle anterior (con `id` y `name`).
     * @param  array<int,string>  $new_names  Nombres de los renglones nuevos de la marca.
     * @param  array<int,array<int,string>>  $mention_messages  Tokens de los segmentos sin señal.
     * @return bool
     */
    protected static function is_silently_mentioned(string $name, int $id, array $previous_lines, array $new_names, array $mention_messages): bool
    {
        if (empty($mention_messages)) {
            return false;
        }

        // Palabras crudas de los demás renglones del pedido.
        $others = [];
        foreach ($previous_lines as $other_line) {
            if ((int) $other_line['id'] !== $id) {
                $others = array_merge($others, self::raw_name_tokens((string) $other_line['name']));
            }
        }
        foreach ($new_names as $new_name) {
            $others = array_merge($others, self::raw_name_tokens((string) $new_name));
        }

        $own_words = [];
        foreach (self::raw_name_tokens($name) as $word) {
            if (! in_array($word, $others, true)) {
                $own_words[] = $word;
            }
        }

        foreach ($mention_messages as $tokens) {
            if (self::covered_by_any($own_words, $tokens)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tokens crudos del nombre de un artículo con los que un cliente lo puede nombrar: letras solamente, 3 o más, sin palabras
     * genéricas (envase, unidad, pedido, «vino»), sin conectores cortos y sin medidas. Sin filtro de rareza: se usan sólo junto con
     * una señal explícita de quitar en el mismo segmento.
     *
     * @param  string  $name  Nombre del artículo (o texto de un pendiente).
     * @return array<int,string>
     */
    protected static function raw_name_tokens(string $name): array
    {
        $words = [];

        foreach (BusquedaHibridaDeArticulosHelper::tokens($name) as $token) {
            if (strlen($token) >= 3
                && BusquedaHibridaDeArticulosHelper::es_de_letras($token)
                && ! in_array($token, self::SHORT_STOP_WORDS, true)
                && ! in_array($token, self::RAW_GENERIC_WORDS, true)
                && ! in_array($token, WhatsappMultiItemSearchHelper::UNIT_WORDS, true)
                && ! in_array($token, self::GENERIC_WORDS, true)) {
                $words[] = $token;
            }
        }

        return array_values(array_unique($words));
    }

    /**
     * Palabras con las que un cliente NOMBRA un renglón: las que lo identifican más los tokens crudos cortos de su nombre (3 letras:
     * «gin», «ron») que `palabras_de_producto` descarta por tener menos de 4. Se excluyen las genéricas (envase, unidad, pedido) y
     * las que no están en el catálogo con ese sentido (sin artículos con esa palabra no se agregan). Una palabra corta común a
     * muchos artículos queda fuera igual que en `identifying_words` (mismo límite de «poco comunes»).
     *
     * @param  string  $name  Nombre del artículo.
     * @param  array<int,string>  $identifying  Palabras identificadoras ya calculadas (`identifying_words`).
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<string,int>  $cache  Caché de la llamada.
     * @return array<int,string>
     */
    protected static function naming_words(string $name, array $identifying, int $owner_id, array &$cache): array
    {
        $words  = $identifying;
        $counts = [];

        foreach (BusquedaHibridaDeArticulosHelper::tokens($name) as $token) {
            if (strlen($token) === 3
                && BusquedaHibridaDeArticulosHelper::es_de_letras($token)
                && ! in_array($token, self::SHORT_STOP_WORDS, true)
                && ! in_array($token, WhatsappMultiItemSearchHelper::UNIT_WORDS, true)
                && ! in_array($token, self::GENERIC_WORDS, true)) {
                $counts[$token] = true;
            }
        }

        foreach (array_keys($counts) as $token) {
            if (in_array($token, $words, true)) {
                continue;
            }
            $count = self::article_count($token, $owner_id, $cache);
            // Una palabra de 3 letras que está en pocos artículos (como mucho 2) identifica al renglón.
            if ($count > 0 && $count <= 2) {
                $words[] = $token;
            }
        }

        return $words;
    }

    /**
     * Texto del pendiente de un renglón omitido con duda: «<NOMBRE> (confirmá si va además o en lugar del nuevo)», de a lo sumo
     * 60 caracteres: se recorta el nombre (por palabras) para que entre el aviso completo.
     *
     * @param  string  $name  Nombre del artículo del renglón viejo.
     * @param  string  $suffix_text  Aviso que se pega al nombre (por defecto «va además o en lugar del nuevo»).
     * @return string
     */
    protected static function doubt_pending_text(string $name, string $suffix_text = self::DOUBT_PENDING_SUFFIX): string
    {
        $suffix = ' ' . $suffix_text;
        $room   = self::DOUBT_PENDING_MAX_LENGTH - mb_strlen($suffix);
        $name   = trim($name);

        if (mb_strlen($name) > $room) {
            $cut = mb_substr($name, 0, $room);
            // Si el corte cayó en medio de una palabra, se vuelve al último espacio.
            if (mb_substr($name, $room, 1) !== ' ' && mb_strrpos($cut, ' ') !== false) {
                $cut = mb_substr($cut, 0, mb_strrpos($cut, ' '));
            }
            $name = rtrim($cut);
        }

        return $name . $suffix;
    }

    /**
     * Cruza lo que el cliente pidió contra los renglones finales y los pendientes: lo que ninguno cubre es un pendiente nuevo.
     *
     * Ventana: si hay detalle anterior, los mensajes del cliente POSTERIORES a él (lo anterior ya lo cubrió ese detalle); si no,
     * todos los del historial. Sólo cuentan los mensajes con intención de pedido (varias piezas de catálogo, una cantidad, un
     * verbo de pedido o «falt…»): una consulta suelta («¿tenés rutini?») no es un renglón. Cada mensaje se parte en piezas con
     * `WhatsappMultiItemSearchHelper::split_segments` y una pieza está cubierta si TODAS sus palabras distintivas aparecen en el
     * nombre de algún renglón o en el texto de algún pendiente. Se descarta la pieza si su mensaje, o un mensaje posterior que
     * nombra sus palabras, pide quitarla.
     *
     * El texto del pendiente es la pieza MÁS VIEJA del historial con las mismas palabras distintivas, para conservar la cantidad
     * original («una caja de Rutini») aunque el cliente la haya recordado con «te faltó el rutini».
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history  Historial en orden cronológico.
     * @param  array  $previous  Salida de `previous_order_lines()`.
     * @param  array<int,array{id: int, cantidad: int}>  $final_lines  Renglones finales (ya fusionados).
     * @param  array<int,string>  $pending  Pendientes ya conocidos (marca, detalle anterior, bajas).
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<int,string>  $resolved_pieces  Piezas que ya se resolvieron con un renglón tomado del texto del modelo (R1).
     * @return array<int,string>  Textos de los pendientes nuevos, sin repetidos.
     */
    public static function uncovered_requests($history, array $previous, array $final_lines, array $pending, int $owner_id, array $resolved_pieces = []): array
    {
        $cache = [];

        // Los pendientes nuevos, con su texto, sus palabras y el mensaje del que salieron (hace falta para fusionarlos).
        $result = [];

        foreach (self::uncovered_pieces($history, $previous, $final_lines, $pending, $owner_id, $cache) as $item) {
            if (in_array($item['piece'], $resolved_pieces, true)) {
                continue;
            }

            $text = self::oldest_piece_text($item['words'], $item['inbound'], $owner_id, $cache, $item['piece']);

            if ($text === '' || self::contains_text(array_column($result, 'text'), $text) || self::contains_text($pending, $text)) {
                continue;
            }

            if (self::merge_into_earlier_pending($result, $item, $text)) {
                continue;
            }

            $result[] = ['text' => $text, 'words' => $item['words'], 'position' => $item['position']];
        }

        return array_column($result, 'text');
    }

    /**
     * Las piezas pedidas por el cliente que ningún renglón ni pendiente cubre (el recorrido de `uncovered_requests`, que
     * comparte con `add_lines_named_by_the_model`).
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history  Historial en orden cronológico.
     * @param  array  $previous  Salida de `previous_order_lines()`.
     * @param  array<int,array{id: int, cantidad: int}>  $final_lines  Renglones finales.
     * @param  array<int,string>  $pending  Pendientes ya conocidos.
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<string,int>  $cache  Caché de la llamada.
     * @return array<int,array{piece: string, words: array<int,string>, position: int, body: string, inbound: array}>
     */
    protected static function uncovered_pieces($history, array $previous, array $final_lines, array $pending, int $owner_id, array &$cache): array
    {

        // Lo que ya cubre el pedido: nombres de los renglones finales y textos de los pendientes.
        $names_by_id = self::names_by_id(array_map(function ($line) {
            return (int) $line['id'];
        }, $final_lines), $owner_id);
        $covering    = self::tokens_of(array_merge(array_values($names_by_id), $pending));

        // Mensajes del cliente con su posición, en orden.
        $inbound = [];
        for ($index = 0; $index < $history->count(); $index++) {
            $message = $history->get($index);
            if ($message->direction === 'in') {
                $inbound[] = ['index' => $index, 'body' => (string) $message->body];
            }
        }

        $window_start = (int) $previous['index'] >= 0 ? (int) $previous['index'] + 1 : 0;
        $result       = [];

        foreach ($inbound as $position => $item) {
            if ($item['index'] < $window_start) {
                continue;
            }

            // B4 (asistente-diario-20261217, W12): sin las anotaciones de audio entre corchetes («[golpe fuerte]»).
            $body   = self::without_audio_notes($item['body']);
            $pieces = WhatsappMultiItemSearchHelper::split_segments($body);

            // Palabras distintivas de cada pieza (vacío = la pieza no habla de productos del catálogo, o no parece un pedido: ver `request_words`).
            $pieces_words = [];
            foreach ($pieces as $piece) {
                $raw_words = self::distinctive_words_cached($piece, $owner_id, $cache);
                $kept      = self::request_words($piece, $raw_words);

                // Una pieza que antes entraba como pendiente y ahora se descarta queda en el log, para medir pérdidas en el análisis diario.
                if ($kept['rule'] !== '' && ! empty($raw_words) && ! self::covered($raw_words, $covering)) {
                    Log::channel('daily')->info('WhatsappOrderRetentionHelper: pieza descartada como pedido.', ['regla' => $kept['rule'], 'pieza' => mb_substr($piece, 0, 120)]);
                }

                $pieces_words[] = $kept['words'];
            }

            if (! self::has_order_intent($body, $pieces_words)) {
                continue;
            }

            // Pide quitar algo en este mismo mensaje: no se le suma un pendiente.
            if (self::asks_to_remove($body)) {
                continue;
            }

            foreach ($pieces as $piece_index => $piece) {
                $words = $pieces_words[$piece_index];

                if (empty($words) || self::covered($words, $covering) || self::covered_by_a_line($words, $names_by_id)
                    || self::covered_by_the_chosen_variant($words, $names_by_id, $inbound, $position, $owner_id, $cache)) {
                    continue;
                }

                if (self::removed_later($words, $inbound, $position)) {
                    continue;
                }

                $result[] = ['piece' => $piece, 'words' => $words, 'position' => $position, 'body' => $body, 'inbound' => $inbound];
            }
        }

        return $result;
    }

    /**
     * R1: suma como renglón lo que el TEXTO del modelo enumera dentro del pedido y la marca omitió.
     *
     * Misión asistente-diario-20261225 (AC2). Caso real (ferretería, chat 186): «Sería el Cetol satinado roble 1L, el
     * aguarrás de 1L, el pincel mecánico N°3 y el rodillo mini de 8 cm», con la marca sin el aguarrás: el detalle no lo
     * traía y quedaba en «Falta confirmar».
     *
     * Sólo para una pieza del cliente que nada cubre, y sólo si: una oración que afirma (sin preguntar, negar, diferir ni
     * ofrecer) nombra 2 o más renglones de la marca; el producto que la pieza NOMBRA (no un complemento) es además un ítem
     * de esa enumeración y ningún renglón lo tiene; y hay EXACTAMENTE UN artículo del catálogo del turno, fuera de los
     * renglones, con esa palabra. Ante la duda no agrega.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history  Historial en orden cronológico.
     * @param  array  $previous  Salida de `previous_order_lines()`.
     * @param  array<int,array{id: int, cantidad: int}>  $lines  Renglones finales.
     * @param  array<int,string>  $pending  Pendientes ya conocidos.
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  string  $model_text  Texto del modelo de este turno.
     * @param  array<int,string>  $turn_catalog  id => nombre.
     * @param  int  $chat_id  Chat (sólo para el log).
     * @return array{lines: array<int,array{id: int, cantidad: int}>, resolved: array<int,string>}  `lines` los renglones con
     *         los agregados al final; `resolved` las piezas que quedaron resueltas así (no van a «Falta confirmar»).
     */
    protected static function add_lines_named_by_the_model($history, array $previous, array $lines, array $pending, int $owner_id, string $model_text, array $turn_catalog, int $chat_id): array
    {
        $resolved = [];

        if (trim($model_text) === '' || empty($turn_catalog) || count($lines) < 2) {
            return ['lines' => $lines, 'resolved' => $resolved];
        }

        $cache = [];
        $line_ids = array_map(function ($line) {
            return (int) $line['id'];
        }, $lines);
        $line_names = self::names_by_id($line_ids, $owner_id);

        $sentences = self::enumerating_sentences($model_text, $line_names, $owner_id, $cache);
        if (empty($sentences)) {
            return ['lines' => $lines, 'resolved' => $resolved];
        }

        // Las palabras que ya tienen dueño en un renglón no sirven para elegir otro artículo.
        $line_tokens = self::tokens_of(array_values($line_names));

        foreach (self::uncovered_pieces($history, $previous, $lines, $pending, $owner_id, $cache) as $item) {
            /*
             * La palabra que elige el artículo es la que NOMBRA el producto en la pieza, nunca un complemento: en «un pincel para
             * barniz» es «pincel», no «barniz»; en «tarugos para durlock», «tarugos».
             */
            $word = self::head_word(self::clean_piece($item['piece']));

            if ($word === '' || self::word_in_tokens($word, $line_tokens) || ! self::is_an_item_of($word, $sentences)) {
                continue;
            }

            $candidates = [];

            foreach ($turn_catalog as $id => $name) {
                if (! in_array((int) $id, $line_ids, true) && self::word_in_tokens($word, self::tokens_of([(string) $name]))) {
                    $candidates[(int) $id] = (string) $name;
                }
            }

            // Con un solo candidato, además su nombre no puede traer la palabra como destino («PINCEL PARA BARNIZ»).
            if (count($candidates) === 1 && self::is_a_complement($word, (string) reset($candidates))) {
                continue;
            }

            if (count($candidates) !== 1) {
                continue;
            }

            $id       = (int) key($candidates);
            $quantity = self::leading_quantity(self::clean_piece($item['piece']));

            $lines[]    = ['id' => $id, 'cantidad' => $quantity];
            $line_ids[] = $id;
            $resolved[] = $item['piece'];

            Log::channel('daily')->info('WhatsappOrderRetentionHelper: renglón agregado desde el texto del modelo (la marca lo omitió).', [
                'chat_id'  => $chat_id,
                'id'       => $id,
                'nombre'   => reset($candidates),
                'cantidad' => $quantity,
                'pieza'    => mb_substr($item['piece'], 0, 120),
            ]);
        }

        return ['lines' => $lines, 'resolved' => $resolved];
    }

    /**
     * Las oraciones del modelo que enumeran el pedido: nombran 2 o más renglones y afirman (R1). No cuentan las preguntas
     * ni las que niegan, difieren, ofrecen o condicionan (MODEL_NOT_AN_ORDER_PATTERN).
     *
     * @param  string  $model_text  Texto del modelo.
     * @param  array<int,string>  $line_names  id => nombre de los renglones.
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<string,int>  $cache  Caché de la llamada.
     * @return array<int,string>  Las oraciones que cuentan, con su texto.
     */
    protected static function enumerating_sentences(string $model_text, array $line_names, int $owner_id, array &$cache): array
    {
        $result = [];

        /*
         * Se corta en el signo de cierre seguido de espacio (así «$4.203,54» no parte la oración), antes de «¿», después de «?»
         * aunque no haya espacio, en «;» y en el salto de línea.
         */
        foreach (preg_split('/(?<=[.!?…])\s+|(?<=\?)|(?=¿)|;|\R/u', $model_text, -1, PREG_SPLIT_NO_EMPTY) as $sentence) {
            $tokens = BusquedaHibridaDeArticulosHelper::tokens($sentence);

            if (strpos($sentence, '?') !== false || strpos($sentence, '¿') !== false
                || preg_match(self::MODEL_NOT_AN_ORDER_PATTERN, implode(' ', $tokens))) {
                continue;
            }

            $named = 0;
            foreach ($line_names as $name) {
                if (self::covered_by_any(self::identifying_words($name, $owner_id, $cache), $tokens)) {
                    $named++;
                }
            }

            if ($named >= 2) {
                $result[] = $sentence;
            }
        }

        return $result;
    }

    /**
     * La palabra que NOMBRA el producto de una frase: la primera que no es artículo, cantidad, medida ni envase («1 litro de
     * aguarrás» → «aguarras»; «el pincel N°3 para el barniz» → «pincel»).
     *
     * @param  string  $text  Pieza del cliente o ítem de la enumeración del modelo.
     * @return string  La palabra (sin tildes, en minúsculas), o '' si no hay.
     */
    protected static function head_word(string $text): string
    {
        // Si lo último salteado fue una cantidad o un envase, un «de» que le siga también se saltea («litro de aguarrás»).
        $after_quantity = false;

        foreach (BusquedaHibridaDeArticulosHelper::tokens($text) as $token) {
            if (isset(self::NUMBER_VALUES[$token]) || preg_match('/^\d+(?:d\d+)?[a-z]{0,3}$/', $token)
                || in_array($token, WhatsappMultiItemSearchHelper::UNIT_WORDS, true) || in_array($token, self::GENERIC_WORDS, true)) {
                $after_quantity = true;
                continue;
            }

            if (in_array($token, self::ORDER_ITEM_LEAD_WORDS, true) || ($token === 'de' && $after_quantity)) {
                $after_quantity = false;
                continue;
            }

            return $token;
        }

        return '';
    }

    /**
     * ¿La palabra es el producto de algún ítem de la enumeración? Los ítems se separan por coma, «:», «y», «+» o «más» (R1).
     *
     * @param  string  $word  Palabra de producto de la pieza.
     * @param  array<int,string>  $sentences  Oraciones que enumeran el pedido.
     * @return bool
     */
    protected static function is_an_item_of(string $word, array $sentences): bool
    {
        foreach ($sentences as $sentence) {
            foreach (preg_split('/(?<!\d),|,(?!\d)|[:+()]|\s(?:y|e|m[aá]s)\s/iu', $sentence, -1, PREG_SPLIT_NO_EMPTY) as $item) {
                $head = self::head_word($item);

                if ($head !== '' && BusquedaHibridaDeArticulosHelper::misma_palabra($word, $head)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * ¿En el nombre del artículo la palabra es el destino o el acompañamiento («… PARA BARNIZ», «… CON TANZA») y no el producto?
     *
     * @param  string  $word  Palabra de producto.
     * @param  string  $name  Nombre del artículo.
     * @return bool
     */
    protected static function is_a_complement(string $word, string $name): bool
    {
        $complement = false;

        foreach (BusquedaHibridaDeArticulosHelper::tokens($name) as $token) {
            if (BusquedaHibridaDeArticulosHelper::misma_palabra($word, $token)) {
                return $complement;
            }

            if ($token === 'para' || $token === 'con' || $token === 'sin') {
                $complement = true;
            }
        }

        return false;
    }

    /**
     * La cantidad con la que empieza una pieza ya limpia («dos lijas», «3 rodillos»), o 1. Un número del medio es una
     * medida («rodillo de 8 cm») y no cuenta.
     *
     * @param  string  $piece  Pieza limpia.
     * @return int
     */
    protected static function leading_quantity(string $piece): int
    {
        $tokens = BusquedaHibridaDeArticulosHelper::tokens($piece);
        $first  = isset($tokens[0]) ? $tokens[0] : '';

        if (preg_match('/^\d{1,3}$/', $first) && (int) $first > 0) {
            return (int) $first;
        }

        return isset(self::NUMBER_VALUES[$first]) ? self::NUMBER_VALUES[$first] : 1;
    }

    /**
     * R2: ¿la pieza ya quedó resuelta porque el cliente eligió después la variante que está en el pedido?
     *
     * Misión asistente-diario-20261225 (AC2, chat 186): pidió «Cetol roble claro 1l», le ofrecieron satinado o brillante y
     * contestó «El satinado»; «Cetol roble claro 1l» seguía en «Falta confirmar». Exige un renglón con al menos 2 palabras
     * literales de la pieza, a lo sumo 1 que le falte, y un mensaje POSTERIOR (sin pedir quitar) que nombre una palabra del
     * renglón que la pieza no tenía.
     *
     * @param  array<int,string>  $words  Palabras distintivas de la pieza.
     * @param  array<int,string>  $line_names  id => nombre de los renglones finales.
     * @param  array<int,array{index: int, body: string}>  $inbound  Mensajes del cliente en orden.
     * @param  int  $position  Posición (dentro de `$inbound`) del mensaje de la pieza.
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<string,int>  $cache  Caché de la llamada.
     * @return bool
     */
    protected static function covered_by_the_chosen_variant(array $words, array $line_names, array $inbound, int $position, int $owner_id, array &$cache): bool
    {
        foreach ($line_names as $name) {
            $tokens  = self::tokens_of([$name]);
            $literal = 0;
            foreach ($words as $word) {
                if (self::word_in_tokens($word, $tokens)) {
                    $literal++;
                }
            }

            if ($literal < 2 || count($words) - $literal > 1) {
                continue;
            }

            // Las palabras del renglón que la pieza no dijo: con una de ellas el cliente elige la variante.
            $own_words = [];
            foreach (self::distinctive_words_cached($name, $owner_id, $cache) as $word) {
                if (! self::word_in_tokens($word, $words)) {
                    $own_words[] = $word;
                }
            }

            for ($next = $position + 1; $next < count($inbound); $next++) {
                $body = $inbound[$next]['body'];

                if (! self::asks_to_remove($body) && self::covered_by_any($own_words, BusquedaHibridaDeArticulosHelper::tokens($body))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * R3: el mismo pedido dicho dos veces queda en una sola viñeta, «A (B)».
     *
     * Misión asistente-diario-20261225 (AC2, chat 186): «dos lijas de 180» y después «lijas de mano sisi» salían como dos
     * pendientes. Se fusiona si A es de un mensaje ANTERIOR, todas sus palabras están en B y el mensaje de B no trae señal de
     * sumar («también», «otra», «y una»). No borra nada: B queda entre paréntesis. Si no entra en el largo, quedan las dos.
     *
     * @param  array<int,array{text: string, words: array<int,string>, position: int}>  $result  Pendientes nuevos (se modifica).
     * @param  array  $item  La pieza nueva (salida de `uncovered_pieces`).
     * @param  string  $text  Texto limpio de la pieza nueva.
     * @return bool  true si se fusionó.
     */
    protected static function merge_into_earlier_pending(array &$result, array $item, string $text): bool
    {
        if (preg_match(self::ADD_PATTERN, implode(' ', BusquedaHibridaDeArticulosHelper::tokens($item['body'])))) {
            return false;
        }

        foreach ($result as $key => $earlier) {
            if ($earlier['position'] >= $item['position'] || ! self::covered($earlier['words'], $item['words'])) {
                continue;
            }

            $merged = $earlier['text'] . ' (' . $text . ')';

            if (WhatsappOrderTotalHelper::clean_pending_text($merged) !== $merged) {
                continue;
            }

            $result[$key]['text'] = $merged;

            return true;
        }

        return false;
    }

    /** Palabras de dimensión que, detrás de «de», describen una medida y no un producto («de largo», «de ancho»). */
    const DIMENSION_WORDS = ['largo', 'ancho', 'alto', 'espesor', 'profundidad', 'diametro'];

    /**
     * Saca de un mensaje las anotaciones entre corchetes que agrega la transcripción de un audio («[golpe fuerte]», «[tos]»), también anidadas.
     *
     * @param  string  $body  Mensaje del cliente.
     * @return string
     */
    protected static function without_audio_notes(string $body): string
    {
        do {
            $before = $body;
            $body   = (string) preg_replace('/\[[^\[\]]*\]/u', ' ', $body);
        } while ($body !== $before);

        return trim((string) preg_replace('/[ \t]{2,}/u', ' ', $body));
    }

    /**
     * Las palabras de una pieza que cuentan como un PEDIDO, o [] si lo único que dice son medidas (misión asistente-diario-20261217, B4).
     *
     * 🔴 RONDA 2. Sólo queda una regla sobre las palabras distintivas de la pieza (`distinctive_words_cached` no cambia): las de dimensión detrás de «de» («de largo»,
     * «de ancho») no cuentan. Las reglas de la negación («no viene…») y de la señal propia en los audios se retiraron: perdían pedidos reales («2 enchufes que no
     * tienen toma a tierra», «veinte metros de cable», «el azulcito de 2,5»). Mejor una frase de más en «Falta confirmar» que un pedido perdido.
     *
     * @param  string  $piece  Pieza del cliente.
     * @param  array<int,string>  $words  Sus palabras distintivas.
     * @return array{words: array<int,string>, rule: string}  `rule` dice por qué se descartó ('' si no se descartó).
     */
    protected static function request_words(string $piece, array $words): array
    {
        if (empty($words)) {
            return ['words' => [], 'rule' => ''];
        }

        $tokens = BusquedaHibridaDeArticulosHelper::tokens($piece);

        // Palabras de dimensión que vienen detrás de «de».
        $dimensions = [];
        foreach ($tokens as $index => $token) {
            if ($index > 0 && $tokens[$index - 1] === 'de' && in_array($token, self::DIMENSION_WORDS, true)) {
                $dimensions[] = $token;
            }
        }
        $kept = array_values(array_diff($words, $dimensions));

        return empty($kept) ? ['words' => [], 'rule' => 'dimension'] : ['words' => $kept, 'rule' => ''];
    }

    /**
     * Palabras de producto de un texto que tienen al menos un artículo activo del dueño con esa palabra, sin las de envase, de
     * pedido ni de unidad.
     *
     * @param  string  $text  Pieza o frase del cliente.
     * @param  int  $owner_id  Dueño del catálogo.
     * @return array<int,string>  Palabras, en orden, sin repetidos.
     */
    public static function distinctive_words(string $text, int $owner_id): array
    {
        $cache = [];

        return self::distinctive_words_cached($text, $owner_id, $cache);
    }

    /**
     * Saca del texto del modelo las oraciones que traen un enlace, salvo que el cliente haya pedido el link o dónde ver el producto.
     *
     * 🔴 Mientras se arma o se aclara un pedido, los enlaces del catálogo son ruido (Truvari recibió links mientras elegía la
     * variante de Nicasia). Se corta por oraciones, como `WhatsappOrderTotalHelper::strip_model_totals`, para no llevarse el resto.
     *
     * @param  string  $text  Texto del modelo, ya sin la marca.
     * @param  string  $customer_text  Mensajes pendientes del cliente.
     * @return string  El texto sin las oraciones con enlace (igual si el cliente pidió links).
     */
    public static function strip_unrequested_links(string $text, string $customer_text): string
    {
        if (preg_match(self::LINK_REQUEST_PATTERN, $customer_text) || ! preg_match(self::LINK_PATTERN, $text)) {
            return $text;
        }

        $kept_lines = [];

        foreach (preg_split('/\R/u', $text) as $line) {
            // Oraciones: se corta en el espacio que sigue a un signo de cierre, no en los puntos de una URL.
            $kept = [];
            foreach (preg_split('/(?<=[.!?])\s+/u', $line) as $sentence) {
                if (! preg_match(self::LINK_PATTERN, $sentence)) {
                    $kept[] = $sentence;
                }
            }

            $kept_lines[] = trim(implode(' ', $kept));
        }

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $kept_lines)));
    }

    /**
     * ¿Se habló de envío en este turno? Decide si el bloque «Nuestra regla de envío:» se agrega cuando lo disparó el filtro de
     * cotizaciones: una frase de total («con eso el total te queda $421.000») deriva, pero eso no es una pregunta por el envío.
     *
     * @param  array<int,string>  $derived_phrases  Frases que el filtro derivó al equipo.
     * @param  string  $customer_text  Mensajes pendientes del cliente.
     * @return bool  true si alguna frase derivada o algún mensaje del cliente habla de envío.
     */
    public static function talks_about_shipping(array $derived_phrases, string $customer_text): bool
    {
        if (preg_match(self::SHIPPING_PATTERN, implode("\n", $derived_phrases))) {
            return true;
        }

        return (bool) (preg_match(self::SHIPPING_PATTERN, $customer_text) || preg_match(self::SHIPPING_CUSTOMER_PATTERN, $customer_text));
    }

    /**
     * Mensajes del cliente posteriores a una posición del historial, uno por elemento (hace falta mirar cada mensaje por separado:
     * la señal de quitar o cambiar sólo vale si viene en el mismo mensaje que nombra el producto).
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history  Historial en orden cronológico.
     * @param  int  $after_index  Posición del detalle anterior (-1 = todo el historial).
     * @return array<int,string>  Cuerpos de los mensajes entrantes.
     */
    protected static function customer_messages_after($history, int $after_index): array
    {
        $bodies = [];

        for ($index = $after_index + 1; $index < $history->count(); $index++) {
            $message = $history->get($index);
            if ($message->direction === 'in') {
                $bodies[] = (string) $message->body;
            }
        }

        return $bodies;
    }

    /**
     * Nombres de los artículos activos del dueño, por id.
     *
     * @param  array<int,int>  $ids  Ids de artículos.
     * @param  int  $owner_id  Dueño del catálogo.
     * @return array<int,string>  id => nombre (los inactivos o ajenos no aparecen).
     */
    protected static function names_by_id(array $ids, int $owner_id): array
    {
        if (empty($ids)) {
            return [];
        }

        $names = [];
        $rows  = DB::table('articles')
            ->select('id', 'name')
            ->where('user_id', $owner_id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->get();

        foreach ($rows as $row) {
            $names[(int) $row->id] = (string) $row->name;
        }

        return $names;
    }

    /**
     * Tokens (minúsculas, sin tildes) de varios textos juntos.
     *
     * @param  array<int,string>  $texts  Textos.
     * @return array<int,string>
     */
    protected static function tokens_of(array $texts): array
    {
        return BusquedaHibridaDeArticulosHelper::tokens(implode(' ', $texts));
    }

    /**
     * ¿Todas las palabras aparecen (misma palabra, singular o plural) entre los tokens?
     *
     * @param  array<int,string>  $words  Palabras de producto.
     * @param  array<int,string>  $tokens  Tokens contra los que se compara.
     * @return bool  false si `$words` está vacío.
     */
    protected static function covered(array $words, array $tokens): bool
    {
        if (empty($words)) {
            return false;
        }

        foreach ($words as $word) {
            if (! self::word_in_tokens($word, $tokens)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Palabras que en el rubro nombran lo mismo (misión asistente-diario-20261222, AA5). Lista CERRADA y chica a propósito: cada grupo
     * que se sume tiene que venir de un caso real.
     */
    const TRADE_SYNONYMS = [
        ['tela', 'tejido', 'malla'],
    ];

    /**
     * ¿Algún renglón del pedido ya resuelve la pieza diciéndolo con otra palabra? (AA5).
     *
     * Ferre Total: «Tenés tela mosquitero de 150» quedó en «Falta confirmar» aunque el renglón «TEJIDO MOSQUITERO ALUMINIO 1,50M» ya
     * estaba cotizado. Se da por cubierta una pieza de 2 o más palabras si en UN renglón está cada una, literal o por un sinónimo de
     * TRADE_SYNONYMS, y al menos una literal. 🔴 Que falte «una sola palabra» no alcanza: con la carretilla cotizada se perdía «rueda
     * de carretilla». Ante la duda, queda pendiente.
     *
     * @param  array<int,string>  $words  Palabras distintivas de la pieza.
     * @param  array<int,string>  $line_names  Nombres de los renglones finales.
     * @return bool
     */
    protected static function covered_by_a_line(array $words, array $line_names): bool
    {
        if (count($words) < 2) {
            return false;
        }

        foreach ($line_names as $name) {
            $tokens  = self::tokens_of([$name]);
            $literal = 0;
            $covered = 0;

            foreach ($words as $word) {
                if (self::word_in_tokens($word, $tokens)) {
                    $literal++;
                    $covered++;
                } elseif (self::synonym_in_tokens($word, $tokens)) {
                    $covered++;
                }
            }

            if ($literal > 0 && $covered === count($words)) {
                Log::channel('daily')->info('WhatsappOrderRetentionHelper: pieza cubierta por un sinónimo de rubro.', [
                    'palabras' => $words,
                    'renglon'  => $name,
                ]);

                return true;
            }
        }

        return false;
    }

    /**
     * ¿Hay entre los tokens un sinónimo de rubro de la palabra? (AA5).
     *
     * @param  string  $word  Palabra.
     * @param  array<int,string>  $tokens  Tokens de un renglón.
     * @return bool
     */
    protected static function synonym_in_tokens(string $word, array $tokens): bool
    {
        foreach (self::TRADE_SYNONYMS as $group) {
            if (self::word_in_tokens($word, $group) && self::covered_by_any($group, $tokens)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿Alguna de las palabras aparece entre los tokens?
     *
     * @param  array<int,string>  $words  Palabras de producto.
     * @param  array<int,string>  $tokens  Tokens contra los que se compara.
     * @return bool
     */
    protected static function covered_by_any(array $words, array $tokens): bool
    {
        foreach ($words as $word) {
            if (self::word_in_tokens($word, $tokens)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿La palabra está entre los tokens, con equivalencia singular/plural?
     *
     * @param  string  $word  Palabra.
     * @param  array<int,string>  $tokens  Tokens.
     * @return bool
     */
    protected static function word_in_tokens(string $word, array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (BusquedaHibridaDeArticulosHelper::misma_palabra($word, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿La lista ya tiene ese texto (sin distinguir mayúsculas)?
     *
     * @param  array<int,string>  $list  Textos.
     * @param  string  $text  Texto a buscar.
     * @return bool
     */
    protected static function contains_text(array $list, string $text): bool
    {
        $needle = mb_strtolower(trim($text), 'UTF-8');

        foreach ($list as $item) {
            if (mb_strtolower(trim($item), 'UTF-8') === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cuántos artículos activos del dueño tienen la palabra en su nombre (palabra entera, singular o plural). Una consulta por
     * palabra y por llamada: `$cache` evita repetirla.
     *
     * @param  string  $word  Palabra de letras.
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<string,int>  $cache  Caché de la llamada (palabra => cantidad).
     * @return int
     */
    protected static function article_count(string $word, int $owner_id, array &$cache): int
    {
        if (isset($cache[$word])) {
            return $cache[$word];
        }

        $count = 0;
        foreach (BusquedaHibridaDeArticulosHelper::candidatos($owner_id, [$word]) as $row) {
            if (self::word_in_tokens($word, BusquedaHibridaDeArticulosHelper::tokens((string) $row->name))) {
                $count++;
            }
        }

        $cache[$word] = $count;

        return $count;
    }

    /**
     * Implementación de `distinctive_words()` con la caché de la llamada.
     *
     * @param  string  $text  Pieza o frase.
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<string,int>  $cache  Caché de la llamada.
     * @return array<int,string>
     */
    protected static function distinctive_words_cached(string $text, int $owner_id, array &$cache): array
    {
        $words = [];

        foreach (BusquedaHibridaDeArticulosHelper::palabras_de_producto($text) as $word) {
            if (! BusquedaHibridaDeArticulosHelper::es_de_letras($word)
                || in_array($word, WhatsappMultiItemSearchHelper::UNIT_WORDS, true)
                || in_array($word, self::GENERIC_WORDS, true)) {
                continue;
            }

            if (self::article_count($word, $owner_id, $cache) > 0) {
                $words[] = $word;
            }
        }

        return $words;
    }

    /**
     * Palabras que IDENTIFICAN a un renglón: las de su nombre que están en pocos artículos. Se toma el mínimo de artículos por
     * palabra y se aceptan las que no pasan el doble de ese mínimo: «NICASIA RED BLEND» → nicasia (2) y blend (1); «RUTINI CABERNET
     * MALBEC» → rutini y cabernet, no «malbec», que está en muchos nombres.
     *
     * @param  string  $name  Nombre del artículo.
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<string,int>  $cache  Caché de la llamada.
     * @return array<int,string>
     */
    protected static function identifying_words(string $name, int $owner_id, array &$cache): array
    {
        $counts = [];
        foreach (self::distinctive_words_cached($name, $owner_id, $cache) as $word) {
            $counts[$word] = self::article_count($word, $owner_id, $cache);
        }

        if (empty($counts)) {
            return [];
        }

        $limit = min($counts) * 2;

        return array_values(array_keys(array_filter($counts, function ($count) use ($limit) {
            return $count <= $limit;
        })));
    }

    /**
     * ¿El mensaje tiene intención de pedir productos? Dos o más piezas con productos del catálogo, una cantidad (dígito o en
     * letras), un verbo de pedido o «falt…» («te faltó el rutini»).
     *
     * @param  string  $body  Mensaje del cliente.
     * @param  array<int,array<int,string>>  $pieces_words  Palabras distintivas de cada pieza.
     * @return bool
     */
    protected static function has_order_intent(string $body, array $pieces_words): bool
    {
        $with_products = 0;
        foreach ($pieces_words as $words) {
            if (! empty($words)) {
                $with_products++;
            }
        }

        if ($with_products >= 2) {
            return true;
        }

        foreach (BusquedaHibridaDeArticulosHelper::tokens($body) as $token) {
            if (preg_match('/^\d/', $token)
                || in_array($token, self::NUMBER_WORDS, true)
                || in_array($token, self::ORDER_VERBS, true)
                || strpos($token, 'falt') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿El mensaje pide quitar algo (sacá, quitá, ya no, sin el...)?
     *
     * @param  string  $body  Mensaje del cliente.
     * @return bool
     */
    protected static function asks_to_remove(string $body): bool
    {
        return (bool) preg_match(self::REMOVE_PATTERN, implode(' ', BusquedaHibridaDeArticulosHelper::tokens($body)));
    }

    /**
     * ¿El mensaje pide cambiar algo (cambiame, en vez de, reemplazá, mejor la/el...)?
     *
     * @param  string  $body  Mensaje del cliente.
     * @return bool
     */
    protected static function asks_to_change(string $body): bool
    {
        return (bool) preg_match(self::CHANGE_PATTERN, implode(' ', BusquedaHibridaDeArticulosHelper::tokens($body)));
    }

    /**
     * ¿Un mensaje posterior del cliente nombra estas palabras y pide quitarlas?
     *
     * @param  array<int,string>  $words  Palabras distintivas de la pieza.
     * @param  array<int,array{index: int, body: string}>  $inbound  Mensajes del cliente en orden.
     * @param  int  $position  Posición (dentro de `$inbound`) del mensaje de la pieza.
     * @return bool
     */
    protected static function removed_later(array $words, array $inbound, int $position): bool
    {
        for ($next = $position + 1; $next < count($inbound); $next++) {
            if (self::asks_to_remove($inbound[$next]['body'])
                && self::covered($words, BusquedaHibridaDeArticulosHelper::tokens($inbound[$next]['body']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Texto con el que se muestra un pendiente: la pieza más vieja del historial con las mismas palabras distintivas, limpia.
     *
     * @param  array<int,string>  $words  Palabras distintivas del pendiente.
     * @param  array<int,array{index: int, body: string}>  $inbound  Mensajes del cliente en orden.
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<string,int>  $cache  Caché de la llamada.
     * @param  string  $fallback  Pieza actual, si ninguna otra coincide.
     * @return string  Texto limpio (hasta `PENDING_TEXT_MAX` caracteres).
     */
    protected static function oldest_piece_text(array $words, array $inbound, int $owner_id, array &$cache, string $fallback): string
    {
        foreach ($inbound as $item) {
            foreach (WhatsappMultiItemSearchHelper::split_segments($item['body']) as $piece) {
                $piece_words = self::distinctive_words_cached($piece, $owner_id, $cache);

                // Mismas palabras distintivas, en los dos sentidos.
                if (! empty($piece_words) && self::covered($words, $piece_words) && self::covered($piece_words, $words)) {
                    return self::clean_piece($piece);
                }
            }
        }

        return self::clean_piece($fallback);
    }

    /**
     * Limpia una pieza del cliente para mostrarla como pendiente: sin las palabras de pedido ni las frases de consulta del
     * principio, sin las afirmaciones sueltas del final, sin puntuación de los bordes y con tope de largo.
     *
     * R4 (asistente-diario-20261225, chat 186): salía «consultar el precio de Aguarrás 1l…» y «lijas de mano sisi».
     *
     * @param  string  $piece  Pieza del cliente.
     * @return string
     */
    protected static function clean_piece(string $piece): string
    {
        $text = self::without_leading_words(trim($piece));

        // La frase de consulta, sólo si detrás queda algo.
        $without_query = trim((string) preg_replace(self::QUERY_PREFIX_PATTERN, '', ltrim($text, "¿¡ ")));
        if ($without_query !== '' && $without_query !== ltrim($text, "¿¡ ")) {
            $text = self::without_leading_words($without_query);
        }

        // Las muletillas del final, de a una («sisi gracias»); el patrón exige que quede algo delante.
        do {
            $before = $text;
            $text   = (string) preg_replace(self::TRAILING_FILLER_PATTERN, '', $text);
        } while ($text !== $before);

        $text = trim((string) preg_replace('/^[\s.,;:!?¿¡]+|[\s.,;:!?¿¡]+$/u', '', $text));

        /*
         * Nunca una viñeta sin producto: «1 maso» (un mazo escrito con s) no puede quedar en «1». Si lo que queda no tiene ninguna
         * palabra, se muestra la pieza original recortada.
         */
        $has_word = false;
        foreach (BusquedaHibridaDeArticulosHelper::tokens($text) as $token) {
            if (BusquedaHibridaDeArticulosHelper::es_de_letras($token) && ! in_array($token, WhatsappMultiItemSearchHelper::UNIT_WORDS, true)) {
                $has_word = true;
                break;
            }
        }

        if (! $has_word) {
            $text = trim($piece);
        }

        return WhatsappOrderTotalHelper::clean_pending_text($text);
    }

    /**
     * El texto sin las palabras de pedido del principio (LEADING_WORDS); nunca se queda sin ninguna palabra.
     *
     * @param  string  $text  Pieza del cliente.
     * @return string  Las palabras que quedan, separadas por un espacio.
     */
    protected static function without_leading_words(string $text): string
    {
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        while (count($words) > 1) {
            $tokens = BusquedaHibridaDeArticulosHelper::tokens($words[0]);
            if (count($tokens) === 1 && in_array($tokens[0], self::LEADING_WORDS, true)) {
                array_shift($words);
                continue;
            }
            break;
        }

        return implode(' ', $words);
    }
}
