<?php

namespace App\Http\Controllers;

use App\Services\Meta\MetaConexionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * La conexión de la cuenta de Meta (Facebook, Instagram y anuncios) del comercio, misión
 * meta-conexion-clientes (10/12/2026). Controlador fino: toda la lógica vive en `MetaConexionService`.
 *
 * Las rutas de la SPA (`api/integraciones/meta/*`) son sólo del dueño con la extensión `agentes_ia`
 * (`check_extencion_empresa:agentes_ia` + `solo_el_dueno_ia`, que contestan 403). El callback es público (es el
 * redirect del navegador del dueño) y se identifica por el `state` de un solo uso.
 *
 * Los errores de negocio salen como `{"error": "<codigo>", "message": "<texto para el dueño>"}`.
 */
class MetaConexionController extends Controller
{
    /**
     * Segunda llave para las rutas de la SPA: la persona de la SESIÓN WEB del pedido tiene que ser el dueño o un
     * administrador del negocio. Va además de `solo_el_dueno_ia` (que mira la identidad que resolvió el guard
     * `sanctum`) porque ese guard guarda el usuario que resolvió la primera vez: si en el mismo proceso hay
     * pedidos de dos personas (tests, workers de larga vida), el segundo podría heredar al primero. Acá se
     * vuelve a mirar quién es la persona de la sesión: un empleado sin acceso de administrador nunca conecta ni
     * desconecta la cuenta de Meta del negocio. Sin sesión web (token) no decide: lo decide el middleware de la ruta.
     * El callback es público y no pasa por acá.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware(function ($request, $next) {

            $persona = Auth::guard('web')->user();

            if ($persona && !is_null($persona->owner_id) && empty($persona->admin_access)) {

                return response()->json(['message' => 'Solo el dueño del negocio puede conectar Facebook e Instagram.'], 403);
            }

            return $next($request);

        })->except('callback');
    }

    /**
     * Estado de la conexión (`{conexion}`), armado con lo guardado: no consulta a Meta.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function show()
    {
        $service = new MetaConexionService();

        return response()->json(['conexion' => $service->estado($this->userId())], 200);
    }

    /**
     * La URL del admin a la que la SPA manda al dueño para conectar. Respuesta: `{url}`; 409 `no_disponible` o
     * `sin_credencial_admin`.
     *
     * @param  Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function connect(Request $request)
    {
        $service = new MetaConexionService();

        return $this->responder($service->url_de_conexion($this->userId(), $request->getHost()));
    }

    /**
     * Las Páginas (con su Instagram y seguidores) y las cuentas publicitarias de la cuenta conectada.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function activos()
    {
        $service = new MetaConexionService();

        return $this->responder($service->activos($this->userId()));
    }

    /**
     * Guarda la Página y la cuenta publicitaria elegidas. Entrada: `{pagina_id, cuenta_publicitaria_id}` (string
     * o null; una clave ausente no se toca). Respuesta: `{conexion}`; 422 si el id no está entre los activos.
     *
     * @param  Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function seleccion(Request $request)
    {
        $service = new MetaConexionService();

        $entrada = [];

        foreach (['pagina_id', 'cuenta_publicitaria_id'] as $clave) {

            if ($request->has($clave)) {

                $entrada[$clave] = $request->input($clave);
            }
        }

        return $this->responder($service->guardar_seleccion($this->userId(), $entrada));
    }

    /**
     * Desconecta la cuenta de Meta. Respuesta: `{conexion}` con `estado: sin_conectar`.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function disconnect()
    {
        $service = new MetaConexionService();

        return $this->responder($service->desconectar($this->userId()));
    }

    /**
     * El callback público al que vuelve el navegador del dueño desde el admin: `?state&(ticket|error)`. Responde
     * una página HTML corta (nunca con el token).
     *
     * @param  Request  $request
     * @return \Illuminate\Http\Response
     */
    public function callback(Request $request)
    {
        $service = new MetaConexionService();

        return $service->procesar_callback($request);
    }

    /**
     * Traduce lo que devolvió el servicio: un error de negocio (`error`, `message`, `status`) o los datos.
     *
     * @param  array  $resultado
     * @return \Illuminate\Http\JsonResponse
     */
    protected function responder(array $resultado)
    {
        if (isset($resultado['error'])) {

            return response()->json([
                'error'   => $resultado['error'],
                'message' => isset($resultado['message']) ? $resultado['message'] : '',
            ], isset($resultado['status']) ? (int) $resultado['status'] : 409);
        }

        return response()->json($resultado, 200);
    }
}
