<?php

namespace App\Http\Controllers\Helpers;

use App\Models\WhatsappChat;
use Illuminate\Support\Facades\DB;

/**
 * El subtotal de un presupuesto o pedido del agente de clientes de WhatsApp lo calcula el SISTEMA, no el modelo
 * (misión asistente-diario-20261210, K1).
 *
 * 🔴 POR QUÉ EXISTE. El agente es una llamada al modelo sin herramientas: la lista de productos y la suma las escribía de
 * memoria. En Truvari (vinoteca) un cliente pidió 6 renglones y el agente dio «subtotal $351.000» con sólo 3 vinos, después
 * «$315.000» sin el Rutini, y por último listó los 6 renglones SIN total porque el filtro de cotizaciones de envío borró la
 * oración con «total». Ahora el modelo escribe una frase corta y la marca `[TOTAL:art<ID>x<cantidad>, ...]`; este helper la
 * saca del texto, resuelve cada Ref contra los artículos del dueño con su precio del sistema (el mismo que vio el modelo en
 * el catálogo) y arma el bloque «Detalle del pedido:» con el subtotal de productos. El bloque lo agrega el servicio DESPUÉS
 * del filtro de cotizaciones, así que el filtro no se lo come, y aunque el envío no esté definido igual sale el subtotal de
 * productos (aclarando que el envío se confirma aparte).
 *
 * El turno siguiente rearma desde los renglones: `previous_order_note()` lee el último bloque que escribió el sistema y se lo
 * pasa al modelo como pedido estructurado, así «te faltó el rutini» suma un renglón a la lista real y no a una lista de memoria.
 *
 * Sin la marca, nada de esto actúa y la respuesta sale como siempre.
 *
 * PHP 7.4 (empresa-api en producción).
 */
class WhatsappOrderTotalHelper
{
    /** Encabezado fijo del bloque que escribe el sistema: también es lo que busca `previous_order_note()` en el historial. */
    const BLOCK_HEADER = 'Detalle del pedido:';

    /** Línea final cuando todos los renglones se pudieron cotizar. */
    const SHIPPING_NOT_INCLUDED_LINE = 'El envío no está incluido: te lo confirmamos aparte.';

    /** Línea final cuando algún renglón no se pudo cotizar (no hay subtotal: no se inventa). */
    const INCOMPLETE_LINE = 'Hay un producto que no pude cotizar: el subtotal te lo confirma el equipo.';

    /** Nota de seguimiento del chat cuando algún renglón no se pudo cotizar. */
    const INCOMPLETE_FOLLOW_UP_NOTE = 'Cotizar renglón del pedido';

    /** Cuántos renglones como máximo se cotizan por marca (defensa contra una marca desbordada). */
    const LINES_MAX = 40;

    /**
     * La marca `[TOTAL:...]` con la tolerancia de las otras marcas (letras separadas, markdown alrededor, cierre faltante).
     * Grupo 1 = el contenido (los renglones).
     */
    const MARKER_PATTERN = '/\s*[*_`]*\[\s*T\s*O\s*T\s*A\s*L\s*:([^\[\]\n]*)\]*[*_`]*/iu';

    /**
     * Saca la marca `[TOTAL:...]` de CUALQUIER lugar del texto del modelo y devuelve sus renglones.
     *
     * Va ANTES de `split_markers()` del servicio: esa función trata cualquier marca desconocida como inventada y la borra
     * sin procesarla. Si hay varias marcas se unen; la misma Ref repetida suma sus cantidades. Un renglón que no se puede
     * leer (sin `art<ID>` o con cantidad no entera) queda marcado como ilegible: el bloque lo trata como no cotizable.
     *
     * @param  string  $text  Texto crudo del modelo.
     * @return array{texto: string, renglones: array<int,array{id: int, cantidad: int}>, hubo_marca: bool, ilegibles: int}
     *         `texto` sin la marca; `renglones` en el orden en que la marca los nombró; `ilegibles` = cuántos no se pudieron leer.
     */
    public static function extract_marker(string $text): array
    {
        $contents = [];

        $clean = preg_replace_callback(self::MARKER_PATTERN, function ($match) use (&$contents) {
            $contents[] = $match[1];

            return '';
        }, $text);

        if (empty($contents) || $clean === null) {
            return ['texto' => $text, 'renglones' => [], 'hubo_marca' => false, 'ilegibles' => 0];
        }

        // Renglones por id, conservando el orden de la primera aparición.
        $quantities = [];
        $unreadable = 0;

        foreach ($contents as $content) {
            foreach (preg_split('/[,;]+/', (string) $content) as $piece) {
                $piece = trim($piece);
                if ($piece === '') {
                    continue;
                }

                // «art12x2», «art12 x 2», «art12×2» o «art12» (sin cantidad = 1).
                if (! preg_match('/^art\s*(\d+)\s*(?:[x×*]\s*(\d+))?$/iu', $piece, $parts)) {
                    $unreadable++;
                    continue;
                }

                $article_id = (int) $parts[1];
                $quantity   = isset($parts[2]) && $parts[2] !== '' ? (int) $parts[2] : 1;

                if ($article_id <= 0 || $quantity <= 0) {
                    $unreadable++;
                    continue;
                }

                $quantities[$article_id] = (isset($quantities[$article_id]) ? $quantities[$article_id] : 0) + $quantity;
            }
        }

        $lines = [];
        foreach ($quantities as $article_id => $quantity) {
            $lines[] = ['id' => (int) $article_id, 'cantidad' => (int) $quantity];
        }

        return ['texto' => rtrim($clean), 'renglones' => $lines, 'hubo_marca' => true, 'ilegibles' => $unreadable];
    }

    /**
     * Arma el bloque del pedido a partir de los renglones de la marca.
     *
     * Cada Ref se resuelve contra `articles` del dueño (activo y no borrado: el mismo criterio que
     * `WhatsappTurnCatalogHelper::agreed_articles`) y se toma su `final_price`, el mismo precio que el modelo vio en el
     * catálogo. Una Ref ajena, inexistente o sin precio mayor a 0 no se cotiza: el bloque lista sólo lo cotizable, NO
     * trae el subtotal (un subtotal con un renglón de menos es justo el error que se está arreglando) y lo dice.
     *
     * @param  array<int,array{id: int, cantidad: int}>  $lines  Renglones de `extract_marker()`.
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  int  $unreadable  Renglones de la marca que no se pudieron leer (cuentan como no cotizables).
     * @param  array<int,string>  $boxes  id del artículo => unidades de la caja, de los artículos cuyo precio es el de la CAJA
     *                                    (el catálogo del modelo los muestra «Precio por: caja de N»): su renglón lo dice y la
     *                                    cantidad se lee en cajas.
     * @param  bool  $has_promo  true si el pedido menciona una promo o combo: no tienen Ref, así que el subtotal quedaría sin ellas
     *                           y se trata como incompleto.
     * @return array{block: string, article_ids: array<int,int>, incompleto: bool}
     *         `block` es el texto a agregar (nunca vacío si hubo marca); `article_ids` los artículos cotizados, en orden.
     */
    public static function build_block(array $lines, int $owner_id, int $unreadable = 0, array $boxes = [], bool $has_promo = false): array
    {
        // Recortar renglones es perder renglones: el subtotal deja de ser confiable (se marca incompleto más abajo).
        $was_cut = count($lines) > self::LINES_MAX;
        $lines   = array_slice($lines, 0, self::LINES_MAX);

        $ids  = array_map(function ($line) {
            return (int) $line['id'];
        }, $lines);
        $rows = [];

        if (! empty($ids)) {
            $found = DB::table('articles')
                ->select('id', 'name', 'final_price')
                ->where('user_id', $owner_id)
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->whereIn('id', $ids)
                ->get();

            foreach ($found as $row) {
                $rows[(int) $row->id] = $row;
            }
        }

        $detail_lines = [];
        $article_ids  = [];
        $subtotal     = 0.0;
        $incomplete   = $unreadable > 0 || $was_cut || $has_promo;

        foreach ($lines as $line) {
            $row = isset($rows[$line['id']]) ? $rows[$line['id']] : null;

            // Ajeno, inexistente o sin precio: no se cotiza y el subtotal deja de ser confiable.
            if (is_null($row) || (float) $row->final_price <= 0) {
                $incomplete = true;
                continue;
            }

            $unit_price = (float) $row->final_price;
            $quantity   = (int) $line['cantidad'];
            $line_total = round($unit_price * $quantity, 2);
            $subtotal  += $line_total;

            // Artículo por caja: el precio es el de la caja (el mismo que le mostró el catálogo al modelo) y la cantidad va en cajas.
            $box_units = isset($boxes[(int) $row->id]) ? (string) $boxes[(int) $row->id] : '';
            $unit_text = $box_units !== '' ? ($quantity === 1 ? '1 caja de ' : $quantity . ' cajas de ') . $box_units : (string) $quantity;

            $detail = '• ' . $unit_text . ' × ' . trim((string) $row->name) . ' — ' . self::money($unit_price);
            if ($quantity > 1) {
                $detail .= ' c/u = ' . self::money($line_total);
            }

            $detail_lines[] = $detail;
            $article_ids[]  = (int) $row->id;
        }

        // Una marca sin ningún renglón cotizable (vacía, ilegible o toda ajena) nunca da un subtotal de $0.
        if (empty($detail_lines)) {
            $incomplete = true;
        }

        $out = [];
        if (! empty($detail_lines)) {
            $out[] = self::BLOCK_HEADER;
            foreach ($detail_lines as $detail) {
                $out[] = $detail;
            }
        }

        if ($incomplete) {
            $out[] = self::INCOMPLETE_LINE;
        } else {
            $out[] = 'Subtotal de productos: ' . self::money(round($subtotal, 2));
            $out[] = self::SHIPPING_NOT_INCLUDED_LINE;
        }

        return ['block' => implode("\n", $out), 'article_ids' => $article_ids, 'incompleto' => $incomplete];
    }

    /**
     * Saca del texto del modelo las oraciones que dicen «total» o «subtotal» junto a un importe.
     *
     * Con la marca presente el sistema es la única fuente del número: lo que el modelo haya sumado de memoria (y casi
     * seguro mal, como el «$315.000» del caso real) no puede salir al lado del subtotal del sistema. Se corta por oraciones
     * (no por líneas) para no llevarse el resto del mensaje.
     *
     * @param  string  $text  Texto del modelo, ya sin la marca.
     * @return string
     */
    public static function strip_model_totals(string $text): string
    {
        $kept_lines = [];

        foreach (preg_split('/\R/u', $text) as $line) {
            // Oraciones: se corta en el espacio que sigue a un signo de cierre, no en el punto de «$315.000».
            $sentences = preg_split('/(?<=[.!?])\s+/u', $line);
            $kept      = [];

            foreach ($sentences as $sentence) {
                $says_total = (bool) preg_match('/\b(?:sub\s*)?total(?:es)?\b/iu', $sentence);
                $has_amount = (bool) preg_match('/\$\s*\d|\d[\d.,]*\s*(?:pesos|ars)\b/iu', $sentence);

                if ($says_total && $has_amount) {
                    continue;
                }

                $kept[] = $sentence;
            }

            $kept_lines[] = trim(implode(' ', $kept));
        }

        $result = implode("\n", $kept_lines);

        // Sin tres o más saltos seguidos (una línea que desapareció no deja un hueco).
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $result));
    }

    /**
     * Nota interna con el pedido que armó el sistema en su último detalle, para que el turno siguiente lo rearme desde ahí.
     *
     * Busca la saliente más nueva cuyo cuerpo trae el encabezado del bloque, lee sus renglones
     * («• <cant> × <nombre> — …») y los mapea a ids por nombre EXACTO contra los artículos de su `ai_catalog_article_ids`
     * (el sistema escribió esos nombres, así que el mapeo es determinista). Si el operador editó el borrador y el bloque ya
     * no se puede leer, devuelve '' y el modelo arma desde el historial como antes.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history  Historial en orden cronológico.
     * @param  int  $owner_id  Dueño del catálogo.
     * @return string  La nota (para sumar al bloque final del turno) o '' si no hay un detalle anterior.
     */
    public static function previous_order_note($history, int $owner_id): string
    {
        $last_block_message = null;

        for ($index = $history->count() - 1; $index >= 0; $index--) {
            $message = $history->get($index);

            if ($message->direction === 'out' && strpos((string) $message->body, self::BLOCK_HEADER) !== false) {
                $last_block_message = $message;
                break;
            }
        }

        if (is_null($last_block_message)) {
            return '';
        }

        // Renglones del bloque: cantidad y nombre (hasta « — $»).
        $body_after_header = substr((string) $last_block_message->body, strpos((string) $last_block_message->body, self::BLOCK_HEADER));

        if (! preg_match_all('/^•\s*(\d+)\s*(?:cajas?\s+de\s+[\d.,]+\s*)?×\s*(.+?)\s+—\s+\$/mu', $body_after_header, $matches, PREG_SET_ORDER)) {
            return '';
        }

        // Artículos que ese mensaje recordó, por nombre exacto.
        $candidate_ids = array_values(array_filter(array_map('intval', (array) $last_block_message->ai_catalog_article_ids)));
        if (empty($candidate_ids)) {
            return '';
        }

        $names_to_ids = [];
        $found = DB::table('articles')
            ->select('id', 'name')
            ->where('user_id', $owner_id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->whereIn('id', $candidate_ids)
            ->get();

        foreach ($found as $row) {
            $names_to_ids[trim((string) $row->name)] = (int) $row->id;
        }

        $parts = [];
        foreach ($matches as $match) {
            $name = trim($match[2]);

            // Un renglón que no se puede mapear no se inventa: se deja afuera de la nota.
            if (! isset($names_to_ids[$name])) {
                continue;
            }

            $parts[] = 'art' . $names_to_ids[$name] . 'x' . (int) $match[1] . ' (' . $name . ')';
        }

        if (empty($parts)) {
            return '';
        }

        return '[Nota interna del sistema, el cliente no la ve] Pedido que armó el sistema en tu último detalle: '
            . implode(', ', $parts)
            . '. Si el cliente agrega, saca o dice que falta algo, mandá [TOTAL:…] con el pedido completo.';
    }

    /**
     * Seguimiento del chat cuando algún renglón no se pudo cotizar: abre una consulta «Cotizar renglón del pedido», o se suma
     * (con ` · `) a la nota de un pedido o consulta que el modelo ya marcó. El pedido gana, como en la derivación de envío.
     *
     * @param  string  $follow_up  Seguimiento actual ('' | 'pedido' | 'consulta').
     * @param  string  $note  Nota actual del seguimiento.
     * @param  int  $note_limit  Largo máximo de la nota.
     * @return array{0: string, 1: string}  [seguimiento, nota]
     */
    public static function follow_up_for_incomplete(string $follow_up, string $note, int $note_limit): array
    {
        if ($follow_up === '') {
            return [WhatsappChat::FOLLOW_UP_CONSULTA, self::INCOMPLETE_FOLLOW_UP_NOTE];
        }

        if ($note === '') {
            return [$follow_up, self::INCOMPLETE_FOLLOW_UP_NOTE];
        }

        $suffix = ' · ' . mb_strtolower(self::INCOMPLETE_FOLLOW_UP_NOTE, 'UTF-8');
        $room   = $note_limit - mb_strlen($suffix, 'UTF-8');

        if (mb_strlen($note, 'UTF-8') > $room) {
            $note = rtrim(mb_substr($note, 0, $room, 'UTF-8')) . '…';
        }

        return [$follow_up, $note . $suffix];
    }

    /**
     * Importe como lo escribe un argentino: `$89.000` si es entero, `$89.000,50` si tiene centavos.
     *
     * @param  float  $amount
     * @return string
     */
    protected static function money(float $amount): string
    {
        $is_whole = abs($amount - round($amount)) < 0.005;

        return '$' . number_format($amount, $is_whole ? 0 : 2, ',', '.');
    }
}
