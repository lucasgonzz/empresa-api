<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\WhatsappAgentLearningHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Pantalla «Aprendizajes» del agente de WhatsApp (misión aprendizajes-agente-wpp): las reglas que el agente
 * aprendió de las correcciones del equipo y las acciones del dueño sobre ellas (aceptar, editar, rechazar,
 * desactivar, reintentar, resolver un aviso de dato).
 *
 * Controlador fino: la lógica vive en `WhatsappAgentLearningHelper`. SÓLO EL DUEÑO: igual que toda la
 * configuración del agente (`WhatsappBotController::get_config`), un empleado recibe 403 `solo_dueno`. Lo que es
 * de otro negocio responde 404 como si no existiera.
 */
class WhatsappAgentLearningController extends Controller
{
    /**
     * Lista todo lo de la pantalla: propuestas, activas, inactivas, avisos de datos, correcciones sin procesar e
     * historial, más el tope y los contadores.
     *
     * @return JsonResponse
     */
    public function index(): JsonResponse
    {
        if (! $this->acting_user_is_owner()) {
            return $this->only_owner_response();
        }

        // API nueva sin migrar: 404 como el resto de lo que no existe (la SPA lo muestra como «no disponible»).
        if (! WhatsappAgentLearningHelper::learning_available()) {
            return $this->not_available_response();
        }

        return response()->json(WhatsappAgentLearningHelper::overview($this->owner_id()), 200);
    }

    /**
     * Edita el texto de una regla.
     *
     * @param  Request  $request  Espera `text`.
     * @param  int  $id  Id de la regla.
     * @return JsonResponse
     */
    public function update_rule(Request $request, $id): JsonResponse
    {
        if (! $this->acting_user_is_owner()) {
            return $this->only_owner_response();
        }

        // API nueva sin migrar: 404 como el resto de lo que no existe (la SPA lo muestra como «no disponible»).
        if (! WhatsappAgentLearningHelper::learning_available()) {
            return $this->not_available_response();
        }

        $result = WhatsappAgentLearningHelper::update_rule_text($this->owner_id(), $id, $request->input('text'), $this->acting_user_id());

        return $this->rule_response($result);
    }

    /**
     * Cambia el estado de una regla (aceptar, rechazar, desactivar, reactivar).
     *
     * @param  Request  $request  Espera `status`: activa | rechazada | desactivada.
     * @param  int  $id  Id de la regla.
     * @return JsonResponse
     */
    public function set_rule_status(Request $request, $id): JsonResponse
    {
        if (! $this->acting_user_is_owner()) {
            return $this->only_owner_response();
        }

        // API nueva sin migrar: 404 como el resto de lo que no existe (la SPA lo muestra como «no disponible»).
        if (! WhatsappAgentLearningHelper::learning_available()) {
            return $this->not_available_response();
        }

        $result = WhatsappAgentLearningHelper::set_rule_status($this->owner_id(), $id, $request->input('status'), $this->acting_user_id());

        return $this->rule_response($result);
    }

    /**
     * Reintenta destilar una corrección que falló. Responde 202: la destilación corre aparte.
     *
     * @param  int  $id  Id de la corrección.
     * @return JsonResponse
     */
    public function retry_correction($id): JsonResponse
    {
        if (! $this->acting_user_is_owner()) {
            return $this->only_owner_response();
        }

        // API nueva sin migrar: 404 como el resto de lo que no existe (la SPA lo muestra como «no disponible»).
        if (! WhatsappAgentLearningHelper::learning_available()) {
            return $this->not_available_response();
        }

        $result = WhatsappAgentLearningHelper::retry_correction($this->owner_id(), $id);

        return $this->correction_response($result, 202);
    }

    /**
     * Da por resuelto un aviso de dato.
     *
     * @param  int  $id  Id de la corrección.
     * @return JsonResponse
     */
    public function resolve_notice($id): JsonResponse
    {
        if (! $this->acting_user_is_owner()) {
            return $this->only_owner_response();
        }

        // API nueva sin migrar: 404 como el resto de lo que no existe (la SPA lo muestra como «no disponible»).
        if (! WhatsappAgentLearningHelper::learning_available()) {
            return $this->not_available_response();
        }

        $result = WhatsappAgentLearningHelper::resolve_notice($this->owner_id(), $id);

        return $this->correction_response($result, 200);
    }

    /**
     * Usuario que hace el pedido. Se mira primero el guard `web` (sesión) y después el guard por defecto
     * (token de Sanctum): en producción llegan al mismo usuario, pero el guard de Sanctum guarda en memoria al
     * primer usuario que resolvió, y un proceso que atiende pedidos de distintas personas en seguida (los
     * tests, un worker) vería siempre a la primera.
     *
     * @return \App\Models\User|null
     */
    private function acting_user()
    {
        $web_user = Auth::guard('web')->user();

        return $web_user ? $web_user : Auth::user();
    }

    /**
     * Id de la persona que hace el pedido (dueño o empleado).
     *
     * @return int|null
     */
    private function acting_user_id()
    {
        $user = $this->acting_user();

        return $user ? (int) $user->id : null;
    }

    /**
     * Id del dueño del negocio de quien hace el pedido (su propio id si es el dueño).
     *
     * @return int|null
     */
    private function owner_id()
    {
        $user = $this->acting_user();

        if (! $user) {
            return null;
        }

        return empty($user->owner_id) ? (int) $user->id : (int) $user->owner_id;
    }

    /**
     * ¿Quien hace el pedido es el dueño (no un empleado)?
     *
     * @return bool
     */
    private function acting_user_is_owner()
    {
        $user = $this->acting_user();

        return ! is_null($user) && empty($user->owner_id);
    }

    /**
     * Respuesta 404 cuando las tablas de esta función todavía no existen.
     *
     * @return JsonResponse
     */
    private function not_available_response(): JsonResponse
    {
        return response()->json(['code' => 'no_disponible', 'message' => 'Esta función todavía no está disponible.'], 404);
    }

    /**
     * Respuesta 403 para quien no es el dueño.
     *
     * @return JsonResponse
     */
    private function only_owner_response(): JsonResponse
    {
        return response()->json(['code' => 'solo_dueno', 'message' => 'Solo el dueño puede gestionar los aprendizajes del agente.'], 403);
    }

    /**
     * Convierte el resultado del helper sobre una regla en la respuesta JSON.
     *
     * @param  array  $result  `['model' => WhatsappAgentRule]` o `['error', 'http', 'message']`.
     * @return JsonResponse
     */
    private function rule_response(array $result): JsonResponse
    {
        if (isset($result['error'])) {
            return response()->json(['code' => $result['error'], 'message' => $result['message']], $result['http']);
        }

        return response()->json(['model' => $this->fullModel('WhatsappAgentRule', $result['model']->id)], 200);
    }

    /**
     * Convierte el resultado del helper sobre una corrección en la respuesta JSON.
     *
     * @param  array  $result  `['model' => WhatsappAgentCorrection]` o `['error', 'http', 'message']`.
     * @param  int  $status  Status HTTP si salió bien.
     * @return JsonResponse
     */
    private function correction_response(array $result, $status): JsonResponse
    {
        if (isset($result['error'])) {
            return response()->json(['code' => $result['error'], 'message' => $result['message']], $result['http']);
        }

        return response()->json(['model' => $this->fullModel('WhatsappAgentCorrection', $result['model']->id)], $status);
    }
}
