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
 * 🔴 LISTA DE ADMISIÓN (ronda 2). Ante la duda, sin cuenta: la nota sale sólo con UN artículo ya ofrecido (con stock y precio, que no se vende por caja ni tiene la
 * unidad del precio sin cargar) y UNA sola cantidad escrita de forma inequívoca en los últimos 8 mensajes del cliente:
 *  - «bolsa|paquete|caja|blister|pack de N» (con o sin «unidades»);
 *  - «N unidades|u|uds»;
 *  - «N <palabra que identifica a ese artículo>» pegadas («100 precintos»);
 *  - «<medida con unidad> x N» («150 mm x 100»).
 * Cualquier otro número en esos mensajes que no sea plata («$5000», «24 mil pesos») o una medida con unidad («150 mm») vuelve ambigua la cuenta y no hay nota:
 * «60 x 60 cm», «Av. X 123», «60 dientes», «30%», «3 cuotas», «codigo 4521», un teléfono, «entre las 9 y las 13», «disco de 115», «10 personas», «3" y media».
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class WhatsappAmountNoteHelper
{
    /** Cuántos mensajes recientes del cliente se miran para sacar la cantidad. */
    const MESSAGES_LOOKED_AT = 8;

    /** Cantidad mínima y máxima que se toma por buena. */
    const MIN_QUANTITY = 2;
    const MAX_QUANTITY = 9999;

    /** Frases con las que el cliente pregunta un precio o un importe (sobre el texto sin tildes ni mayúsculas). */
    const PRICE_QUESTION = '/\b(cuanto|precio|precios|importe|sale|salen|cuesta|cuestan|vale|valen|costo|total|presupuesto|cotizacion|cotizar|cotizame)\b/u';

    /** La unidad de una medida («150 mm», «20 cm», «25 kg», «3 pulgadas»), para reconocer un número que es una medida y no una cantidad. */
    const MEASURE_UNITS = 'mm|cm|mts|mt|m|metros?|pulgadas?|pulg|"|kg|kgs|kilos?|gr|grs|gramos?|g|l|lts|litros?|w|watts?|v|volts?|amp|micr|micrones?|cc|ml';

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
        // Un solo artículo posible: con dos, la cantidad podría ser de cualquiera.
        if (count($agreed_articles) !== 1 || ! self::asks_a_price($pending_customer_text)) {
            return '';
        }

        $article = reset($agreed_articles);
        $id      = (int) self::field($article, 'id');
        $price   = (float) self::field($article, 'final_price');
        $stock   = self::field($article, 'stock');
        $name    = trim((string) self::field($article, 'name'));

        if ($id <= 0 || $price <= 0 || $name === '' || in_array($id, $excluded_ids, true) || (! is_null($stock) && (float) $stock <= 0)) {
            return '';
        }

        $quantity = self::unambiguous_quantity($history, $name);
        if ($quantity === 0) {
            return '';
        }

        return "[Nota interna del sistema, el cliente no la ve] El cliente preguntó un precio o un importe. Cuenta hecha por el sistema con el precio del catálogo: es el importe de ESE producto si el cliente pide esa cantidad:\n"
            . '- ' . $quantity . ' × ' . $name . ' (Ref art' . $id . ') = ' . self::money($price * $quantity)
            . "\nEs la cuenta de ese producto, no la del pedido. Para darle un importe al cliente mandá la marca [TOTAL:...] con TODO el pedido y el sistema escribe las cuentas: no escribas importes vos. Si todavía falta algo del pedido, el total con envío lo confirma el equipo; el importe de este producto, no.";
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
     * La ÚNICA cantidad escrita de forma inequívoca en los últimos mensajes del cliente, o 0 si no hay ninguna, hay dos distintas o queda algún otro número que
     * no es plata ni una medida con unidad.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history
     * @param  string  $article_name  Nombre del artículo (sus palabras identifican el «N <palabra>»).
     * @return int
     */
    public static function unambiguous_quantity($history, string $article_name): int
    {
        $bodies = [];
        foreach ($history as $message) {
            if ($message->direction === 'in') {
                $bodies[] = (string) $message->body;
            }
        }

        $word = self::identifying_words_pattern($article_name);
        $units = self::MEASURE_UNITS;

        // Las formas admitidas: patrón y grupo con la cantidad. Se sacan del texto a medida que se encuentran.
        $admitted = [
            '/\b\d+\s*(?:' . $units . ')\s*x\s*(\d+)\b/u',
            '/\b(?:bolsa|paquete|caja|blister|pack)s?\s+de\s+(\d+)(?:\s+(?:unidades|unidad|uds|u))?\b/u',
            '/\b(\d+)\s*(?:unidades|unidad|uds|u)\b/u',
        ];

        if ($word !== '') {
            $admitted[] = '/\b(\d+)\s+(?:' . $word . ')\b/u';
        }

        $found = [];

        foreach (array_slice($bodies, -self::MESSAGES_LOOKED_AT) as $body) {
            $text = ' ' . self::normalize($body) . ' ';

            foreach ($admitted as $pattern) {
                if (preg_match_all($pattern, $text, $matches)) {
                    foreach ($matches[1] as $digits) {
                        $found[] = (int) $digits;
                    }
                    $text = (string) preg_replace($pattern, ' ', $text);
                }
            }

            // Lo que no es una cantidad pero tampoco confunde: plata y medidas con su unidad.
            foreach (['/\$\s*\d[\d.,]*/u', '/\b\d[\d.,]*\s*(?:mil|pesos|pesitos|lucas)\b/u', '/\b\d[\d.,]*\s*(?:' . $units . ')(?![a-z])/u'] as $harmless) {
                $text = (string) preg_replace($harmless, ' ', $text);
            }

            // Cualquier otro número vuelve ambigua la cuenta.
            if (preg_match('/\d/', $text)) {
                return 0;
            }
        }

        $found = array_values(array_unique($found));

        if (count($found) !== 1 || $found[0] < self::MIN_QUANTITY || $found[0] > self::MAX_QUANTITY) {
            return 0;
        }

        return $found[0];
    }

    /**
     * Las palabras que identifican al artículo (las de su nombre de 4 letras o más, sin unidades ni envases), como alternativa de un patrón, con su plural.
     *
     * @param  string  $name
     * @return string  '' si no tiene ninguna.
     */
    protected static function identifying_words_pattern(string $name): string
    {
        $skip  = array_merge(WhatsappMultiItemSearchHelper::UNIT_WORDS, WhatsappOrderRetentionHelper::GENERIC_WORDS);
        $words = [];

        foreach (preg_split('/[^a-z]+/', self::normalize($name), -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (strlen($token) >= 4 && ! in_array($token, $skip, true)) {
                $words[] = preg_quote(preg_replace('/(?:es|s)$/', '', $token), '/') . '(?:es|s)?';
            }
        }

        return implode('|', array_unique($words));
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
