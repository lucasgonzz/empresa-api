<?php

namespace App\Http\Controllers\Helpers;

use App\Models\Article;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Catálogo de UN turno del agente de WhatsApp (misión ft-agente-fotos-alternativas-t172, ticket 172).
 *
 * 🔴 POR QUÉ EXISTE. El agente armaba el catálogo de cada turno SÓLO con la búsqueda de los mensajes sin
 * responder, y resolvía la foto SÓLO por `bar_code` (nullable). Así «¿me pasás la foto?» llegaba sin las
 * cajas de las que se venía hablando, y un artículo sin código de barras nunca podía mandar foto. Este
 * helper concentra lo que hace falta para arreglarlo, fuera del service de 1.900 líneas:
 *
 *  - un solo criterio de «tiene foto» (`photo_urls_by_article_id`), que usan el catálogo (flag
 *    `Foto: sí|no`) y el job (la URL a adjuntar);
 *  - la memoria del catálogo entre turnos (`previous_catalog_article_ids` + `carried_articles`);
 *  - la resolución de las marcas `[FOTO:...]` contra el catálogo del turno, nunca contra toda la base
 *    (`resolve_photo_article_ids`): una Ref de otro dueño no resuelve porque no está en su catálogo.
 */
class WhatsappTurnCatalogHelper
{
    /** Tope de artículos que se recuerdan de un turno al siguiente (y de líneas del catálogo en total). */
    const CARRIED_MAX = 16;

    /** Máximo de fotos que puede mandar una respuesta. */
    const PHOTOS_MAX = 4;

    /**
     * Línea que abre el bloque de productos arrastrados del turno anterior.
     * Texto exacto fijado por los tests de la misión.
     */
    const CARRIED_HEADER = '[Nota interna del sistema, el cliente no la ve] Productos de los que ya se venía hablando en esta conversación:';

    /** Tope de productos ya ofrecidos (con y sin stock) que entran a un turno: CARRIED_MAX − RAG_LIMIT (16 − 8). */
    const AGREED_MAX = 8;

    /**
     * Línea que abre el bloque de productos ya ofrecidos al cliente en la conversación (misión
     * agente-cierre-referencial-articulos-acordados). Texto exacto fijado por los tests de la misión.
     */
    const AGREED_HEADER = '[Nota interna del sistema, el cliente no la ve] Productos que ya se le ofrecieron al cliente en esta conversación, el más reciente primero. Si el cliente se refiere a ellos sin nombrarlos (por ejemplo «los dos», «ese», «1 de cada uno» o «anotame»), son estos: si de varios parecidos eligió uno, usá el que eligió y no otro.';

    /**
     * Línea que abre el bloque de productos de la conversación que están sin stock.
     * Texto exacto fijado por los tests de la misión.
     */
    const SOLD_OUT_HEADER = '[Nota interna del sistema, el cliente no la ve] Productos de esta conversación que están SIN STOCK: no los ofrezcas ni los sumes a un pedido, aunque el cliente diga «los dos», «ese» o «1 de cada uno»; si los pide, decile que no hay stock y ofrecele los que sí tienen.';

    /** Sufijo de la línea de un producto sin stock en la sección SOLD_OUT_HEADER. */
    const SOLD_OUT_SUFFIX = ' | AGOTADO';

    /**
     * URL pública de la foto de cada artículo del dueño que tiene una usable.
     *
     * Elige la imagen como `ArticleHelper::primera_imagen_publica` (la marcada `first`, si no la primera) y
     * la normaliza con `ApiUrlHelper::url_publica_de_imagen`. Un artículo sin imagen, con la URL vacía o
     * con una que no se puede armar NO aparece en el resultado: «tiene foto» es exactamente «aparece acá».
     * Acotado al dueño: un id de otro negocio nunca devuelve nada.
     *
     * @param array<int,int|string> $article_ids Ids de artículos.
     * @param int                   $owner_id    Dueño del catálogo (`articles.user_id`).
     * @return array<int,string>                 id => URL absoluta.
     */
    public static function photo_urls_by_article_id(array $article_ids, int $owner_id): array
    {
        // Ids enteros, sin repetidos y sin ceros: lo único que puede viajar a la query.
        $ids = array_values(array_unique(array_filter(array_map('intval', $article_ids))));

        if (empty($ids)) {
            return [];
        }

        // URLs encontradas, por id de artículo.
        $urls = [];

        $articles = Article::where('user_id', $owner_id)
            ->whereIn('id', $ids)
            ->with('images')
            ->get(['id', 'user_id']);

        foreach ($articles as $article) {
            $url = ArticleHelper::primera_imagen_publica($article);

            if (! is_null($url) && trim((string) $url) !== '') {
                $urls[(int) $article->id] = (string) $url;
            }
        }

        return $urls;
    }

    /**
     * El pie de cada foto de artículo: «NOMBRE — $ precio» (misión asistente-diario-20261205, unidad U5, problema F4).
     *
     * Cuando una respuesta del agente sale con 2 a 4 fotos, cada una lleva su pie para que el cliente sepa cuál es cuál
     * y a cuánto está («este cuál es?»). Usa la MISMA URL que `photo_urls_by_article_id()` y el precio con el formato
     * del catálogo del agente (`number_format(…, 2, ',', '.')`). Un artículo sin precio (null o 0) lleva sólo el nombre;
     * uno sin foto usable no aparece. Acotado al dueño: un id de otro negocio nunca devuelve nada.
     *
     * @param array<int,int|string> $article_ids Ids de artículos (los que el modelo vio en el turno).
     * @param int                   $owner_id    Dueño del catálogo (`articles.user_id`).
     * @return array<string,string>              URL de la foto => pie. Si dos artículos comparten URL, gana el primero.
     */
    public static function photo_captions_by_url(array $article_ids, int $owner_id): array
    {
        // Ids enteros, sin repetidos y sin ceros: lo único que puede viajar a la query.
        $ids = array_values(array_unique(array_filter(array_map('intval', $article_ids))));

        if (empty($ids)) {
            return [];
        }

        // Pies encontrados, por URL de foto.
        $captions = [];

        $articles = Article::where('user_id', $owner_id)
            ->whereIn('id', $ids)
            ->with('images')
            ->get(['id', 'user_id', 'name', 'final_price']);

        foreach ($articles as $article) {
            $url = ArticleHelper::primera_imagen_publica($article);

            if (is_null($url) || trim((string) $url) === '' || isset($captions[(string) $url])) {
                continue;
            }

            $caption = trim((string) $article->name);

            // Sin precio (null o 0) el pie es sólo el nombre.
            if (! is_null($article->final_price) && (float) $article->final_price != 0.0) {
                $caption .= ' — $ ' . number_format((float) $article->final_price, 2, ',', '.');
            }

            $captions[(string) $url] = $caption;
        }

        return $captions;
    }

    /**
     * Ids de los artículos que el modelo vio en la respuesta MÁS RECIENTE del agente que los registró.
     *
     * Se mira el historial que ya leyó el service (los últimos 20 sin los borradores): si un operador
     * escribió a mano después, igual se recuerda lo del último mensaje del agente (se prefiere recordar
     * de más que olvidar; el encabezado del catálogo ya manda usar sólo lo que sirve).
     *
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history_messages Historial en orden cronológico.
     * @return array<int,int> Ids, sin repetidos, como mucho `CARRIED_MAX`.
     */
    public static function previous_catalog_article_ids($history_messages): array
    {
        // Del más nuevo al más viejo: la primera salida con ids es la que vale.
        foreach ($history_messages->reverse() as $message) {
            if ($message->direction !== 'out') {
                continue;
            }

            $ids = array_values(array_unique(array_filter(array_map('intval', (array) $message->ai_catalog_article_ids))));

            if (! empty($ids)) {
                return array_slice($ids, 0, self::CARRIED_MAX);
            }
        }

        return [];
    }

    /**
     * Lee los artículos arrastrados del turno anterior, con las mismas columnas que trae la búsqueda.
     *
     * Sólo los activos, sin borrar y del dueño, y sin los que ya están en el catálogo actual. Se devuelven
     * en el orden en que se recordaban.
     *
     * @param array<int,int> $ids             Ids recordados, en orden.
     * @param array<int,int> $already_present Ids que el catálogo del turno ya trae (no se repiten).
     * @param int            $owner_id        Dueño del catálogo.
     * @return array<int,object>              Filas stdClass (id, name, final_price, stock, bar_code, slug, online).
     */
    public static function carried_articles(array $ids, array $already_present, int $owner_id): array
    {
        $pending = array_values(array_diff($ids, $already_present));

        if (empty($pending)) {
            return [];
        }

        $rows = DB::table('articles')
            ->select('id', 'name', 'final_price', 'stock', 'bar_code', 'slug', 'online')
            ->where('user_id', $owner_id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->whereIn('id', $pending)
            ->get();

        // Filas por id, para devolverlas en el orden recordado.
        $by_id = [];
        foreach ($rows as $row) {
            $by_id[(int) $row->id] = $row;
        }

        $ordered = [];
        foreach ($pending as $id) {
            if (isset($by_id[$id])) {
                $ordered[] = $by_id[$id];
            }
        }

        return $ordered;
    }

    /**
     * Productos que YA SE LE OFRECIERON al cliente en la conversación (misión
     * agente-cierre-referencial-articulos-acordados).
     *
     * Candidatos: la unión de `ai_catalog_article_ids` de todos los mensajes salientes del historial. Un
     * candidato cuenta como «ofrecido» sólo si el texto de algún saliente lo nombra o lo cotiza
     * (`mentions_article`): el catálogo de un turno trae 8 productos de búsqueda que el agente quizá ni
     * nombró, y esos no son «acordados». Orden: por el saliente más reciente que lo menciona; dentro del
     * mismo saliente, por la posición de la primera mención (empate: id). Sin repetidos y como mucho
     * `AGREED_MAX`. Sólo activos, sin borrar y del dueño (mismo criterio que `carried_articles`).
     *
     * @param \Illuminate\Support\Collection<int, WhatsappChatMessage> $history_messages Historial en orden cronológico.
     * @param int                                                      $owner_id         Dueño del catálogo.
     * @return array<int,object> Filas stdClass (id, name, final_price, stock, bar_code, slug, online).
     */
    public static function agreed_articles($history_messages, int $owner_id): array
    {
        // Salientes del más nuevo al más viejo, y unión de ids candidatos de todos ellos.
        $outgoing      = [];
        $candidate_ids = [];

        foreach ($history_messages->reverse() as $message) {
            if ($message->direction !== 'out') {
                continue;
            }

            $outgoing[] = $message;

            foreach ((array) $message->ai_catalog_article_ids as $candidate_id) {
                $candidate_id = (int) $candidate_id;
                if ($candidate_id > 0) {
                    $candidate_ids[$candidate_id] = $candidate_id;
                }
            }
        }

        // Sin salientes con ids no hay nada que recuperar (y no se hace ninguna query).
        if (empty($candidate_ids)) {
            return [];
        }

        $rows = DB::table('articles')
            ->select('id', 'name', 'final_price', 'stock', 'bar_code', 'slug', 'online')
            ->where('user_id', $owner_id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->whereIn('id', array_values($candidate_ids))
            ->get();

        // Filas candidatas por id.
        $by_id = [];
        foreach ($rows as $row) {
            $by_id[(int) $row->id] = $row;
        }

        // Ids ya ubicados (para no repetir) y resultado en orden.
        $placed = [];
        $result = [];

        foreach ($outgoing as $message) {
            // Candidatos que este saliente menciona y todavía no se ubicaron: id => posición de la primera mención.
            $mentioned = [];
            $body      = (string) $message->body;

            foreach ($by_id as $id => $row) {
                if (isset($placed[$id])) {
                    continue;
                }

                $position = self::mention_position($body, $row);
                if (! is_null($position)) {
                    $mentioned[$id] = $position;
                }
            }

            // Por posición en el texto; empate, por id.
            uksort($mentioned, function ($id_a, $id_b) use ($mentioned) {
                if ($mentioned[$id_a] !== $mentioned[$id_b]) {
                    return $mentioned[$id_a] <=> $mentioned[$id_b];
                }

                return $id_a <=> $id_b;
            });

            foreach ($mentioned as $id => $position) {
                $placed[$id] = true;
                $result[]    = $by_id[$id];

                if (count($result) >= self::AGREED_MAX) {
                    return $result;
                }
            }
        }

        return $result;
    }

    /**
     * ¿El texto nombra o cotiza el artículo?
     *
     * Verdadero si trae (a) el precio con `$` delante en el formato del catálogo, o (b) el nombre completo
     * normalizado (si tiene 8 caracteres o más). Ver `mention_position` para el detalle.
     *
     * @param string       $body    Texto de un mensaje del agente.
     * @param array|object $article Artículo con `name` y `final_price`.
     * @return bool
     */
    public static function mentions_article(string $body, $article): bool
    {
        return ! is_null(self::mention_position($body, $article));
    }

    /**
     * Posición (en caracteres) de la primera mención del artículo en el texto, o null si no se lo menciona.
     *
     * (a) Precio: `$` + opcional espacio + el número como lo escribe el catálogo (`number_format(…, 2, ',', '.')`)
     *     sin dígito pegado después; si los decimales son `,00` también vale sin decimales (`$61.000`), siempre que
     *     no siga `,50` ni otro dígito. Precio null o 0: no se busca por precio.
     * (b) Nombre: minúsculas, sin tildes, todo lo no alfanumérico como espacio, espacios colapsados; tiene que
     *     aparecer entre bordes de palabra en el texto normalizado igual, y sólo si mide 8 o más caracteres.
     *
     * @param string       $body    Texto de un mensaje del agente.
     * @param array|object $article Artículo con `name` y `final_price`.
     * @return int|null
     */
    protected static function mention_position(string $body, $article)
    {
        // Mejor posición encontrada (la menor) entre los dos criterios.
        $best = null;

        $price = is_array($article) ? (isset($article['final_price']) ? $article['final_price'] : null) : (isset($article->final_price) ? $article->final_price : null);
        $name  = is_array($article) ? (isset($article['name']) ? $article['name'] : '') : (isset($article->name) ? $article->name : '');

        // (a) Por precio.
        if (! is_null($price) && $price !== '' && (float) $price != 0.0) {
            $formatted = number_format((float) $price, 2, ',', '.');
            $patterns  = ['/\$\s?' . preg_quote($formatted, '/') . '(?!\d)/u'];

            // Con decimales ,00 también se acepta escrito sin decimales («$61.000»).
            if (substr($formatted, -3) === ',00') {
                $patterns[] = '/\$\s?' . preg_quote(substr($formatted, 0, -3), '/') . '(?![\d.,]\d)/u';
            }

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $body, $matches, PREG_OFFSET_CAPTURE)) {
                    $position = (int) $matches[0][1];
                    $best     = is_null($best) ? $position : min($best, $position);
                }
            }
        }

        // (b) Por nombre completo normalizado (en el texto normalizado; la posición sirve sólo para ordenar).
        $normalized_name = self::normalize_text((string) $name);
        if (strlen($normalized_name) >= 8) {
            $found = strpos(' ' . self::normalize_text($body) . ' ', ' ' . $normalized_name . ' ');
            if ($found !== false) {
                $best = is_null($best) ? (int) $found : min($best, (int) $found);
            }
        }

        return $best;
    }

    /**
     * Normaliza un texto para comparar nombres: minúsculas, sin tildes, lo no alfanumérico como espacio y
     * espacios colapsados.
     *
     * @param string $text Texto libre.
     * @return string
     */
    protected static function normalize_text(string $text): string
    {
        $ascii = strtolower(Str::ascii($text));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));
    }

    /**
     * Separa los artículos en [con stock o sin dato de stock, sin stock], conservando el orden.
     *
     * Sin stock = `stock` no null, no vacío y menor o igual a cero. Stock null o '' = sin dato = disponible
     * (igual que la búsqueda de hoy).
     *
     * @param array<int,array|object> $rows Artículos con `stock`.
     * @return array{0: array<int,array|object>, 1: array<int,array|object>}
     */
    public static function split_sold_out(array $rows): array
    {
        // Disponibles (o sin dato) y agotados, en el orden recibido.
        $available = [];
        $sold_out  = [];

        foreach ($rows as $row) {
            $stock = is_array($row) ? (isset($row['stock']) ? $row['stock'] : null) : (isset($row->stock) ? $row->stock : null);

            if (! is_null($stock) && $stock !== '' && (float) $stock <= 0) {
                $sold_out[] = $row;
            } else {
                $available[] = $row;
            }
        }

        return [$available, $sold_out];
    }

    /**
     * Resuelve los códigos de las marcas `[FOTO:...]` a ids de artículos DEL CATÁLOGO DEL TURNO.
     *
     * Cada código es `art<ID>` (sin distinguir mayúsculas; el id tiene que estar en el catálogo) o, si no,
     * un `bar_code` igual al de algún artículo del catálogo. Sin repetidos, en orden de escritura y como
     * mucho `PHOTOS_MAX`. Lo que no está en el catálogo del turno (inventado, de otro dueño) se descarta.
     *
     * @param array<int,string>      $codes    Códigos tal como los escribió el modelo.
     * @param array<int,array|object> $articles Artículos que vio el modelo en el turno.
     * @return array<int,int>
     */
    public static function resolve_photo_article_ids(array $codes, array $articles): array
    {
        // Ids del catálogo y mapa bar_code => id (el primero gana si se repite).
        $catalog_ids  = [];
        $by_bar_code  = [];

        foreach ($articles as $article) {
            $id       = (int) (is_array($article) ? (isset($article['id']) ? $article['id'] : 0) : (isset($article->id) ? $article->id : 0));
            $bar_code = trim((string) (is_array($article) ? (isset($article['bar_code']) ? $article['bar_code'] : '') : (isset($article->bar_code) ? $article->bar_code : '')));

            if ($id <= 0) {
                continue;
            }

            $catalog_ids[$id] = true;

            if ($bar_code !== '' && ! isset($by_bar_code[$bar_code])) {
                $by_bar_code[$bar_code] = $id;
            }
        }

        $resolved = [];

        foreach ($codes as $code) {
            $code = trim((string) $code);
            $id   = null;

            if (preg_match('/^art(\d+)$/i', $code, $matches) && isset($catalog_ids[(int) $matches[1]])) {
                $id = (int) $matches[1];
            } elseif (isset($by_bar_code[$code])) {
                $id = $by_bar_code[$code];
            }

            if (! is_null($id) && ! in_array($id, $resolved, true)) {
                $resolved[] = $id;
            }

            if (count($resolved) >= self::PHOTOS_MAX) {
                break;
            }
        }

        return $resolved;
    }

    /**
     * Nota del turno cuando el pedido es de varios productos y las líneas del catálogo llevan su rubro (misión asistente-diario-20261217, B6).
     */
    const RUBRO_NOTE = '[Nota interna del sistema, el cliente no la ve] Pidió varios productos y cada línea del catálogo dice su «Rubro». Los productos de un mismo pedido suelen ser del mismo trabajo: si para alguno sólo hay artículos de otro rubro, no se los ofrezcas como si fueran lo que pidió; preguntale si es eso, o buscalo con [BUSCAR:<producto>].';

    /**
     * El sufijo « | Rubro: <categoría>» de cada artículo del catálogo que tiene categoría (una consulta acotada al dueño). Sin categoría, sin sufijo.
     *
     * Sólo se pide para un pedido de VARIOS productos (misión asistente-diario-20261217, B6, W14): el modelo no tenía con qué ver que el «enchufe macho» que se le
     * ofrecía era de plomería y el resto del pedido, de electricidad.
     *
     * @param  array  $articles  Los artículos del catálogo del turno (stdClass o array con id).
     * @param  int  $owner_id  Dueño del catálogo.
     * @return array<int,string>  id del artículo => sufijo.
     */
    public static function category_suffixes(array $articles, int $owner_id): array
    {
        $ids = [];
        foreach ($articles as $article) {
            $id = (int) (is_array($article) ? (isset($article['id']) ? $article['id'] : 0) : (isset($article->id) ? $article->id : 0));
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        if (empty($ids)) {
            return [];
        }

        $rows = DB::table('articles as a')
            ->join('categories as c', function ($join) {
                $join->on('c.id', '=', 'a.category_id')->on('c.user_id', '=', 'a.user_id');
            })
            ->whereNull('c.deleted_at')
            ->where('a.user_id', $owner_id)
            ->whereIn('a.id', array_values($ids))
            ->get(['a.id', 'c.name']);

        $suffixes = [];
        foreach ($rows as $row) {
            if (trim((string) $row->name) !== '') {
                $suffixes[(int) $row->id] = ' | Rubro: ' . trim((string) $row->name);
            }
        }

        return $suffixes;
    }
}
