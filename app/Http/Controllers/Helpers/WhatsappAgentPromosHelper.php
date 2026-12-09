<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\asistente_ia\BusquedaHibridaDeArticulosHelper;
use App\Models\Combo;
use App\Models\PromocionVinoteca;
use Illuminate\Support\Facades\DB;

/**
 * Capa de «mixes, combos y promos» del agente de WhatsApp (misión truvari-agente-mix-promos-t190, ticket 190).
 *
 * POR QUE EXISTE. El agente arma el catálogo de cada turno sólo con artículos. Cuando el cliente pide
 * «el mix Catena», la palabra «mix» se descarta (menos de 4 letras), la búsqueda trae los vinos Catena Zapata
 * y el modelo no tiene otra cosa que ofrecer, aunque «Mix Ernesto Catena» y «Mix Catena Zapata» existan en
 * Promos. Este helper detecta la palabra disparadora, busca por nombre las promos de vinoteca y los combos del
 * dueño, y devuelve un bloque de nota interna para pegar al final del último turno `user`.
 *
 * Modos: '' (sin capa), 'soft' (dijo «promo»: se suma el bloque pero los artículos quedan) y 'strict' (dijo
 * «mix» o «combo»: además los artículos ajenos al pedido no llegan al modelo).
 */
class WhatsappAgentPromosHelper
{
    /** Palabras (ya normalizadas) que activan el modo estricto. */
    const STRICT_WORDS = ['mix', 'mixes', 'combo', 'combos'];

    /** Palabras (ya normalizadas) que activan el modo suave. */
    const SOFT_WORDS = ['promo', 'promos', 'promocion', 'promociones'];

    /** Tope de líneas del bloque. */
    const MAX_LINES = 10;

    /** Encabezado del bloque cuando hay resultados. */
    const HEADER = '[Nota interna del sistema, el cliente no la ve] El cliente nombró un mix, un combo o una promo. Estas son las promos y combos del negocio que coinciden con lo que pidió. Cada uno se vende como una unidad, con su propio precio y su propio stock: no son los productos sueltos del catálogo.';

    /** Regla cuando coincide más de uno. */
    const RULE_SEVERAL = 'Hay más de uno que coincide: antes de confirmar precio o stock, preguntale cuál quiere, nombrándolos.';

    /** Regla cuando coincide uno solo. */
    const RULE_ONE = 'Coincide uno solo: contestá con su precio y su stock.';

    /** Regla cuando el cliente no dijo cuál (lista completa). */
    const RULE_LIST = 'El cliente no dijo cuál: si pregunta qué hay, podés nombrarlos; antes de confirmar precio o stock, preguntale cuál quiere.';

    /** Regla para los que no traen dato de stock. */
    const RULE_NO_STOCK = 'Si uno de la lista no trae Stock, no confirmes que hay: decile que lo consultás y le confirmás.';

    /** Regla cuando la lista se cortó en el tope. */
    const RULE_MORE = 'El negocio tiene más promos y combos que los de esta lista: si busca uno que no está, pedile el nombre.';

    /** Regla del modo estricto. */
    const RULE_STRICT = 'Si no podés confirmar lo que pidió, decilo y no le ofrezcas otros productos en su lugar.';

    /** Bloque del modo estricto cuando ninguna promo ni combo coincide. */
    const NONE = '[Nota interna del sistema, el cliente no la ve] El cliente nombró un mix, un combo o una promo, y ninguna promo ni combo del negocio coincide con lo que pidió. No digas que no existe ni que no hay: decile que lo consultás y le confirmás. No le ofrezcas otro producto en su lugar.';

    /**
     * Regla cuando entre las promos que van al modelo hay dos o más con el MISMO nombre (J9, asistente-diario-20261209). Truvari tenía dos
     * «Promo Mix Malbec» a $69.000 con botellas distintas y el modelo le preguntó al cliente «¿cuál quiere?» sin poder decirle en qué se
     * diferenciaban: ahora cada línea dice qué trae.
     */
    const RULE_SAME_NAME = 'Hay promos con el mismo nombre: decí en una línea qué trae cada una para que elija; si traen lo mismo, ofrecé la que tiene más stock sin preguntar.';

    /** Hasta cuántos caracteres de la descripción de una promo homónima se suman a su línea. */
    const SAME_NAME_DESCRIPTION_LENGTH = 120;

    /** Cuántos bloques entrantes hacia atrás se miran para heredar el modo (sólo con la búsqueda estricta encendida). */
    const ON_INHERIT_INCOMING_BLOCKS = 3;

    /** Regla (búsqueda estricta) cuando coincide más de una promo: se pregunta cuál sin afirmar disponibilidad. */
    const RULE_ON_SEVERAL = 'Hay más de una promo que coincide: antes de decir si hay o cuántas hay, preguntale cuál quiere, nombrándolas. No afirmes disponibilidad todavía.';

    /** Regla (búsqueda estricta) cuando el cliente no dijo cuál y se lista lo que hay. */
    const RULE_ON_LIST = 'El cliente no dijo cuál: si pregunta qué hay, podés nombrarlas; antes de decir si hay o cuántas hay, preguntale cuál quiere. No afirmes disponibilidad todavía.';

    /** Unidad de venta de una promo: se cuenta en mixes armados, no en botellas. */
    const UNIT_RULE = 'Se vende por mix completo: la cantidad se cuenta en mixes, no en botellas sueltas.';

    /** Regla (búsqueda estricta) cuando la promo no tiene un stock verificable. */
    const RULE_ON_STOCK_UNKNOWN = 'No hay un stock verificable de esta promo: no confirmes que hay; decile que el equipo lo verifica y le confirma.';

    /** Regla (búsqueda estricta) cuando no hay mixes armados. */
    const RULE_ON_STOCK_NONE = 'No hay mixes armados disponibles: no confirmes disponibilidad; decile que el equipo lo verifica y le confirma. No ofrezcas los vinos sueltos ni otro producto.';

    /** Regla (búsqueda estricta) cuando hay stock y el cliente todavía no dijo cuántos quiere. */
    const RULE_ON_ASK_QTY = 'Hay stock de esta promo. Preguntale cuántos mixes quiere, sin decirle cuántos hay.';

    /**
     * Resuelve la capa del turno: modo y bloque de texto.
     *
     * @param \Illuminate\Support\Collection $history  Mensajes del chat en orden cronológico.
     * @param string                         $pending  Texto pendiente del cliente (entrantes sin responder).
     * @param int                            $user_id  Dueño del chat (aislamiento entre negocios).
     * @param \App\Models\User|null          $owner_user Dueño, con sus extensiones.
     * @param bool                           $promos_search Opción por negocio `ai_promos_search_enabled`: con true las
     *                                       promos de vinoteca se buscan en modo estricto (elegibilidad, nombre exacto,
     *                                       cantidad sin revelar el total). Con false el camino es el de siempre.
     *
     * @return array{mode: string, block: string, free_words: array, from_previous: bool, topic_words: array}
     *         `free_words`: palabras de producto de los mensajes pendientes SIN disparadora estricta (sólo con el
     *         modo derivado del texto pendiente); el service se las pasa a `keep_strict_articles` para no sacar
     *         lo que el cliente pidió además del mix. `from_previous`: el modo salió del intercambio anterior, no
     *         del texto pendiente. `topic_words`: con `from_previous`, las palabras de producto del mensaje actual
     *         que no describen a ninguna promo/combo del negocio (misión asistente-diario-20261130, P6); las usa
     *         `changed_topic()` para saber si el cliente pasó a pedir otro producto.
     */
    public static function for_turn($history, $pending, $user_id, $owner_user, bool $promos_search = false): array
    {
        $empty = ['mode' => '', 'block' => '', 'free_words' => [], 'from_previous' => false, 'topic_words' => []];

        // Sin dueño no se sabe qué módulos tiene.
        if (is_null($owner_user)) {
            return $empty;
        }

        // Módulos del negocio: promos con vinoteca, combos con combos. Sin ninguno, nada cambia.
        $with_promos = UserHelper::hasExtencion('vinoteca', $owner_user);
        $with_combos = UserHelper::hasExtencion('combos', $owner_user);
        if (! $with_promos && ! $with_combos) {
            return $empty;
        }

        $pending = (string) $pending;

        // Modo por el texto pendiente; si no dispara, por los mensajes ENTRANTES (`in`) del intercambio
        // anterior. El texto saliente (agente, operador, campaña) nunca activa el modo (CA14): sólo sirve
        // para la coincidencia de nombres cuando el modo ya vino de un entrante.
        $mode            = self::mode_of_text($pending);
        $previous        = self::previous_exchange_text($history);
        $from_previous   = false;

        // Búsqueda estricta de promos: sólo si la opción está prendida Y el negocio tiene promos de vinoteca.
        $on = ($promos_search && $with_promos);

        if ($mode === '') {
            if ($on) {
                // Prendida: el modo se hereda de los últimos bloques entrantes (el flujo «¿mix?» → «¿cuál?» →
                // «el de Ernesto» → «¿cuántos?» → «4» pierde la disparadora a los dos mensajes).
                $mode = self::inherited_mode($history);
                $from_previous = ($mode !== '');
            } else {
                $previous_incoming = self::previous_exchange_text($history, true);
                if ($previous_incoming !== '') {
                    $mode = self::mode_of_text($previous_incoming);
                    $from_previous = ($mode !== '');
                }
            }
        }

        if ($mode === '') {
            return $empty;
        }

        // Coincidencias con el texto pendiente; si el modo vino del intercambio anterior y no hubo
        // ninguna («el primero»), se repite sumando ese intercambio.
        $found = self::matching($pending, $user_id, $with_promos, $with_combos, $on);
        // Prendida, un pendiente sin palabras de letras («4») también cuenta como «no nombró ninguna»: la lista
        // completa no sirve para seguir la charla, así que se busca el nombre en el intercambio anterior.
        if ($from_previous && (empty($found['entries']) || ($on && $found['is_list']))) {
            $retry = self::matching($pending . "\n" . $previous, $user_id, $with_promos, $with_combos, $on);
            if (! empty($retry['entries']) || ! $on) {
                $found = $retry;
            }
        }

        // Palabras libres (CA15): sólo si el modo salió del texto pendiente; con el modo derivado del
        // intercambio anterior se filtra como siempre.
        // CA16: se excluyen las que describen a una promo/combo (nombre del mix), no son un producto aparte.
        $free_words = [];
        if ($mode === 'strict' && ! $from_previous) {
            $free_words = self::free_words_of($pending, self::promo_name_tokens($found['entries'], $user_id, $with_promos, $with_combos));
        }

        // P6 (asistente-diario-20261130): con el modo heredado, las palabras de producto del mensaje actual que no
        // describen a ninguna promo/combo del negocio. «Quiero 6 botellas de fernet» trae «fernet»; «El de Ernesto», nada.
        $topic_words = [];
        if ($from_previous) {
            $topic_words = self::free_words_of($pending, self::promo_name_tokens([], $user_id, $with_promos, $with_combos));
        }

        if (empty($found['entries'])) {
            // Modo estricto: se avisa que no hay coincidencia; modo suave: el turno queda como hoy.
            return ['mode' => $mode, 'block' => $mode === 'strict' ? self::NONE : '', 'free_words' => $free_words, 'from_previous' => $from_previous, 'topic_words' => $topic_words];
        }

        // J9: las promos con el mismo nombre suman lo que trae cada una (sin homónimos, las entradas quedan como siempre).
        $found['entries'] = self::with_same_name_detail($found['entries']);
        $same_name = ! empty(array_filter($found['entries'], function ($entry) {
            return isset($entry['detail']);
        }));

        $entries = $found['entries'];
        $total   = count($entries);
        $cut     = $found['cut'];

        // Búsqueda estricta de promos: bloque propio (sin stock cuando hay dudas, con regla de cantidad).
        if ($on) {
            $block_on = self::build_block_on($found, $pending, $mode) . ($same_name ? "\n" . self::RULE_SAME_NAME : '');

            return ['mode' => $mode, 'block' => $block_on, 'free_words' => $free_words, 'from_previous' => $from_previous, 'topic_words' => $topic_words];
        }

        // Una línea por promo o combo.
        $lines = [];
        foreach ($entries as $entry) {
            $lines[] = self::format_line($entry);
        }

        // Regla según cuántos coinciden o si el cliente no nombró ninguno en particular.
        if ($found['is_list']) {
            $rule = self::RULE_LIST;
        } else {
            $rule = $total > 1 ? self::RULE_SEVERAL : self::RULE_ONE;
        }

        $block = self::HEADER . "\n" . implode("\n", $lines) . "\n" . $rule . "\n" . self::RULE_NO_STOCK;
        if ($same_name) {
            $block .= "\n" . self::RULE_SAME_NAME;
        }
        if ($cut) {
            $block .= "\n" . self::RULE_MORE;
        }
        if ($mode === 'strict') {
            $block .= "\n" . self::RULE_STRICT;
        }

        return ['mode' => $mode, 'block' => $block, 'free_words' => $free_words, 'from_previous' => $from_previous, 'topic_words' => $topic_words];
    }

    /**
     * En modo estricto deja los artículos cuyo nombre trae «mix» o «combo» como palabra y, además, los que
     * coinciden (misma palabra) con alguna palabra libre: lo que el cliente pidió en un mensaje aparte del mix.
     * Acepta objetos o arrays (lo que devuelve la búsqueda y lo que arrastra el turno anterior).
     *
     * @param array $articles
     * @param array $free_words Palabras libres que devolvió `for_turn` (vacío = sólo mix/combo, como antes).
     *
     * @return array Mismos elementos, sin los ajenos al pedido, con índices renumerados.
     */
    public static function keep_strict_articles(array $articles, array $free_words = []): array
    {
        $kept = [];

        foreach ($articles as $article) {
            // Nombre del artículo, venga como array u objeto.
            if (is_array($article)) {
                $name = isset($article['name']) ? $article['name'] : '';
            } else {
                $name = (is_object($article) && isset($article->name)) ? $article->name : '';
            }

            // Es mix/combo por nombre, o el cliente nombró algo de su nombre en un mensaje aparte.
            if (self::has_word_of((string) $name, self::STRICT_WORDS)
                || (! empty($free_words) && self::has_word_of((string) $name, $free_words))) {
                $kept[] = $article;
            }
        }

        return $kept;
    }

    /**
     * true si el cliente cambió de tema: el modo mix/combo se heredó del mensaje anterior y el mensaje actual pide
     * un producto común (un artículo SIN «mix» ni «combo» en el nombre que tiene alguna de las palabras de producto
     * del mensaje). Entonces la capa de promos no se aplica al turno.
     *
     * 🔴 EL CASO REAL (Truvari, chat 72): «¿Tenés combos?» → lista de combos → «Quiero 6 botellas de fernet». El modo
     * estricto se heredó, las palabras libres no se calcularon y el Fernet que la búsqueda sí encontró se sacó:
     * el agente derivó «Permítame consultar con el equipo». «El de Ernesto» (palabra del nombre de una promo) y
     * «El primero» (ningún artículo se llama así) siguen en el mix.
     *
     * @param array $articles Artículos de la búsqueda del turno, ANTES del filtro estricto (objetos o arrays).
     * @param array $layer    Lo que devolvió `for_turn()`.
     *
     * @return bool
     */
    public static function changed_topic(array $articles, array $layer): bool
    {
        if (empty($layer['from_previous']) || empty($layer['topic_words'])) {
            return false;
        }

        foreach ($articles as $article) {
            // Nombre del artículo, venga como array u objeto.
            if (is_array($article)) {
                $name = isset($article['name']) ? $article['name'] : '';
            } else {
                $name = (is_object($article) && isset($article->name)) ? $article->name : '';
            }

            // Un artículo común (no mix ni combo) que nombra lo que el cliente pidió.
            if (! self::has_word_of((string) $name, self::STRICT_WORDS)
                && self::has_word_of((string) $name, $layer['topic_words'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Modo de un texto: estricto gana sobre suave; '' si no hay disparadora.
     *
     * @param string $text
     *
     * @return string
     */
    protected static function mode_of_text(string $text): string
    {
        $tokens = BusquedaHibridaDeArticulosHelper::tokens($text);

        foreach ($tokens as $token) {
            if (in_array($token, self::STRICT_WORDS, true)) {
                return 'strict';
            }
        }
        foreach ($tokens as $token) {
            if (in_array($token, self::SOFT_WORDS, true)) {
                return 'soft';
            }
        }

        return '';
    }

    /**
     * Indica si algún token del texto es una de las palabras dadas (palabra entera, singular/plural).
     *
     * @param string $text
     * @param array  $words
     *
     * @return bool
     */
    protected static function has_word_of(string $text, array $words): bool
    {
        foreach (BusquedaHibridaDeArticulosHelper::tokens($text) as $token) {
            foreach ($words as $word) {
                if (BusquedaHibridaDeArticulosHelper::misma_palabra($token, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Palabras libres del texto pendiente: palabras de producto (sólo letras) de los mensajes pendientes
     * que NO traen disparadora estricta. Los pendientes se parten por línea (el service los une con «\n»).
     * Si el mix y el vino van en el mismo mensaje no hay palabras libres (limitación aceptada).
     *
     * @param string $pending
     * @param array  $excluded_tokens Tokens de nombres de promos/combos: las palabras libres que coinciden
     *                                (misma_palabra) con alguno se descartan (CA16).
     *
     * @return array<int, string>
     */
    protected static function free_words_of(string $pending, array $excluded_tokens = []): array
    {
        $words = [];

        foreach (preg_split('/\R/u', $pending) as $line) {
            // Un mensaje con disparadora estricta no aporta palabras libres.
            if (self::mode_of_text($line) === 'strict') {
                continue;
            }

            foreach (BusquedaHibridaDeArticulosHelper::palabras_de_producto($line) as $word) {
                if (! BusquedaHibridaDeArticulosHelper::es_de_letras($word)) {
                    continue;
                }
                if (in_array($word, self::SOFT_WORDS, true) || in_array($word, $words, true)) {
                    continue;
                }
                // La palabra describe a una promo/combo (p. ej. «Catena» en «Mix Catena Zapata»): no rescata artículos.
                foreach ($excluded_tokens as $excluded_token) {
                    if (BusquedaHibridaDeArticulosHelper::misma_palabra($word, $excluded_token)) {
                        continue 2;
                    }
                }
                $words[] = $word;
            }
        }

        return $words;
    }

    /**
     * Tokens de los nombres que describen a las promos/combos del turno: los del bloque si hay
     * coincidencias; si no las hay (NONE), los de TODAS las promos/combos habilitadas del dueño.
     *
     * @param array $entries     Entradas del bloque (`matching`), cada una con su `name`.
     * @param int   $user_id     Dueño del chat (aislamiento entre negocios).
     * @param bool  $with_promos El negocio tiene promos (vinoteca).
     * @param bool  $with_combos El negocio tiene combos.
     *
     * @return array<int, string>
     */
    protected static function promo_name_tokens(array $entries, int $user_id, bool $with_promos, bool $with_combos): array
    {
        // Nombres de las promos/combos que van en el bloque o, sin bloque, todos los del negocio.
        $names = [];
        if (! empty($entries)) {
            foreach ($entries as $entry) {
                $names[] = (string) $entry['name'];
            }
        } else {
            if ($with_promos) {
                $names = array_merge($names, PromocionVinoteca::where('user_id', $user_id)->pluck('name')->all());
            }
            if ($with_combos) {
                $names = array_merge($names, Combo::where('user_id', $user_id)->pluck('name')->all());
            }
        }

        $tokens = [];
        foreach ($names as $name) {
            foreach (BusquedaHibridaDeArticulosHelper::tokens((string) $name) as $token) {
                $tokens[] = $token;
            }
        }

        return $tokens;
    }

    /**
     * Texto del intercambio anterior a los entrantes pendientes: el bloque `out` inmediatamente anterior
     * más el bloque `in` previo a ese `out`. Vacío si el historial termina en `out` o no hay intercambio.
     *
     * @param \Illuminate\Support\Collection $history
     * @param bool                           $only_incoming Si es true devuelve sólo el bloque `in` previo (la
     *                                                      disparadora se lee únicamente de entrantes).
     *
     * @return string
     */
    protected static function previous_exchange_text($history, bool $only_incoming = false): string
    {
        $count = $history->count();

        // Inicio de los entrantes pendientes (bloque `in` final).
        $index = $count - 1;
        while ($index >= 0 && $history->get($index)->direction === 'in') {
            $index--;
        }

        // El historial termina en `out` (o está vacío): no hay intercambio anterior.
        if ($index === $count - 1) {
            return '';
        }

        // Bloque `out` anterior y, antes de él, el bloque `in`.
        $bodies = [];
        while ($index >= 0 && $history->get($index)->direction !== 'in') {
            // Los salientes sólo cuentan para la coincidencia de nombres, nunca para el modo.
            if (! $only_incoming) {
                array_unshift($bodies, trim((string) $history->get($index)->body));
            }
            $index--;
        }
        while ($index >= 0 && $history->get($index)->direction === 'in') {
            array_unshift($bodies, trim((string) $history->get($index)->body));
            $index--;
        }

        return trim(implode("\n", array_filter($bodies, function ($body) {
            return $body !== '';
        })));
    }

    /**
     * Busca por nombre las promos y combos del dueño que coinciden con el texto.
     *
     * @param string $text
     * @param int    $user_id
     * @param bool   $with_promos
     * @param bool   $with_combos
     * @param bool   $promos_search Búsqueda estricta: sólo promos elegibles y el nombre exacto gana (default false = como siempre).
     *
     * @return array{entries: array, cut: bool, is_list: bool}
     */
    protected static function matching(string $text, int $user_id, bool $with_promos, bool $with_combos, bool $promos_search = false): array
    {
        // Palabras de letras de la consulta, sin las disparadoras.
        $query_words = [];
        foreach (BusquedaHibridaDeArticulosHelper::palabras_de_producto($text) as $word) {
            if (! BusquedaHibridaDeArticulosHelper::es_de_letras($word)) {
                continue;
            }
            if (in_array($word, self::STRICT_WORDS, true) || in_array($word, self::SOFT_WORDS, true)) {
                continue;
            }
            $query_words[] = $word;
        }

        // Candidatos del dueño (Eloquent respeta el soft delete). Cada uno: type, name, price, model.
        $candidates = [];
        if ($with_promos) {
            $promos_query = PromocionVinoteca::where('user_id', $user_id);
            if ($promos_search) {
                // Búsqueda estricta: sólo promos elegibles (nombre, artículos vinculados y todos activos).
                $promos_query = self::only_eligible($promos_query, $user_id);
            }
            $promos = $promos_query->get(['id', 'name', 'final_price', 'stock']);
            foreach ($promos as $promo) {
                $candidates[] = ['type' => 'promo', 'order' => 0, 'name' => (string) $promo->name, 'price' => $promo->final_price, 'model' => $promo];
            }
        }
        if ($with_combos) {
            $combos = Combo::where('user_id', $user_id)->get(['id', 'name', 'price']);
            foreach ($combos as $combo) {
                $candidates[] = ['type' => 'combo', 'order' => 1, 'name' => (string) $combo->name, 'price' => $combo->price, 'model' => $combo];
            }
        }

        // Cobertura de cada candidato: palabras de la consulta que encajan con un token de su nombre.
        $is_list = empty($query_words);
        $best    = 0;
        foreach ($candidates as $key => $candidate) {
            $name_tokens = BusquedaHibridaDeArticulosHelper::tokens($candidate['name']);
            $coverage    = 0;
            foreach ($query_words as $word) {
                foreach ($name_tokens as $name_token) {
                    if (BusquedaHibridaDeArticulosHelper::misma_palabra($word, $name_token)) {
                        $coverage++;
                        break;
                    }
                }
            }
            $candidates[$key]['coverage'] = $coverage;
            $best = max($best, $coverage);
        }

        // Lista: todos. Si no: los de cobertura máxima, que tiene que ser al menos 1.
        $selected = [];
        if ($is_list) {
            $selected = $candidates;
        } elseif ($best >= 1) {
            foreach ($candidates as $candidate) {
                if ($candidate['coverage'] === $best) {
                    $selected[] = $candidate;
                }
            }
        }

        // Búsqueda estricta: si el nombre completo de alguna promo está en la consulta, van sólo esas (las de más
        // palabras); los combos no se tocan.
        if ($promos_search && ! $is_list) {
            $selected = self::keep_exact_name_promos($selected, $query_words);
        }

        // Orden por nombre; a igual nombre, promos antes que combos.
        usort($selected, function ($a, $b) {
            $by_name = strcmp(mb_strtolower($a['name'], 'UTF-8'), mb_strtolower($b['name'], 'UTF-8'));

            return $by_name !== 0 ? $by_name : ($a['order'] - $b['order']);
        });

        // Tope de líneas.
        $cut = count($selected) > self::MAX_LINES;
        if ($cut) {
            $selected = array_slice($selected, 0, self::MAX_LINES);
        }

        // Stock: el de la promo es una columna; el del combo se calcula sólo para los que quedaron.
        $entries = [];
        foreach ($selected as $candidate) {
            $stock = $candidate['type'] === 'promo' ? $candidate['model']->stock : $candidate['model']->stock_disponible;
            $entries[] = [
                'id'    => (int) $candidate['model']->id,
                'type'  => $candidate['type'],
                'name'  => $candidate['name'],
                'price' => $candidate['price'],
                'stock' => $stock,
            ];
        }

        return ['entries' => $entries, 'cut' => $cut, 'is_list' => $is_list];
    }

    /**
     * Modo heredado (búsqueda estricta): mira hasta ON_INHERIT_INCOMING_BLOCKS bloques entrantes anteriores al
     * pendiente, del más cercano al más lejano; gana el primero con disparadora. Los salientes (agente, operador,
     * campaña) nunca activan el modo (CA14 del 27/11): se saltean.
     *
     * 🔴 La herencia más allá del bloque entrante inmediato anterior sólo vale mientras la charla SIGUE sobre mixes:
     * el último bloque saliente (el que está justo antes del pendiente) tiene que contener una palabra disparadora
     * entera (mix, mixes, combo, combos, promo, promos). Las palabras del nombre de las promos no cuentan. Si no, el cliente ya cambió de tema
     * («Ninguno por ahora, gracias» → «Hola de nuevo» → «¿Me recomendás un tinto?») y la consulta normal conserva el
     * catálogo habitual: sin bloque NONE y sin filtrar artículos. El bloque inmediato anterior hereda como siempre.
     *
     * @param \Illuminate\Support\Collection $history Mensajes del chat en orden cronológico.
     *
     * @return string 'strict' | 'soft' | '' si ninguno dispara o la charla ya no es sobre mixes.
     */
    protected static function inherited_mode($history): string
    {
        $index = $history->count() - 1;

        // Se saltea el bloque `in` final (los entrantes pendientes).
        while ($index >= 0 && $history->get($index)->direction === 'in') {
            $index--;
        }

        // Cantidad de bloques entrantes ya revisados.
        $blocks_seen = 0;
        // null = todavía no se calculó si la charla sigue sobre mixes; true/false = resultado (se calcula una vez).
        $still_about_mixes = null;
        while ($index >= 0 && $blocks_seen < self::ON_INHERIT_INCOMING_BLOCKS) {
            // Texto del bloque saliente que se saltea (el primero es el que está justo antes del pendiente).
            $out_bodies = [];
            while ($index >= 0 && $history->get($index)->direction !== 'in') {
                array_unshift($out_bodies, trim((string) $history->get($index)->body));
                $index--;
            }
            if ($blocks_seen === 0) {
                $last_out_text = implode("\n", $out_bodies);
            }

            // Texto del bloque entrante.
            $bodies = [];
            while ($index >= 0 && $history->get($index)->direction === 'in') {
                array_unshift($bodies, trim((string) $history->get($index)->body));
                $index--;
            }
            if (empty($bodies)) {
                break;
            }

            $blocks_seen++;
            $block_mode = self::mode_of_text(implode("\n", $bodies));
            if ($block_mode === '') {
                continue;
            }

            // El bloque inmediato anterior hereda como siempre; los más lejanos, sólo si la charla sigue sobre mixes.
            if ($blocks_seen > 1) {
                if ($still_about_mixes === null) {
                    $still_about_mixes = self::text_is_about_mixes((string) $last_out_text);
                }
                if (! $still_about_mixes) {
                    return '';
                }
            }

            return $block_mode;
        }

        return '';
    }

    /**
     * true si un texto (el último mensaje del agente) habla de mixes: trae una palabra DISPARADORA entera (mix, mixes,
     * combo, combos, promo, promos…), con la misma normalización que `mode_of_text`.
     *
     * 🔴 NO se miran las palabras del nombre de las promos: incluyen marcas que comparten los vinos sueltos («Catena»,
     * «Zapata», «Ernesto») y palabras vacías («de», «vinos»), así que un agente que habla de vinos sueltos o saluda
     * pasaría por «charla sobre mixes» y arrastraría la capa a una consulta normal.
     *
     * @param string $text Texto del último bloque saliente.
     *
     * @return bool
     */
    protected static function text_is_about_mixes(string $text): bool
    {
        return $text !== '' && self::mode_of_text($text) !== '';
    }

    /**
     * Deja sólo las promos elegibles del dueño: con al menos un artículo vinculado, nombre no vacío y TODOS sus
     * artículos del mismo dueño, sin borrar y activos (mismo alcance que el catálogo del agente). `online` no filtra.
     * Una sola consulta con subconsultas: sin N+1 por promo.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query   Consulta de promos del dueño.
     * @param int                                   $user_id Dueño (aislamiento entre negocios).
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected static function only_eligible($query, int $user_id)
    {
        return $query
            ->whereNotNull('promocion_vinotecas.name')
            ->where('promocion_vinotecas.name', '!=', '')
            // Al menos un artículo vinculado.
            ->whereExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('article_promocion_vinoteca as apv_any')
                    ->whereColumn('apv_any.promocion_vinoteca_id', 'promocion_vinotecas.id');
            })
            // Ningún artículo vinculado que esté ausente, borrado, inactivo o de otro dueño.
            ->whereNotExists(function ($sub) use ($user_id) {
                $sub->select(DB::raw(1))
                    ->from('article_promocion_vinoteca as apv_bad')
                    ->leftJoin('articles as art_bad', 'art_bad.id', '=', 'apv_bad.article_id')
                    ->whereColumn('apv_bad.promocion_vinoteca_id', 'promocion_vinotecas.id')
                    ->where(function ($bad) use ($user_id) {
                        $bad->whereNull('art_bad.id')
                            ->orWhereNotNull('art_bad.deleted_at')
                            ->orWhere('art_bad.status', '!=', 'active')
                            ->orWhereNull('art_bad.status')
                            ->orWhere('art_bad.user_id', '!=', $user_id);
                    });
            });
    }

    /**
     * Palabras significativas del nombre de una promo (de letras, sin las disparadoras): las que cuentan para decir
     * que el nombre está completo en la consulta.
     *
     * @param string $name Nombre de la promo.
     *
     * @return array<int, string>
     */
    protected static function significant_name_words(string $name): array
    {
        $words = [];
        foreach (BusquedaHibridaDeArticulosHelper::palabras_de_producto($name) as $word) {
            if (! BusquedaHibridaDeArticulosHelper::es_de_letras($word)) {
                continue;
            }
            if (in_array($word, self::STRICT_WORDS, true) || in_array($word, self::SOFT_WORDS, true)) {
                continue;
            }
            $words[] = $word;
        }

        return $words;
    }

    /**
     * Nombre exacto (búsqueda estricta): entre las promos seleccionadas, si alguna tiene TODAS las palabras
     * significativas de su nombre en la consulta, sólo quedan las promos así y, entre ellas, las de más palabras.
     * Los combos se conservan tal cual. Sin ninguna completa, no se toca nada.
     *
     * @param array $selected    Candidatos seleccionados por cobertura (type, name, ...).
     * @param array $query_words Palabras de letras de la consulta, sin las disparadoras.
     *
     * @return array
     */
    protected static function keep_exact_name_promos(array $selected, array $query_words): array
    {
        // Cantidad de palabras de las promos completas, por posición en $selected.
        $complete = [];
        $max_words = 0;
        foreach ($selected as $key => $candidate) {
            if ($candidate['type'] !== 'promo') {
                continue;
            }
            $name_words = self::significant_name_words($candidate['name']);
            if (empty($name_words)) {
                continue;
            }
            $all_found = true;
            foreach ($name_words as $name_word) {
                $found_word = false;
                foreach ($query_words as $query_word) {
                    if (BusquedaHibridaDeArticulosHelper::misma_palabra($query_word, $name_word)) {
                        $found_word = true;
                        break;
                    }
                }
                if (! $found_word) {
                    $all_found = false;
                    break;
                }
            }
            if ($all_found) {
                $complete[$key] = count($name_words);
                $max_words = max($max_words, count($name_words));
            }
        }

        if (empty($complete)) {
            return $selected;
        }

        // Combos intactos; de las promos, sólo las completas de más palabras.
        $kept = [];
        foreach ($selected as $key => $candidate) {
            if ($candidate['type'] !== 'promo' || (isset($complete[$key]) && $complete[$key] === $max_words)) {
                $kept[] = $candidate;
            }
        }

        return $kept;
    }

    /**
     * Cantidad de mixes que pidió el cliente en el texto pendiente. Un número sólo cuenta como cantidad si:
     *  (i) va inmediatamente antes de mix/mixes/promo/promos/caja/cajas/unidad/unidades («2 mix Ernesto»), o
     *  (ii) el mensaje, sacando el nombre de la promo, las palabras disparadoras y el relleno («quiero», «por favor»,
     *       «unidades»…), queda reducido a ese único número o palabra numérica (el «4» de «¿cuántos?»).
     * Nunca cuenta si lo precede `$`, si tiene separador de miles o decimales, si lo sigue una unidad ajena (botellas,
     * ml, litros, kg, cm, horas…) o un mes («24 de enero»), o si viene con día/fecha/hora («el 24», «sábado 20», «a las 5»).
     * «docena»/«media docena» no cuentan (ambiguo): se pregunta. En la duda devuelve null y el turno pregunta cuántos.
     *
     * @param string $pending    Texto pendiente del cliente.
     * @param string $promo_name Nombre de la promo elegida.
     *
     * @return int|null
     */
    protected static function requested_quantity(string $pending, string $promo_name)
    {
        // Palabras que valen como número (sin «docena»: es ambigua).
        $number_words = ['dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10];
        // Palabras que, justo después del número, lo confirman como cantidad de mixes.
        $sale_units = ['mix', 'mixes', 'promo', 'promos', 'caja', 'cajas', 'unidad', 'unidades'];
        // Palabras que, justo después del número, lo vuelven otra cosa (volumen, peso, hora, botellas).
        $other_units = ['botella', 'botellas', 'ml', 'cc', 'l', 'lt', 'lts', 'litro', 'litros', 'kg', 'kgs', 'kilo', 'kilos', 'g', 'gr', 'grs', 'gramo', 'gramos', 'cm', 'mm', 'm', 'mts', 'metros', 'hs', 'h', 'hora', 'horas', 'am', 'pm', 'años', 'anos', 'pesos', 'dolares', 'usd', 'porciento'];
        // Meses: «24 de enero» o «24 enero» es una fecha.
        $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'setiembre', 'octubre', 'noviembre', 'diciembre'];
        // Palabras que, justo antes del número, lo vuelven día, hora o fecha.
        $date_before = ['el', 'dia', 'día', 'las', 'a', 'hasta', 'lunes', 'martes', 'miercoles', 'miércoles', 'jueves', 'viernes', 'sabado', 'sábado', 'domingo', 'del', 'al', 'desde', 'hora', 'nro', 'numero', 'número', 'n'];
        // Relleno que no cambia el sentido de «sólo la cantidad».
        $filler = ['quiero', 'quisiera', 'necesito', 'me', 'llevo', 'llevaria', 'llevaría', 'dame', 'dejame', 'deme', 'son', 'seria', 'serian', 'serían', 'sería', 'por', 'favor', 'porfa', 'gracias', 'x', 'de', 'los', 'las', 'el', 'la', 'unidades', 'unidad', 'ok', 'dale', 'si', 'sí', 'entonces', 'seria', 'pues', 'y'];

        // Tokens: números (con su `$` y separadores, para poder descartarlos) y palabras de letras.
        $tokens = [];
        if (preg_match_all('/(\$\s*)?(\d[\d.,]*)|\pL+/u', mb_strtolower($pending, 'UTF-8'), $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (isset($match[2]) && $match[2] !== '') {
                    // Un punto o coma al final es puntuación de la oración, no separador de miles.
                    $digits = rtrim($match[2], '.,');
                    $valid  = (trim((string) $match[1]) === '' && preg_match('/^\d{1,3}$/', $digits) === 1 && (int) $digits >= 1);
                    $tokens[] = ['type' => 'number', 'text' => $digits, 'value' => $valid ? (int) $digits : null];
                } else {
                    $word = $match[0];
                    $tokens[] = ['type' => 'word', 'text' => $word, 'value' => isset($number_words[$word]) ? $number_words[$word] : null];
                }
            }
        }

        // Tokens del nombre de la promo y palabras disparadoras: no son relleno ni cantidad.
        $name_tokens = preg_split('/[^\pL\pN]+/u', mb_strtolower($promo_name, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY);
        $trigger_words = array_merge(self::STRICT_WORDS, self::SOFT_WORDS);

        // Candidatos que valen como cantidad (sin repetidos) y lo que queda del mensaje sin nombre ni relleno.
        $accepted  = [];
        $remaining = [];
        $count     = count($tokens);
        foreach ($tokens as $position => $token) {
            $previous_text = $position > 0 ? $tokens[$position - 1]['text'] : '';
            $next_text     = $position + 1 < $count ? $tokens[$position + 1]['text'] : '';
            $after_next    = $position + 2 < $count ? $tokens[$position + 2]['text'] : '';

            // Palabras del nombre, disparadoras y relleno: se sacan para el criterio (ii).
            if ($token['type'] === 'word' && $token['value'] === null
                && (in_array($token['text'], $name_tokens, true) || in_array($token['text'], $trigger_words, true) || in_array($token['text'], $filler, true))) {
                continue;
            }
            // Un número que es parte del nombre de la promo tampoco es cantidad.
            if ($token['type'] === 'number' && in_array($token['text'], $name_tokens, true)) {
                continue;
            }

            // Lo que queda; si es número válido o palabra numérica, es candidato.
            $remaining[] = $token;
            if ($token['value'] === null) {
                continue;
            }

            // Descartes: unidad ajena, mes, día/fecha/hora antes.
            $discard = in_array($next_text, $other_units, true)
                || in_array($next_text, $months, true)
                || ($next_text === 'de' && in_array($after_next, $months, true))
                || in_array($previous_text, $date_before, true);
            $token['discard'] = $discard;
            $remaining[count($remaining) - 1] = $token;

            // (i) Seguido de mix/mixes/promo/caja/unidad.
            if (! $discard && in_array($next_text, $sale_units, true)) {
                $accepted[$token['value']] = true;
            }
        }

        // (ii) El mensaje queda reducido a un único número o palabra numérica, sin descartes.
        if (count($remaining) === 1 && $remaining[0]['value'] !== null && empty($remaining[0]['discard'])) {
            $accepted[$remaining[0]['value']] = true;
        }

        return count($accepted) === 1 ? (int) array_keys($accepted)[0] : null;
    }

    /**
     * Formatea un stock numérico sin decimales sobrantes.
     *
     * @param mixed $stock Valor numérico.
     *
     * @return string
     */
    protected static function format_stock_number($stock): string
    {
        $number = (float) $stock;

        // Entero sin decimales; con decimales, coma decimal como en el resto de los mensajes al cliente.
        return floor($number) == $number ? (string) (int) $number : str_replace('.', ',', (string) $number);
    }

    /**
     * Bloque del turno con la búsqueda estricta encendida. Las promos van sin `Stock:`; con una sola promo se agrega la
     * unidad de venta y una regla de stock según el caso (sin dato, sin mixes, hay y falta la cantidad, alcanza, no
     * alcanza). El total sólo aparece cuando lo pedido lo supera. Los combos se muestran como siempre.
     *
     * @param array  $found   Resultado de `matching()` (entries, cut, is_list).
     * @param string $pending Texto pendiente del cliente (para leer la cantidad).
     * @param string $mode    'strict' | 'soft'.
     *
     * @return string
     */
    protected static function build_block_on(array $found, string $pending, string $mode): string
    {
        $entries = $found['entries'];
        $total   = count($entries);

        // Un solo resultado y es una promo: línea con unidad de venta y regla de stock.
        if ($total === 1 && $entries[0]['type'] === 'promo') {
            $entry = $entries[0];

            $line = '- Promo: ' . $entry['name'];
            if (! is_null($entry['price']) && $entry['price'] !== '') {
                $line .= ' | Precio: $' . number_format((float) $entry['price'], 2, ',', '.');
            }
            $line .= ' | ' . self::UNIT_RULE;

            $stock = $entry['stock'];
            if (is_null($stock) || $stock === '' || ! is_numeric($stock)) {
                $stock_rule = self::RULE_ON_STOCK_UNKNOWN;
            } elseif ((float) $stock <= 0) {
                $stock_rule = self::RULE_ON_STOCK_NONE;
            } else {
                $quantity = self::requested_quantity($pending, $entry['name']);
                if ($quantity === null) {
                    $stock_rule = self::RULE_ON_ASK_QTY;
                } elseif ((float) $quantity <= (float) $stock) {
                    $stock_rule = 'Pidió ' . $quantity . ': alcanza. Confirmale los ' . $quantity . ' sin decirle cuántos hay en total.';
                } else {
                    $available = self::format_stock_number($stock);
                    $stock_rule = 'Pidió ' . $quantity . ' y hay ' . $available . ' disponibles: decile que hay ' . $available . ' y preguntale si los quiere.';
                }
            }

            $block = self::HEADER . "\n" . $line . "\n" . $stock_rule;
            if ($found['cut']) {
                $block .= "\n" . self::RULE_MORE;
            }
            if ($mode === 'strict') {
                $block .= "\n" . self::RULE_STRICT;
            }

            return $block;
        }

        // Varios resultados (o un combo solo): promos sin stock; combos como siempre.
        $lines = [];
        $combo_without_stock = false;
        foreach ($entries as $entry) {
            if ($entry['type'] === 'promo') {
                $line = '- Promo: ' . $entry['name'];
                if (! is_null($entry['price']) && $entry['price'] !== '') {
                    $line .= ' | Precio: $' . number_format((float) $entry['price'], 2, ',', '.');
                }
                if (isset($entry['detail'])) {
                    $line .= ' | ' . $entry['detail'];
                }
                $lines[] = $line;
            } else {
                $lines[] = self::format_line($entry);
                if (is_null($entry['stock']) || $entry['stock'] === '' || ! is_numeric($entry['stock'])) {
                    $combo_without_stock = true;
                }
            }
        }

        if ($total === 1) {
            // Un combo solo: la regla de hoy.
            $rule = self::RULE_ONE;
        } elseif ($found['is_list']) {
            $rule = self::RULE_ON_LIST;
        } else {
            $rule = self::RULE_ON_SEVERAL;
        }

        $block = self::HEADER . "\n" . implode("\n", $lines) . "\n" . $rule;
        if ($combo_without_stock) {
            $block .= "\n" . self::RULE_NO_STOCK;
        }
        if ($found['cut']) {
            $block .= "\n" . self::RULE_MORE;
        }
        if ($mode === 'strict') {
            $block .= "\n" . self::RULE_STRICT;
        }

        return $block;
    }

    /**
     * Línea de una promo o combo: sin código de barras ni link; precio y stock sólo si hay dato.
     *
     * @param array $entry type, name, price, stock.
     *
     * @return string
     */
    protected static function format_line(array $entry): string
    {
        $line = '- ' . ($entry['type'] === 'promo' ? 'Promo' : 'Combo') . ': ' . $entry['name'];

        if (! is_null($entry['price']) && $entry['price'] !== '') {
            $line .= ' | Precio: $' . number_format((float) $entry['price'], 2, ',', '.');
        }

        if (! is_null($entry['stock']) && $entry['stock'] !== '' && is_numeric($entry['stock'])) {
            $stock = (float) $entry['stock'];
            $line .= ' | Stock: ' . (floor($stock) == $stock ? (string) (int) $stock : (string) $stock);
        }

        // J9: lo que trae una promo cuyo nombre se repite entre las que van al modelo.
        if (isset($entry['detail'])) {
            $line .= ' | ' . $entry['detail'];
        }

        return $line;
    }

    /**
     * J9 (asistente-diario-20261209). A las promos cuyo nombre se repite entre las entradas les suma `detail`: «Trae: 2× Malbec A, 1×
     * Cabernet B» (las unidades por promo de cada artículo; si no están cargadas, el total del artículo dividido por el stock de la
     * promo) y su descripción cortada. Las demás entradas, y todas si ningún nombre se repite, quedan IGUALES.
     *
     * @param array $entries Entradas de `matching()` (type, id, name, price, stock).
     *
     * @return array Las mismas entradas, con `detail` en las promos homónimas.
     */
    protected static function with_same_name_detail(array $entries): array
    {
        // Cuántas promos hay por nombre normalizado (sin mayúsculas ni espacios de más).
        $by_name = [];
        foreach ($entries as $entry) {
            if ($entry['type'] !== 'promo') {
                continue;
            }
            $key = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $entry['name'])), 'UTF-8');
            $by_name[$key] = isset($by_name[$key]) ? $by_name[$key] + 1 : 1;
        }

        foreach ($entries as $index => $entry) {
            if ($entry['type'] !== 'promo' || ! isset($entry['id'])) {
                continue;
            }
            $key = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $entry['name'])), 'UTF-8');
            if ($by_name[$key] < 2) {
                continue;
            }

            $promo = PromocionVinoteca::find($entry['id']);
            if (is_null($promo)) {
                continue;
            }

            $parts = [];
            foreach ($promo->articles as $article) {
                $units = $article->pivot->unidades_por_promo;
                if (is_null($units) || (float) $units <= 0) {
                    // Sin las unidades por promo: el total que se descontó del artículo, repartido entre las promos armadas.
                    $units = (float) $promo->stock > 0 ? (float) $article->pivot->amount / (float) $promo->stock : (float) $article->pivot->amount;
                }
                $units = (float) $units;
                $parts[] = (floor($units) == $units ? (string) (int) $units : rtrim(rtrim(number_format($units, 2, ',', ''), '0'), ',')) . '× ' . $article->name;
            }

            $detail = count($parts) ? 'Trae: ' . implode(', ', $parts) : 'Trae: sin detalle cargado';

            $description = trim((string) preg_replace('/\s+/u', ' ', (string) $promo->description));
            if ($description !== '') {
                $detail .= ' | ' . mb_substr($description, 0, self::SAME_NAME_DESCRIPTION_LENGTH, 'UTF-8');
            }

            $entries[$index]['detail'] = $detail;
        }

        return $entries;
    }
}
