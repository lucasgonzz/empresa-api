<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\asistente_ia\BusquedaHibridaDeArticulosHelper;
use App\Services\ArticleEmbeddingService;

/**
 * Búsqueda por ítem del agente de WhatsApp (misión agente-whatsapp-busqueda-multiitem).
 *
 * 🔴 EL DEFECTO. Cuando el cliente pide varios productos en un mensaje, el agente hacía UNA sola búsqueda con
 * todo el texto y un tope de 8 resultados: los productos de los últimos renglones se perdían. Acá el pedido se
 * parte en ítems (`split_segments` + portón de catálogo `item_segments`), cada ítem se busca por su cuenta con
 * su propio cupo y los resultados se juntan repartiendo parejo, sin repetidos y con tope global
 * (`merge_round_robin`). Un solo producto sigue haciendo la misma llamada única de siempre.
 *
 * Todo es determinista: sin IA para segmentar. Las piezas puras (`split_segments`, `merge_round_robin`) no
 * tocan base ni red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 */
class WhatsappMultiItemSearchHelper
{
    /**
     * Máximo de búsquedas por turno (= embeddings por turno). Del ítem 6 en adelante se juntan en la 5.ª
     * búsqueda; adentro, la alternancia por palabra del buscador híbrido los reparte.
     */
    const MAX_ITEMS = 5;

    /**
     * `$limit` de cada búsqueda por ítem. Con 6, `fusionar` le da cupo de nivel 1 a un ítem que no tiene
     * coincidencias de nivel 0 (justo lo que se perdía con la lista única).
     */
    const PER_ITEM_LIMIT = 6;

    /**
     * Tope de la unión de resultados. 12 = CARRIED_MAX (16) - 4: asegura al menos 2 artículos por ítem con
     * el máximo de 5 ítems (5 x 2 + 2) y suma pocas líneas de catálogo respecto de hoy.
     */
    const TOTAL_MAX = 12;

    /**
     * Máximo de piezas crudas antes del portón de catálogo (protege de mensajes enormes: no más de 12
     * consultas LIKE). La cola se une en la última pieza.
     */
    const MAX_RAW_SEGMENTS = 12;

    /**
     * Palabras de unidad: una pieza que sólo tiene estas (más números) es cantidad/medida, no un producto.
     */
    const UNIT_WORDS = [
        'unidad', 'unidades', 'unid', 'kilo', 'kilos', 'kg', 'gramo', 'gramos', 'metro', 'metros', 'mts',
        'litro', 'litros', 'lts', 'pulgada', 'pulgadas', 'docena', 'docenas',
    ];

    /**
     * Palabras de envase/presentación («1 caja de…», «2 botellas de…»). Se usan SÓLO para decidir la fusión
     * de ítems (`significant_words`) y para reconocer una cantidad al principio de una pieza: no son
     * significativas para saber si dos renglones son un mismo producto. Se mantienen aparte de UNIT_WORDS
     * porque otras clases (WhatsappOrderRetentionHelper) leen esa constante y su comportamiento no debe cambiar.
     */
    const CONTAINER_WORDS = [
        'caja', 'cajas', 'botella', 'botellas', 'pack', 'packs', 'bulto', 'bultos', 'lata', 'latas',
        'unidad', 'unidades', 'unid', 'u', 'un', 'una',
    ];

    /**
     * Primer token que vuelve a una pieza continuación de la anterior ("carretel" / "con tanza").
     */
    const GLUE_START = [
        'de', 'del', 'con', 'c', 'sin', 's', 'para', 'p', 'x', 'en', 'a', 'al', 'o', 'u', 'que', 'q',
        'tipo', 'talle', 'medida', 'color', 'marca', 'modelo',
    ];

    /**
     * Palabras que se quitan del principio de una pieza y NO la pegan a la anterior ("y tarugos").
     */
    const NEW_ITEM_START = ['y', 'e', 'ademas', 'tambien', 'mas'];

    /**
     * Parte un pedido en piezas (una por producto pedido). PURO: sin base ni red.
     *
     * Separadores duros: salto de línea y «;». Blandos: coma (salvo entre dígitos, «2,5»), « y » / « e »
     * (salvo entre números, «1 y 1/2», o antes de un número), « además », « también » y « + ». Después las
     * piezas que no tienen ninguna palabra de producto, o que empiezan con una palabra de continuación
     * («de», «con»...), se pegan a la anterior; un saludo inicial se pega a la siguiente.
     *
     * @param string $text Texto del cliente (los mensajes pendientes unidos por salto de línea).
     * @return array<int,string> Piezas en orden, sin vacíos. Texto vacío => [].
     */
    public static function split_segments(string $text): array
    {
        // Piezas candidatas: cada una con su texto y el separador que la seguía (',' o '') para no perder
        // la coma cuando se vuelve a pegar ("hola, ¿tenés tornillos?").
        $raw_pieces = [];

        $lines = preg_split('/[\n;]+/u', str_replace("\r\n", "\n", $text));
        foreach ($lines as $line) {
            // Viñetas y numeraciones del principio del renglón ("1) ", "2. ", "- ", "• ").
            $line = preg_replace('/^\s*(?:[-*•·]+\s*|\d{1,2}[.)-]\s+)/u', '', $line);
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }

            // Coma que no está entre dígitos pegados (la «,» de «2,5» es decimal). Se captura para saber
            // qué trozo estaba seguido de coma.
            $chunks = preg_split('/((?<!\d),|,(?!\d))/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE);
            $count  = count($chunks);
            for ($index = 0; $index < $count; $index += 2) {
                $followed_by_comma = isset($chunks[$index + 1]);
                $sub_pieces        = self::split_by_conjunctions($chunks[$index]);
                $last              = count($sub_pieces) - 1;
                foreach ($sub_pieces as $sub_index => $sub_piece) {
                    $raw_pieces[] = [
                        'text' => $sub_piece,
                        'sep'  => ($sub_index === $last && $followed_by_comma) ? ',' : '',
                    ];
                }
            }
        }

        // Pegado: continuaciones y piezas sin producto se unen a la anterior; un saludo inicial, a la siguiente.
        $segments = [];
        $pending  = null;
        foreach ($raw_pieces as $piece) {
            $piece['text'] = self::strip_new_item_start($piece['text']);
            if ($piece['text'] === '') {
                continue;
            }

            $has_product = self::has_product_word($piece['text']);
            $is_glue     = self::starts_with_glue($piece['text']);

            if ($pending !== null && $has_product && count($segments) === 0) {
                // Un saludo (sin producto) esperaba a esta pieza: van juntos.
                $piece['text'] = $pending['text'] . $pending['sep'] . ' ' . $piece['text'];
                $pending       = null;
                $segments[]    = $piece;
            } elseif (($is_glue || ! $has_product) && count($segments) > 0) {
                // Continuación o pieza sin producto: se pega al final de la anterior.
                $last_index = count($segments) - 1;
                $segments[$last_index]['text'] .= $segments[$last_index]['sep'] . ' ' . $piece['text'];
                $segments[$last_index]['sep']   = $piece['sep'];
            } elseif (! $has_product) {
                // Primera pieza sin producto (saludo): espera a la siguiente.
                if ($pending === null) {
                    $pending = $piece;
                } else {
                    $pending['text'] .= $pending['sep'] . ' ' . $piece['text'];
                    $pending['sep']   = $piece['sep'];
                }
            } else {
                // Pieza propia (con producto). Si había un saludo esperando, se le antepone.
                if ($pending !== null) {
                    $piece['text'] = $pending['text'] . $pending['sep'] . ' ' . $piece['text'];
                    $pending       = null;
                }
                $segments[] = $piece;
            }
        }

        // Todo el texto era saludo / sin producto: una sola pieza.
        if ($pending !== null) {
            $segments[] = $pending;
        }

        return array_values(array_map(function ($segment) {
            return $segment['text'];
        }, $segments));
    }

    /**
     * Piezas que son ítems del catálogo del dueño (portón de catálogo, 1 consulta por pieza).
     *
     * Una pieza es ítem si alguna palabra de producto suya es palabra entera de un nombre activo del dueño.
     * Una pieza que no es ítem ("Quiero llevar 2", "soldadora" inexistente) se pega a la anterior (o a la
     * siguiente si es la primera). Después fusiona ítems adyacentes que comparten un artículo del catálogo (un solo
     * producto con característica: «coca cola, zero»). Si quedan más de MAX_ITEMS, del 5.º en adelante se unen con "\n".
     *
     * @param string $text    Texto del cliente.
     * @param int    $user_id Dueño del catálogo.
     * @return array<int,string> Ítems; con 0 o 1 elemento el llamador no segmenta.
     */
    public static function item_segments(string $text, int $user_id): array
    {
        $pieces = self::split_segments($text);

        // Con una sola pieza no hay nada que decidir (evita consultas al catálogo en el caso común).
        if (count($pieces) < 2) {
            return $pieces;
        }

        // Protección contra mensajes enormes: la cola se une en la última pieza permitida.
        if (count($pieces) > self::MAX_RAW_SEGMENTS) {
            $tail   = array_splice($pieces, self::MAX_RAW_SEGMENTS - 1);
            $pieces[] = implode("\n", $tail);
        }

        // Ítems validados. Cada uno lleva su texto, sus palabras de producto y los artículos candidatos que
        // ya trajo el portón (se reutilizan para la fusión por co-ocurrencia: cero consultas extra).
        $items   = [];
        $pending = null;
        foreach ($pieces as $piece) {
            $words      = BusquedaHibridaDeArticulosHelper::palabras_de_producto($piece);
            $candidates = ! empty($words) ? BusquedaHibridaDeArticulosHelper::candidatos($user_id, $words) : [];
            // Una pieza sin palabras significativas (sólo números, unidades y envases: «lata», «6 latas»,
            // «1 caja») no es un ítem propio: se pega a la anterior aunque empiece con cantidad.
            $is_item    = ! empty(self::significant_words($words))
                && ! empty(BusquedaHibridaDeArticulosHelper::coincidencias($candidates, $words));

            if ($is_item) {
                // Un resto sin ítem que esperaba (primera pieza) se antepone.
                $items[] = [
                    'text'       => ($pending !== null ? $pending . ' ' : '') . $piece,
                    'words'      => $words,
                    'candidates' => $candidates,
                    // Una pieza que arranca con cantidad ("1 caja de…") es un ítem nuevo explícito.
                    'starts_with_quantity' => self::starts_with_quantity($piece),
                ];
                $pending = null;
            } elseif (count($items) > 0) {
                $items[count($items) - 1]['text'] .= ' ' . $piece;
            } else {
                $pending = ($pending !== null ? $pending . ' ' : '') . $piece;
            }
        }

        // Ninguna pieza era ítem: se devuelve el pedido entero como una sola pieza.
        if (count($items) === 0) {
            return [implode("\n", $pieces)];
        }

        // Fusión de piezas adyacentes que son un solo producto con una característica ("coca cola, zero").
        $items = self::merge_cooccurring_items($items);

        // Un solo producto tras fusionar: el llamador hace la búsqueda única con el texto completo.
        if (count($items) === 1) {
            return [$items[0]['text']];
        }

        $items = array_map(function ($item) {
            return $item['text'];
        }, $items);

        // Tope de búsquedas: del 5.º en adelante se juntan en el 5.º.
        if (count($items) > self::MAX_ITEMS) {
            $tail    = array_splice($items, self::MAX_ITEMS - 1);
            $items[] = implode("\n", $tail);
        }

        return $items;
    }

    /**
     * Fusiona ítems ADYACENTES que en realidad son un solo producto con una característica.
     *
     * Una característica separada por coma o «y» ("coca cola, zero", "remera blanca y negra") aparece siempre
     * en algún nombre del catálogo, así que el portón por catálogo la valida como si fuera otro ítem y se
     * perdía el artículo que nombra las dos cosas (COCA COLA ZERO 1.5L). Regla: si existe al menos un artículo
     * del dueño cuyo nombre contiene una palabra de producto de AMBOS ítems, son un solo producto. Los
     * pedidos de varios productos ("martillo, pala y tanza") no tienen un artículo que mezcle sus palabras.
     *
     * Usa los candidatos que el portón ya consultó (sin consultas nuevas). Va de izquierda a derecha: el
     * grupo fusionado acumula palabras y candidatos y se compara con el ítem siguiente.
     *
     * @param array<int,array{text:string,words:array,candidates:array}> $items Ítems validados, en orden.
     * @return array<int,array{text:string,words:array,candidates:array}> Ítems tras fusionar (mismo formato).
     */
    protected static function merge_cooccurring_items(array $items): array
    {
        $merged = [];

        foreach ($items as $item) {
            $last_index = count($merged) - 1;

            // Una pieza que empieza con una cantidad es un ítem nuevo explícito: nunca se fusiona con la anterior.
            $is_explicit_item = ! empty($item['starts_with_quantity']);

            if ($last_index >= 0 && ! $is_explicit_item && self::share_catalog_article($merged[$last_index], $item)) {
                // Se juntan texto (con coma, como lo escribió el cliente), palabras y candidatos.
                $merged[$last_index]['text']      .= ', ' . $item['text'];
                $merged[$last_index]['words']      = array_merge($merged[$last_index]['words'], $item['words']);
                $merged[$last_index]['candidates'] = array_merge($merged[$last_index]['candidates'], $item['candidates']);
                continue;
            }

            $merged[] = $item;
        }

        return $merged;
    }

    /**
     * Indica si algún artículo candidato del ítem A contiene una palabra de producto de A y una de B
     * (co-ocurrencia en un mismo nombre). Sólo cuentan palabras de letras que no sean unidades de medida.
     *
     * Los candidatos de A incluyen todo artículo que nombra una palabra de A, así que alcanza con mirarlos.
     *
     * @param array $item_a Ítem anterior (o grupo ya fusionado): words y candidates.
     * @param array $item_b Ítem siguiente: words.
     * @return bool
     */
    protected static function share_catalog_article(array $item_a, array $item_b): bool
    {
        $words_a = self::significant_words($item_a['words']);
        $words_b = self::significant_words($item_b['words']);

        // Las palabras de B que también están en A no prueban nada («malbec» en dos renglones distintos):
        // se comparan sólo las palabras de B que A no tiene.
        $words_b = array_values(array_filter($words_b, function ($word_b) use ($words_a) {
            foreach ($words_a as $word_a) {
                if (BusquedaHibridaDeArticulosHelper::misma_palabra($word_a, $word_b)) {
                    return false;
                }
            }

            return true;
        }));

        if (empty($words_a) || empty($words_b)) {
            return false;
        }

        foreach ($item_a['candidates'] as $candidate) {
            $tokens = BusquedaHibridaDeArticulosHelper::tokens((string) (is_array($candidate) ? $candidate['name'] : $candidate->name));

            if (self::any_word_in_tokens($words_a, $tokens) && self::any_word_in_tokens($words_b, $tokens)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Palabras de producto de letras que no son unidad de medida.
     *
     * @param array<int,string> $words Palabras de producto.
     * @return array<int,string>
     */
    protected static function significant_words(array $words): array
    {
        return array_values(array_filter($words, function ($word) {
            return BusquedaHibridaDeArticulosHelper::es_de_letras($word)
                && ! in_array($word, self::UNIT_WORDS, true)
                && ! in_array($word, self::CONTAINER_WORDS, true);
        }));
    }

    /**
     * Indica si la pieza empieza con una cantidad: un número («2 coca», «3 x tornillos», «6u pilas») o un
     * número más una palabra de envase («1 caja de…», «2 botellas de…»). Un número seguido de una unidad de
     * medida («20 litros blanca», «2,5 kilos») NO es cantidad de ítem: es una característica del producto.
     *
     * @param string $piece Pieza cruda.
     * @return bool
     */
    protected static function starts_with_quantity(string $piece): bool
    {
        // Número entero inicial; si lo sigue coma, punto o barra con dígito es decimal/fracción, no cantidad.
        if (preg_match('/^\s*(\d{1,4})(?![\d])(?![.,\/]\d)\s*(.*)$/su', $piece, $matches) !== 1) {
            return false;
        }

        $tokens = BusquedaHibridaDeArticulosHelper::tokens($matches[2]);
        $first  = count($tokens) > 0 ? $tokens[0] : '';

        // Número pegado a «u» o «x» ("6u", "3x"): `tokens` parte "6u" entero, así que se mira el resto crudo.
        if (preg_match('/^(?:u|x)\b/iu', $matches[2]) === 1) {
            return true;
        }

        // Número y después unidad de medida: es una medida del producto, no una cantidad de ítem.
        if ($first !== '' && in_array($first, self::UNIT_WORDS, true)
            && ! in_array($first, self::CONTAINER_WORDS, true)) {
            return false;
        }

        return true;
    }

    /**
     * Indica si alguna de las palabras coincide (misma palabra) con algún token del nombre.
     *
     * @param array<int,string> $words  Palabras de producto.
     * @param array<int,string> $tokens Tokens del nombre del artículo.
     * @return bool
     */
    protected static function any_word_in_tokens(array $words, array $tokens): bool
    {
        foreach ($words as $word) {
            foreach ($tokens as $token) {
                if (BusquedaHibridaDeArticulosHelper::misma_palabra($word, $token)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Une varias listas de resultados repartiendo en ronda, sin repetidos y con tope. PURO.
     *
     * En cada ronda, cada lista aporta su próximo elemento NO repetido (saltea los ids que ya entraron),
     * hasta llegar a `$total_max`. Conserva los objetos tal cual vienen.
     *
     * @param array<int,array<int,object|array>> $lists     Una lista de resultados por ítem, en orden de ítem.
     * @param int                                $total_max Tope de la unión.
     * @return array<int,object|array> Resultados unidos en orden de ronda.
     */
    public static function merge_round_robin(array $lists, int $total_max): array
    {
        $merged   = [];
        // Ids ya incluidos (clave = id) para no repetir.
        $seen_ids = [];
        // Posición de lectura de cada lista.
        $cursors  = array_fill(0, count($lists), 0);
        $lists    = array_values($lists);

        while (count($merged) < $total_max) {
            $took_any = false;

            foreach ($lists as $list_index => $list) {
                if (count($merged) >= $total_max) {
                    break;
                }

                // Avanza el cursor salteando lo que ya está en la unión.
                while (isset($list[$cursors[$list_index]])) {
                    $candidate = $list[$cursors[$list_index]];
                    $cursors[$list_index]++;
                    $candidate_id = (int) (is_array($candidate) ? $candidate['id'] : $candidate->id);
                    if (isset($seen_ids[$candidate_id])) {
                        continue;
                    }
                    $seen_ids[$candidate_id] = true;
                    $merged[]                = $candidate;
                    $took_any                = true;
                    break;
                }
            }

            if (! $took_any) {
                break;
            }
        }

        return $merged;
    }

    /**
     * Busca artículos para el pedido del cliente: una búsqueda por ítem si pidió varios, la llamada única de
     * siempre si pidió uno.
     *
     * @param ArticleEmbeddingService $service      Servicio de búsqueda (por parámetro para poder reemplazarlo en tests).
     * @param string                  $text         Mensajes pendientes del cliente.
     * @param int                     $user_id      Dueño del catálogo.
     * @param int                     $single_limit Tope de la búsqueda única (RAG_LIMIT).
     * @return array{articles:array,items:int} Artículos y cantidad de ítems buscados (0 si no había texto).
     */
    public static function search_articles(ArticleEmbeddingService $service, string $text, int $user_id, int $single_limit): array
    {
        if ($text === '') {
            return ['articles' => [], 'items' => 0];
        }

        $items = self::item_segments($text, $user_id);

        // Un solo producto: idéntico a antes (texto original completo, un solo embedding).
        if (count($items) < 2) {
            return [
                'articles' => $service->search_hybrid_articles($text, $user_id, $single_limit)->all(),
                'items'    => 1,
            ];
        }

        // Varios productos: cada uno con su propio cupo y su propio embedding.
        $lists = [];
        foreach ($items as $item) {
            // Un ítem con "\n" es la cola de varios productos juntos (más de MAX_ITEMS): una sola búsqueda con
            // cupo proporcional (tope TOTAL_MAX) cuyo resultado se reparte en tantas listas como productos
            // juntó, para que cada uno compita en la ronda con su propio turno y no se pierda el último.
            $joined_items = substr_count($item, "\n") + 1;
            $limit        = min(self::PER_ITEM_LIMIT * $joined_items, self::TOTAL_MAX);
            $found        = $service->search_hybrid_articles($item, $user_id, $limit)->all();

            if ($joined_items === 1) {
                $lists[] = $found;
                continue;
            }

            // Reparto por posición (el híbrido ya alterna por palabra): 0, k, 2k... a la lista 1; 1, k+1... a la 2.
            $split_lists = array_fill(0, $joined_items, []);
            foreach (array_values($found) as $position => $article) {
                $split_lists[$position % $joined_items][] = $article;
            }
            foreach ($split_lists as $split_list) {
                $lists[] = $split_list;
            }
        }

        return [
            'articles' => self::merge_round_robin($lists, self::TOTAL_MAX),
            'items'    => count($items),
        ];
    }

    /**
     * Parte un trozo por « y » / « e » / « además » / « también » / « + », sin partir entre números
     * ("1 y 1/2") ni antes de un número ("tornillos de 3 y 4 tarugos" no se parte).
     *
     * @param string $chunk Trozo sin comas separadoras.
     * @return array<int,string> Sub-piezas recortadas, sin vacías.
     */
    protected static function split_by_conjunctions(string $chunk): array
    {
        $words   = preg_split('/\s+/u', trim($chunk), -1, PREG_SPLIT_NO_EMPTY);
        $pieces  = [];
        $current = [];
        $count   = count($words);

        foreach ($words as $index => $word) {
            $lower = trim(mb_strtolower($word, 'UTF-8'), ".,;:!?¿¡");
            $split = false;

            if ($lower === 'y' || $lower === 'e') {
                $previous = $index > 0 ? $words[$index - 1] : '';
                $next     = $index + 1 < $count ? $words[$index + 1] : '';
                $between_numbers = preg_match('/^\d+([.,\/]\d+)?$/', $previous) === 1;
                $before_number   = preg_match('/^\d/', $next) === 1;
                $split           = ! $between_numbers && ! $before_number;
            } elseif (in_array($lower, ['además', 'ademas', 'también', 'tambien'], true) || $word === '+') {
                $split = true;
            }

            if ($split) {
                $pieces[] = trim(implode(' ', $current));
                $current  = [];
            } else {
                $current[] = $word;
            }
        }
        $pieces[] = trim(implode(' ', $current));

        return array_values(array_filter($pieces, function ($piece) {
            return $piece !== '';
        }));
    }

    /**
     * Quita del principio de la pieza las palabras de NEW_ITEM_START ("y tarugos?" => "tarugos?").
     *
     * @param string $piece Pieza.
     * @return string Pieza sin esas palabras iniciales.
     */
    protected static function strip_new_item_start(string $piece): string
    {
        $words = preg_split('/\s+/u', trim($piece), -1, PREG_SPLIT_NO_EMPTY);
        while (count($words) > 0) {
            $tokens = BusquedaHibridaDeArticulosHelper::tokens($words[0]);
            if (count($tokens) === 1 && in_array($tokens[0], self::NEW_ITEM_START, true)) {
                array_shift($words);
                continue;
            }
            break;
        }

        return implode(' ', $words);
    }

    /**
     * Indica si la pieza tiene al menos una palabra de producto de letras que no sea unidad de medida.
     *
     * @param string $piece Pieza.
     * @return bool
     */
    protected static function has_product_word(string $piece): bool
    {
        foreach (BusquedaHibridaDeArticulosHelper::palabras_de_producto($piece) as $word) {
            if (BusquedaHibridaDeArticulosHelper::es_de_letras($word) && ! in_array($word, self::UNIT_WORDS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Indica si el primer token de la pieza es una palabra de continuación (GLUE_START).
     *
     * @param string $piece Pieza.
     * @return bool
     */
    protected static function starts_with_glue(string $piece): bool
    {
        $tokens = BusquedaHibridaDeArticulosHelper::tokens($piece);

        return count($tokens) > 0 && in_array($tokens[0], self::GLUE_START, true);
    }
}
