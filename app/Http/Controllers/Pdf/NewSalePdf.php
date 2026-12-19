<?php

namespace App\Http\Controllers\Pdf;

use App\Http\Controllers\CommonLaravel\Helpers\PdfHelper;
use App\Http\Controllers\Helpers\GeneralHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\PdfDocument\LineDiscountUnitPriceHelper;
use App\Http\Controllers\Helpers\PdfNegritaHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Pdf\Afip\AfipPdfHelper;
use App\Http\Controllers\Pdf\Afip\TicketInfoHelper;
use App\Http\Controllers\Pdf\Puntos\PuntosComprobanteHelper;
use App\Models\Address;
use App\Models\PdfColumnProfile;
use App\Models\User;
use App\Services\PdfColumnService;
use fpdf;
/** require_once y no require: con un require pelado, cargar este archivo en un proceso donde FPDF ya está declarada (los tests) muere con 'Cannot declare class FPDF'. */
require_once(__DIR__.'/../CommonLaravel/fpdf/fpdf.php');

class NewSalePdf extends fpdf
{
    /** @var bool Opción del negocio (misión soporte-t205-m77): la columna Precio sale con el descuento del renglón. Se calcula una vez por PDF. */
    private $line_discount_in_unit_price = false;

    /**
     * Constructor principal del PDF nuevo con perfil de columnas.
     *
     * @param mixed       $sale                  Venta a imprimir.
     * @param mixed       $pdf_column_profile_id Perfil pedido (null = el predeterminado).
     * @param mixed       $afip_ticket_id        Factura a imprimir (null = remito).
     * @param string|null $origin                'tienda' prioriza el perfil predeterminado de la tienda.
     * @param bool        $emitir                true (siempre, en producción) manda el PDF al navegador y
     *                                           termina el script (`Output(); exit;`). false deja el
     *                                           documento armado y vuelve, para que un test pueda leer
     *                                           el binario con Output('S'): solo existe para eso.
     */
    public function __construct($sale, $pdf_column_profile_id, $afip_ticket_id, $origin = null, $emitir = true)
    {

        $user = User::find($sale->user_id);
        /**
         * Con afip_ticket_id solo perfiles fiscales; sin factura solo remito/venta.
         */
        $only_afip_ticket_profile = $afip_ticket_id ? true : false;
        /**
         * Cuando el request viene de la tienda, se prioriza el perfil marcado como default de tienda.
         */
        $prefer_default_column = ($origin === 'tienda') ? 'is_default_tienda' : null;
        $this->pdf_column_profile = PdfColumnService::get_profile_for_print(
            $user->id,
            'sale',
            $pdf_column_profile_id,
            $only_afip_ticket_profile,
            $prefer_default_column
        );
        $this->profile_columns = $this->get_profile_columns();

        parent::__construct();
        $this->SetAutoPageBreak(false);
        $this->start_x = 5;
        $this->b = 0;
        $this->line_height = 5;
        $this->table_header_line_height = 7;
        $this->sale = $sale;
        /* Precarga marca/categoria/subcategoria/proveedor para las columnas de relacion del perfil. */
        PdfColumnService::eager_load_sale_article_relations($this->sale);
        // Opción del negocio: precio unitario con el descuento del renglón (se lee una vez por PDF, nunca por proceso).
        $this->line_discount_in_unit_price = LineDiscountUnitPriceHelper::enabled_for_user($sale->user_id);
        $this->user = $user;
        $this->total_sale = 0;

        $this->total_articles = 0;
        $this->total_promocion_vinotecas = 0;
        $this->total_combos = 0;
        $this->total_services = 0;

        /**
         * total_bruto se inicializa ACÁ, y no solamente donde se calcula, porque
         * render_totals_box_snapshot() lo LEE para guardarlo antes de llamar a
         * print_totals_box(), que es justamente quien lo asigna. En un perfil no fiscal
         * con "totales en cada hoja", Footer() dispara ese snapshot antes de que ningún
         * otro camino haya tocado la propiedad (print_totals_only_on_last_page_when_needed()
         * hace return apenas ve show_totals_on_each_page), y en PHP 7.4 leer una propiedad
         * dinámica inexistente emite un notice que HandleExceptions convierte en
         * ErrorException: el PDF no se genera. Rompió en producción el 4/8/2026 (v3.3.3).
         * No sacar esta línea "porque total_bruto ya se calcula más abajo": se calcula
         * DESPUÉS de la primera lectura.
         */
        $this->total_bruto = 0;

        /**
         * Flag para decidir si este perfil imprime comprobante fiscal AFIP.
         */
        $this->is_afip_ticket = $this->pdf_column_profile ? (bool) $this->pdf_column_profile->is_afip_ticket : false;
        /**
         * Flag para controlar impresión de totales por cada página.
         */
        $this->show_totals_on_each_page = $this->pdf_column_profile ? (bool) $this->pdf_column_profile->show_totals_on_each_page : false;
        /**
         * Flag para mostrar tabla de comisiones en bloque de footer.
         */
        $this->show_comissions = $this->pdf_column_profile
            ? $this->normalize_boolean($this->pdf_column_profile->show_comissions, false)
            : false;
        /**
         * Flag para mostrar total costos en bloque de footer.
         */
        $this->show_total_costs = $this->pdf_column_profile
            ? $this->normalize_boolean($this->pdf_column_profile->show_total_costs, false)
            : false;
        /**
         * Flag para controlar visibilidad del total general en el pie del PDF.
         * Default true para mantener comportamiento en perfiles legacy.
         */
        $this->show_total_in_footer = $this->pdf_column_profile
            ? $this->normalize_boolean($this->pdf_column_profile->show_total_in_footer, true)
            : true;
        /**
         * Flag para controlar visibilidad de la línea "Sub Total" en el pie del PDF.
         * Solo tiene efecto cuando hay descuentos/recargos (total_bruto != total).
         * Default true para mantener el comportamiento de perfiles legacy.
         */
        $this->show_subtotal_in_footer = $this->pdf_column_profile
            ? $this->normalize_boolean($this->pdf_column_profile->show_subtotal_in_footer, true)
            : true;
        /**
         * Modo de listado de descuentos/recargos en el pie: 'descriptivo' (default) o 'simple'.
         * 'descriptivo' imprime monto + (%/nombre) + nuevo total acumulado (comportamiento clásico).
         * 'simple' imprime solo "% Nombre", sin montos ni totales parciales.
         */
        $this->discount_display_mode = ($this->pdf_column_profile && $this->pdf_column_profile->discount_display_mode === 'simple')
            ? 'simple'
            : 'descriptivo';
        /**
         * Texto libre del pie de página; se renderiza con MultiCell debajo de los totales.
         * Sigue la misma regla de visibilidad que show_totals_on_each_page.
         */
        $this->footer_text = $this->pdf_column_profile ? ($this->pdf_column_profile->footer_text ?: '') : '';
        /**
         * Cuando es true, el header imprime la fecha actual del servidor
         * en lugar de la fecha en que se creó el comprobante.
         * Default false para mantener comportamiento legacy.
         */
        $this->use_current_date = $this->pdf_column_profile
            ? (bool) $this->pdf_column_profile->use_current_date
            : false;
        /**
         * Flag para controlar si las observaciones del cliente (clients.description) se
         * imprimen en el PDF. Default true para mantener el comportamiento legacy (se
         * imprimían siempre que el cliente tuviera observaciones cargadas).
         */
        $this->show_client_description = $this->pdf_column_profile
            ? $this->normalize_boolean($this->pdf_column_profile->show_client_description, true)
            : true;

        /**
         * Tamaño del logo en mm. Prioridad: perfil (logo_size_mm) -> global del dueño (pdf_image_size) -> 35.
         * 35 reproduce el valor histórico del header fiscal cuando no hay nada configurado.
         */
        $this->logo_size_mm = 35;
        if ($this->pdf_column_profile
            && $this->pdf_column_profile->logo_size_mm !== null
            && $this->pdf_column_profile->logo_size_mm !== ''
            && (int) $this->pdf_column_profile->logo_size_mm > 0
        ) {
            $this->logo_size_mm = (int) $this->pdf_column_profile->logo_size_mm;
        } elseif ($this->user && $this->user->pdf_image_size) {
            $this->logo_size_mm = (int) $this->user->pdf_image_size;
        }

        /**
         * Comprobante AFIP solicitado para impresión fiscal.
         */
        $this->afip_ticket = null;
        /**
         * Helper compartido de datos AFIP/ARCA.
         */
        $this->ticket_info_helper = null;
        /**
         * Helper AFIP consumido por resolvers de columnas (iva/subtotales).
         */
        $this->afip_helper = null;
        // dd($this->is_afip_ticket);
        if ($this->is_afip_ticket) {
            $this->afip_ticket = TicketInfoHelper::resolve_afip_ticket_for_sale($this->sale, $afip_ticket_id);
            $this->ticket_info_helper = new TicketInfoHelper($this->afip_ticket, $this->sale, $this->user);
            $this->afip_helper = $this->ticket_info_helper->afip_helper();
        }

        $this->AddPage();
        $this->items();
        /**
         * Las observaciones ahora pertenecen al pie del documento: se imprimen
         * desde Footer() (en cada página) o desde print_totals_only_on_last_page_when_needed()
         * (solo en la última), según el flag show_totals_on_each_page del perfil.
         */
        $this->print_totals_only_on_last_page_when_needed();

        if (! $emitir) {
            return;
        }

        // if ($save_doc_as) {
        //     $this->Output('F', storage_path().'/app/public/oscar-pdf/'.$save_doc_as, true);
        // } else {
            $this->Output();
            exit;
        // }
    }

    /**
     * Obtiene columnas visibles desde relación belongs_to_many + pivot.
     */
    private function get_profile_columns()
    {
        if (! $this->pdf_column_profile) {
            return [];
        }
        if (! $this->pdf_column_profile->relationLoaded('pdf_column_options')) {
            $this->pdf_column_profile->load('pdf_column_options');
        }

        /**
         * Ids de las columnas cuyo VALOR va en negrita (perfil.bold_columns, misión
         * pdf-negrita-perfil). Sin la clave o null = ninguna: el PDF de siempre.
         */
        $bold_ids = PdfNegritaHelper::bold_option_ids($this->pdf_column_profile);

        $rows = [];
        foreach ($this->pdf_column_profile->pdf_column_options as $option) {
            $visible = isset($option->pivot->visible) ? (bool) $option->pivot->visible : true;
            if (! $visible) {
                continue;
            }
            $rows[] = [
                'label' => $option->label,
                'value_resolver' => $option->value_resolver,
                'order' => isset($option->pivot->order) ? (int) $option->pivot->order : 0,
                'width' => isset($option->pivot->width) ? (int) $option->pivot->width : (int) $option->default_width,
                'wrap_content' => isset($option->pivot->wrap_content) ? (bool) $option->pivot->wrap_content : false,
                /** Negrita del valor de esta columna (el encabezado de la tabla ya es negrita). */
                'bold' => in_array((int) $option->id, $bold_ids, true),
            ];
        }

        usort($rows, function ($a, $b) {
            return $a['order'] <=> $b['order'];
        });

        return $rows;
    }

    /**
     * Header del PDF nuevo con columnas dinámicas.
     */
    public function Header()
    {
        /**
         * header_layout efectivo: el guardado en el perfil (prompt 437) o, si el perfil
         * no tiene uno propio, el default por código (mismo orden que dejó el grupo 100).
         * En perfiles fiscales se fuerza además la presencia de los campos obligatorios
         * (razon_social, domicilio_comercial, condicion_iva, punto_venta, cuit,
         * ingresos_brutos, inicio_actividades, numero_comprobante, fecha_emision),
         * aunque el layout guardado no los tenga.
         */
        $header_layout = ($this->pdf_column_profile && !empty($this->pdf_column_profile->header_layout))
            ? $this->pdf_column_profile->header_layout
            : PdfColumnProfile::default_header_layout($this->is_afip_ticket);

        if ($this->is_afip_ticket) {
            $header_layout = AfipPdfHelper::enforce_fiscal_required_fields($header_layout);
        }

        /**
         * Perfil fiscal: header AFIP/ARCA dedicado sin pasar por PdfHelper comercial.
         */
        if ($this->is_afip_ticket && $this->afip_ticket) {
            AfipPdfHelper::header($this, $this->afip_ticket, $this->sale, $this->user, $header_layout);
            AfipPdfHelper::table_header($this, $this->getFields());
            return;
        }

        /**
         * Perfil no fiscal (remito): header unificado con el mismo diseño que la
         * factura fiscal (recuadro de letra dinámico, título del negocio 18pt,
         * campos del emisor configurables por header_layout a la izquierda/derecha),
         * sin banda "ORIGINAL" ni datos exclusivos de AFIP. El cuadrante izquierdo
         * del bloque del cliente (receptor) también es configurable en este camino.
         */
        /**
         * Cuenta corriente para el cuadrante derecho del bloque del cliente del
         * remito no fiscal: se calcula acá (mismo gating que antes usaba el
         * recuadro suelto) y se pasa ya resuelta al header comercial. null cuando
         * la venta no corresponde a cuenta corriente (contado) -> cuadrante derecho vacio.
         */
        $current_acount_data = null;
        if (
            $this->show_total_in_footer
            && !is_null($this->sale->client)
            && $this->sale->save_current_acount
            && !is_null($this->sale->current_acount)
        ) {
            $current_acount_data = PdfHelper::buildCurrentAcountData(
                $this,
                $this->sale->current_acount,
                $this->sale->total
            );
        }

        AfipPdfHelper::header_comercial($this, $this->sale, $this->user, $header_layout, $current_acount_data);

        /**
         * Vendedor: se preserva debajo del header unificado cuando la extensión
         * 'vendedor_en_sale_pdf' está activa y la venta tiene empleado asociado.
         * El remito ya mostraba esta línea antes de unificar el header con AFIP.
         */
        if (
            UserHelper::hasExtencion('vendedor_en_sale_pdf', $this->user)
            && $this->sale->employee
        ) {
            PdfHelper::extra_info($this, [
                'extra_info' => [
                    'Vendedor' => $this->sale->employee->name,
                ],
            ]);
        }

        /**
         * Descripción del cliente ("Observaciones"): se dibuja debajo del header
         * unificado. Se pasa $this->y como $start_y para que la caja arranque donde
         * terminó el header (client_description ahora cierra en $start_y + 20,
         * o donde termine el texto si es más largo, en vez de un 52 hardcodeado).
         * Gateado por show_client_description: el perfil decide si este bloque se imprime.
         */
        if (
            $this->show_client_description
            && !is_null($this->sale->client)
            && !is_null($this->sale->client->description)
        ) {
            PdfHelper::client_description($this, $this->sale->client, $this->y);
        }

        /**
         * Header de columnas de la tabla de ítems, igual al que usa el path fiscal,
         * para que la tabla quede consistente entre ambos tipos de comprobante.
         */
        AfipPdfHelper::table_header($this, $this->getFields());
    }

    function get_titulo() {
        $titulo = $this->afip_ticket->afip_information->razon_social;
        if ($this->afip_ticket->afip_information->owner_name && $this->afip_ticket->afip_information->owner_name != '') {
            $titulo .= ' - '.$this->afip_ticket->afip_information->owner_name;
        } 
        return $titulo;
    }

    function getPuntoVenta() {
        $letras_faltantes = 5 - strlen($this->afip_ticket->punto_venta);
        $punto_venta = '';
        for ($i=0; $i < $letras_faltantes; $i++) { 
            $punto_venta .= '0'; 
        }
        $punto_venta  .= $this->afip_ticket->punto_venta;
        return $punto_venta;
    }

    function getNumCbte() {
        $letras_faltantes = 8 - strlen($this->afip_ticket->cbte_numero);
        $cbte_numero = '';
        for ($i=0; $i < $letras_faltantes; $i++) { 
            $cbte_numero .= '0'; 
        }
        $cbte_numero  .= $this->afip_ticket->cbte_numero;
        return $cbte_numero;
    }

    /**
     * Footer con total general y pie de página opcional.
     * Cuando hay footer_text, reposiciona Y para que ambos bloques quepan en la página.
     */
    public function Footer()
    {
        if (!$this->is_afip_ticket && $this->should_print_totals_in_footer()) {

            $this->y += 5;

            $this->x = $this->start_x;
            /**
             * Caja de totales COMPLETA (Sub Total + descuentos/recargos + Total),
             * la MISMA que el path de última página (print_totals_box()), replicada
             * en el pie de CADA hoja. Se dibuja con render_totals_box_snapshot()
             * (fija los acumuladores a los totales finales por bucket y los
             * restaura) para que salga idéntica y correcta en todas las hojas sin
             * corromper la suma incremental que hacen los ítems. Reemplaza al
             * enfoque del prompt 533 (Cell suelto vía descuentos_y_recargos()),
             * que mostraba solo el Total en cada hoja.
             */
            if ($this->should_print_total_in_footer()) {
                $this->render_totals_box_snapshot();
            }
            $this->print_optional_footer_extras();
            $this->print_footer_text_block();
        }

        /**
         * En perfiles fiscales se imprime bloque AFIP/ARCA en el pie,
         * seguido del texto de pie de página si está configurado.
         */
        if ($this->is_afip_ticket && $this->ticket_info_helper && $this->ticket_info_helper->has_afip_context() && $this->should_print_totals_in_footer()) {
            /**
             * Las observaciones son parte del pie fiscal y van ARRIBA de todo el
             * bloque AFIP/ARCA (tabla Otros Tributos, importes, QR y logo ARCA).
             * Al imprimirlas dentro de este branch fiscal se repiten en cada hoja
             * igual que el resto del pie cuando el perfil pide "pie en cada hoja".
             */
            $this->print_observations_block();
            AfipPdfHelper::footer(
                $this,
                $this->afip_ticket,
                $this->sale,
                $this->user,
                $this->afip_helper,
                $this->should_print_total_in_footer()
            );
            $this->print_optional_footer_extras();
            $this->print_footer_text_block();
        }

        /**
         * Las observaciones pertenecen al pie del documento y se repiten en cada
         * página cuando el perfil pide mostrar el pie en todas las hojas.
         * No depende de show_total_in_footer ni de footer_text: es un bloque propio.
         * El espacio ya fue reservado en get_items_page_break_limit_y(), por lo que
         * acá no se dispara ningún salto de página (no es seguro llamar AddPage()
         * desde dentro de Footer(), FPDF lo invoca recursivamente).
         *
         * Solo perfil comercial (remito): en perfil fiscal las observaciones ya se
         * imprimieron ARRIBA del bloque AFIP (ver branch fiscal más arriba), así que
         * acá se excluye el caso fiscal para no dibujarlas dos veces.
         */
        if (!$this->is_afip_ticket && $this->should_print_totals_in_footer()) {
            $this->print_observations_block();
        }
    }

    /**
     * Cache de los renglones informativos de puntos (sumados + acumulados).
     *
     * @var array<int, string>|null
     */
    private $puntos_rows = null;

    /**
     * Los renglones de puntos de esta venta, calculados una sola vez.
     *
     * 🔴 La memoización NO es una optimización opcional. Estos renglones se piden desde tres
     * lugares —estimate_totals_box_height() para medir, print_totals_box() para dibujar, y el
     * pie de CADA hoja vía render_totals_box_snapshot()— y detrás hay dos consultas (el libro
     * de movimientos y el saldo). Sin cache, un remito de seis páginas las pagaría trece veces.
     *
     * @return array<int, string>
     */
    private function get_puntos_rows(): array
    {
        if ($this->puntos_rows === null) {
            $this->puntos_rows = PuntosComprobanteHelper::renglones_puntos($this->sale, $this->user);
        }

        return $this->puntos_rows;
    }

    function descuentos_y_recargos($total_bruto_override = null) {

        /**
         * Si se pasa un valor explícito (ej. el total bruto final precalculado
         * para el pie de "cada página"), se usa ese. Si no, se mantiene el
         * cálculo incremental de siempre (correcto en el path de última página,
         * donde este método se llama después de haber impreso todos los ítems).
         */
        $this->total_bruto = $total_bruto_override !== null
            ? $total_bruto_override
            : $this->total_articles + $this->total_combos + $this->total_promocion_vinotecas + $this->total_services;

        if (
            $this->total_bruto != $this->sale->total
            || PuntosComprobanteHelper::tiene_canje($this->sale)
        ) {

            /**
             * La línea "Sub Total" solo se imprime si el perfil lo pide (show_subtotal_in_footer).
             * Los descuentos y recargos se siguen imprimiendo siempre, sin importar el flag.
             */
            if ($this->show_subtotal_in_footer) {

                $this->y += 2;

                $text = 'Sub Total: '.Numbers::price($this->total_bruto, true, $this->sale->moneda_id);

                $this->SetFont('Arial', 'B', 12);
                $this->Cell(
                    200,
                    7,
                    $text,
                    $this->b,
                    1,
                    'R'
                );
            }

            $this->discounts();
            $this->surchages();
            $this->canje_de_puntos();
        }

        $this->renglones_de_puntos();
    }

    /**
     * El renglón del canje de puntos del path FISCAL (AFIP/ARCA).
     *
     * 🔴 Va acá arriba y NO adentro del cuadro de importes de AFIP. El cuadro fiscal lo arma
     * AfipPdfHelper::print_footer_importes_block() con los importes que se le declararon a
     * AFIP, donde gravado + IVA = Importe Total; meterle un renglón de descuento lo dejaría
     * sin cerrar. El canje ya está prorrateado en el precio de cada artículo
     * (AfipItemCalculator), así que el Importe Total fiscal ya es el neto: lo que faltaba era
     * decir POR QUÉ, entre el Sub Total bruto de esta sección y ese importe.
     *
     * @return void
     */
    function canje_de_puntos() {

        $texto = PuntosComprobanteHelper::renglon_descuento($this->sale);

        if (is_null($texto)) {
            return;
        }

        $this->x = $this->start_x;
        $this->SetFont('Arial', '', 9);
        $this->Cell(
            200,
            7,
            $texto,
            $this->b,
            1,
            'R'
        );
    }

    /**
     * Los renglones informativos de puntos del path fiscal: cuántos sumó y cuánto acumula.
     *
     * @return void
     */
    function renglones_de_puntos() {

        $renglones = $this->get_puntos_rows();

        if (!count($renglones)) {
            return;
        }

        $this->SetFont('Arial', 'I', 9);

        foreach ($renglones as $renglon) {
            $this->x = $this->start_x;
            $this->Cell(
                200,
                5,
                $renglon,
                $this->b,
                1,
                'R'
            );
        }
    }



    /*
     * 🔴 Con `aplicar_descuentos_directo_a_items` el descuento YA ESTA adentro del precio de cada
     * renglon (mision descuentos-aplicar-al-precio-del-articulo, 8/10/2026): no se lista ni se
     * descuenta de los acumuladores, igual que `surchages()` con su opcion hermana. Las TRES
     * funciones de descuentos de este archivo (`discounts()`, `count_discount_rows()` y
     * `build_discount_rows()`) tienen que seguir esta misma condicion: si una se separa de las otras,
     * la caja de totales mide una altura distinta de lo que imprime.
     */
    function discounts() {
        if (
            count($this->sale->discounts) >= 1
            && !$this->sale->aplicar_descuentos_directo_a_items
        ) {

            $this->y += 5;

            $this->SetFont('Arial', 'B', 9);


            foreach ($this->sale->discounts as $discount) {
                
                $total_descuento = 0;
                
                $this->x = $this->start_x;
                
                $monto_descuento = $this->total_articles * floatval($discount->pivot->percentage) / 100;
                $this->total_articles -= $monto_descuento;
                $total_descuento += $monto_descuento;

                $monto_descuento = $this->total_combos * floatval($discount->pivot->percentage) / 100;
                $this->total_combos -= $monto_descuento;
                $total_descuento += $monto_descuento;

                $monto_descuento = $this->total_promocion_vinotecas * floatval($discount->pivot->percentage) / 100;
                $this->total_promocion_vinotecas -= $monto_descuento;
                $total_descuento += $monto_descuento;

                if ($this->sale->discounts_in_services) {
                    
                    $monto_descuento = $this->total_services * floatval($discount->pivot->percentage) / 100;
                    $this->total_services -= $monto_descuento;
                    $total_descuento += $monto_descuento;
                }

                $this->total_bruto -= $total_descuento;

                $text = 'Menos '.Numbers::price($total_descuento, true, $this->sale->moneda_id).' ('.$discount->pivot->percentage.'% '.$discount->name.') = '.Numbers::price($this->total_bruto, true);

                $this->Cell(
                    200, 
                    7, 
                    $text, 
                    $this->b, 
                    1, 
                    'R'
                );
            }
            if (count($this->sale->services) > 0) {
                $this->x = $this->start_x;
                if ($this->sale->discounts_in_services) {
                    $text = 'Se aplican descuentos a los servicios';
                } else {
                    $text = 'No se aplican descuentos a los servicios';
                }
                $this->Cell(
                    200, 
                    7, 
                    $text, 
                    $this->b, 
                    1, 
                    'R'
                );
            } 
        }
    }

    function surchages() {
        if (
            count($this->sale->surchages) >= 1
            && !$this->sale->aplicar_recargos_directo_a_items
        ) {
            $this->SetFont('Arial', '', 9);
            // $total_articles = $this->total_articles;
            // $total_services = $this->total_services;
            // $total_combos = $this->total_combos;
            // dd($total_combos);


            foreach ($this->sale->surchages as $surchage) {
                $this->x = $this->start_x;
                
                $total_recargo = 0;


                $monto_recargo = $this->total_articles * floatval($surchage->pivot->percentage) / 100;
                $this->total_articles += $monto_recargo;
                $total_recargo += $monto_recargo;


                $monto_recargo = $this->total_combos * floatval($surchage->pivot->percentage) / 100;
                $this->total_combos += $monto_recargo;
                $total_recargo += $monto_recargo;

                $monto_recargo = $this->total_promocion_vinotecas * floatval($surchage->pivot->percentage) / 100;
                $this->total_promocion_vinotecas += $monto_recargo;
                $total_recargo += $monto_recargo;

                // dd($this->sale->discounts_in_services);
                if ($this->sale->surchages_in_services) {
                    
                    $monto_recargo = $this->total_services * floatval($surchage->pivot->percentage) / 100;
                    $this->total_services += $monto_recargo;
                    $total_recargo += $monto_recargo;
                // dd($total_recargo);
                }

                // $total_with_discounts = $this->total_articles + $this->total_services + $this->total_combos + $this->total_promocion_vinotecas;

                $this->total_bruto += $total_recargo;

                $text = 'Mas '.Numbers::price($total_recargo, true, $this->sale->moneda_id).' ('.$surchage->pivot->percentage.'% '.$surchage->name.') = '.Numbers::price($this->total_bruto, true);

                $this->Cell(
                    200, 
                    7, 
                    $text, 
                    $this->b, 
                    1, 
                    'R'
                );

            }
            if (count($this->sale->services) > 0) {
                $this->x = $this->start_x;
                if ($this->sale->surchages_in_services) {
                    $text = 'Se aplican recargos a los servicios';
                } else {
                    $text = 'No se aplican recargos a los servicios';
                }
                $this->Cell(
                    200, 
                    7, 
                    $text, 
                    $this->b, 
                    1, 
                    'R'
                );
            } 
        }
    }

    /**
     * El renglón que explica el ajuste del total forzado (misión forzar-total-por-monto,
     * 17/9/2026), o null si esta venta no se forzó.
     *
     * 🔴 SE IMPRIME SIEMPRE QUE HAYA FORZADO, TAMBIÉN EN MODO 'simple'. Los renglones de
     * descuentos y recargos esconden el monto en ese modo porque ahí el dato es el PORCENTAJE y
     * el monto es una cuenta derivada que el cliente puede rehacer. Acá es al revés: el ajuste ES
     * un monto, no hay porcentaje del que derivarlo, y sin él quedarían un Sub Total y un Total
     * distintos con un renglón en el medio que no explica la diferencia. Lucas pidió
     * explícitamente que el comprobante muestre el desglose entero (`Sub Total: 4.012` / el
     * ajuste / `Total: 4.000`), no que esconda el subtotal.
     *
     * @return string|null
     */
    private function renglon_total_forzado()
    {
        /** @var float $monto Monto con signo. Negativo = descuento, positivo = recargo, 0 = no hubo. */
        $monto = SaleHelper::get_forzar_total_monto($this->sale);

        if ($monto == 0) {
            return null;
        }

        /**
         * El texto arranca con Menos/Mas igual que los renglones de descuentos y recargos, para
         * que la columna se lea de corrido. El monto va en valor absoluto: el signo ya lo dice la
         * palabra, y un "Menos -$12,00" se lee como un recargo.
         */
        $palabra = $monto < 0 ? 'Menos ' : 'Mas ';

        return $palabra.Numbers::price(abs($monto), true, $this->sale->moneda_id).' (ajuste del total)';
    }

    /**
     * Cuenta cuántos renglones va a producir build_discount_rows() sin mutar totales.
     * Se usa únicamente para estimar la altura de la caja de totales antes de dibujarla
     * (estimate_totals_box_height()), evitando así llamar a build_discount_rows() dos veces
     * (lo que aplicaría los descuentos por duplicado sobre total_articles/total_combos/etc.).
     *
     * @return int
     */
    private function count_discount_rows(): int
    {
        if (count($this->sale->discounts) < 1 || $this->sale->aplicar_descuentos_directo_a_items) {
            return 0;
        }

        $count = count($this->sale->discounts);

        if (count($this->sale->services) > 0) {
            $count++;
        }

        return $count;
    }

    /**
     * Cuenta cuántos renglones va a producir build_surchage_rows() sin mutar totales.
     * Mismo motivo que count_discount_rows(): solo para estimar altura sin efectos secundarios.
     *
     * @return int
     */
    private function count_surchage_rows(): int
    {
        if (count($this->sale->surchages) < 1 || $this->sale->aplicar_recargos_directo_a_items) {
            return 0;
        }

        $count = count($this->sale->surchages);

        if (count($this->sale->services) > 0) {
            $count++;
        }

        return $count;
    }

    /**
     * Arma los renglones de texto del bloque de descuentos para la caja de totales del
     * path no fiscal de última página, mutando los totales corrientes (total_articles,
     * total_combos, total_promocion_vinotecas, total_services y total_bruto) exactamente
     * igual que discounts(), pero sin imprimir nada: cada renglón se acumula en un array
     * para poder medir la altura de la caja antes de dibujarla (Rect) y luego escribir
     * el texto encima. El formato de cada renglón depende de discount_display_mode:
     * 'descriptivo' (monto + %/nombre + nuevo total) o 'simple' (solo %/nombre).
     *
     * @return array<int, string>
     */
    private function build_discount_rows(): array
    {
        $rows = [];

        if (
            count($this->sale->discounts) >= 1
            && !$this->sale->aplicar_descuentos_directo_a_items
        ) {

            foreach ($this->sale->discounts as $discount) {

                $total_descuento = 0;

                $monto_descuento = $this->total_articles * floatval($discount->pivot->percentage) / 100;
                $this->total_articles -= $monto_descuento;
                $total_descuento += $monto_descuento;

                $monto_descuento = $this->total_combos * floatval($discount->pivot->percentage) / 100;
                $this->total_combos -= $monto_descuento;
                $total_descuento += $monto_descuento;

                $monto_descuento = $this->total_promocion_vinotecas * floatval($discount->pivot->percentage) / 100;
                $this->total_promocion_vinotecas -= $monto_descuento;
                $total_descuento += $monto_descuento;

                if ($this->sale->discounts_in_services) {

                    $monto_descuento = $this->total_services * floatval($discount->pivot->percentage) / 100;
                    $this->total_services -= $monto_descuento;
                    $total_descuento += $monto_descuento;
                }

                $this->total_bruto -= $total_descuento;

                if ($this->discount_display_mode === 'simple') {
                    /**
                     * Modo simple: solo porcentaje + nombre del descuento, sin monto ni total parcial.
                     */
                    $rows[] = $discount->pivot->percentage.'% '.$discount->name;
                } else {
                    /**
                     * Modo descriptivo (default): mismo texto histórico.
                     */
                    $rows[] = 'Menos '.Numbers::price($total_descuento, true, $this->sale->moneda_id).' ('.$discount->pivot->percentage.'% '.$discount->name.') = '.Numbers::price($this->total_bruto, true);
                }
            }

            if (count($this->sale->services) > 0) {
                $rows[] = $this->sale->discounts_in_services
                    ? 'Se aplican descuentos a los servicios'
                    : 'No se aplican descuentos a los servicios';
            }
        }

        return $rows;
    }

    /**
     * Arma los renglones de texto del bloque de recargos para la caja de totales del
     * path no fiscal de última página. Misma lógica y motivo que build_discount_rows():
     * muta los totales corrientes igual que surchages() pero devuelve un array de
     * renglones en vez de imprimir con Cell().
     *
     * @return array<int, string>
     */
    private function build_surchage_rows(): array
    {
        $rows = [];

        if (
            count($this->sale->surchages) >= 1
            && !$this->sale->aplicar_recargos_directo_a_items
        ) {

            foreach ($this->sale->surchages as $surchage) {

                $total_recargo = 0;

                $monto_recargo = $this->total_articles * floatval($surchage->pivot->percentage) / 100;
                $this->total_articles += $monto_recargo;
                $total_recargo += $monto_recargo;

                $monto_recargo = $this->total_combos * floatval($surchage->pivot->percentage) / 100;
                $this->total_combos += $monto_recargo;
                $total_recargo += $monto_recargo;

                $monto_recargo = $this->total_promocion_vinotecas * floatval($surchage->pivot->percentage) / 100;
                $this->total_promocion_vinotecas += $monto_recargo;
                $total_recargo += $monto_recargo;

                if ($this->sale->surchages_in_services) {

                    $monto_recargo = $this->total_services * floatval($surchage->pivot->percentage) / 100;
                    $this->total_services += $monto_recargo;
                    $total_recargo += $monto_recargo;
                }

                $this->total_bruto += $total_recargo;

                if ($this->discount_display_mode === 'simple') {
                    /**
                     * Modo simple: solo porcentaje + nombre del recargo, sin monto ni total parcial.
                     */
                    $rows[] = $surchage->pivot->percentage.'% '.$surchage->name;
                } else {
                    /**
                     * Modo descriptivo (default): mismo texto histórico.
                     */
                    $rows[] = 'Mas '.Numbers::price($total_recargo, true, $this->sale->moneda_id).' ('.$surchage->pivot->percentage.'% '.$surchage->name.') = '.Numbers::price($this->total_bruto, true);
                }
            }

            if (count($this->sale->services) > 0) {
                $rows[] = $this->sale->surchages_in_services
                    ? 'Se aplican recargos a los servicios'
                    : 'No se aplican recargos a los servicios';
            }
        }

        return $rows;
    }

    /**
     * Estima la altura total que va a ocupar print_totals_box() (path no fiscal de
     * última página): cantidad de renglones (Sub Total + descuentos/recargos + Total)
     * por el alto de fila uniforme, más el padding superior/inferior de la caja y la
     * separación previa/posterior. No muta totales: usa count_discount_rows()/
     * count_surchage_rows() en vez de build_discount_rows()/build_surchage_rows() para
     * no aplicar descuentos/recargos por duplicado. Debe mantenerse en sincro con
     * print_totals_box().
     *
     * @return float
     */
    private function estimate_totals_box_height(): float
    {
        /**
         * total_bruto de referencia: mismo cálculo que print_totals_box(), pero sin
         * mutar $this->total_bruto acá (solo se usa para decidir si hay descuentos/recargos).
         */
        $total_bruto = $this->total_articles + $this->total_combos + $this->total_promocion_vinotecas + $this->total_services;
        $has_discounts_or_surchages = $total_bruto != $this->sale->total
            || PuntosComprobanteHelper::tiene_canje($this->sale)
            || !is_null($this->renglon_total_forzado());

        /**
         * El renglón de "Total" siempre está presente.
         */
        $rows_count = 1;

        if ($has_discounts_or_surchages) {
            if ($this->show_subtotal_in_footer) {
                $rows_count++;
            }
            $rows_count += $this->count_discount_rows();
            $rows_count += $this->count_surchage_rows();

            /**
             * El renglón del canje de puntos, que es el que hace que
             * Sub Total − descuentos = Total.
             */
            if (PuntosComprobanteHelper::tiene_canje($this->sale)) {
                $rows_count++;
            }

            /**
             * El renglón del ajuste del total forzado. Se cuenta con la misma condición con la que
             * print_totals_box() lo imprime (monto != 0): si este conteo y aquella condición se
             * separan, la caja queda con un renglón más que su propia altura y el texto se escribe
             * encima del borde.
             */
            if (!is_null($this->renglon_total_forzado())) {
                $rows_count++;
            }
        }

        /**
         * Los renglones informativos de puntos (sumados + acumulados) van adentro de la misma
         * caja, debajo del Total. Se cuentan desde get_puntos_rows(), que memoiza: medir la
         * altura no puede costar las mismas consultas otra vez.
         */
        $rows_count += count($this->get_puntos_rows());

        $row_height = 6;
        $padding = 3;

        /**
         * +2 de separación previa a la caja (box_y = y + 2) y +3 de separación posterior,
         * igual que se aplican en print_totals_box().
         */
        return ($rows_count * $row_height) + ($padding * 2) + 2 + 3;
    }

    /**
     * Dibuja el bloque final de totales (Sub Total + descuentos/recargos + Total) del
     * path no fiscal de última página dentro de una caja con fondo gris y borde sutil,
     * con el mismo lenguaje visual que print_observations_block() (SetFillColor(247,247,247)
     * + SetDrawColor(210,210,210) + Rect('DF')) y alto de fila uniforme para todos los
     * renglones. Reemplaza, en ese path específico, a descuentos_y_recargos() + el Cell
     * suelto de "Total" que había antes.
     *
     * Importante: el path fiscal (AFIP/ARCA) y el de "totales en cada página" (Footer())
     * NO pasan por este método: siguen usando descuentos_y_recargos()/discounts()/
     * surchages() sin cambios, para no alterar su comportamiento.
     *
     * El "Total" impreso siempre es $this->sale->total (fuente de verdad), nunca un
     * acumulado calculado a partir de descuentos/recargos.
     *
     * @return void
     */
    private function print_totals_box(): void
    {
        /**
         * total_bruto: suma de los totales corrientes antes de aplicar descuentos/recargos.
         * Se recalcula acá porque este método reemplaza a descuentos_y_recargos() en este path.
         */
        $this->total_bruto = $this->total_articles + $this->total_combos + $this->total_promocion_vinotecas + $this->total_services;

        /**
         * El canje de puntos también abre la diferencia entre el bruto y el total, y por sí
         * solo (una venta sin descuentos ni recargos, pagada en parte con puntos) tiene que
         * alcanzar para que se imprima el Sub Total: si no, quedan un Sub Total y un Total
         * distintos sin nada en el medio que los explique.
         */
        $has_discounts_or_surchages = $this->total_bruto != $this->sale->total
            || PuntosComprobanteHelper::tiene_canje($this->sale)
            || !is_null($this->renglon_total_forzado());

        /**
         * Renglones a imprimir dentro de la caja, en orden: Sub Total (si corresponde),
         * descuentos, recargos, canje de puntos y Total. Cada renglón indica si va en negrita.
         */
        $rows = [];

        if ($has_discounts_or_surchages) {

            if ($this->show_subtotal_in_footer) {
                $rows[] = [
                    'text' => 'Sub Total: '.Numbers::price($this->total_bruto, true, $this->sale->moneda_id),
                    'bold' => true,
                ];
            }

            foreach ($this->build_discount_rows() as $discount_row) {
                $rows[] = ['text' => $discount_row, 'bold' => false];
            }

            foreach ($this->build_surchage_rows() as $surchage_row) {
                $rows[] = ['text' => $surchage_row, 'bold' => false];
            }

            /**
             * El canje va ÚLTIMO de los descuentos y antes del Total, que es el orden en que se
             * aplica: `sales.total` viene del front como bruto − descuentos − canje.
             */
            $renglon_canje = PuntosComprobanteHelper::renglon_descuento($this->sale);

            if (!is_null($renglon_canje)) {
                $rows[] = ['text' => $renglon_canje, 'bold' => false];
            }

            /**
             * El ajuste del total forzado va DESPUÉS del canje y antes del Total, que es el orden
             * en que se aplica: es lo último que le pasa al total de la venta
             * (`SaleHelper::getTotalSale()`).
             */
            $renglon_forzado = $this->renglon_total_forzado();

            if (!is_null($renglon_forzado)) {
                $rows[] = ['text' => $renglon_forzado, 'bold' => false];
            }
        }

        /**
         * El Total siempre se imprime, tenga o no descuentos/recargos, y siempre a partir
         * de $this->sale->total (fuente de verdad), no de un acumulado propio.
         */
        $rows[] = [
            'text' => 'Total: '.Numbers::price($this->sale->total, true, $this->sale->moneda_id),
            'bold' => true,
        ];

        /**
         * Los puntos que el cliente sumó y los que tiene acumulados, debajo del Total. Son
         * informativos: no entran en la cuenta, por eso van DESPUÉS del Total y no antes.
         */
        foreach ($this->get_puntos_rows() as $puntos_row) {
            $rows[] = ['text' => $puntos_row, 'bold' => false];
        }

        /**
         * Medición previa: alto de fila uniforme (6mm) + padding superior/inferior (3mm c/u),
         * mismo criterio visual que print_observations_block().
         */
        $row_height = 6;
        $padding = 3;
        $box_width = 200;
        $box_height = (count($rows) * $row_height) + ($padding * 2);
        $box_x = $this->start_x;
        $box_y = $this->y + 2;
        $text_width = $box_width - 8;

        /**
         * Fondo gris claro + borde sutil, igual que el bloque de observaciones.
         */
        $this->SetFillColor(247, 247, 247);
        $this->SetDrawColor(210, 210, 210);
        $this->Rect($box_x, $box_y, $box_width, $box_height, 'DF');

        $this->y = $box_y + $padding;

        foreach ($rows as $row) {
            $this->x = $box_x + 4;
            $this->SetFont('Arial', $row['bold'] ? 'B' : '', $row['bold'] ? 12 : 9);
            $this->Cell($text_width, $row_height, $row['text'], $this->b, 1, 'R');
        }

        /**
         * Restaurar colores por defecto para no afectar los bloques que se impriman después.
         */
        $this->SetTextColor(0, 0, 0);
        $this->SetDrawColor(0, 0, 0);
        $this->SetFillColor(255, 255, 255);

        $this->y = $box_y + $box_height + 3;
    }

    /**
     * Mapa de anchos para dibujar header de tabla.
     */
    private function getFields()
    {
        $fields = [];
        foreach ($this->profile_columns as $column) {
            $fields[$column['label']] = $column['width'];
        }
        return $fields;
    }

    /**
     * Itera todos los ítems de la venta y renderiza con columnas dinámicas.
     */
    private function items()
    {
        $index = 1;
        foreach ($this->get_sale_items() as $item) {
            $this->printItemFromProfile($index, $item);
            $index++;
        }
    }

    /**
     * Colección de ítems de la venta en orden estándar.
     */
    private function get_sale_items()
    {
        $items = [];
        foreach ($this->sale->articles as $item) {
            $item->is_article = true;
            $items[] = $item;
        }
        foreach ($this->sale->combos as $item) {
            $item->is_combo = true;
            $items[] = $item;
        }
        foreach ($this->sale->promocion_vinotecas as $item) {
            $item->is_promocion_vinotecas = true;
            $items[] = $item;
        }
        foreach ($this->sale->services as $item) {
            $item->is_service = true;
            $items[] = $item;
        }
        return $items;
    }

    /**
     * Dibuja una fila usando definición de pivot (ancho/wrap/orden).
     */
    private function printItemFromProfile($index, $item)
    {
        /**
         * El salto de página usa un límite dinámico:
         * - si hay footer de totales en cada hoja, se reserva más espacio;
         * - si el total va solo al final, se aprovecha ese espacio para más ítems.
         */
        if ($this->y >= $this->get_items_page_break_limit_y()) {
            $this->AddPage();
        }

        $this->SetFont('Arial', '', 8);
        $this->x = $this->start_x;
        $row_height = $this->line_height;

        $this->sumar_totales($item);

        foreach ($this->profile_columns as $column) {
            $value = (string) $this->get_profile_column_value($column, $index, $item);
            $width = (int) $column['width'];
            $wrap_content = !empty($column['wrap_content']);
            if ($wrap_content && $width > 0) {
                /** Se mide con la misma fuente con la que se imprime (negrita ensancha las letras). */
                $this->set_item_font($column);
                $lines = $this->NbLines($width, $value);
                $estimated = max(1, $lines) * $this->line_height;
                if ($estimated > $row_height) {
                    $row_height = $estimated;
                }
            }
        }

        $start_x = $this->x;
        $start_y = $this->y;
        foreach ($this->profile_columns as $column) {
            $width = (int) $column['width'];
            $text = (string) $this->get_profile_column_value($column, $index, $item);
            $wrap_content = !empty($column['wrap_content']);
            $current_x = $this->x;
            $current_y = $this->y;

            /** Fuente del valor de esta columna: normal, o negrita si el perfil la marcó. */
            $this->set_item_font($column);

            if ($wrap_content) {
                $this->MultiCell($width, $this->line_height, $text, $this->b, 'L', false);
                $this->x = $current_x + $width;
                $this->y = $current_y;
            } else {
                /**
                 * Si no hay wrap, acortamos el texto al ancho disponible para evitar overflow.
                 */
                $short_text = $this->truncate_text_to_width($text, $width);
                $this->Cell($width, $row_height, $short_text, $this->b, 0, 'C');
            }
        }

        /** Deja la fuente de los renglones como estaba (la negrita es solo del valor de la columna). */
        $this->reset_item_font();

        $this->x = $start_x;
        $this->y = $start_y + $row_height;
        $this->Line($start_x, $this->y, 210 - $start_x, $this->y);
    }

    /**
     * ¿La fuente de los renglones está hoy en negrita por una columna marcada? Solo la prende
     * set_item_font() y la apaga reset_item_font(): sirve para NO llamar a SetFont() cuando nada
     * cambia. Este FPDF vuelve a escribir la fuente en el PDF cada vez que se la pide con 'Arial'
     * (la guarda como 'helvetica' y no la reconoce), así que una llamada de más ya cambia los bytes
     * del PDF: un perfil sin bold_columns no puede hacer ninguna.
     *
     * @var bool
     */
    private $item_font_is_bold = false;

    /**
     * Fuente con la que se mide e imprime el valor de una columna de la tabla: Arial 8 (la que dejó
     * printItemFromProfile() al empezar el renglón), en negrita si el perfil marcó la columna
     * (misión pdf-negrita-perfil). Solo toca la fuente si la columna pide un estilo distinto del que
     * hay: sin bold_columns no hace nada y el PDF sale como siempre.
     *
     * @param array<string, mixed> $column Columna armada por get_profile_columns().
     * @return void
     */
    private function set_item_font($column)
    {
        $bold = ! empty($column['bold']);

        if ($bold === $this->item_font_is_bold) {
            return;
        }

        $this->SetFont('Arial', $bold ? 'B' : '', 8);
        $this->item_font_is_bold = $bold;
    }

    /**
     * Vuelve a la fuente normal de los renglones si una columna en negrita la había cambiado.
     *
     * @return void
     */
    private function reset_item_font()
    {
        if ($this->item_font_is_bold) {
            $this->SetFont('Arial', '', 8);
            $this->item_font_is_bold = false;
        }
    }

    function sumar_totales($item) {

        if ($item->is_article) {

            $this->total_articles += $this->sub_total($item);

        } else if ($item->is_combo) {

            $this->total_combos += $this->sub_total($item);

        } else if ($item->is_promocion_vinotecas) {

            $this->total_promocion_vinotecas += $this->sub_total($item);

        } else if ($item->is_service) {
            
            $this->total_services += $this->sub_total($item);

        }
    }

    function sub_total($item) {

        $amount = $item->pivot->amount;

        $total = $item->pivot->price * $amount;
        if (!is_null($item->pivot->discount)) {
            $total -= $total * ($item->pivot->discount / 100);
        }
        return $total;
    }

    /**
     * Cache del total bruto final (suma de sub_total() de TODOS los ítems de
     * la venta), calculado una sola vez la primera vez que se necesita.
     * A diferencia de $this->total_bruto (acumulador incremental que se arma
     * mientras se imprimen los ítems), este valor es siempre el final completo
     * — necesario para mostrar un Sub Total correcto en páginas que no son la
     * última, cuando el perfil imprime el pie en cada hoja.
     *
     * @var float|null
     */
    private $final_total_bruto = null;

    /**
     * Devuelve el total bruto final de la venta (suma de todos los ítems,
     * sin importar cuántos se llevan impresos todavía). Memoizado.
     *
     * @return float
     */
    private function get_final_total_bruto(): float
    {
        if ($this->final_total_bruto === null) {

            $total = 0;

            foreach ($this->get_sale_items() as $item) {
                $total += $this->sub_total($item);
            }

            $this->final_total_bruto = $total;
        }

        return $this->final_total_bruto;
    }

    /**
     * Cache de los totales FINALES por bucket (suma de sub_total() de TODOS los
     * ítems de cada tipo), calculado una sola vez. A diferencia de los
     * acumuladores incrementales ($this->total_articles, etc.), que se arman
     * mientras se imprime la tabla, estos son siempre los finales completos.
     * Se usan para renderizar la caja de totales en el pie de CADA hoja con
     * montos correctos, sin depender de cuántos ítems se llevan impresos.
     *
     * @var array<string, float>|null
     */
    private $final_bucket_totals = null;

    /**
     * Devuelve ['articles' => x, 'combos' => y, 'promocion_vinotecas' => z,
     * 'services' => w] con la suma final de cada bucket. Memoizado. Misma
     * clasificación que sumar_totales(), pero sobre acumuladores locales
     * (no muta el estado de la instancia).
     *
     * @return array<string, float>
     */
    private function get_final_bucket_totals(): array
    {
        if ($this->final_bucket_totals === null) {

            $articles = 0;
            $combos = 0;
            $promocion_vinotecas = 0;
            $services = 0;

            foreach ($this->get_sale_items() as $item) {
                if ($item->is_article) {
                    $articles += $this->sub_total($item);
                } else if ($item->is_combo) {
                    $combos += $this->sub_total($item);
                } else if ($item->is_promocion_vinotecas) {
                    $promocion_vinotecas += $this->sub_total($item);
                } else if ($item->is_service) {
                    $services += $this->sub_total($item);
                }
            }

            $this->final_bucket_totals = [
                'articles' => $articles,
                'combos' => $combos,
                'promocion_vinotecas' => $promocion_vinotecas,
                'services' => $services,
            ];
        }

        return $this->final_bucket_totals;
    }

    /**
     * Renderiza la caja de totales completa (print_totals_box()) fijando
     * temporalmente los acumuladores a los totales FINALES por bucket y
     * restaurándolos después. Necesario para usar print_totals_box() en el
     * pie de CADA hoja: print_totals_box() muta total_articles/total_combos/...
     * (vía build_discount_rows()/build_surchage_rows()) y en modo "cada página"
     * Footer() se ejecuta una vez por hoja — sin este snapshot, los montos
     * saldrían corrompidos en las hojas siguientes.
     *
     * @return void
     */
    private function render_totals_box_snapshot(): void
    {
        $snapshot_articles = $this->total_articles;
        $snapshot_combos = $this->total_combos;
        $snapshot_promocion_vinotecas = $this->total_promocion_vinotecas;
        $snapshot_services = $this->total_services;
        $snapshot_total_bruto = $this->total_bruto;

        $buckets = $this->get_final_bucket_totals();
        $this->total_articles = $buckets['articles'];
        $this->total_combos = $buckets['combos'];
        $this->total_promocion_vinotecas = $buckets['promocion_vinotecas'];
        $this->total_services = $buckets['services'];

        $this->print_totals_box();

        $this->total_articles = $snapshot_articles;
        $this->total_combos = $snapshot_combos;
        $this->total_promocion_vinotecas = $snapshot_promocion_vinotecas;
        $this->total_services = $snapshot_services;
        $this->total_bruto = $snapshot_total_bruto;
    }

    /**
     * Cache del alto reservado para la caja de totales del pie de "cada hoja".
     * Se calcula con los totales FINALES por bucket (mismo criterio que la caja
     * real) para que el límite de salto de página deje siempre lugar suficiente,
     * sin importar en qué hoja se dibuje. 0 cuando no se imprime el total.
     *
     * @var float|null
     */
    private $reserved_totals_box_height = null;

    /**
     * Alto (mm) a reservar para la caja de totales cuando el pie va en cada hoja.
     *
     * @return float
     */
    private function get_reserved_totals_box_height(): float
    {
        if (! $this->should_print_total_in_footer()) {
            return 0;
        }

        if ($this->reserved_totals_box_height === null) {

            $snapshot_articles = $this->total_articles;
            $snapshot_combos = $this->total_combos;
            $snapshot_promocion_vinotecas = $this->total_promocion_vinotecas;
            $snapshot_services = $this->total_services;

            $buckets = $this->get_final_bucket_totals();
            $this->total_articles = $buckets['articles'];
            $this->total_combos = $buckets['combos'];
            $this->total_promocion_vinotecas = $buckets['promocion_vinotecas'];
            $this->total_services = $buckets['services'];

            $this->reserved_totals_box_height = $this->estimate_totals_box_height();

            $this->total_articles = $snapshot_articles;
            $this->total_combos = $snapshot_combos;
            $this->total_promocion_vinotecas = $snapshot_promocion_vinotecas;
            $this->total_services = $snapshot_services;
        }

        return $this->reserved_totals_box_height;
    }

    /**
     * Devuelve el límite Y para salto de página durante impresión de ítems.
     *
     * @return int
     */
    private function get_items_page_break_limit_y(): int
    {
        /**
         * Cuando el footer se imprime en cada página, se deja mayor reserva
         * para el bloque de totales/fiscal.
         */
        if ($this->show_totals_on_each_page) {

            /**
             * Para comprobantes fiscales, la altura reservada para el pie ya no
             * es un número fijo (antes 210): se calcula según la letra del
             * comprobante y la moneda (AfipPdfHelper::estimate_footer_height),
             * porque el pie AFIP varía bastante entre letra A/B (con desglose
             * de IVA), C (sin desglose) y E/exportación.
             */
            $fiscal_footer_reserved = $this->is_afip_ticket
                ? AfipPdfHelper::estimate_footer_height(
                    $this->afip_ticket,
                    $this->sale,
                    $this->should_print_total_in_footer()
                )
                : 0;

            $base_limit_y = $this->is_afip_ticket ? (285 - $fiscal_footer_reserved) : 260;

            /**
             * En el remito no fiscal, el pie de cada hoja ahora dibuja la caja de
             * totales completa (Sub Total + descuentos/recargos + Total); hay que
             * reservarle el alto para que los ítems no se le superpongan. En el
             * path fiscal ese alto ya está contemplado en $fiscal_footer_reserved.
             */
            $totals_box_reserved = $this->is_afip_ticket ? 0 : $this->get_reserved_totals_box_height();

            /**
             * Reserva extra cuando el perfil agrega comisiones/costos y/o texto libre
             * en cada pie para evitar superposición con filas de ítems.
             */
            $extra_reserved_height = $this->estimate_optional_footer_extras_height()
                + $this->estimate_footer_text_height()
                + $this->estimate_observations_height()
                + $totals_box_reserved;

            return max(120, $base_limit_y - $extra_reserved_height);
        }

        /**
         * Si el total se imprime solo al final, se puede usar más área vertical
         * en páginas intermedias evitando bloques vacíos.
         */
        return 285;

    }

    /**
     * Estima altura dinámica del bloque de texto libre del footer.
     *
     * @return int
     */
    private function estimate_footer_text_height(): int
    {
        if (! $this->footer_text) {
            return 0;
        }

        /**
         * Replica spacing de print_footer_text_block():
         * +1 en no fiscal y 5 por cada línea de MultiCell.
         */
        $spacing = $this->afip_ticket ? 0 : 1;
        $lines = $this->NbLines(200, (string) $this->footer_text);

        return $spacing + (max(1, $lines) * 5);
    }

    /**
     * Estima altura adicional consumida por comisiones/costos en el footer.
     *
     * @return int
     */
    private function estimate_optional_footer_extras_height(): int
    {
        $height = 0;

        if ($this->show_comissions && count($this->sale->seller_commissions) > 0) {
            /**
             * Tabla de comisiones:
             * - header "Comisiones" = 5
             * - cada comisión = 5
             * - separación final = 2
             */
            $height += 5 + (count($this->sale->seller_commissions) * 5) + 2;
        }

        if ($this->show_total_costs) {
            $height += 7;
        }

        return $height;
    }

    /**
     * Límite Y para decidir salto en última página según altura estimada del pie final.
     *
     * @param bool $with_total_block true si se imprimirá total/IVA en el pie final.
     * @return int
     */
    private function get_last_page_footer_break_limit_y(bool $with_total_block): int
    {
        if ($this->is_afip_ticket) {
            /**
             * El pie fiscal (AfipPdfHelper::footer) tiene altura variable según
             * letra de comprobante y moneda (ver AfipPdfHelper::estimate_footer_height).
             * Se resta esa altura real de 285 (mismo límite inferior usable de
             * página que usa get_items_page_break_limit_y en el path sin "cada
             * página") para decidir si hace falta un salto de página antes de
             * imprimir el pie fiscal completo en la última hoja.
             */
            $fiscal_footer_height = AfipPdfHelper::estimate_footer_height(
                $this->afip_ticket,
                $this->sale,
                $with_total_block
            );

            $extra_reserved_height = $this->estimate_optional_footer_extras_height()
                + $this->estimate_footer_text_height()
                + $this->estimate_observations_height()
                + $this->estimate_puntos_block_height();

            return max(120, 285 - $fiscal_footer_height - $extra_reserved_height);
        }

        $base_limit_y = $with_total_block ? 265 : 275;

        /**
         * Reserva adicional para la caja de totales (Sub Total + descuentos/recargos + Total)
         * del path no fiscal de última página: la caja con borde/fondo (print_totals_box())
         * puede ser más alta que el bloque suelto que había antes, así que se reserva la
         * altura real estimada en vez de confiar solo en el offset fijo de $base_limit_y.
         * Solo aplica cuando efectivamente se va a dibujar esa caja ($with_total_block true
         * y perfil no fiscal); el path fiscal sigue con el mismo cálculo de siempre.
         */
        $totals_box_extra = ($with_total_block && !$this->is_afip_ticket)
            ? $this->estimate_totals_box_height()
            : 0;

        $extra_reserved_height = $this->estimate_optional_footer_extras_height()
            + $this->estimate_footer_text_height()
            + $this->estimate_observations_height()
            + $totals_box_extra;

        return max(120, $base_limit_y - $extra_reserved_height);
    }

    /**
     * Alto que ocupan, en el path FISCAL, el renglón del canje y los renglones informativos de
     * puntos que imprime descuentos_y_recargos() antes del pie de AFIP.
     *
     * Solo se usa para reservar espacio: el path no fiscal ya los cuenta adentro de
     * estimate_totals_box_height(), porque ahí van adentro de la caja de totales.
     *
     * @return float
     */
    private function estimate_puntos_block_height(): float
    {
        $alto = 0;

        /* El renglón del canje se imprime con Cell de 7mm (ver canje_de_puntos()). */
        if (PuntosComprobanteHelper::tiene_canje($this->sale)) {
            $alto += 7;
        }

        /* Los informativos, con Cell de 5mm (ver renglones_de_puntos()). */
        $alto += count($this->get_puntos_rows()) * 5;

        return $alto;
    }

    /**
     * Resuelve cada valor de columna con PdfColumnService.
     */
    private function get_profile_column_value($column, $index, $item)
    {
        return PdfColumnService::resolve_value($column['value_resolver'], [
            'item' => $item,
            'index' => $index,
            'sale' => $this->sale,
            'afip_ticket' => $this->afip_ticket,
            'afip_helper' => $this->afip_helper,
            'numbers' => Numbers::class,
            'general_helper' => GeneralHelper::class,
            'line_discount_in_unit_price' => $this->line_discount_in_unit_price,
        ]);
    }

    /**
     * Indica si la venta tiene observaciones cargadas.
     *
     * @return bool
     */
    private function has_observations(): bool
    {
        return !is_null($this->sale->observations) && trim((string) $this->sale->observations) !== '';
    }

    /**
     * Estima la altura total que va a ocupar el bloque de observaciones
     * (separación previa + título + líneas reales del texto + paddings del recuadro
     * + separación posterior). Debe mantenerse en sincro con print_observations_block().
     * Devuelve 0 si la venta no tiene observaciones.
     *
     * @return float
     */
    private function estimate_observations_height(): float
    {
        if (!$this->has_observations()) {
            return 0;
        }

        $this->SetFont('Arial', '', 9);
        $lines = $this->NbLines(200 - 8, (string) $this->sale->observations);

        /**
         * 3 (separación previa) + 6 (título) + líneas*4.5 (cuerpo) + 4 (padding inferior del recuadro) + 3 (separación posterior).
         */
        return 3 + 6 + (max(1, $lines) * 4.5) + 4 + 3;
    }

    /**
     * Imprime el bloque de observaciones con un recuadro (fondo + borde) para que
     * se distinga visualmente del resto del comprobante. El espacio ya fue reservado
     * por quien llama a este método (ver estimate_observations_height()), por lo que
     * acá no se evalúa ni se dispara ningún salto de página.
     *
     * @return void
     */
    private function print_observations_block(): void
    {
        if (!$this->has_observations()) {
            return;
        }

        $box_x = $this->start_x;
        $box_width = 200;
        $text_width = $box_width - 8;

        $this->SetFont('Arial', '', 9);
        $lines = $this->NbLines($text_width, (string) $this->sale->observations);
        $body_height = max(1, $lines) * 4.5;
        $box_height = 6 + $body_height + 4;

        $box_y = $this->y + 3;

        /**
         * Fondo gris claro + borde sutil para que el bloque se note como una sección aparte.
         */
        $this->SetFillColor(247, 247, 247);
        $this->SetDrawColor(210, 210, 210);
        $this->Rect($box_x, $box_y, $box_width, $box_height, 'DF');

        $this->x = $box_x + 4;
        $this->y = $box_y + 3;
        $this->SetFont('Arial', 'B', 9);
        $this->SetTextColor(110, 110, 110);
        $this->Cell($text_width, 4, 'OBSERVACIONES', 0, 1, 'L');

        $this->x = $box_x + 4;
        $this->y += 1;
        $this->SetFont('Arial', '', 9);
        $this->SetTextColor(40, 40, 40);
        $this->MultiCell($text_width, 4.5, $this->sale->observations, 0, 'L', false);

        /**
         * Restaurar colores por defecto para no afectar los bloques que se impriman después.
         */
        $this->SetTextColor(0, 0, 0);
        $this->SetDrawColor(0, 0, 0);
        $this->SetFillColor(255, 255, 255);

        $this->y = $box_y + $box_height + 3;
    }

    /**
     * Propiedades del cliente para header.
     */
    private function getModelProps()
    {
        return [
            ['text' => 'Cliente', 'key' => 'name'],
            ['text' => 'Telefono', 'key' => 'phone'],
            ['text' => 'Localidad', 'key' => 'location.name'],
            ['text' => 'Direccion', 'key' => 'address'],
            ['text' => 'Cuit', 'key' => 'cuit'],
        ];
    }

    /**
     * Direcciones para el header.
     */
    private function get_address()
    {
        $address = $this->sale->address;
        $addresses = [];
        if (!is_null($this->user->address_company)) {
            $addresses[] = $this->user->address_company;
        }
        if ($this->user->all_addresses_in_sale_pdf) {
            $addresses_models = Address::where('user_id', $this->user->id)->get();
            foreach ($addresses_models as $address_model) {
                // Misión sucursal-siempre (§9): la sucursal cuyo domicilio es el de la empresa no se repite.
                if (!Address::repite_la_direccion_de_la_empresa($address_model, $this->user->address_company)) {
                    $addresses[] = "{$address_model->street} {$address_model->street_number}, {$address_model->city}, {$address_model->province}";
                }
            }
        } else if (!is_null($address) && !Address::repite_la_direccion_de_la_empresa($address, $this->user->address_company)) {
            $addresses[] = "{$address->street} {$address->street_number}, {$address->city}, {$address->province}";
        }
        return $addresses;
    }

    /**
     * Utilidad para estimar líneas en MultiCell.
     */
    private function NbLines($w, $txt)
    {
        $cw = &$this->CurrentFont['cw'];
        if ($w == 0) {
            $w = $this->w - $this->rMargin - $this->x;
        }
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', (string) $txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] == "\n") {
            $nb--;
        }
        $sep = -1;
        $i = 0;
        $j = 0;
        $l = 0;
        $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c == "\n") {
                $i++;
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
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
                } else {
                    $i = $sep + 1;
                }
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
            } else {
                $i++;
            }
        }
        return $nl;
    }

    /**
     * Imprime el texto del pie de página debajo de los totales si está configurado.
     * Usa MultiCell para soporte de texto largo en múltiples líneas.
     * No imprime nada si footer_text está vacío.
     *
     * @return void
     */
    private function print_footer_text_block(): void
    {
        if (!$this->footer_text) {
            return;
        }
        /**
         * Pequeña separación visual respecto al bloque de totales.
         */
        if ($this->afip_ticket) {

            // $this->y -= 20;
        } else {
            $this->y += 1;
        }
        $this->x = $this->start_x;
        $this->SetFont('Arial', '', 9);
        $this->MultiCell(200, 5, $this->footer_text, $this->b, 'L', false);
    }

    /**
     * Imprime bloque de comisiones de la venta en el footer cuando está habilitado.
     *
     * @return void
     */
    private function print_commissions_block(): void
    {
        if (! $this->show_comissions || count($this->sale->seller_commissions) < 1) {
            return;
        }

        $total = (float)$this->sale->total;

        $this->x = $this->start_x;
        $this->SetFont('Arial', '', 9);
        $this->Cell(65, 5, 'Comisiones: ', 1, 1, 'L');
        foreach ($this->sale->seller_commissions as $commission) {
            $this->x = $this->start_x;
            $this->Cell(40, 5, $commission->seller->name.' '.$commission->percentage.'%', 1, 0, 'L');
            $this->Cell(25, 5, '$'.Numbers::price($commission->debe), 1, 1, 'L');
            $total -= (float)$commission->debe;
        }
        $this->y += 2;

        $this->x = $this->start_x;
        $this->SetFont('Arial', 'B', 12);
        $this->Cell(25, 5, 'Total menos comisiones: '.Numbers::price($total, true), 0, 1, 'L');

    }

    /**
     * Imprime total de costos en el footer cuando está habilitado.
     *
     * @return void
     */
    private function print_total_costs_block(): void
    {
        if (! $this->show_total_costs) {
            return;
        }

        $this->x = $this->start_x;
        $this->SetFont('Arial', 'B', 12);
        $this->Cell(
            100,
            7,
            'Costos: $'.Numbers::price(SaleHelper::getTotalCostSale($this->sale)),
            $this->b,
            1,
            'L'
        );
    }

    /**
     * Agrupa bloques opcionales del footer para reutilizar en todos los escenarios.
     *
     * @return void
     */
    private function print_optional_footer_extras(): void
    {
        $this->print_commissions_block();
        $this->print_total_costs_block();
    }

    /**
     * Acorta texto al ancho de celda usando puntos suspensivos si es necesario.
     */
    private function truncate_text_to_width($text, $width)
    {
        /**
         * Reserva mínima de padding interno de FPDF para no cortar al límite exacto.
         */
        $available_width = max(1, $width - 2);
        $text = (string) $text;

        if ($this->GetStringWidth($text) <= $available_width) {
            return $text;
        }

        $ellipsis = '...';
        $ellipsis_width = $this->GetStringWidth($ellipsis);
        if ($ellipsis_width >= $available_width) {
            return '';
        }

        $short_text = '';
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return $text;
        }

        foreach ($chars as $char) {
            $candidate = $short_text.$char;
            if ($this->GetStringWidth($candidate) + $ellipsis_width > $available_width) {
                break;
            }
            $short_text = $candidate;
        }

        return $short_text.$ellipsis;
    }

    /**
     * Define si el total general va en footer de todas las hojas.
     *
     * @return bool
     */
    private function should_print_totals_in_footer(): bool
    {
        /**
         * En footer automático solo se imprime cuando el perfil
         * exige mostrar totales en cada página.
         */
        return (bool) $this->show_totals_on_each_page;
    }

    /**
     * Define si el bloque de total general debe imprimirse en el pie del PDF.
     * Aplica tanto a perfiles comerciales (Total) como a perfiles fiscales (IVA/totales).
     *
     * @return bool
     */
    private function should_print_total_in_footer(): bool
    {
        return (bool) $this->show_total_in_footer;
    }

    /**
     * Normaliza booleanos que pueden venir como 0/"0"/false desde DB.
     * Evita el problema de `(bool) "0"` en PHP.
     *
     * @param mixed $value
     * @param bool $default
     * @return bool
     */
    private function normalize_boolean($value, bool $default = false): bool
    {
        if ($value === null) {
            return $default;
        }
        if ($value === true || $value === 1 || $value === '1') {
            return true;
        }
        if ($value === false || $value === 0 || $value === '0' || $value === '') {
            return false;
        }
        return (bool) $value;
    }

    /**
     * En multipágina y flag desactivado, escribe total solo al cierre en última hoja.
     *
     * @return void
     */
    private function print_totals_only_on_last_page_when_needed(): void
    {
        /**
         * Si corresponde imprimir en cada página, el Footer ya se encarga.
         */
        if ($this->show_totals_on_each_page) {
            return;
        }

        /**
         * Si el perfil desactivó el total en el pie, no se imprime ni siquiera en la última hoja.
         * Sin embargo, si hay texto de pie configurado, se imprime igualmente al final para no perderlo.
         * Las observaciones son independientes de este flag: se evalúan e imprimen siempre
         * que la venta las tenga cargadas, sin importar si el total o el texto libre están ocultos.
         */
        if (! $this->should_print_total_in_footer()) {
            /**
             * Reserva espacio (texto de pie + observaciones) y genera salto de página si no entra.
             */
            if ($this->y >= $this->get_last_page_footer_break_limit_y(false)) {
                $this->AddPage();
            }

            if ($this->footer_text) {
                /**
                 * En perfil comercial, solo se imprime el texto libre.
                 */
                if (! $this->is_afip_ticket) {
                    $this->y += 5;
                    $this->print_optional_footer_extras();
                    $this->print_footer_text_block();
                } elseif ($this->ticket_info_helper && $this->ticket_info_helper->has_afip_context()) {
                    /**
                     * En perfil fiscal, se mantiene QR/pie fiscal aunque se oculten totales.
                     */
                    AfipPdfHelper::footer(
                        $this,
                        $this->afip_ticket,
                        $this->sale,
                        $this->user,
                        $this->afip_helper,
                        false
                    );
                    $this->print_optional_footer_extras();
                    $this->print_footer_text_block();
                }
            }

            $this->print_observations_block();
            return;
        }

        /**
         * Reserva espacio y genera salto de página si no entra el bloque final.
         */
        if ($this->y >= $this->get_last_page_footer_break_limit_y(true)) {
            $this->AddPage();
        }

        /**
         * Con flag desactivado, el bloque de totales se imprime
         * únicamente al final del documento (última página).
         */
        if (!$this->is_afip_ticket) {

            /**
             * Bloque de totales del remito no fiscal: caja gris con Sub Total (si
             * corresponde) + descuentos/recargos (según discount_display_mode) + Total.
             * Reemplaza a descuentos_y_recargos() + el Cell suelto de "Total" que había antes.
             */
            $this->print_totals_box();

            $this->print_optional_footer_extras();
            /**
             * Texto de pie de página debajo del total en la última hoja.
             */
            $this->print_footer_text_block();
            $this->print_observations_block();
            return;
        }

        /**
         * En perfil fiscal se reutiliza el mismo bloque AFIP/ARCA
         * pero solo en la última página cuando el flag está desactivado.
         * El texto de pie de página va debajo del bloque fiscal.
         */
        if ($this->ticket_info_helper && $this->ticket_info_helper->has_afip_context()) {

            /**
             * Observaciones como parte del pie fiscal: van ARRIBA de la tabla de
             * Otros Tributos, de los importes y del bloque oficial (QR + logo ARCA + CAE).
             */
            $this->print_observations_block();

            $this->descuentos_y_recargos();

            AfipPdfHelper::footer(
                $this,
                $this->afip_ticket,
                $this->sale,
                $this->user,
                $this->afip_helper,
                true
            );
            $this->print_optional_footer_extras();
            $this->print_footer_text_block();
        } else {
            /**
             * Perfil marcado como fiscal pero sin contexto AFIP resoluble: se
             * mantiene la impresión de observaciones al cierre para no perderlas.
             */
            $this->print_observations_block();
        }
    }
}

