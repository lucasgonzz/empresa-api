<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\sale\SaleFiscalPreviewHelper;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Previsualización fiscal de la Factura A en Vender (misión soporte-t205-m75). Sólo traduce el request y la
 * respuesta: toda la lógica vive en `SaleFiscalPreviewHelper`.
 *
 * (Extiende `Controller`, como el resto de los controladores del repo: `CommonLaravel\__base_controller` es una
 * plantilla de copiar y pegar, no una clase base que se pueda extender.)
 */
class SaleFiscalPreviewController extends Controller
{
    /**
     * Calcula el subtotal sin IVA, el IVA por alícuota y el total con IVA de un borrador de venta, sin guardar nada.
     *
     * @param  \Illuminate\Http\Request  $request  Borrador de la venta más la `secuencia` de la consulta.
     * @return \Illuminate\Http\JsonResponse  Estado del contrato (200, 403 o 422); ver `SaleFiscalPreviewHelper`.
     */
    public function preview(Request $request)
    {
        $resultado = SaleFiscalPreviewHelper::preview($request, $this->dueno_de_la_peticion());

        return response()->json($resultado['cuerpo'], $resultado['http']);
    }

    /**
     * El dueño de la cuenta de quien consulta (si es un empleado, su dueño).
     *
     * Lee primero al usuario de la guarda de sesión y recién después al de la guarda por defecto, que es el
     * mismo orden que usa Sanctum para autenticar. Así la consulta siempre habla del usuario que autenticó
     * ESTA petición, aun cuando la guarda por defecto conserve en memoria al de una petición anterior
     * (sólo pasa con varias peticiones de usuarios distintos en un mismo proceso).
     *
     * @return \App\Models\User|null
     */
    protected function dueno_de_la_peticion()
    {
        /** @var \App\Models\User|null $autenticado Quien hace la consulta. */
        $autenticado = Auth::guard('web')->user() ?: Auth::user();

        if (is_null($autenticado)) {
            return $this->user();
        }

        return $autenticado->owner_id ? User::find($autenticado->owner_id) : $autenticado;
    }
}
