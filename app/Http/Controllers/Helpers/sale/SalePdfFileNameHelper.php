<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Nombre sugerido del PDF de comprobante interno de una venta a cuenta corriente (ticket 205).
 *
 * Cuando el negocio activó la opción `current_acount_sale_pdf_name_with_client_and_num`, el PDF que
 * sale por `SaleController@pdf` sugiere «Nombre del cliente - Venta 223.pdf» en vez de `doc.pdf`.
 * Todo lo demás (visor inline, contenido, permisos) queda igual.
 *
 * Con la opción apagada (o la venta fuera de alcance) `suggested_file_name()` devuelve null y el
 * controlador sigue por el camino de siempre.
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
     * @param  mixed  $name  Nombre crudo del cliente.
     * @return string  Nombre limpio, de hasta 80 caracteres; puede ser ''.
     */
    public static function normalize_client_name($name): string
    {
        $clean = mb_scrub((string) $name, 'UTF-8');

        // Caracteres prohibidos en nombres de archivo -> espacio.
        $clean = str_replace(['/', '|', '\\', ':', '*', '?', '"', '<', '>'], ' ', $clean);

        // Caracteres de control y de formato (CR, LF, TAB, NUL, DEL...) -> espacio.
        $clean = preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', $clean);

        // Espacios repetidos -> uno solo; sin espacios ni puntos en los bordes.
        $clean = preg_replace('/\s+/u', ' ', $clean);
        $clean = trim((string) $clean, " .");

        // Largo máximo y limpieza de bordes otra vez (el corte puede dejar un espacio o punto).
        $clean = mb_substr($clean, 0, 80, 'UTF-8');

        return trim($clean, " .");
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
        $clean_name = self::normalize_client_name($client_name);

        return $clean_name === '' ? "Venta {$num}.pdf" : "{$clean_name} - Venta {$num}.pdf";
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
     * Emite el PDF inline con el nombre sugerido. Replica FPDF::_checkoutput() y termina con exit
     * (como el camino de siempre), salvo que el seam de tests esté seteado.
     *
     * @param  string  $body       Bytes del PDF (Output('S')).
     * @param  string  $file_name  Nombre de archivo completo.
     * @return void
     * @throws \Exception  Si ya se envió salida antes del PDF (igual que FPDF).
     */
    public static function send_inline_pdf($body, $file_name)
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

        $headers = self::inline_headers($file_name);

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
}
