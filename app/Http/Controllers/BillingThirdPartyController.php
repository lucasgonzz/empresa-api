<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\AssignedClientsScopeHelper;
use App\Http\Controllers\Helpers\BillingThirdPartyHelper;
use Illuminate\Http\Request;

/**
 * Terceros de facturación de un cliente (misión facturar-a-terceros). La lógica vive en
 * `BillingThirdPartyHelper`; el controlador sólo traduce request y respuesta.
 *
 * (Extiende `Controller`: `CommonLaravel\__base_controller` es sólo la plantilla de copiar y pegar.)
 */
class BillingThirdPartyController extends Controller
{
    /**
     * Lista los terceros del cliente, el último usado primero.
     *
     * @param int|string $client_id Cliente de la URL.
     * @return \Illuminate\Http\JsonResponse 200 {models}, o 404 si no es un cliente del comercio.
     */
    public function index($client_id)
    {
        // Misión soporte-t241-m78: un cliente no asignado al empleado limitado responde 404, como uno inexistente.
        if (!AssignedClientsScopeHelper::can_see_client($client_id)) {
            return $this->not_found();
        }

        $client = BillingThirdPartyHelper::find_client_of_owner($client_id, $this->userId());

        if (is_null($client)) {
            return $this->not_found();
        }

        return response()->json(['models' => BillingThirdPartyHelper::list_for_client($client)], 200);
    }

    /**
     * Da de alta un tercero del cliente.
     *
     * @param \Illuminate\Http\Request $request Body {doc_type, doc_number, name, iva_condition_id, address?, email?}.
     * @param int|string $client_id Cliente de la URL.
     * @return \Illuminate\Http\JsonResponse 201 {model}, 422 {message} o 404.
     */
    public function store(Request $request, $client_id)
    {
        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo consulta; no da de alta terceros de facturación.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }

        $client = BillingThirdPartyHelper::find_client_of_owner($client_id, $this->userId());

        if (is_null($client)) {
            return $this->not_found();
        }

        $datos = BillingThirdPartyHelper::normalize($request->all());
        $error = BillingThirdPartyHelper::validate($datos, $client->id);

        if (!is_null($error)) {
            return response()->json(['message' => $error], 422);
        }

        $model = BillingThirdPartyHelper::create($client, $datos, $this->userId(false));

        return response()->json(['model' => $this->fullModel('BillingThirdParty', $model->id)], 201);
    }

    /**
     * Edita un tercero. Las facturas ya emitidas no cambian (tienen su propia foto del receptor).
     *
     * @param \Illuminate\Http\Request $request Mismo cuerpo que el alta.
     * @param int|string $id Tercero de la URL.
     * @return \Illuminate\Http\JsonResponse 200 {model}, 422 {message} o 404.
     */
    public function update(Request $request, $id)
    {
        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo consulta; no edita terceros de facturación.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }

        $third_party = BillingThirdPartyHelper::find_of_owner($id, $this->userId());

        if (is_null($third_party)) {
            return $this->not_found();
        }

        $datos = BillingThirdPartyHelper::normalize($request->all());
        $error = BillingThirdPartyHelper::validate($datos, $third_party->client_id, $third_party->id);

        if (!is_null($error)) {
            return response()->json(['message' => $error], 422);
        }

        BillingThirdPartyHelper::update($third_party, $datos);

        return response()->json(['model' => $this->fullModel('BillingThirdParty', $third_party->id)], 200);
    }

    /**
     * Borra (lógico) un tercero.
     *
     * @param int|string $id Tercero de la URL.
     * @return \Illuminate\Http\JsonResponse 200 {deleted: true} o 404.
     */
    public function destroy($id)
    {
        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo consulta; no da de baja terceros de facturación.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }

        $third_party = BillingThirdPartyHelper::find_of_owner($id, $this->userId());

        if (is_null($third_party)) {
            return $this->not_found();
        }

        BillingThirdPartyHelper::delete($third_party);

        return response()->json(['deleted' => true], 200);
    }

    /**
     * Respuesta única para cliente o tercero inexistente, borrado, de otro comercio o con id raro.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function not_found()
    {
        return response()->json(['message' => 'No encontrado.'], 404);
    }
}
