<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\AssignedClientsScopeHelper;
use App\Http\Controllers\Helpers\ClientWhatsappNumberHelper;
use Illuminate\Http\Request;

/**
 * Números extra de WhatsApp de un cliente (misión whatsapp-numeros-del-cliente). La lógica vive en
 * `ClientWhatsappNumberHelper`; el controlador sólo traduce request y respuesta.
 *
 * (Extiende `Controller`: `CommonLaravel\__base_controller` es sólo la plantilla de copiar y pegar.)
 */
class ClientWhatsappNumberController extends Controller
{
    /**
     * Lista todos los números extra del cliente, el más reciente primero.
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

        $client = ClientWhatsappNumberHelper::find_client_of_owner($client_id, $this->userId());

        if (is_null($client)) {
            return $this->not_found();
        }

        return response()->json(['models' => ClientWhatsappNumberHelper::list_for_client($client)], 200);
    }

    /**
     * Registra el uso de un número: 201 si lo crea, 200 si ya existía o si es el principal del cliente.
     *
     * @param \Illuminate\Http\Request $request Body {phone}.
     * @param int|string $client_id Cliente de la URL.
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request, $client_id)
    {
        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo consulta; no suma números de WhatsApp.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }

        $client = ClientWhatsappNumberHelper::find_client_of_owner($client_id, $this->userId());

        if (is_null($client)) {
            return $this->not_found();
        }

        $result = ClientWhatsappNumberHelper::register_use(
            $client,
            $request->input('phone'),
            $this->userId(),
            $this->userId(false)
        );

        if ($result['result'] === 'invalid') {
            return response()->json(['message' => 'El número no es válido para WhatsApp.'], 422);
        }

        if ($result['result'] === 'main_phone') {
            return response()->json(['model' => null, 'is_main_phone' => true], 200);
        }

        $status = $result['result'] === 'created' ? 201 : 200;

        return response()->json(['model' => $this->fullModel('ClientWhatsappNumber', $result['model']->id)], $status);
    }

    /**
     * Respuesta única para cliente inexistente, borrado, de otro comercio o con id raro.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function not_found()
    {
        return response()->json(['message' => 'No encontrado.'], 404);
    }
}
