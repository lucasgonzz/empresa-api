<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Support\Str;

/**
 * La cuenta de un renglón, hecha por el servidor, para el agente de WhatsApp (misión asistente-diario-20261217, tanda B, unidad B2, problema W13).
 *
 * 🔴 EL CASO REAL. Un cliente pidió «una bolsa de 100» precintos y preguntó «me confirmarías el precio»: el agente le había ofrecido el precinto a $23,59 c/u y
 * después contestó que el importe lo confirmaba el equipo. Con la marca `art<ID>x100` el sistema ya escribe «100 × … — $23,59 c/u = $2.359»; lo que faltaba es que
 * el modelo reciba la cuenta hecha y sepa que va la marca. Acá no hay reintento ni se agrega un total (eso fue R4 y se retiró): sólo una nota interna del turno. El
 * número que ve el cliente sale siempre de `[TOTAL]`, que pasa por la reconciliación (si falta un producto, «Subtotal parcial»).
 *
 * 🔴 ANTE LA DUDA, SIN CUENTA. La nota sale sólo si el cliente pregunta un precio o un importe en lo que todavía no se le contestó, y sólo con artículos ya
 * ofrecidos, con stock y con precio, que no se venden por caja y cuya unidad del precio se conoce. Las cantidades son enteros de 2 a 9999 de los últimos 8 mensajes
 * del cliente, sin las medidas («150 mm», «20 cm», «25 kg»), los decimales, las fracciones, las horas, «3x50», la plata («$5000», «24 mil pesos») ni «a las 18».
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class WhatsappAmountNoteHelper
{
    /** Cuántos mensajes recientes del cliente se miran para sacar las cantidades. */
    const MESSAGES_LOOKED_AT = 8;

    /** Cuántos artículos ofrecidos entran en la cuenta. */
    const MAX_ARTICLES = 3;

    /** Cuántas cantidades (las más recientes) entran en la cuenta. */
    const MAX_QUANTITIES = 2;

    /** Cantidad mínima y máxima que se toma por buena. */
    const MIN_QUANTITY = 2;
    const MAX_QUANTITY = 9999;

    /** Frases con las que el cliente pregunta un precio o un importe (sobre el texto sin tildes ni mayúsculas). */
    const PRICE_QUESTION = '/\b(cuanto|precio|precios|importe|sale|salen|cuesta|cuestan|vale|valen|costo|total|presupuesto|cotizacion|cotizar|cotizame)\b/u';

    /** Lo que, escrito pegado a un número, lo vuelve una medida, una hora o plata y no una cantidad de productos. */
    const NOT_A_QUANTITY_PATTERNS = [
        // Plata: «$5000», «$ 1.500».
        '/\$\s*\d[\d.,]*/u',
        // Plata dicha: «24 mil», «5 pesos», «3 lucas».
        '/\b\d[\d.,]*\s*(?:mil|pesos|pesitos|lucas|k)\b/u',
        // Hora: «18:30», «a las 18», «18hs».
        '/\b\d{1,2}:\d{2}\b/u',
        '/\ba las \d{1,2}\b/u',
        // Medidas: un número seguido de su unidad.
        '/\b\d[\d.,]*\s*(?:mm|cm|mts|mt|m|metros?|pulgadas?|pulg|kg|kgs|kilos?|gr|grs|gramos?|g|l|lts|litros?|w|watts?|v|volts?|a|amp|hs|hrs|h|micr|micrones?|cc|ml)\b/u',
        // Ancho por largo: «3x50», «3 x 50».
        '/\b\d+\s*x\s*\d+\b/u',
        // Decimales y fracciones: «2,5», «2.5», «3/4».
        '/\b\d+[.,]\d+\b/u',
        '/\b\d+\s*\/\s*\d+\b/u',
        // Miles con punto: «24.000».
        '/\b\d{1,3}(?:\.\d{3})+\b/u',
    ];

    /**
     * La nota interna del turno con la cuenta hecha, o '' si no corresponde.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history  Historial en orden cronológico.
     * @param  array  $agreed_articles  Los artículos ya ofrecidos con stock (stdClass o array con id, name, final_price), el más reciente primero.
     * @param  array<int,int>  $excluded_ids  Ids que nunca llevan cuenta (se venden por caja, unidad del precio sin cargar).
     * @param  string  $pending_customer_text  Lo que el cliente escribió y todavía no se le contestó.
     * @return string
     */
    public static function note($history, array $agreed_articles, array $excluded_ids, string $pending_customer_text): string
    {
        if (empty($agreed_articles) || ! self::asks_a_price($pending_customer_text)) {
            return '';
        }

        $quantities = self::recent_quantities($history);
        if (empty($quantities)) {
            return '';
        }

        $lines = [];
        $used  = 0;

        foreach ($agreed_articles as $article) {
            if ($used >= self::MAX_ARTICLES) {
                break;
            }

            $id    = (int) self::field($article, 'id');
            $price = (float) self::field($article, 'final_price');
            $stock = self::field($article, 'stock');

            if ($id <= 0 || $price <= 0 || in_array($id, $excluded_ids, true) || (! is_null($stock) && (float) $stock <= 0)) {
                continue;
            }

            $used++;

            foreach ($quantities as $quantity) {
                $lines[] = '- ' . $quantity . ' × ' . trim((string) self::field($article, 'name')) . ' (Ref art' . $id . ') = ' . self::money($price * $quantity);
            }
        }

        if (empty($lines)) {
            return '';
        }

        return "[Nota interna del sistema, el cliente no la ve] El cliente preguntó un precio o un importe. Cuentas hechas por el sistema con el precio del catálogo (usá la que corresponda a lo que pidió):\n"
            . implode("\n", $lines)
            . "\nCada cuenta es el importe de ESE producto, no el del pedido. Para darle un importe al cliente mandá la marca [TOTAL:...] con TODO el pedido y el sistema escribe las cuentas: no escribas importes vos. Si el cliente dijo un importe distinto, corregilo con estos números. No digas que el importe lo confirma el equipo.";
    }

    /**
     * ¿El cliente pregunta un precio o un importe?
     *
     * @param  string  $text
     * @return bool
     */
    public static function asks_a_price(string $text): bool
    {
        return (bool) preg_match(self::PRICE_QUESTION, self::normalize($text));
    }

    /**
     * Las cantidades más recientes que dijo el cliente: enteros de 2 a 9999 de sus últimos mensajes, sin medidas, plata, horas ni fracciones.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history
     * @return array<int,int>  De la más reciente a la más vieja, sin repetidos, hasta MAX_QUANTITIES.
     */
    public static function recent_quantities($history): array
    {
        $bodies = [];
        foreach ($history as $message) {
            if ($message->direction === 'in') {
                $bodies[] = (string) $message->body;
            }
        }

        $found = [];

        foreach (array_reverse(array_slice($bodies, -self::MESSAGES_LOOKED_AT)) as $body) {
            $text = ' ' . self::normalize($body) . ' ';

            foreach (self::NOT_A_QUANTITY_PATTERNS as $pattern) {
                $text = (string) preg_replace($pattern, ' ', $text);
            }

            if (preg_match_all('/\b\d+\b/u', $text, $matches)) {
                // Dentro de un mensaje, la última cantidad dicha es la más reciente.
                foreach (array_reverse($matches[0]) as $digits) {
                    $quantity = (int) $digits;
                    if ($quantity >= self::MIN_QUANTITY && $quantity <= self::MAX_QUANTITY && ! in_array($quantity, $found, true)) {
                        $found[] = $quantity;
                    }
                }
            }

            if (count($found) >= self::MAX_QUANTITIES) {
                break;
            }
        }

        return array_slice($found, 0, self::MAX_QUANTITIES);
    }

    /**
     * Un texto en minúsculas y sin tildes.
     *
     * @param  string  $text
     * @return string
     */
    protected static function normalize(string $text): string
    {
        return strtolower(Str::ascii($text));
    }

    /**
     * Un campo de un artículo que puede ser stdClass o array.
     *
     * @param  array|object  $article
     * @param  string  $field
     * @return mixed
     */
    protected static function field($article, string $field)
    {
        if (is_array($article)) {
            return isset($article[$field]) ? $article[$field] : null;
        }

        return isset($article->$field) ? $article->$field : null;
    }

    /**
     * Un importe como lo escribe el detalle del pedido: sin decimales si es entero, con dos si no.
     *
     * @param  float  $amount
     * @return string
     */
    protected static function money(float $amount): string
    {
        $amount = round($amount, 2);

        return '$' . number_format($amount, floor($amount) == $amount ? 0 : 2, ',', '.');
    }
}
