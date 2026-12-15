<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\Helpers\Afip\InvoiceRecipientHelper;
use App\Http\Controllers\Pdf\Afip\TicketInfoHelper;
use App\Http\Controllers\Pdf\BudgetPdf;
use App\Http\Controllers\Pdf\NewSalePdf;
use App\Http\Controllers\Pdf\ProfileDocumentPdf;
use App\Http\Controllers\Pdf\SaleLayoutPdf;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Nombre sugerido del PDF de ventas, presupuestos y facturas (tickets 205, misiones 70 y 76).
 *
 * Dos opciones por negocio (se leen siempre del dueño del documento):
 *  - `current_acount_sale_pdf_name_with_client_and_num` (misión 70): sólo el comprobante interno de una venta
 *    a cuenta corriente sale como «Cliente - Venta 223.pdf» (`suggested_file_name()`).
 *  - `pdf_name_extended_with_client_and_num` (misión 76): además ventas de contado, ticket de venta,
 *    presupuestos («Cliente - Presupuesto 45.pdf») y facturas («Receptor - Factura A 00001-00000027.pdf»).
 *
 * Todo lo demás (visor inline, contenido, permisos) queda igual. Con las dos opciones apagadas los
 * controladores siguen por el camino de siempre (`doc.pdf`).
 */
class SalePdfFileNameHelper
{
    /**
     * Seam SÓLO para tests: si está seteado (callable), `send_inline_pdf()` le pasa
     * `(array $headers, string $body)` y vuelve, sin `header()`, sin `echo` y sin `exit`.
     *
     * @var callable|null
     */
    public static $emission_capture = null;

    /**
     * Decide si la venta lleva nombre sugerido nuevo.
     *
     * @param  Sale|null        $sale            Venta que se imprime.
     * @param  int|string|null  $afip_ticket_id  Factura pedida (o detectada en tienda); vacío = no es fiscal.
     * @return string|null  Nombre de archivo, o null = «el nombre de siempre».
     */
    public static function suggested_file_name($sale, $afip_ticket_id)
    {
        try {
            // (a) Comprobantes fiscales conservan su nombre actual.
            if (!empty($afip_ticket_id)) {
                return null;
            }

            if (is_null($sale)) {
                return null;
            }

            // (b) Opción del negocio: vive en la fila del dueño. Una sola lectura de `users`.
            $business_user = User::find($sale->user_id);
            if (!is_null($business_user) && !is_null($business_user->owner_id)) {
                $business_user = User::find($business_user->owner_id);
            }
            if (is_null($business_user) || !$business_user->current_acount_sale_pdf_name_with_client_and_num) {
                return null;
            }

            // (c) Sólo ventas a cuenta corriente: con cliente y con débito en su cuenta (criterio vigente).
            if (empty($sale->client_id) || !CambioDeCuentaDeVentaHelper::tiene_debito_en_la_cuenta_corriente($sale)) {
                return null;
            }

            // (d) Sin número de venta válido no hay nombre que armar.
            if ((int) $sale->num <= 0) {
                return null;
            }

            return self::build_file_name(optional($sale->client)->name, (int) $sale->num);
        } catch (\Throwable $e) {
            // El link lo abre el cliente final: un dato raro nunca convierte el PDF en un 500.
            report($e);
            return null;
        }
    }

    /**
     * Limpia el nombre del cliente para usarlo en un nombre de archivo.
     *
     * @param  mixed  $name              Nombre crudo del cliente.
     * @param  bool   $keep_trailing_dot  true = conserva el punto final («S.R.L.»): sirve cuando después del nombre
     *                                    va « - Etiqueta», donde el punto no queda pegado a la extensión.
     * @return string  Nombre limpio, de hasta 80 caracteres; puede ser ''.
     */
    public static function normalize_client_name($name, bool $keep_trailing_dot = false): string
    {
        $clean = mb_scrub((string) $name, 'UTF-8');

        // Caracteres prohibidos en nombres de archivo -> espacio.
        $clean = str_replace(['/', '|', '\\', ':', '*', '?', '"', '<', '>'], ' ', $clean);

        // Caracteres de control y de formato (CR, LF, TAB, NUL, DEL...) -> espacio.
        $clean = preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', $clean);

        // Espacios repetidos -> uno solo; sin espacios ni puntos en los bordes.
        $clean = preg_replace('/\s+/u', ' ', $clean);
        $clean = $keep_trailing_dot ? rtrim(ltrim((string) $clean, " ."), " ") : trim((string) $clean, " .");

        // Largo máximo y limpieza de bordes otra vez (el corte puede dejar un espacio o punto).
        $clean = mb_substr($clean, 0, 80, 'UTF-8');

        return $keep_trailing_dot ? rtrim($clean, " ") : trim($clean, " .");
    }

    /**
     * Arma el nombre de archivo final.
     *
     * @param  mixed  $client_name  Nombre del cliente (puede faltar).
     * @param  int    $num          Número de venta.
     * @return string  «Cliente - Venta N.pdf», o «Venta N.pdf» si el cliente queda sin nombre.
     */
    public static function build_file_name($client_name, int $num): string
    {
        return self::build_document_file_name($client_name, 'Venta ' . $num, false);
    }

    /**
     * Arma «Persona - Etiqueta.pdf», o «Etiqueta.pdf» si la persona queda sin nombre utilizable.
     *
     * @param  mixed   $party_name      Nombre crudo de la persona (cliente o receptor); puede faltar.
     * @param  string  $document_label  Etiqueta del documento, p. ej. «Venta 223» o «Factura A 00001-00000027».
     * @param  bool    $keep_trailing_dot  Conserva el punto final del nombre («S.R.L. - Factura A…»). `build_file_name`
     *                                    pasa false para dar la misma salida que la misión 70.
     * @return string  Nombre de archivo completo, con extensión.
     */
    public static function build_document_file_name($party_name, string $document_label, bool $keep_trailing_dot = true): string
    {
        // Nombre de la persona ya limpio (caracteres prohibidos, largo máximo).
        $clean_name = self::normalize_client_name($party_name, $keep_trailing_dot);

        return $clean_name === '' ? "{$document_label}.pdf" : "{$clean_name} - {$document_label}.pdf";
    }

    /**
     * Versión ASCII del nombre, de respaldo para navegadores que ignoran `filename*`.
     *
     * @param  string  $file_name  Nombre de archivo completo.
     * @return string  Nombre sólo con caracteres ASCII imprimibles, sin comillas, barras ni %.
     */
    public static function ascii_fallback($file_name): string
    {
        $ascii = Str::ascii((string) $file_name);

        // Fuera todo lo que no sea ASCII imprimible.
        $ascii = preg_replace('/[^\x20-\x7E]/', '', $ascii);

        // Caracteres que romperían el parámetro entre comillas -> espacio.
        $ascii = str_replace(['"', '\\', '%'], ' ', $ascii);

        return trim((string) preg_replace('/ +/', ' ', $ascii));
    }

    /**
     * Valor de la cabecera Content-Disposition: inline, con respaldo ASCII y RFC 5987 en UTF-8.
     *
     * @param  string  $file_name  Nombre de archivo completo.
     * @return string
     */
    public static function content_disposition($file_name): string
    {
        return 'inline; filename="' . self::ascii_fallback($file_name) . '"; filename*=UTF-8\'\'' . rawurlencode($file_name);
    }

    /**
     * Cabeceras de la respuesta: las de FPDF salvo la disposición, en este orden.
     *
     * @param  string  $file_name  Nombre de archivo completo.
     * @return array<int, string>
     */
    public static function inline_headers($file_name): array
    {
        return [
            'Content-Type: application/pdf',
            'Content-Disposition: ' . self::content_disposition($file_name),
            'Cache-Control: private, max-age=0, must-revalidate',
            'Pragma: public',
        ];
    }

    /**
     * Cabeceras de siempre: las que manda FPDF con `Output('I')` sin nombre (`doc.pdf`).
     *
     * @return array<int, string>
     */
    public static function default_headers(): array
    {
        return [
            'Content-Type: application/pdf',
            'Content-Disposition: inline; filename="doc.pdf"',
            'Cache-Control: private, max-age=0, must-revalidate',
            'Pragma: public',
        ];
    }

    /**
     * Emite el PDF inline con el nombre sugerido (misión 70). Igual que `send_pdf()` con un nombre.
     *
     * @param  string  $body       Bytes del PDF (Output('S')).
     * @param  string  $file_name  Nombre de archivo completo.
     * @return void
     * @throws \Exception  Si ya se envió salida antes del PDF (igual que FPDF).
     */
    public static function send_inline_pdf($body, $file_name)
    {
        self::send_pdf($body, $file_name);
    }

    /**
     * Emite el PDF inline. Replica FPDF::_checkoutput() y termina con exit (como el camino de siempre),
     * salvo que el seam de tests esté seteado. Con `$file_name` null usa las cabeceras de `doc.pdf`.
     *
     * @param  string       $body       Bytes del PDF (Output('S')).
     * @param  string|null  $file_name  Nombre de archivo completo, o null = el nombre de siempre.
     * @return void
     * @throws \Exception  Si ya se envió salida antes del PDF (igual que FPDF).
     */
    public static function send_pdf($body, $file_name)
    {
        // Mismas verificaciones que FPDF::_checkoutput().
        if (PHP_SAPI != 'cli') {
            if (headers_sent($file, $line)) {
                throw new \Exception('FPDF error: Some data has already been output, can\'t send PDF file (output started at ' . $file . ':' . $line . ')');
            }
        }
        if (ob_get_length()) {
            // Sólo se tolera un BOM o espacios previos: se descartan.
            if (preg_match('/^(\xEF\xBB\xBF)?\s*$/', ob_get_contents())) {
                ob_clean();
            } else {
                throw new \Exception('FPDF error: Some data has already been output, can\'t send PDF file');
            }
        }

        $headers = is_null($file_name) ? self::default_headers() : self::inline_headers($file_name);

        // Seam de tests: captura sin emitir ni cortar el proceso.
        if (is_callable(self::$emission_capture)) {
            call_user_func(self::$emission_capture, $headers, $body);
            return;
        }

        if (PHP_SAPI != 'cli') {
            foreach ($headers as $header) {
                header($header);
            }
        }
        echo $body;
        exit;
    }

    // ---------------------------------------------------------------------
    // Nombres extendidos (misión 76)
    // ---------------------------------------------------------------------

    /**
     * ¿El dueño del documento prendió la opción de nombres extendidos?
     *
     * @param  int|string|null  $user_id  Usuario dueño del documento (si es empleado se sube a su dueño).
     * @return bool
     */
    public static function extended_names_enabled($user_id): bool
    {
        try {
            $business_user = User::find($user_id);
            if (!is_null($business_user) && !is_null($business_user->owner_id)) {
                $business_user = User::find($business_user->owner_id);
            }

            return !is_null($business_user) && (bool) $business_user->pdf_name_extended_with_client_and_num;
        } catch (\Throwable $e) {
            // El link lo abre el cliente final: un dato raro nunca convierte el PDF en un 500.
            report($e);
            return false;
        }
    }

    /**
     * Nombre del comprobante interno de una venta (de contado o a cuenta corriente).
     *
     * @param  Sale|null  $sale  Venta que se imprime.
     * @return string|null  «Cliente - Venta N.pdf» / «Venta N.pdf», o null = el nombre de siempre.
     */
    public static function internal_sale_file_name($sale)
    {
        try {
            if (is_null($sale) || (int) $sale->num <= 0) {
                return null;
            }

            return self::build_file_name(optional($sale->client)->name, (int) $sale->num);
        } catch (\Throwable $e) {
            report($e);
            return null;
        }
    }

    /**
     * Nombre de un presupuesto.
     *
     * @param  \App\Models\Budget|null  $budget  Presupuesto que se imprime.
     * @return string|null  «Cliente - Presupuesto N.pdf» / «Presupuesto N.pdf», o null = el nombre de siempre.
     */
    public static function budget_file_name($budget)
    {
        try {
            if (is_null($budget) || (int) $budget->num <= 0) {
                return null;
            }

            return self::build_document_file_name(optional($budget->client)->name, 'Presupuesto ' . (int) $budget->num);
        } catch (\Throwable $e) {
            report($e);
            return null;
        }
    }

    /**
     * Nombre de una factura fiscal: receptor + tipo + letra + punto de venta (5) y número (8).
     *
     * @param  \App\Models\AfipTicket|null  $afip_ticket  Comprobante que se imprime.
     * @param  Sale|null                     $sale         Venta del comprobante (puede ser null).
     * @return string|null  «Receptor - Factura A 00001-00000027.pdf», o null = el nombre de siempre.
     */
    public static function fiscal_file_name($afip_ticket, $sale)
    {
        try {
            if (is_null($afip_ticket)) {
                return null;
            }

            // Punto de venta y número: sólo dígitos y mayores a cero, si no no hay nombre fiscal.
            $point_of_sale = trim((string) $afip_ticket->punto_venta);
            $number = trim((string) $afip_ticket->cbte_numero);
            if (!ctype_digit($point_of_sale) || !ctype_digit($number) || (int) $point_of_sale <= 0 || (int) $number <= 0) {
                return null;
            }

            // Tipo y letra: la letra sólo si es una única letra A-Z.
            $label = self::fiscal_type_label($afip_ticket->cbte_tipo);
            $letter = strtoupper(trim((string) $afip_ticket->cbte_letra));
            if (preg_match('/^[A-Z]$/', $letter)) {
                $label .= ' ' . $letter;
            }
            $label .= ' ' . str_pad($point_of_sale, 5, '0', STR_PAD_LEFT) . '-' . str_pad($number, 8, '0', STR_PAD_LEFT);

            // Receptor: el mismo que imprime el PDF (tercero de la foto del ticket o cliente de la venta).
            $receptor = InvoiceRecipientHelper::printable_client($afip_ticket, $sale);

            return self::build_document_file_name(optional($receptor)->name, $label);
        } catch (\Throwable $e) {
            report($e);
            return null;
        }
    }

    /**
     * Etiqueta del tipo de comprobante según el código de ARCA guardado en `cbte_tipo`.
     *
     * @param  mixed  $cbte_tipo  Código (número o texto).
     * @return string  Etiqueta; «Comprobante» si el código no está en la tabla.
     */
    public static function fiscal_type_label($cbte_tipo): string
    {
        // Código normalizado a entero; no numérico = 0 (no está en la tabla).
        $code = is_numeric($cbte_tipo) ? (int) $cbte_tipo : 0;

        if (in_array($code, [1, 6, 11, 51, 19], true)) {
            return 'Factura';
        }
        if (in_array($code, [2, 7, 12, 52], true)) {
            return 'Nota de Débito';
        }
        if (in_array($code, [3, 8, 13, 53], true)) {
            return 'Nota de Crédito';
        }
        if (in_array($code, [201, 206, 211], true)) {
            return 'Factura de Crédito Electrónica';
        }
        if (in_array($code, [202, 207, 212], true)) {
            return 'Nota de Débito de Crédito Electrónica';
        }
        if (in_array($code, [203, 208, 213], true)) {
            return 'Nota de Crédito de Crédito Electrónica';
        }

        return 'Comprobante';
    }

    /**
     * Emite el PDF de una venta (`SaleController@pdf`) con nombre extendido. Replica el orden del controlador:
     * diseño con `try_render` y, si no, el clásico `NewSalePdf` (siempre armado sin emitir).
     *
     * @param  Sale             $sale            Venta.
     * @param  mixed            $profile_id      `pdf_column_profile_id` pedido.
     * @param  int|string|null  $afip_ticket_id  Factura pedida o detectada (tienda); vacío = comprobante interno.
     * @param  string|null      $origin          `origin` del request.
     * @return void
     */
    public static function emit_sale_pdf_with_extended_name($sale, $profile_id, $afip_ticket_id, $origin)
    {
        // PDF armado (sin emitir) y comprobante fiscal que ese PDF imprime de verdad (null = ninguno).
        $pdf = null;
        $printed_ticket = null;

        $design_profile = SaleLayoutPdf::perfil_con_diseno($sale, $profile_id, $afip_ticket_id, $origin);
        if (!is_null($design_profile)) {
            $pdf = SaleLayoutPdf::try_render($sale, $design_profile, $afip_ticket_id);
            if ($pdf && $design_profile->is_afip_ticket) {
                $printed_ticket = TicketInfoHelper::resolve_afip_ticket_for_sale($sale, $afip_ticket_id);
            }
        }

        if (!$pdf) {
            $pdf = new NewSalePdf($sale, $profile_id, $afip_ticket_id, $origin, false);
            $printed_ticket = $pdf->afip_ticket;
        }

        // Sin factura pedida: comprobante interno. Con factura pedida: la que el PDF imprimió (o ninguna).
        if (empty($afip_ticket_id)) {
            $file_name = self::internal_sale_file_name($sale);
        } else {
            $file_name = self::fiscal_file_name($printed_ticket, $sale);
        }

        self::send_pdf($pdf->Output('S'), $file_name);
    }

    /**
     * Emite el PDF de un presupuesto (`BudgetController@pdf`) con nombre extendido. Replica el controlador:
     * con `pdf_column_profile_id` intenta el diseño y, si no hay, el `BudgetPdf` de siempre sin emitir.
     *
     * @param  \App\Models\Budget      $budget       Presupuesto.
     * @param  \Illuminate\Http\Request  $request      Request (por `pdf_column_profile_id`).
     * @param  mixed                    $with_prices  Con precios.
     * @param  mixed                    $with_images  Con imágenes.
     * @return void
     */
    public static function emit_budget_pdf_with_extended_name($budget, $request, $with_prices, $with_images)
    {
        $pdf = null;

        if ($request->filled('pdf_column_profile_id')) {
            $profile = \App\Services\PdfColumnService::get_profile_for_print(
                $budget->user_id,
                'budget',
                $request->query('pdf_column_profile_id'),
                null
            );

            if ($profile) {
                $pdf = ProfileDocumentPdf::try_render(new \App\Http\Controllers\Helpers\PdfDocument\BudgetPdfDocument($budget), $profile);
            }
        }

        if (!$pdf) {
            $pdf = new BudgetPdf($budget, $with_prices, $with_images, false);
        }

        self::send_pdf($pdf->Output('S'), self::budget_file_name($budget));
    }
}
