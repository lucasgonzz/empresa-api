<?php

namespace App\Http\Controllers\Pdf;

use App\Http\Controllers\CommonLaravel\Helpers\PdfHelper;
use App\Http\Controllers\Helpers\ArticleTablePdfPriceTypeHelper;
use App\Http\Controllers\Helpers\CatalogHeaderLayoutHelper;
use App\Http\Controllers\Helpers\GeneralHelper as AppGeneralHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\PdfNegritaHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\PdfColumnProfile;
use App\Services\PdfColumnService;
use fpdf;
use Illuminate\Support\Facades\Log;

/** require_once y no require: con un require pelado, cargar este archivo en un proceso donde FPDF ya está declarada (los tests) muere con 'Cannot declare class FPDF'. */
require_once __DIR__.'/../CommonLaravel/fpdf/fpdf.php';

/**
 * PDF tabular de artículos con diseño tipo catálogo moderno.
 *
 * Características visuales:
 *  - Encabezado opcional diseñado por el usuario (catalog_header_layout del perfil): logo del
 *    negocio, nombre del negocio y renglones de datos en dos columnas, en todas las hojas o solo
 *    en la primera. Sin diseño, el PDF sale exactamente como antes.
 *  - Barra de título gris con esquinas redondeadas y nombre del catálogo.
 *  - Encabezado de columnas con fondo azul oscuro y texto blanco.
 *  - Filas alternadas (azul muy claro / blanco) para facilitar la lectura.
 *  - Separadores sutiles entre filas.
 *  - Pie de página opcional con las observaciones del perfil (sin barra ni número de página).
 *
 * Respeta las columnas y anchos configurados en PdfColumnProfile.
 */
class ArticleTablePdf extends fpdf
{
    // ── Paleta de colores ─────────────────────────────────────────────────────

    /** Fondo de la barra de título del catálogo y pie de página (gris slate suave). */
    const COLOR_TITLE_BAR   = [90, 98, 110];

    /** Borde exterior de bloques redondeados (gris claro). */
    const COLOR_TABLE_BORDER = [148, 163, 184];

    /** Radio de esquinas redondeadas en mm. */
    const BORDER_RADIUS     = 2.5;

    /** Margen inferior de la hoja en mm (A4 = 297 mm de alto). */
    const BOTTOM_MARGIN_MM = 5;

    /** Alto reservado para el texto de observaciones del pie, en mm. */
    const FOOTER_TEXT_HEIGHT_MM = 10;

    /** Fondo del encabezado de columnas de la tabla (azul intenso). */
    const COLOR_HEADER_BG   = [30, 58, 138];

    /** Texto del encabezado de columnas y del pie de página (blanco). */
    const COLOR_HEADER_TEXT = [255, 255, 255];

    /** Fondo de filas impares (azul muy claro). */
    const COLOR_ROW_ODD     = [239, 246, 255];

    /** Fondo de filas pares (blanco puro). */
    const COLOR_ROW_EVEN    = [255, 255, 255];

    /** Color de las líneas separadoras entre filas (gris azulado suave). */
    const COLOR_ROW_BORDER  = [203, 213, 225];

    /** Color del texto de datos de la tabla (azul casi negro). */
    const COLOR_TEXT_DARK   = [15, 23, 42];

    // ── Constructor ───────────────────────────────────────────────────────────

    /**
     * Inicializa el PDF, configura propiedades de diseño y genera el output.
     *
     * @param \App\Models\PdfColumnProfile              $pdf_column_profile  Plantilla de columnas activa.
     * @param \Illuminate\Support\Collection|array      $articles            Artículos a listar.
     * @param bool                                       $emitir              true (siempre, en producción) manda
     *                                                                        el PDF al navegador y termina el
     *                                                                        script (`Output(); exit;`). false deja
     *                                                                        el documento armado y vuelve, para que
     *                                                                        un test pueda leer el binario con
     *                                                                        Output('S'): solo existe para eso.
     */
    public function __construct(PdfColumnProfile $pdf_column_profile, $articles, $emitir = true)
    {
        /** Perfil de columnas activo que determina qué campos se muestran y en qué orden. */
        $this->pdf_column_profile = $pdf_column_profile;

        /** Colección de artículos a imprimir. */
        $this->articles = $articles;

        /**
         * Lista de precios opcional (`?price_type_id=`) para columna precio final del pivot.
         * Misma convención que ArticleOfferSheetPdf y ArticleTicketPdf.
         */
        $this->price_type_id = request()->query('price_type_id');

        /** Usuario autenticado para reglas de listas de precio al resolver columnas. */
        $this->user = UserHelper::getFullModel();

        /**
         * Lista fija del diseño (misión pdf-articulos-listas-cc): null = diseño sin lista, el PDF
         * sale como siempre. Con lista fija manda sobre la `?price_type_id=` de la URL y la columna
         * de precio final imprime solo el precio de esa lista (celda vacía si el artículo no lo tiene).
         */
        $this->fixed_price_type = ArticleTablePdfPriceTypeHelper::fixed_price_type($pdf_column_profile, $this->user, $this->price_type_id);

        if (! is_null($this->fixed_price_type)) {
            $this->price_type_id = $this->fixed_price_type->id;
        }

        /** Texto de observaciones del pie de página (vacío si no se configuró). */
        $this->footer_text = $pdf_column_profile->footer_text ?: '';

        /**
         * Ruta local para FPDF de la imagen de cabecera del perfil (webp → jpg).
         * Se resuelve una sola vez para evitar conversión repetida en cada página.
         */
        $this->header_image_fpdf_path = AppGeneralHelper::pdf_image_path($pdf_column_profile->header_image_url);

        /**
         * Diseño del encabezado del catálogo (logo, nombre y datos del negocio), ya normalizado.
         * Null = perfil sin diseño: no se dibuja nada nuevo y el PDF queda como siempre.
         */
        $this->catalog_header_layout = CatalogHeaderLayoutHelper::normalize($pdf_column_profile->catalog_header_layout);

        /** Ruta local para FPDF del logo del negocio (users.image_url); null si no hay o no se pudo resolver. */
        $this->logo_fpdf_path = null;

        /**
         * Renglones de cada columna ya resueltos contra los datos ACTUALES del negocio.
         * Se resuelven una sola vez acá y no en Header(): Header() corre en cada página.
         */
        $this->catalog_rows = ['izquierda' => [], 'derecha' => []];

        if (! is_null($this->catalog_header_layout)) {
            if ($this->catalog_header_layout['logo']['show'] && ! is_null($this->user)) {
                /** Solo se resuelve (puede implicar bajar y convertir la imagen) si el logo se va a dibujar. */
                $this->logo_fpdf_path = AppGeneralHelper::pdf_image_path($this->user->image_url);
            }

            $catalog_sources = CatalogHeaderLayoutHelper::sources_for_user($this->user);
            $this->catalog_rows = [
                'izquierda' => CatalogHeaderLayoutHelper::resolve_rows($this->catalog_header_layout['izquierda'], $this->user, $catalog_sources),
                'derecha'   => CatalogHeaderLayoutHelper::resolve_rows($this->catalog_header_layout['derecha'], $this->user, $catalog_sources),
            ];
        }

        /** Margen horizontal del PDF en mm (por defecto 5 mm). */
        $this->margin_mm = (int) ($pdf_column_profile->margin_mm ?? 5);

        /**
         * Ancho de hoja del perfil (A4 portrait = 210 mm); fallback 210 si no está definido.
         */
        $this->paper_width_mm = (int) ($pdf_column_profile->paper_width_mm ?? 210);

        /** Posición X de inicio de la tabla (margen izquierdo). */
        $this->start_x = $this->margin_mm;

        /** Posición X final de la tabla (margen derecho). */
        $this->table_right_x = $this->paper_width_mm - $this->margin_mm;

        /**
         * Columnas visibles normalizadas al ancho útil de la tabla.
         * Debe calcularse después de start_x y table_right_x.
         */
        $this->profile_columns = $this->normalize_column_widths($this->get_profile_columns());

        /**
         * Índice de fila global para calcular el color alternado de fondo.
         * Se incrementa en cada fila impresa, incluso al cambiar de página.
         */
        $this->row_index = 0;

        /**
         * Tamaño de letra uniforme (pt) para todos los encabezados de columna (th).
         */
        $this->table_header_font_size = $this->resolve_table_header_font_size(
            $pdf_column_profile->table_header_font_size ?? null
        );

        parent::__construct();
        $this->SetAutoPageBreak(false);

        /** Parámetro de borde para celdas: 0 = sin borde (el diseño usa Rect para fondos). */
        $this->b = 0;

        /** Altura mínima de fila en mm (filas de una sola línea sin imagen). */
        $this->line_height = 4.5;

        /** Altura base del encabezado de columnas en mm. */
        $this->table_header_line_height = 7;

        /** Alias para total de páginas; FPDF lo reemplaza al hacer Output. */
        $this->AliasNbPages('{nb}');

        /** Posición Y superior del bloque de tabla en la página actual (para borde redondeado). */
        $this->page_table_top_y = null;

        /** Posición Y inferior del contenido de tabla en la página actual. */
        $this->page_table_bottom_y = null;

        /** Cantidad de imágenes que se descartaron en este documento (ver log_discarded_images). */
        $this->discarded_images_count = 0;

        /** Si ya se logueó la primera ruta descartada: el detalle se escribe una sola vez por documento. */
        $this->first_discarded_image_logged = false;

        $this->AddPage();
        $this->print_items();
        $this->log_discarded_images();

        if (! $emitir) {
            return;
        }

        $this->Output();
        exit;
    }

    // ── Columnas del perfil ───────────────────────────────────────────────────

    /**
     * Devuelve las columnas visibles del perfil ordenadas por su pivot.order.
     *
     * Lee la relación pdf_column_options si no está cargada en memoria
     * y filtra las que tienen visible=false en el pivot.
     *
     * @return array  Array de maps con keys: label, value_resolver, order, width, wrap_content, font_size, text_align, bold.
     */
    private function get_profile_columns()
    {
        if (! $this->pdf_column_profile->relationLoaded('pdf_column_options')) {
            $this->pdf_column_profile->load('pdf_column_options');
        }

        /** Ids de las columnas cuyo valor va en negrita (perfil.bold_columns); null = ninguna. */
        $bold_ids = PdfNegritaHelper::bold_option_ids($this->pdf_column_profile);

        /** Acumula las columnas habilitadas antes de ordenarlas. */
        $rows = [];

        foreach ($this->pdf_column_profile->pdf_column_options as $option) {
            /** Consideramos visible=true por defecto si el pivot no trae el campo. */
            $visible = isset($option->pivot->visible) ? (bool) $option->pivot->visible : true;
            if (! $visible) {
                continue;
            }

            $rows[] = [
                /** Con lista fija la columna de precio final lleva el nombre de la lista ("Precio Mayorista"). */
                'label'          => ArticleTablePdfPriceTypeHelper::column_label($option->label, $option->value_resolver, $this->fixed_price_type),
                'value_resolver' => $option->value_resolver,
                'order'          => isset($option->pivot->order) ? (int) $option->pivot->order : 0,
                'width'          => isset($option->pivot->width) ? (int) $option->pivot->width : (int) $option->default_width,
                'wrap_content'   => isset($option->pivot->wrap_content) ? (bool) $option->pivot->wrap_content : false,
                'font_size'      => isset($option->pivot->font_size) ? (int) $option->pivot->font_size : null,
                'text_align'     => isset($option->pivot->text_align) ? (string) $option->pivot->text_align : null,
                /** Negrita del valor de esta columna (el encabezado de la tabla ya es negrita). */
                'bold'           => in_array((int) $option->id, $bold_ids, true),
            ];
        }

        usort($rows, function ($a, $b) {
            return $a['order'] <=> $b['order'];
        });

        return $rows;
    }

    /**
     * Ajusta los anchos de columna para que la suma coincida con el ancho útil de la tabla.
     * Escala proporcionalmente y asigna el redondeo restante a la última columna.
     *
     * @param  array  $columns  Columnas del perfil con width en mm.
     * @return array            Mismas columnas con width normalizado.
     */
    private function normalize_column_widths(array $columns)
    {
        if (! count($columns)) {
            return $columns;
        }

        /** Ancho total disponible para la tabla entre márgenes del perfil. */
        $usable_width = $this->table_right_x - $this->start_x;

        /** Suma de anchos configurados en el perfil antes de escalar. */
        $total_width = 0;
        foreach ($columns as $column) {
            $total_width += max(1, (int) $column['width']);
        }

        if ($total_width <= 0 || $total_width === $usable_width) {
            return $columns;
        }

        /** Factor de escala para ocupar todo el ancho útil sin dejar huecos laterales. */
        $scale_factor = $usable_width / $total_width;
        $normalized = [];
        $assigned_width = 0;
        $columns_count = count($columns);

        foreach ($columns as $index => $column) {
            if ($index === $columns_count - 1) {
                /** La última columna absorbe el redondeo para que la suma sea exacta. */
                $width = max(1, $usable_width - $assigned_width);
            } else {
                $width = max(1, (int) round($column['width'] * $scale_factor));
                $assigned_width += $width;
            }

            $normalized[] = array_merge($column, ['width' => $width]);
        }

        return $normalized;
    }

    /**
     * Convierte texto UTF-8 al encoding que FPDF usa para MEDIR: GetStringWidth() y split_lines()
     * cuentan bytes contra la tabla de anchos de la fuente (un byte por carácter en Latin-1) y
     * no decodifican solos.
     *
     * 🔴 NO se le pasa a Cell(): el Cell() del fpdf.php del proyecto hace utf8_decode() solo, y
     * decodificar dos veces convierte cada acento en "?" — medido el 18/9/2026: el pie "precios
     * sujetos a modificación" salía "modificaci?n" en producción. Y el MultiCell() de ese mismo
     * fpdf.php NO se usa en esta clase (ver print_multi_cell()): corta las líneas iterando bytes
     * del texto que recibe y después delega en Cell(), así que con UTF-8 crudo mide cada acento
     * como dos caracteres y con texto decodificado imprime "?". No hay forma de pasarle algo que
     * mida bien e imprima bien a la vez.
     *
     * @param  string  $text  Texto en UTF-8.
     * @return string         Texto listo para GetStringWidth / split_lines.
     */
    private function pdf_text($text)
    {
        return utf8_decode((string) $text);
    }

    /**
     * Devuelve la alineación horizontal de una celda según la configuración del perfil
     * o, si no hay valor guardado, según reglas automáticas legacy por tipo de dato.
     *
     * @param  array  $column  Definición de columna del perfil.
     * @return string          'L', 'C' o 'R' para FPDF Cell / MultiCell.
     */
    private function get_column_text_align(array $column)
    {
        /** Valor configurado en el pivot del perfil (left|center|right). */
        $configured_align = isset($column['text_align']) ? (string) $column['text_align'] : '';
        if (in_array($configured_align, ['left', 'center', 'right'], true)) {
            return $this->text_align_to_fpdf($configured_align);
        }

        /** Resolver de la columna; define el tipo de dato mostrado. */
        $value_resolver = $column['value_resolver'] ?? '';

        /** Precios, costos e identificadores numéricos se alinean a la derecha. */
        if (
            strpos($value_resolver, 'price') !== false
            || strpos($value_resolver, 'cost') !== false
            || $value_resolver === 'row_index'
            || $value_resolver === 'article_id'
            || $value_resolver === 'article_stock'
            || $value_resolver === 'article_iva_percentage'
        ) {
            return 'R';
        }

        /** Textos largos con wrap se alinean a la izquierda para lectura natural. */
        if (! empty($column['wrap_content'])) {
            return 'L';
        }

        return 'C';
    }

    /**
     * Convierte alineación persistida en el perfil al código esperado por FPDF.
     *
     * @param  string  $text_align  left|center|right
     * @return string               L|C|R
     */
    private function text_align_to_fpdf($text_align)
    {
        $map = [
            'left' => 'L',
            'center' => 'C',
            'right' => 'R',
        ];

        return $map[$text_align] ?? 'C';
    }

    /**
     * Resuelve el tamaño de letra del encabezado tabular del perfil (default 8 pt).
     *
     * @param  mixed  $configured_font_size
     * @return int
     */
    private function resolve_table_header_font_size($configured_font_size)
    {
        $font_size = (int) $configured_font_size;
        if ($font_size >= 4 && $font_size <= 24) {
            return $font_size;
        }

        return 8;
    }

    /**
     * Tamaño de fuente en puntos para una columna (default 8 pt).
     *
     * @param  array  $column
     * @return int
     */
    private function get_column_font_size(array $column)
    {
        $font_size = isset($column['font_size']) ? (int) $column['font_size'] : 0;
        if ($font_size >= 4 && $font_size <= 24) {
            return $font_size;
        }

        return 8;
    }

    /**
     * Altura de línea en mm acorde al tamaño de fuente de la columna.
     * Factor bajo para interlineado compacto en celdas con salto de línea.
     *
     * @param  int  $font_size  Tamaño de fuente en puntos.
     * @return float
     */
    private function get_column_line_height($font_size)
    {
        return max(3.5, round($font_size * 0.52, 1));
    }

    /**
     * Imprime texto en una celda con alineación horizontal y vertical centrada en la fila.
     *
     * @param  float   $x
     * @param  float   $start_y
     * @param  int     $width
     * @param  float   $row_height
     * @param  string  $text
     * @param  string  $text_align  L|C|R
     * @param  int     $font_size
     * @param  bool    $wrap_content
     * @param  bool    $bold         true = el valor va en negrita (columna marcada en el perfil).
     * @return void
     */
    private function print_vertically_centered_text_cell($x, $start_y, $width, $row_height, $text, $text_align, $font_size, $wrap_content, $bold = false)
    {
        if ($width <= 0) {
            return;
        }

        /** Altura de cada línea según el tamaño de fuente activo. */
        $cell_line_height = $this->get_column_line_height($font_size);
        /** La fuente con la que se mide el recorte y el salto de línea es la misma con la que se imprime. */
        $this->SetFont('Arial', $bold ? 'B' : '', $font_size);

        if ($wrap_content) {
            $lines = $this->NbLines($width, $text);
            $content_height = max(1, $lines) * $cell_line_height;
            $cell_y = $start_y + ($row_height - $content_height) / 2;
            $this->SetXY($x, $cell_y);
            $this->print_multi_cell($width, $cell_line_height, $text, $text_align);
            if ($bold) {
                /** La negrita es solo del valor de esta columna: la fuente vuelve a la de siempre. */
                $this->SetFont('Arial', '', $font_size);
            }
            return;
        }

        $short_text = $this->truncate_text_to_width($text, $width);
        $cell_y = $start_y + ($row_height - $cell_line_height) / 2;
        $this->SetXY($x, $cell_y);
        $this->Cell($width, $cell_line_height, $short_text, 0, 0, $text_align, false);
        if ($bold) {
            /** La negrita es solo del valor de esta columna: la fuente vuelve a la de siempre. */
            $this->SetFont('Arial', '', $font_size);
        }
    }

    // ── Cabecera de página ────────────────────────────────────────────────────

    /**
     * Cabecera de página: imagen opcional del perfil, bloque de encabezado diseñado por el usuario
     * (logo, nombre y datos del negocio; opcional), barra de título del catálogo y fila de
     * encabezados de columna con fondo azul.
     *
     * Es invocada automáticamente por FPDF al inicio de cada página. PageNo() acá adentro ya es
     * la página nueva: _beginpage() incrementa page antes de llamar a Header().
     */
    public function Header()
    {
        $this->x = $this->start_x;
        $this->y = 5;

        /** Reinicia el contorno tabular de la página; se recalcula al dibujar título y filas. */
        $this->page_table_top_y = null;
        $this->page_table_bottom_y = null;

        /**
         * Imagen de cabecera configurada en el perfil (opcional). Sin diseño de encabezado sale en
         * todas las páginas, como siempre. Con diseño, comparte la regla del logo
         * (catalog_header_layout.logo.pages): para el usuario las dos son "las imágenes del
         * encabezado" y en el diseñador ve una sola opción, "Logo e imagen de cabecera", que
         * decide si salen en todas las hojas o solo en la primera. Separarlas obligaría a explicar
         * dos reglas para lo que él percibe como una sola cosa.
         */
        $banner_visible = $this->header_image_fpdf_path && is_file($this->header_image_fpdf_path);
        if ($banner_visible && ! is_null($this->catalog_header_layout)) {
            $banner_visible = CatalogHeaderLayoutHelper::element_visible_on_page(
                $this->catalog_header_layout['logo']['pages'],
                $this->PageNo()
            );
        }

        if ($banner_visible) {
            try {
                $header_dims = $this->get_header_image_dimensions_mm();
                if ($header_dims) {
                    $this->Image(
                        $this->header_image_fpdf_path,
                        $this->start_x,
                        $this->y,
                        $header_dims['width'],
                        $header_dims['height']
                    );
                    $this->y += $header_dims['height'] + 3;
                }
            } catch (\Exception $e) {
                // Si FPDF no puede leer el archivo, se omite la imagen sin cortar el PDF.
            }
        }

        // Bloque diseñado por el usuario: logo, nombre y datos del negocio (solo si el perfil tiene diseño)
        if (! is_null($this->catalog_header_layout)) {
            $this->print_catalog_header_block();
        }

        // Barra de título gris con esquinas redondeadas
        $this->print_catalog_title_bar();

        // Fila de encabezados de columna con fondo azul intenso
        if (count($this->profile_columns)) {
            $this->print_styled_table_header($this->profile_columns);
        }
    }

    // ── Bloque de encabezado diseñado por el usuario ──────────────────────────

    /** Alto de línea de los renglones del encabezado, en mm (Arial 8). */
    const CATALOG_HEADER_ROW_LINE_HEIGHT_MM = 4;

    /** Alto de la línea del nombre del negocio, en mm (Arial B 12). */
    const CATALOG_HEADER_COMPANY_LINE_HEIGHT_MM = 6;

    /** Separación entre el logo y la columna izquierda, y entre el bloque y la barra de título, en mm. */
    const CATALOG_HEADER_GAP_MM = 3;

    /** Fracción del ancho útil donde termina la columna izquierda y donde arranca la derecha. */
    const CATALOG_HEADER_LEFT_COLUMN_END = 0.58;
    const CATALOG_HEADER_RIGHT_COLUMN_START = 0.60;

    /**
     * Dibuja el bloque diseñado por el usuario: logo a la izquierda, nombre del negocio y
     * renglones de la columna izquierda a su lado, renglones de la columna derecha alineados a
     * la derecha. Cada elemento respeta su regla de páginas (logo.pages / rows_pages); si en
     * esta hoja no hay nada visible, no dibuja nada y no mueve y.
     *
     * Deja y debajo del bloque más CATALOG_HEADER_GAP_MM, x en start_x y el color de texto
     * restaurado, listo para print_catalog_title_bar().
     *
     * @return void
     */
    private function print_catalog_header_block()
    {
        $layout = $this->catalog_header_layout;
        $page_no = $this->PageNo();

        /** Medidas del logo para esta hoja; null si no se dibuja (oculto, sin archivo o no va en esta página). */
        $logo_dims = null;
        if ($layout['logo']['show']
            && $this->logo_fpdf_path
            && is_file($this->logo_fpdf_path)
            && CatalogHeaderLayoutHelper::element_visible_on_page($layout['logo']['pages'], $page_no)) {
            $logo_dims = CatalogHeaderLayoutHelper::logo_box_dimensions_mm($this->logo_fpdf_path, $layout['logo']['size_mm']);
        }

        /** El nombre del negocio va con la misma regla de páginas que los renglones. */
        $rows_visible = CatalogHeaderLayoutHelper::element_visible_on_page($layout['rows_pages'], $page_no);
        $company_name = ! is_null($this->user) ? trim((string) $this->user->company_name) : '';
        $company_visible = $layout['company_name']['show'] && $rows_visible && $company_name !== '';
        $left_rows = $rows_visible ? $this->catalog_rows['izquierda'] : [];
        $right_rows = $rows_visible ? $this->catalog_rows['derecha'] : [];

        if (is_null($logo_dims) && ! $company_visible && ! count($left_rows) && ! count($right_rows)) {
            return;
        }

        $block_top_y = $this->y;
        $usable_width = $this->table_right_x - $this->start_x;

        /** Fin vertical del logo y arranque horizontal de la columna izquierda (a la derecha del logo si lo hay). */
        $logo_bottom_y = $block_top_y;
        $left_x = $this->start_x;

        if (! is_null($logo_dims)) {
            try {
                $this->Image($this->logo_fpdf_path, $this->start_x, $block_top_y, $logo_dims['width'], $logo_dims['height']);
                $logo_bottom_y = $block_top_y + $logo_dims['height'];
                $left_x = $this->start_x + $logo_dims['width'] + self::CATALOG_HEADER_GAP_MM;
            } catch (\Exception $e) {
                // Igual que el banner: si FPDF no puede leer el archivo, el logo se omite y el bloque sigue.
            }
        }

        $left_width = max(0, ($this->start_x + $usable_width * self::CATALOG_HEADER_LEFT_COLUMN_END) - $left_x);
        $right_x = $this->start_x + $usable_width * self::CATALOG_HEADER_RIGHT_COLUMN_START;
        $right_width = max(0, $this->table_right_x - $right_x);

        $this->SetTextColor(...self::COLOR_TEXT_DARK);

        // Columna izquierda: nombre del negocio y renglones
        $y = $block_top_y;
        if ($company_visible && $left_width > 0) {
            $this->SetFont('Arial', 'B', 12);
            $this->SetXY($left_x, $y);
            // Cell() del FPDF del proyecto ya aplica utf8_decode(); truncate_text_to_width() mide con la fuente activa.
            $this->Cell($left_width, self::CATALOG_HEADER_COMPANY_LINE_HEIGHT_MM, $this->truncate_text_to_width($company_name, $left_width), 0, 0, 'L');
            $y += self::CATALOG_HEADER_COMPANY_LINE_HEIGHT_MM;
        }
        foreach ($left_rows as $row) {
            $y = $this->print_catalog_header_row($left_x, $y, $left_width, $row, 'L');
        }
        $left_bottom_y = $y;

        // Columna derecha: renglones alineados a la derecha
        $y = $block_top_y;
        foreach ($right_rows as $row) {
            $y = $this->print_catalog_header_row($right_x, $y, $right_width, $row, 'R');
        }
        $right_bottom_y = $y;

        $this->y = max($logo_bottom_y, $left_bottom_y, $right_bottom_y) + self::CATALOG_HEADER_GAP_MM;
        $this->x = $this->start_x;
        $this->SetTextColor(...self::COLOR_TEXT_DARK);
    }

    /**
     * Imprime un renglón "Título: valor" (título en negrita, valor en regular) dentro de una
     * columna del bloque de encabezado y devuelve la Y donde termina.
     *
     * Columna izquierda: el título va en una Cell del ancho justo y el valor a su lado con
     * MultiCell, que envuelve debajo si no entra; si el título solo se comería más de la mitad
     * de la columna, va en su propia línea y el valor abajo. Columna derecha: título y valor en
     * una sola línea alineada a la derecha cuando entran; si no, cada uno en su MultiCell 'R'.
     * Un renglón sin título imprime solo el valor; uno sin valor, solo el título (sin los dos puntos).
     *
     * Encoding: Cell() del FPDF del proyecto hace utf8_decode() solo, así que recibe el texto
     * UTF-8 tal cual; los textos de varias líneas van por print_multi_cell(), que corta sobre el
     * texto decodificado e imprime cada línea con Cell(). La que NO decodifica es
     * GetStringWidth(): mide sobre pdf_text(). Ver el docblock de pdf_text().
     *
     * @param  float   $x      Borde izquierdo de la columna.
     * @param  float   $y      Y donde arranca el renglón.
     * @param  float   $width  Ancho de la columna en mm.
     * @param  array   $row    Renglón ya resuelto (title, value y, si el usuario la pidió, bold: el
     *                         valor va en negrita; el título ya lo es siempre).
     * @param  string  $align  'L' o 'R'.
     * @return float           Y donde termina el renglón.
     */
    private function print_catalog_header_row($x, $y, $width, array $row, $align)
    {
        if ($width <= 0) {
            return $y;
        }

        $line_height = self::CATALOG_HEADER_ROW_LINE_HEIGHT_MM;
        $title = trim((string) ($row['title'] ?? ''));
        $value = trim((string) ($row['value'] ?? ''));

        if ($title === '' && $value === '') {
            return $y;
        }

        /** Sin valor, el título se imprime solo y sin los dos puntos. */
        $label = ($title !== '' && $value !== '') ? $title.': ' : $title;

        /** Estilo del VALOR: negrita si el renglón la pidió (misión pdf-negrita-perfil). Se mide y se imprime con el mismo. */
        $value_style = ! empty($row['bold']) ? 'B' : '';

        /** Anchos de texto medidos con cada fuente (GetStringWidth no decodifica: se mide sobre pdf_text). */
        $label_text_width = 0;
        if ($label !== '') {
            $this->SetFont('Arial', 'B', 8);
            $label_text_width = $this->GetStringWidth($this->pdf_text($label));
        }
        $value_text_width = 0;
        if ($value !== '') {
            $this->SetFont('Arial', $value_style, 8);
            $value_text_width = $this->GetStringWidth($this->pdf_text($value));
        }

        if ($align === 'R') {
            if ($label !== '' && $value !== '' && ($label_text_width + $value_text_width + 3 * $this->cMargin) <= $width) {
                // Una sola línea: el valor pegado al borde derecho y el título justo a su izquierda.
                $this->SetFont('Arial', $value_style, 8);
                $this->SetXY($x, $y);
                $this->Cell($width, $line_height, $value, 0, 0, 'R');

                $this->SetFont('Arial', 'B', 8);
                $this->SetXY($x, $y);
                $this->Cell($width - $value_text_width - $this->cMargin, $line_height, $label, 0, 0, 'R');

                return $y + $line_height;
            }

            if ($label !== '') {
                $this->SetFont('Arial', 'B', 8);
                $this->SetXY($x, $y);
                $this->print_multi_cell($width, $line_height, $label, 'R');
                $y = $this->y;
            }
            if ($value !== '') {
                $this->SetFont('Arial', $value_style, 8);
                $this->SetXY($x, $y);
                $this->print_multi_cell($width, $line_height, $value, 'R');
                $y = $this->y;
            }

            return $y;
        }

        /** Columna izquierda. */
        $value_x = $x;
        $value_width = $width;

        if ($label !== '') {
            $this->SetFont('Arial', 'B', 8);
            $this->SetXY($x, $y);

            /** Ancho de la celda del título: el texto más el margen interno, para que el valor arranque pegado. */
            $label_cell_width = $label_text_width + $this->cMargin;

            if ($value === '' || $label_cell_width > $width * 0.5) {
                // Título solo, o demasiado largo para compartir la línea: ocupa su propia línea (envuelve si hace falta).
                $this->print_multi_cell($width, $line_height, $label, 'L');
                $y = $this->y;
            } else {
                $this->Cell($label_cell_width, $line_height, $label, 0, 0, 'L');
                $value_x = $x + $label_cell_width;
                $value_width = $width - $label_cell_width;
            }
        }

        if ($value !== '') {
            $this->SetFont('Arial', $value_style, 8);
            $this->SetXY($value_x, $y);
            $this->print_multi_cell($value_width, $line_height, $value, 'L');
            $y = $this->y;
        }

        return $y;
    }

    /**
     * Dibuja la barra de título del catálogo con fondo oscuro, texto blanco
     * y la fecha actual alineada a la derecha.
     *
     * @return void
     */
    private function print_catalog_title_bar()
    {
        /** Altura de la barra de título en mm. */
        $bar_height   = 9;
        $usable_width = $this->table_right_x - $this->start_x;

        /** Posición Y donde comienza la barra de título (independiente del borde de la tabla). */
        $bar_start_y = $this->y;

        // Fondo gris con esquinas redondeadas y borde propio
        $this->SetFillColor(...self::COLOR_TITLE_BAR);
        $this->SetDrawColor(...self::COLOR_TABLE_BORDER);
        $this->SetLineWidth(0.25);
        $this->draw_rounded_rect(
            $this->start_x,
            $bar_start_y,
            $usable_width,
            $bar_height,
            self::BORDER_RADIUS,
            'DF',
            '1111'
        );

        $this->SetTextColor(...self::COLOR_HEADER_TEXT);

        // Texto principal del catálogo; Cell() del FPDF del proyecto ya aplica utf8_decode().
        $this->SetFont('Arial', 'B', 10);
        $this->y = $bar_start_y + 2;
        $this->x = $this->start_x + 3;
        $this->Cell($usable_width - 6, 5, 'CATÁLOGO DE ARTÍCULOS', 0, 0, 'L');

        // Fecha del día alineada a la derecha dentro de la barra
        $this->SetFont('Arial', '', 8);
        $this->y = $bar_start_y + 2;
        $this->x = $this->start_x;
        $this->Cell($usable_width - 3, 5, date('d/m/Y'), 0, 0, 'R');

        // Posicionar y debajo de la barra con espaciado antes del encabezado de columnas
        $this->y = $bar_start_y + $bar_height + 2;
        $this->x = $this->start_x;

        // Restaurar color de texto para el contenido de la tabla
        $this->SetTextColor(...self::COLOR_TEXT_DARK);
    }

    /**
     * Dibuja la fila de encabezados de columna con fondo azul oscuro y texto blanco.
     *
     * Reemplaza el uso de PdfHelper::tableHeader() para aplicar el estilo visual del catálogo.
     *
     * @param  array  $columns  Columnas visibles del perfil con label y width.
     * @return void
     */
    private function print_styled_table_header(array $columns)
    {
        /** Tamaño uniforme para todos los títulos de columna (th). */
        $header_font_size = $this->table_header_font_size;
        $header_line_height = $this->get_column_line_height($header_font_size);
        $h = max($this->table_header_line_height, $header_line_height + 1);

        /** Posición Y inicial de la fila de encabezados en mm. */
        $start_y = $this->y;
        $usable_width = $this->table_right_x - $this->start_x;

        /**
         * El contorno de la tabla arranca aquí (sin incluir la barra de título del catálogo).
         */
        $this->page_table_top_y = $start_y;
        $this->page_table_bottom_y = $start_y + $h;

        /** Fondo azul del encabezado con esquinas superiores redondeadas (coincide con el borde de la tabla). */
        $this->SetFillColor(...self::COLOR_HEADER_BG);
        $this->print_table_area_fill($this->start_x, $start_y, $usable_width, $h, '1100');

        $this->SetTextColor(...self::COLOR_HEADER_TEXT);
        $this->x = $this->start_x;
        $this->SetFont('Arial', 'B', $header_font_size);

        $cell_y = $start_y + ($h - $header_line_height) / 2;

        foreach ($columns as $column) {
            /** Ancho y alineación coherentes con las celdas de datos; tipografía única en todos los th. */
            $width = (int) $column['width'];
            $align = $this->get_column_text_align($column);
            $current_x = $this->x;

            $this->SetXY($current_x, $cell_y);
            $this->Cell($width, $header_line_height, $column['label'], 0, 0, $align, false);
            /** Cell() avanza x; fijamos la posición explícita para la siguiente columna. */
            $this->x = $current_x + $width;
        }

        // Avanzar y al final de la fila de encabezados
        $this->y = $start_y + $h;
        $this->x = $this->start_x;

        // Restaurar colores para las filas de datos
        $this->SetDrawColor(...self::COLOR_ROW_BORDER);
        $this->SetTextColor(...self::COLOR_TEXT_DARK);
        $this->SetLineWidth(0.2);
    }

    // ── Dimensiones de imagen de cabecera ─────────────────────────────────────

    /**
     * Calcula ancho y alto en mm de la imagen de cabecera respetando su proporción.
     * Escala hacia abajo solo si supera el ancho útil entre márgenes.
     *
     * @return array|null  Keys: width, height en mm. null si la imagen no está disponible.
     */
    private function get_header_image_dimensions_mm()
    {
        if (! $this->header_image_fpdf_path || ! is_file($this->header_image_fpdf_path)) {
            return null;
        }

        /** Ancho máximo disponible para la imagen en mm (entre márgenes del perfil). */
        $max_width_mm = $this->table_right_x - $this->start_x;
        $dims = PdfHelper::coordenadas_y_ancho_de_imagen($this->header_image_fpdf_path, $max_width_mm);

        return [
            'width'  => $dims['width'],
            'height' => $dims['height'],
        ];
    }

    // ── Filas de artículos ────────────────────────────────────────────────────

    /**
     * Itera todos los artículos y delega a print_item_from_profile() para dibujar cada fila.
     *
     * @return void
     */
    private function print_items()
    {
        /** Artículos válidos para saber cuál es la última fila (fondo con esquinas inferiores redondeadas). */
        $printable_articles = [];
        foreach ($this->articles as $article) {
            if ($article) {
                $printable_articles[] = $article;
            }
        }

        /** Índice de secuencia visible (comienza en 1, puede usarse como columna "N°"). */
        $index = 1;
        $total_rows = count($printable_articles);

        foreach ($printable_articles as $article) {
            $is_last_row = ($index === $total_rows);
            $this->print_item_from_profile($index, $article, $is_last_row);
            $index++;
        }

        /** Borde inferior redondeado al terminar el listado en la última página. */
        $this->draw_page_table_outline(true);
    }

    /**
     * Dibuja una fila completa de artículo con las columnas del perfil y color alternado de fondo.
     *
     * Flujo:
     *  1. Verifica salto de página.
     *  2. Calcula la altura necesaria para la fila (considerando wrap e imágenes).
     *  3. Pinta el fondo de la fila con Rect antes de escribir las celdas.
     *  4. Dibuja cada celda según su tipo (texto, wrap, imagen).
     *  5. Dibuja la línea separadora inferior.
     *
     * @param  int                    $index        Número de secuencia del artículo.
     * @param  \App\Models\Article    $article      Artículo a imprimir.
     * @param  bool                   $is_last_row  true en la última fila del listado completo.
     * @return void
     */
    private function print_item_from_profile($index, $article, $is_last_row = false)
    {
        /**
         * Resolver la ruta de imagen una sola vez para toda la fila.
         * Evita llamadas HTTP o conversiones repetidas por columna.
         */
        $article_image_fpdf_path = null;
        foreach ($this->profile_columns as $column) {
            if (PdfColumnService::is_article_image_column($column['value_resolver'])) {
                $article_image_fpdf_path = PdfColumnService::article_first_image_path($article);
                break;
            }
        }

        /** Altura de la fila; puede crecer si hay imágenes o celdas con wrap. */
        $row_height = $this->calculate_row_height($index, $article, $article_image_fpdf_path);

        /**
         * Salto de página: tiene que entrar la fila COMPLETA arriba del límite inferior.
         * Antes se comparaba solo $this->y contra el límite, así que una fila alta que empezaba
         * apenas arriba del límite se dibujaba entera por debajo y se pasaba del borde de la hoja.
         * La guarda de $this->page_table_bottom_y evita un bucle infinito de páginas vacías si una
         * sola fila fuera más alta que la página entera: en ese caso se imprime igual (Header()
         * resetea page_table_bottom_y a null en cada página nueva).
         */
        $entra_en_la_pagina = ($this->y + $row_height) <= $this->get_items_page_break_limit_y();

        if (! $entra_en_la_pagina && ! is_null($this->page_table_bottom_y)) {
            /** Cierra el bloque tabular de la página antes del salto (sin esquinas inferiores). */
            $this->draw_page_table_outline(false);
            $this->AddPage();
        }

        // Incrementar índice para alternar el color de fondo de la fila
        $this->row_index++;

        $this->SetFont('Arial', '', 8);
        $this->x = $this->start_x;

        // ── Paso 2: pintar el fondo de la fila completa ───────────────────────
        /** Color de fondo: azul muy claro para filas impares, blanco para pares. */
        $row_fill_color = ($this->row_index % 2 !== 0)
            ? self::COLOR_ROW_ODD
            : self::COLOR_ROW_EVEN;

        $usable_width = $this->table_right_x - $this->start_x;
        $this->SetFillColor(...$row_fill_color);

        /**
         * Última fila del catálogo: esquinas inferiores redondeadas.
         * Filas intermedias: rectángulo simple.
         */
        $row_fill_corners = $is_last_row ? '0011' : '0000';
        $this->print_table_area_fill($this->start_x, $this->y, $usable_width, $row_height, $row_fill_corners);

        $this->SetTextColor(...self::COLOR_TEXT_DARK);
        $this->SetDrawColor(...self::COLOR_ROW_BORDER);
        $this->SetLineWidth(0.2);

        /** Posición de inicio de la fila (se usa para volver al inicio después de MultiCell). */
        $start_x = $this->start_x;
        $start_y = $this->y;

        // ── Paso 3: dibujar cada celda ────────────────────────────────────────
        foreach ($this->profile_columns as $column) {
            $width     = (int) $column['width'];
            $current_x = $this->x;
            $current_y = $this->y;

            if (PdfColumnService::is_article_image_column($column['value_resolver'])) {
                $this->print_article_first_image_cell($article_image_fpdf_path, $current_x, $start_y, $width, $row_height);
                // Restaurar posición después del dibujo de imagen
                $this->x = $current_x + $width;
                $this->y = $current_y;
                continue;
            }

            $text = (string) $this->get_profile_column_value($column, $index, $article);
            $wrap_content = ! empty($column['wrap_content']);
            $text_align = $this->get_column_text_align($column);
            $font_size = $this->get_column_font_size($column);

            $this->print_vertically_centered_text_cell(
                $current_x,
                $start_y,
                $width,
                $row_height,
                $text,
                $text_align,
                $font_size,
                $wrap_content,
                ! empty($column['bold'])
            );

            $this->x = $current_x + $width;
            $this->y = $current_y;
        }

        // ── Paso 4: línea separadora inferior (omitida en la última fila; cierra el borde redondeado) ──
        $this->x = $start_x;
        $this->y = $start_y + $row_height;
        if (! $is_last_row) {
            $this->Line($start_x, $this->y, $this->table_right_x, $this->y);
        }

        /** Actualiza el límite inferior del bloque tabular en la página actual. */
        $this->page_table_bottom_y = $this->y;
    }

    /**
     * Calcula la altura que necesita una fila según sus columnas, antes de dibujarla.
     * Se separó de print_item_from_profile() para poder decidir el salto de página conociendo
     * el alto real de la fila y no solo su posición de arranque.
     *
     * @param  int                  $index                     Número de secuencia del artículo.
     * @param  \App\Models\Article  $article                   Artículo a medir.
     * @param  string|null          $article_image_fpdf_path   Ruta local de la primera imagen, ya resuelta.
     * @return float                Altura de la fila en mm.
     */
    private function calculate_row_height($index, $article, $article_image_fpdf_path)
    {
        /** Altura mínima: una sola línea de texto. */
        $row_height = $this->line_height;

        foreach ($this->profile_columns as $column) {
            $width = (int) $column['width'];

            if (PdfColumnService::is_article_image_column($column['value_resolver'])) {
                // La imagen ocupa ancho × ancho como cuadrado; la fila crece si es mayor
                if ($this->tiene_imagen_dibujable($article_image_fpdf_path) && $width > $row_height) {
                    $row_height = $width;
                }
                continue;
            }

            $value = (string) $this->get_profile_column_value($column, $index, $article);
            $font_size = $this->get_column_font_size($column);
            $cell_line_height = $this->get_column_line_height($font_size);

            /** Las celdas con wrap_content expanden la altura según las líneas necesarias. */
            $wrap_content = ! empty($column['wrap_content']);
            if ($wrap_content && $width > 0) {
                /** Se mide con la misma fuente con la que se imprime: la negrita ensancha las letras. */
                $this->SetFont('Arial', ! empty($column['bold']) ? 'B' : '', $font_size);
                $lines = $this->NbLines($width, $value);
                if (! empty($column['bold'])) {
                    /** La negrita es solo del valor de esta columna: la fuente vuelve a la de siempre. */
                    $this->SetFont('Arial', '', $font_size);
                }
                $estimated = max(1, $lines) * $cell_line_height;
                if ($estimated > $row_height) {
                    $row_height = $estimated;
                }
            }
        }

        return $row_height;
    }

    /**
     * Dibuja la primera imagen del artículo dentro de su celda.
     * Si no hay imagen disponible, la celda queda vacía con el fondo ya pintado.
     *
     * @param  string|null  $image_path  Ruta local ya resuelta para FPDF.
     * @param  float        $x           Posición X de la celda.
     * @param  float        $y           Posición Y de inicio de la fila.
     * @param  int          $width       Ancho de la celda en mm.
     * @param  float        $row_height  Altura total de la fila en mm.
     * @return void
     */
    private function print_article_first_image_cell($image_path, $x, $y, $width, $row_height)
    {
        if ($width <= 0) {
            return;
        }

        if ($this->tiene_imagen_dibujable($image_path)) {
            /** La imagen se dibuja cuadrada usando el menor valor entre ancho y alto de fila. */
            $image_height = min($width, $row_height);
            try {
                $this->Image($image_path, $x, $y, $width, $image_height);
            } catch (\Exception $e) {
                // La celda queda en blanco, pero ya no en silencio: ese catch mudo es lo que
                // hizo que el bug de los JPG invisibles viviera meses sin que nadie lo viera.
                $this->count_discarded_image($image_path, 'FPDF no pudo dibujarla: '.$e->getMessage());
            }
        } else if (! empty($image_path)) {
            $this->count_discarded_image($image_path, 'la ruta no es un archivo local');
        }
        // Si no hay imagen: la celda ya tiene fondo pintado por Rect, no hace falta nada más.
    }

    /**
     * ¿Esta ruta se puede dibujar? No vacía y archivo local de verdad.
     *
     * Existe porque el alto de la fila (calculate_row_height) y el dibujo de la celda
     * (print_article_first_image_cell) tienen que tomar EXACTAMENTE la misma decisión, y
     * hasta ahora la condición estaba escrita dos veces por separado: coincidían de
     * casualidad, y el día que alguien tocara una sola, la fila iba a reservar alto para
     * una imagen que no se dibuja (o al revés).
     *
     * is_file() y no file_exists() porque file_exists() dice true para un directorio, y un
     * directorio hace reventar a FPDF.
     *
     * @param  string|null  $image_path
     * @return bool
     */
    private function tiene_imagen_dibujable($image_path)
    {
        return ! empty($image_path) && is_file($image_path);
    }

    /**
     * Registra que una imagen se descartó. Loguea el detalle de la PRIMERA nomás:
     * un catálogo de 800 artículos sin imágenes no puede escribir 800 líneas por PDF.
     *
     * @param  string  $image_path
     * @param  string  $motivo
     * @return void
     */
    private function count_discarded_image($image_path, $motivo)
    {
        $this->discarded_images_count++;

        if (! $this->first_discarded_image_logged) {
            $this->first_discarded_image_logged = true;
            Log::info('ArticleTablePdf: imagen descartada '.$image_path.' ('.$motivo.')');
        }
    }

    /**
     * Total de imágenes descartadas al cerrar el documento. Si no se descartó ninguna,
     * no escribe nada: el log solo habla cuando hay algo que mirar.
     *
     * @return void
     */
    private function log_discarded_images()
    {
        if ($this->discarded_images_count === 0) {
            return;
        }

        Log::info('ArticleTablePdf: '.$this->discarded_images_count.' imagenes descartadas de '.count($this->articles).' articulos');
    }

    // ── Valor de celda ────────────────────────────────────────────────────────

    /**
     * Resuelve el valor de una celda para un artículo dado mediante PdfColumnService.
     *
     * @param  array                  $column   Definición de la columna (value_resolver, etc.).
     * @param  int                    $index    Posición del artículo en la lista.
     * @param  \App\Models\Article    $article  Artículo fuente del valor.
     * @return mixed                  Valor escalar listo para imprimir.
     */
    private function get_profile_column_value($column, $index, $article)
    {
        return PdfColumnService::resolve_value($column['value_resolver'], [
            'article'        => $article,
            'index'          => $index,
            'numbers'        => Numbers::class,
            'general_helper' => \App\Http\Controllers\Helpers\GeneralHelper::class,
            'price_type_id'  => $this->price_type_id,
            'user'           => $this->user,
            'fixed_price_type' => $this->fixed_price_type,
        ]);
    }

    // ── Límite de salto de página ─────────────────────────────────────────────

    /**
     * Devuelve el límite de Y a partir del cual una fila ya no entra en la página actual.
     * Sin barra de pie, lo único que hay que reservar es el texto de observaciones cuando existe.
     *
     * @return int  Posición Y máxima que puede ocupar el borde inferior de una fila, en mm.
     */
    private function get_items_page_break_limit_y()
    {
        $footer_reserve = $this->footer_text ? self::FOOTER_TEXT_HEIGHT_MM : 0;

        return 297 - self::BOTTOM_MARGIN_MM - $footer_reserve;
    }

    // ── Pie de página ─────────────────────────────────────────────────────────

    /**
     * Pie de página: únicamente el texto de observaciones del perfil, si está configurado.
     *
     * Ya no se dibuja la barra gris ni el número de página. La barra arrancaba en y = 284 y las
     * filas altas (columna de imagen o wrap_content) se le dibujaban encima, porque el salto de
     * página solo miraba dónde EMPIEZA la fila (bug reportado por Lucas, 23/7/2026). El número de
     * página no aporta a un catálogo que el comercio le manda a su cliente.
     *
     * Es invocada automáticamente por FPDF al cerrar cada página.
     */
    public function Footer()
    {
        if (! $this->footer_text) {
            return;
        }

        /** Ancho útil de la tabla, para que las observaciones queden alineadas con las columnas. */
        $usable_width = $this->table_right_x - $this->start_x;

        $this->SetTextColor(...self::COLOR_TEXT_DARK);
        $this->SetFont('Arial', '', 7);

        $this->y = 297 - self::BOTTOM_MARGIN_MM - self::FOOTER_TEXT_HEIGHT_MM;
        $this->x = $this->start_x;
        $this->print_multi_cell($usable_width, 4, $this->footer_text, 'L');
    }

    // ── Utilidades ────────────────────────────────────────────────────────────

    /**
     * Pinta el relleno de un bloque de la tabla respetando esquinas redondeadas del contorno.
     *
     * @param  float   $x        Origen X en mm.
     * @param  float   $y        Origen Y en mm.
     * @param  float   $w        Ancho en mm.
     * @param  float   $h        Alto en mm.
     * @param  string  $corners  Flags TL TR BR BL ('1' redondeada, '0' recta).
     * @return void
     */
    private function print_table_area_fill($x, $y, $w, $h, $corners = '0000')
    {
        if ($corners === '0000') {
            $this->Rect($x, $y, $w, $h, 'F');
            return;
        }

        $this->draw_rounded_rect($x, $y, $w, $h, self::BORDER_RADIUS, 'F', $corners);
    }

    /**
     * Dibuja el contorno exterior redondeado del bloque tabular de la página actual.
     *
     * @param  bool  $round_bottom  true en la última fila del PDF; false al cambiar de página.
     * @return void
     */
    private function draw_page_table_outline($round_bottom)
    {
        if ($this->page_table_top_y === null || $this->page_table_bottom_y === null) {
            return;
        }

        /** Altura del bloque desde el encabezado de columnas hasta la última fila impresa. */
        $outline_height = $this->page_table_bottom_y - $this->page_table_top_y;
        if ($outline_height <= 0) {
            return;
        }

        /** Esquinas inferiores redondeadas solo al cerrar el listado; en salto de página quedan rectas. */
        $corners = $round_bottom ? '1111' : '1100';
        $usable_width = $this->table_right_x - $this->start_x;

        $this->SetDrawColor(...self::COLOR_TABLE_BORDER);
        $this->SetLineWidth(0.35);
        $this->draw_rounded_rect(
            $this->start_x,
            $this->page_table_top_y,
            $usable_width,
            $outline_height,
            self::BORDER_RADIUS,
            'D',
            $corners
        );
    }

    /**
     * Dibuja un rectángulo con esquinas redondeadas opcionales (FPDF no lo trae nativo).
     *
     * @param  float   $x        Origen X en mm.
     * @param  float   $y        Origen Y en mm.
     * @param  float   $w        Ancho en mm.
     * @param  float   $h        Alto en mm.
     * @param  float   $r        Radio de curvatura en mm.
     * @param  string  $style    F (relleno), D (borde) o DF (ambos).
     * @param  string  $corners  Cuatro flags '1'/'0' para TL, TR, BR, BL.
     * @return void
     */
    private function draw_rounded_rect($x, $y, $w, $h, $r, $style = 'F', $corners = '1111')
    {
        /** Limita el radio para que no supere la mitad del ancho o alto. */
        $r = min($r, $w / 2, $h / 2);
        if ($r <= 0) {
            $this->Rect($x, $y, $w, $h, $style);
            return;
        }

        $k = $this->k;
        $hp = $this->h;

        if ($style === 'F') {
            $op = 'f';
        } elseif ($style === 'FD' || $style === 'DF') {
            $op = 'B';
        } else {
            $op = 'S';
        }

        /** Factor de aproximación de arco de Bézier para un cuarto de círculo. */
        $my_arc = 4 / 3 * (sqrt(2) - 1);

        $round_tl = isset($corners[0]) && $corners[0] === '1';
        $round_tr = isset($corners[1]) && $corners[1] === '1';
        $round_br = isset($corners[2]) && $corners[2] === '1';
        $round_bl = isset($corners[3]) && $corners[3] === '1';

        if ($round_tl) {
            $this->_out(sprintf('%.2F %.2F m', ($x + $r) * $k, ($hp - $y) * $k));
        } else {
            $this->_out(sprintf('%.2F %.2F m', $x * $k, ($hp - $y) * $k));
        }

        if ($round_tr) {
            $this->_out(sprintf('%.2F %.2F l', ($x + $w - $r) * $k, ($hp - $y) * $k));
        } else {
            $this->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - $y) * $k));
        }

        if ($round_tr) {
            $xc = $x + $w - $r;
            $yc = $y + $r;
            $this->draw_arc(
                $xc + $r * $my_arc, $yc - $r,
                $xc + $r, $yc - $r * $my_arc,
                $xc + $r, $yc
            );
        }

        if ($round_br) {
            $this->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - ($y + $h - $r)) * $k));
        } else {
            $this->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - ($y + $h)) * $k));
        }

        if ($round_br) {
            $xc = $x + $w - $r;
            $yc = $y + $h - $r;
            $this->draw_arc(
                $xc + $r, $yc + $r * $my_arc,
                $xc + $r * $my_arc, $yc + $r,
                $xc, $yc + $r
            );
        }

        if ($round_bl) {
            $this->_out(sprintf('%.2F %.2F l', ($x + $r) * $k, ($hp - ($y + $h)) * $k));
        } else {
            $this->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - ($y + $h)) * $k));
        }

        if ($round_bl) {
            $xc = $x + $r;
            $yc = $y + $h - $r;
            $this->draw_arc(
                $xc - $r * $my_arc, $yc + $r,
                $xc - $r, $yc + $r * $my_arc,
                $xc - $r, $yc
            );
        }

        if ($round_tl) {
            $this->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - ($y + $r)) * $k));
        } else {
            $this->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - $y) * $k));
        }

        if ($round_tl) {
            $xc = $x + $r;
            $yc = $y + $r;
            $this->draw_arc(
                $xc - $r, $yc - $r * $my_arc,
                $xc - $r * $my_arc, $yc - $r,
                $xc, $yc - $r
            );
        }

        $this->_out($op);
    }

    /**
     * Trazo de curva de Bézier cúbica usada por draw_rounded_rect().
     *
     * @param  float  $x1
     * @param  float  $y1
     * @param  float  $x2
     * @param  float  $y2
     * @param  float  $x3
     * @param  float  $y3
     * @return void
     */
    private function draw_arc($x1, $y1, $x2, $y2, $x3, $y3)
    {
        $this->_out(sprintf(
            '%.2F %.2F %.2F %.2F %.2F %.2F c',
            $x1 * $this->k,
            ($this->h - $y1) * $this->k,
            $x2 * $this->k,
            ($this->h - $y2) * $this->k,
            $x3 * $this->k,
            ($this->h - $y3) * $this->k
        ));
    }

    /**
     * Cantidad de líneas que ocupa un texto en un ancho dado con la fuente activa.
     *
     * @param  float   $w    Ancho de la celda en mm (0 = hasta el margen derecho).
     * @param  string  $txt  Texto en UTF-8.
     * @return int
     */
    private function NbLines($w, $txt)
    {
        return count($this->split_lines($w, $txt));
    }

    /**
     * Corta un texto UTF-8 en las líneas que imprimiría FPDF en un ancho dado, con la fuente
     * activa. Mismo algoritmo de corte que el MultiCell() de FPDF (corta en el último espacio
     * que entra; una palabra más larga que el ancho se parte por caracteres; "\n" fuerza línea),
     * pero sobre el texto DECODIFICADO (Latin-1, un byte por carácter), que es lo que hace que la
     * medida coincida con lo que Cell() imprime después de su propio utf8_decode().
     *
     * Devuelve las líneas en Latin-1: print_multi_cell() las vuelve a UTF-8 antes de imprimir.
     *
     * @param  float   $w    Ancho de la celda en mm (0 = hasta el margen derecho).
     * @param  string  $txt  Texto en UTF-8.
     * @return array<int, string>  Líneas en Latin-1, al menos una (vacía si el texto es vacío).
     */
    private function split_lines($w, $txt)
    {
        /** Referencia al mapa de anchos de caracteres de la fuente activa en FPDF. */
        $cw = &$this->CurrentFont['cw'];

        if ($w == 0) {
            $w = $this->w - $this->rMargin - $this->x;
        }

        /** Ancho máximo utilizable en unidades internas de FPDF (milésimas de punto). */
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', $this->pdf_text($txt));
        $nb = strlen($s);

        if ($nb > 0 && $s[$nb - 1] == "\n") {
            $nb--;
        }

        $lines = [];
        $sep = -1;
        $i = 0;
        $j = 0;
        $l = 0;

        while ($i < $nb) {
            $c = $s[$i];

            if ($c == "\n") {
                $lines[] = substr($s, $j, $i - $j);
                $i++;
                $sep = -1;
                $j = $i;
                $l = 0;
                continue;
            }

            if ($c == ' ') {
                $sep = $i;
            }

            $l += $cw[$c] ?? 0;

            if ($l > $wmax) {
                if ($sep == -1) {
                    if ($i == $j) {
                        $i++;
                    }
                    $lines[] = substr($s, $j, $i - $j);
                } else {
                    $lines[] = substr($s, $j, $sep - $j);
                    $i = $sep + 1;
                }
                $sep = -1;
                $j = $i;
                $l = 0;
            } else {
                $i++;
            }
        }

        /** Última línea (o la única, o vacía si el texto es vacío). */
        $lines[] = substr($s, $j, $i - $j);

        return $lines;
    }

    /**
     * Imprime un texto UTF-8 en varias líneas, como MultiCell(), pero cortando sobre el texto
     * decodificado (split_lines()) e imprimiendo cada línea con Cell(), que decodifica una sola
     * vez. Es el reemplazo del MultiCell() del fpdf.php del proyecto para esta clase: ese
     * MultiCell() corta iterando bytes del texto que recibe y después delega en Cell() —
     * con UTF-8 crudo mide cada acento como dos caracteres (corta antes de tiempo y desencaja
     * con NbLines(), que es lo que fija el alto de la fila: la última línea quedaba tapada por la
     * fila siguiente), y con texto ya decodificado imprime "?" en cada acento. Medido el 18/9/2026.
     *
     * Deja el cursor como MultiCell(): y debajo de la última línea, x en el margen izquierdo.
     *
     * @param  float   $w      Ancho de la celda en mm.
     * @param  float   $h      Alto de cada línea en mm.
     * @param  string  $txt    Texto en UTF-8.
     * @param  string  $align  'L', 'C' o 'R'.
     * @return void
     */
    private function print_multi_cell($w, $h, $txt, $align = 'L')
    {
        foreach ($this->split_lines($w, $txt) as $line) {
            $this->Cell($w, $h, utf8_encode($line), 0, 2, $align, false);
        }

        $this->x = $this->lMargin;
    }

    /**
     * Acorta un texto para que entre dentro del ancho de celda sin hacer wrap.
     * Agrega "…" al final si fue necesario truncar.
     *
     * @param  string  $text   Texto original.
     * @param  int     $width  Ancho de la celda en mm.
     * @return string          Texto truncado con elipsis o el original si cabe.
     */
    private function truncate_text_to_width($text, $width)
    {
        if ($width <= 0) {
            return '';
        }

        /** Texto ya convertido para medir igual que Cell() lo imprimirá. */
        $pdf_text = $this->pdf_text($text);

        if ($this->GetStringWidth($pdf_text) <= $width) {
            return $text;
        }

        /** Reducimos caracter a caracter hasta que el texto con elipsis entre en el ancho. */
        $truncated = $text;
        while ($this->GetStringWidth($this->pdf_text($truncated . '...')) > $width && strlen($truncated) > 0) {
            $truncated = substr($truncated, 0, -1);
        }

        return $truncated . '...';
    }
}
