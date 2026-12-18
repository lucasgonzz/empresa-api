<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\Helpers\providerOrder\FacturaDeCompraHelper;
use App\Http\Controllers\Helpers\providerOrder\TenenciaDeLaCompraHelper;
use App\Models\ProviderOrderAfipTicket;
use Illuminate\Http\Request;
use Carbon\Carbon;

class ProviderOrderAfipTicketController extends Controller
{

    public function index() {
        $models = ProviderOrderAfipTicket::where('user_id', $this->userId())
                            ->orderBy('created_at', 'DESC')
                            ->withAll()
                            ->get();
        return response()->json(['models' => $models], 200);
    }

    /**
     * 🔴 Tenencia (misión tenencia-compra-hermanos, 17/10/2026): la factura que llega por id en la
     * ruta tiene que ser del dueño de la sesión (un empleado cuenta como su dueño). Devuelve la
     * factura, o null si es de otro comercio, no existe o no es un id: el llamador contesta
     * `no_encontrada()` SIN tocar nada.
     *
     * @param  mixed  $id
     * @return ProviderOrderAfipTicket|null
     */
    protected function factura_del_dueno($id) {
        return TenenciaDeLaCompraHelper::hijo(ProviderOrderAfipTicket::class, $id, $this->userId());
    }

    protected function no_encontrada() {
        return TenenciaDeLaCompraHelper::no_encontrado('La factura');
    }

    public function store(Request $request) {

        // La compra a la que se cuelga tiene que ser del dueño: si no, se le recalculaba el total y
        // la cuenta del proveedor a otro comercio.
        if (TenenciaDeLaCompraHelper::compra_ajena_en_cuerpo($request->model_id, $this->userId())) {
            return TenenciaDeLaCompraHelper::no_encontrado('La compra');
        }

        $issued_at = $request->issued_at;
        if ($issued_at == '') {
            $issued_at = Carbon::now();
        }

        /*
         * Misión `compras-factura-manual-alicuotas` (17/9/2026), dos cambios en este array:
         *
         * 1. `total` NO se toma del request. Lo calcula el servidor, abajo, en
         *    `FacturaDeCompraHelper::guardar_totales()` — el porqué está escrito ahí.
         * 2. `retencion_iibb`, `retencion_iva` y `retencion_ganancias` se fueron. Una factura de
         *    COMPRA no trae retenciones: quien retiene es tu cliente cuando te paga, no el
         *    proveedor cuando te factura, así que ese dato se carga al registrar un cobro en la
         *    cuenta corriente del cliente. Las columnas siguen en la tabla, sin borrar, hasta que
         *    se migre lo que ya está cargado.
         */
        $model = ProviderOrderAfipTicket::create([
            // 'num'                   => $this->num('provider_order_afip_tickets'),
            'code'                  => $request->code,
            'issued_at'             => $issued_at,
            // 'total_iva'             => $request->total_iva,
            'percepcion_iibb'       => $request->percepcion_iibb,
            'percepcion_iva'        => $request->percepcion_iva,
            'provider_order_id'     => $request->model_id,
            'temporal_id'           => $this->getTemporalId($request),
            'user_id'               => $this->userId(),
        ]);

        $this->updateRelationsCreated('provider_order_afip_ticket', $model->id, $request->childrens);

        if (!is_null($request->model_id)) {
            $this->sendAddModelNotification('provider_order', $request->model_id);
        }

        FacturaDeCompraHelper::guardar_totales($model);

        FacturaDeCompraHelper::recalcular_compra($model->provider_order_id);

        return response()->json(['model' => $this->fullModel('ProviderOrderAfipTicket', $model->id)], 201);
    }

    public function show($id) {

        $model = $this->factura_del_dueno($id);

        if (is_null($model)) {
            return $this->no_encontrada();
        }

        return response()->json(['model' => $this->fullModel('ProviderOrderAfipTicket', $model->id)], 200);
    }

    public function update(Request $request, $id) {
        $model = $this->factura_del_dueno($id);

        if (is_null($model)) {
            return $this->no_encontrada();
        }

        /*
         * A qué compra queda la factura (misión soporte-t243-m79). Una factura ya vinculada conserva
         * su compra: el `model_id` del formulario es contexto de pantalla y puede ser el de otra
         * compra abierta antes. Mover la factura a la compra de otro comercio sigue dando 404, y a
         * otra compra propia, 422. Las dos salidas ocurren ANTES de escribir nada.
         */
        $resolucion = FacturaDeCompraHelper::resolve_update_provider_order(
            $model, $request->model_id, $request->provider_order_id, $this->userId()
        );

        if ($resolucion['status'] === 'foreign') {
            return TenenciaDeLaCompraHelper::no_encontrado('La compra');
        }

        if ($resolucion['status'] === 'conflict') {
            return response()->json(['message' => $resolucion['message']], 422);
        }

        /*
         * Las dos cosas que hay que mirar ANTES de pisar nada:
         *
         * 1. Cuánto vale el comprobante sin sus percepciones. Es la base que `guardar_totales()`
         *    conserva cuando la factura no tiene desglose de IVA (la de un Monotributista, una
         *    Factura C) y su total, por lo tanto, no es derivable. Una vez pisadas las percepciones
         *    con las del request, el total guardado y las del modelo ya no corresponden entre sí y
         *    la resta daría cualquier cosa.
         * 2. A qué compra colgaba. El formulario puede mover la factura de una compra a otra, y ahí
         *    hay DOS compras para recalcular: la que la recibe y la que la pierde — que si no, se
         *    queda con un total que incluye una factura que ya no le cuelga.
         */
        $total_base = FacturaDeCompraHelper::total_base_sin_percepciones($model);

        $provider_order_id_anterior = $model->provider_order_id;

        $model->code                  = $request->code;
        $model->issued_at             = $request->issued_at;
        // $model->total_iva             = $request->total_iva;

        $model->percepcion_iibb       = $request->percepcion_iibb;
        $model->percepcion_iva        = $request->percepcion_iva;
        /*
         * `total` no se asigna: lo calcula el servidor en `guardar_totales()`. Y las retenciones
         * salieron de la factura de compra — el porqué de las dos cosas está en store().
         */
        $model->provider_order_id     = $resolucion['provider_order_id'];
        $model->save();
        $this->sendAddModelNotification('provider_order_afip_ticket', $model->id);

        FacturaDeCompraHelper::guardar_totales($model, $total_base);

        FacturaDeCompraHelper::recalcular_compra($model->provider_order_id);

        if ($provider_order_id_anterior != $model->provider_order_id) {
            FacturaDeCompraHelper::recalcular_compra($provider_order_id_anterior);
        }

        return response()->json(['model' => $this->fullModel('ProviderOrderAfipTicket', $model->id)], 200);
    }

    public function destroy($id) {
        $model = $this->factura_del_dueno($id);

        if (is_null($model)) {
            return $this->no_encontrada();
        }

        /*
         * Se guarda ANTES del delete: el recálculo tiene que correr sobre la compra ya sin esta
         * factura, y después de borrar la fila no hay de dónde volver a leer a qué compra colgaba.
         */
        $provider_order_id = $model->provider_order_id;

        /*
         * Con sus alícuotas (misión factura-compra-tres-defectos, 9/10/2026): un `$model->delete()`
         * suelto dejaba el desglose de IVA colgando de una factura que ya no existía. El único
         * lugar que borra facturas de compra es FacturaDeCompraHelper::borrar_facturas().
         */
        FacturaDeCompraHelper::borrar_facturas([$model->id]);
        ImageController::deleteModelImages($model);
        $this->sendDeleteModelNotification('provider_order_afip_ticket', $model->id);

        FacturaDeCompraHelper::recalcular_compra($provider_order_id);

        return response(null);
    }

}
