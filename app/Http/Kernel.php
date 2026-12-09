<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \Fruitcake\Cors\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \App\Http\Middleware\DiagnosticoConexion::class,
            // \Illuminate\Session\Middleware\AuthenticateSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],

        'api' => [
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            \App\Http\Middleware\DelimitarAccesoPorToken::class,
            /*
             * Un token de la app «ComercioCity IA» (habilidad `ia-app`) solo abre las rutas de la app
             * (misión app-ia-y-memoria, 29/10/2026). Sin Bearer, o con un token de otro uso (la clave
             * MCP), pasa sin mirar nada: la cookie del sistema no cambia en nada. Ver SoloRutasDeLaApp.
             */
            \App\Http\Middleware\SoloRutasDeLaApp::class,
            'throttle:custom-api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            /**
             * Va al final del grupo (grupo 233, prompt 03): tiene que correr despues de
             * que Sanctum haya establecido la sesion stateful, si no hasSession() puede
             * dar false en requests que si son de demo. Tiene corte temprano propio para
             * no afectar en nada a los requests de clientes reales.
             */
            \App\Http\Middleware\DemoSessionVigente::class,
            /* Solo actúa en terminate(), con la respuesta ya enviada (misión el-local-fase-2, 3/11/2026). */
            \App\Http\Middleware\AvisarActividadAlLocal::class,
            /**
             * La prueba gratuita vencida (misión prueba-experiencia-empresa, 3/11/2026): 403 `prueba_vencida`
             * en toda ruta con sesión de una instancia de prueba cuando pasó `users.expired_at`. Va después
             * de DemoSessionVigente por el mismo motivo: necesita la sesión que Sanctum ya estableció. Corte
             * temprano propio: en un cliente real no toca nada.
             */
            \App\Http\Middleware\PruebaVencida::class,
            /**
             * Bloqueo mientras el sistema se actualiza (misión aviso-actualizacion-sistema, 25/11/2026): con el
             * estado del dueño en `actualizando` cierra la sesión y contesta la marca 503 `sistema_actualizando`.
             * Va al final, igual que PruebaVencida, porque necesita la sesión que Sanctum ya estableció; saltea
             * el acceso maestro, el de soporte y `api/admin-sync/*`.
             */
            \App\Http\Middleware\BloqueoPorActualizacion::class,
            /**
             * Bloqueo administrativo del sistema (misión cobranza-sincronia-y-bloqueo, 30/11/2026): si el admin
             * bloqueó al dueño, cierra la sesión (del dueño y de sus empleados) y contesta el 403
             * `sistema_bloqueado`. Va al final, después de BloqueoPorActualizacion, por el mismo motivo (necesita la
             * sesión de Sanctum); saltea el acceso maestro, el de soporte y `api/admin-sync/*`.
             */
            \App\Http\Middleware\SistemaBloqueado::class,
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array<string, class-string|string>
     */
    protected $routeMiddleware = [
        'recursos.articulos' => \App\Http\Middleware\ProtegerRecursosDeArticulos::class,
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        // 'set.user.database' => \App\Http\Middleware\SetUserDatabaseConnection::class,
        'admin.api.key' => \App\Http\Middleware\AdminApiKey::class,
        /* Clave de admin SOLO para admin-sync/user-setup, detrás de una variable de transición apagada por defecto. */
        'admin.setup.key' => \App\Http\Middleware\ClaveDeAdminEnSetup::class,
        /* Verifica que el usuario tenga una extensión de empresa activa por su slug. */
        'check_extencion_empresa' => \App\Http\Middleware\CheckExtencionEmpresa::class,
        /* Valida vigencia del token de ingreso demo en cada request (grupo 233, prompt 03). */
        'demo.session.vigente' => \App\Http\Middleware\DemoSessionVigente::class,
        /* Autentica al agente de impresion por su token de equipo (X-Print-Agent-Token). */
        'print.agent.token' => \App\Http\Middleware\PrintAgentToken::class,
        /* Autentica una consulta a la API de datos para tableros externos por su clave (mision api-datos-tableros). */
        'datos.api.clave' => \App\Http\Middleware\DataApiKeyAuth::class,
        /* Solo el dueño (o admin_access / acceso maestro) entra al asistente de IA. */
        'solo_el_dueno_ia' => \App\Http\Middleware\SoloElDuenoIa::class,
        /* Solo el dueño (o un empleado con admin_access) escribe la configuración general y online. */
        'solo_administrador' => \App\Http\Middleware\SoloAdministrador::class,
        /*
         * Regla de acceso de los PDF y exports de routes/web.php (misión pdf-de-venta-publico,
         * 10/10/2026): sesión del comercio dueño, token del link, o ventana de transición; si no, 404.
         * Uso: 'descarga.comercio:sale,id' (tipo, parámetro) o 'descarga.comercio:sesion' (sin id).
         */
        'descarga.comercio' => \App\Http\Middleware\DescargaDelComercio::class,
        /*
         * La puerta de las rutas de mantenimiento, debug y administración interna (misión
         * cerrar-rutas-web-publicas, 10/10/2026): todo `routes/mantenimiento.php` pasa por acá
         * (lo pone RouteServiceProvider). Deja pasar si se cumple una de: suite de tests, variable
         * explícita (RUTAS_DE_MANTENIMIENTO), demo con el parámetro `:demo`, sesión habilitada o clave
         * maestra. Si no se cumple ninguna → 404.
         * Uso: 'solo.mantenimiento' o 'solo.mantenimiento:demo'.
         */
        'solo.mantenimiento' => \App\Http\Middleware\RutaDeMantenimiento::class,
    ];
}
