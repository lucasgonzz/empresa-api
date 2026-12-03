<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\Helpers\StringHelper;
use App\Http\Controllers\Helpers\AfipHelper;
use App\Http\Controllers\Helpers\Afip\AfipImportesResolver;
use App\Http\Controllers\Helpers\Afip\AfipSolicitarCaeHelper;
use App\Http\Controllers\Helpers\Afip\FechaFiscalDeComprobanteHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Pdf\Afip\LibroIvaCompraPdf;
use App\Http\Controllers\Pdf\Afip\LibroIvaVentaPdf;
use App\Models\AfipTicket;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderAfipTicket;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class AfipController extends Controller
{
    
    public function exportVentas($inicio, $fin)
    {
        /*
         * 🔴 Guarda de sesion explicita. La ruta esta fuera de cualquier middleware de auth y
         * `$this->userId()` sin sesion NO da null: `UserHelper::userId()` cae en
         * `config('app.USER_ID')`, que el `.env` trae cargado. Sin esta guarda, el TXT filtrado por
         * duenio le saldria a cualquiera sin login con los comprobantes del USER_ID del `.env`. Hasta
         * el 10/10/2026 sin sesion daba 500 solo porque `AfipHelper::set_afip_selected_payment_methods()`
         * hace `$this->user->id` sobre null: un candado accidental, que se cae el dia que ese camino
         * deje de necesitar usuario. Con sesion no cambia nada; sin sesion, 401.
         */
        $user = $this->user();
        if (is_null($user)) {
            abort(401);
        }

        $inicioCarbon = Carbon::parse($inicio)->startOfMonth();
        $finCarbon = Carbon::parse($fin)->endOfMonth();

        // Solo los comprobantes del duenio logueado (ver `afip_tickets_del_duenio_para_txt()`).
        $afip_tickets = $this->afip_tickets_del_duenio_para_txt($user->id, $inicioCarbon, $finCarbon);

        $lines = [];

        foreach ($afip_tickets as $afip_ticket) {

            $ticket = $afip_ticket;
            if (!$ticket || !$ticket->cae) continue;

            $sale = $afip_ticket->sale;
            if (is_null($sale)) {
                $sale = Sale::find($afip_ticket->sale_nota_credito_id);
            }

            if (is_null($sale)) {
                /*
                 * Ticket del duenio sin venta legible: la consulta lo trae porque lee las ventas con
                 * `withTrashed()`, pero `$afip_ticket->sale` y `Sale::find()` no ven una venta
                 * soft-deleted. Antes era un `dd()` que cortaba la descarga entera; ahora el ticket
                 * se saltea y queda avisado en el log.
                 */
                Log::warning('TXT de comprobantes AFIP: el afip_ticket '.$afip_ticket->id.' no tiene venta legible (ni sale ni sale_nota_credito). Quedo fuera del TXT.');
                continue;
            }



            // Fecha fiscal del comprobante (misión iva-posicion-fiscal-pv): la de emisión y, si falta, la de
            // creación. Es la misma con la que se eligió el período y la que usa la Posición Fiscal.
            $fecha = Carbon::parse(FechaFiscalDeComprobanteHelper::de($ticket))->format('Ymd');
            $tipo_comprobante = str_pad($ticket->cbte_tipo, 3, '0', STR_PAD_LEFT);
            $punto_venta = str_pad($ticket->punto_venta, 5, '0', STR_PAD_LEFT);
            $nro_cbte = str_pad($ticket->cbte_numero, 20, '0', STR_PAD_LEFT);

            $nro_cbte_hasta = $nro_cbte; // mismo que el anterior si es un solo comprobante


            $res = AfipSolicitarCaeHelper::get_doc_client($sale);
            $codigo_doc = str_pad($res['doc_type'], 2, '0', STR_PAD_LEFT); // 96 = DNI

            $nro_doc = $res['doc_client'];
            if ($nro_doc == 'NR') {
                $nro_doc = 00;
            }
            $nro_doc = str_pad($nro_doc, 20, '0', STR_PAD_LEFT);

            $client_name = "SINNOMBRE";
            if ($sale->client) {
                $client_name = $sale->client->name;
            }
            $comprador = str_pad(substr($client_name, 0, 30), 30, ' ');

            /**
             * Prioriza el total enviado a AFIP para que el TXT coincida con el comprobante autorizado.
             */
            $importe_total_valor = !is_null($ticket->imp_total_enviado)
                ? (float) $ticket->imp_total_enviado
                : (float) $ticket->importe_total;
            $importe_total = str_pad(number_format($importe_total_valor, 2, '', ''), 15, '0', STR_PAD_LEFT);

            $conceptos_no_gravados = str_pad('0', 15, '0', STR_PAD_LEFT);
            $percepcion_no_categorizados = str_pad('0', 15, '0', STR_PAD_LEFT);
            $importe_exento = str_pad('0', 15, '0', STR_PAD_LEFT);
            $percepcion_nacional = str_pad('0', 15, '0', STR_PAD_LEFT);
            $percepcion_iibb = str_pad('0', 15, '0', STR_PAD_LEFT);
            $percepcion_municipal = str_pad('0', 15, '0', STR_PAD_LEFT);
            $impuestos_internos = str_pad('0', 15, '0', STR_PAD_LEFT);

            $moneda = 'PES';
            $tipo_cambio = str_pad('0001000000', 10, '0', STR_PAD_LEFT); // 1.000000

            $cantidad_iva = $this->get_cantidad_iva($afip_ticket);

            $codigo_operacion = '0'; // operación general
            $otros_tributos = str_pad('0', 15, '0', STR_PAD_LEFT);
            $fecha_vencimiento = $fecha; // mismo que la fecha del comprobante

            $line = $fecha
                . $tipo_comprobante
                . $punto_venta
                . $nro_cbte
                . $nro_cbte_hasta
                . $codigo_doc
                . $nro_doc
                . $comprador
                . $importe_total
                . $conceptos_no_gravados
                . $percepcion_no_categorizados
                . $importe_exento
                . $percepcion_nacional
                . $percepcion_iibb
                . $percepcion_municipal
                . $impuestos_internos
                . $moneda
                . $tipo_cambio
                . $cantidad_iva
                . $codigo_operacion
                . $otros_tributos
                . $fecha_vencimiento;

            $lines[] = $line;
        }

        $fileName = 'Comprobantes_' . $inicio . '_a_' . $fin . '.txt';
        Storage::disk('local')->put($fileName, implode("\r\n", $lines));

        return response()->download(storage_path("app/{$fileName}"));
    }

    public function exportAlicuotasTxt($inicio, $fin)
    {
        // 🔴 Guarda de sesion explicita: sin sesion, 401. El motivo esta en `exportVentas()`
        // (`$this->userId()` sin sesion cae en `config('app.USER_ID')`, no en null).
        $user = $this->user();
        if (is_null($user)) {
            abort(401);
        }

        $inicioCarbon = Carbon::parse($inicio)->startOfMonth();
        $finCarbon = Carbon::parse($fin)->endOfMonth();


        // Solo los comprobantes del duenio logueado (ver `afip_tickets_del_duenio_para_txt()`).
        $afip_tickets = $this->afip_tickets_del_duenio_para_txt($user->id, $inicioCarbon, $finCarbon);

        $lines = [];

        foreach ($afip_tickets as $afip_ticket) {
            $ticket = $afip_ticket;

            if (!$ticket->cae) continue; // seguridad

            $sale = $afip_ticket->sale;
            if (is_null($sale)) {
                $sale = Sale::find($afip_ticket->sale_nota_credito_id);
            }

            if (is_null($sale)) {
                // Mismo caso que en `exportVentas()`: venta soft-deleted. Antes `dd()`; ahora se
                // saltea el ticket y queda avisado en el log.
                Log::warning('TXT de alicuotas AFIP: el afip_ticket '.$afip_ticket->id.' no tiene venta legible (ni sale ni sale_nota_credito). Quedo fuera del TXT.');
                continue;
            }

            // Calculamos importes de IVA discriminados
            // $afip_helper = new AfipHelper($afip_ticket);
            // $importes = $afip_helper->getImportes();
            $importes = $this->get_importes($afip_ticket);




            $ivas = $importes['ivas'];

            // Datos base
            $tipoComprobante = str_pad($ticket->cbte_tipo, 3, '0', STR_PAD_LEFT);
            $puntoVenta = str_pad($ticket->punto_venta, 5, '0', STR_PAD_LEFT);
            $numeroComprobante = str_pad($ticket->cbte_numero, 20, '0', STR_PAD_LEFT);

            // Generamos línea por cada alícuota con importe > 0
            foreach ($ivas as $alicuota) {
                $baseImp = $alicuota['BaseImp'];
                $ivaImp = $alicuota['Importe'];

                if ($baseImp == 0 && $ivaImp == 0) continue;

                $netoStr = str_pad(number_format($baseImp, 2, '', ''), 15, '0', STR_PAD_LEFT);
                $importe_iva = str_pad(number_format($ivaImp, 2, '', ''), 15, '0', STR_PAD_LEFT);
                
                $alicuotaCodigo = str_pad($alicuota['Id'], 4, '0', STR_PAD_LEFT);

                $line = $tipoComprobante
                    . $puntoVenta
                    . $numeroComprobante
                    . $netoStr
                    . $alicuotaCodigo
                    . $importe_iva;

                $lines[] = $line;
            }
        }

        $fileName = 'Alicuotas_' . $inicio . '_a_' . $fin . '.txt';
        Storage::disk('local')->put($fileName, implode("\r\n", $lines));

        return response()->download(storage_path('app/' . $fileName));
    }

    /**
     * Comprobantes AFIP del duenio en el periodo, para los dos TXT del regimen de informacion
     * (`exportVentas()` y `exportAlicuotasTxt()`). Es la unica fuente de la consulta de los dos:
     * hasta el 10/10/2026 cada exportador tenia su copia, y ninguna filtraba por duenio (en una
     * base compartida el TXT traia los comprobantes de todos los comercios).
     *
     * Espejo de `AfipTicket::duenio_de_la_venta()`:
     *  - `sale_id` manda: la factura de una venta es del duenio de esa venta.
     *  - Solo si `sale_id` es NULL se mira `sale_nota_credito_id`: la nota de credito nace con
     *    `sale_id` en NULL y es del duenio de la venta que acredita.
     *  - Las ventas se leen con `withTrashed()`: el duenio de una venta borrada sigue siendo el
     *    mismo. Ese ticket entra a la consulta, pero el bucle no puede leer su venta y lo saltea
     *    con un aviso en el log.
     *
     * 🔴 Subconsulta y NO `pluck('id')`: un duenio con 130.000 ventas no puede armar un `IN` de
     * 130.000 ids.
     *
     * 🔴 Sin `whereNotNull('cae')`: el `!$ticket->cae` de los bucles tambien saltea `cae = ''`, y
     * eso tiene que seguir igual.
     *
     * @param int $user_id Id del duenio (el de `$this->user()`, que para un empleado ya es su duenio).
     * @param Carbon $inicioCarbon Inicio del periodo.
     * @param Carbon $finCarbon Fin del periodo.
     * @return \Illuminate\Database\Eloquent\Collection Tickets del duenio, por `created_at` ascendente (el orden de siempre).
     */
    private function afip_tickets_del_duenio_para_txt($user_id, $inicioCarbon, $finCarbon)
    {
        // Ids de las ventas del duenio, borradas incluidas. Es una subconsulta: no se ejecuta aca.
        $ventas_del_duenio = Sale::withTrashed()->where('user_id', $user_id)->select('id');

        // Período por fecha fiscal (emisión o, si falta, creación): ver FechaFiscalDeComprobanteHelper.
        $consulta = FechaFiscalDeComprobanteHelper::aplicar_rango(AfipTicket::query(), $inicioCarbon, $finCarbon);

        return $consulta
                            ->where(function ($q) use ($ventas_del_duenio) {
                                // Factura de una venta del duenio.
                                $q->whereIn('sale_id', $ventas_del_duenio)
                                  // Nota de credito: la venta acreditada cuenta solo si no hay sale_id.
                                  ->orWhere(function ($q_nc) use ($ventas_del_duenio) {
                                      $q_nc->whereNull('sale_id')
                                           ->whereIn('sale_nota_credito_id', $ventas_del_duenio);
                                  });
                            })
                            ->orderByRaw(FechaFiscalDeComprobanteHelper::expresion_sql().' ASC')
                            ->orderBy('created_at', 'ASC')
                            ->get();
    }

    function get_cantidad_iva($afip_ticket) {

        $importes = $this->get_importes($afip_ticket);

        $cantidad_iva = 0;
        
        foreach ($importes['ivas'] as $alicuota) {
                $baseImp = $alicuota['BaseImp'];
                $ivaImp = $alicuota['Importe'];

                if ($baseImp == 0 && $ivaImp == 0) continue;

                $cantidad_iva++;
        }

        return $cantidad_iva;
    }

    function get_importes($afip_ticket) {

        $sale = null;
        $articles = null;
        $services = [];
        $descriptions = [];
        $nota_credito_model = null;

        if ($afip_ticket->sale) {
            // Factura de una venta
            $sale = $afip_ticket->sale;
            $services = $afip_ticket->services;
            Log::info('Factura');

        } else if ($afip_ticket->nota_credito) {
            /*
             * Factura de una nota de credito.
             *
             * 🔴 Van las CINCO partes, no solo los articulos. Hasta el 1/9/2026 este bloque pasaba
             * unicamente `articles` y dejaba `services` en [], sin descripciones y sin el modelo de
             * la nota de credito — mientras que el camino que la emite ante ARCA
             * (`AfipNotaCreditoHelper::interno()`) le pasa las cinco. O sea que lo que se le
             * declaraba a ARCA y lo que despues salia en el Libro IVA Ventas se calculaban con
             * insumos distintos.
             *
             * Lo que se perdia: las lineas de descripcion libre (plata que no viene de ningun
             * articulo devuelto), los servicios, y los descuentos y recargos de la propia nota de
             * credito. El efecto es SUBDECLARAR: el archivo de alicuotas informaba menos base
             * imponible que el comprobante autorizado, y no cerraba contra el total del archivo de
             * comprobantes, que sale del `imp_total_enviado` persistido.
             *
             * 🔴 CONTRA `AfipNotaCreditoHelper::interno()`: las dos construcciones NO son iguales,
             * y no tienen por que serlo. De los siete argumentos del `AfipHelper`, cinco coinciden
             * y dos difieren, cada uno por su motivo:
             *
             *   - 2º `articles`, 3º `services`, 6º `descriptions`, 7º `nota_credito_model`:
             *     IDENTICOS a los de `interno()`. Son las cuatro partes que este bloque no pasaba
             *     hasta el 1/9/2026, y son las que hay que mantener alineadas si alguna vez cambia
             *     lo que se le declara a ARCA.
             *   - 4º `user`: null en los dos lados. Aca corre con sesion web y `AfipHelper` lo
             *     resuelve solo con `$this->user()`. Coincide.
             *   - 1º `afip_ticket`: DIFIERE, y no esta resuelto. `interno()` pasa el ticket de la
             *     FACTURA; aca va el ticket de la NOTA DE CREDITO, que es el comprobante que se
             *     esta exportando. `AfipNotaCreditoHelper::create_afip_ticket()` no le copia al
             *     ticket de la NC ni `facturar_importe_personalizado` ni
             *     `importe_personalizado_ivas_json`, asi que si la venta se facturo con importe
             *     personalizado, `interno()` reparte ESE importe y este metodo lo recalcula desde
             *     los items. Es una divergencia REAL y conocida que la mision del 1/9/2026 NO
             *     arreglo: queda anotada para no volver a descubrirla de cero.
             *   - 5º `sale`: DIFIERE, y esta bien asi. `interno()` pasa null porque su ticket es el
             *     de la factura y `AfipHelper` resuelve la venta sola con `$afip_ticket->sale`; el
             *     ticket de la NC tiene `sale_id` en NULL, asi que aca hay que pasarle
             *     `sale_nota_credito` explicito. Es el MISMO modelo `Sale` por los dos caminos.
             *
             * 🔴 O sea: no "emparejes" el 5º argumento poniendolo en null para que se parezca a
             * `interno()`. `AfipHelper` se quedaria sin venta y el calculo se cae. Lo unico que
             * tiene que seguir espejado son las cuatro partes de la nota de credito.
             */
            $nota_credito = $afip_ticket->nota_credito;
            $nota_credito->load(['discounts', 'surchages']);

            $sale = $afip_ticket->sale_nota_credito;
            $articles = $nota_credito->articles;
            $services = $nota_credito->services;
            $descriptions = $nota_credito->nota_credito_descriptions;
            $nota_credito_model = $nota_credito;

            Log::info('Nota de credito');
        }

        $afip_helper = new AfipHelper($afip_ticket, $articles, $services, null, $sale, $descriptions, $nota_credito_model);

        /**
         * Usa snapshot fiscal persistido (si existe) para alinear TXT/PDF con AFIP.
         */
        return AfipImportesResolver::resolve($afip_ticket, $afip_helper);
    }



    function iva_compras_pdf($inicio, $fin) {

        $inicioCarbon = Carbon::parse($inicio)->startOfMonth();
        $finCarbon = Carbon::parse($fin)->endOfMonth();

        $provider_order_afip_tickets = ProviderOrderAfipTicket::where('user_id', $this->userId())
                                                        ->whereBetween('issued_at', [$inicioCarbon, $finCarbon])
                                                        ->whereHas('provider_order', function($q) {
                                                            $q->where('total_from_provider_order_afip_tickets', 1);
                                                        })
                                                        ->orderBy('created_at', 'ASC')
                                                        ->get();


        $comprobantes = [];

        // dd($provider_order_afip_tickets);

        foreach ($provider_order_afip_tickets as $provider_order_afip_ticket) {

            $provider = $provider_order_afip_ticket->provider_order->provider;

            // Prompt 516: si el comprobante tiene emisor propio cargado (costo extra facturado
            // aparte, ej. flete tercerizado por otro CUIT), el Libro IVA Compras lo tiene que
            // atribuir a ESE emisor, no al proveedor de la orden. Si no tiene emisor propio
            // (comprobante de siempre, o factura principal de la compra), sigue usando el
            // proveedor de la orden como hasta ahora.
            $tiene_emisor_propio = !empty($provider_order_afip_ticket->emisor_cuit) || !empty($provider_order_afip_ticket->emisor_razon_social);

            $nombre_emisor = $tiene_emisor_propio
                ? ($provider_order_afip_ticket->emisor_razon_social ?: $provider_order_afip_ticket->emisor_cuit)
                : $provider->name;

            $cuit_emisor = $tiene_emisor_propio
                ? $provider_order_afip_ticket->emisor_cuit
                : $provider->cuit;

            foreach ($provider_order_afip_ticket->provider_order_afip_ticket_ivas as $iva) {
                $comprobante = [
                    'issued_at'         => $provider_order_afip_ticket->issued_at,
                    'created_at'        => $provider_order_afip_ticket->created_at,
                    'num_comprobante'   => $provider_order_afip_ticket->code,
                    'proveedor'         => StringHelper::short($nombre_emisor, 22),
                    'iva'               => (!$tiene_emisor_propio && $provider->iva_condition) ? $provider->iva_condition->slug : '',
                    'cuit'              => $cuit_emisor,
                    'neto'              => $iva->neto,
                    'iva_27'            => $iva->iva_id == 1 ? $iva->iva_importe : '',
                    'iva_21'            => $iva->iva_id == 2 ? $iva->iva_importe : '',
                    'iva_10'            => $iva->iva_id == 3 ? $iva->iva_importe : '',
                    'no_gravado'        => $iva->iva_id == 8 ? $iva->iva_importe : '',
                    'per_iibb'          => $provider_order_afip_ticket->percepcion_iibb,
                    'per_iva'           => $provider_order_afip_ticket->percepcion_iva,
                    'total'             => $iva->neto + $iva->iva_importe,
                ];

                $comprobantes[] = $comprobante;

             } 
        }

        $pdf = new LibroIvaCompraPdf($comprobantes, $inicioCarbon, $finCarbon);
    }

    /**
     * Exporta el libro de IVA ventas (débito) en PDF.
     * Incluye facturas de venta y notas de crédito AFIP del período.
     *
     * @param string $inicio Mes inicio (Y-m).
     * @param string $fin Mes fin (Y-m).
     */
    function iva_ventas_pdf($inicio, $fin) {

        $inicioCarbon = Carbon::parse($inicio)->startOfMonth();
        $finCarbon = Carbon::parse($fin)->endOfMonth();

        $comprobantes = $this->comprobantes_del_libro_iva_ventas($inicioCarbon, $finCarbon);

        $pdf = new LibroIvaVentaPdf($comprobantes, $inicioCarbon, $finCarbon);
    }

    /**
     * Arma las filas del libro de IVA ventas del periodo.
     *
     * 🔴 Por que esto es un metodo aparte y no el cuerpo de `iva_ventas_pdf()`:
     * `LibroIvaVentaPdf::__construct()` termina en `$this->Output(); exit;`, o sea que MATA el
     * proceso. Con el armado adentro de `iva_ventas_pdf()` no habia forma de testear el libro:
     * cualquier test que lo llamara moria en el `exit`. La costura esta puesta justo antes del
     * `new`, que es lo unico que no se puede ejercitar.
     *
     * 🔴 No lleva ruta propia: no es un endpoint, es la costura de test de `iva_ventas_pdf()`.
     *
     * @param Carbon $inicioCarbon Inicio del periodo.
     * @param Carbon $finCarbon Fin del periodo.
     * @return array Filas del libro, en el formato que espera LibroIvaVentaPdf.
     */
    public function comprobantes_del_libro_iva_ventas($inicioCarbon, $finCarbon) {

        // Período por fecha fiscal (emisión o, si falta, creación), igual que la Posición Fiscal y los TXT.
        $afip_tickets = FechaFiscalDeComprobanteHelper::aplicar_rango(AfipTicket::query(), $inicioCarbon, $finCarbon)
                                    ->whereNotNull('cae')
                                    ->where(function ($q) {
                                        $q->whereHas('sale', function ($sale_q) {
                                            $sale_q->where('user_id', $this->userId());
                                        })->orWhereHas('sale_nota_credito', function ($sale_q) {
                                            $sale_q->where('user_id', $this->userId());
                                        });
                                    })
                                    ->with([
                                        'sale.client.iva_condition',
                                        'sale_nota_credito.client.iva_condition',
                                        'nota_credito',
                                    ])
                                    ->orderByRaw(FechaFiscalDeComprobanteHelper::expresion_sql().' ASC')
                                    ->orderBy('created_at', 'ASC')
                                    ->get();

        $comprobantes = [];

        foreach ($afip_tickets as $afip_ticket) {

            if (!$afip_ticket->cae) {
                continue;
            }

            $importes = $this->get_importes($afip_ticket);

            $sign = 1;
            $sale = null;
            $registrada_at = null;

            if ($afip_ticket->sale) {
                $sale = $afip_ticket->sale;
                $registrada_at = $sale->created_at;
            } else if ($afip_ticket->nota_credito) {
                $sale = $afip_ticket->sale_nota_credito;
                $registrada_at = $afip_ticket->nota_credito->created_at;
                $sign = -1;
            } else {
                continue;
            }

            if (is_null($sale) || is_null($registrada_at)) {
                continue;
            }

            $client = $sale->client;
            $client_name = $client ? $client->name : 'SIN NOMBRE';

            $iva_slug = '';
            if ($client && $client->iva_condition) {
                $iva_slug = $client->iva_condition->slug;
            } else if ($afip_ticket->iva_cliente) {
                $iva_slug = $afip_ticket->iva_cliente;
            }

            $doc_res = AfipSolicitarCaeHelper::get_doc_client($sale);
            $cuit = $doc_res['doc_client'] != 'NR' ? $doc_res['doc_client'] : '';

            $neto = (float) $importes['gravado'] * $sign;
            $iva_21 = $this->importe_de_alicuota($importes, '21') * $sign;
            $iva_10 = $this->importe_de_alicuota($importes, '10') * $sign;
            $iva_27 = $this->importe_de_alicuota($importes, '27') * $sign;
            $no_gravado = (float) $importes['neto_no_gravado'] * $sign;
            $total = (float) $importes['total'] * $sign;

            $comprobante = [
                'issued_at'         => FechaFiscalDeComprobanteHelper::de($afip_ticket),
                'created_at'        => $registrada_at,
                'num_comprobante'   => $this->build_num_comprobante_afip($afip_ticket),
                'cliente'           => StringHelper::short($client_name, 22),
                'iva'               => $iva_slug,
                'cuit'              => $cuit,
                'neto'              => $neto,
                'iva_27'            => $iva_27 != 0 ? $iva_27 : '',
                'iva_21'            => $iva_21 != 0 ? $iva_21 : '',
                'iva_10'            => $iva_10 != 0 ? $iva_10 : '',
                'no_gravado'        => $no_gravado != 0 ? $no_gravado : '',
                'per_iibb'          => '',
                'per_iva'           => '',
                'total'             => $total,
            ];

            $comprobantes[] = $comprobante;
        }

        return $comprobantes;
    }

    /**
     * Lee el importe de IVA de una alicuota puntual del desglose, sin asumir que el bucket exista.
     *
     * 🔴 El `isset` no es defensivo porque si: el desglose puede venir del SNAPSHOT de
     * autorizacion (`AfipImportesResolver::resolve_from_snapshot()`), que arma `ivas` SOLO con
     * las alicuotas que ARCA devolvio. Un comprobante autorizado con una sola alicuota al 10,5 %
     * NO tiene la clave '21'.
     *
     * 🔴 Y no queda en un Notice que evalua a 0: Laravel 8 convierte cualquier error reportado en
     * `ErrorException` (`Foundation\Bootstrap\HandleExceptions::handleError()`), asi que el acceso
     * directo `$importes['ivas']['21']['Importe']` hacia reventar el libro ENTERO con un 500 por
     * un comprobante. Volver al acceso directo "porque siempre esta" es exactamente el error.
     *
     * @param array $importes Estructura de importes ya resuelta.
     * @param string $key Clave interna de alicuota ('21', '10', '27'; ojo: '10' es 10,5 %).
     * @return float Importe de IVA de esa alicuota, o 0.0 si el comprobante no la declara.
     */
    private function importe_de_alicuota($importes, $key) {

        if (!isset($importes['ivas'][$key]['Importe'])) {
            return 0.0;
        }

        return (float) $importes['ivas'][$key]['Importe'];
    }

    /**
     * Arma el código visual del comprobante AFIP (letra, punto de venta y número).
     *
     * @param AfipTicket $afip_ticket
     * @return string
     */
    function build_num_comprobante_afip($afip_ticket) {
        $punto_venta = str_pad((string) $afip_ticket->punto_venta, 5, '0', STR_PAD_LEFT);
        $cbte_numero = str_pad((string) $afip_ticket->cbte_numero, 8, '0', STR_PAD_LEFT);
        return $afip_ticket->cbte_letra.' '.$punto_venta.'-'.$cbte_numero;
    }


}
