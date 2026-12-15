<?php

namespace App\Http\Controllers\Helpers;

use App\Models\WhatsappChat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

    /** Encabezado de la sección de renglones que todavía no se pueden cotizar (variante a elegir, producto dado de baja, pedido sin renglón). */
    const PENDING_HEADER = 'Falta confirmar:';

    /** Línea de cierre cuando hay renglones pendientes: el subtotal es parcial y no puede pasar por el total del pedido. */
    const PARTIAL_SUBTOTAL_PREFIX = 'Subtotal parcial, sin lo que falta confirmar: ';

    /** Nota de seguimiento del chat cuando el SISTEMA detectó un renglón pedido que la marca del modelo no trae. */
    const PENDING_FOLLOW_UP_NOTE = 'Confirmar renglón del pedido';

    /** Largo máximo del texto de un renglón pendiente (marca `?texto`): evita que el modelo meta un párrafo en el detalle. */
    const PENDING_TEXT_MAX = 60;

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
     * Una pieza que empieza con `?` es un renglón PENDIENTE con texto libre (`?Nicasia (falta elegir la variante)`): el modelo
     * no puede resolver todavía ese producto (falta elegir la variante) y lo declara en vez de omitirlo o inventarlo. Se limpia
     * (sin corchetes, espacios colapsados, hasta PENDING_TEXT_MAX caracteres). Un `?` vacío sigue siendo ilegible.
     *
     * @return array{texto: string, renglones: array<int,array{id: int, cantidad: int}>, hubo_marca: bool, ilegibles: int, pendientes: array<int,string>}
     *         `texto` sin la marca; `renglones` en el orden en que la marca los nombró; `ilegibles` = cuántos no se pudieron leer;
     *         `pendientes` = los textos de las piezas `?...` (sin repetidos).
     */
    public static function extract_marker(string $text): array
    {
        $contents = [];

        $clean = preg_replace_callback(self::MARKER_PATTERN, function ($match) use (&$contents) {
            $contents[] = $match[1];

            return '';
        }, $text);

        if (empty($contents) || $clean === null) {
            return ['texto' => $text, 'renglones' => [], 'hubo_marca' => false, 'ilegibles' => 0, 'pendientes' => []];
        }

        // Renglones por id, conservando el orden de la primera aparición.
        $quantities = [];
        $unreadable = 0;
        // Textos de los renglones pendientes declarados por el modelo (`?texto`).
        $pending = [];

        foreach ($contents as $content) {
            foreach (preg_split('/[,;]+/', (string) $content) as $piece) {
                $piece = trim($piece);
                if ($piece === '') {
                    continue;
                }

                // Renglón pendiente: «?Nicasia (falta elegir la variante)». Con texto vacío es una pieza ilegible, como antes.
                if ($piece[0] === '?') {
                    $pending_text = self::clean_pending_text(substr($piece, 1));
                    if ($pending_text === '') {
                        $unreadable++;
                    } elseif (! in_array($pending_text, $pending, true)) {
                        $pending[] = $pending_text;
                    }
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

        return ['texto' => rtrim($clean), 'renglones' => $lines, 'hubo_marca' => true, 'ilegibles' => $unreadable, 'pendientes' => $pending];
    }

    /**
     * Limpia el texto de un renglón pendiente: sin corchetes ni saltos de línea, espacios colapsados y con tope de largo.
     *
     * @param  string  $text  Texto crudo después del `?`.
     * @return string  Texto limpio ('' si no queda nada).
     */
    public static function clean_pending_text(string $text): string
    {
        // Los corchetes y saltos de línea romperían el bloque (y la marca de la que salió): se reemplazan por espacio.
        $clean = trim((string) preg_replace('/\s+/u', ' ', str_replace(['[', ']'], ' ', $text)));

        if (mb_strlen($clean, 'UTF-8') > self::PENDING_TEXT_MAX) {
            $clean = rtrim(mb_substr($clean, 0, self::PENDING_TEXT_MAX, 'UTF-8'));
        }

        return $clean;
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
     * Con renglones PENDIENTES (misión soporte-t190-m64) el bloque suma «Falta confirmar:» con una viñeta por pendiente y cierra con
     * «Subtotal parcial, sin lo que falta confirmar»: nunca aparenta ser el total de un pedido al que le falta algo. Sin
     * pendientes el bloque es el de siempre, byte a byte.
     *
     * @param  array<int,string>  $pending  Textos de los renglones que todavía no se pueden cotizar (variante a elegir, baja, faltante).
     * @return array{block: string, article_ids: array<int,int>, incompleto: bool, pendientes: array<int,string>}
     *         `block` es el texto a agregar (nunca vacío si hubo marca); `article_ids` los artículos cotizados, en orden;
     *         `pendientes` los pendientes que quedaron escritos en el bloque.
     */
    public static function build_block(array $lines, int $owner_id, int $unreadable = 0, array $boxes = [], bool $has_promo = false, array $pending = []): array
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

        // Pendientes sin vacíos ni repetidos: cada uno es una viñeta de «Falta confirmar».
        $pending = array_values(array_unique(array_filter(array_map('trim', $pending), function ($text) {
            return $text !== '';
        })));

        // Una marca sin ningún renglón cotizable (vacía, ilegible o toda ajena) nunca da un subtotal de $0. Si lo único que hay son
        // pendientes declarados (y nada ilegible ni ajeno) no es un error: es un pedido que todavía no tiene nada definido.
        if (empty($detail_lines) && (empty($pending) || ! empty($lines) || $unreadable > 0)) {
            $incomplete = true;
        }

        $out = [];
        if (! empty($detail_lines) || ! empty($pending)) {
            $out[] = self::BLOCK_HEADER;
            foreach ($detail_lines as $detail) {
                $out[] = $detail;
            }
        }

        // La sección de pendientes va ANTES de la línea de cierre, para que se lea qué falta antes de ver el subtotal.
        if (! empty($pending)) {
            $out[] = self::PENDING_HEADER;
            foreach ($pending as $pending_text) {
                $out[] = '• ' . $pending_text;
            }
        }

        if ($incomplete) {
            $out[] = self::INCOMPLETE_LINE;
        } elseif (! empty($pending)) {
            // Con algo por confirmar el subtotal es parcial (y sin renglones cotizables no hay subtotal que mostrar).
            if (! empty($detail_lines)) {
                $out[] = self::PARTIAL_SUBTOTAL_PREFIX . self::money(round($subtotal, 2));
                $out[] = self::SHIPPING_NOT_INCLUDED_LINE;
            }
        } else {
            $out[] = 'Subtotal de productos: ' . self::money(round($subtotal, 2));
            $out[] = self::SHIPPING_NOT_INCLUDED_LINE;
        }

        return ['block' => implode("\n", $out), 'article_ids' => $article_ids, 'incompleto' => $incomplete, 'pendientes' => $pending];
    }

    /**
     * Cómo pide el cliente el importe del pedido, sobre su texto ya normalizado (minúsculas, sin tildes ni signos): «importe», «presupuesto», «el total»,
     * «total del pedido», «cuánto es todo», «cuánto te transfiero». «Soplador Total 20V» o «¿cuánto sale el fernet?» no entran: un falso positivo cuesta
     * una llamada más al modelo, y nunca cambia el mensaje (el reintento sólo se acepta si trae la marca con renglones del dueño).
     */
    const AMOUNT_REQUEST_PATTERN = '/\bimporte\b|\bpresupuesto\b|\b(?:el|en|un|su) total\b|\btotal del pedido\b|\bcuanto (?:es|seria|sale|queda) todo\b|\bcuanto te (?:debo|transfiero)\b/';

    /** Cuántos salientes como máximo pueden haber pasado desde que el cliente pidió el importe para que el pedido siga abierto. */
    const AMOUNT_REQUEST_OUTGOING_MAX = 6;

    /**
     * R4b de asistente-diario-20261215-b. ¿Hay un pedido de importe abierto? Es true si un entrante POSTERIOR al último «Detalle del pedido:» (o cualquiera,
     * si todavía no hubo detalle) pide el importe y desde ese mensaje hubo a lo sumo AMOUNT_REQUEST_OUTGOING_MAX salientes (las fotos sueltas no cuentan).
     *
     * 🔴 EL CASO REAL (Ferre Total, chat 139): la clienta pidió «me informen el importe así solicito la transferencia» y los cuerpos 734, 745 y 749 no
     * traen ningún bloque: el modelo no escribió la marca [TOTAL:…] y nada se la volvió a pedir. Con un pedido abierto, el servicio hace UN reintento.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history  Historial en orden cronológico.
     * @return bool
     */
    public static function amount_request_is_open($history): bool
    {
        // Posición del último detalle que escribió el sistema (-1 si todavía no hubo).
        $last_block_index = -1;
        for ($index = $history->count() - 1; $index >= 0; $index--) {
            $message = $history->get($index);

            if ($message->direction === 'out' && strpos((string) $message->body, self::BLOCK_HEADER) !== false) {
                $last_block_index = $index;
                break;
            }
        }

        // El último entrante posterior al detalle que pide el importe.
        $asked_index = -1;
        for ($index = $history->count() - 1; $index > $last_block_index; $index--) {
            $message = $history->get($index);

            if ($message->direction === 'in' && preg_match(self::AMOUNT_REQUEST_PATTERN, self::normalize_for_promo((string) $message->body))) {
                $asked_index = $index;
                break;
            }
        }

        if ($asked_index < 0) {
            return false;
        }

        // Salientes desde que lo pidió: una foto suelta (saliente de la IA con imagen que sigue a otro saliente) no cuenta.
        $outgoing = 0;
        for ($index = $asked_index + 1; $index < $history->count(); $index++) {
            $message  = $history->get($index);
            $previous = $history->get($index - 1);

            if ($message->direction !== 'out') {
                continue;
            }

            $is_loose_photo = (string) $message->media_type === 'image' && (string) $message->source === 'ia' && $previous->direction === 'out';

            if (! $is_loose_photo) {
                $outgoing++;
            }
        }

        return $outgoing <= self::AMOUNT_REQUEST_OUTGOING_MAX;
    }

    /**
     * Las palabras que marcan una promo o combo en un texto ya normalizado (minúsculas, sin tildes, sin signos).
     * Es la misma lista que miraba el control de siempre: promo(s), promoción(es), combo(s), mix(es).
     */
    const PROMO_WORDS_PATTERN = '/\b(?:promos?|promociones|promocion|combos?|mix|mixes)\b/';

    /**
     * R10 de asistente-diario-20261215-b. ¿El PEDIDO menciona una promo o combo (que no tiene Ref y dejaría el subtotal sin ella)?
     *
     * 🔴 POR QUÉ NO ALCANZA CON BUSCAR LAS PALABRAS EN TODO EL TURNO. El control anterior miraba `promo|combo|mix` en el bloque de promos del turno, en lo
     * que escribió el cliente y en el TEXTO DEL MODELO. En Truvari (chat 81) el modelo sugirió «ESTUCHE MADERA MIX PREMIUM X 3» y el pedido de un solo
     * producto ya cotizado ($75.000) salió con «Hay un producto que no pude cotizar»: «MIX» es parte del nombre de un artículo sugerido, no un pedido.
     * Ahora:
     *  - el bloque de promos del turno ya no cuenta (es lo que se puede ofrecer, no lo pedido);
     *  - del texto del modelo se borran antes los nombres de los artículos del catálogo del turno y de los renglones;
     *  - en lo que escribió el cliente (y en los renglones pendientes que declaró el modelo) una palabra mix/combo/promo no cuenta si está en el nombre
     *    de un renglón del pedido, hasta tantas veces como renglones la tengan.
     * Límite aceptado: una promo real SUGERIDA por el modelo con otro nombre («Anotado el combo Catena») sigue marcando incompleto; se prefiere no
     * dar un subtotal al que le falte algo.
     *
     * @param  string  $customer_text  Lo que escribió el cliente (los mensajes sin responder).
     * @param  string  $model_text  El texto del modelo (ya sin la marca).
     * @param  array<int,string>  $pending  Textos de los renglones pendientes que declaró el modelo (`?texto`).
     * @param  array<int,string>  $article_names  Nombres de los artículos del catálogo del turno.
     * @param  array<int,string>  $line_names  Nombres de los renglones del pedido.
     * @return bool
     */
    public static function order_mentions_promo(string $customer_text, string $model_text, array $pending, array $article_names, array $line_names): bool
    {
        // Nombres a borrar del texto del modelo, normalizados y los más largos primero (para que uno corto no se coma a medias a uno largo).
        $names_to_remove = [];
        foreach (array_merge($article_names, $line_names) as $name) {
            $normalized_name = self::normalize_for_promo((string) $name);
            if ($normalized_name !== '') {
                $names_to_remove[$normalized_name] = mb_strlen($normalized_name, 'UTF-8');
            }
        }
        arsort($names_to_remove);

        // Texto del modelo: sin los nombres de los artículos (que pueden traer «mix» o «combo» como parte del nombre).
        $model_normalized = ' ' . self::normalize_for_promo($model_text) . ' ';
        foreach (array_keys($names_to_remove) as $normalized_name) {
            $model_normalized = str_replace(' ' . $normalized_name . ' ', '  ', $model_normalized);
        }

        if (preg_match(self::PROMO_WORDS_PATTERN, $model_normalized)) {
            return true;
        }

        // Cada renglón cuyo nombre tiene una palabra de promo absorbe una de las que dijo el cliente.
        $absorbed = 0;
        foreach ($line_names as $line_name) {
            if (preg_match(self::PROMO_WORDS_PATTERN, self::normalize_for_promo((string) $line_name))) {
                $absorbed++;
            }
        }

        // Palabras de promo que dijo el cliente (o que el modelo declaró como pendiente): lo pedido.
        $said = preg_match_all(self::PROMO_WORDS_PATTERN, self::normalize_for_promo($customer_text . ' ' . implode(' ', $pending)));

        return (int) $said > $absorbed;
    }

    /**
     * Los nombres de los artículos de unos renglones (para `order_mentions_promo()`).
     *
     * @param  array<int,array{id: int}>  $lines  Renglones del pedido.
     * @param  int  $owner_id  Dueño del catálogo.
     * @return array<int,string>
     */
    public static function names_of_lines(array $lines, int $owner_id): array
    {
        $ids = array_values(array_filter(array_map(function ($line) {
            return (int) $line['id'];
        }, $lines)));

        if (empty($ids)) {
            return [];
        }

        return DB::table('articles')->where('user_id', $owner_id)->whereIn('id', $ids)->pluck('name')->map(function ($name) {
            return (string) $name;
        })->all();
    }

    /**
     * Texto en minúsculas, sin tildes, con todo lo que no es letra o número como espacio y los espacios colapsados.
     *
     * @param  string  $text
     * @return string
     */
    protected static function normalize_for_promo(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($text))));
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
     * Lee de forma estructurada el último «Detalle del pedido» que escribió el sistema: ese detalle ES el estado del pedido
     * (misión soporte-t190-m64), porque el modelo no lo conserva entre turnos.
     *
     * Busca la saliente más nueva cuyo cuerpo trae el encabezado del bloque. Los renglones («• <cant> × <nombre> — …») se leen
     * sólo entre el encabezado y «Falta confirmar:» (o el fin de las viñetas) y se mapean a ids por nombre EXACTO contra los
     * artículos activos de su `ai_catalog_article_ids` (el sistema escribió esos nombres, así que el mapeo es determinista).
     * Un renglón cuyo nombre ya no mapea a un artículo activo (se dio de baja, se renombró) va a `unavailable` en vez de
     * descartarse en silencio: así el cliente se entera. Los pendientes son las viñetas de «Falta confirmar:».
     * Si el operador editó el borrador y el bloque ya no se puede leer, devuelve todo vacío (el modelo arma desde el historial).
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history  Historial en orden cronológico.
     * @param  int  $owner_id  Dueño del catálogo.
     * @return array{message: mixed, index: int, lines: array<int,array{id: int, cantidad: int, name: string}>, pending: array<int,string>, unavailable: array<int,string>}
     *         `message` = la saliente del detalle (o null); `index` = su posición en el historial (-1 si no hay).
     */
    public static function previous_order_lines($history, int $owner_id): array
    {
        $empty = ['message' => null, 'index' => -1, 'lines' => [], 'pending' => [], 'unavailable' => []];

        $last_block_message = null;
        $last_block_index   = -1;

        for ($index = $history->count() - 1; $index >= 0; $index--) {
            $message = $history->get($index);

            if ($message->direction === 'out' && strpos((string) $message->body, self::BLOCK_HEADER) !== false) {
                $last_block_message = $message;
                $last_block_index   = $index;
                break;
            }
        }

        if (is_null($last_block_message)) {
            return $empty;
        }

        $body_after_header = substr((string) $last_block_message->body, strpos((string) $last_block_message->body, self::BLOCK_HEADER));

        // Los renglones cotizados van antes de «Falta confirmar:»; los pendientes, después (viñetas seguidas).
        $lines_part   = $body_after_header;
        $pending_part = '';
        if (preg_match('/^' . preg_quote(self::PENDING_HEADER, '/') . '[ \t]*$/mu', $body_after_header, $pending_match, PREG_OFFSET_CAPTURE)) {
            $lines_part   = substr($body_after_header, 0, $pending_match[0][1]);
            $pending_part = substr($body_after_header, $pending_match[0][1] + strlen($pending_match[0][0]));
        }

        $pending = [];
        foreach (preg_split('/\R/u', ltrim($pending_part, "\r\n")) as $pending_line) {
            // Las viñetas de pendientes son seguidas: la primera línea que no es viñeta (el subtotal) las corta.
            if (! preg_match('/^•\s*(.+?)\s*$/u', $pending_line, $bullet)) {
                break;
            }
            $pending[] = $bullet[1];
        }

        preg_match_all('/^•\s*(\d+)\s*(?:cajas?\s+de\s+[\d.,]+\s*)?×\s*(.+?)\s+—\s+\$/mu', $lines_part, $matches, PREG_SET_ORDER);

        // Artículos que ese mensaje recordó, por nombre exacto. Sin ellos no hay forma determinista de mapear los renglones.
        $candidate_ids = array_values(array_filter(array_map('intval', (array) $last_block_message->ai_catalog_article_ids)));
        if (! empty($matches) && empty($candidate_ids)) {
            return $empty;
        }

        $names_to_ids = [];
        if (! empty($candidate_ids)) {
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
        }

        $lines       = [];
        $unavailable = [];
        foreach ($matches as $match) {
            $name = trim($match[2]);

            if (isset($names_to_ids[$name])) {
                $lines[] = ['id' => $names_to_ids[$name], 'cantidad' => (int) $match[1], 'name' => $name];
            } else {
                $unavailable[] = $name;
            }
        }

        return [
            'message'     => $last_block_message,
            'index'       => $last_block_index,
            'lines'       => $lines,
            'pending'     => $pending,
            'unavailable' => $unavailable,
        ];
    }

    /**
     * Nota interna con el pedido que armó el sistema en su último detalle, para que el turno siguiente lo rearme desde ahí.
     *
     * Se construye desde `previous_order_lines()`: los renglones como `art<ID>x<N> (<nombre>)`, lo que quedó por confirmar como
     * `pendiente: <texto>` y los productos dados de baja como `no disponible: <nombre>`. Sin nada legible devuelve ''.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\WhatsappChatMessage>  $history  Historial en orden cronológico.
     * @param  int  $owner_id  Dueño del catálogo.
     * @return string  La nota (para sumar al bloque final del turno) o '' si no hay un detalle anterior.
     */
    public static function previous_order_note($history, int $owner_id): string
    {
        $previous = self::previous_order_lines($history, $owner_id);

        $parts = [];
        foreach ($previous['lines'] as $line) {
            $parts[] = 'art' . $line['id'] . 'x' . (int) $line['cantidad'] . ' (' . $line['name'] . ')';
        }
        foreach ($previous['pending'] as $pending_text) {
            $parts[] = 'pendiente: ' . $pending_text;
        }
        foreach ($previous['unavailable'] as $name) {
            $parts[] = 'no disponible: ' . $name;
        }

        // Un renglón que no se puede mapear no se inventa: si no quedó nada legible, no hay nota.
        if (empty($previous['lines']) && empty($previous['pending'])) {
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
        return self::follow_up_with_note($follow_up, $note, $note_limit, self::INCOMPLETE_FOLLOW_UP_NOTE);
    }

    /**
     * Seguimiento genérico del pedido: abre una consulta con `$text` como nota, o lo suma (con ` · `) a la nota de un pedido o
     * consulta ya marcado. Lo usan «Cotizar renglón del pedido» y «Confirmar renglón del pedido» (renglón que el sistema detectó
     * y el modelo no declaró): una persona tiene que mirarlo.
     *
     * @param  string  $follow_up  Seguimiento actual ('' | 'pedido' | 'consulta').
     * @param  string  $note  Nota actual del seguimiento.
     * @param  int  $note_limit  Largo máximo de la nota.
     * @param  string  $text  Texto de la nota a sumar.
     * @return array{0: string, 1: string}  [seguimiento, nota]
     */
    public static function follow_up_with_note(string $follow_up, string $note, int $note_limit, string $text): array
    {
        if ($follow_up === '') {
            return [WhatsappChat::FOLLOW_UP_CONSULTA, $text];
        }

        if ($note === '') {
            return [$follow_up, $text];
        }

        // Si la nota ya dice lo mismo (un turno que repite el aviso) no se duplica.
        if (mb_strpos(mb_strtolower($note, 'UTF-8'), mb_strtolower($text, 'UTF-8')) !== false) {
            return [$follow_up, $note];
        }

        $suffix = ' · ' . mb_strtolower($text, 'UTF-8');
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
