<?php

namespace App\Http\Controllers\Helpers\remitos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\Afip\CandadoDeFacturaHelper;
use App\Http\Controllers\Helpers\Afip\FacturaDeVentaHelper;
use App\Http\Controllers\Helpers\Afip\MakeAfipTicket;
use App\Http\Controllers\Helpers\currentAcount\CuentaCorrienteLock;
use App\Http\Controllers\Helpers\sale\ConsolidarFacturacionHelper;
use App\Http\Controllers\Helpers\sale\IvaEnArticulosSinIvaEsquemaHelper;
use App\Http\Controllers\Helpers\sale\ListadoVentasHelper;
use App\Http\Controllers\Helpers\fce\FceTrackingHelper;
use App\Models\AfipTicket;
use App\Models\AfipTipoComprobante;
use App\Models\Client;
use App\Models\DeliveryNote;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Factura agrupada de remitos (mision remitos-factura-agrupada, a3b).
 *
 * Factura con ARCA, en UNA sola factura, lo entregado en varios remitos de un cliente (de una o de
 * varias ventas por remitos). Lo hace con una venta "contenedora" igual a la de la consolidacion de
 * ventas (`is_consolidacion_facturacion = 1`, sin stock, sin cuenta corriente), asi que hereda el
 * cierre fiscal exacto, el reintento desde Ventas, la exclusion de reportes y la contabilidad sin
 * doble venta. La factura NO mueve stock ni deuda: la deuda sigue siendo la de la venta.
 *
 * Que se factura de cada remito, por (venta, articulo, variante):
 *   facturable = max(0, remitido vigente - devuelto con NC) - lo ya facturado con factura viva.
 * Los renglones de los remitos elegidos cubren ese facturable en orden de numero, y la cantidad
 * facturada de cada renglon queda en `delivery_note_items.invoiced_amount`. Los servicios de la venta
 * salen una sola vez, en la primera factura que lleve un remito de esa venta.
 *
 * Un remito esta "facturado" si `invoice_sale_id` apunta a una venta NO borrada: borrar la
 * contenedora lo libera.
 */
class DeliveryNoteInvoiceHelper
{
    /**
     * Contenedora viva que factura algun remito de una venta (o null). Es la unica fuente de la
     * pregunta "¿esta venta tiene remitos facturados?" para las cuatro guardas. Quien la llama ya
     * verifico que la venta esta marcada `uses_delivery_notes`.
     *
     * @param \App\Models\Sale $sale
     * @return \App\Models\Sale|null
     */
    public static function factura_viva_de_venta($sale)
    {
        $id = DB::table('delivery_notes as n')
            ->join('sales as s', 's.id', '=', 'n.invoice_sale_id')
            ->where('n.sale_id', $sale->id)
            ->whereNull('s.deleted_at')
            ->orderBy('n.invoice_sale_id')
            ->value('s.id');

        return is_null($id) ? null : Sale::find($id);
    }

    /**
     * Contenedora viva que factura un remito (o null).
     *
     * @param \App\Models\DeliveryNote $remito
     * @return \App\Models\Sale|null
     */
    public static function factura_viva_de_remito($remito)
    {
        if (empty($remito->invoice_sale_id)) {
            return null;
        }

        return Sale::find($remito->invoice_sale_id);
    }

    /**
     * Texto para no facturar suelta (ni consolidar) una venta con remitos ya facturados.
     *
     * @param \App\Models\Sale $sale
     * @param \App\Models\Sale $factura
     * @return string
     */
    public static function texto_de_venta_con_remitos_facturados($sale, $factura)
    {
        return 'La venta N° '.self::numero($sale).' tiene remitos facturados en la factura de remitos N° '.self::numero($factura).': no se factura por separado.';
    }

    /**
     * Texto para no borrar una venta con remitos en una factura viva.
     *
     * @param \App\Models\Sale $sale
     * @param \App\Models\Sale $factura
     * @return string
     */
    public static function texto_de_venta_con_remitos_en_factura($sale, $factura)
    {
        return 'La venta N° '.self::numero($sale).' tiene remitos en la factura de remitos N° '.self::numero($factura).': para anularla hacé una nota de crédito sobre esa factura.';
    }

    /**
     * Clientes con remitos facturables y, por cliente, sus remitos con el importe estimado.
     *
     * @param int $owner_id
     * @return array  Lista de ['client_id', 'client_name', 'delivery_notes' => [['id', 'num', 'sale_id', 'sale_num', 'total', 'created_at']]].
     */
    public static function facturables($owner_id)
    {
        // Remitos de entrega vigentes que no estan en una factura viva.
        $remitos = DeliveryNote::where('user_id', $owner_id)
            ->where('type', 'delivery')
            ->whereNull('annulled_at')
            ->whereNotNull('sale_id')
            ->whereRaw('(delivery_notes.invoice_sale_id IS NULL OR NOT EXISTS (SELECT 1 FROM sales WHERE sales.id = delivery_notes.invoice_sale_id AND sales.deleted_at IS NULL))')
            ->with('items')
            ->orderBy('num')
            ->get();

        if ($remitos->isEmpty()) {
            return [];
        }

        $ventas = self::cargar_ventas($remitos->pluck('sale_id')->unique()->values()->all());

        // Ventas con factura propia o dentro de una consolidacion viva: sus remitos no se facturan.
        $con_cae = AfipTicket::withTrashed()->whereIn('sale_id', $ventas->pluck('id')->all())
            ->whereNull('nota_credito_id')->whereNull('sale_nota_credito_id')
            ->whereNotNull('cae')->where('cae', '!=', '')->pluck('sale_id')->all();

        // Ventas con un intento de factura sin confirmar (numero pedido a ARCA, sin CAE ni rechazo): mismo criterio que `intento_incierto`.
        $con_intento = AfipTicket::withTrashed()->whereIn('sale_id', $ventas->pluck('id')->all())
            ->whereNull('nota_credito_id')->whereNull('sale_nota_credito_id')
            ->where(function ($q) { $q->whereNull('cae')->orWhere('cae', ''); })
            ->whereNotNull('cbte_numero')->whereRaw("TRIM(cbte_numero) != ''")
            ->where(function ($q) { $q->whereNull('resultado')->orWhere('resultado', '!=', 'R'); })
            ->pluck('sale_id')->all();

        $consolidadas_vivas = Sale::whereIn('id', $ventas->pluck('consolidacion_facturacion_id')->filter()->unique()->all())->pluck('id')->all();

        $filas = [];

        foreach ($ventas as $venta) {

            if ((int) $venta->user_id !== (int) $owner_id || empty($venta->client_id) || in_array($venta->id, $con_cae) || in_array($venta->id, $con_intento)
                || (!is_null($venta->consolidacion_facturacion_id) && in_array($venta->consolidacion_facturacion_id, $consolidadas_vivas))) {
                continue;
            }

            $de_la_venta = $remitos->where('sale_id', $venta->id)->values();

            $calculo = self::calcular_venta($venta, $de_la_venta);

            // Los servicios de la venta se estiman en su primer remito.
            $servicios = $calculo['lleva_servicios'] ? self::total_de_servicios($venta) : 0.0;

            foreach ($de_la_venta as $indice => $remito) {

                $total = 0.0;

                foreach ($remito->items as $renglon) {
                    // Los renglones de servicio (soporte-t251-m88) no se reparten: el servicio sale completo, una sola vez.
                    if (!is_null($renglon->service_id)) {
                        continue;
                    }
                    $cantidad = isset($calculo['asignado'][$renglon->id]) ? $calculo['asignado'][$renglon->id] : 0.0;
                    if ($cantidad > 0) {
                        $clave = DeliveryNotePendingHelper::key($renglon->article_id, $renglon->article_variant_id);
                        $total += $cantidad * (isset($calculo['precios'][$clave]) ? $calculo['precios'][$clave] : 0.0);
                    }
                }

                if ($indice === 0) {
                    $total += $servicios;
                }

                if (round($total, 2) <= 0) {
                    continue;
                }

                $filas[$venta->client_id][] = [
                    'id'         => (int) $remito->id,
                    'num'        => $remito->num,
                    'sale_id'    => (int) $venta->id,
                    'sale_num'   => self::numero($venta),
                    'total'      => round($total, 2),
                    'created_at' => (string) $remito->created_at,
                ];
            }
        }

        $resultado = [];

        foreach ($filas as $client_id => $lista) {

            usort($lista, function ($a, $b) {
                return $a['num'] <=> $b['num'];
            });

            $cliente = Client::withTrashed()->find($client_id);

            $resultado[] = [
                'client_id'      => (int) $client_id,
                'client_name'    => is_null($cliente) ? 'Cliente '.$client_id : $cliente->name,
                'delivery_notes' => $lista,
            ];
        }

        usort($resultado, function ($a, $b) {
            return strcmp((string) $a['client_name'], (string) $b['client_name']);
        });

        return $resultado;
    }

    /**
     * Vista previa de la factura: renglones, servicios, total y avisos. No graba nada.
     *
     * @param int $client_id
     * @param array $remito_ids
     * @param int $owner_id
     * @param int|null $tipo_comprobante_id  Tipo de comprobante que se piensa emitir (si viene, se valida que no sea FCE).
     * @return array  ['items', 'services', 'total', 'avisos'].
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException  Si un remito no es del dueño.
     * @throws \InvalidArgumentException  Con el texto que ve el usuario.
     */
    public static function vista_previa($client_id, $remito_ids, $owner_id, $tipo_comprobante_id = null)
    {
        self::rechazar_si_es_fce($tipo_comprobante_id);

        $remitos = self::remitos_del_dueno($remito_ids, $owner_id);

        $ventas = self::cargar_ventas($remitos->pluck('sale_id')->filter()->unique()->values()->all());

        self::validar($remitos, $ventas, (int) $client_id, $owner_id);

        $armado = self::armar($remitos, $ventas);

        $renglones = [];

        foreach ($armado['items'] as $armado_item) {
            $item = $armado_item['item'];
            $renglones[] = [
                'article_id' => $armado_item['article']->id,
                'name'       => !empty($item['name']) ? $item['name'] : $armado_item['article']->name,
                'amount'     => round($item['amount'], 2),
                'price'      => round($item['price'], 2),
                'subtotal'   => round($item['amount'] * $item['price'] * (1 - $item['discount'] / 100), 2),
            ];
        }

        return [
            'items'    => $renglones,
            'services' => $armado['servicios'],
            'total'    => $armado['total'],
            'avisos'   => $armado['avisos'],
        ];
    }

    /**
     * Factura los remitos elegidos: crea la contenedora, marca los remitos y pide el CAE a ARCA.
     *
     * @param int $client_id
     * @param array $remito_ids
     * @param array $afip_data  afip_information_id, afip_tipo_comprobante_id, afip_fecha_emision, forma_de_pago.
     * @param int $owner_id
     * @return \App\Models\Sale  La contenedora con todas sus relaciones.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException  Si un remito no es del dueño (nada se graba).
     * @throws \InvalidArgumentException  Con el texto que ve el usuario (nada se graba).
     * @throws \Throwable  Un error de ARCA posterior al commit: la contenedora queda creada.
     */
    public static function facturar($client_id, $remito_ids, $afip_data, $owner_id)
    {
        self::rechazar_si_es_fce(isset($afip_data['afip_tipo_comprobante_id']) ? $afip_data['afip_tipo_comprobante_id'] : null);

        // Antes de todo candado: un remito ajeno es 404 y no se entera nadie.
        $remitos_previos = self::remitos_del_dueno($remito_ids, $owner_id);

        $sale_ids = $remitos_previos->pluck('sale_id')->filter()->unique()->values()->all();

        return CandadoDeFacturaHelper::ventas($sale_ids, function () use ($client_id, $remito_ids, $afip_data, $owner_id, $sale_ids) {
            return self::facturar_con_candados((int) $client_id, $remito_ids, $afip_data, $owner_id, $sale_ids);
        });
    }

    /** Texto del rechazo de una FCE sobre una factura de remitos. */
    const MENSAJE_SIN_FCE = 'La factura de remitos todavía no puede ser una Factura de Crédito Electrónica MiPyME. Elegí Factura A o B.';

    /**
     * Por ahora la factura de remitos NO emite Factura de Credito Electronica MiPyME: el seguimiento de
     * FCE busca la deuda de una consolidada por `consolidacion_facturacion_id` y esta factura se une a sus
     * remitos por `invoice_sale_id`, asi que quedaria como "sin cuenta corriente" con avisos falsos. El
     * criterio de FCE es el del seguimiento (`FceTrackingHelper::TIPOS_FCE`).
     *
     * @param int|string|null $tipo_comprobante_id  Id de `afip_tipo_comprobantes` (null = no se pidio).
     * @return void
     *
     * @throws \InvalidArgumentException  Si el tipo es una FCE.
     */
    protected static function rechazar_si_es_fce($tipo_comprobante_id)
    {
        if (empty($tipo_comprobante_id)) {
            return;
        }

        $tipo = AfipTipoComprobante::find($tipo_comprobante_id);

        if (!is_null($tipo) && self::es_fce($tipo)) {
            throw new InvalidArgumentException(self::MENSAJE_SIN_FCE);
        }
    }

    /**
     * Texto del rechazo si se quiere emitir una FCE sobre una venta que es contenedora de remitos (el
     * reintento desde Ventas, `POST api/afip-ticket`, toma el tipo tal cual). Solo consulta la base si la
     * venta es una contenedora de facturacion (`is_consolidacion_facturacion`): las ventas comunes no
     * suman consultas.
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\AfipTipoComprobante $tipo
     * @return string|null  El mensaje, o null si se puede emitir.
     */
    public static function motivo_si_es_fce_sobre_contenedora_de_remitos($venta, $tipo)
    {
        if (empty($venta->is_consolidacion_facturacion) || is_null($tipo) || !self::es_fce($tipo)) {
            return null;
        }

        return DeliveryNote::where('invoice_sale_id', $venta->id)->exists() ? self::MENSAJE_SIN_FCE : null;
    }

    /**
     * @param \App\Models\AfipTipoComprobante $tipo
     * @return bool  Si es una Factura de Credito Electronica (criterio de `FceTrackingHelper::TIPOS_FCE`).
     */
    protected static function es_fce($tipo)
    {
        return in_array((string) $tipo->codigo, FceTrackingHelper::TIPOS_FCE, true);
    }

    // ------------------------------------------------------------------------------------------
    // Internos
    // ------------------------------------------------------------------------------------------

    /**
     * Cuerpo de `facturar` ya con los candados fiscales tomados: transaccion, candado del cliente, ventas
     * y remitos con `lockForUpdate`, validacion adentro del candado y recien despues crear y marcar.
     *
     * @param int $client_id
     * @param array $remito_ids
     * @param array $afip_data
     * @param int $owner_id
     * @param array $sale_ids
     * @return \App\Models\Sale
     */
    protected static function facturar_con_candados($client_id, $remito_ids, $afip_data, $owner_id, $sale_ids)
    {
        $emisor_id = (int) (isset($afip_data['afip_information_id']) ? $afip_data['afip_information_id'] : 0);
        $tipo_id = (int) (isset($afip_data['afip_tipo_comprobante_id']) ? $afip_data['afip_tipo_comprobante_id'] : 0);

        DB::beginTransaction();

        try {

            if ($client_id > 0) {
                CuentaCorrienteLock::bloquear('client', $client_id);
            }

            // Mismo orden que consolidar y que los remitos: la venta primero, el remito despues.
            if (!empty($sale_ids)) {
                Sale::whereIn('id', $sale_ids)->orderBy('id')->lockForUpdate()->get(['id']);
            }

            DeliveryNote::whereIn('id', array_map('intval', (array) $remito_ids))->where('user_id', $owner_id)->orderBy('id')->lockForUpdate()->get(['id']);

            // Todo se lee de nuevo ya con los candados: un segundo envio ve lo que dejo el primero.
            $remitos = self::remitos_del_dueno($remito_ids, $owner_id);
            $ventas = self::cargar_ventas($remitos->pluck('sale_id')->filter()->unique()->values()->all());

            self::validar($remitos, $ventas, $client_id, $owner_id);

            $armado = self::armar($remitos, $ventas);

            $moneda_id = $ventas->first()->moneda_id ?? 1;

            $num = (new Controller())->num('sales', $owner_id);

            $primera = $ventas->first();

            $contenedora = Sale::create(IvaEnArticulosSinIvaEsquemaHelper::quitar_si_no_hay_columna([
                'num'                          => $num,
                'client_id'                    => $client_id,
                'user_id'                      => $owner_id,
                'sale_type_id'                 => $primera->sale_type_id,
                'afip_information_id'          => $emisor_id,
                'afip_tipo_comprobante_id'     => $tipo_id,
                'total'                        => $armado['total'],
                'sub_total'                    => $armado['total'],
                'moneda_id'                    => $moneda_id,
                'valor_dolar'                  => $primera->valor_dolar,
                'iva_aplicado'                 => $primera->iva_aplicado ?? 1,
                'iva_en_articulos_sin_iva'     => !empty($primera->iva_en_articulos_sin_iva) ? 1 : 0,
                'observations'                 => $armado['observaciones'],
                // Igual que la consolidacion: no descuenta stock ni toca la cuenta corriente.
                'discount_stock'               => 0,
                'omitir_en_cuenta_corriente'   => 1,
                'save_current_acount'          => 0,
                'is_consolidacion_facturacion' => 1,
                'terminada'                    => 1,
                'terminada_at'                 => Carbon::now(),
                'descuento'                    => 0,
            ], 'sales'));

            // Renglones (agrupados) y servicios.
            $relacion = $contenedora->articles();

            foreach ($armado['items'] as $armado_item) {
                $item = $armado_item['item'];
                $article_id = $item['article_id'];
                unset($item['article_id']);
                $relacion->attach($article_id, $relacion->conservar_precision($item));
            }

            if (!empty($armado['ventas_con_servicios'])) {
                $factores = [];
                foreach ($armado['ventas_con_servicios'] as $venta) {
                    $factores[$venta->id] = ConsolidarFacturacionHelper::factores_de_recargo($venta);
                }
                ConsolidarFacturacionHelper::copiar_services($contenedora, collect($armado['ventas_con_servicios']), $factores);
            }

            // Mismo orden que la consolidacion: se valida el cierre fiscal ANTES del commit.
            $datos_afip = ConsolidarFacturacionHelper::build_afip_ticket_data($afip_data, $contenedora->id, $emisor_id, $tipo_id);

            FacturaDeVentaHelper::preparar($datos_afip, $owner_id);
            MakeAfipTicket::validar_total_consolidado($contenedora, $emisor_id, $tipo_id);

            // Marca los remitos y las cantidades facturadas.
            foreach ($remitos as $remito) {

                DB::table('delivery_notes')->where('id', $remito->id)->update([
                    'invoice_sale_id'   => $contenedora->id,
                    'invoiced_services' => isset($armado['remito_con_servicios'][$remito->id]) ? 1 : 0,
                ]);

                foreach ($remito->items as $renglon) {
                    DB::table('delivery_note_items')->where('id', $renglon->id)->update([
                        'invoiced_amount' => isset($armado['asignado'][$renglon->id]) ? $armado['asignado'][$renglon->id] : 0,
                    ]);
                }
            }

            DB::commit();

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('FacturaDeRemitos error: '.$e->getMessage());
            throw $e;
        }

        // Despues del commit: ARCA. Si falla, la contenedora y las marcas quedan y se reintenta desde Ventas.
        try {
            (new MakeAfipTicket())->make_afip_ticket($datos_afip);
        } catch (\Throwable $e) {
            // La contenedora y las marcas ya estan grabadas: el aviso al usuario tiene que decirlo.
            $mensaje = $e instanceof \Illuminate\Validation\ValidationException
                ? ($e->errors()['facturacion'][0] ?? $e->errors()['message'][0] ?? $e->getMessage())
                : $e->getMessage();

            throw new FacturaDeRemitosCreadaConErrorException($mensaje, $contenedora->id, $e);
        }

        return Sale::withAll()->find($contenedora->id);
    }

    /**
     * Remitos elegidos, todos del dueño, ordenados por numero.
     *
     * @param array $remito_ids
     * @param int $owner_id
     * @return \Illuminate\Database\Eloquent\Collection
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException  Si algun remito no es del dueño o no existe.
     * @throws \InvalidArgumentException  Si la lista esta vacia.
     */
    protected static function remitos_del_dueno($remito_ids, $owner_id)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $remito_ids))));

        if (empty($ids)) {
            throw new InvalidArgumentException('Elegí al menos un remito para facturar');
        }

        $remitos = DeliveryNote::whereIn('id', $ids)->where('user_id', $owner_id)->with('items')->orderBy('num')->get();

        if ($remitos->count() !== count($ids)) {
            throw new ModelNotFoundException('No encontramos alguno de los remitos');
        }

        return $remitos;
    }

    /**
     * Ventas con todo lo que hace falta para armar los renglones (como las carga la consolidacion).
     *
     * @param array $sale_ids
     * @return \Illuminate\Database\Eloquent\Collection  Sin las borradas.
     */
    protected static function cargar_ventas($sale_ids)
    {
        if (empty($sale_ids)) {
            return Sale::whereRaw('1 = 0')->get();
        }

        $consulta = Sale::whereIn('id', $sale_ids)
            ->with('articles.iva', 'services', 'discounts', 'surchages', 'current_acount_payment_methods', 'client')
            ->orderBy('id');

        // Mismo alcance que Ventas y que la consolidacion: sucursal, empleado y "solo hoy".
        ListadoVentasHelper::aplicar_alcance($consulta);

        if (ListadoVentasHelper::solo_hoy_permitido()) {
            $consulta->whereDate('sales.created_at', Carbon::today()->toDateString());
        }

        return $consulta->get();
    }

    /**
     * Elegibilidad de los remitos (plan 2.5). Corta con el primer motivo.
     *
     * @param \Illuminate\Database\Eloquent\Collection $remitos
     * @param \Illuminate\Database\Eloquent\Collection $ventas
     * @param int $client_id
     * @param int $owner_id
     * @return void
     *
     * @throws \InvalidArgumentException  Con el texto que ve el usuario.
     */
    protected static function validar($remitos, $ventas, $client_id, $owner_id)
    {
        if ($client_id <= 0) {
            throw new InvalidArgumentException('Elegí el cliente al que se le factura');
        }

        foreach ($remitos as $remito) {

            $etiqueta = 'El remito N° '.$remito->num;

            if ($remito->type !== 'delivery') {
                throw new InvalidArgumentException($etiqueta.' es de muestra: no se factura');
            }

            if (!is_null($remito->annulled_at)) {
                throw new InvalidArgumentException($etiqueta.' está anulado');
            }

            $factura = self::factura_viva_de_remito($remito);

            if (!is_null($factura)) {
                throw new InvalidArgumentException($etiqueta.' ya está en la factura de remitos N° '.self::numero($factura));
            }

            $venta = $ventas->firstWhere('id', $remito->sale_id);

            if (is_null($venta) || (int) $venta->user_id !== (int) $owner_id) {
                throw new InvalidArgumentException('La venta del remito N° '.$remito->num.' ya no existe o no está disponible para tu usuario');
            }

            if ((int) $venta->client_id !== $client_id) {
                throw new InvalidArgumentException($etiqueta.' es de otro cliente');
            }

            $venta_etiqueta = 'La venta N° '.self::numero($venta);

            if (FacturaDeVentaHelper::facturas_autorizadas($venta->id)->exists()) {
                throw new InvalidArgumentException($venta_etiqueta.' ya tiene factura propia: sus remitos no se facturan aparte');
            }

            if (FacturaDeVentaHelper::intento_incierto($venta->id)) {
                throw new InvalidArgumentException($venta_etiqueta.' tiene una emisión pendiente de verificar en ARCA. Consultá ese comprobante antes de facturar sus remitos');
            }

            if (!is_null($venta->consolidacion_facturacion_id)) {

                $consolidacion = Sale::find($venta->consolidacion_facturacion_id);

                if (!is_null($consolidacion)) {
                    throw new InvalidArgumentException($venta_etiqueta.' ya está incluida en la consolidación N° '.self::numero($consolidacion));
                }
            }
        }

        try {
            ConsolidarFacturacionHelper::validar_moneda($ventas);
        } catch (\Exception $e) {
            throw new InvalidArgumentException($e->getMessage());
        }
    }

    /**
     * Arma todo lo que se factura: renglones agrupados, servicios, total, avisos y marcas.
     *
     * @param \Illuminate\Database\Eloquent\Collection $remitos
     * @param \Illuminate\Database\Eloquent\Collection $ventas
     * @return array  ['items' => [['item', 'article']], 'servicios', 'ventas_con_servicios', 'remito_con_servicios',
     *                'asignado', 'total', 'avisos', 'observaciones'].
     *
     * @throws \InvalidArgumentException  Si no queda nada para facturar.
     */
    protected static function armar($remitos, $ventas)
    {
        $items = [];
        $asignado = [];
        $avisos = [];
        $ventas_con_servicios = [];
        $remito_con_servicios = [];
        $servicios = [];
        $total_servicios = 0.0;

        foreach ($ventas as $venta) {

            $de_la_venta = $remitos->where('sale_id', $venta->id)->values();

            $calculo = self::calcular_venta($venta, $de_la_venta);

            $factor = ConsolidarFacturacionHelper::factores_de_recargo($venta)['articles'];

            foreach ($calculo['asignado'] as $renglon_id => $cantidad) {
                $asignado[$renglon_id] = $cantidad;
            }

            foreach ($calculo['por_clave'] as $clave => $cantidad) {

                if (isset($calculo['avisos'][$clave])) {
                    $avisos[] = $calculo['avisos'][$clave].' se factura '.self::texto_de_numero($cantidad);
                }

                if ($cantidad <= 0) {
                    continue;
                }

                list($item, $articulo) = self::renglon_de_clave($venta, $clave, $factor, $cantidad);

                // Un solo renglon por articulo, precio, descuento, alicuota y nombre (como la consolidacion agrupando).
                $clave_de_agrupacion = ConsolidarFacturacionHelper::clave_de_agrupacion($articulo, $item['price']);

                if (isset($items[$clave_de_agrupacion])) {
                    $items[$clave_de_agrupacion]['item']['amount'] += $item['amount'];
                    $items[$clave_de_agrupacion]['item']['ganancia'] += $item['ganancia'];
                } else {
                    $items[$clave_de_agrupacion] = ['item' => $item, 'article' => $articulo];
                }
            }

            if ($calculo['lleva_servicios']) {
                $ventas_con_servicios[] = $venta;
                $remito_con_servicios[$de_la_venta->first()->id] = true;
                $total_servicios += self::total_de_servicios($venta);

                foreach ($venta->services as $servicio) {
                    $servicios[] = [
                        'service_id' => $servicio->id,
                        'name'       => $servicio->name,
                        'amount'     => (float) ($servicio->pivot->amount ?? 1),
                        'price'      => round((float) $servicio->pivot->price * ConsolidarFacturacionHelper::factores_de_recargo($venta)['services'], 2),
                    ];
                }
            }
        }

        $total = $total_servicios;

        foreach ($items as $armado_item) {
            $item = $armado_item['item'];
            $total += $item['amount'] * $item['price'] * (1 - $item['discount'] / 100);
        }

        $total = round($total, 2);

        if (empty($items) && $total <= 0) {
            throw new InvalidArgumentException('En los remitos elegidos no queda nada para facturar (lo entregado ya se facturó o se devolvió)');
        }

        $numeros_de_remitos = $remitos->pluck('num')->implode(', ');
        $numeros_de_ventas = $ventas->map(function ($venta) {
            return self::numero($venta);
        })->implode(', ');

        return [
            'items'                => array_values($items),
            'servicios'            => $servicios,
            'ventas_con_servicios' => $ventas_con_servicios,
            'remito_con_servicios' => $remito_con_servicios,
            'asignado'             => $asignado,
            'total'                => $total,
            'avisos'               => $avisos,
            'observaciones'        => 'Factura de remitos N° '.$numeros_de_remitos.' (ventas N° '.$numeros_de_ventas.')',
        ];
    }

    /**
     * Reparte lo facturable de UNA venta entre los remitos elegidos de esa venta (en orden de numero).
     *
     * @param \App\Models\Sale $venta
     * @param \Illuminate\Support\Collection $remitos  Remitos de esa venta con sus renglones.
     * @return array  ['asignado' => [renglon_id => cantidad], 'por_clave' => [clave => cantidad],
     *                'avisos' => [clave => texto], 'precios' => [clave => precio efectivo unitario],
     *                'lleva_servicios' => bool].
     */
    protected static function calcular_venta($venta, $remitos)
    {
        $info = [];

        foreach (DeliveryNotePendingHelper::items_de_venta($venta->id) as $fila) {
            $info[DeliveryNotePendingHelper::key($fila['article_id'], $fila['article_variant_id'])] = $fila;
        }

        // Lo ya facturado con facturas vivas, por articulo y variante.
        $ya_facturado = [];

        foreach (DB::table('delivery_note_items as i')
            ->join('delivery_notes as n', 'n.id', '=', 'i.delivery_note_id')
            ->join('sales as s', 's.id', '=', 'n.invoice_sale_id')
            ->whereNull('s.deleted_at')
            ->where('n.sale_id', $venta->id)
            ->whereNull('i.service_id') // los renglones de servicio no cuentan como articulo facturado
            ->get(['i.article_id', 'i.article_variant_id', 'i.invoiced_amount']) as $fila) {

            $clave = DeliveryNotePendingHelper::key($fila->article_id, $fila->article_variant_id);
            $ya_facturado[$clave] = (isset($ya_facturado[$clave]) ? $ya_facturado[$clave] : 0.0) + (float) $fila->invoiced_amount;
        }

        // Lo devuelto sale de lo que REGISTRA la devolucion en la venta (renglones de sus notas de credito),
        // no del libro de stock: una NC sin "Regresar al stock" o de un articulo sin stock tambien cuenta.
        $devuelto = self::devuelto_por_clave($venta->id);

        // Facturable = max(min(remitido vigente, pedido - devuelto) - ya facturado, 0).
        $restante = [];

        foreach ($info as $clave => $fila) {
            $tope = min((float) $fila['delivered'], (float) $fila['ordered'] - (isset($devuelto[$clave]) ? $devuelto[$clave] : 0.0));
            $restante[$clave] = max(round($tope - (isset($ya_facturado[$clave]) ? $ya_facturado[$clave] : 0.0), 2), 0.0);
        }

        $asignado = [];
        $por_clave = [];

        foreach ($remitos as $remito) {

            foreach ($remito->items as $renglon) {

                // Renglon de servicio (soporte-t251-m88): no reparte articulos, queda con cantidad facturada 0.
                if (!is_null($renglon->service_id)) {
                    continue;
                }

                $clave = DeliveryNotePendingHelper::key($renglon->article_id, $renglon->article_variant_id);

                $queda = isset($restante[$clave]) ? $restante[$clave] : 0.0;
                $cubierto = round(min((float) $renglon->amount, $queda), 2);

                $restante[$clave] = round($queda - $cubierto, 2);
                $asignado[$renglon->id] = $cubierto;
                $por_clave[$clave] = (isset($por_clave[$clave]) ? $por_clave[$clave] : 0.0) + $cubierto;
            }
        }

        // Avisos de devoluciones y precio efectivo por clave.
        $avisos = [];
        $precios = [];
        $factor = ConsolidarFacturacionHelper::factores_de_recargo($venta)['articles'];

        foreach ($por_clave as $clave => $cantidad) {

            if (!empty($devuelto[$clave])) {
                $nombre = !empty($info[$clave]['article_name']) ? $info[$clave]['article_name'] : 'N° '.$info[$clave]['article_id'];
                $avisos[$clave] = 'Del artículo '.$nombre.' se devolvieron '.self::texto_de_numero($devuelto[$clave]).':';
            }

            if ($cantidad > 0) {
                list($item) = self::renglon_de_clave($venta, $clave, $factor, $cantidad);
                $precios[$clave] = $item['price'] * (1 - $item['discount'] / 100);
            }
        }

        // Servicios: una sola vez, en la primera factura viva que lleve un remito de esta venta.
        $lleva_servicios = false;

        if ($venta->services->count() > 0 && $remitos->count() > 0) {

            $ya_salieron = DB::table('delivery_notes as n')
                ->join('sales as s', 's.id', '=', 'n.invoice_sale_id')
                ->whereNull('s.deleted_at')
                ->where('n.sale_id', $venta->id)
                ->where('n.invoiced_services', 1)
                ->exists();

            $lleva_servicios = !$ya_salieron;
        }

        return [
            'asignado'        => $asignado,
            'por_clave'       => $por_clave,
            'avisos'          => $avisos,
            'precios'         => $precios,
            'lleva_servicios' => $lleva_servicios,
        ];
    }

    /**
     * Unidades devueltas de una venta por (articulo, variante), segun los renglones de sus notas de
     * credito (`article_current_acount`): es lo que registra la devolucion, haya o no vuelto stock y
     * se hayan o no actualizado las unidades devueltas de la venta.
     *
     * @param int $sale_id
     * @return array  [clave `articulo|variante` => unidades devueltas].
     */
    protected static function devuelto_por_clave($sale_id)
    {
        $con_variante = Schema::hasColumn('article_current_acount', 'article_variant_id');

        $consulta = DB::table('article_current_acount as p')
            ->join('current_acounts as c', 'c.id', '=', 'p.current_acount_id')
            ->where('c.sale_id', $sale_id)
            ->where('c.status', 'nota_credito')
            ->whereNotNull('c.haber');

        $devuelto = [];

        $columnas = ['p.article_id', 'p.amount'];

        if ($con_variante) {
            $columnas[] = 'p.article_variant_id';
        }

        foreach ($consulta->get($columnas) as $fila) {

            $clave = DeliveryNotePendingHelper::key($fila->article_id, $con_variante ? $fila->article_variant_id : null);

            $devuelto[$clave] = (isset($devuelto[$clave]) ? $devuelto[$clave] : 0.0) + (float) $fila->amount;
        }

        return $devuelto;
    }

    /**
     * Renglon de factura de un (articulo, variante) de una venta para una cantidad dada.
     *
     * Una fila de la venta (o varias identicas en precio, descuento, nombre y alicuota) usa el precio de
     * la fila con el recargo de la venta. Varias filas distintas dan el precio efectivo promedio
     * ponderado por cantidad (lineal: facturar todo lo entregado suma exactamente lo de la venta), a 12
     * decimales y sin descuento propio.
     *
     * @param \App\Models\Sale $venta
     * @param string $clave  Clave `articulo|variante`.
     * @param float $factor  Factor de ajustes de la venta para articulos.
     * @param float $cantidad  Cantidad a facturar.
     * @return array  [item para el attach, articulo con pivot para la clave de agrupacion].
     */
    protected static function renglon_de_clave($venta, $clave, $factor, $cantidad)
    {
        $filas = [];

        foreach ($venta->articles as $articulo) {
            if (DeliveryNotePendingHelper::key($articulo->id, $articulo->pivot->article_variant_id) === $clave) {
                $filas[] = $articulo;
            }
        }

        $primera = $filas[0];

        $parejas = true;
        $pedido = 0.0;
        $importe = 0.0;
        $ganancia = 0.0;

        foreach ($filas as $fila) {

            $pedido += (float) $fila->pivot->amount;
            $importe += (float) $fila->pivot->amount * (float) $fila->pivot->price * (1 - (float) ($fila->pivot->discount ?? 0) / 100);
            $ganancia += (float) $fila->pivot->ganancia;

            if ((float) $fila->pivot->price !== (float) $primera->pivot->price
                || (float) ($fila->pivot->discount ?? 0) !== (float) ($primera->pivot->discount ?? 0)
                || trim((string) $fila->pivot->name) !== trim((string) $primera->pivot->name)
                || trim((string) $fila->pivot->iva_percentage) !== trim((string) $primera->pivot->iva_percentage)) {
                $parejas = false;
            }
        }

        $item = ConsolidarFacturacionHelper::item_desde_pivot($primera->id, $primera->pivot, $factor);

        $articulo_de_clave = $primera;

        if (!$parejas && $pedido > 0) {

            $item['price'] = round($importe / $pedido * $factor, 12);
            $item['discount'] = 0.0;
            $item['price_sin_iva'] = null;

            // La clave de agrupacion lee el descuento del pivot: se la lleva a 0 en una copia.
            $articulo_de_clave = clone $primera;
            $pivot = clone $primera->pivot;
            $pivot->discount = 0;
            $articulo_de_clave->setRelation('pivot', $pivot);
        }

        $item['amount'] = (float) $cantidad;
        $item['ganancia'] = $pedido > 0 ? round($ganancia * $cantidad / $pedido, 2) : 0.0;
        // Nada de lo devuelto, entregado o chequeado de la venta original viaja a la factura.
        $item['returned_amount'] = 0.0;
        $item['delivered_amount'] = null;
        $item['checked_amount'] = null;

        return [$item, $articulo_de_clave];
    }

    /**
     * Total de los servicios de una venta con los ajustes de la venta.
     *
     * @param \App\Models\Sale $venta
     * @return float
     */
    protected static function total_de_servicios($venta)
    {
        $factor = ConsolidarFacturacionHelper::factores_de_recargo($venta)['services'];

        $total = 0.0;

        foreach ($venta->services as $servicio) {
            $total += round((float) $servicio->pivot->price * $factor, 12) * (float) ($servicio->pivot->amount ?? 1) * (1 - (float) ($servicio->pivot->discount ?? 0) / 100);
        }

        return $total;
    }

    /**
     * Numero con el que se nombra una venta (su `num`, o su id si no tiene).
     *
     * @param \App\Models\Sale $venta
     * @return int
     */
    protected static function numero($venta)
    {
        return !is_null($venta->num) ? $venta->num : $venta->id;
    }

    /**
     * Texto de una cantidad sin ceros de mas ("2", "2,5").
     *
     * @param float $valor
     * @return string
     */
    protected static function texto_de_numero($valor)
    {
        return str_replace('.', ',', rtrim(rtrim(number_format((float) $valor, 2, '.', ''), '0'), '.'));
    }
}

/**
 * La factura de remitos quedo creada (contenedora y remitos marcados) pero el pedido a ARCA fallo: se
 * reintenta desde Ventas -> Ver consolidadas. La API lo informa con `factura_creada = true`.
 */
class FacturaDeRemitosCreadaConErrorException extends \RuntimeException
{
    /**
     * Id de la venta contenedora ya creada.
     *
     * @var int
     */
    public $contenedora_id;

    /**
     * @param string $mensaje  Motivo del error de ARCA.
     * @param int $contenedora_id
     * @param \Throwable|null $anterior
     */
    public function __construct($mensaje, $contenedora_id, $anterior = null)
    {
        parent::__construct($mensaje, 0, $anterior);

        $this->contenedora_id = $contenedora_id;
    }
}
