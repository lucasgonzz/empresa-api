<?php

namespace App\Http\Controllers\Helpers;

/**
 * Utilidades para las descripciones HTML de los artículos (Categoría, Tienda online y Mercado Libre).
 *
 * Misión descripcion-articulo-por-canal (10/12/2026). Concentra tres cosas que comparten todos los
 * escritores y lectores de las descripciones:
 *
 *  1. Sanear el HTML que llega del editor enriquecido (HTMLPurifier, ya instalado como dependencia de
 *     producción en composer.lock y composer.vps.lock; no se agrega ningún paquete).
 *  2. Convertir HTML a texto plano (buscador interno y Mercado Libre).
 *  3. Convertir texto plano a HTML (valores legados que llegan sin formato).
 *
 * Todo es estático y sin estado de base de datos: se puede usar desde controladores, observers, el
 * comando de unificación y los servicios de canal.
 */
class DescriptionHtmlHelper
{
    /**
     * Elementos que admite el editor enriquecido (vue2-editor / Quill) más tablas simples, que pueden
     * venir de contenido pegado o de filas anteriores. No hay `script`, `iframe`, `style` ni formularios.
     *
     * @var array<int, string>
     */
    const ALLOWED_ELEMENTS = [
        'p', 'br', 'div', 'span', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'sub', 'sup',
        'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'hr',
        'a', 'img',
        'table', 'thead', 'tbody', 'tr', 'td', 'th',
    ];

    /**
     * Atributos admitidos por elemento (`*` aplica a todos). `style` queda filtrado por
     * ALLOWED_CSS_PROPERTIES y `class` por ALLOWED_CLASSES.
     *
     * @var array<int, string>
     */
    const ALLOWED_ATTRIBUTES = [
        '*.style', '*.class',
        'a.href', 'a.target', 'a.rel', 'a.title',
        'img.src', 'img.alt', 'img.title', 'img.width', 'img.height',
        'td.colspan', 'td.rowspan', 'th.colspan', 'th.rowspan',
    ];

    /**
     * Propiedades CSS que genera el editor: alineación, colores, fondos, tamaños, énfasis y sangría.
     *
     * @var array<int, string>
     */
    const ALLOWED_CSS_PROPERTIES = [
        'text-align', 'color', 'background-color', 'font-size', 'font-weight', 'font-style',
        'font-family', 'text-decoration', 'line-height', 'margin-left', 'padding-left',
        'width', 'height', 'max-width',
    ];

    /**
     * Clases admitidas: las `ql-*` que emite Quill (alineación, tamaño, fuente, sangría, dirección,
     * bloque de código) y las dos marcas de sección con las que la unificación proyecta las filas
     * de la tabla `descriptions` (título y contenido), para que tienda pueda darles el estilo de antes.
     *
     * @var array<int, string>
     */
    const ALLOWED_CLASSES = [
        'ql-align-center', 'ql-align-right', 'ql-align-justify',
        'ql-size-small', 'ql-size-large', 'ql-size-huge',
        'ql-font-serif', 'ql-font-monospace',
        'ql-indent-1', 'ql-indent-2', 'ql-indent-3', 'ql-indent-4',
        'ql-indent-5', 'ql-indent-6', 'ql-indent-7', 'ql-indent-8',
        'ql-direction-rtl', 'ql-syntax',
        self::SECTION_TITLE_CLASS, self::SECTION_CONTENT_CLASS,
    ];

    /** Clase del título de una sección proyectada desde una fila de `descriptions`. */
    const SECTION_TITLE_CLASS = 'description-title';

    /** Clase del bloque de contenido de una sección proyectada desde una fila de `descriptions`. */
    const SECTION_CONTENT_CLASS = 'description-content';

    /**
     * Instancia compartida de HTMLPurifier (armarla es lo más caro del saneado).
     *
     * @var \HTMLPurifier|null
     */
    protected static $purifier = null;

    /**
     * Devuelve el HTMLPurifier configurado de forma restringida (se arma una sola vez por proceso).
     *
     * La caché de definiciones va en storage/framework/cache/htmlpurifier; si no se puede crear o
     * escribir, se desactiva (más lento pero igual de seguro).
     *
     * @return \HTMLPurifier
     */
    protected static function purifier()
    {
        if (static::$purifier !== null) {
            return static::$purifier;
        }

        $config = \HTMLPurifier_Config::createDefault();
        $config->set('Core.Encoding', 'UTF-8');
        $config->set('HTML.AllowedElements', self::ALLOWED_ELEMENTS);
        $config->set('HTML.AllowedAttributes', self::ALLOWED_ATTRIBUTES);
        $config->set('CSS.AllowedProperties', self::ALLOWED_CSS_PROPERTIES);
        $config->set('Attr.AllowedClasses', self::ALLOWED_CLASSES);
        $config->set('Attr.AllowedFrameTargets', ['_blank']);
        $config->set('HTML.TargetNoopener', true);
        $config->set('HTML.TargetNoreferrer', true);
        // `data:` sólo lo acepta HTMLPurifier para imágenes jpeg/png/gif (las que pega el editor).
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true, 'data' => true]);

        $cache_path = storage_path('framework/cache/htmlpurifier');
        if ((is_dir($cache_path) || @mkdir($cache_path, 0775, true)) && is_writable($cache_path)) {
            $config->set('Cache.SerializerPath', $cache_path);
        } else {
            $config->set('Cache.DefinitionImpl', null);
        }

        static::$purifier = new \HTMLPurifier($config);

        return static::$purifier;
    }

    /**
     * Sanea el HTML de una descripción.
     *
     * @param mixed $html HTML crudo (puede ser null o no string).
     * @return string|null HTML seguro, o null si lo que queda no tiene texto visible ni imágenes.
     */
    public static function sanitize($html)
    {
        $html = trim((string) $html);

        if ($html === '') {
            return null;
        }

        $limpio = trim(static::purifier()->purify($html));

        return static::is_blank($limpio) ? null : $limpio;
    }

    /**
     * Indica si un HTML no muestra nada: sin texto visible y sin imágenes. `<p><br></p>` (lo que deja
     * el editor al vaciarlo) cuenta como vacío; una imagen sola, no.
     *
     * @param string|null $html
     * @return bool
     */
    public static function is_blank($html)
    {
        $html = (string) $html;

        if (preg_match('/<img\b/i', $html)) {
            return false;
        }

        $texto = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // El espacio duro (U+00A0) que mete el editor tampoco es texto.
        $texto = str_replace("\xC2\xA0", ' ', $texto);

        return trim($texto) === '';
    }

    /**
     * Convierte HTML a texto plano: cada bloque (párrafo, título, ítem, salto) termina en salto de
     * línea, se sacan las etiquetas y se decodifican las entidades. Máximo un renglón en blanco seguido.
     *
     * @param string|null $html
     * @return string
     */
    public static function to_plain_text($html)
    {
        $html = (string) $html;

        // Se descartan los bloques cuyo contenido nunca es texto visible.
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);
        // Cortes de línea antes de sacar las etiquetas.
        $html = preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = preg_replace('#</(p|div|h[1-6]|li|tr|blockquote|pre|ul|ol|table)\s*>#i', "\n", $html);

        $texto = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = str_replace("\xC2\xA0", ' ', $texto);
        $texto = str_replace(["\r\n", "\r"], "\n", $texto);
        // Espacios al final de cada renglón y renglones en blanco repetidos.
        $texto = preg_replace('/[ \t]+\n/', "\n", $texto);
        $texto = preg_replace("/\n{3,}/", "\n\n", $texto);

        return trim($texto);
    }

    /**
     * Texto que usa el buscador interno (`articles.descripcion`): el visible de Categoría, sin
     * etiquetas y sin los caracteres `<` y `>` (el buscador no los necesita y no tienen que quedar
     * como si fueran marcado).
     *
     * @param string|null $html HTML de Categoría ya saneado.
     * @return string|null null si no hay texto.
     */
    public static function to_search_text($html)
    {
        $texto = static::to_plain_text($html);
        $texto = trim(preg_replace('/[ \t]{2,}/', ' ', str_replace(['<', '>'], ' ', $texto)));

        return $texto === '' ? null : $texto;
    }

    /**
     * Convierte texto plano en HTML seguro: escapa todo, los renglones en blanco separan párrafos y
     * los saltos simples pasan a `<br>`.
     *
     * @param string|null $texto
     * @return string|null null si el texto está vacío.
     */
    public static function from_plain_text($texto)
    {
        $texto = trim(str_replace(["\r\n", "\r"], "\n", (string) $texto));

        if ($texto === '') {
            return null;
        }

        $parrafos = [];
        foreach (preg_split("/\n{2,}/", $texto) as $parrafo) {
            $parrafos[] = '<p>'.nl2br(e($parrafo), false).'</p>';
        }

        return implode('', $parrafos);
    }

    /**
     * Indica si un texto guardado en una fila de `descriptions` ya es HTML (tiene alguna etiqueta) o
     * es texto plano del ABM anterior.
     *
     * @param string|null $contenido
     * @return bool
     */
    public static function looks_like_html($contenido)
    {
        return (bool) preg_match('/<\/?[a-z][a-z0-9]*(\s[^>]*)?\/?>/i', (string) $contenido);
    }
}
