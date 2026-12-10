<?php

namespace App\Http\Controllers\Pdf\Afip;

use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\CommonLaravel\Helpers\PdfHelper;
use App\Http\Controllers\Pdf\AfipQrPdf;
use App\Http\Controllers\Helpers\Afip\AfipImportesResolver;
use App\Http\Controllers\Helpers\Afip\InvoiceRecipientHelper;
use App\Http\Controllers\Helpers\Afip\LeyendaIsibCabaHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\PdfLayout\SucursalesDelEncabezadoPdf;
use App\Http\Controllers\Helpers\PdfNegritaHelper;
use Carbon\Carbon;

/**
 * Helper estático para header y footer fiscal AFIP/ARCA en PDFs de venta.
 * Reemplaza la combinación PdfHelper::header + TicketInfoHelper para perfiles fiscales.
 */
class AfipPdfHelper
{
    /**
     * Filas fijas de la tabla "Otros Tributos" (sin datos reales en el sistema).
     *
     * @var array<int, string>
     */
    protected static $otros_tributos_rows = [
        'Per./Ret. de Impuesto a las Ganancias',
        'Per./Ret. de IVA',
        'Per./Ret. de Ingresos Brutos',
        'Impuestos Internos',
        'Impuestos Municipales',
    ];

    /**
     * Tamaño de fuente unificado para renglones del header emisor (labels y valores).
     * Un punto menos que el tamaño anterior (10pt) para compactar el bloque fiscal.
     *
     * @var int
     */
    protected static $header_row_font_size = 9;

    /**
     * Alto de línea de los renglones del header emisor (separación vertical entre filas).
     *
     * @var int
     */
    protected static $header_row_line_height = 5;

    /**
     * Tamaño de fuente de los títulos del header emisor (nombre del negocio y tipo de comprobante).
     *
     * @var int
     */
    protected static $header_title_font_size = 18;

    /**
     * Alto de línea de los títulos del header emisor.
     *
     * @var int
     */
    protected static $header_title_line_height = 8;

    /**
     * Mapa clave (de header_layout) => label impreso para los campos del emisor.
     * 'numero_comprobante' y 'punto_venta' no usan este mapa: su label depende de
     * si aparecen combinados en la misma lista (ver print_emisor_field_list()).
     *
     * @var array<string, string>
     */
    protected static $emisor_field_labels = [
        'razon_social' => 'Razón Social: ',
        'domicilio_comercial' => 'Domicilio Comercial: ',
        'condicion_iva' => 'Condición IVA: ',
        'cuit' => 'CUIT: ',
        'ingresos_brutos' => 'Ingresos Brutos: ',
        'inicio_actividades' => 'Fecha de Inicio de Actividades: ',
        'fecha_emision' => 'Fecha de Emisión: ',
        'web' => 'Web: ',
        'telefono' => 'Teléfono: ',
        'email' => 'Email: ',
    ];

    /**
     * Campos del emisor que se imprimen con print_label_value_multiline() (soportan
     * texto largo en varias líneas). El resto usa print_label_value_auto(): el renglón simple de
     * siempre si entra, varias líneas si no (15/10/2026).
     *
     * 'condicion_iva' se agregó acá (Prompt 554) porque valores largos como
     * "Responsable inscripto" desbordaban el ancho de la columna izquierda (calculado en
     * función del tamaño del logo, ver $beside_logo_width en print_emisor_header_block())
     * cuando se imprimía con print_label_value_line(), que no hace wrap en FPDF. Este campo
     * solo aparece en el layout izquierdo del emisor (ver PdfColumnProfile::default_header_layout()),
     * por lo que el cambio no afecta el panel derecho. El resto de los campos izquierdos
     * (cuit, ingresos_brutos, fechas) son cortos por naturaleza y no tienen riesgo real de desborde.
     *
     * @var array<int, string>
     */
    protected static $emisor_multiline_fields = ['razon_social', 'domicilio_comercial', 'condicion_iva'];

    /**
     * Campos del emisor que se imprimen SIEMPRE que exista $afip_information resuelto,
     * aunque el valor resuelto sea cadena vacía (reproduce el comportamiento histórico
     * previo al header_layout, para que perfiles sin layout custom no cambien su render).
     * Los campos que NO están en esta lista (web, telefono, email, inicio_actividades,
     * y los del receptor negro) se saltean cuando su valor resuelve a vacío.
     *
     * @var array<int, string>
     */
    protected static $emisor_always_show_fields = ['razon_social', 'domicilio_comercial', 'condicion_iva', 'cuit', 'ingresos_brutos'];

    /**
     * Mapa clave => label para los campos configurables del cuadrante izquierdo
     * del bloque receptor en el remito negro (header_comercial). A diferencia de
     * los campos del emisor, estos siempre se saltean si el valor resuelve a vacío
     * (son 100% nuevos, no reproducen un comportamiento histórico previo).
     *
     * @var array<string, string>
     */
    protected static $receptor_field_labels = [
        'cliente_nombre' => 'Cliente: ',
        'cliente_telefono' => 'Teléfono: ',
        'cliente_localidad' => 'Localidad: ',
        'cliente_direccion' => 'Dirección: ',
        'cliente_cuit' => 'CUIT: ',
        'cliente_condicion_iva' => 'Condición IVA: ',
        'vendedor' => 'Vendedor: ',
        'empleado' => 'Empleado: ',
    ];

    /**
     * Familia tipográfica de la letra del comprobante (Inter = tipografía global del sistema).
     *
     * @var string
     */
    protected static $cbte_letter_font_family = 'Inter';

    /**
     * Archivo de definición FPDF para Inter Bold embebida en el cuadro central.
     *
     * @var string
     */
    protected static $cbte_letter_font_file = 'Inter-Bold.php';

    /**
     * Tamaño de la letra del comprobante en el cuadro central.
     *
     * @var int
     */
    protected static $cbte_letter_font_size = 24;

    /**
     * RGB del fondo gris claro del encabezado de columnas de ítems.
     *
     * @var array<int, int>
     */
    protected static $table_header_bg_rgb = [235, 235, 235];

    /** table_header() con la x de un diseño: aire antes de la fila y alto de la fila (mm). */
    const TABLE_HEADER_AIRE = 2;
    const TABLE_HEADER_ALTO = 7;

    /**
     * Geometría del PDF de siempre: A4 con 5 mm de margen a cada lado (el comprobante arranca en
     * x = 5 y mide 200 mm) y el encabezado arrancando en y = 5.
     */
    const GEOMETRIA_X0 = 5;
    const GEOMETRIA_ANCHO = 200;
    const GEOMETRIA_Y0 = 5;

    /** Margen interno de una celda de FPDF (1 mm con la escala en mm): Cell() escribe el texto ahí adentro. */
    const MARGEN_DE_CELDA = 1;

    /**
     * ¿La instancia declara su propia geometría? (misión diseno-pdf-configurable, 1/10/2026)
     *
     * Los PDF dibujados con un diseño de página (`SaleLayoutPdf` y `ProfileDocumentPdf` con
     * `page_layout`) imprimen en hojas y márgenes elegidos por el usuario, y declaran dos
     * propiedades públicas: `pdf_x0` (dónde arranca el comprobante) y `pdf_ancho_util` (cuánto
     * mide). `NewSalePdf` no las declara y TIENE que seguir dibujando en 5 / 200 exactos: es el PDF
     * de siempre de todos los clientes.
     *
     * Se pregunta con isset() a propósito, y no es tapar una propiedad sin inicializar (la clase de
     * error de APRENDER_NO_PARCHEAR.md): este helper recibe instancias de clases distintas y la
     * geometría es un contrato OPCIONAL de la instancia. Las clases que la declaran la inicializan
     * en su constructor.
     *
     * @param mixed $pdf
     * @return bool
     */
    protected static function tiene_geometria($pdf): bool
    {
        return isset($pdf->pdf_x0) && isset($pdf->pdf_ancho_util);
    }

    /**
     * Dónde arranca el comprobante y cuánto mide: [x0, ancho útil] en mm. Sin geometría declarada,
     * los 5 / 200 de siempre (enteros, para que el PDF de siempre salga byte a byte igual).
     *
     * @param mixed $pdf
     * @return array{0: float|int, 1: float|int}
     */
    public static function geometria($pdf): array
    {
        if (self::tiene_geometria($pdf)) {
            return [$pdf->pdf_x0, $pdf->pdf_ancho_util];
        }

        return [self::GEOMETRIA_X0, self::GEOMETRIA_ANCHO];
    }

    /**
     * Dónde arranca el encabezado (el margen de arriba): `pdf_y0` si la instancia lo declara, si no
     * los 5 mm de siempre.
     *
     * @param mixed $pdf
     * @return float|int
     */
    protected static function y_inicial($pdf)
    {
        return isset($pdf->pdf_y0) ? $pdf->pdf_y0 : self::GEOMETRIA_Y0;
    }

    /**
     * Vuelve los márgenes izquierdo y derecho a los del comprobante después de un Write() con
     * márgenes temporales (print_label_value_multiline). Sin geometría declarada, los 5 mm fijos
     * de siempre (literales, como antes: el PDF de siempre no cambia ni en un decimal).
     *
     * @param mixed $pdf
     * @return void
     */
    protected static function restaurar_margenes($pdf): void
    {
        if (!self::tiene_geometria($pdf)) {
            $pdf->SetLeftMargin(5);
            $pdf->SetRightMargin(5);

            return;
        }

        $pdf->SetLeftMargin($pdf->pdf_x0);
        $pdf->SetRightMargin($pdf->GetPageWidth() - $pdf->pdf_x0 - $pdf->pdf_ancho_util);
    }

    /**
     * Dibuja el header fiscal completo estilo comprobante ARCA/AFIP.
     *
     * @param mixed $pdf Instancia FPDF (NewSalePdf).
     * @param mixed $afip_ticket Ticket AFIP con relaciones cargadas.
     * @param mixed $sale Venta asociada al comprobante.
     * @param mixed $user Usuario emisor del comprobante.
     * @param array<string, mixed> $layout header_layout efectivo (guardado en el perfil o el
     *     default por código), ya pasado por enforce_fiscal_required_fields() por el caller
     *     (NewSalePdf::Header()) para garantizar que los campos fiscales obligatorios estén.
     * @param array<string, mixed> $options Opciones opcionales (aditivas: quien no las pasa imprime
     *     lo de siempre). 'sin_receptor' => true no dibuja el bloque del cliente: en un diseño con
     *     cajas (SaleLayoutPdf) ese bloque es un bloque fijo de la zona de arriba y lo dibuja el
     *     motor de cajas con receptor_fiscal().
     * @return void
     */
    public static function header($pdf, $afip_ticket, $sale, $user, $layout, $options = []): void
    {
        /**
         * Información fiscal del emisor: en perfil fiscal siempre sale del ticket
         * (resolve_emisor_afip_information() aplica la cadena completa solo cuando
         * no hay ticket, ver header_comercial()).
         */
        $afip_information = self::resolve_emisor_afip_information($afip_ticket, $sale, $user);

        /**
         * Posición inicial del header fiscal: la esquina del comprobante (5, 5 en el PDF de
         * siempre; la de la hoja elegida en un diseño con cajas).
         */
        list($x0, $ancho) = self::geometria($pdf);
        $pdf->x = $x0;
        $pdf->y = self::y_inicial($pdf);

        /**
         * Banda superior "ORIGINAL" a ancho completo (mismo tamaño que los demás renglones).
         * Exclusiva del comprobante fiscal: el header comercial (header_comercial) no la imprime.
         */
        $pdf->SetFont('Arial', 'B', self::$header_row_font_size);
        $pdf->Cell($ancho, 8, 'ORIGINAL', 1, 1, 'C');

        /**
         * Fecha de emisión: actual si el perfil fuerza use_current_date, si no la
         * fecha de creación del comprobante AFIP (misma regla que antes del refactor).
         */
        $emission_date = (!empty($pdf->use_current_date)) ? now() : $afip_ticket->created_at;

        /**
         * Mapa clave => valor de todos los campos del emisor resueltos para este render
         * (identidad fiscal + datos del comprobante + contacto del negocio). El layout
         * decide cuáles y en qué orden se imprimen; acá solo se resuelven los valores.
         */
        $field_values = self::build_emisor_field_values($afip_information, $user, $sale, $afip_ticket, $emission_date);

        /**
         * Descriptor fiscal: el logo es lo único "libre" fuera del layout (con fallback
         * a 35mm, valor histórico). El resto del contenido de los cuadrantes viene de
         * $layout['emisor']['izquierda']/['derecha'] resuelto por el caller.
         */
        $descriptor = [
            'user' => $user,
            /**
             * Sucursal desde la que se vendió: define el logo del comprobante
             * (resolve_logo_url). Vale también para el fiscal — decisión de Lucas
             * del 11/8/2026: el logo por sucursal aplica a las facturas AFIP.
             */
            'address' => $sale->address,
            'letra' => (string) $afip_ticket->cbte_letra,
            'mostrar_cod' => true,
            'cod' => self::left_pad((string) $afip_ticket->cbte_tipo, 2),
            'logo_size' => (!empty($pdf->logo_size_mm) ? (int) $pdf->logo_size_mm : 35),
            'right_title' => self::get_tipo_comprobante_label($afip_ticket, $sale),
            'layout_izquierda' => isset($layout['emisor']['izquierda']) ? $layout['emisor']['izquierda'] : [],
            'layout_derecha' => isset($layout['emisor']['derecha']) ? $layout['emisor']['derecha'] : [],
            'field_values' => $field_values,
            /** Keys cuyo valor va en negrita (header_layout.bold, misión pdf-negrita-perfil). */
            'bold_keys' => PdfNegritaHelper::header_bold_keys($layout),
        ];

        /**
         * Bloque unificado emisor: dos recuadros laterales + letra centrada (modelo AFIP).
         */
        self::print_emisor_header_block($pdf, $descriptor);

        /**
         * Bloque de datos del receptor cuando la venta tiene cliente. Fijo: en perfiles
         * fiscales el receptor no es configurable (requisito fiscal), a diferencia del
         * remito negro (ver header_comercial() / print_receptor_block_comercial()).
         * Con 'sin_receptor' lo dibuja el diseño con cajas (bloque fijo afip_receptor).
         */
        if (!is_null(InvoiceRecipientHelper::printable_client($afip_ticket, $sale)) && empty($options['sin_receptor'])) {
            $pdf->y += 2;
            self::print_receptor_block($pdf, $sale, null, $afip_ticket);
            $pdf->y += 2;
        }
    }

    /**
     * El bloque del receptor de la factura (CUIT o DNI, condición frente al IVA, condición de
     * venta, nombre y domicilio), tal cual lo dibuja el encabezado fiscal, en la posición y actual
     * y a lo ancho de la geometría de la instancia. Es el bloque fijo `afip_receptor` del diseño
     * con cajas. Sin cliente no dibuja nada (como el encabezado de siempre).
     *
     * @param mixed $pdf
     * @param mixed $sale
     * @param float|null $alto_minimo Alto mínimo del recuadro (diseño con cajas).
     * @param mixed $afip_ticket Comprobante que se imprime (opcional): si se facturó a un tercero, el bloque
     *     dibuja a ese tercero (foto del ticket) en vez del cliente de la venta.
     * @return void
     */
    public static function receptor_fiscal($pdf, $sale, $alto_minimo = null, $afip_ticket = null): void
    {
        if (is_null(InvoiceRecipientHelper::printable_client($afip_ticket, $sale))) {
            return;
        }

        self::print_receptor_block($pdf, $sale, $alto_minimo, $afip_ticket);
    }

    /**
     * Alto aproximado (por arriba) del bloque del receptor de la factura, sin dibujarlo. Se usa
     * solo para MEDIR una zona del diseño con cajas antes de dibujarla; al dibujar, el alto real
     * es el que deja print_receptor_block(). Por arriba a propósito: mide el rótulo y el valor del
     * nombre y del domicilio en negrita (más ancha que la letra normal con que sale el valor).
     *
     * @param mixed $pdf
     * @param mixed $sale
     * @param mixed $afip_ticket Comprobante que se imprime (opcional): con tercero se mide al tercero.
     * @return float 0 si la venta no tiene cliente (no se dibuja nada).
     */
    public static function estimate_receptor_height($pdf, $sale, $afip_ticket = null): float
    {
        $client = InvoiceRecipientHelper::printable_client($afip_ticket, $sale);

        if (is_null($client)) {
            return 0;
        }

        list(, $block_width) = self::geometria($pdf);
        $column_width = $block_width / 2 - 2;

        $pdf->SetFont('Arial', 'B', 9);

        /**
         * Columna izquierda: documento, condición IVA (si tiene) y condición de venta, de a 4 mm
         * (con geometría declarada cortan en varias líneas: print_label_value_fit()).
         */
        $left_lines = self::estimate_lines($pdf, 'CUIT: '.trim((string) $client->cuit).trim((string) $client->dni), $column_width)
            + (is_null($client->iva_condition) ? 0 : self::estimate_lines($pdf, 'Condición frente al IVA: '.(string) $client->iva_condition->name, $column_width))
            + self::estimate_lines($pdf, 'Condición de venta: Cuenta corriente', $column_width);

        /** Columna derecha: dos rótulo + valor que pueden ocupar varias líneas (Write con wrap). */
        $right_lines = self::estimate_lines($pdf, 'Apellido y Nombre / Razón Social: '.(string) $client->name, $column_width)
            + self::estimate_lines($pdf, 'Domicilio Comercial: '.(string) $client->address, $column_width);

        /** 2 mm arriba y 2 mm abajo, igual que print_receptor_block(). */
        return 2 + (max($left_lines, $right_lines) * 4) + 2;
    }

    /**
     * Cantidad de líneas que ocupa un texto en un ancho con la fuente actual, cortando en los
     * espacios (por arriba: mide el texto UTF-8 tal cual, un acento cuenta doble).
     *
     * @param mixed  $pdf
     * @param string $text
     * @param float  $width
     * @return int
     */
    protected static function estimate_lines($pdf, $text, $width): int
    {
        /**
         * 🔴 Con un ancho ≤ 0 el corte por letras de abajo no termina nunca: restarle a la palabra
         * un ancho ≤ 0 no la achica. Pasa con una hoja degenerada (ancho útil de 4 mm o menos: la
         * API acepta papel de 20 mm con margen de 10). Ahí cada palabra va en su línea, sin bucle.
         */
        if ($width <= 0) {
            return max(1, count(preg_split('/\s+/', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY)));
        }

        $lines = 1;
        $current = 0;
        $space = $pdf->GetStringWidth(' ');

        foreach (explode(' ', (string) $text) as $word) {
            $word_width = $pdf->GetStringWidth($word);

            if ($current > 0 && $current + $space + $word_width > $width) {
                $lines++;
                $current = 0;
            }

            /** Una palabra más larga que la columna ocupa varias líneas (Write la corta por letras). */
            while ($word_width > $width) {
                $lines++;
                $word_width -= $width;
            }

            $current += ($current > 0 ? $space : 0) + $word_width;
        }

        return $lines;
    }

    /**
     * Dibuja el header comercial (remito no fiscal), compartiendo el mismo diseño
     * y el mismo código de render que el header fiscal (print_emisor_header_block),
     * pero sin banda "ORIGINAL", sin línea "COD. NN" en el recuadro de letra, y con
     * los datos del comprobante (N° de Comprobante = sale->num, fecha de creación de
     * la venta) en lugar de los datos exclusivos de AFIP (Punto de Venta, Factura Nro).
     *
     * @param mixed $pdf Instancia FPDF (NewSalePdf).
     * @param mixed $sale Venta asociada.
     * @param mixed $user Usuario emisor (dueño del negocio).
     * @param array<string, mixed> $layout header_layout efectivo (guardado en el perfil o el
     *     default por código), resuelto por el caller (NewSalePdf::Header()).
     * @param array<string, mixed>|null $current_acount_data Cuenta corriente para el cuadrante derecho del cliente.
     * @param array<string, mixed> $options Opciones opcionales. 'right_title': el título que se
     *     imprime a la derecha del encabezado ('Comprobante' si no viene, que es lo que imprime el remito).
     *     Lo usa ProfileDocumentPdf para decir "Presupuesto" o "Pedido online". 'sin_receptor' => true:
     *     no dibuja el bloque del cliente (en un diseño con cajas los datos del cliente los ponen las
     *     cajas). Las dos son aditivas: quien no las pasa (NewSalePdf) imprime exactamente lo de siempre.
     * @return void
     */
    public static function header_comercial($pdf, $sale, $user, $layout, $current_acount_data = null, $options = []): void
    {
        /**
         * Posición inicial, igual que el header fiscal: la esquina del comprobante.
         */
        list($x0) = self::geometria($pdf);
        $pdf->x = $x0;
        $pdf->y = self::y_inicial($pdf);

        /**
         * Fecha de emisión: actual si el perfil fuerza use_current_date, si no la
         * fecha de creación de la venta (no hay ticket AFIP en este camino).
         */
        $fecha = (!empty($pdf->use_current_date)) ? now() : $sale->created_at;

        /**
         * Identidad fiscal del emisor por sucursal: primero la default_afip_information
         * de la dirección de la venta (si existe), si no la del dueño (user). Acá no hay
         * afip_ticket (remito negro), por eso se pasa null a resolve_emisor_afip_information().
         */
        $afip_information = self::resolve_emisor_afip_information(null, $sale, $user);

        /**
         * Mapa clave => valor de los campos del emisor para este render (sin afip_ticket:
         * el número de comprobante sale de sale->num y no hay punto_venta involucrado).
         */
        $field_values = self::build_emisor_field_values($afip_information, $user, $sale, null, $fecha);

        /**
         * Descriptor comercial: mismo layout visual que el fiscal, pero con letra 'X' sin
         * código y sin datos exclusivos de AFIP. El contenido de los cuadrantes viene de
         * $layout['emisor']['izquierda']/['derecha'].
         */
        $descriptor = [
            'user' => $user,
            /** Sucursal de la venta: define el logo, igual que en el header fiscal. */
            'address' => $sale->address,
            'letra' => 'X',
            'mostrar_cod' => false,
            'cod' => '',
            'logo_size' => (!empty($pdf->logo_size_mm) ? (int) $pdf->logo_size_mm : 35),
            'right_title' => (isset($options['right_title']) && $options['right_title'] !== '')
                ? (string) $options['right_title']
                : 'Comprobante',
            'layout_izquierda' => isset($layout['emisor']['izquierda']) ? $layout['emisor']['izquierda'] : [],
            'layout_derecha' => isset($layout['emisor']['derecha']) ? $layout['emisor']['derecha'] : [],
            'field_values' => $field_values,
            /** Keys cuyo valor va en negrita (header_layout.bold, misión pdf-negrita-perfil). */
            'bold_keys' => PdfNegritaHelper::header_bold_keys($layout),
        ];

        self::print_emisor_header_block($pdf, $descriptor);

        /**
         * Bloque de datos del receptor cuando la venta tiene cliente. A diferencia del
         * fiscal (fijo), el cuadrante izquierdo del remito negro es configurable vía
         * $layout['receptor']['izquierda'] (cliente + vendedor/empleado).
         * Con 'sin_receptor' no se dibuja: en un diseño con cajas los datos del cliente los ponen las cajas.
         */
        if (!is_null($sale->client) && empty($options['sin_receptor'])) {
            $pdf->y += 2;
            self::print_receptor_block_comercial($pdf, $sale, $layout, $current_acount_data);
            $pdf->y += 2;
        }
    }

    /**
     * Encabezado de columnas del detalle de ítems con fondo gris claro.
     *
     * Con `$x0` null es el de siempre (`PdfHelper::tableHeader()`, que arranca en x = 5). Con un
     * `$x0` es el MISMO dibujo arrancando en esa x: lo usan los diseños con cajas, cuya hoja y cuyo
     * margen elige el usuario. Se replica acá en vez de tocar `PdfHelper` porque ese archivo es
     * código común (CommonLaravel) que comparten otros PDF.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param array<string|int, mixed> $fields Columnas label => ancho.
     * @param float|null $x0 Dónde arranca la tabla (null = el de siempre).
     * @return void
     */
    public static function table_header($pdf, $fields, $x0 = null): void
    {
        if (is_null($x0)) {
            PdfHelper::tableHeader(
                $pdf,
                $fields,
                10,
                2,
                self::$table_header_bg_rgb
            );

            return;
        }

        /** Mismos pasos que PdfHelper::tableHeader($pdf, $fields, 10, 2, gris), con la x del diseño. */
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->x = $x0;
        $pdf->y += self::TABLE_HEADER_AIRE;
        $pdf->SetLineWidth(.4);
        $pdf->SetFillColor(self::$table_header_bg_rgb[0], self::$table_header_bg_rgb[1], self::$table_header_bg_rgb[2]);

        foreach ($fields as $text => $width) {
            $pdf->Cell($width, self::TABLE_HEADER_ALTO, $text, 1, 0, 'C', true);
        }

        $pdf->SetFillColor(255, 255, 255);
        $pdf->y += self::TABLE_HEADER_ALTO;
        $pdf->x = $x0;
    }

    /**
     * Alto que ocupa table_header() con la x de un diseño (aire + fila). Lo usan los PDF con diseño
     * de página para decidir, ANTES de dibujar, si debajo de la zona de arriba entra un renglón.
     *
     * @return float
     */
    public static function alto_de_table_header(): float
    {
        return self::TABLE_HEADER_AIRE + self::TABLE_HEADER_ALTO;
    }

    /**
     * Geometría del header (fiscal o comercial): paneles laterales y cuadro de letra centrado.
     * Recibe el ancho del cuadro de letra y el tamaño del logo ya resueltos por el caller,
     * para poder compartir esta geometría entre el header fiscal y el comercial.
     *
     * @param mixed $pdf Instancia FPDF (no se usa para medir; se mantiene por consistencia de firma).
     * @param float $letter_width Ancho ya calculado del cuadro central de letra (ver get_letter_box_width).
     * @param int $logo_size Tamaño del logo en mm (resuelto por el caller: perfil -> dueño -> 35).
     * @return array<string, float|int>
     */
    protected static function get_header_layout($pdf, $letter_width, $logo_size): array
    {
        /**
         * Márgenes y ancho útil del comprobante (coherente con el resto del PDF): 5 / 200 en el
         * PDF de siempre, la geometría de la hoja elegida en un diseño con cajas.
         */
        list($page_left, $page_width) = self::geometria($pdf);
        $page_right = $page_left + $page_width;

        /**
         * Cuadro central de letra del comprobante, centrado horizontalmente.
         * El ancho se ajusta al contenido (letra + código) con padding mínimo.
         */
        $letter_height = 16;
        $letter_x = $page_left + ($page_width - $letter_width) / 2;

        /**
         * Eje vertical central del comprobante (mitad del ancho útil).
         */
        $center_x = $page_left + ($page_width / 2);

        /**
         * Paneles de contenido: a cada lado del cuadro de letra (sin solaparse con él).
         */
        $left_panel_x = $page_left;
        $left_panel_width = $letter_x - $page_left;
        $right_panel_x = $letter_x + $letter_width;
        $right_panel_width = $page_right - $right_panel_x;

        return [
            'page_left' => $page_left,
            'page_width' => $page_width,
            'page_right' => $page_right,
            'center_x' => $center_x,
            'letter_x' => $letter_x,
            'letter_width' => $letter_width,
            'letter_height' => $letter_height,
            'left_panel_x' => $left_panel_x,
            'left_panel_width' => $left_panel_width,
            'right_panel_x' => $right_panel_x,
            'right_panel_width' => $right_panel_width,
            'inner_pad' => 2,
            'logo_size' => $logo_size,
        ];
    }

    /**
     * Calcula el ancho mínimo del cuadro central según la letra (y, si corresponde, el
     * código AFIP) a imprimir. Cuando $mostrar_cod es false (header comercial) el ancho
     * se calcula solo con la letra, dando un recuadro más chico que el fiscal.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param string $letra Letra del comprobante ('A', 'B', 'X', etc).
     * @param string $cod Código de comprobante ya formateado (ej. '01'), ignorado si $mostrar_cod es false.
     * @param bool $mostrar_cod Si true, el ancho también considera el texto "COD. NN".
     * @return float Ancho del cuadro en mm.
     */
    protected static function get_letter_box_width($pdf, $letra, $cod, $mostrar_cod): float
    {
        /**
         * Tipografías del cuadro central (deben coincidir con print_header_letter_zone).
         */
        $letter_font_size = self::$cbte_letter_font_size;
        $cod_font_size = 7;
        /**
         * Padding horizontal mínimo a cada lado del contenido.
         */
        $horizontal_pad = 1;

        self::register_cbte_letter_font($pdf);
        $pdf->SetFont(self::$cbte_letter_font_family, 'B', $letter_font_size);
        $letter_text_width = $pdf->GetStringWidth((string) $letra);

        /**
         * Ancho útil = el mayor entre letra y código (solo si se muestra el código),
         * más padding simétrico. Sin código, el cuadro se ajusta solo a la letra.
         */
        $content_width = $letter_text_width;

        if ($mostrar_cod) {
            $pdf->SetFont('Arial', '', $cod_font_size);
            $cod_text_width = $pdf->GetStringWidth('COD. '.$cod);
            $content_width = max($letter_text_width, $cod_text_width);
        }

        return $content_width + ($horizontal_pad * 2);
    }

    /**
     * Registra la fuente Inter Bold embebida para la letra del comprobante AFIP.
     *
     * @param mixed $pdf Instancia FPDF.
     * @return void
     */
    protected static function register_cbte_letter_font($pdf): void
    {
        $pdf->AddFont(self::$cbte_letter_font_family, 'B', self::$cbte_letter_font_file);
    }

    /**
     * Imprime una línea con label en negrita y valor en peso normal.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param string $label Texto del label (incluir ":" al final).
     * @param string $value Valor a mostrar.
     * @param float $x Posición X inicial.
     * @param float $width Ancho total de la línea.
     * @param int $font_size Tamaño de fuente.
     * @param int $line_height Alto de línea.
     * @param string $value_style Estilo FPDF del VALOR: '' (normal, lo de siempre) o 'B' (negrita pedida
     *     en el perfil, misión pdf-negrita-perfil). El rótulo es siempre negrita.
     * @return void
     */
    protected static function print_label_value_line($pdf, $label, $value, $x, $width, $font_size = 9, $line_height = 4, $value_style = ''): void
    {
        $pdf->x = $x;
        $pdf->SetFont('Arial', 'B', $font_size);
        $label_width = $pdf->GetStringWidth($label);
        $pdf->Cell($label_width, $line_height, $label, 0, 0, 'L');

        $pdf->SetFont('Arial', $value_style, $font_size);
        $value_width = $width - $label_width;
        if ($value_width > 0) {
            $pdf->Cell($value_width, $line_height, (string) $value, 0, 1, 'L');
        } else {
            $pdf->Ln($line_height);
        }
    }

    /**
     * Renglón rótulo + valor que en un diseño con cajas corta siempre en varias líneas
     * (print_label_value_multiline()): en una hoja angosta (A5) "Condición frente al IVA:
     * Responsable inscripto" se metía en la columna de al lado. En el PDF de siempre es el renglón
     * de siempre cuando entra, y corta solo cuando no (print_label_value_auto()).
     *
     * @param mixed  $pdf
     * @param string $label
     * @param string $value
     * @param float  $x
     * @param float  $width
     * @param int    $font_size
     * @param int    $line_height
     * @return void
     */
    protected static function print_label_value_fit($pdf, $label, $value, $x, $width, $font_size = 9, $line_height = 4, $value_style = ''): void
    {
        if (self::tiene_geometria($pdf)) {
            self::print_label_value_multiline($pdf, $label, $value, $x, $width, $font_size, $line_height, $value_style);

            return;
        }

        self::print_label_value_auto($pdf, $label, $value, $x, $width, $font_size, $line_height, $value_style);
    }

    /**
     * Renglón rótulo + valor que corta línea solo cuando no entra en su ancho (pedido de Lucas,
     * 15/10/2026: en el comprobante de Masquito el mail del emisor se metía en el cuadrante de la
     * derecha).
     *
     * - Si entra, es print_label_value_line() tal cual: el PDF de un negocio con textos que entran
     *   sale exactamente igual que antes.
     * - Si no entra, es print_label_value_multiline(): corta en los espacios y una palabra más
     *   larga que la columna (un mail, una web) va al renglón siguiente y, si tampoco entra, se
     *   corta por letras. Deja $pdf->y debajo del último renglón, así el bloque que lo contiene
     *   crece y todo lo que sigue se corre.
     *
     * @param mixed  $pdf
     * @param string $label
     * @param string $value
     * @param float  $x
     * @param float  $width
     * @param int    $font_size
     * @param int    $line_height
     * @param string $value_style '' (valor normal, lo de siempre) o 'B' (valor en negrita).
     * @return void
     */
    protected static function print_label_value_auto($pdf, $label, $value, $x, $width, $font_size = 9, $line_height = 4, $value_style = ''): void
    {
        if (self::label_value_fits($pdf, $label, $value, $width, $font_size, $value_style)) {
            self::print_label_value_line($pdf, $label, $value, $x, $width, $font_size, $line_height, $value_style);

            return;
        }

        self::print_label_value_multiline($pdf, $label, $value, $x, $width, $font_size, $line_height, $value_style);
    }

    /**
     * ¿El rótulo (negrita) y el valor entran en un renglón de $width, como los dibuja
     * print_label_value_line()? Esa rutina escribe el valor 1 mm (el margen de celda de FPDF)
     * después del final del rótulo, por eso se suma. Se mide como se imprime (ancho_impreso()).
     *
     * @param mixed  $pdf
     * @param string $label
     * @param string $value
     * @param float  $width
     * @param int    $font_size
     * @param string $value_style '' (valor normal) o 'B': el valor se mide con la fuente con la que se imprime.
     * @return bool
     */
    protected static function label_value_fits($pdf, $label, $value, $width, $font_size = 9, $value_style = ''): bool
    {
        $pdf->SetFont('Arial', 'B', $font_size);
        /** El rótulo se mide como lo mide print_label_value_line(): ahí empieza el valor. */
        $label_width = $pdf->GetStringWidth($label);

        $pdf->SetFont('Arial', $value_style, $font_size);
        $value_width = self::ancho_impreso($pdf, (string) $value);

        return $label_width + $value_width + self::MARGEN_DE_CELDA <= $width;
    }

    /**
     * Ancho de un texto tal como sale impreso, con la fuente actual. El Cell() de este FPDF pasa el
     * texto por utf8_decode() antes de dibujarlo, pero GetStringWidth() mide los bytes UTF-8: una
     * letra con tilde mediría el doble de lo que ocupa, y un renglón que entra se cortaría de más.
     *
     * @param mixed  $pdf
     * @param string $texto
     * @return float
     */
    protected static function ancho_impreso($pdf, $texto)
    {
        return $pdf->GetStringWidth(utf8_decode((string) $texto));
    }

    /**
     * Rótulo + valor que no entra en un renglón: el rótulo en negrita con el principio del valor y
     * el resto en los renglones de abajo, todos dentro de $width. Deja $pdf->y debajo del último.
     *
     * Por qué no Write(): Write() corta solo en los espacios, y una palabra sin espacios que no
     * entra en lo que queda del renglón (un mail) la manda entera abajo, dejando el rótulo solo, y
     * si tampoco entra ahí la parte por letras donde caiga ("...reparaciones.c" / "om.ar").
     *
     * @param mixed  $pdf
     * @param string $label
     * @param string $value
     * @param float  $x
     * @param float  $width
     * @param int    $font_size
     * @param int    $line_height
     * @param string $value_style '' (valor normal) o 'B' (valor en negrita; el corte en renglones se mide igual).
     * @return void
     */
    protected static function print_label_value_wrapped($pdf, $label, $value, $x, $width, $font_size = 9, $line_height = 4, $value_style = ''): void
    {
        $pdf->SetFont('Arial', 'B', $font_size);
        /** El rótulo se mide como lo mide print_label_value_line(): ahí empieza el valor. */
        $label_width = $pdf->GetStringWidth($label);

        /** Cada Cell() escribe 1 mm adentro de cada borde: el texto tiene el ancho menos esos dos. */
        $ancho_resto = $width - 2 * self::MARGEN_DE_CELDA;
        $ancho_primera = $ancho_resto - $label_width;

        /** Una columna en la que ni el rótulo entra: como antes, con Write(). */
        if ($ancho_primera <= 0) {
            self::print_label_value_write($pdf, $label, $value, $x, $width, $font_size, $line_height, $value_style);

            return;
        }

        $pdf->SetFont('Arial', $value_style, $font_size);
        $renglones = self::partir_texto($pdf, (string) $value, $ancho_primera, $ancho_resto);

        foreach ($renglones as $indice => $texto) {
            $pdf->x = $x;

            if ($indice === 0) {
                $pdf->SetFont('Arial', 'B', $font_size);
                $pdf->Cell($label_width, $line_height, $label, 0, 0, 'L');
                $pdf->SetFont('Arial', $value_style, $font_size);
                $pdf->Cell($width - $label_width, $line_height, $texto, 0, 1, 'L');

                continue;
            }

            $pdf->Cell($width, $line_height, $texto, 0, 1, 'L');
        }

        $pdf->x = $x;
    }

    /**
     * Parte un texto en renglones con la fuente actual: el primero de $ancho_primera (lo que deja el
     * rótulo) y el resto de $ancho_resto. Corta en los espacios y también después de una @, un
     * punto, una barra, un guion, una coma o un punto y coma, que es por donde se lee bien un mail,
     * una web o un teléfono; pero no si lo que sigue es un dígito, para no partir una fecha
     * (01/01/2020), un importe ($163.420,40) ni un CUIT. Un pedazo sin ningún corte posible que no
     * entra en un renglón entero se parte por letras (sin romper una letra con tilde).
     *
     * @param mixed  $pdf
     * @param string $texto
     * @param float  $ancho_primera
     * @param float  $ancho_resto
     * @return array<int, string> Al menos un renglón (vacío si el texto lo es).
     */
    protected static function partir_texto($pdf, $texto, $ancho_primera, $ancho_resto): array
    {
        /**
         * Un texto que no es UTF-8 válido hace fallar las expresiones con /u: se corta igual, por
         * bytes y con lo que Cell() dibujaría de él.
         */
        $utf8_valido = preg_match('//u', $texto) === 1;

        $pedazos = $utf8_valido
            ? preg_split('/(?<=\s|@|_|;)|(?<=[\/\-.,])(?!\d)/u', $texto, -1, PREG_SPLIT_NO_EMPTY)
            : [$texto];

        $renglones = [];
        $actual = '';
        $ancho = $ancho_primera;

        foreach ($pedazos as $pedazo) {
            if (self::ancho_impreso($pdf, rtrim($actual.$pedazo)) <= $ancho) {
                $actual .= $pedazo;

                continue;
            }

            if (trim($actual) !== '') {
                /** El pedazo no entra: el renglón se cierra y el pedazo arranca el siguiente. */
                $renglones[] = rtrim($actual);
                $actual = '';
                $ancho = $ancho_resto;
                $pedazo = ltrim($pedazo);
            } elseif (empty($renglones)) {
                $primera_letra = $utf8_valido ? mb_substr($pedazo, 0, 1, 'UTF-8') : substr($pedazo, 0, 1);

                if (self::ancho_impreso($pdf, rtrim($pedazo)) <= $ancho_resto
                    || self::ancho_impreso($pdf, $primera_letra) > $ancho_primera) {
                    /**
                     * Al lado del rótulo no entra ni el primer pedazo: si entra en un renglón entero
                     * va abajo entero (partirlo por letras se lee peor), y si al lado del rótulo no
                     * entra ni una letra, también va abajo. El rótulo queda solo.
                     */
                    $renglones[] = '';
                    $ancho = $ancho_resto;
                }
            }

            /** Un pedazo que no entra ni en un renglón entero: por letras, lo que entre en cada uno. */
            while (self::ancho_impreso($pdf, rtrim($pedazo)) > $ancho) {
                $letras = $utf8_valido ? preg_split('//u', $pedazo, -1, PREG_SPLIT_NO_EMPTY) : str_split($pedazo);
                $prefijo = '';

                foreach ($letras as $letra) {
                    if (self::ancho_impreso($pdf, $prefijo.$letra) > $ancho) {
                        break;
                    }

                    $prefijo .= $letra;
                }

                /** Ni una letra entra (columna degenerada): va una igual, para que el bucle termine. */
                if ($prefijo === '') {
                    $prefijo = $letras[0];
                }

                $renglones[] = $prefijo;
                $pedazo = (string) substr($pedazo, strlen($prefijo));
                $ancho = $ancho_resto;
            }

            $actual = $pedazo;
        }

        $renglones[] = rtrim($actual);

        return $renglones;
    }

    /**
     * Imprime label en negrita y valor con wrap correcto para textos extensos.
     *
     * Usa Write() con márgenes temporales para que cualquier salto de línea
     * del valor comience desde $x (borde izquierdo de la columna de texto),
     * no desde una posición indentada bajo el label.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param string $label Texto del label (incluir ":" al final).
     * @param string $value Valor a mostrar (puede ocupar varias líneas).
     * @param float $x Posición X inicial de la columna de texto.
     * @param float $width Ancho total disponible de la columna.
     * @param int $font_size Tamaño de fuente.
     * @param int $line_height Alto de línea.
     * @param string $value_style '' (valor normal, lo de siempre) o 'B' (valor en negrita).
     * @return void
     */
    protected static function print_label_value_multiline($pdf, $label, $value, $x, $width, $font_size = 9, $line_height = 4, $value_style = ''): void
    {
        /**
         * Lo que entra en un renglón sale exactamente como siempre (Write). Lo que no entra lo corta
         * print_label_value_wrapped(), que corta un mail o una web después de la @, el punto o la
         * barra en vez de partirlos por la mitad de una palabra (15/10/2026).
         */
        if (!self::label_value_fits($pdf, $label, $value, $width, $font_size, $value_style)) {
            self::print_label_value_wrapped($pdf, $label, $value, $x, $width, $font_size, $line_height, $value_style);

            return;
        }

        self::print_label_value_write($pdf, $label, $value, $x, $width, $font_size, $line_height, $value_style);
    }

    /**
     * Rótulo + valor con Write() y márgenes temporales: lo que hacía print_label_value_multiline()
     * hasta el 15/10/2026. Queda para el renglón que entra (sale igual que siempre) y para el caso
     * raro en que ni el rótulo entra en la columna.
     *
     * @param mixed  $pdf
     * @param string $label
     * @param string $value
     * @param float  $x
     * @param float  $width
     * @param int    $font_size
     * @param int    $line_height
     * @param string $value_style '' (valor normal) o 'B' (valor en negrita).
     * @return void
     */
    protected static function print_label_value_write($pdf, $label, $value, $x, $width, $font_size = 9, $line_height = 4, $value_style = ''): void
    {
        /**
         * Establecer márgenes temporales para que Write() haga el wrap desde $x.
         * El margen derecho se calcula para que el texto no supere $x + $width.
         * El ancho total de página en A4 es 210mm; los márgenes del PDF son 5mm.
         */
        $page_total_width = $pdf->GetPageWidth();
        $pdf->SetLeftMargin($x);
        $pdf->SetRightMargin($page_total_width - $x - $width);
        $pdf->x = $x;

        $pdf->SetFont('Arial', 'B', $font_size);
        $pdf->Write($line_height, $label);

        $pdf->SetFont('Arial', $value_style, $font_size);
        $pdf->Write($line_height, (string) $value);

        $pdf->Ln($line_height);

        /**
         * Restaurar márgenes a los del comprobante (5mm a cada lado en el PDF de siempre; los de la
         * geometría de la hoja en un diseño con cajas).
         */
        self::restaurar_margenes($pdf);
    }

    /**
     * Imprime dos pares label/valor en el mismo renglón dentro de un ancho dado.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param string $label_a Primer label (incluir ":" al final).
     * @param string $value_a Primer valor.
     * @param string $label_b Segundo label (incluir ":" al final).
     * @param string $value_b Segundo valor.
     * @param float $x Posición X inicial.
     * @param float $width Ancho total del renglón.
     * @param int $font_size Tamaño de fuente.
     * @param int $line_height Alto de línea.
     * @param string $style_a Estilo del primer valor: '' (normal) o 'B' (negrita).
     * @param string $style_b Estilo del segundo valor: '' (normal) o 'B' (negrita).
     * @return void
     */
    protected static function print_label_value_pair_line(
        $pdf,
        $label_a,
        $value_a,
        $label_b,
        $value_b,
        $x,
        $width,
        $font_size = 9,
        $line_height = 4,
        $style_a = '',
        $style_b = ''
    ): void {
        /**
         * Mitad izquierda: primer par label/valor (p. ej. Punto de Venta).
         */
        $half_width = $width / 2;

        $pdf->x = $x;
        $pdf->SetFont('Arial', 'B', $font_size);
        $label_a_width = $pdf->GetStringWidth($label_a);
        $pdf->Cell($label_a_width, $line_height, $label_a, 0, 0, 'L');

        $pdf->SetFont('Arial', $style_a, $font_size);
        $value_a_width = $half_width - $label_a_width;
        if ($value_a_width > 0) {
            $pdf->Cell($value_a_width, $line_height, (string) $value_a, 0, 0, 'L');
        }

        /**
         * Mitad derecha: segundo par label/valor (p. ej. Comp. Nro).
         */
        $pdf->SetFont('Arial', 'B', $font_size);
        $label_b_width = $pdf->GetStringWidth($label_b);
        $pdf->Cell($label_b_width, $line_height, $label_b, 0, 0, 'L');

        $pdf->SetFont('Arial', $style_b, $font_size);
        $value_b_width = $width - ($pdf->x - $x) - $label_b_width;
        if ($value_b_width > 0) {
            $pdf->Cell($value_b_width, $line_height, (string) $value_b, 0, 1, 'L');
        } else {
            $pdf->Cell(0, $line_height, (string) $value_b, 0, 1, 'L');
        }
    }

    /**
     * ¿El par "rótulo: valor / rótulo: valor" entra en un renglón partido al medio, como lo dibuja
     * print_label_value_pair_line()? Cada mitad tiene que contener su rótulo (negrita) y su valor.
     *
     * @param mixed  $pdf
     * @param string $label_a
     * @param string $value_a
     * @param string $label_b
     * @param string $value_b
     * @param float  $width
     * @param string $style_a Estilo del primer valor ('' o 'B'): se mide con la fuente con la que se imprime.
     * @param string $style_b Estilo del segundo valor ('' o 'B').
     * @return bool
     */
    protected static function pair_line_fits($pdf, $label_a, $value_a, $label_b, $value_b, $width, $style_a = '', $style_b = ''): bool
    {
        $pdf->SetFont('Arial', 'B', self::$header_row_font_size);
        $label_a_width = $pdf->GetStringWidth($label_a);
        $label_b_width = $pdf->GetStringWidth($label_b);

        $pdf->SetFont('Arial', $style_a, self::$header_row_font_size);
        $value_a_width = $pdf->GetStringWidth((string) $value_a);

        /** Solo se vuelve a elegir la fuente si el segundo valor tiene otro estilo (sin negrita: una sola vez, como siempre). */
        if ($style_b !== $style_a) {
            $pdf->SetFont('Arial', $style_b, self::$header_row_font_size);
        }

        $value_b_width = $pdf->GetStringWidth((string) $value_b);

        return ($label_a_width + $value_a_width) <= ($width / 2)
            && ($label_b_width + $value_b_width) <= ($width / 2);
    }

    /**
     * Bloque unificado del emisor: logo, datos fiscales, letra centrada y datos del comprobante.
     * Compartido entre el header fiscal (factura ARCA) y el header comercial (remito no fiscal):
     * el layout es idéntico en ambos, la única diferencia vive en los valores del $descriptor.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param array<string, mixed> $descriptor {
     *     @var mixed $user Usuario emisor (para company_name y logo).
     *     @var string $letra Letra del comprobante a mostrar en el cuadro central.
     *     @var bool $mostrar_cod Si true, imprime la línea "COD. NN" bajo la letra (exclusivo fiscal).
     *     @var string $cod Código de comprobante ya formateado (ignorado si mostrar_cod es false).
     *     @var int $logo_size Tamaño del logo en mm.
     *     @var string $right_title Título del cuadrante derecho ("FACTURA A" en fiscal, "Comprobante" en comercial).
     *     @var array<int, string> $layout_izquierda Claves de header_layout['emisor']['izquierda'], en el
     *         orden en que deben imprimirse (ver PdfColumnProfile::default_header_layout()).
     *     @var array<int, string> $layout_derecha Claves de header_layout['emisor']['derecha'].
     *     @var array<string, string> $field_values Mapa clave => valor ya resuelto por
     *         build_emisor_field_values() (incluye '__owner_name' interno, no es una clave de layout).
     *     @var array<int, string> $bold_keys Opcional. Keys de campos cuyo VALOR va en negrita
     *         (header_layout.bold). Sin la clave, ningún valor en negrita: el encabezado de siempre.
     * }
     * @return void
     */
    protected static function print_emisor_header_block($pdf, $descriptor): void
    {
        /**
         * Desestructura el descriptor: mantiene el cuerpo del método igual de legible
         * que la versión anterior (que leía directamente del afip_ticket).
         */
        $user = $descriptor['user'];
        /** Sucursal del comprobante: solo se usa para resolver el logo. */
        $address = isset($descriptor['address']) ? $descriptor['address'] : null;
        $letra = $descriptor['letra'];
        $mostrar_cod = $descriptor['mostrar_cod'];
        $cod = $descriptor['cod'];
        $logo_size = $descriptor['logo_size'];
        $right_title = $descriptor['right_title'];
        $layout_izquierda = $descriptor['layout_izquierda'];
        $layout_derecha = $descriptor['layout_derecha'];
        $field_values = $descriptor['field_values'];
        $bold_keys = isset($descriptor['bold_keys']) ? $descriptor['bold_keys'] : [];

        /**
         * No repetir el domicilio (misión pdf-direccion-sucursales): si este encabezado imprime el
         * Domicilio Comercial, una sucursal con ese mismo domicilio no sale otra vez.
         */
        $imprime_domicilio = (is_array($layout_izquierda) && in_array('domicilio_comercial', $layout_izquierda, true))
            || (is_array($layout_derecha) && in_array('domicilio_comercial', $layout_derecha, true));
        if ($imprime_domicilio && isset($field_values['__sucursales']) && array_key_exists('domicilio_comercial', $field_values)) {
            $field_values['__sucursales']->no_repetir_domicilio($field_values['domicilio_comercial']);
        }

        /**
         * Ancho del cuadro central calculado a partir de la letra (y código si aplica),
         * y layout general armado a partir de ese ancho y el tamaño de logo del descriptor.
         */
        $letter_width = self::get_letter_box_width($pdf, $letra, $cod, $mostrar_cod);
        $layout = self::get_header_layout($pdf, $letter_width, $logo_size);
        $block_start_y = $pdf->y;
        $inner_pad = $layout['inner_pad'];

        $right_content_x = $layout['right_panel_x'] + $inner_pad;
        $right_content_width = $layout['right_panel_width'] - ($inner_pad * 2);

        /**
         * --- Panel izquierdo: logo + nombre comercial + datos fiscales del emisor ---
         * El logo se coloca pegado a los bordes del panel (sin inner_pad) para maximizar espacio.
         */
        $logo_x = $layout['left_panel_x'];
        $logo_y = $block_start_y;
        $logo_printed = self::print_logo_image($pdf, $address, $user, $logo_x, $logo_y, $logo_size);

        /**
         * Columna de texto al costado del logo: desde el borde derecho del logo hasta
         * la línea vertical central del comprobante.
         */
        $text_gap = 2;
        $beside_logo_x = $logo_printed
            ? ($layout['left_panel_x'] + $logo_size + $text_gap)
            : ($layout['left_panel_x'] + $inner_pad);
        /**
         * Ancho hasta el eje central (línea divisoria izquierda/derecha).
         */
        $beside_logo_width = $layout['center_x'] - $beside_logo_x - $text_gap;

        /**
         * Nombre del negocio alineado con el título del comprobante (misma Y y tipografía).
         */
        $name_y = $block_start_y + $inner_pad;

        $pdf->y = $name_y;
        $pdf->x = $beside_logo_x;
        $pdf->SetFont('Arial', 'B', self::$header_title_font_size);
        $pdf->MultiCell($beside_logo_width, self::$header_title_line_height, (string) $user->company_name, 0, 'L');
        $name_end_y = $pdf->y;

        /**
         * Datos del emisor inmediatamente debajo del nombre comercial, iterando el
         * layout izquierdo (header_layout['emisor']['izquierda']). Cuando no hay
         * $afip_information resuelto, ninguna de esas claves está en $field_values
         * y el loop no imprime nada (degradado prolijo: solo queda el nombre del negocio).
         */
        $fields_start_y = $name_end_y;
        $pdf->y = $fields_start_y;
        $fields_end_y = self::print_emisor_field_list($pdf, $layout_izquierda, $field_values, $beside_logo_x, $beside_logo_width, $bold_keys);

        /**
         * Extensión vertical del contenido textual del panel izquierdo (sin contar el logo).
         */
        $left_content_bottom_y = max($name_end_y, $fields_end_y);

        /**
         * --- Cuadro central: letra y (si corresponde) código del comprobante ---
         */
        self::print_header_letter_zone($pdf, $letra, $cod, $mostrar_cod, $block_start_y, $layout);

        /**
         * --- Panel derecho: título, renglón(es) superiores, fecha y datos fiscales del emisor ---
         */
        $pdf->y = $block_start_y + $inner_pad;
        $pdf->x = $right_content_x;
        $pdf->SetFont('Arial', 'B', self::$header_title_font_size);
        $pdf->Cell($right_content_width, self::$header_title_line_height, $right_title, 0, 1, 'L');

        /**
         * Resto del panel derecho, iterando el layout derecho (header_layout['emisor']['derecha']):
         * número de comprobante (combinado con punto de venta en fiscal), fecha de emisión,
         * y datos fiscales del emisor (CUIT, ingresos brutos, inicio de actividades), en el
         * orden que indique el layout. Ver print_emisor_field_list() para el detalle de cómo
         * se combinan/etiquetan 'numero_comprobante' y 'punto_venta'.
         */
        $right_end_y = self::print_emisor_field_list($pdf, $layout_derecha, $field_values, $right_content_x, $right_content_width, $bold_keys);

        /**
         * Cierre inferior del bloque: logo o el renglón más bajo de cualquier cuadrante, lo que llegue más abajo.
         * Sin padding inferior extra ni altura mínima artificial del cuadro de letra.
         */
        $logo_bottom_y = $logo_printed ? ($logo_y + $logo_size) : 0;
        $content_end_y = max($logo_bottom_y, $left_content_bottom_y, $right_end_y);

        /**
         * Bordes del bloque emisor: sin línea central en la franja superior (cuadro de letra).
         */
        self::draw_emisor_header_borders($pdf, $layout, $block_start_y, $content_end_y);

        $pdf->y = $content_end_y;
    }

    /**
     * Dibuja los bordes del header emisor estilo AFIP.
     * La línea central solo baja desde el borde inferior del cuadro de letra.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param array<string, float|int> $layout Geometría del header.
     * @param float $block_start_y Inicio Y del bloque.
     * @param float $content_end_y Fin Y del bloque.
     * @return void
     */
    protected static function draw_emisor_header_borders($pdf, $layout, $block_start_y, $content_end_y): void
    {
        $page_left = $layout['page_left'];
        $page_right = $layout['page_right'];
        $center_x = $layout['center_x'];
        $letter_x = $layout['letter_x'];
        $letter_width = $layout['letter_width'];
        $letter_height = $layout['letter_height'];
        $letter_right_x = $letter_x + $letter_width;
        $letter_bottom_y = $block_start_y + $letter_height;

        /**
         * Cuadro central de letra y código.
         */
        self::draw_box($pdf, $letter_x, $block_start_y, $letter_width, $letter_height);

        /**
         * Borde superior: segmentos izquierdo y derecho (interrumpidos por el cuadro de letra).
         */
        $pdf->Line($page_left, $block_start_y, $letter_x, $block_start_y);
        $pdf->Line($letter_right_x, $block_start_y, $page_right, $block_start_y);

        /**
         * Borde inferior a ancho completo.
         */
        $pdf->Line($page_left, $content_end_y, $page_right, $content_end_y);

        /**
         * Bordes laterales exteriores a altura completa.
         */
        $pdf->Line($page_left, $block_start_y, $page_left, $content_end_y);
        $pdf->Line($page_right, $block_start_y, $page_right, $content_end_y);

        /**
         * Divisor central: solo desde el centro del borde inferior del cuadro de letra.
         */
        $pdf->Line($center_x, $letter_bottom_y, $center_x, $content_end_y);
    }

    /**
     * Imprime el logo cuadrado del emisor en las coordenadas indicadas.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param mixed|null $address Sucursal del comprobante (null si no tiene).
     * @param mixed $user Usuario emisor.
     * @param float $x Posición X del logo.
     * @param float $y Posición Y del logo.
     * @param int $logo_size Tamaño del logo en mm.
     * @return bool True si se imprimió una imagen.
     */
    protected static function print_logo_image($pdf, $address, $user, $x, $y, $logo_size): bool
    {
        $logo_url = self::resolve_logo_url($address, $user);

        if (config('app.APP_ENV') == 'local') {
            $pdf->Image(
                'https://img.freepik.com/vector-gratis/ilustracion-banner-sello-circulo_53876-28480.jpg',
                $x,
                $y,
                $logo_size,
                $logo_size
            );

            return true;
        }

        if (!is_null($logo_url) && GeneralHelper::file_exists_2($logo_url)) {
            $pdf->Image($logo_url, $x, $y, $logo_size, $logo_size);

            return true;
        }

        return false;
    }

    /**
     * Zona central del header: letra y, si corresponde, código de comprobante
     * (sin borde; se dibuja al final). Cuando $mostrar_cod es false (header comercial)
     * no imprime la línea "COD. NN" y centra la letra en el alto completo del recuadro.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param string $letra Letra del comprobante a imprimir en el cuadro central.
     * @param string $cod Código de comprobante ya formateado (ignorado si mostrar_cod es false).
     * @param bool $mostrar_cod Si true, imprime la línea "COD. NN" bajo la letra (exclusivo fiscal).
     * @param float $start_y Posición Y inicial del bloque.
     * @param array<string, float|int> $layout Geometría del header.
     * @return void
     */
    protected static function print_header_letter_zone($pdf, $letra, $cod, $mostrar_cod, $start_y, $layout): void
    {
        $rect_x = $layout['letter_x'];
        $rect_w = $layout['letter_width'];
        $rect_h = $layout['letter_height'];

        self::register_cbte_letter_font($pdf);

        if ($mostrar_cod) {
            /**
             * Letra grande sin padding superior, pegada a la línea de COD para máxima compacidad.
             * letter_cell_h + cod_cell_h = letter_height exacto.
             */
            $letter_cell_h = 11;
            $cod_cell_h = 5;

            $pdf->y = $start_y;
            $pdf->x = $rect_x;
            $pdf->SetFont(self::$cbte_letter_font_family, 'B', self::$cbte_letter_font_size);
            $pdf->Cell($rect_w, $letter_cell_h, (string) $letra, 0, 1, 'C');

            $pdf->x = $rect_x;
            $pdf->SetFont('Arial', '', 7);
            $pdf->Cell($rect_w, $cod_cell_h, 'COD. '.$cod, 0, 1, 'C');
        } else {
            /**
             * Sin código: la letra ocupa y se centra en todo el alto del recuadro (comercial).
             */
            $pdf->y = $start_y;
            $pdf->x = $rect_x;
            $pdf->SetFont(self::$cbte_letter_font_family, 'B', self::$cbte_letter_font_size);
            $pdf->Cell($rect_w, $rect_h, (string) $letra, 0, 1, 'C');
        }

        /**
         * Restablece Y al fondo del cuadro para no desalinear otros paneles.
         */
        $pdf->y = $start_y + $rect_h;
    }

    /**
     * Resuelve qué logo va en un comprobante: el de la sucursal si tiene uno cargado,
     * el del negocio si no (tarea 17, 11/8/2026).
     *
     * Por qué gana la sucursal: el caso de uso que motiva esto es un negocio con varias
     * sucursales que operan como negocios distintos, cada una con su propia identidad
     * (y con su propia default_afip_information — ver resolve_emisor_afip_information,
     * que es la misma cadena con otro dato).
     *
     * 🔴 Este es el ÚNICO lugar donde se decide de dónde sale el logo. Ningún PDF puede
     * tener su propia versión de este if: dentro de seis meses una de las copias se
     * queda atrás y nadie se entera hasta que un cliente ve el logo equivocado.
     *
     * No valida que el archivo exista: eso lo hace cada punto de impresión, con la guarda
     * que ya tenía. Y no todos tienen una: SaleTicketPdf::logo() sólo chequea is_null, así
     * que ahí una URL rota corta el ticket. Es preexistente —pasaba igual con el logo del
     * negocio— y arreglarlo es cambiarle la guarda a un comprobante, que es otra tarea.
     *
     * @param mixed|null $address Sucursal del comprobante (venta, presupuesto o cliente).
     * @param mixed $user Usuario dueño del negocio (fallback final de la cadena).
     * @return string|null URL del logo, o null si no hay ninguno cargado en toda la cadena.
     */
    public static function resolve_logo_url($address, $user)
    {
        if (!is_null($address)
            && !is_null($address->image_url)
            && trim($address->image_url) !== '') {

            // Trimeado: lo que se devuelve tiene que ser lo mismo que se evaluo. Una URL con
            // espacios al costado pasa la guarda y despues llega sucia a FPDF, que no perdona.
            return trim($address->image_url);
        }

        if (is_null($user) || is_null($user->image_url) || trim($user->image_url) === '') {
            return null;
        }

        return trim($user->image_url);
    }

    /**
     * Resuelve la cadena de identidad fiscal del emisor por sucursal (prompt 438):
     * en perfil fiscal (hay $afip_ticket) siempre es la afip_information del ticket;
     * en remito negro, primero la default_afip_information de la sucursal de la venta
     * (Address::default_afip_information) y, si no existe, la del dueño (User::afip_information).
     *
     * @param mixed|null $afip_ticket Ticket AFIP (null en remito negro).
     * @param mixed $sale Venta asociada (para resolver sale->address en remito negro).
     * @param mixed $user Usuario emisor (fallback final de la cadena).
     * @return mixed|null Instancia de AfipInformation resuelta, o null si ningún eslabón la tiene.
     */
    public static function resolve_emisor_afip_information($afip_ticket, $sale, $user)
    {
        /**
         * Perfil fiscal: la identidad siempre es la vinculada al ticket AFIP/ARCA.
         */
        if (!is_null($afip_ticket)) {
            return $afip_ticket->afip_information;
        }

        /**
         * Remito negro: prioriza la identidad por defecto de la sucursal de la venta
         * (multi-entidad); si la sucursal no tiene una configurada, cae al dueño.
         */
        if (!is_null($sale->address) && !is_null($sale->address->default_afip_information)) {
            return $sale->address->default_afip_information;
        }

        return $user->afip_information;
    }

    /**
     * Arma el mapa clave => valor de todos los campos configurables del emisor
     * (header_layout['emisor']) para un render puntual. Centraliza acá tanto los
     * campos fiscales (razon_social, cuit, etc., dependientes de $afip_information)
     * como los del comprobante (numero_comprobante, fecha_emision, punto_venta) y
     * los de contacto del negocio (web, telefono, email). El render (print_emisor_field_list())
     * decide qué imprimir y en qué orden según el layout; acá solo se resuelven valores.
     *
     * Nota: 'web' no tiene columna propia en users todavía (solo existe 'phone' y 'email').
     * Se deja en blanco a propósito en vez de inventar el campo (ver prompt 439).
     *
     * @param mixed|null $afip_information Identidad fiscal ya resuelta (resolve_emisor_afip_information()).
     * @param mixed $user Usuario emisor (dueño del negocio).
     * @param mixed $sale Venta asociada (para numero_comprobante en remito negro).
     * @param mixed|null $afip_ticket Ticket AFIP (null en remito negro).
     * @param \DateTimeInterface|string $fecha Fecha de emisión ya resuelta por el caller.
     * @return array<string, string>
     */
    protected static function build_emisor_field_values($afip_information, $user, $sale, $afip_ticket, $fecha): array
    {
        $values = [];

        if ($afip_information) {
            /**
             * Campos fiscales "siempre presentes" cuando hay identidad resuelta: se imprimen
             * aunque el valor resuelva a cadena vacía (reproduce el comportamiento histórico
             * previo al header_layout para perfiles sin layout custom).
             */
            $values['razon_social'] = (string) $afip_information->razon_social;
            $values['domicilio_comercial'] = (string) $afip_information->domicilio_comercial;
            $values['condicion_iva'] = $afip_information->iva_condition ? (string) $afip_information->iva_condition->name : '';
            $values['cuit'] = (string) $afip_information->cuit;
            $values['ingresos_brutos'] = (string) $afip_information->ingresos_brutos;

            /**
             * Fecha de inicio de actividades: solo se agrega al mapa (y por lo tanto se
             * imprime) cuando el dato existe, igual que el comportamiento anterior.
             */
            if (!is_null($afip_information->inicio_actividades)) {
                $values['inicio_actividades'] = $afip_information->inicio_actividades instanceof \DateTimeInterface
                    ? $afip_information->inicio_actividades->format('d/m/Y')
                    : Carbon::parse($afip_information->inicio_actividades)->format('d/m/Y');
            }

            /**
             * Nombre del dueño (línea itálica bajo Razón Social): no es una clave de layout,
             * se guarda con prefijo '__' para que print_emisor_field_list() la trate aparte.
             */
            if (!empty($afip_information->owner_name)) {
                $values['__owner_name'] = (string) $afip_information->owner_name;
            }

            /**
             * Punto de venta: solo aplica en perfil fiscal (hay afip_ticket). El "elseif"
             * de abajo es exclusivamente un fallback DENTRO del caso fiscal (ticket sin
             * punto_venta propio cae al de la afip_information); en remito negro
             * (afip_ticket null) esta clave nunca debe resolverse, aunque la
             * afip_information resuelta (sucursal/dueño) tenga un punto_venta cargado.
             */
            if (!is_null($afip_ticket)) {
                if (!is_null($afip_ticket->punto_venta) && $afip_ticket->punto_venta !== '') {
                    $values['punto_venta'] = self::left_pad((string) $afip_ticket->punto_venta, 5);
                } elseif (!is_null($afip_information->punto_venta)) {
                    $values['punto_venta'] = self::left_pad((string) $afip_information->punto_venta, 5);
                }
            }
        }

        /**
         * Número de comprobante: en fiscal es el número de ticket AFIP (con padding);
         * en remito negro, el número interno de la venta.
         */
        $values['numero_comprobante'] = !is_null($afip_ticket)
            ? self::left_pad((string) $afip_ticket->cbte_numero, 8)
            : (string) $sale->num;

        /**
         * Fecha de emisión ya resuelta por el caller (use_current_date vs fecha real).
         */
        $values['fecha_emision'] = $fecha instanceof \DateTimeInterface
            ? $fecha->format('d/m/Y')
            : date('d/m/Y', strtotime((string) $fecha));

        /**
         * Datos de contacto del negocio: telefono/email salen de users.phone/users.email.
         * 'web' queda vacío porque todavía no existe una columna dedicada en users.
         */
        $values['web'] = '';
        $values['telefono'] = (string) ($user->phone ?: '');
        $values['email'] = (string) ($user->email ?: '');

        /**
         * Chips de sucursal (sucursal_comprobante, todas_las_sucursales, sucursal_<id>; misión
         * pdf-direccion-sucursales): no son un valor sino un resolvedor, que consulta las sucursales
         * del dueño recién si el layout pide un chip y no repite una sucursal entre los dos
         * cuadrantes. Prefijo '__' como '__owner_name': no es una clave de layout.
         */
        $values['__sucursales'] = new SucursalesDelEncabezadoPdf($sale, $user ? $user->id : null);

        return $values;
    }

    /**
     * Imprime una lista de campos del emisor (izquierda o derecha) en orden, resolviendo
     * cada valor desde $field_values. Maneja los dos casos especiales del catálogo:
     * - 'numero_comprobante' + 'punto_venta' en la misma lista: se combinan en un solo
     *   renglón "Punto de Venta: / Factura Nro: " (fiscal). Si 'punto_venta' no está,
     *   'numero_comprobante' se imprime solo como "N° Comprobante: " (remito negro).
     * - 'razon_social': cuando se imprime, agrega debajo la línea itálica del dueño
     *   ('__owner_name' en $field_values) si existe, igual que el comportamiento histórico.
     *
     * Los campos en self::$emisor_always_show_fields se imprimen aunque el valor resuelva
     * a cadena vacía (compatibilidad con el render fijo previo); el resto se saltea si
     * el valor está vacío.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param array<int, string> $field_keys Claves de header_layout, en el orden a imprimir.
     * @param array<string, string> $field_values Mapa clave => valor (ver build_emisor_field_values()).
     * @param float $x Posición X inicial de la columna.
     * @param float $width Ancho disponible de la columna.
     * @param array<int, string> $bold_keys Keys cuyo VALOR va en negrita (header_layout.bold). Vacío =
     *     ninguno: el renglón sale como siempre.
     * @return float Posición Y final tras imprimir todos los renglones (para calcular la altura del bloque).
     */
    protected static function print_emisor_field_list($pdf, $field_keys, $field_values, $x, $width, $bold_keys = []): float
    {
        foreach ($field_keys as $key) {

            /** Estilo FPDF del valor de este campo: negrita si el usuario la pidió en el diseño del encabezado. */
            $value_style = in_array($key, $bold_keys, true) ? 'B' : '';

            if ($key === 'punto_venta') {
                /**
                 * Cuando 'numero_comprobante' también está en la lista, el par se imprime
                 * al llegar a esa clave (más abajo); acá no hay nada que hacer.
                 */
                if (in_array('numero_comprobante', $field_keys, true)) {
                    continue;
                }

                if (!array_key_exists('punto_venta', $field_values)) {
                    continue;
                }

                self::print_label_value_auto(
                    $pdf,
                    'Punto de Venta: ',
                    $field_values['punto_venta'],
                    $x,
                    $width,
                    self::$header_row_font_size,
                    self::$header_row_line_height,
                    $value_style
                );

                continue;
            }

            if ($key === 'numero_comprobante') {
                if (!array_key_exists('numero_comprobante', $field_values)) {
                    continue;
                }

                if (in_array('punto_venta', $field_keys, true) && array_key_exists('punto_venta', $field_values)) {
                    /** En el par, cada valor lleva el estilo de su propia key (punto_venta / numero_comprobante). */
                    $style_punto_venta = in_array('punto_venta', $bold_keys, true) ? 'B' : '';

                    if (!self::pair_line_fits($pdf, 'Punto de Venta: ', $field_values['punto_venta'], 'Factura Nro: ', $field_values['numero_comprobante'], $width, $style_punto_venta, $value_style)) {
                        /**
                         * Cuando el par no entra en un renglón partido al medio (una hoja angosta de
                         * un diseño con cajas, o un logo grande en el PDF de siempre) los textos se
                         * pisan: va en dos renglones. Si entra, el renglón de siempre.
                         */
                        self::print_label_value_multiline($pdf, 'Punto de Venta: ', $field_values['punto_venta'], $x, $width, self::$header_row_font_size, self::$header_row_line_height, $style_punto_venta);
                        self::print_label_value_multiline($pdf, 'Factura Nro: ', $field_values['numero_comprobante'], $x, $width, self::$header_row_font_size, self::$header_row_line_height, $value_style);
                    } else {
                        self::print_label_value_pair_line(
                            $pdf,
                            'Punto de Venta: ',
                            $field_values['punto_venta'],
                            'Factura Nro: ',
                            $field_values['numero_comprobante'],
                            $x,
                            $width,
                            self::$header_row_font_size,
                            self::$header_row_line_height,
                            $style_punto_venta,
                            $value_style
                        );
                    }
                } else {
                    self::print_label_value_auto(
                        $pdf,
                        'N° Comprobante: ',
                        $field_values['numero_comprobante'],
                        $x,
                        $width,
                        self::$header_row_font_size,
                        self::$header_row_line_height,
                        $value_style
                    );
                }

                continue;
            }

            /**
             * Chips de sucursal (misión pdf-direccion-sucursales): cero, uno o varios renglones
             * "rótulo + valor" (todas_las_sucursales imprime uno por sucursal). Con wrap, como el
             * Domicilio Comercial: un domicilio con ciudad y provincia puede no entrar en un renglón.
             * Sin sucursales con domicilio no se imprime nada (vacío = se saltea).
             */
            if (SucursalesDelEncabezadoPdf::es_chip($key)) {
                $renglones = isset($field_values['__sucursales']) ? $field_values['__sucursales']->renglones($key) : [];

                foreach ($renglones as $renglon) {
                    self::print_label_value_multiline(
                        $pdf,
                        $renglon['rotulo'],
                        $renglon['valor'],
                        $x,
                        $width,
                        self::$header_row_font_size,
                        self::$header_row_line_height,
                        $value_style
                    );
                }

                continue;
            }

            if (!array_key_exists($key, $field_values)) {
                continue;
            }

            $value = $field_values[$key];

            /**
             * Los campos "siempre presentes" se imprimen aunque el valor sea vacío
             * (compatibilidad histórica); el resto se saltea prolijamente.
             */
            if (!in_array($key, self::$emisor_always_show_fields, true) && $value === '') {
                continue;
            }

            $label = isset(self::$emisor_field_labels[$key]) ? self::$emisor_field_labels[$key] : (ucfirst(str_replace('_', ' ', $key)).': ');

            /**
             * En un diseño con cajas (la instancia declara geometría) todos los campos van con wrap:
             * en una hoja angosta (A5) un renglón como "Fecha de Inicio de Actividades: 01/01/2020"
             * se pasaba del recuadro. El PDF de siempre (sin geometría) sigue exactamente igual.
             */
            if (in_array($key, self::$emisor_multiline_fields, true) || self::tiene_geometria($pdf)) {
                self::print_label_value_multiline(
                    $pdf,
                    $label,
                    $value,
                    $x,
                    $width,
                    self::$header_row_font_size,
                    self::$header_row_line_height,
                    $value_style
                );

                /**
                 * Línea itálica del dueño, exclusiva de razón social (comportamiento histórico).
                 */
                if ($key === 'razon_social' && !empty($field_values['__owner_name'])) {
                    $pdf->x = $x;
                    $pdf->SetFont('Arial', 'I', self::$header_row_font_size);
                    $pdf->MultiCell($width, self::$header_row_line_height, $field_values['__owner_name'], 0, 'L');
                }
            } else {
                /**
                 * El resto (mail, teléfono, web, CUIT, IIBB, fechas): el renglón de siempre si entra,
                 * en varias líneas si no (el mail de Masquito se metía en el cuadrante de la derecha).
                 */
                self::print_label_value_auto(
                    $pdf,
                    $label,
                    $value,
                    $x,
                    $width,
                    self::$header_row_font_size,
                    self::$header_row_line_height,
                    $value_style
                );
            }
        }

        return $pdf->y;
    }

    /**
     * Fuerza la presencia de los campos fiscales obligatorios del emisor en un
     * header_layout, sin duplicar los que ya estuvieran y sin reordenar los existentes
     * (los que faltan se agregan al final de cada cuadrante). Solo debe aplicarse a
     * perfiles fiscales (is_afip_ticket): en perfiles no fiscales el layout se usa tal cual.
     *
     * Chips de sucursal (misión pdf-direccion-sucursales, D1): la factura conserva el Domicilio
     * Comercial de ARCA y ADEMÁS admite los chips de sucursal. No son obligatorios (no entran en el
     * orden canónico aunque el default traiga 'sucursal_comprobante') y, a diferencia de
     * web/telefono/email, conservan su lugar: van pegados al campo obligatorio que tenían antes en
     * el mismo cuadrante (el default los pone después de 'domicilio_comercial'). Sin un obligatorio
     * antes, van con los extras al final. Un layout sin chips de sucursal sale exactamente igual
     * que antes de existir.
     *
     * @param array<string, mixed> $layout header_layout guardado en el perfil o el default por código.
     * @return array<string, mixed> Layout con los campos obligatorios garantizados.
     */
    public static function enforce_fiscal_required_fields($layout)
    {
        /**
         * Orden canónico fiscal: fuente única de verdad = el propio default del modelo.
         * Derivarlo de acá (en vez de duplicar las listas) garantiza que enforce e
         * default_header_layout nunca se desincronicen, y que enforce sea IDEMPOTENTE
         * sobre el default (mismo emisor.izquierda/derecha de salida que de entrada) ->
         * la salida fiscal del caso sin header_layout custom queda byte-idéntica.
         * Los chips de sucursal del default no son obligatorios: se sacan del canónico.
         */
        $default = \App\Models\PdfColumnProfile::default_header_layout(true);
        $canonical_izquierda = self::sin_chips_de_sucursal($default['emisor']['izquierda']);
        $canonical_derecha = self::sin_chips_de_sucursal($default['emisor']['derecha']);

        $current_izquierda = (isset($layout['emisor']['izquierda']) && is_array($layout['emisor']['izquierda']))
            ? $layout['emisor']['izquierda']
            : array();
        $current_derecha = (isset($layout['emisor']['derecha']) && is_array($layout['emisor']['derecha']))
            ? $layout['emisor']['derecha']
            : array();

        /**
         * Obligatorios SIEMPRE primero y en orden canónico (con los chips de sucursal pegados al
         * obligatorio que los precede); extras opcionales al final. Solo se sobrescribe el bloque
         * emisor; el resto de $layout (receptor, etc.) queda intacto.
         */
        $layout['emisor']['izquierda'] = self::fiscal_ordenado($canonical_izquierda, $current_izquierda);
        $layout['emisor']['derecha'] = self::fiscal_ordenado($canonical_derecha, $current_derecha);

        return $layout;
    }

    /**
     * Un cuadrante del emisor fiscal: los obligatorios en orden canónico, cada chip de sucursal
     * detrás del obligatorio que lo precedía en el cuadrante, y los extras (web/telefono/email, y
     * los chips de sucursal sin un obligatorio antes) al final, en el orden en que venían.
     *
     * @param array<int, string> $canonical Obligatorios del cuadrante, en orden.
     * @param array<int, string> $current   El cuadrante tal como vino.
     * @return array<int, string>
     */
    protected static function fiscal_ordenado($canonical, $current)
    {
        /**
         * Extras del usuario = campos NO obligatorios (los únicos admitidos en fiscal son
         * web/telefono/email y los chips de sucursal), preservando el orden relativo en que vengan.
         * Van DESPUÉS del bloque obligatorio: nunca pueden empujar ni reordenar los campos legales.
         */
        $extras = array();
        $despues_de = array();
        $ultimo_obligatorio = null;

        foreach ($current as $field) {
            if (in_array($field, $canonical, true)) {
                $ultimo_obligatorio = $field;
                continue;
            }

            if (SucursalesDelEncabezadoPdf::es_chip($field) && !is_null($ultimo_obligatorio)) {
                $despues_de[$ultimo_obligatorio][] = $field;
                continue;
            }

            $extras[] = $field;
        }

        $ordenado = array();
        foreach ($canonical as $field) {
            $ordenado[] = $field;

            if (isset($despues_de[$field])) {
                foreach ($despues_de[$field] as $chip) {
                    $ordenado[] = $chip;
                }
            }
        }

        return array_merge($ordenado, $extras);
    }

    /**
     * Una lista de claves del emisor sin los chips de sucursal.
     *
     * @param array<int, string> $keys
     * @return array<int, string>
     */
    protected static function sin_chips_de_sucursal($keys)
    {
        return array_values(array_filter($keys, function ($key) {
            return !SucursalesDelEncabezadoPdf::es_chip($key);
        }));
    }

    /**
     * Bloque de dos columnas con datos del receptor (cliente).
     *
     * @param mixed $pdf
     * @param mixed $sale
     * @param float|null $alto_minimo Alto mínimo del recuadro (diseño con cajas).
     * @param mixed $afip_ticket Comprobante que se imprime (opcional): con tercero el receptor es la foto del
     *     ticket; sin tercero (o sin ticket) es el cliente de la venta, como siempre.
     * @return void
     */
    protected static function print_receptor_block($pdf, $sale, $alto_minimo = null, $afip_ticket = null): void
    {
        $client = InvoiceRecipientHelper::printable_client($afip_ticket, $sale);
        $start_y = $pdf->y;

        /**
         * Ancho del bloque y divisoria al medio: 5 / 200 / 105 en el PDF de siempre, la geometría
         * de la hoja en un diseño con cajas.
         */
        list($start_x, $block_width) = self::geometria($pdf);
        $center_x = $start_x + $block_width / 2;

        /**
         * Condición de venta según cuenta corriente.
         */
        $condicion_venta = $sale->current_acount ? 'Cuenta corriente' : 'Contado';

        /**
         * Columna izquierda: CUIT, IVA y condición de venta.
         */
        $content_x = $start_x + 2;
        $left_content_width = $block_width / 2 - 2;
        $right_content_x = $center_x + 2;
        $right_content_width = $block_width / 2 - 2;

        $pdf->y = $start_y + 2;

        /**
         * Si el cliente no tiene CUIT cargado, se muestra su DNI en lugar del CUIT.
         * Sin CUIT ni DNI queda la línea de CUIT vacía, como antes.
         */
        $documento_label = 'CUIT: ';
        $documento_valor = trim((string) $client->cuit);

        if ($documento_valor === '' && trim((string) $client->dni) !== '') {
            $documento_label = 'DNI: ';
            $documento_valor = trim((string) $client->dni);
        }

        self::print_label_value_fit(
            $pdf,
            $documento_label,
            $documento_valor,
            $content_x,
            $left_content_width
        );

        if (!is_null($client->iva_condition)) {
            self::print_label_value_fit(
                $pdf,
                'Condición frente al IVA: ',
                $client->iva_condition->name,
                $content_x,
                $left_content_width
            );
        }

        self::print_label_value_fit(
            $pdf,
            'Condición de venta: ',
            $condicion_venta,
            $content_x,
            $left_content_width
        );

        $left_end_y = $pdf->y;

        /**
         * Columna derecha: nombre y domicilio del cliente.
         */
        $pdf->y = $start_y + 2;

        self::print_label_value_multiline(
            $pdf,
            'Apellido y Nombre / Razón Social: ',
            (string) $client->name,
            $right_content_x,
            $right_content_width
        );

        self::print_label_value_multiline(
            $pdf,
            'Domicilio Comercial: ',
            (string) $client->address,
            $right_content_x,
            $right_content_width
        );

        $end_y = max($left_end_y, $pdf->y) + 2;

        /**
         * En un diseño con cajas, con otra caja al lado, el recuadro llega al alto de la fila para
         * que los dos recuadros terminen parejos (receptor_fiscal(..., $alto_minimo)). Sin alto
         * mínimo, el de siempre.
         */
        if (!is_null($alto_minimo)) {
            $end_y = max($end_y, $start_y + $alto_minimo);
        }

        self::draw_box($pdf, $start_x, $start_y, $block_width, $end_y - $start_y);
        $pdf->Line($center_x, $start_y, $center_x, $end_y);

        $pdf->y = $end_y;
    }

    /**
     * Bloque de dos columnas con datos del receptor (cliente) para el remito negro
     * (header_comercial). A diferencia de print_receptor_block() (fiscal, fijo por
     * requisito AFIP), acá el cuadrante IZQUIERDO es configurable vía
     * header_layout['receptor']['izquierda'] (cliente + Vendedor/Empleado). El cuadrante
     * DERECHO ya NO muestra "Apellido y Nombre / Razón Social" ni "Domicilio Comercial"
     * (eso es dato de receptor exclusivo de la factura AFIP, ver print_receptor_block()):
     * ahora muestra la cuenta corriente (Saldo anterior / Compra actual / Saldo /
     * Vendedor), calculada en NewSalePdf::Header() vía PdfHelper::buildCurrentAcountData()
     * y recibida ya resuelta en $current_acount_data. Cuando la venta es contado (sin
     * cuenta corriente), $current_acount_data llega null y el cuadrante derecho queda vacío.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param mixed $sale Venta asociada.
     * @param array<string, mixed> $layout header_layout efectivo (guardado en el perfil o el default).
     * @param array<string, mixed>|null $current_acount_data Datos de cuenta corriente ya calculados (PdfHelper::buildCurrentAcountData()), o null si la venta no tiene cuenta corriente.
     * @return void
     */
    protected static function print_receptor_block_comercial($pdf, $sale, $layout, $current_acount_data = null): void
    {
        $client = $sale->client;
        $start_y = $pdf->y;

        /** 5 / 200 / 105 en el PDF de siempre; la geometría de la instancia si la declara. */
        list($start_x, $block_width) = self::geometria($pdf);
        $center_x = $start_x + $block_width / 2;

        $content_x = $start_x + 2;
        $left_content_width = $block_width / 2 - 2;
        $right_content_x = $center_x + 2;
        $right_content_width = $block_width / 2 - 2;

        /**
         * Mapa clave => valor de los campos configurables del cliente + vendedor/empleado.
         */
        $receptor_field_values = self::build_receptor_field_values($sale, $client);
        $receptor_izquierda = isset($layout['receptor']['izquierda']) ? $layout['receptor']['izquierda'] : [];

        /** Keys cuyo valor va en negrita (header_layout.bold, misión pdf-negrita-perfil). */
        $bold_keys = PdfNegritaHelper::header_bold_keys($layout);

        /**
         * Columna izquierda: campos del cliente configurables (mostrar/ocultar/ordenar)
         * más Vendedor/Empleado. Se saltea cualquier campo cuyo valor resuelva a vacío.
         */
        $pdf->y = $start_y + 2;

        foreach ($receptor_izquierda as $field_key) {
            if (!array_key_exists($field_key, $receptor_field_values) || $receptor_field_values[$field_key] === '') {
                continue;
            }

            $label = isset(self::$receptor_field_labels[$field_key])
                ? self::$receptor_field_labels[$field_key]
                : (ucfirst(str_replace('_', ' ', $field_key)).': ');

            self::print_label_value_auto(
                $pdf,
                $label,
                $receptor_field_values[$field_key],
                $content_x,
                $left_content_width,
                9,
                4,
                in_array($field_key, $bold_keys, true) ? 'B' : ''
            );
        }

        $left_end_y = $pdf->y;

        /**
         * Columna derecha del remito no fiscal: cuenta corriente (Saldo anterior /
         * Compra actual / Saldo / Vendedor), NO "Apellido y Nombre / Domicilio"
         * (eso es dato de receptor exclusivo de la factura AFIP, ver
         * print_receptor_block()). Si la venta es contado (sin cuenta corriente),
         * $current_acount_data llega null y el cuadrante derecho queda vacio.
         */
        $pdf->y = $start_y + 2;

        if (!is_null($current_acount_data)) {

            self::print_label_value_auto(
                $pdf,
                'Saldo anterior: ',
                '$'.Numbers::price($current_acount_data['saldo_anterior']),
                $right_content_x,
                $right_content_width
            );

            self::print_label_value_auto(
                $pdf,
                'Compra actual: ',
                '$'.Numbers::price($current_acount_data['compra_actual']),
                $right_content_x,
                $right_content_width
            );

            self::print_label_value_auto(
                $pdf,
                'Saldo: ',
                '$'.Numbers::price($current_acount_data['saldo']),
                $right_content_x,
                $right_content_width
            );

            if (!is_null($current_acount_data['vendedor'])) {
                self::print_label_value_auto(
                    $pdf,
                    'Vendedor: ',
                    (string) $current_acount_data['vendedor'],
                    $right_content_x,
                    $right_content_width
                );
            }
        }

        $end_y = max($left_end_y, $pdf->y) + 2;

        self::draw_box($pdf, $start_x, $start_y, $block_width, $end_y - $start_y);
        $pdf->Line($center_x, $start_y, $center_x, $end_y);

        $pdf->y = $end_y;
    }

    /**
     * Resuelve el mapa clave => valor de los campos configurables del cuadrante
     * izquierdo del receptor en el remito negro (cliente + vendedor/empleado de la venta).
     *
     * @param mixed $sale Venta asociada.
     * @param mixed $client Cliente de la venta ($sale->client, ya validado no-null por el caller).
     * @return array<string, string>
     */
    protected static function build_receptor_field_values($sale, $client): array
    {
        return [
            'cliente_nombre' => (string) $client->name,
            'cliente_telefono' => (string) $client->phone,
            'cliente_localidad' => ($client->location ? (string) $client->location->name : ''),
            'cliente_direccion' => (string) $client->address,
            'cliente_cuit' => (string) $client->cuit,
            'cliente_condicion_iva' => ($client->iva_condition ? (string) $client->iva_condition->name : ''),
            'vendedor' => ($sale->seller ? (string) $sale->seller->name : ''),
            'empleado' => ($sale->employee ? (string) $sale->employee->name : ''),
        ];
    }

    /**
     * Resuelve la etiqueta del tipo de comprobante AFIP.
     *
     * @param mixed $afip_ticket
     * @param mixed $sale
     * @return string
     */
    public static function get_tipo_comprobante_label($afip_ticket, $sale): string
    {
        /**
         * Prioriza el nombre persistido en la relación afip_tipo_comprobante.
         */
        if (
            $afip_ticket->afip_tipo_comprobante
            && !empty($afip_ticket->afip_tipo_comprobante->name)
        ) {
            return (string) $afip_ticket->afip_tipo_comprobante->name;
        }

        /**
         * Inferencia por código cbte_tipo cuando no hay relación cargada.
         */
        $cbte_tipo = (int) $afip_ticket->cbte_tipo;

        if (in_array($cbte_tipo, [1, 6, 11, 51], true)) {
            return 'FACTURA';
        }
        if (in_array($cbte_tipo, [3, 8, 13], true)) {
            return 'NOTA DE CRÉDITO';
        }
        if (in_array($cbte_tipo, [2, 7, 12], true)) {
            return 'NOTA DE DÉBITO';
        }
        if ($cbte_tipo === 19) {
            return 'FACTURA DE EXPORTACIÓN';
        }
        if (in_array($cbte_tipo, [201, 206, 211], true)) {
            return 'FACTURA CRÉDITO ELECTRÓNICA MIPYMES';
        }

        return 'COMPROBANTE';
    }

    /**
     * Dibuja el footer fiscal completo: importes, QR, CAE y leyenda legal.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param mixed $afip_ticket Ticket AFIP.
     * @param mixed $sale Venta asociada.
     * @param mixed $user Usuario emisor.
     * @param mixed $afip_helper Helper AFIP para resolver importes.
     * @param bool $show_importes Si false, omite bloque de importes (perfil sin total en pie).
     * @return void
     */
    public static function footer($pdf, $afip_ticket, $sale, $user, $afip_helper, $show_importes = true): void
    {
        if ($show_importes) {
            self::print_footer_importes_block($pdf, $afip_ticket, $sale, $afip_helper);
        }

        self::print_footer_official_block($pdf, $afip_ticket);

        self::print_footer_leyenda_isib_caba($pdf, $afip_ticket);
    }

    /**
     * Alto (mm) del renglon de la leyenda ISIB CABA. Lo comparten el dibujo y la estimacion.
     */
    const LEYENDA_ISIB_CABA_ALTO = 5;

    /**
     * Leyenda ISIB CABA (Res. 169/AGIP/2026) debajo del bloque oficial, a lo ancho de la hoja.
     * Solo en comprobantes a consumidor final de un punto de venta con la alicuota cargada: la
     * decision la toma LeyendaIsibCabaHelper, igual para el A4 y los tickets.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param mixed $afip_ticket Ticket AFIP.
     * @return void
     */
    protected static function print_footer_leyenda_isib_caba($pdf, $afip_ticket): void
    {
        $texto = LeyendaIsibCabaHelper::texto($afip_ticket);

        if (is_null($texto)) {
            return;
        }

        /** A lo ancho del comprobante (5 / 200 en el PDF de siempre). */
        list($page_left, $page_width) = self::geometria($pdf);

        $pdf->x = $page_left;
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->Cell($page_width, self::LEYENDA_ISIB_CABA_ALTO, $texto, 0, 1, 'C');
    }

    /**
     * Estima la altura total (en mm) que va a ocupar AfipPdfHelper::footer() para
     * este comprobante, sin dibujar nada. Replica la misma lógica de ramas que
     * print_footer_importes_block() + print_footer_official_block(): letra E
     * (exportación) omite la tabla de Otros Tributos; letra A/B agrega el
     * desglose de IVA (Importe Neto Gravado + alícuotas). El bloque oficial
     * (QR + logo AFIP + CAE) es prácticamente constante porque el QR de 45mm
     * domina el alto.
     *
     * Nota (prompt 532): al momento de escribir este método, el grupo 127
     * (528_afip_quitar_caja_conversion_pesos_footer.md) ya se había ejecutado
     * y `print_footer_conversion_box()` ya no existe en print_footer_importes_block(),
     * por lo que este estimador no reserva altura extra para esa caja: en letra E
     * la estimación es la misma en pesos que en dólares.
     *
     * IMPORTANTE: si se modifica el layout de print_footer_importes_block() o
     * print_footer_official_block() (nuevas filas, tamaños de fuente/celda
     * distintos, se agrega/saca algún bloque), este método tiene que actualizarse
     * en el mismo cambio o la estimación queda desincronizada del render real.
     *
     * @param mixed $afip_ticket Ticket AFIP (no llamar si is_afip_ticket es false).
     * @param mixed $sale Venta asociada.
     * @param bool $show_importes Si el bloque de importes se va a imprimir (espeja el parámetro homónimo de footer()).
     * @return float Altura estimada en mm.
     */
    public static function estimate_footer_height($afip_ticket, $sale, bool $show_importes = true): float
    {
        /**
         * Alto de renglón de la tabla/columna de importes, igual al usado en
         * print_footer_importes_block() ($row_h = 5).
         */
        $row_h = 5;
        /**
         * Acumulador de altura estimada total en mm.
         */
        $height = 0;

        if ($show_importes) {

            /**
             * Letra del comprobante: define qué filas se muestran (mismo criterio
             * que print_footer_importes_block()).
             */
            $cbte_letra = (string) $afip_ticket->cbte_letra;
            $es_exportacion = $cbte_letra === 'E';

            /**
             * Columna izquierda (tabla Otros Tributos): título + encabezado + filas
             * fijas + subtotal. Ausente por completo en comprobantes de exportación.
             */
            $left_height = $es_exportacion
                ? 0
                : ($row_h * 2) + (count(self::$otros_tributos_rows) * $row_h) + $row_h;

            /**
             * Columna derecha: moneda + (si A/B) neto gravado + alícuotas de IVA
             * + (si no exportación) Otros Tributos + Importe Total.
             */
            $right_height = $row_h;
            if ($cbte_letra === 'A' || $cbte_letra === 'B') {
                // Siguen siendo las seis alicuotas de la tabla, asi que la altura no cambia:
                // el bloque imprime UNA fila por alicuota aunque de cero (ver print_footer_importes_block).
                $right_height += $row_h + (count(AfipImportesResolver::keys()) * $row_h);
            }
            if (!$es_exportacion) {
                $right_height += $row_h;
            }
            $right_height += $row_h + 1;

            /**
             * La altura real del bloque de importes queda determinada por la columna
             * más alta de las dos (izquierda/derecha), más los márgenes que agrega
             * print_footer_importes_block() (5 antes de empezar y 3 después).
             */
            $height += 5 + max($left_height, $right_height) + 3;
        }

        /**
         * Bloque oficial (QR + logo AFIP + leyenda + CAE): altura casi constante,
         * el QR de 45mm domina por sobre el bloque central y el de CAE.
         */
        $height += 51;

        /**
         * Renglon de la leyenda ISIB CABA, solo si este comprobante la lleva
         * (ver print_footer_leyenda_isib_caba()).
         */
        if (!is_null(LeyendaIsibCabaHelper::texto($afip_ticket))) {
            $height += self::LEYENDA_ISIB_CABA_ALTO;
        }

        return $height;
    }

    /**
     * Bloque de importes: tabla Otros Tributos + resumen fiscal (modelo AFIP).
     *
     * @param mixed $pdf Instancia FPDF.
     * @param mixed $afip_ticket Ticket AFIP.
     * @param mixed $sale Venta asociada.
     * @param mixed $afip_helper Helper AFIP.
     * @return void
     */
    protected static function print_footer_importes_block($pdf, $afip_ticket, $sale, $afip_helper): void
    {
        $start_y = $pdf->y + 5;

        /**
         * 5 / 200 en el PDF de siempre; la geometría de la hoja en un diseño con cajas. Las dos
         * columnas (tabla de Otros Tributos a la izquierda, importes a la derecha) se reparten la
         * mitad del ancho cada una, como siempre (97 + 98 sobre 200).
         */
        list($page_left, $page_width) = self::geometria($pdf);
        $row_h = 5;

        /**
         * Letra del comprobante resuelta antes de dibujar, para poder ocultar
         * el bloque "Otros Tributos" (tabla izquierda + renglón derecho) en
         * comprobantes de exportación (letra E).
         */
        $cbte_letra = (string) $afip_ticket->cbte_letra;
        $es_exportacion = $cbte_letra === 'E';

        /**
         * Columna izquierda: tabla "Otros Tributos" con encabezado y celdas bordeadas.
         * No se muestra en comprobantes de exportación.
         */
        $left_x = $page_left;
        $left_w = $page_width / 2 - 3;

        /**
         * Columnas de la tabla en la proporción de siempre (55 + 15 + 10 + 17 = 97). Sobre 200 mm
         * la escala es exactamente 1 (entera): el PDF de siempre no cambia ni en un decimal.
         */
        $escala = $left_w / 97;
        $col_desc_w = 55 * $escala;
        $col_det_w = 15 * $escala;
        $col_alic_w = 10 * $escala;
        $col_imp_w = 17 * $escala;

        /**
         * En una hoja más angosta (diseño con cajas en A5) la letra de la tabla se achica en la misma
         * proporción que las columnas: si no, "Per./Ret. de Impuesto a las Ganancias" se sale de su
         * celda. Sobre 200 mm es 1 y la letra queda en 7 / 8 como siempre.
         */
        $escala_de_letra = min(1, $escala);

        if (!$es_exportacion) {
            /**
             * Título con borde inferior solamente, como en el modelo AFIP.
             */
            $pdf->y = $start_y;
            $pdf->x = $left_x;
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->Cell($left_w, $row_h, 'Otros Tributos', 'B', 1, 'L');

            /**
             * Encabezado de columnas con fondo gris y borde completo.
             */
            $pdf->x = $left_x;
            $pdf->SetFillColor(210, 210, 210);
            $pdf->SetFont('Arial', 'B', 7 * $escala_de_letra);
            $pdf->Cell($col_desc_w, $row_h, 'Descripción', 1, 0, 'C', true);
            $pdf->Cell($col_det_w, $row_h, 'Detalle', 1, 0, 'C', true);
            $pdf->Cell($col_alic_w, $row_h, 'Alic. %', 1, 0, 'C', true);
            $pdf->Cell($col_imp_w, $row_h, 'Importe', 1, 1, 'C', true);

            /**
             * Filas de datos con borde y texto normal (sin relleno).
             */
            $pdf->SetFont('Arial', '', 8 * $escala_de_letra);
            $pdf->SetFillColor(255, 255, 255);
            foreach (self::$otros_tributos_rows as $row_label) {
                $pdf->x = $left_x;
                $pdf->Cell($col_desc_w, $row_h, $row_label, 1, 0, 'L');
                $pdf->Cell($col_det_w, $row_h, '', 1, 0, 'L');
                $pdf->Cell($col_alic_w, $row_h, '', 1, 0, 'R');
                $pdf->Cell($col_imp_w, $row_h, '0,00', 1, 1, 'R');
            }

            /**
             * Fila de subtotal con el código de moneda visible en la celda de descripción.
             */
            $moneda_code = (int) $sale->moneda_id === 2 ? ' USD' : '';
            $pdf->x = $left_x;
            $pdf->SetFont('Arial', '', 8 * $escala_de_letra);
            $pdf->Cell($col_desc_w + $col_det_w + $col_alic_w, $row_h, 'Importe Otros Tributos:'.$moneda_code, 1, 0, 'L');
            $pdf->Cell($col_imp_w, $row_h, '0,00', 1, 1, 'R');

            $left_end_y = $pdf->y;
        } else {
            $left_end_y = $start_y;
        }

        /**
         * Columna derecha: moneda y totales alineados a la derecha (107 / 98 en el PDF de siempre).
         */
        $right_x = $page_left + $page_width / 2 + 2;
        $right_w = $page_width / 2 - 2;
        $importes = AfipImportesResolver::resolve($afip_ticket, $afip_helper);
        $moneda_id = $sale->moneda_id;
        $moneda_label = self::get_footer_moneda_label($sale);

        /**
         * Primera línea de la columna derecha: moneda como texto simple alineado a la derecha.
         */
        $pdf->y = $start_y;
        $pdf->x = $right_x;
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell($right_w, $row_h, 'Moneda: '.$moneda_label, 0, 1, 'R');

        if ($cbte_letra === 'A' || $cbte_letra === 'B') {
            self::print_footer_right_row(
                $pdf, $right_x, $right_w,
                'Importe Neto Gravado:',
                Numbers::price($importes['gravado'], true, $moneda_id),
                false, $row_h
            );

            /**
             * 🔴 Se recorre por CLAVE INTERNA (la del bucket) y se imprime la ETIQUETA.
             * Antes se recorria una lista de etiquetas ('10.5', '2.5') y se la usaba tambien como
             * clave de lectura: el bucket '10' nunca se encontraba y el papel decia "IVA 10.5%: $0"
             * con 105 pesos de IVA adentro.
             *
             * Se imprimen LAS SEIS filas aunque den cero: el alto del bloque es fijo y
             * `estimate_footer_height()` lo cuenta.
             */
            foreach (AfipImportesResolver::keys() as $iva_key) {
                $importe_iva = 0;
                if (isset($importes['ivas'][$iva_key]['Importe'])) {
                    $importe_iva = (float) $importes['ivas'][$iva_key]['Importe'];
                }
                self::print_footer_right_row(
                    $pdf, $right_x, $right_w,
                    'IVA '.AfipImportesResolver::etiqueta_de_clave($iva_key).'%:',
                    Numbers::price($importe_iva, true, $moneda_id),
                    false, $row_h
                );
            }
        }

        if (!$es_exportacion) {
            self::print_footer_right_row($pdf, $right_x, $right_w, 'Importe Otros Tributos:', '0,00', false, $row_h);
        }

        $total = (float) $importes['total'];
        $formatted_total = Numbers::price($total, true, $moneda_id);
        if ($cbte_letra === 'E') {
            $formatted_total = Numbers::price($sale->total, true, $moneda_id);
            $total = (float) $sale->total;
        }

        /**
         * Importe Total: label y valor ambos en negrita, alto de fila levemente mayor.
         */
        self::print_footer_right_row($pdf, $right_x, $right_w, 'Importe Total:', $formatted_total, true, $row_h + 1);

        $right_end_y = $pdf->y;
        $pdf->y = max($left_end_y, $right_end_y);

        $pdf->y += 3;
    }

    /**
     * Resuelve la etiqueta de moneda para el pie fiscal.
     *
     * @param mixed $sale Venta asociada.
     * @return string
     */
    protected static function get_footer_moneda_label($sale): string
    {
        if ((int) $sale->moneda_id === 2) {
            return 'USD - Dólar Estadounidense';
        }

        if ($sale->moneda && !empty($sale->moneda->name)) {
            return (string) $sale->moneda->name;
        }

        return 'Peso Argentino';
    }

    /**
     * Imprime una fila de la columna de totales con label en negrita (izquierda) y valor (derecha).
     *
     * @param mixed $pdf Instancia FPDF.
     * @param float $x Posición X inicial.
     * @param float $total_width Ancho total de la fila.
     * @param string $label Texto del label (sin valor numérico).
     * @param string $value Valor numérico formateado (con símbolo de moneda si corresponde).
     * @param bool $bold_value Si true, el valor también se imprime en negrita (para Importe Total).
     * @param int $line_h Alto de línea.
     * @return void
     */
    protected static function print_footer_right_row($pdf, $x, $total_width, $label, $value, $bold_value = false, $line_h = 5): void
    {
        /**
         * Ancho para la columna de label; el resto para el valor numérico. 65 sobre los 98 de
         * siempre; en una hoja más angosta (diseño con cajas) se achica en la misma proporción.
         */
        $label_col_w = min(65, $total_width * 65 / 98);
        $value_col_w = $total_width - $label_col_w;

        $pdf->x = $x;
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell($label_col_w, $line_h, $label, 0, 0, 'L');

        $pdf->SetFont('Arial', $bold_value ? 'B' : '', 9);
        $pdf->Cell($value_col_w, $line_h, $value, 0, 1, 'R');
    }

    /**
     * Bloque oficial del pie: QR, logo AFIP, leyenda y datos de CAE (modelo AFIP).
     *
     * @param mixed $pdf Instancia FPDF.
     * @param mixed $afip_ticket Ticket AFIP.
     * @return void
     */
    protected static function print_footer_official_block($pdf, $afip_ticket): void
    {
        $footer_start_y = $pdf->y + 4;

        /** 5 / 200 en el PDF de siempre; la geometría de la hoja en un diseño con cajas. */
        list($page_left, $page_width) = self::geometria($pdf);
        $center_x = $page_left + ($page_width / 2);
        $qr_size = 45;
        $afip_logo_w = 40;
        $afip_logo_h = 18;
        $cae_block_w = 62;

        /** El CAE pegado al borde derecho del comprobante: 138 en el PDF de siempre (5 + 200 − 62 − 5). */
        $cae_block_x = $page_left + $page_width - $cae_block_w - 5;

        /**
         * Ancho de la leyenda central ("Comprobante Autorizado" y la aclaración de ARCA): 100 mm en
         * el PDF de siempre. En una hoja más angosta se achica para no montarse sobre el QR.
         */
        $center_text_w = min(100, $page_width - 2 * ($qr_size + 5));

        /**
         * Paginación centrada sobre el bloque AFIP.
         */
        $pdf->y = $footer_start_y;
        $pdf->x = $center_x - 25;
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(50, 4, 'Pág. '.$pdf->PageNo(), 0, 0, 'C');

        /**
         * QR fiscal a la izquierda.
         */
        $qr_bottom_y = $footer_start_y + $qr_size;
        self::print_afip_qr_image($pdf, $afip_ticket, $page_left, $footer_start_y + 2, $qr_size);

        /**
         * Logo AFIP y leyenda "Comprobante Autorizado" al centro.
         */
        $logo_path = public_path().'/afip/logo.jpg';
        $logo_x = $center_x - ($afip_logo_w / 2);
        $logo_y = $footer_start_y + 5;

        /**
         * Centro del bloque del medio (logo y leyendas): el de la hoja. En una hoja angosta de un
         * diseño con cajas (A5) el logo centrado se montaba sobre el CAE: ahí se achica (en su
         * proporción) para entrar entre el QR y el CAE, y las leyendas lo acompañan. En A4 la
         * condición nunca se cumple y el PDF de siempre queda igual.
         */
        $block_center_x = $center_x;
        if ($center_x + $afip_logo_w / 2 > $cae_block_x + 4) {
            $gap_start_x = $page_left + $qr_size + 2;
            $afip_logo_w = max(20, $cae_block_x + 2 - $gap_start_x);
            $afip_logo_h = $afip_logo_w * 18 / 40;
            $logo_x = $gap_start_x;
            $block_center_x = $gap_start_x + $afip_logo_w / 2;
        }

        if (file_exists($logo_path)) {
            $pdf->Image($logo_path, $logo_x, $logo_y, $afip_logo_w, $afip_logo_h);
        }

        $pdf->y = $logo_y + $afip_logo_h + 1;
        $pdf->x = $block_center_x - $center_text_w / 2;
        $pdf->SetFont('Arial', 'BI', 9);
        $pdf->Cell($center_text_w, 4, 'Comprobante Autorizado', 0, 1, 'C');

        $pdf->x = $block_center_x - $center_text_w / 2;
        $pdf->SetFont('Arial', '', 6);
        $pdf->MultiCell(
            $center_text_w,
            3,
            'Esta Administración Federal no se responsabiliza por los datos ingresados en el detalle de la operación',
            0,
            'C'
        );

        $center_end_y = $pdf->y;

        /**
         * CAE y vencimiento alineados a la derecha.
         */
        $pdf->y = $footer_start_y + 8;
        $pdf->x = $cae_block_x;
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(24, 5, 'CAE N°:', 0, 0, 'R');
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell($cae_block_w - 24, 5, (string) $afip_ticket->cae, 0, 1, 'L');

        $pdf->x = $cae_block_x;
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(42, 5, 'Fecha de Vto. de CAE:', 0, 0, 'R');
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell($cae_block_w - 42, 5, self::cae_expired_at_label($afip_ticket), 0, 1, 'L');

        $cae_end_y = $pdf->y;
        $pdf->y = max($qr_bottom_y, $center_end_y, $cae_end_y) + 2;
    }

    /**
     * Imprime el código QR AFIP en coordenadas fijas del pie fiscal.
     *
     * @param mixed $pdf Instancia FPDF.
     * @param mixed $afip_ticket Ticket AFIP.
     * @param float $x Posición X.
     * @param float $y Posición Y.
     * @param float $size Tamaño del QR en mm.
     * @return void
     */
    protected static function print_afip_qr_image($pdf, $afip_ticket, $x, $y, $size): void
    {
        AfipQrPdf::imprimir_codigo($pdf, $afip_ticket, $x, $y, $size);
    }

    /**
     * Formatea la fecha de vencimiento del CAE para impresión.
     *
     * @param mixed $afip_ticket
     * @return string
     */
    protected static function cae_expired_at_label($afip_ticket): string
    {
        $cae_expired_at = $afip_ticket->cae_expired_at;
        if ($cae_expired_at instanceof \DateTimeInterface) {
            return $cae_expired_at->format('d/m/Y');
        }

        /**
         * Compatibilidad con formato legacy almacenado como string.
         */
        return substr((string) $cae_expired_at, 0, 10);
    }

    /**
     * Dibuja un rectángulo con cuatro líneas.
     *
     * @param mixed $pdf
     * @param float $x
     * @param float $y
     * @param float $w
     * @param float $h
     * @return void
     */
    protected static function draw_box($pdf, $x, $y, $w, $h): void
    {
        $pdf->Line($x, $y, $x + $w, $y);
        $pdf->Line($x + $w, $y, $x + $w, $y + $h);
        $pdf->Line($x + $w, $y + $h, $x, $y + $h);
        $pdf->Line($x, $y + $h, $x, $y);
    }

    /**
     * El comprobante como se lo nombra: letra, punto de venta (5) y número (8), "B 00001-00000027".
     * Los mismos ceros que el encabezado fiscal (punto de venta y N° de comprobante, con left_pad()).
     *
     * @param mixed $afip_ticket
     * @return string
     */
    public static function numero_de_comprobante($afip_ticket): string
    {
        return trim((string) $afip_ticket->cbte_letra.' '
            .self::left_pad((string) $afip_ticket->punto_venta, 5).'-'
            .self::left_pad((string) $afip_ticket->cbte_numero, 8));
    }

    /**
     * Completa con ceros a la izquierda para códigos AFIP.
     *
     * @param string $value
     * @param int $length
     * @return string
     */
    protected static function left_pad(string $value, int $length): string
    {
        return str_pad($value, $length, '0', STR_PAD_LEFT);
    }
}
