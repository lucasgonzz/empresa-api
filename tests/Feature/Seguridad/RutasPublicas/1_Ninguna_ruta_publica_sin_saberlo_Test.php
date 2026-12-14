<?php

namespace Tests\Feature\Seguridad\RutasPublicas;

use App\Http\Middleware\AdminApiKey;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\ClaveDeAdminEnSetup;
use App\Http\Middleware\DescargaDelComercio;
use App\Http\Middleware\PrintAgentToken;
use App\Http\Middleware\RutaDeMantenimiento;
use Illuminate\Routing\Route as RutaDeLaravel;
use Illuminate\Support\Facades\Route;

/**
 * EL GUARDIÁN DE LA CLASE (misión cerrar-rutas-web-publicas, 10/10/2026): ninguna ruta del sistema queda
 * sin protección sin que alguien lo haya decidido y escrito el porqué.
 *
 * El agujero que cerró la misión no era una ruta: era una CLASE. `routes/web.php` se monta con el grupo
 * `web`, que no tiene ninguna capa de autenticación, y durante años se le fueron sumando rutas que borran,
 * copian bases o crean dueños, cada una "para una cosa puntual". Este test recorre TODO el router
 * (web.php, mantenimiento.php, api.php y lo que registren los paquetes), resuelve el middleware que corre
 * de verdad (`gatherRouteMiddleware`: grupos expandidos y `withoutMiddleware` aplicados) y exige que cada
 * ruta pase por un protector, o que esté en PUBLICAS con su motivo.
 *
 * Protectores: el `Authenticate` de Laravel (sanctum o sesión), `AdminApiKey`, `ClaveDeAdminEnSetup`,
 * `PrintAgentToken`, `DescargaDelComercio` y `RutaDeMantenimiento` (con o sin `:demo`).
 *
 * ⚠️ PENDIENTE CONOCIDO (actualizado por la misión cerrar-admin-sync, 10/10/2026): `AdminApiKey` SÍ protege
 * de verdad. Ya no depende de que alguien prenda `ADMIN_SYNC_REQUIRE_API_KEY`: con la clave de la instancia
 * cargada (`ADMIN_API_INBOUND_KEY`) exige `X-Admin-Api-Key` sola, y las 43 rutas `api/admin-sync/*` de
 * `admin.api.key` contestan 401 sin ella (lo recorre `Seguridad/AdminSync/2_Todas_las_rutas_del_grupo_cerradas_Test`).
 * Quedan abiertas solo si la variable se puso en `false` a propósito, o en una instancia sin clave cargada
 * (demos y entornos de test: no hay con qué comparar). Lo que SIGUE siendo un no-op es `ClaveDeAdminEnSetup`:
 * `user-setup` no valida nada mientras `ADMIN_SYNC_SETUP_REQUIRE_API_KEY` esté apagada (`config/services.php`,
 * `require_key_for_setup`, false por defecto); a esa ruta la protege la guarda de datos de `UserSetupHelper::run()`
 * y el borrado total exige la clave siempre. Para esa, que este test esté en verde garantiza que tiene la
 * puerta puesta, no que esté cerrada.
 *
 * 🔴 SI ESTE TEST TE MARCA UNA RUTA NUEVA: si es de mantenimiento, debug o algo que se abre a mano, va en
 * `routes/mantenimiento.php` (queda cerrada sola). Si es de un comercio, va detrás de `auth:sanctum` (api)
 * o de `descarga.comercio` (PDF/export de web). Si de verdad tiene que ser pública (un webhook, un callback
 * OAuth, algo que se usa antes del login), se agrega a PUBLICAS con el motivo y con qué la protege, si algo
 * la protege. Agregarla a la lista es una decisión, no un trámite.
 */
class Ninguna_ruta_publica_sin_saberlo_Test extends RutasPublicasTestCase
{
    /** Las clases de middleware que cuentan como protección. */
    const PROTECTORES = [
        Authenticate::class,
        AdminApiKey::class,
        ClaveDeAdminEnSetup::class,
        PrintAgentToken::class,
        DescargaDelComercio::class,
        RutaDeMantenimiento::class,
    ];

    /**
     * Las rutas sin protector, a propósito. Clave: "MÉTODOS uri" (métodos sin HEAD, separados por `|`).
     */
    const PUBLICAS = [
        // --- Sesión: el que las usa todavía no tiene sesión, o la está cerrando --------------------
        'POST login'                            => 'Login por documento y contraseña. Ojo: loginLucas() es una puerta maestra sin contraseña (hallazgo ya reportado el 27/9/2026, fuera de esta misión).',
        'POST login-forzado'                    => 'Login que expulsa la otra sesión: exige credenciales válidas (Auth::attempt).',
        'POST login-from-version-session-token' => 'Abre sesión con un token de un solo uso que emite version-session-token (que sí exige sesión).',
        'POST logout'                           => 'Cierra la sesión propia; sin sesión no hace nada.',
        'GET sanctum/csrf-cookie'               => 'Ruta de Sanctum: entrega la cookie XSRF que la SPA necesita antes del login.',
        'GET|POST broadcasting/auth'            => 'Autorización de canales de Pusher (Broadcast::routes): exige el usuario de la sesión y el callback de routes/channels.php; sin sesión, 403.',

        // --- Recuperación de contraseña (CommonLaravel\PasswordResetController) --------------------
        'POST password-reset/send-verification-code'  => 'La usa quien no puede entrar. Manda un código de 6 dígitos al mail del usuario (en caché, 30 minutos).',
        'POST password-reset/check-verification-code' => 'Verifica el código sin consumirlo; al 5.º intento fallido el código muere (misión cerrar-rutas-web-publicas).',
        'POST password-reset/update-password'         => 'Cambia la contraseña SOLO con el código válido (422 sin él) y lo consume (misión cerrar-rutas-web-publicas).',

        // --- Callbacks OAuth y webhooks de plataformas externas ------------------------------------
        'GET platform-connector/mercadolibre/callback' => 'Callback OAuth de Mercado Libre: lo llama ML con el `code`. Ojo (preexistente): además del state aleatorio de un solo uso, acepta como `state` el id numérico del conector (formato viejo, el que ML manda hoy; PlatformConnectorOAuthService::resolver_conector_del_state).',
        'GET platform-connector/meta/callback' => 'Callback de la conexión con Meta (Facebook e Instagram): lo abre el navegador del dueño al volver del admin con `state` (64 caracteres, aleatorio, de un solo uso, 15 minutos) y `ticket`; sin un state válido no hace nada y el token nunca viaja por la URL (se canjea servidor a servidor, MetaConexionService::procesar_callback).',
        'GET platform-connector/tiendanube/callback'   => 'Callback OAuth de Tienda Nube: lo llama TN con el `code`. Ojo (preexistente): además del state aleatorio de un solo uso, acepta como `state` el id numérico del conector (formato viejo, el que TN manda hoy; PlatformConnectorOAuthService::resolver_conector_del_state).',
        'POST mercadolibre/webhook'                    => 'Webhook viejo de ML: apunta a un método que no existe y el CSRF le da 419 antes. Las notificaciones reales entran por api/meli/notifications.',
        'POST tiendanube/webhook/store_redact'         => 'Webhook obligatorio de privacidad de Tienda Nube: responde {status: ok} y no hace nada.',
        'POST tiendanube/webhook/customers_redact'     => 'Webhook obligatorio de privacidad de Tienda Nube: responde {status: ok} y no hace nada.',
        'POST tiendanube/webhook/customers_data_request' => 'Webhook obligatorio de privacidad de Tienda Nube: responde {status: ok} y no hace nada.',
        'GET api/integraciones/mercadopago/callback'   => 'Callback OAuth de Mercado Pago: consume un `state` aleatorio de un solo uso (OauthState::consume).',
        'GET api/integraciones/zippin/callback'        => 'Callback OAuth de Zippin: consume un `state` aleatorio de un solo uso (ZippinOauthState::consume).',
        'POST api/meli/notifications'                  => 'Webhook de Mercado Libre: no confía en el cuerpo, re-consulta la orden a ML con el token del vendedor.',
        'POST api/zipnova/webhook'                     => 'Webhook de Zipnova: no confía en el cuerpo, re-consulta el envío a Zipnova; throttle 120/min.',
        'POST api/whatsapp-bot/webhook'                => 'Webhook de Kapso (WhatsApp): firma HMAC-SHA256 del cuerpo con webhook_secret; 401 si no coincide. Ojo (preexistente): con webhook_secret vacío o NULL el HMAC se calcula con clave vacía, que cualquiera puede reproducir (WhatsappBotController::verify_signature).',

        // --- Archivos y descargas con su propia guarda ---------------------------------------------
        'GET storage/{path}'        => 'Imágenes de artículos en hosting sin symlink; confinado a storage/app/public por StoragePathHelper.',
        'GET imported-files/{path}' => 'Excel subidos por el cliente (nombre con azar); confinado por StoragePathHelper.',
        'GET exported-files/{path}' => 'Exportaciones de la notificación global (nombre con uniqid); confinado por StoragePathHelper.',
        'GET client/pdf'            => 'Exige sesión en su propio controlador desde el 5/10/2026 (401 sin sesión); la fija PdfDeVentaPublico.',
        'GET afip-txt/{mes_inicio}/{mes_fin}'           => 'Lo protege AfipController::exportVentas (401 sin sesión) desde la misión afip-txt-por-duenio (10/10/2026).',
        'GET afip-txt-alicuotas/{mes_inicio}/{mes_fin}' => 'Lo protege AfipController::exportAlicuotasTxt (401 sin sesión) desde la misión afip-txt-por-duenio (10/10/2026).',

        // --- api.php: públicas por diseño, con o sin guarda propia ---------------------------------
        'GET api/version-activa'           => 'La pide la SPA al cargar, antes del login: devuelve solo la versión por defecto del dueño.',
        'GET api/plan'                     => 'Catálogo público de planes (precios de lista).',
        'GET api/plan-feature'             => 'Catálogo público de features de los planes.',
        'POST api/internal/report-front-error' => 'Errores del SPA, que pueden pasar antes del login; con throttle por firma del error.',
        'POST api/demo/ingreso'            => 'Ingreso a una demo por magic link: busca el sha256 del token (vigente, no revocado).',
        'POST api/acceso-soporte/canjear'  => 'Canje del acceso de soporte (misión acceso-soporte-firmado, 30/10/2026): lo llama el navegador del agente, que todavía no tiene sesión ni la clave del admin. Lo protege el token: lo emite admin-sync/acceso-soporte con la clave compartida (admin.api.key:siempre), vive 2 minutos, se guarda solo su sha256 y se consume UNA vez de forma atómica; mismo 401 para cualquier rechazo; throttle 10/min. Lo prueban AccesoSoporte/CanjeDelAccesoDeSoporteTest y CandadoDeSesionUnicaConAccesoDeSoporteTest.',
        'GET api/acceso-soporte/verificacion-perfil' => 'Indicador de capacidad para que el monitor descarte frentes antiguos. Devuelve un entero fijo sin datos del negocio, sin autenticación y sin caché.',
        'GET api/informe-compartido/{token}' => 'Un informe del mostrador por token de 64 caracteres guardado como hash; vence a los 7 días.',
        'GET api/integraciones/articulos/{export_key}' => 'Catálogo para n8n por la export_key (>= 20 caracteres) del dueño; throttle 120/min. Es el reemplazo de n8n/productos-disponibles.',
        'POST api/print-agent/vincular'    => 'El agente de impresión canjea un código de vinculación (sha256, un solo uso, con vencimiento) por su token; throttle 20/min.',
        'POST api/admin-sync/demo-setup'   => 'Lo llama admin-api sin clave para armar las demos. Guarda propia (misión guarda-demo-setup): fuera de una demo, con la base con datos, 409 sin tocar nada (GuardaDeInstanciaDelDemoSetupTest).',
        // App «ComercioCity IA» (misión app-ia-y-memoria, 29/10/2026): sin middleware a propósito para que el 401
        // lleve el `code` del contrato que el admin distingue de una contraseña mala. La clave se exige SIEMPRE
        // adentro, con hash_equals y sin el tri-estado de admin.api.key (ClaveEstrictaDeAdmin): IaApp/1_Token_y_rutas_de_la_app_Test
        // y IaApp/3_Bloques_progreso_e_imagenes_Test prueban el 401 sin clave y con clave equivocada.
        'POST api/admin-sync/ia-app/token'  => 'El admin pide el token de la app del dueño. Clave estricta adentro (ClaveEstrictaDeAdmin); la contraseña se valida antes de revelar nada.',
        'GET api/admin-sync/ia-app/dueno'   => 'El admin arma su directorio con el documento del dueño. Clave estricta adentro (ClaveEstrictaDeAdmin).',
        'POST api/admin-sync/ia-imagenes/{uuid}/resultado' => 'El admin entrega la imagen generada de un pedido del agente. Clave estricta adentro (ClaveEstrictaDeAdmin), idempotente.',
        // Misión agente-mejoras-uso-real (29/10/2026): el Excel de exportar_excel, que el dueño abre desde WhatsApp sin
        // sesión. ChatIa/95_Exportar_excel_del_agente_Test prueba el 404 sin token, con token equivocado, vencido y ajeno.
        'GET asistente/archivo/{uuid}' => 'Excel que armó el agente personal: token aleatorio de 48 caracteres guardado como sha256 (hash_equals), vence a los 7 días, el archivo sale de la fila y de la carpeta de su dueño en el disco privado (ArchivosDelAgenteIaHelper::para_descargar); throttle 60/min.',
        // Misión whatsapp-aviso-pedido (25/11/2026, contrato C2, decisión P3 de Lucas): el empuje inmediato del aviso de pedido nuevo.
        'POST api/tienda/pedidos/{id}/aviso-al-asistente' => 'La llama tienda-api apenas crea el pedido y no comparte ningún secreto con empresa (decisión P3 de Lucas: sin clave). Sólo adelanta un aviso que igual saldría: valida que el pedido sea del dueño de la instancia y de los últimos 30 minutos (404 si no), que el dueño tenga Agentes de IA, la casilla prendida y el canal conectado; empuja una sola vez por pedido y responde 202 {motivo}; throttle 60/min. Lo prueban AsistenteWhatsapp/43_Aviso_de_pedido_inmediato_Test.',
        // Misión mcp-chatgpt-oauth (14/12/2026): el servidor OAuth con el que ChatGPT se conecta al MCP. Todo da 404 con mcp_oauth.enabled=false.
        'GET .well-known/oauth-protected-resource' => 'Metadatos del recurso protegido (RFC 9728): sólo direcciones del servidor y el nombre del negocio, ningún dato privado. Los pide ChatGPT antes de tener credencial.',
        'GET .well-known/oauth-protected-resource/api/mcp' => 'Igual que el anterior, en la ubicación exacta de la RFC 9728 para api/mcp; es la que anuncia el WWW-Authenticate del 401.',
        'GET .well-known/oauth-authorization-server' => 'Metadatos del servidor de autorización (RFC 8414): sólo direcciones y capacidades, sin datos privados.',
        'GET .well-known/openid-configuration' => 'Los mismos metadatos del servidor en la ubicación OIDC; en hosting compartido es la única alcanzable bajo /public.',
        'GET mcp/oauth/authorize' => 'Pantalla de consentimiento que abre ChatGPT en el navegador: valida cliente registrado, redirect_uri exacto y PKCE S256; no muestra datos del negocio salvo su nombre; cabeceras contra clickjacking; throttle 30/min.',
        'POST mcp/oauth/authorize' => 'Envío del consentimiento: CSRF de la sesión, pedido revalidado, documento + contraseña con un Hash::check siempre, 5 intentos por documento e IP y throttle 10/min; no inicia sesión ni toca el candado de sesión única (Oauth_autorizacion_Test).',
        'POST api/mcp/oauth/register' => 'Registro dinámico de cliente (RFC 7591): sólo cliente público, redirect_uris https de chatgpt.com con las dos rutas de OpenAI; throttle 20/hora (Oauth_registro_Test).',
        'POST api/mcp/oauth/token' => 'Canje del código (PKCE S256, un solo uso, 5 min) o del refresh token (rotación y revocación de la familia al reusarlo); guarda sólo sha256; throttle 60/min (Oauth_token_Test).',
    ];

    /**
     * Toda ruta sin protector está en PUBLICAS. La que no, falla con un mensaje que dice qué hacer.
     *
     * @test
     */
    public function toda_ruta_sin_proteccion_esta_declarada_publica_con_su_motivo()
    {
        $sin_declarar = [];

        foreach (Route::getRoutes()->getRoutes() as $ruta) {

            if ($this->tiene_protector($ruta)) {
                continue;
            }

            $clave = $this->clave_de($ruta);

            if (!array_key_exists($clave, self::PUBLICAS)) {
                $sin_declarar[] = $clave . '  (' . $ruta->getActionName() . ')';
            }
        }

        $this->assertSame([], $sin_declarar,
            "Hay rutas SIN protección que no están declaradas públicas:\n  " . implode("\n  ", $sin_declarar) . "\n"
            . 'Si es de mantenimiento o debug, movela a routes/mantenimiento.php (queda cerrada sola). Si es de un comercio, '
            . 'protegela (auth:sanctum en api.php, descarga.comercio en web.php). Si tiene que ser pública, agregala a '
            . 'PUBLICAS de este test con su motivo.'
        );
    }

    /**
     * Cada entrada de PUBLICAS existe en el router, sigue sin protector y tiene motivo. Si una se borra,
     * se renombra o se protege, la lista tiene que acompañar: si no, deja de describir lo que hay.
     *
     * @test
     */
    public function cada_ruta_declarada_publica_existe_y_sigue_sin_proteccion()
    {
        $por_clave = [];

        foreach (Route::getRoutes()->getRoutes() as $ruta) {
            $por_clave[$this->clave_de($ruta)] = $ruta;
        }

        foreach (self::PUBLICAS as $clave => $motivo) {

            $this->assertArrayHasKey($clave, $por_clave, 'La ruta ' . $clave . ' de PUBLICAS ya no existe en el router: sacala de la lista.');

            $this->assertNotSame('', trim($motivo), 'La ruta ' . $clave . ' está declarada pública sin motivo.');

            $this->assertFalse($this->tiene_protector($por_clave[$clave]), 'La ruta ' . $clave . ' ya tiene protector: sacala de PUBLICAS.');
        }
    }

    /**
     * El guardián no es ciego: las rutas que la misión cerró las ve como protegidas, y una ruta nueva
     * sin protección registrada acá mismo la ve como pública sin declarar.
     *
     * @test
     */
    public function el_guardian_ve_lo_que_tiene_que_ver()
    {
        foreach (['helpers/{method}/{param?}/{param_2?}', 'cambiar-bbdd/{company_name}/{bbbdd_destino}', 'extensiones', 'register-user/{name}/{doc_number}/{company_name}/{iva_included}/{extencions_id}/{database?}'] as $uri) {
            $ruta = $this->ruta_get($uri);

            $this->assertNotNull($ruta, 'No existe la ruta ' . $uri . '.');
            $this->assertTrue($this->tiene_protector($ruta), 'El guardián no ve protegida a ' . $uri . '.');
        }

        // Una ruta nueva en el grupo `web`, sin nada más: exactamente el caso que se repitió durante años.
        $nueva = Route::middleware('web')->get('/_ruta_nueva_del_guardian', function () {
            return 'nada';
        });

        $this->assertFalse($this->tiene_protector($nueva), 'Una ruta con solo `web` tiene que contar como desprotegida.');
        $this->assertArrayNotHasKey($this->clave_de($nueva), self::PUBLICAS);
    }

    /**
     * ¿Pasa por alguno de los PROTECTORES? Se mira el middleware resuelto, sin los parámetros
     * (`Authenticate:sanctum`, `RutaDeMantenimiento:demo`, `DescargaDelComercio:sale,id`...).
     *
     * @param  RutaDeLaravel  $ruta
     * @return bool
     */
    protected function tiene_protector(RutaDeLaravel $ruta)
    {
        foreach (app('router')->gatherRouteMiddleware($ruta) as $middleware) {

            if (!is_string($middleware)) {
                continue;
            }

            $clase = explode(':', $middleware, 2)[0];

            if (in_array($clase, self::PROTECTORES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * "MÉTODOS uri", con los métodos sin HEAD separados por `|`.
     *
     * @param  RutaDeLaravel  $ruta
     * @return string
     */
    protected function clave_de(RutaDeLaravel $ruta)
    {
        return implode('|', $this->metodos_sin_head($ruta)) . ' ' . $ruta->uri();
    }

    /**
     * La ruta GET con esa URI, o null.
     *
     * @param  string  $uri
     * @return RutaDeLaravel|null
     */
    protected function ruta_get($uri)
    {
        foreach (Route::getRoutes()->getRoutes() as $ruta) {
            if ($ruta->uri() === $uri && in_array('GET', $ruta->methods(), true)) {
                return $ruta;
            }
        }

        return null;
    }
}
