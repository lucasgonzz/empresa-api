<?php

namespace App\Services\Meta;

use App\Models\MetaPublicacion;
use App\Models\OauthState;
use App\Models\Platform;
use App\Models\PlatformConnector;
use App\Services\MercadoLibre\MercadoLibreConexionService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * La conexión de la cuenta de Meta del comercio (Facebook, Instagram y anuncios), misión
 * meta-conexion-clientes (10/12/2026): el connect, el callback con el canje del ticket, el estado, los
 * activos (Páginas, Instagram y cuentas publicitarias), la selección y la desconexión.
 *
 * 🔴 EL SECRET NO ESTÁ ACÁ. El diálogo de Meta y el canje del `code` los hace el admin (api-admin), que
 * entrega el token con un TICKET de un solo uso:
 *   1. `url_de_conexion()` arma el `state` (`<64>_<host>`, igual que Mercado Libre) y manda al dueño al admin.
 *   2. El admin lo lleva a Meta, canjea el code y vuelve a `GET /platform-connector/meta/callback?state&ticket`.
 *   3. `procesar_callback()` consume el state (un solo uso) y canjea el ticket server-to-server contra el admin
 *      (`POST /api/inbound/meta/canje`, con la clave que esta empresa le manda al admin). El token queda en
 *      `platform_connectors.access_token`, CIFRADO por el cast del modelo. Un solo secreto por comercio: el
 *      token de la Página se pide en el momento (`GET {page}?fields=access_token`), no se guarda.
 *
 * Lo no secreto (Página, Instagram, cuenta publicitaria elegidas, tipo de token, permisos) vive en
 * `extra_config`. El token NUNCA sale en una respuesta ni en un log.
 *
 * Los métodos que pueden fallar por una regla de negocio devuelven `['error' => codigo, 'message' => texto,
 * 'status' => http]` en lugar de lanzar: el controlador sólo traduce.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaConexionService
{
    /**
     * Los 8 permisos que usa la conexión completa. Lo que hoy se le reclama al dueño sale de
     * `permisos_pedidos()`: `ads_management` cuenta sólo con los anuncios prendidos.
     */
    const PERMISOS_PEDIDOS = [
        'pages_show_list', 'pages_read_engagement', 'pages_manage_posts', 'instagram_basic',
        'instagram_content_publish', 'business_management', 'ads_read', 'ads_management',
    ];

    /** Los 64 alfanuméricos del state (lo genera `OauthState`). */
    const REGEX_CODIGO = '/^[A-Za-z0-9]{64}$/';

    /**
     * Forma aceptada del ticket del admin: alfanumérico y de largo razonable. El admin lo emite de 64 y valida su
     * propia forma al canjear (422 si está mal formado); acá sólo se filtra lo que claramente no es un ticket antes
     * de salir al admin, sin atarse al largo exacto para no romper si el admin lo cambia.
     */
    const REGEX_TICKET = '/^[A-Za-z0-9]{32,128}$/';

    /** Segundos de espera del canje del ticket contra el admin (C4). */
    const TIMEOUT_DEL_CANJE = 15;

    /** Claves de `extra_config` que son la SELECCIÓN del dueño (se borran al desconectar). */
    const CLAVES_DE_SELECCION = [
        'pagina_id', 'pagina_nombre', 'instagram_id', 'instagram_usuario',
        'cuenta_publicitaria_id', 'cuenta_publicitaria_nombre', 'cuenta_publicitaria_moneda',
    ];

    /**
     * true si la función está prendida para esta instalación (`META_CONEXION_DISPONIBLE`).
     *
     * @return bool
     */
    public static function disponible()
    {
        return (bool) config('services.meta.disponible');
    }

    /**
     * Los permisos que esta instalación necesita hoy (misión meta-app-review, 23/12/2026).
     *
     * Meta aprueba `ads_management` en una segunda presentación: con `META_ANUNCIOS_DISPONIBLE` apagado nadie lo
     * usa, y pedirlo le mostraría «Faltan permisos» a todo comercio que conecte.
     *
     * @return array<int,string>
     */
    public static function permisos_pedidos()
    {
        if (config('services.meta.anuncios_disponibles')) {

            return self::PERMISOS_PEDIDOS;
        }

        return array_values(array_diff(self::PERMISOS_PEDIDOS, ['ads_management']));
    }

    /* ─────────────────────────────── connect ─────────────────────────────── */

    /**
     * La URL del admin a la que la SPA manda al dueño para conectar (`<relay>/conectar?state=<64>_<host>`).
     *
     * Deja el conector `meta` del comercio (lo crea en `sin_conectar` si falta) con un state de un solo uso
     * atado a él. Armar la URL es local: no sale ningún pedido.
     *
     * @param  int  $user_id  Comercio (owner) que conecta.
     * @param  string|null  $host  Host de esta API (`$request->getHost()`), para que el admin sepa a quién volver.
     * @return array  `['url' => ...]` o `['error', 'message', 'status']`.
     */
    public function url_de_conexion($user_id, $host = null)
    {
        if (!self::disponible()) {

            return $this->error('no_disponible', 'Conectar Facebook e Instagram todavía no está disponible. Muy pronto vas a poder hacerlo desde acá.', 409);
        }

        if (trim((string) config('services.admin_api.inbound_key')) === '') {

            return $this->error('sin_credencial_admin', 'Este sistema todavía no tiene la credencial para conectar con Meta. Avisá a soporte para que la cargue.', 409);
        }

        $host = strtolower(trim((string) $host));

        if (preg_match(MercadoLibreConexionService::REGEX_HOST, $host) !== 1) {

            return $this->error('host_invalido', 'No pudimos identificar la dirección de este sistema para volver desde Meta. Avisá a soporte.', 422);
        }

        Platform::firstOrCreate(['slug' => Platform::SLUG_META], ['name' => 'Meta']);

        $conector = PlatformConnector::find_or_create_for_user_and_slug((int) $user_id, Platform::SLUG_META);

        if (!$conector) {

            return $this->error('no_disponible', 'No pudimos preparar la conexión con Meta. Avisá a soporte.', 409);
        }

        $state = OauthState::create_for_connector($conector);

        return ['url' => rtrim((string) config('services.meta.relay_url'), '/') . '/conectar?state=' . $state . '_' . $host];
    }

    /* ─────────────────────────────── callback ─────────────────────────────── */

    /**
     * Atiende `GET /platform-connector/meta/callback?state&(ticket|error)`: consume el state, canjea el ticket
     * contra el admin, guarda el token cifrado y elige solos lo que sea único. Responde una página HTML corta
     * que NUNCA lleva el token.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function procesar_callback(Request $request)
    {
        $state = (string) $request->query('state', '');

        if (preg_match(self::REGEX_CODIGO, $state) !== 1) {

            return $this->pagina('No pudimos conectar', 'El enlace venció, volvé a conectar desde el sistema (Integraciones → Facebook e Instagram).', 400);
        }

        // Un solo uso: el segundo intento con el mismo state (un replay, o un link viejo) no canjea nada.
        $registro = OauthState::consume($state);

        if (!$registro || !$registro->platform_connector_id) {

            return $this->pagina('No pudimos conectar', 'El enlace venció o ya se usó, volvé a conectar desde el sistema (Integraciones → Facebook e Instagram).', 400);
        }

        $conector = PlatformConnector::with('platform')->find((int) $registro->platform_connector_id);

        if (!$conector || !$conector->platform || $conector->platform->slug !== Platform::SLUG_META || (int) $conector->user_id !== (int) $registro->user_id) {

            return $this->pagina('No pudimos conectar', 'El enlace venció, volvé a conectar desde el sistema (Integraciones → Facebook e Instagram).', 400);
        }

        $error = (string) $request->query('error', '');

        if ($error !== '') {

            if ($error === 'access_denied') {

                return $this->pagina('Cancelaste la conexión', 'No se guardó nada. Cuando quieras, volvé a conectar desde Integraciones → Facebook e Instagram.', 200);
            }

            return $this->pagina('No pudimos conectar', $this->mensaje_de_error_del_admin($error), 400);
        }

        $ticket = (string) $request->query('ticket', '');

        if (preg_match(self::REGEX_TICKET, $ticket) !== 1) {

            return $this->pagina('No pudimos conectar', 'El enlace venció, volvé a conectar desde el sistema (Integraciones → Facebook e Instagram).', 400);
        }

        $canje = $this->canjear_el_ticket($ticket);

        if (isset($canje['error'])) {

            return $this->pagina('No pudimos conectar', $canje['message'], 400);
        }

        $this->guardar_la_conexion($conector, $canje['datos']);

        return $this->pagina('Conexión exitosa', 'Tu cuenta de Meta quedó conectada. Ya podés cerrar esta ventana y volver al sistema.', 200);
    }

    /**
     * Canjea el ticket contra el admin (C4): `POST <admin>/api/inbound/meta/canje` con la clave que esta empresa
     * le manda al admin y `{"ticket"}`. Sin redirecciones.
     *
     * @param  string  $ticket  64 alfanuméricos.
     * @return array  `['datos' => respuesta del admin]` o `['error', 'message']`.
     */
    protected function canjear_el_ticket($ticket)
    {
        $clave = trim((string) config('services.admin_api.inbound_key'));

        if ($clave === '') {

            return $this->error('sin_credencial_admin', 'Este sistema todavía no tiene la credencial para conectar con Meta. Avisá a soporte para que la cargue.', 409);
        }

        $url = rtrim((string) config('services.meta.admin_url'), '/') . '/api/inbound/meta/canje';

        try {

            $respuesta = Http::withHeaders(['X-Admin-Api-Key' => $clave])
                ->acceptJson()
                ->asJson()
                ->timeout(self::TIMEOUT_DEL_CANJE)
                ->withOptions(['allow_redirects' => false])
                ->post($url, ['ticket' => $ticket]);

        } catch (\Throwable $e) {

            Log::warning('[META_CONEXION] el admin no respondió al canje del ticket: ' . get_class($e));

            return $this->error('admin_no_responde', 'No pudimos completar la conexión con Meta en este momento. Probá de nuevo en unos minutos.', 502);
        }

        if ($respuesta->status() === 404 || $respuesta->status() === 422) {

            return $this->error('ticket_vencido', 'El enlace venció, volvé a conectar desde el sistema (Integraciones → Facebook e Instagram).', 400);
        }

        if ($respuesta->status() === 401) {

            Log::warning('[META_CONEXION] el admin rechazó la credencial de esta instalación al canjear el ticket.');

            return $this->error('credencial_rechazada', 'No pudimos completar la conexión: el admin no reconoce la credencial de este sistema. Avisá a soporte.', 400);
        }

        $datos = $respuesta->json();

        if (!$respuesta->successful() || !is_array($datos) || empty($datos['ok']) || !isset($datos['access_token']) || !is_string($datos['access_token']) || $datos['access_token'] === '') {

            Log::warning('[META_CONEXION] respuesta inesperada del admin al canjear el ticket (estado ' . $respuesta->status() . ').');

            return $this->error('canje_fallido', 'No pudimos completar la conexión con Meta. Probá de nuevo en unos minutos.', 400);
        }

        return ['datos' => $datos];
    }

    /**
     * Guarda el token y los datos de la cuenta en el conector, y elige solos la Página, el Instagram y la cuenta
     * publicitaria cuando son únicos (o cuando ya estaban elegidos y siguen existiendo).
     *
     * Si Graph no responde al listar los activos la conexión queda guardada igual: el dueño elige después.
     *
     * @param  \App\Models\PlatformConnector  $conector
     * @param  array  $canje  La respuesta del admin (C4).
     * @return void
     */
    protected function guardar_la_conexion(PlatformConnector $conector, array $canje)
    {
        $anterior = is_array($conector->extra_config) ? $conector->extra_config : [];

        $extra = [
            'tipo_token'         => isset($canje['token_type']) ? (string) $canje['token_type'] : null,
            'scopes'             => isset($canje['scopes']) && is_array($canje['scopes']) ? array_values($canje['scopes']) : [],
            'cuenta_meta_nombre' => isset($canje['meta_user_name']) ? (string) $canje['meta_user_name'] : null,
            'conectada_at'       => Carbon::now()->toDateTimeString(),
        ];

        $conector->access_token = (string) $canje['access_token'];
        $conector->refresh_token = null;
        $conector->platform_user_id = isset($canje['meta_user_id']) ? (string) $canje['meta_user_id'] : null;
        $conector->expires_at = !empty($canje['expires_at']) ? Carbon::parse($canje['expires_at']) : null;
        $conector->status = PlatformConnector::STATUS_CONECTADO;
        $conector->error_message = null;
        $conector->extra_config = $extra;
        $conector->save();

        try {

            $activos = $this->leer_activos((string) $canje['access_token']);

        } catch (MetaGraphException $e) {

            Log::warning('[META_CONEXION] no se pudieron listar los activos al conectar (estado ' . $e->status() . ', código ' . $e->meta_code() . ').');

            return;
        }

        $extra = array_merge($extra, $this->elegir_activos($activos, $anterior));

        $conector->extra_config = $extra;
        $conector->save();
    }

    /**
     * Qué Página, Instagram y cuenta publicitaria quedan elegidos: la que ya estaba (si sigue existiendo) o la
     * única que hay. Si hay varias y ninguna elegida, queda sin elegir (lo hace el dueño).
     *
     * @param  array  $activos  `leer_activos()`.
     * @param  array  $anterior  `extra_config` previo del conector.
     * @return array  Claves de CLAVES_DE_SELECCION.
     */
    protected function elegir_activos(array $activos, array $anterior)
    {
        $elegidos = [];

        $pagina = $this->elegir_uno($activos['paginas'], isset($anterior['pagina_id']) ? $anterior['pagina_id'] : null);

        if ($pagina) {

            $elegidos['pagina_id'] = (string) $pagina['id'];
            $elegidos['pagina_nombre'] = (string) $pagina['nombre'];

            if (!empty($pagina['instagram'])) {

                $elegidos['instagram_id'] = (string) $pagina['instagram']['id'];
                $elegidos['instagram_usuario'] = (string) $pagina['instagram']['usuario'];
            }
        }

        $cuenta = $this->elegir_uno($activos['cuentas_publicitarias'], isset($anterior['cuenta_publicitaria_id']) ? $anterior['cuenta_publicitaria_id'] : null);

        if ($cuenta) {

            $elegidos['cuenta_publicitaria_id'] = (string) $cuenta['id'];
            $elegidos['cuenta_publicitaria_nombre'] = (string) $cuenta['nombre'];
            $elegidos['cuenta_publicitaria_moneda'] = (string) $cuenta['moneda'];
        }

        return $elegidos;
    }

    /**
     * De una lista de activos: el que tenía elegido si sigue ahí, o el único si hay uno solo, o null.
     *
     * @param  array  $lista
     * @param  mixed  $id_anterior
     * @return array|null
     */
    protected function elegir_uno(array $lista, $id_anterior)
    {
        if (!empty($id_anterior)) {

            foreach ($lista as $item) {

                if ((string) $item['id'] === (string) $id_anterior) {

                    return $item;
                }
            }
        }

        return count($lista) === 1 ? $lista[0] : null;
    }

    /**
     * El texto para el dueño cuando el admin volvió con un `error` (no `access_denied`).
     *
     * @param  string  $error
     * @return string
     */
    protected function mensaje_de_error_del_admin($error)
    {
        if ($error === 'cliente_sin_credencial') {

            return 'Este sistema todavía no tiene la credencial para conectar con Meta. Avisá a soporte para que la cargue.';
        }

        return 'No pudimos completar la conexión con Meta. Probá de nuevo; si sigue igual, avisá a soporte.';
    }

    /* ─────────────────────────────── estado ─────────────────────────────── */

    /**
     * El estado de la conexión para la SPA (`conexion` del contrato C1). Se arma con lo guardado: no consulta a
     * Graph. NUNCA incluye el token.
     *
     * `estado`: `sin_conectar` (sin conector o sin token), `reconectar` (el conector quedó en `error`, o es un
     * token de usuario ya vencido) o `conectada`.
     *
     * @param  int  $user_id  Comercio (owner).
     * @return array
     */
    public function estado($user_id)
    {
        $conexion = [
            'disponible'          => self::disponible(),
            'estado'              => 'sin_conectar',
            'mensaje'             => null,
            'tipo_token'          => null,
            'vence_at'            => null,
            'conectada_at'        => null,
            'cuenta_meta'         => null,
            'pagina'              => null,
            'instagram'           => null,
            'cuenta_publicitaria' => null,
            'permisos_faltantes'  => [],
        ];

        $conector = $this->conector($user_id);

        if (!$conector || !$this->tiene_token($conector)) {

            return $conexion;
        }

        $extra = is_array($conector->extra_config) ? $conector->extra_config : [];
        $scopes = isset($extra['scopes']) && is_array($extra['scopes']) ? $extra['scopes'] : [];

        $conexion['estado'] = 'conectada';
        $conexion['tipo_token'] = isset($extra['tipo_token']) ? $extra['tipo_token'] : null;
        $conexion['vence_at'] = $conector->expires_at ? $conector->expires_at->toIso8601String() : null;
        $conexion['conectada_at'] = !empty($extra['conectada_at']) ? Carbon::parse($extra['conectada_at'])->toIso8601String() : null;
        $conexion['cuenta_meta'] = ['id' => (string) $conector->platform_user_id, 'nombre' => isset($extra['cuenta_meta_nombre']) ? $extra['cuenta_meta_nombre'] : null];
        $conexion['permisos_faltantes'] = array_values(array_diff(self::permisos_pedidos(), $scopes));

        if (!empty($extra['pagina_id'])) {

            $conexion['pagina'] = ['id' => (string) $extra['pagina_id'], 'nombre' => isset($extra['pagina_nombre']) ? $extra['pagina_nombre'] : null];
        }

        if (!empty($extra['instagram_id'])) {

            $conexion['instagram'] = ['id' => (string) $extra['instagram_id'], 'usuario' => isset($extra['instagram_usuario']) ? $extra['instagram_usuario'] : null];
        }

        if (!empty($extra['cuenta_publicitaria_id'])) {

            $conexion['cuenta_publicitaria'] = [
                'id'     => (string) $extra['cuenta_publicitaria_id'],
                'nombre' => isset($extra['cuenta_publicitaria_nombre']) ? $extra['cuenta_publicitaria_nombre'] : null,
                'moneda' => isset($extra['cuenta_publicitaria_moneda']) ? $extra['cuenta_publicitaria_moneda'] : null,
            ];
        }

        if ($conector->status === PlatformConnector::STATUS_ERROR) {

            $conexion['estado'] = 'reconectar';
            $conexion['mensaje'] = !empty($conector->error_message)
                ? (string) $conector->error_message
                : 'La conexión con Meta dejó de funcionar. Volvé a conectar para seguir publicando.';

        } elseif ($this->token_de_usuario_vencido($conector)) {

            $conexion['estado'] = 'reconectar';
            $conexion['mensaje'] = 'La conexión con Meta venció. Volvé a conectar para seguir publicando.';
        }

        return $conexion;
    }

    /**
     * El conector `meta` del comercio, o null si nunca conectó.
     *
     * @param  int  $user_id
     * @return \App\Models\PlatformConnector|null
     */
    public function conector($user_id)
    {
        return PlatformConnector::find_for_user_and_slug((int) $user_id, Platform::SLUG_META);
    }

    /**
     * true si el conector guarda un token (sin desencriptarlo).
     *
     * @param  \App\Models\PlatformConnector  $conector
     * @return bool
     */
    public function tiene_token(PlatformConnector $conector)
    {
        return !empty($conector->getAttributes()['access_token']);
    }

    /**
     * true si es un token de usuario (el que dura 60 días) con la fecha de vencimiento ya cumplida. El token de
     * usuario del sistema no vence.
     *
     * @param  \App\Models\PlatformConnector  $conector
     * @return bool
     */
    public function token_de_usuario_vencido(PlatformConnector $conector)
    {
        return !empty($conector->expires_at) && $conector->expires_at->isPast();
    }

    /**
     * true si hay un token y no se sabe que esté vencido: lo que hace falta para hablar con Graph.
     *
     * @param  \App\Models\PlatformConnector|null  $conector
     * @return bool
     */
    public function usable(PlatformConnector $conector = null)
    {
        return $conector && $this->tiene_token($conector)
            && $conector->status === PlatformConnector::STATUS_CONECTADO
            && !$this->token_de_usuario_vencido($conector);
    }

    /**
     * Deja el conector en «Reconectar»: Graph dijo que el token ya no sirve (código 190).
     *
     * @param  \App\Models\PlatformConnector  $conector
     * @return void
     */
    public function marcar_para_reconectar(PlatformConnector $conector)
    {
        $conector->status = PlatformConnector::STATUS_ERROR;
        $conector->error_message = 'La conexión con Meta venció o fue revocada. Volvé a conectar para seguir publicando.';
        $conector->save();
    }

    /* ─────────────────────────────── activos y selección ─────────────────────────────── */

    /**
     * Las Páginas (con su Instagram y seguidores) y las cuentas publicitarias a las que el token tiene acceso,
     * leídas de Graph.
     *
     * @param  int  $user_id  Comercio (owner).
     * @return array  `['paginas', 'cuentas_publicitarias']` o `['error', 'message', 'status']`.
     */
    public function activos($user_id)
    {
        $conector = $this->conector($user_id);

        $falla = $this->falla_si_no_usable($conector);

        if ($falla) {

            return $falla;
        }

        try {

            return $this->leer_activos((string) $conector->access_token);

        } catch (MetaGraphException $e) {

            return $this->falla_de_graph($conector, $e);
        }
    }

    /**
     * Guarda la Página y la cuenta publicitaria elegidas. Un id que no está entre los activos no cambia nada.
     *
     * `$seleccion` lleva las claves `pagina_id` y `cuenta_publicitaria_id`: ausente = no se toca, `null` = se
     * deja sin elegir. Al elegir una Página queda su Instagram (o ninguno, si no tiene).
     *
     * @param  int  $user_id  Comercio (owner).
     * @param  array  $seleccion
     * @return array  `['conexion' => ...]` o `['error', 'message', 'status']`.
     */
    public function guardar_seleccion($user_id, array $seleccion)
    {
        $conector = $this->conector($user_id);

        $activos = $this->activos($user_id);

        if (isset($activos['error'])) {

            return $activos;
        }

        $extra = is_array($conector->extra_config) ? $conector->extra_config : [];

        $pagina = null;
        $cuenta = null;

        if (array_key_exists('pagina_id', $seleccion) && !is_null($seleccion['pagina_id']) && $seleccion['pagina_id'] !== '') {

            $pagina = $this->buscar($activos['paginas'], $seleccion['pagina_id']);

            if (!$pagina) {

                return $this->error('pagina_no_disponible', 'Esa Página no está entre las de tu cuenta de Meta. Elegí una de la lista.', 422);
            }
        }

        if (array_key_exists('cuenta_publicitaria_id', $seleccion) && !is_null($seleccion['cuenta_publicitaria_id']) && $seleccion['cuenta_publicitaria_id'] !== '') {

            $cuenta = $this->buscar($activos['cuentas_publicitarias'], $seleccion['cuenta_publicitaria_id']);

            if (!$cuenta) {

                return $this->error('cuenta_no_disponible', 'Esa cuenta publicitaria no está entre las de tu cuenta de Meta. Elegí una de la lista.', 422);
            }
        }

        if (array_key_exists('pagina_id', $seleccion)) {

            foreach (['pagina_id', 'pagina_nombre', 'instagram_id', 'instagram_usuario'] as $clave) {

                unset($extra[$clave]);
            }

            if ($pagina) {

                $extra['pagina_id'] = (string) $pagina['id'];
                $extra['pagina_nombre'] = (string) $pagina['nombre'];

                if (!empty($pagina['instagram'])) {

                    $extra['instagram_id'] = (string) $pagina['instagram']['id'];
                    $extra['instagram_usuario'] = (string) $pagina['instagram']['usuario'];
                }
            }
        }

        if (array_key_exists('cuenta_publicitaria_id', $seleccion)) {

            foreach (['cuenta_publicitaria_id', 'cuenta_publicitaria_nombre', 'cuenta_publicitaria_moneda'] as $clave) {

                unset($extra[$clave]);
            }

            if ($cuenta) {

                $extra['cuenta_publicitaria_id'] = (string) $cuenta['id'];
                $extra['cuenta_publicitaria_nombre'] = (string) $cuenta['nombre'];
                $extra['cuenta_publicitaria_moneda'] = (string) $cuenta['moneda'];
            }
        }

        $conector->extra_config = $extra;
        $conector->save();

        return ['conexion' => $this->estado($user_id)];
    }

    /**
     * Lee de Graph las Páginas (con Instagram y seguidores) y las cuentas publicitarias, ya con la forma del
     * contrato C1.
     *
     * @param  string  $token
     * @return array  `['paginas', 'cuentas_publicitarias']`
     *
     * @throws MetaGraphException
     */
    protected function leer_activos($token)
    {
        $cliente = new MetaGraphClient($token);

        $respuesta_paginas = $cliente->get('me/accounts', [
            'fields' => 'id,name,followers_count,instagram_business_account{id,username}',
            'limit'  => 100,
        ]);

        $respuesta_cuentas = $cliente->get('me/adaccounts', [
            'fields' => 'id,name,currency,account_status',
            'limit'  => 100,
        ]);

        $paginas = [];

        foreach ((isset($respuesta_paginas['data']) && is_array($respuesta_paginas['data']) ? $respuesta_paginas['data'] : []) as $pagina) {

            if (!is_array($pagina) || empty($pagina['id'])) {

                continue;
            }

            // `instagram_business_account` llega como objeto {id, username} o, a veces, como el id suelto.
            $instagram = null;

            $cuenta_instagram = isset($pagina['instagram_business_account']) ? $pagina['instagram_business_account'] : null;

            if (is_array($cuenta_instagram) && !empty($cuenta_instagram['id'])) {

                $instagram = [
                    'id'      => (string) $cuenta_instagram['id'],
                    'usuario' => isset($cuenta_instagram['username']) ? (string) $cuenta_instagram['username'] : '',
                ];

            } elseif ((is_string($cuenta_instagram) || is_int($cuenta_instagram)) && (string) $cuenta_instagram !== '') {

                $instagram = ['id' => (string) $cuenta_instagram, 'usuario' => ''];
            }

            $paginas[] = [
                'id'         => (string) $pagina['id'],
                'nombre'     => isset($pagina['name']) ? (string) $pagina['name'] : '',
                'seguidores' => isset($pagina['followers_count']) ? (int) $pagina['followers_count'] : 0,
                'instagram'  => $instagram,
            ];
        }

        $cuentas = [];

        foreach ((isset($respuesta_cuentas['data']) && is_array($respuesta_cuentas['data']) ? $respuesta_cuentas['data'] : []) as $cuenta) {

            if (!is_array($cuenta) || empty($cuenta['id'])) {

                continue;
            }

            $cuentas[] = [
                'id'     => (string) $cuenta['id'],
                'nombre' => isset($cuenta['name']) ? (string) $cuenta['name'] : '',
                'moneda' => isset($cuenta['currency']) ? (string) $cuenta['currency'] : '',
                'estado' => $this->nombre_del_estado_de_cuenta(isset($cuenta['account_status']) ? $cuenta['account_status'] : null),
            ];
        }

        return ['paginas' => $paginas, 'cuentas_publicitarias' => $cuentas];
    }

    /**
     * El `account_status` numérico de Meta como palabra para el dueño.
     *
     * @param  mixed  $codigo
     * @return string
     */
    protected function nombre_del_estado_de_cuenta($codigo)
    {
        switch ((int) $codigo) {

            case 1:
                return 'activa';

            case 2:
                return 'deshabilitada';

            case 3:
                return 'con deuda';

            case 7:
                return 'en revisión';

            case 9:
            case 101:
                return 'cerrada';

            default:
                return 'desconocido';
        }
    }

    /**
     * El activo de la lista con ese id, o null.
     *
     * @param  array  $lista
     * @param  mixed  $id
     * @return array|null
     */
    protected function buscar(array $lista, $id)
    {
        foreach ($lista as $item) {

            if ((string) $item['id'] === (string) $id) {

                return $item;
            }
        }

        return null;
    }

    /**
     * El error a devolver si el comercio no tiene una conexión con la que hablar con Graph: 409 `sin_conexion`
     * (nunca conectó, o desconectó) o 409 `reconectar` (el token venció). null si se puede seguir.
     *
     * @param  \App\Models\PlatformConnector|null  $conector
     * @return array|null
     */
    public function falla_si_no_usable(PlatformConnector $conector = null)
    {
        if (!$conector || !$this->tiene_token($conector)) {

            return $this->error('sin_conexion', 'Todavía no conectaste tu cuenta de Meta. Conectala desde Integraciones → Facebook e Instagram.', 409);
        }

        if ($conector->status === PlatformConnector::STATUS_ERROR || $this->token_de_usuario_vencido($conector)) {

            return $this->error('reconectar', 'La conexión con Meta venció o fue revocada. Volvé a conectar desde Integraciones → Facebook e Instagram.', 409);
        }

        return null;
    }

    /**
     * Traduce un error de Graph al que ve el que llamó: el token inválido (190) deja el conector en «Reconectar»
     * (409), cualquier otro error es «Meta no responde» (502).
     *
     * @param  \App\Models\PlatformConnector  $conector
     * @param  MetaGraphException  $e
     * @return array
     */
    public function falla_de_graph(PlatformConnector $conector, MetaGraphException $e)
    {
        if ($e->es_token_invalido()) {

            $this->marcar_para_reconectar($conector);

            return $this->error('reconectar', 'La conexión con Meta venció o fue revocada. Volvé a conectar desde Integraciones → Facebook e Instagram.', 409);
        }

        Log::warning('[META_CONEXION] Graph respondió con error (estado ' . $e->status() . ', código ' . $e->meta_code() . ').');

        return $this->error('meta_no_responde', 'Meta no respondió bien en este momento. Probá de nuevo en unos minutos.', 502);
    }

    /* ─────────────────────────────── desconectar y borrar ─────────────────────────────── */

    /**
     * Desconecta la cuenta de Meta del comercio: revoca los permisos en Meta (si falla, igual sigue: el dueño no
     * puede quedar atrapado), borra el token y la selección, y cancela las publicaciones pendientes.
     *
     * @param  int  $user_id  Comercio (owner).
     * @return array  `['conexion' => ...]` (estado `sin_conectar`).
     */
    public function desconectar($user_id)
    {
        $conector = $this->conector($user_id);

        if ($conector && $this->tiene_token($conector)) {

            try {

                (new MetaGraphClient((string) $conector->access_token))->delete('me/permissions');

            } catch (\Throwable $e) {

                // Token vencido o Meta caído: no es motivo para dejar al comercio conectado.
                Log::info('[META_CONEXION] no se pudieron revocar los permisos en Meta al desconectar: ' . get_class($e));
            }
        }

        $this->borrar_la_conexion($user_id);

        return ['conexion' => $this->estado($user_id)];
    }

    /**
     * El borrado que ordena el admin cuando Meta avisa que el usuario quitó la app o pidió borrar sus datos
     * (C6): si algún conector `meta` de esta instalación es de ese `meta_user_id`, se borra su token y se
     * cancelan sus publicaciones pendientes. No llama a Meta (ya lo sabe).
     *
     * @param  string  $meta_user_id  Id de Meta del usuario (`platform_user_id`).
     * @return array  `['borrada' => bool, 'publicaciones_canceladas' => int]`
     */
    public function borrar_por_meta_user_id($meta_user_id)
    {
        $plataforma = Platform::where('slug', Platform::SLUG_META)->first();

        if (!$plataforma) {

            return ['borrada' => false, 'publicaciones_canceladas' => 0];
        }

        $conectores = PlatformConnector::where('platform_id', $plataforma->id)
            ->where('platform_user_id', (string) $meta_user_id)
            ->get();

        $borrada = false;
        $canceladas = 0;

        foreach ($conectores as $conector) {

            if (!$this->tiene_token($conector)) {

                continue;
            }

            $canceladas += $this->borrar_la_conexion($conector->user_id);
            $borrada = true;
        }

        return ['borrada' => $borrada, 'publicaciones_canceladas' => $canceladas];
    }

    /**
     * Borra del conector el token y la selección (queda `sin_conectar`) y cancela las publicaciones pendientes
     * del comercio. Lo ya publicado no se toca.
     *
     * @param  int  $user_id  Comercio (owner).
     * @return int  Cuántas publicaciones se cancelaron.
     */
    protected function borrar_la_conexion($user_id)
    {
        $conector = $this->conector($user_id);

        if ($conector) {

            $conector->access_token = null;
            $conector->refresh_token = null;
            $conector->auth_code = null;
            $conector->expires_at = null;
            $conector->platform_user_id = null;
            $conector->error_message = null;
            $conector->status = PlatformConnector::STATUS_SIN_CONECTAR;
            $conector->extra_config = null;
            $conector->save();
        }

        return (int) MetaPublicacion::where('user_id', (int) $user_id)
            ->where('estado', MetaPublicacion::ESTADO_PENDIENTE)
            ->update(['estado' => MetaPublicacion::ESTADO_CANCELADA, 'error' => 'Se desconectó la cuenta de Meta.', 'updated_at' => Carbon::now()]);
    }

    /* ─────────────────────────────── utilidades ─────────────────────────────── */

    /**
     * Un error de negocio con la forma que el controlador traduce.
     *
     * @param  string  $codigo  `error` del contrato.
     * @param  string  $mensaje  Texto para el dueño.
     * @param  int  $status  Estado HTTP.
     * @return array
     */
    protected function error($codigo, $mensaje, $status)
    {
        return ['error' => $codigo, 'message' => $mensaje, 'status' => $status];
    }

    /**
     * La página HTML corta del callback (nunca lleva el token), sin caché y sin referrer.
     *
     * @param  string  $titulo
     * @param  string  $mensaje
     * @param  int  $status
     * @return \Illuminate\Http\Response
     */
    protected function pagina($titulo, $mensaje, $status)
    {
        $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . e($titulo) . '</title>'
            . '<style>body{font-family:system-ui,sans-serif;background:#f5f6f8;color:#222;margin:0;display:flex;align-items:center;justify-content:center;min-height:100vh}'
            . '.caja{background:#fff;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.08);padding:32px;max-width:420px;margin:16px;text-align:center}'
            . 'h1{font-size:1.25rem;margin:0 0 12px}p{margin:0;line-height:1.5}</style></head>'
            . '<body><div class="caja"><h1>' . e($titulo) . '</h1><p>' . e($mensaje) . '</p></div></body></html>';

        return response($html, $status)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
