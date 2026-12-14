<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AsistenteIa\Mcp\McpOauthHelper;
use App\Services\AsistenteIa\Mcp\McpOauthInstalacionHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Servidor de autorización OAuth 2.1 del MCP de empresa para ChatGPT (misión mcp-chatgpt-oauth, 14/12/2026): registro
 * dinámico, pantalla de consentimiento (con documento y contraseña del sistema) y endpoint de token.
 *
 * Delgado a propósito: la validación, los códigos y los tokens están en {@see McpOauthHelper}. Acá sólo se resuelve lo HTTP.
 * Con `mcp_oauth.enabled = false` todo da 404. (Extiende `Controller`, como el resto de los controladores del MCP.)
 */
class McpOauthController extends Controller
{
    /** Hash bcrypt (costo 10) de una clave descartada: relleno del login cuando el documento no existe. */
    const HASH_DE_RELLENO = '$2y$10$sPCFs.MRIypc2hu2bcCG3.ufxNwwWRBRvsu1jL/ycZNG7uhUO6JGu';

    /**
     * `POST /api/mcp/oauth/register`: registro dinámico de un cliente (DCR).
     *
     * @param  \Illuminate\Http\Request  $request  Cuerpo JSON `{redirect_uris, client_name?, …}`.
     * @return JsonResponse  201 con el cliente, o 400 `{error, error_description}`.
     */
    public function registrar(Request $request): JsonResponse
    {
        if (!McpOauthInstalacionHelper::habilitado()) {

            return response()->json(['message' => 'No encontrado.'], 404);
        }

        $entrada = $request->isJson() ? $request->json()->all() : $request->request->all();

        $resultado = McpOauthHelper::registrar_cliente(is_array($entrada) ? $entrada : []);

        if (!$resultado['ok']) {

            return response()->json(
                ['error' => $resultado['error'], 'error_description' => $resultado['descripcion']],
                400,
                ['Cache-Control' => 'no-store'],
                JSON_UNESCAPED_UNICODE
            );
        }

        return response()->json($resultado['cliente'], 201, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * `POST /api/mcp/oauth/token`: canje del código o del refresh token por tokens.
     *
     * @param  \Illuminate\Http\Request  $request  Cuerpo form-urlencoded (o JSON). Nunca se leen parámetros de la query.
     * @return JsonResponse
     */
    public function token(Request $request): JsonResponse
    {
        if (!McpOauthInstalacionHelper::habilitado()) {

            return response()->json(['message' => 'No encontrado.'], 404);
        }

        $entrada = $request->isJson() ? $request->json()->all() : $request->request->all();

        $resultado = McpOauthHelper::atender_token(is_array($entrada) ? $entrada : []);

        $cabeceras = ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];

        // 503 temporarily_unavailable: el cliente reintenta más tarde (ver McpOauthHelper::renovar).
        if ($resultado['status'] === 503) {

            $cabeceras['Retry-After'] = '60';
        }

        return response()->json($resultado['body'], $resultado['status'], $cabeceras);
    }

    /**
     * `GET /mcp/oauth/authorize`: valida el pedido y muestra la pantalla de consentimiento.
     *
     * @param  \Illuminate\Http\Request  $request  Pedido de autorización (query).
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function pantalla(Request $request)
    {
        if (!McpOauthInstalacionHelper::habilitado()) {

            abort(404);
        }

        $pedido = McpOauthHelper::validar_pedido_autorizacion($request->query());

        $previa = $this->respuesta_de_error_del_pedido($pedido);

        if (!is_null($previa)) {

            return $previa;
        }

        return $this->vista($pedido, 200, null);
    }

    /**
     * `POST /mcp/oauth/authorize`: el formulario de la pantalla (documento + contraseña y Permitir / No permitir).
     *
     * Se revalida el pedido entero (nada del formulario se da por bueno). «No permitir» vuelve al cliente con `access_denied`
     * sin pedir credenciales. «Permitir» exige el documento y la contraseña de una persona de la instalación que pase la
     * política; con credenciales malas vuelve a mostrar la pantalla (422) y los intentos fallidos se limitan por documento + IP.
     *
     * 🔴 NO INICIA SESIÓN: ni Auth::login ni Auth::attempt. Iniciarla tomaría el candado de sesión única del dueño
     * (`users.session_id` y `last_activity`) y lo sacaría del sistema mientras conecta ChatGPT. Acá la credencial sólo se
     * VERIFICA (Hash::check) para identificar a la persona que da el consentimiento.
     *
     * @param  \Illuminate\Http\Request  $request  Formulario.
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function decidir(Request $request)
    {
        if (!McpOauthInstalacionHelper::habilitado()) {

            abort(404);
        }

        $pedido = McpOauthHelper::validar_pedido_autorizacion($request->request->all());

        $previa = $this->respuesta_de_error_del_pedido($pedido);

        if (!is_null($previa)) {

            return $previa;
        }

        $parametros = $pedido['parametros'];

        // «No permitir»: no hace falta credencial para negarse.
        if ($this->campo($request, 'decision') !== 'permitir') {

            return $this->volver($parametros, ['error' => 'access_denied', 'error_description' => 'El usuario no permitió el acceso.']);
        }

        // Límite de intentos fallidos. El documento se NORMALIZA antes de armar la clave: la base compara con unicode_ci y un
        // dígito de ancho completo o un espacio no separable al final seguirían encontrando a la misma persona con un contador
        // nuevo cada vez. Además se cuenta por la persona encontrada (con la IP), no sólo por lo que se escribió.
        $documento = trim($this->campo($request, 'doc_number'));

        $normalizado = McpOauthInstalacionHelper::normalizar_documento($documento);

        $persona = $normalizado === '' ? null : $this->persona_por_documento($normalizado, $documento);

        $claves_del_limite = ['mcp-oauth-login:' . sha1($normalizado) . '|' . $request->ip()];

        if (!is_null($persona)) {

            $claves_del_limite[] = 'mcp-oauth-login-persona:' . $persona->id . '|' . $request->ip();
        }

        $maximo = max(1, (int) config('mcp_oauth.login_max_intentos', 5));

        $minutos = max(1, (int) config('mcp_oauth.login_bloqueo_min', 15));

        foreach ($claves_del_limite as $clave_del_limite) {

            if (RateLimiter::tooManyAttempts($clave_del_limite, $maximo)) {

                return $this->vista($pedido, 429, 'Hiciste muchos intentos. Esperá ' . $minutos . ' minutos y probá de nuevo.', $documento);
            }
        }

        $clave_ingresada = $this->campo($request, 'password');

        // Siempre exactamente un Hash::check, con el hash de la persona o con uno de relleno del mismo costo (si el documento
        // no existe o es de otra instalación), para que el tiempo no revele si el documento existe.
        $hash = is_null($persona) ? self::HASH_DE_RELLENO : (string) $persona->password;

        $verificada = Hash::check($clave_ingresada, $hash);

        if (is_null($persona) || $clave_ingresada === '' || !$verificada) {

            foreach ($claves_del_limite as $clave_del_limite) {

                RateLimiter::hit($clave_del_limite, $minutos * 60);
            }

            return $this->vista($pedido, 422, 'El número de documento o la contraseña no son correctos.', $documento);
        }

        foreach ($claves_del_limite as $clave_del_limite) {

            RateLimiter::clear($clave_del_limite);
        }

        // Recién con la contraseña correcta se explica por qué no puede (no se revela nada a quien no la sabe).
        $motivo = McpOauthInstalacionHelper::motivo_de_rechazo($persona);

        if (!is_null($motivo)) {

            return $this->vista($pedido, 403, $motivo, $documento);
        }

        $codigo = McpOauthHelper::emitir_codigo($pedido['cliente'], $persona, $parametros);

        return $this->volver($parametros, ['code' => $codigo]);
    }

    /**
     * La persona de la instalación con ese documento (la primera por id), o null. Si la instalación tiene dueño resuelto, sólo
     * el dueño y sus empleados: una persona de otro dueño «no existe» para este consentimiento.
     *
     * @param  string  $documento  El documento normalizado.
     * @param  string  $documento_crudo  El documento como lo escribió la persona (recortado).
     * @return \App\Models\User|null
     */
    private function persona_por_documento($documento, $documento_crudo = '')
    {
        // Primero el documento normalizado; si no está, tal como lo escribió (hay documentos guardados con puntos).
        $consulta = User::whereIn('doc_number', array_values(array_unique(array_filter([$documento, $documento_crudo]))));

        $owner_id = McpOauthInstalacionHelper::owner_id();

        if (!is_null($owner_id)) {

            $consulta->where(function ($q) use ($owner_id) {
                $q->where('id', $owner_id)->orWhere('owner_id', $owner_id);
            });
        }

        return $consulta->orderBy('id')->first();
    }

    /**
     * Un campo del formulario (sólo del cuerpo, nunca de la query) como texto; vacío si falta o no es texto.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $nombre
     * @return string
     */
    private function campo(Request $request, $nombre)
    {
        $valor = $request->request->get($nombre);

        return is_string($valor) ? $valor : '';
    }

    /**
     * La respuesta que corresponde a un pedido con error, o null si el pedido es válido.
     *
     * - Error fatal (cliente, redirect o response_type malos): página 400, NUNCA redirige.
     * - Error con redirect válido: 302 al redirect con `error`, `state` e `iss`.
     *
     * @param  array<string, mixed>  $pedido  Resultado de `validar_pedido_autorizacion()`.
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse|null
     */
    private function respuesta_de_error_del_pedido(array $pedido)
    {
        if (!is_null($pedido['fatal'])) {

            return $this->cabeceras_de_pantalla(response()->view('mcp.oauth.aviso', [
                'mensaje' => 'Este pedido de conexión no es válido. Volvé a ChatGPT y empezá de nuevo.',
                'detalle' => $pedido['fatal'],
            ], 400));
        }

        if (!is_null($pedido['error'])) {

            return $this->volver($pedido['parametros'], [
                'error'             => $pedido['error']['error'],
                'error_description' => $pedido['error']['descripcion'],
            ]);
        }

        return null;
    }

    /**
     * Redirige de vuelta al cliente con los parámetros dados, más `state` (si vino) e `iss`.
     *
     * @param  array<string, string>  $parametros  Parámetros del pedido ya validado.
     * @param  array<string, string>  $resultado  `code` o `error` (+ descripción).
     * @return \Illuminate\Http\RedirectResponse
     */
    private function volver(array $parametros, array $resultado)
    {
        if ($parametros['state'] !== '') {

            $resultado['state'] = $parametros['state'];
        }

        return $this->cabeceras_de_pantalla(redirect()->away(McpOauthHelper::url_de_retorno($parametros['redirect_uri'], $resultado)));
    }

    /**
     * Muestra la pantalla de consentimiento.
     *
     * @param  array<string, mixed>  $pedido  Pedido ya validado.
     * @param  int  $status  Estado HTTP.
     * @param  string|null  $error  Mensaje para mostrar arriba del formulario.
     * @param  string  $documento  Documento a precargar.
     * @return \Illuminate\Http\Response
     */
    private function vista(array $pedido, $status, $error, $documento = '')
    {
        $cliente = $pedido['cliente'];

        return $this->cabeceras_de_pantalla(response()->view('mcp.oauth.authorize', [
            'cliente_nombre' => trim((string) $cliente->client_name) === '' ? 'Una aplicación' : $cliente->client_name,
            'negocio'        => McpOauthInstalacionHelper::nombre_del_negocio(),
            'host'           => (string) parse_url($pedido['parametros']['redirect_uri'], PHP_URL_HOST),
            'parametros'     => $pedido['parametros'],
            'error'          => $error,
            'documento'      => $documento,
        ], $status));
    }

    /**
     * Cabeceras de una pantalla o redirección del flujo: sin cache, sin referrer y sin poder embeberse en un marco
     * (clickjacking sobre el botón «Permitir»).
     *
     * 🔴 SIN `form-action` EN LA CSP. Chrome la aplica también a la redirección 302 que sigue al POST del formulario y
     * bloquearía la vuelta a chatgpt.com.
     *
     * @param  \Symfony\Component\HttpFoundation\Response  $respuesta  Respuesta a completar.
     * @return \Symfony\Component\HttpFoundation\Response
     */
    private function cabeceras_de_pantalla($respuesta)
    {
        $respuesta->headers->set('Cache-Control', 'no-store');
        $respuesta->headers->set('Pragma', 'no-cache');
        $respuesta->headers->set('Referrer-Policy', 'no-referrer');
        $respuesta->headers->set('X-Frame-Options', 'DENY');
        $respuesta->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $respuesta;
    }
}
