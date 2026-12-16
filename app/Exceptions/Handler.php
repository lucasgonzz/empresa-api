<?php

namespace App\Exceptions;

use App\Services\MercadoLibre\ErrorHandler as MercadoLibreErrorHandler;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class Handler extends ExceptionHandler
{
    public function render($request, Throwable $error)
    {
        // Routing Pipeline convierte excepciones en respuestas ANTES de volver al middleware.
        // Sólo el diagnóstico optativo recibe la clase; nunca mensaje, traza ni parámetros.
        if ($request->attributes->get('diagnostico_conexion_activo') === true) {
            $request->attributes->set('diagnostico_conexion_clase', get_class($error));
        }

        $respuesta = parent::render($request, $error);
        if ($respuesta->getStatusCode() < 500) {
            return $respuesta;
        }

        // Solo son rutas de Mercado Libre. Se respeta la respuesta de las demás integraciones
        // y los errores de permisos, sesión o validación que ya tienen un contrato HTTP propio.
        if ($request->is(
            'api/mercado-libre/*',
            'api/integraciones/mercadolibre/*',
            'api/meli-*',
            'api/article-meli-attribute',
            'api/article-meli-attribute/*',
            'api/sync-to-meli-article/*',
            'api/sync-from-meli-article',
            'api/sync-from-meli-article/*',
            'api/sync-from-meli-order',
            'api/sync-from-meli-order/*'
        )) {
            $cabeceras = $error instanceof HttpExceptionInterface ? $error->getHeaders() : [];

            return response()->json([
                'message' => MercadoLibreErrorHandler::mensaje_de_excepcion($error),
            ], $respuesta->getStatusCode(), $cabeceras);
        }

        if ($request->is('platform-connector/mercadolibre/callback')) {
            $mensaje = e(MercadoLibreErrorHandler::mensaje_de_excepcion($error));

            return response(
                '<html><body><h1>No se pudo conectar con Mercado Libre</h1><p>'.$mensaje.'</p></body></html>',
                $respuesta->getStatusCode(),
                ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']
            );
        }

        return $respuesta;
    }

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        \Illuminate\Auth\AuthenticationException::class,
        \Illuminate\Validation\ValidationException::class,
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->reportable(function (Throwable $e) {
            Log::error('Error: ', ['error' => $e]);
            (new \App\Services\GitHubErrorReporterService())->report($e);
        });

        // Misión mcp-chatgpt-oauth: si la pantalla de consentimiento estuvo abierta mucho tiempo, el token CSRF de la sesión ya
        // no coincide. En vez del «Page Expired» de Laravel, un aviso en castellano que dice qué hacer. Laravel convierte la
        // TokenMismatchException en un HttpException(419) antes de llegar acá, con la original como `previous`.
        $this->renderable(function (\Symfony\Component\HttpKernel\Exception\HttpException $e, $request) {
            if ($e->getStatusCode() === 419 && $e->getPrevious() instanceof \Illuminate\Session\TokenMismatchException
                && $request->is('mcp/oauth/authorize')) {
                return response()->view('mcp.oauth.aviso', [
                    'mensaje' => 'La página estuvo abierta mucho tiempo. Volvé a ChatGPT y tocá Conectar otra vez.',
                    'detalle' => '',
                ], 419, ['Cache-Control' => 'no-store', 'X-Frame-Options' => 'DENY']);
            }
        });
    }

    /**
     * Un request no autenticado a `api/*` contesta 401 en JSON, pida lo que pida.
     *
     * 🔴 SIN ESTO, EL null DE Authenticate::redirectTo() NO ALCANZA. El handler de Laravel 8 decide
     * por `expectsJson()` y, si da false, redirige a `$exception->redirectTo() ?? route('login')`:
     * con el null vuelve a caer en `route('login')`, que en este proyecto no existe, y el request
     * muere en 500 con `Route [login] not defined` (y encima se reporta como error). Es lo que
     * pasaba en demo3 el 24/9/2026 con el `<img>` de las fotos del asistente, que no manda
     * `Accept: application/json`. Para todo lo que no es `api/*` queda el comportamiento de siempre.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Illuminate\Auth\AuthenticationException  $exception
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected function unauthenticated($request, \Illuminate\Auth\AuthenticationException $exception)
    {
        // Misión mcp-chatgpt-oauth: el 401 de `api/mcp` sin credencial guía al cliente (ChatGPT) a los metadatos OAuth.
        $cabeceras_del_mcp = $this->cabeceras_del_401_del_mcp($request);

        if (count($cabeceras_del_mcp) > 0) {
            return response()->json(['message' => $exception->getMessage()], 401, $cabeceras_del_mcp);
        }

        if ($request->is('api/*')) {
            return response()->json(['message' => $exception->getMessage()], 401);
        }

        return parent::unauthenticated($request, $exception);
    }

    /**
     * Las cabeceras extra del 401 de `api/mcp` sin credencial (misión mcp-chatgpt-oauth): `WWW-Authenticate` con la dirección de
     * los metadatos del recurso (RFC 9728), que es por donde un cliente OAuth como ChatGPT arranca el descubrimiento.
     *
     * 🔴 Sólo con el OAuth prendido y SÓLO si no vino ningún Bearer: un cliente con una clave vieja de Claude (que ya trae su
     * `Authorization`) recibe su 401 de siempre sin header, para que no intente un OAuth que se le va a rechazar. El cuerpo del
     * 401 no cambia.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array<string, string>
     */
    protected function cabeceras_del_401_del_mcp($request)
    {
        $bearer = $request->bearerToken();

        $sin_credencial = is_null($bearer) || trim((string) $bearer) === '';

        if ($request->is('api/mcp') && $sin_credencial && \App\Services\AsistenteIa\Mcp\McpOauthInstalacionHelper::habilitado()) {

            return ['WWW-Authenticate' => \App\Services\AsistenteIa\Mcp\McpOauthInstalacionHelper::www_authenticate()];
        }

        return [];
    }

    /**
     * Convierte una ValidationException en JSON con mensaje traducido (locale de la app, p. ej. español).
     *
     * @param \Illuminate\Http\Request $request Solicitud actual.
     * @param \Illuminate\Validation\ValidationException $exception Excepción de validación.
     * @return \Illuminate\Http\JsonResponse
     */
    protected function invalidJson($request, ValidationException $exception)
    {
        $errores = $exception->errors();
        return response()->json([
            // La conciliación debe explicar qué movimiento revisar, también a las SPA que sólo leen message.
            'message' => isset($errores['cuenta_corriente'][0]) ? $errores['cuenta_corriente'][0] : __('validation.invalid_data'),
            'errors' => $errores,
        ], $exception->status);
    }
}
