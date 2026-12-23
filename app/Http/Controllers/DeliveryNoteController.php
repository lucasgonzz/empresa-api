<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\remitos\DeliveryNoteHelper;
use App\Http\Controllers\Helpers\remitos\DeliveryNoteInvoiceHelper;
use App\Http\Controllers\Helpers\remitos\DeliveryNotePendingHelper;
use App\Http\Controllers\Pdf\DeliveryNotePdf;
use App\Models\DeliveryNote;
use App\Models\Sale;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Endpoints de "Remitos y entregas" (mision remitos-entregas, a3a). Todos van bajo `auth:sanctum` +
 * `check_extencion_empresa:remitos_entregas` (el PDF, en `routes/web.php`, bajo `descarga.comercio`).
 * La logica vive en `App\Http\Controllers\Helpers\remitos\*`; el controlador solo traduce el pedido
 * y las respuestas.
 */
class DeliveryNoteController extends Controller
{
    /** Permiso que habilita emitir remitos de muestra. */
    const PERMISO_MUESTRAS = 'remitos.muestras';

    /**
     * Listado paginado de remitos del dueño, los mas nuevos primero.
     *
     * @param \Illuminate\Http\Request $request  from, until, type, client_id, sale_id, per_page.
     * @return \Illuminate\Http\JsonResponse  ['models' => paginado].
     */
    public function index(Request $request)
    {
        return response()->json(['models' => DeliveryNoteHelper::listar($request->all(), $this->userId())], 200);
    }

    /**
     * Ventas por remitos que todavia tienen algo por remitir.
     *
     * @return \Illuminate\Http\JsonResponse  ['models' => ventas con su pendiente].
     */
    public function pending_sales()
    {
        // Con la opcion del dueño prendida las ventas suman sus servicios pendientes; apagada, la salida es la de siempre.
        return response()->json(['models' => DeliveryNotePendingHelper::ventas_pendientes($this->userId(), DeliveryNotePendingHelper::remite_servicios($this->userId()))], 200);
    }

    /**
     * Pedido, remitido y pendiente de una venta, y los remitos que ya tiene.
     *
     * @param int $sale_id
     * @return \Illuminate\Http\JsonResponse  ['sale_id', 'items', 'delivery_notes'] y 'services' (sólo con la opcion de servicios prendida).
     */
    public function sale($sale_id)
    {
        $venta = Sale::where('id', $sale_id)->where('user_id', $this->userId())->first(['id', 'uses_delivery_notes']);

        if (is_null($venta)) {
            return response()->json(['message' => 'La venta no existe o ya fue eliminada.'], 404);
        }

        $remitos = DeliveryNote::where('sale_id', $venta->id)->where('user_id', $this->userId())->withAll()->orderBy('num')->get();

        $respuesta = [
            'sale_id'             => (int) $venta->id,
            'uses_delivery_notes' => (int) $venta->uses_delivery_notes,
            'items'               => DeliveryNotePendingHelper::items_de_venta($venta->id),
            'delivery_notes'      => $remitos,
        ];

        // Servicios de la venta: sólo con la opcion del dueño prendida (apagada, la respuesta no trae la clave).
        if (DeliveryNotePendingHelper::remite_servicios($this->userId())) {
            $respuesta['services'] = DeliveryNotePendingHelper::servicios_de_venta($venta->id);
        }

        return response()->json($respuesta, 200);
    }

    /**
     * Emite un remito de entrega o de muestra: 201 con el remito nuevo; 200 con el mismo remito si
     * el `client_token` ya se habia usado; 403 si una muestra no tiene el permiso; 422 con `message`
     * si algo impide emitirlo.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse  ['model' => remito completo].
     */
    public function store(Request $request)
    {
        if ($request->type === 'sample' && !$this->tiene_permiso(self::PERMISO_MUESTRAS)) {
            return response()->json(['message' => 'No tenés permiso para emitir remitos de muestra'], 403);
        }

        try {
            list($remito, $creado) = DeliveryNoteHelper::emitir($request->all(), $this->userId(), $this);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['model' => $this->fullModel('DeliveryNote', $remito->id)], $creado ? 201 : 200);
    }

    /**
     * Clientes con remitos facturables y, por cliente, sus remitos con el importe estimado.
     *
     * @return \Illuminate\Http\JsonResponse  ['models' => clientes con sus remitos].
     */
    public function invoiceable()
    {
        if (!$this->puede_facturar()) {
            return $this->sin_permiso_de_facturar();
        }

        return response()->json(['models' => DeliveryNoteInvoiceHelper::facturables($this->userId())], 200);
    }

    /**
     * Vista previa de la factura de remitos (no graba nada).
     *
     * @param \Illuminate\Http\Request $request  client_id y delivery_note_ids.
     * @return \Illuminate\Http\JsonResponse  Renglones, servicios, total y avisos; 404 si un remito no es del dueño; 422 con `message`.
     */
    public function invoice_preview(Request $request)
    {
        if (!$this->puede_facturar()) {
            return $this->sin_permiso_de_facturar();
        }

        try {
            return response()->json(DeliveryNoteInvoiceHelper::vista_previa((int) $request->client_id, (array) $request->delivery_note_ids, $this->userId(), $request->afip_tipo_comprobante_id), 200);
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'No encontramos alguno de los remitos'], 404);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Factura los remitos elegidos en una sola factura electronica (venta contenedora): 201 con la
     * contenedora y su comprobante; 404 si un remito no es del dueño; 422 con `message` si algo lo
     * impide (nada se graba) o si ARCA falla despues de crear la contenedora (queda creada).
     *
     * @param \Illuminate\Http\Request $request  client_id, delivery_note_ids, afip_information_id, afip_tipo_comprobante_id, afip_fecha_emision, forma_de_pago.
     * @return \Illuminate\Http\JsonResponse  ['model' => venta contenedora].
     */
    public function invoice(Request $request)
    {
        if (!$this->puede_facturar()) {
            return $this->sin_permiso_de_facturar();
        }

        try {
            $contenedora = DeliveryNoteInvoiceHelper::facturar(
                (int) $request->client_id,
                (array) $request->delivery_note_ids,
                [
                    'afip_information_id'      => $request->afip_information_id,
                    'afip_tipo_comprobante_id' => $request->afip_tipo_comprobante_id,
                    'afip_fecha_emision'       => $request->afip_fecha_emision,
                    'forma_de_pago'            => $request->forma_de_pago,
                ],
                $this->userId()
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'No encontramos alguno de los remitos'], 404);
        } catch (\App\Http\Controllers\Helpers\remitos\FacturaDeRemitosCreadaConErrorException $e) {
            // La contenedora ya existe: se informa para que no se vuelva a emitir (se reintenta desde Ventas).
            return response()->json(['message' => $e->getMessage(), 'factura_creada' => true, 'sale_id' => $e->contenedora_id], 422);
        } catch (\Throwable $e) {
            $mensaje = $e instanceof \Illuminate\Validation\ValidationException
                ? ($e->errors()['facturacion'][0] ?? $e->errors()['message'][0] ?? $e->getMessage())
                : $e->getMessage();
            return response()->json(['message' => $mensaje], 422);
        }

        return response()->json(['model' => $this->fullModel('Sale', $contenedora->id)], 201);
    }

    /**
     * Un remito completo.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model' => remito].
     */
    public function show($id)
    {
        $remito = DeliveryNote::where('id', $id)->where('user_id', $this->userId())->first();

        if (is_null($remito)) {
            return response()->json(['message' => 'No encontramos el remito'], 404);
        }

        return response()->json(['model' => $this->fullModel('DeliveryNote', $remito->id)], 200);
    }

    /**
     * Anula un remito y devuelve la mercaderia al stock.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model' => remito anulado]; 404 si no es del dueño; 422 con `message` si ya estaba anulado.
     */
    public function annul($id)
    {
        try {
            $remito = DeliveryNoteHelper::anular($id, $this->userId());
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'No encontramos el remito'], 404);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['model' => $this->fullModel('DeliveryNote', $remito->id)], 200);
    }

    /**
     * PDF del remito. `?with_prices=0|1` pisa la eleccion guardada (para reimprimir con o sin precios).
     * El middleware `descarga.comercio` ya verifico que el remito es del comercio que lo baja.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return void  El PDF corta la ejecucion con `exit`.
     */
    public function pdf(Request $request, $id)
    {
        $remito = DeliveryNote::where('id', $id)->withAll()->first();

        if (is_null($remito)) {
            abort(404);
        }

        $con_precios = $request->has('with_prices')
            ? filter_var($request->with_prices, FILTER_VALIDATE_BOOLEAN)
            : (bool) $remito->with_prices;

        new DeliveryNotePdf($remito, $con_precios);
    }

    /**
     * ¿Puede facturar? Mismo permiso que facturar una venta (`FacturaDeVentaHelper::venta`): consultar
     * Ventas (`sale.index`) o usar Vender (`sale.store`). El dueño y el administrador pueden todo. El
     * alcance (sucursal, empleado, solo hoy) lo aplica el helper al leer las ventas.
     *
     * @return bool
     */
    protected function puede_facturar()
    {
        return $this->tiene_permiso('sale.index') || $this->tiene_permiso('sale.store');
    }

    /**
     * Respuesta de quien no puede facturar.
     *
     * @return \Illuminate\Http\JsonResponse  403 con `message`.
     */
    protected function sin_permiso_de_facturar()
    {
        return response()->json(['message' => 'No tenés permiso para facturar ventas desde tu usuario'], 403);
    }

    /**
     * ¿El usuario autenticado tiene el permiso? El dueño y el acceso de administrador pueden todo.
     *
     * @param string $slug
     * @return bool
     */
    protected function tiene_permiso($slug)
    {
        if ($this->is_admin()) {
            return true;
        }

        return $this->user(false)->permissions->contains('slug', $slug);
    }
}
