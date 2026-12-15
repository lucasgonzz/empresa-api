<?php

namespace App\Http\Controllers\Helpers;

use App\Models\WhatsappChatMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * R9 de asistente-diario-20261215-b. Cuánto le falta a un pedido para el ENVÍO SIN CARGO lo calcula el SISTEMA, no el modelo.
 *
 * 🔴 EL CASO REAL (Truvari, chat 81, prueba de Fernando): con un pedido de $75.000 y la regla «Envío sin cargo: Pedidos que superen los $80.000 pesos…», el
 * cliente preguntó tres veces «qué artículo puedo sumar para llegar al monto sin costo de envío» y el agente ofreció productos de $22.000 a $134.000
 * sin decir nunca que faltaban $5.000: el modelo no calcula lo que falta ni busca por precio, y si lo dijera el filtro de cotizaciones podría borrarlo
 * (los $5.000 no están en la regla). Por eso lo escribe el sistema DESPUÉS del filtro, como el total del pedido (`WhatsappOrderTotalHelper`).
 *
 * Qué hace (todo lo que no se puede leer con seguridad devuelve null y el turno sigue como siempre: ante la duda NO se calcula):
 *  1. `asks_to_reach_minimum()`: la pregunta pide sumar/llegar/completar Y nombra el envío sin cargo o el mínimo.
 *  2. `threshold()`: lee de la regla de envío del comercio UN monto claro de gratuidad y si es «más de» (estricto) o «desde» (inclusivo).
 *  3. `zone_lines()`: si el cliente nombró una zona con renglón propio en la regla (peaje, interior), ese renglón va literal.
 *  4. `cheapest_articles()`: hasta 4 artículos del dueño, activos, con stock y fuera del pedido, que cubren lo que falta (los más baratos).
 *  5. `plan()`: arma el bloque de texto que agrega el servicio. La regla y la zona van LITERALES: el sistema no interpreta si el peaje se suma, lo muestra.
 *
 * PHP 7.4 (empresa-api en producción).
 */
class WhatsappFreeShippingHelper
{
    /** Cuántos artículos como máximo se ofrecen para llegar al mínimo. */
    const SUGGESTIONS_MAX = 4;

    /** Cuántos días hacia atrás se buscan las zonas que el cliente nombró en el chat. */
    const ZONE_DAYS = 30;

    /** Cuántos mensajes del cliente se leen como máximo para buscar zonas. */
    const ZONE_MESSAGES_MAX = 300;

    /** Verbos con los que el cliente pregunta qué hacer para llegar al mínimo (sobre el texto normalizado). */
    const VERBS_PATTERN = '/\b(?:sumar|sumo|sumarle|sumarlo|agregar|agrego|agregarle|anadir|anado|llegar|llego|completar|completo|alcanzar|alcanzo|falta|faltan|faltaria|faltarian)\b/';

    /** Objetivos que nombran el envío sin cargo o el mínimo de envío (sobre el texto normalizado). */
    const TARGETS_PATTERN = '/\benvio gratis\b|\benvio sin (?:cargo|costo)\b|\bsin costo de envio\b|\bmonto minimo\b|\bminimo de envio\b/';

    /** «Mínimo de compra» solo: vale únicamente si la regla de VENTA del comercio no habla de mínimos (podría ser la compra mínima de una caja). */
    const PURCHASE_MINIMUM_PATTERN = '/\bminimo de compra\b/';

    /** Un renglón de la regla habla de gratuidad (sobre el texto normalizado). */
    const FREE_PATTERN = '/\bsin cargo\b|\bsin costo\b|\bsin recargo\b|\bgratis\b|\bgratuito\b|\bgratuita\b|\bbonificad[oa]\b/';

    /** Comparadores hacia abajo: el monto es un TOPE, no un mínimo. Si aparece uno en un renglón de gratuidad no se calcula. */
    const DOWNWARD_PATTERN = '/\bno (?:superen|supere|superan|alcancen|alcance|lleguen|llegue|pasen|pase)\b|\bhasta\b|\bmenos de\b|\bmenor(?:es)?\b|\binferior(?:es)?\b|\bpor debajo\b/';

    /** Comparadores hacia arriba ESTRICTOS: hay que superar el monto. */
    const STRICT_PATTERN = '/\b(?:superen|supere|superan|exceda|excedan)\b|\bsuperior(?:es)? a\b|\bmayor(?:es)? (?:a|que|de)\b|\bmas de\b|\bpor encima de\b/';

    /** Comparadores hacia arriba INCLUSIVOS: alcanza con llegar al monto. */
    const INCLUSIVE_PATTERN = '/\bdesde\b|\ba partir de\b|\bminimo de\b|\bigual o (?:mayor|superior)\b|\bo mas\b/';

    /** Un monto escrito en «mil» o «k» (no legible en cifras: no se calcula). */
    const UNREADABLE_AMOUNT_PATTERN = '/\b\d+\s*(?:mil|k)\b/';

    /** Palabras de un renglón de zona que no son un lugar (se descartan al buscar lugares con mayúscula). */
    const NOT_PLACES = ['zonas', 'envios', 'costo', 'interior', 'resto', 'pais', 'villa', 'barrio', 'ciudad', 'santa', 'parque', 'servicio', 'retiro', 'entregas', 'especiales'];

    /**
     * ¿El cliente pregunta qué sumar (o cuánto falta) para llegar al envío sin cargo? Un verbo Y un objetivo juntos. «Mínimo de compra» sin «envío»
     * sólo cuenta si la regla de venta del comercio no habla de mínimos.
     *
     * @param  string  $text  Lo que escribió el cliente (los mensajes sin responder).
     * @param  string  $sales_rule  La regla de venta del comercio ('' si no hay).
     * @return bool
     */
    public static function asks_to_reach_minimum(string $text, string $sales_rule = ''): bool
    {
        $normalized = self::normalize($text);

        if ($normalized === '' || ! preg_match(self::VERBS_PATTERN, $normalized)) {
            return false;
        }

        if (preg_match(self::TARGETS_PATTERN, $normalized)) {
            return true;
        }

        return (bool) preg_match(self::PURCHASE_MINIMUM_PATTERN, $normalized) && ! preg_match('/\bminim[oa]s?\b/', self::normalize($sales_rule));
    }

    /**
     * Lee de la regla de envío el monto a partir del cual el envío es sin cargo.
     *
     * Corta la regla por renglón u oración (sin cortar «$80.000»). Un segmento sirve si tiene palabra de gratuidad, exactamente UN importe en cifras y un
     * comparador hacia arriba: «superen / más de / mayor a» es estricto; «desde / a partir de / mínimo de» es inclusivo. Devuelve null (y el turno sigue
     * como hoy) si un segmento con gratuidad trae dos importes, un importe no legible («80 mil»), un comparador hacia abajo («no superen», «hasta»,
     * «menos de») o ninguno, o si dos segmentos dan montos distintos. «Costo: $7.000 … no superen los $80.000» no sirve: trae dos importes y ninguna
     * palabra de gratuidad.
     *
     * @param  string  $rule  La regla de envío tal como la cargó el dueño.
     * @return array{amount: float, strict: bool, line: string}|null  `line` es el segmento literal (sin los espacios invisibles U+200B).
     */
    public static function threshold(string $rule): ?array
    {
        $candidates = [];

        foreach (self::segments($rule) as $segment) {
            $normalized = self::normalize($segment);

            if (! preg_match(self::FREE_PATTERN, $normalized)) {
                continue;
            }

            // Un importe en «mil» o «k» no se puede leer en cifras: no se calcula nada.
            if (preg_match(self::UNREADABLE_AMOUNT_PATTERN, $normalized)) {
                return null;
            }

            $amounts = self::amounts_in($segment);

            // Un importe que no se pudo leer (null) o dos importes en un renglón de gratuidad: duda.
            if (in_array(null, $amounts, true) || count($amounts) >= 2) {
                return null;
            }

            // Sin importe: este renglón no dice cuánto (puede decirlo otro).
            if (count($amounts) === 0) {
                continue;
            }

            if (preg_match(self::DOWNWARD_PATTERN, $normalized)) {
                return null;
            }

            $is_strict    = (bool) preg_match(self::STRICT_PATTERN, $normalized);
            $is_inclusive = (bool) preg_match(self::INCLUSIVE_PATTERN, $normalized);

            // Sin comparador, o con los dos a la vez, no se sabe si el monto cuenta.
            if ($is_strict === $is_inclusive) {
                return null;
            }

            $candidates[] = ['amount' => (float) $amounts[0], 'strict' => $is_strict, 'line' => $segment];
        }

        if (empty($candidates)) {
            return null;
        }

        // Dos renglones de gratuidad que no coinciden: duda.
        foreach ($candidates as $candidate) {
            if (abs($candidate['amount'] - $candidates[0]['amount']) > 0.004 || $candidate['strict'] !== $candidates[0]['strict']) {
                return null;
            }
        }

        return $candidates[0];
    }

    /**
     * Los renglones de la regla que hablan de una zona (peaje, interior, localidad) y que nombran un lugar que el cliente escribió en el chat.
     *
     * Los lugares de un renglón son los items entre paréntesis («Villa Allende, Carlos Paz, Intercountry, La Calera») o, sin paréntesis, las palabras con
     * mayúscula de 5 letras o más que no son genéricas. Un item coincide si el cliente escribió el item completo o su última palabra (de 5 letras o más):
     * así «calera» alcanza para «La Calera» pero «Carlos» (un nombre propio) no alcanza para «Carlos Paz». El renglón del monto no se repite.
     *
     * @param  string  $rule  La regla de envío.
     * @param  string  $threshold_line  El renglón del monto (`threshold()['line']`), que no se repite acá.
     * @param  array<int,string>  $customer_texts  Lo que escribió el cliente en el chat (últimos ZONE_DAYS días).
     * @return array<int,string>  Los renglones literales, en el orden de la regla.
     */
    public static function zone_lines(string $rule, string $threshold_line, array $customer_texts): array
    {
        $customer_normalized = ' ' . self::normalize(implode(' ', $customer_texts)) . ' ';
        $threshold_words     = explode(' ', self::normalize($threshold_line));
        $lines               = [];

        foreach (preg_split('/\R/u', self::without_invisible($rule)) as $raw_line) {
            $line = trim($raw_line);

            if ($line === '' || strpos($line, trim($threshold_line)) !== false) {
                continue;
            }

            if (! preg_match('/\b(?:peaje|zonas?|interior|localidad(?:es)?)\b/', self::normalize($line))) {
                continue;
            }

            $places = [];

            if (preg_match('/\(([^)]*)\)/u', $line, $inside)) {
                foreach (preg_split('/\s*(?:,|;|\sy\s)\s*/u', $inside[1]) as $item) {
                    $item = trim($item);
                    if ($item !== '') {
                        $places[] = $item;
                    }
                }
            } else {
                // Sin paréntesis: palabras con mayúscula de 5 letras o más que no son genéricas ni están en el renglón del monto.
                if (preg_match_all('/\b\p{Lu}[\p{L}]{4,}\b/u', $line, $capitalized)) {
                    foreach ($capitalized[0] as $word) {
                        $normalized_word = self::normalize($word);
                        if (! in_array($normalized_word, self::NOT_PLACES, true) && ! in_array($normalized_word, $threshold_words, true)) {
                            $places[] = $word;
                        }
                    }
                }
            }

            foreach ($places as $place) {
                $normalized_place = self::normalize($place);
                $words            = explode(' ', $normalized_place);
                $last_word        = end($words);

                $says_it_whole = $normalized_place !== '' && strpos($customer_normalized, ' ' . $normalized_place . ' ') !== false;
                $says_last     = strlen($last_word) >= 5 && ! in_array($last_word, self::NOT_PLACES, true)
                    && strpos($customer_normalized, ' ' . $last_word . ' ') !== false;

                if ($says_it_whole || $says_last) {
                    $lines[] = $line;
                    break;
                }
            }
        }

        return $lines;
    }

    /**
     * Los artículos más baratos que cubren lo que le falta al pedido: del dueño, activos, no borrados, con stock mayor a 0 y fuera del pedido.
     *
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<int,int>  $exclude_ids  Artículos que ya están en el pedido.
     * @param  float  $missing  Lo que falta para el mínimo.
     * @param  bool  $strict  true si hay que SUPERAR el mínimo (el artículo tiene que costar más de lo que falta); false si alcanza con igualarlo.
     * @return array<int,object>  Filas (id, name, final_price), de menor a mayor precio (empate por id).
     */
    public static function cheapest_articles(int $owner_id, array $exclude_ids, float $missing, bool $strict): array
    {
        $query = DB::table('articles')
            ->select('id', 'name', 'final_price')
            ->where('user_id', $owner_id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->where('stock', '>', 0)
            ->where('final_price', '>', 0)
            ->where('final_price', $strict ? '>' : '>=', $missing);

        if (! empty($exclude_ids)) {
            $query->whereNotIn('id', array_map('intval', $exclude_ids));
        }

        return $query->orderBy('final_price')->orderBy('id')->limit(self::SUGGESTIONS_MAX)->get()->all();
    }

    /**
     * Arma lo que el sistema agrega a la respuesta: cuánto falta (o que ya llega), la regla literal, los artículos que cubren y la zona del cliente.
     *
     * @param  int  $chat_id  Chat del turno (de ahí salen las zonas que el cliente nombró).
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  string  $shipping_rule  La regla de envío del comercio.
     * @param  string  $sales_rule  La regla de venta del comercio ('' si no hay).
     * @param  string  $customer_text  Lo que escribió el cliente en este turno.
     * @param  array<int,array{id: int, cantidad: int}>  $lines  Los renglones del pedido (el llamador ya descartó el caso con pendientes, bajas o ilegibles).
     * @return array{block: string, order_ids: array<int,int>, suggested_ids: array<int,int>, reached: bool}|null  null si no hay nada que agregar.
     */
    public static function plan(int $chat_id, int $owner_id, string $shipping_rule, string $sales_rule, string $customer_text, array $lines): ?array
    {
        if (empty($lines) || ! self::asks_to_reach_minimum($customer_text, $sales_rule)) {
            return null;
        }

        $threshold = self::threshold($shipping_rule);

        if (is_null($threshold)) {
            return null;
        }

        // El subtotal con los precios del sistema (el mismo que el «Detalle del pedido:»). Un renglón sin precio, ajeno o dado de baja: no se calcula.
        $ids  = array_values(array_unique(array_map(function ($line) {
            return (int) $line['id'];
        }, $lines)));
        $rows = [];

        foreach (DB::table('articles')->select('id', 'final_price')->where('user_id', $owner_id)->where('status', 'active')->whereNull('deleted_at')->whereIn('id', $ids)->get() as $row) {
            $rows[(int) $row->id] = (float) $row->final_price;
        }

        $subtotal = 0.0;
        foreach ($lines as $line) {
            if (! isset($rows[(int) $line['id']]) || $rows[(int) $line['id']] <= 0) {
                return null;
            }

            $subtotal += round($rows[(int) $line['id']] * (int) $line['cantidad'], 2);
        }

        $subtotal = round($subtotal, 2);
        $amount   = round($threshold['amount'], 2);
        $reached  = $threshold['strict'] ? $subtotal > $amount : $subtotal >= $amount;
        $missing  = $reached ? 0.0 : round($amount - $subtotal, 2);

        $out = [];

        if ($reached) {
            $out[] = 'El pedido suma ' . self::money($subtotal) . ' y ya llega al mínimo para el envío sin cargo.';
        } elseif ($threshold['strict'] && $missing <= 0) {
            $out[] = 'El pedido suma ' . self::money($subtotal) . ': para el envío sin cargo tiene que superar ese monto.';
        } else {
            $out[] = 'El pedido suma ' . self::money($subtotal) . ': para el envío sin cargo faltan ' . ($threshold['strict'] ? 'más de ' : '') . self::money($missing) . ' en productos.';
        }

        $out[] = 'La regla del comercio: «' . $threshold['line'] . '»';

        // Los que lo cubren (sólo si todavía no llega).
        $suggested = $reached ? [] : self::cheapest_articles($owner_id, $ids, $missing, $threshold['strict']);

        if (! empty($suggested)) {
            $out[] = 'Lo más económico con stock que lo cubre:';
            foreach ($suggested as $article) {
                $out[] = '- ' . trim((string) $article->name) . ' — ' . self::money((float) $article->final_price);
            }
        }

        // La zona que el cliente nombró (en cualquier momento de los últimos ZONE_DAYS días: se lee de la base, no de los 20 del historial).
        $customer_texts = WhatsappChatMessage::where('whatsapp_chat_id', $chat_id)
            ->where('direction', 'in')
            ->where('created_at', '>=', now()->subDays(self::ZONE_DAYS))
            ->orderBy('id', 'DESC')
            ->limit(self::ZONE_MESSAGES_MAX)
            ->pluck('body')
            ->all();

        foreach (self::zone_lines($shipping_rule, $threshold['line'], $customer_texts) as $zone_line) {
            $out[] = 'Para su zona: «' . $zone_line . '»';
        }

        return [
            'block'         => implode("\n", $out),
            'order_ids'     => $ids,
            'suggested_ids' => array_map(function ($article) {
                return (int) $article->id;
            }, $suggested),
            'reached'       => $reached,
        ];
    }

    /**
     * Saca del texto del modelo las líneas con un importe («$35.000») o un enlace: cuando el sistema agrega la lista de artículos que cubren, el modelo no
     * puede haber nombrado precios propios (podrían contradecirla).
     *
     * @param  string  $text  Texto del modelo.
     * @return string  El texto sin esas líneas, sin más de dos saltos seguidos.
     */
    public static function strip_prices_and_links(string $text): string
    {
        $kept = [];

        foreach (preg_split('/\R/u', $text) as $line) {
            if (preg_match('/\$\s?\d|https?:\/\//iu', $line)) {
                continue;
            }

            $kept[] = $line;
        }

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $kept)));
    }

    /**
     * Divide la regla en segmentos: por renglón y, dentro de cada uno, por oración (el punto que cierra una oración, no el de «$80.000»).
     *
     * @param  string  $rule
     * @return array<int,string>  Segmentos sin los espacios invisibles U+200B, recortados y sin vacíos.
     */
    protected static function segments(string $rule): array
    {
        $segments = [];

        foreach (preg_split('/\R/u', self::without_invisible($rule)) as $line) {
            foreach (preg_split('/(?<=[.!?])\s+(?=[A-ZÁÉÍÓÚÑ¡¿])/u', $line) as $sentence) {
                $sentence = trim($sentence);
                if ($sentence !== '') {
                    $segments[] = $sentence;
                }
            }
        }

        return $segments;
    }

    /**
     * Los importes en cifras de un segmento («$80.000», «80.000 pesos»). Un importe que no se puede leer entra como null.
     *
     * @param  string  $segment
     * @return array<int,float|null>
     */
    protected static function amounts_in(string $segment): array
    {
        preg_match_all('/\$\s?(\d[\d.,]*)|(\d[\d.,]*)\s*(?:pesos|ars)\b/iu', $segment, $matches, PREG_SET_ORDER);

        $amounts = [];

        foreach ($matches as $match) {
            $raw = rtrim(isset($match[2]) && $match[2] !== '' ? $match[2] : $match[1], '.,');

            if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?$/', $raw)) {
                $amounts[] = (float) str_replace(',', '.', str_replace('.', '', $raw));
            } elseif (preg_match('/^\d+(?:,\d{1,2})?$/', $raw)) {
                $amounts[] = (float) str_replace(',', '.', $raw);
            } elseif (preg_match('/^\d+\.\d{1,2}$/', $raw)) {
                $amounts[] = (float) $raw;
            } else {
                $amounts[] = null;
            }
        }

        return $amounts;
    }

    /**
     * Importe como lo escribe un argentino: `$5.000` si es entero, `$199,27` si tiene centavos.
     *
     * @param  float  $amount
     * @return string
     */
    protected static function money(float $amount): string
    {
        $is_whole = abs($amount - round($amount)) < 0.005;

        return '$' . number_format($amount, $is_whole ? 0 : 2, ',', '.');
    }

    /**
     * Quita los espacios invisibles U+200B que trae la regla cuando se pegó desde el celular.
     *
     * @param  string  $text
     * @return string
     */
    protected static function without_invisible(string $text): string
    {
        return str_replace("\u{200B}", '', $text);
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
