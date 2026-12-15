<?php

namespace App\Http\Controllers\Helpers;

use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * R4a de asistente-diario-20261215-b. Lo que una PERSONA del comercio confirma en el chat sobre el stock de un artículo vale más que el stock del
 * sistema (que suele estar en cero por un descuadre de carga).
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 139): la IA dijo que el bulón 1/4 x 3 1/2 «figura a $199,27 pero sin stock», una persona contestó desde el
 * celular «tenemos cuantos necesitas» y la IA siguió diciendo «sin stock» cuatro veces: el mismo turno le mandaba la línea «Stock: 0» y la sección
 * «SIN STOCK: no los ofrezcas», y esa orden ganaba a la consigna de «lo que dijo una persona vale».
 *
 * Cómo se resuelve (sin adivinar):
 *  1. Confirmación: una saliente de una persona (`manual` o `celular`), sin «?», de hasta 60 caracteres, que empieza (tras «sí», «hola», «dale»...) con
 *     tenemos / tengo / hay / queda / quedan y sigue con el fin del texto o con una palabra de una lista cerrada (stock, de, todos, cuantos, un número...).
 *     «tenemos que ver», «hay que pedirlo» o «tenemos reunión» NO confirman.
 *  2. Negación posterior de una persona («no tenemos», «no hay», «sin stock», «se terminó», «agotado»): borra lo confirmado hasta ahí.
 *  3. Artículo: la respuesta de la IA más cercana hacia atrás (dentro de los 10 mensajes previos) que nombra algún artículo de los que recordó. De los
 *     nombrados se miran los del dueño, activos y con stock <= 0: si es EXACTAMENTE uno, ése queda confirmado. Si son cero o varios no se marca ninguno
 *     (no se sabe a cuál contestaba la persona) y se deja la cita de lo que dijo y de a qué contestaba.
 *
 * Alcance: los mensajes de ese chat de los últimos 7 días (máximo 100). Nunca escribe el stock del artículo: una charla no mueve inventario.
 *
 * 🔴 NO lo conviertas en una guarda que borre «sin stock» del texto del modelo: es la misma familia de guardas que se retiraron por falsos positivos
 * (K9-B, N6). Acá sólo se corrige lo que VE el modelo, con un criterio acotado y anulable.
 *
 * PHP 7.4 (empresa-api en producción).
 */
class WhatsappHumanStockHelper
{
    /** Cuántos días hacia atrás vale una confirmación. */
    const DAYS = 7;

    /** Cuántos mensajes del chat se leen como máximo. */
    const MESSAGES_MAX = 100;

    /** Cuántos mensajes previos se miran para encontrar la respuesta de la IA a la que contestaba la persona. */
    const PREVIOUS_MESSAGES = 10;

    /** Largo máximo (en caracteres) del mensaje de una persona para que cuente como confirmación. */
    const CONFIRMATION_MAX_LENGTH = 60;

    /** Largo máximo de la frase de la IA que se cita. */
    const QUOTE_MAX_LENGTH = 200;

    /** Cuántas citas como máximo viajan al modelo (las más recientes). */
    const QUOTES_MAX = 2;

    /** Lo que dice la línea del catálogo de un artículo confirmado por una persona, en lugar de «Stock: 0». */
    const CONFIRMED_LABEL = 'Stock: confirmado por una persona del comercio';

    /** Encabezado de la nota interna del turno. */
    const NOTE_HEADER = '[Nota interna del sistema, el cliente no la ve] ';

    /**
     * Los mensajes ENTEROS (normalizados) que confirman que hay stock. Lista cerrada (ronda 2 de la revisión): cualquier cosa de más («tenemos de 3
     * nomás», «tenemos de otra marca», «hay 0», «quedan 2», «hay stock recien el jueves») cambia lo que se confirma y NO cuenta. Se admite un «si» delante.
     */
    const CONFIRMATIONS = [
        'tenemos', 'tengo', 'hay', 'tenemos stock', 'tengo stock', 'hay stock', 'tenemos si', 'tengo si', 'hay si',
        'tenemos cuantos necesitas', 'tenemos cuantas necesitas', 'tengo cuantos necesitas', 'tengo cuantas necesitas',
        'hay cuantos necesitas', 'hay cuantas necesitas', 'tenemos cuantos necesites', 'tenemos cuantas necesites',
    ];

    /** Con qué palabras empieza un entrante que es un pedido o una consulta de OTRA cosa (invalida un «tenemos» posterior). */
    const OTHER_REQUEST_PATTERN = '/^(?:tenes|tienen|tienes|hay|necesito|necesitamos|quiero|busco)\b/';

    /** «no hay problema», «no tenemos drama»…: no es una negación del stock. */
    const NOT_A_DENIAL_PATTERN = '/\bno (?:hay|tenemos|tengo) (?:ningun |ninguna )?(?:problemas?|dramas?|apuros?|inconvenientes?|drama|duda|dudas)\b/';

    /**
     * Lo que confirmó una persona del comercio en este chat y está vigente.
     *
     * @param  WhatsappChat  $chat  El chat del turno (sin guardar no hay nada que leer).
     * @return array{article_ids: array<int,int>, quotes: array<int,string>, names: array<int,string>}
     *         `article_ids` los artículos confirmados (stock del sistema <= 0); `quotes` las citas de confirmaciones que no se pudieron atribuir a un solo
     *         artículo (frases ya armadas para la nota); `names` id => nombre de los confirmados.
     */
    public static function confirmed_stock(WhatsappChat $chat): array
    {
        $empty = ['article_ids' => [], 'quotes' => [], 'names' => []];

        if (! $chat->exists) {
            return $empty;
        }

        try {
            // Los últimos mensajes del chat dentro de la ventana, en orden cronológico (sin borradores sin confirmar: el cliente nunca los recibió).
            $messages = WhatsappChatMessage::where('whatsapp_chat_id', (int) $chat->id)
                ->where('created_at', '>=', now()->subDays(self::DAYS))
                ->where(function ($query) {
                    $query->whereNull('ai_status')->orWhere('ai_status', '!=', 'a_confirmar');
                })
                ->orderBy('created_at', 'DESC')
                ->orderBy('id', 'DESC')
                ->limit(self::MESSAGES_MAX)
                ->get()
                ->reverse()
                ->values();

            // Artículos confirmados hasta el último mensaje (id => nombre) y citas de las confirmaciones sin artículo único.
            $confirmed = [];
            $quotes    = [];

            foreach ($messages as $index => $message) {
                if ($message->direction !== 'out' || ! in_array((string) $message->source, WhatsappChatHelper::FUENTES_DE_UNA_PERSONA, true)) {
                    continue;
                }

                $body = trim((string) $message->body);

                // La negación posterior de una persona borra todo lo confirmado hasta acá.
                if (self::is_denial($body)) {
                    $confirmed = [];
                    $quotes    = [];
                    continue;
                }

                if (! self::is_confirmation($body)) {
                    continue;
                }

                $resolved = self::article_the_person_answered($messages, $index, (int) $chat->user_id);

                // La persona contestaba a otra pregunta del cliente: no es una confirmación de ningún artículo ni hay qué citar.
                if (! empty($resolved['blocked'])) {
                    continue;
                }

                if (count($resolved['sold_out']) === 1) {
                    $row = $resolved['sold_out'][0];
                    $confirmed[(int) $row->id] = (string) $row->name;
                    continue;
                }

                // Cero o varios artículos sin stock: no se sabe a cuál contestó. Queda la cita de lo que dijo y de a qué contestaba.
                $quote = 'Una persona del comercio contestó «' . $body . '» en este chat';
                if ($resolved['previous_text'] !== '') {
                    $quote .= ', respondiendo a «' . $resolved['previous_text'] . '»';
                }
                $quotes[] = $quote . '. Vale más que el stock del sistema.';
            }

            if (! empty($confirmed)) {
                Log::channel('daily')->info('WhatsappHumanStockHelper: stock confirmado por una persona del comercio.', [
                    'chat_id'     => (int) $chat->id,
                    'article_ids' => array_keys($confirmed),
                ]);
            }

            return [
                'article_ids' => array_map('intval', array_keys($confirmed)),
                'quotes'      => array_slice($quotes, -self::QUOTES_MAX),
                'names'       => $confirmed,
            ];
        } catch (\Throwable $exception) {
            Log::channel('daily')->warning('WhatsappHumanStockHelper: no se pudo leer lo confirmado por una persona; el turno sigue como siempre.', [
                'chat_id' => (int) $chat->id,
                'error'   => $exception->getMessage(),
            ]);

            return $empty;
        }
    }

    /**
     * ¿El mensaje de una persona confirma que hay stock? Sólo si el mensaje ENTERO, normalizado y sin «?», está en la lista cerrada CONFIRMATIONS
     * (con un «si» delante opcional) y mide hasta 60 caracteres.
     *
     * @param  string  $body  Lo que escribió la persona.
     * @return bool
     */
    public static function is_confirmation(string $body): bool
    {
        $body = trim($body);

        if ($body === '' || strpos($body, '?') !== false || strpos($body, '¿') !== false || mb_strlen($body, 'UTF-8') > self::CONFIRMATION_MAX_LENGTH) {
            return false;
        }

        $normalized = self::normalize($body);

        if (strpos($normalized, 'si ') === 0) {
            $normalized = substr($normalized, 3);
        }

        return in_array($normalized, self::CONFIRMATIONS, true);
    }

    /**
     * ¿El mensaje de una persona dice que NO hay (o que se terminó)? Anula lo confirmado antes.
     *
     * @param  string  $body  Lo que escribió la persona.
     * @return bool
     */
    public static function is_denial(string $body): bool
    {
        // «no hay problema», «no tenemos drama», «no hay apuro» no dicen nada del stock.
        $normalized = (string) preg_replace(self::NOT_A_DENIAL_PATTERN, ' ', self::normalize($body));

        return (bool) preg_match('/\b(?:no tenemos|no tengo|no hay|no queda|no quedan|sin stock|se termino|se acabo|agotad[oa]s?)\b/', $normalized);
    }

    /**
     * La nota interna del turno: lo confirmado por una persona y las citas de lo que no se pudo atribuir. '' si no hay nada.
     *
     * @param  array<int,string>  $names  Nombres de los artículos confirmados.
     * @param  array<int,string>  $quotes  Citas armadas por `confirmed_stock()`.
     * @return string
     */
    public static function turn_note(array $names, array $quotes): string
    {
        $parts = [];

        if (! empty($names)) {
            $parts[] = 'Una persona del comercio confirmó en este chat que hay: ' . implode(', ', $names)
                . '. Vale más que el stock del sistema: no digas que no hay ni que lo consultás; cotizalo con su precio y sumalo al pedido.';
        }

        foreach ($quotes as $quote) {
            $parts[] = $quote;
        }

        return empty($parts) ? '' : self::NOTE_HEADER . implode(' ', $parts);
    }

    /**
     * Busca la respuesta de la IA a la que contestó el mensaje de la persona y qué artículos sin stock nombraba.
     *
     * Recorre hasta PREVIOUS_MESSAGES mensajes hacia atrás: la primera saliente de la IA que nombra (por precio o nombre, como el resto del
     * agente) algún artículo de los que recordó es la respuesta buscada. De esos artículos se devuelven los del dueño, activos y con stock <= 0.
     *
     * @param  \Illuminate\Support\Collection<int, WhatsappChatMessage>  $messages  Los mensajes del chat en orden cronológico.
     * @param  int  $index  Posición del mensaje de la persona.
     * @param  int  $owner_id  Dueño del catálogo.
     * @return array{sold_out: array<int,object>, previous_text: string, blocked?: bool}  `blocked` = un entrante que pregunta o pide otra cosa quedó en el medio; `previous_text` es la frase de la IA citada ('' si no hay ninguna).
     */
    protected static function article_the_person_answered($messages, int $index, int $owner_id): array
    {
        $nearest_text = '';

        for ($position = $index - 1; $position >= 0 && $position >= $index - self::PREVIOUS_MESSAGES; $position--) {
            $previous = $messages->get($position);

            // Un entrante que es una pregunta o un pedido de otra cosa entre la respuesta de la IA y el «tenemos»: la persona contestaba a eso.
            if ($previous->direction === 'in') {
                $incoming = trim((string) $previous->body);

                if (strpos($incoming, '?') !== false || preg_match(self::OTHER_REQUEST_PATTERN, self::normalize($incoming))) {
                    return ['sold_out' => [], 'previous_text' => '', 'blocked' => true];
                }

                continue;
            }

            if ($previous->direction !== 'out' || (string) $previous->source !== 'ia' || trim((string) $previous->body) === '') {
                continue;
            }

            if ($nearest_text === '') {
                $nearest_text = self::short_text((string) $previous->body);
            }

            $ids = array_values(array_unique(array_filter(array_map('intval', (array) $previous->ai_catalog_article_ids))));

            if (empty($ids)) {
                continue;
            }

            $rows = DB::table('articles')
                ->select('id', 'name', 'final_price', 'stock')
                ->where('user_id', $owner_id)
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->whereIn('id', $ids)
                ->get();

            $mentioned = [];
            foreach ($rows as $row) {
                if (WhatsappTurnCatalogHelper::mentions_article((string) $previous->body, $row)) {
                    $mentioned[] = $row;
                }
            }

            if (empty($mentioned)) {
                continue;
            }

            // Sin stock en el sistema: dato no vacío y menor o igual a cero (un stock sin dato no es un cero).
            $sold_out = array_values(array_filter($mentioned, function ($row) {
                return ! is_null($row->stock) && $row->stock !== '' && (float) $row->stock <= 0;
            }));

            return ['sold_out' => $sold_out, 'previous_text' => self::short_text((string) $previous->body)];
        }

        return ['sold_out' => [], 'previous_text' => $nearest_text];
    }

    /**
     * El texto en una línea y recortado a QUOTE_MAX_LENGTH caracteres (para citarlo en la nota).
     *
     * @param  string  $text
     * @return string
     */
    protected static function short_text(string $text): string
    {
        $one_line = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($one_line, 'UTF-8') > self::QUOTE_MAX_LENGTH ? rtrim(mb_substr($one_line, 0, self::QUOTE_MAX_LENGTH, 'UTF-8')) . '…' : $one_line;
    }

    /**
     * Minúsculas, sin tildes, con todo lo que no es letra o número como espacio y los espacios colapsados.
     *
     * @param  string  $text
     * @return string
     */
    protected static function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($text))));
    }
}
