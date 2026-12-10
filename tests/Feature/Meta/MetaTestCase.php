<?php

namespace Tests\Feature\Meta;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\ExtencionEmpresa;
use App\Models\Platform;
use App\Models\PlatformConnector;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;

/**
 * Base de los tests de la misión meta-conexion-clientes (10/12/2026): el dueño de un comercio conecta su cuenta
 * de Meta (Facebook, Instagram y anuncios) desde el sistema para que su agente publique, programe y lea el
 * rendimiento de sus campañas.
 *
 * Qué arma esta base (plan §7, molde `IntegracionesMercadoPagoRelayTest`):
 *   - el dueño del fixture de la ferretería con la extensión `agentes_ia` y autenticado (lo hace EmpresaTestCase);
 *   - la configuración `services.meta.*` y las dos claves del admin con valores de prueba;
 *   - el reloj fijo en el jueves 17/12/2026 a las 12:00 (zona de la app, Buenos Aires);
 *   - helpers para dejar un conector `meta` conectado, fakear el admin y Graph, y correr una herramienta del
 *     agente como si la hubiera pedido el modelo.
 *
 * 🔴 NINGÚN test sale a Meta ni al admin real: todo pedido HTTP pasa por `fake_meta()`, que SIEMPRE deja al final
 * un comodín que responde 599. Se registra una sola vez por test (Laravel resuelve el primer stub que coincide, así
 * que un segundo `Http::fake()` quedaría tapado por el comodín del primero): los tests llaman a `fake_meta()` y
 * nunca a `Http::fake()` directo.
 *
 * 🔴 Nombres de contrato (plan §12) que estos tests fijan y que el código de producción tiene que respetar:
 *   rutas C1/C3, headers y body de C4 (empresa → admin), C6 (admin → empresa) y C7 (empresa → Graph).
 *
 * PHP 7.4: sin match, sin ?->, sin str_contains, sin argumentos nombrados.
 */
abstract class MetaTestCase extends EmpresaTestCase
{
    use OtorgaAgentesIa;

    /** Token de Meta que devuelve el canje (el que el comercio guarda cifrado). */
    const TOKEN = 'EAAB-prueba-token';

    /** Token de la Página que Graph entrega con `GET {page}?fields=access_token`. */
    const TOKEN_DE_PAGINA = 'PAGE-TOKEN';

    /** Id de Meta del usuario del sistema (`/me`). */
    const META_USER_ID = '777';

    /** Lo que ESTA empresa le manda al admin (`ADMIN_API_OUTBOUND_KEY`, config `admin_api.inbound_key`). */
    const CLAVE_SALIENTE = 'clave-saliente-hacia-el-admin';

    /** Lo que el admin le manda a esta empresa (`ADMIN_API_INBOUND_KEY`, config `admin_api.api_key`). */
    const CLAVE_ENTRANTE = 'clave-entrante-desde-el-admin';

    /** Origen del admin al que sale el canje del ticket (C4). */
    const ADMIN_URL = 'https://api-admin.comerciocity.com';

    /** Base de los diálogos del admin que arma el `connect` (C1). */
    const RELAY_URL = 'https://api-admin.comerciocity.com/api/meta';

    /** Versión fija de Graph y su base (C7). */
    const GRAPH_VERSION = 'v24.0';
    const GRAPH = 'https://graph.facebook.com/v24.0';

    /** Host de la API del comercio que viaja en el `state` (`<64>_<host>`). */
    const HOST = 'api-cliente-de-prueba.comerciocity.com';

    /** "Ahora" fijo de toda la suite: jueves 17/12/2026 a las 12:00, hora de Buenos Aires. */
    const AHORA = '2026-12-17 12:00:00';

    /** Los 8 permisos que pide la configuración de Login for Business. */
    const PERMISOS = [
        'pages_show_list', 'pages_read_engagement', 'pages_manage_posts', 'instagram_basic',
        'instagram_content_publish', 'business_management', 'ads_read', 'ads_management',
    ];

    /** Las cuatro herramientas del agente, en el orden en que se ofrecen (plan §2, decisión 5). */
    const HERRAMIENTAS = [
        'proponer_publicacion_en_redes',
        'consultar_publicaciones_en_redes',
        'cancelar_publicacion_programada',
        'consultar_rendimiento_de_anuncios',
    ];

    /** @var \App\Models\User El dueño del fixture de la ferretería. */
    protected $dueno;

    /**
     * Prepara al dueño con `agentes_ia`, la configuración de Meta con la función prendida, las claves del admin
     * y el reloj fijo. Cada test que quiera el caso "apagado" o "sin clave" lo pisa después.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();

        $this->otorgar_agentes_ia($this->dueno);

        config([
            'app.USER_ID'                      => $this->dueno->id,
            'services.meta.disponible'         => true,
            'services.meta.relay_url'          => self::RELAY_URL,
            'services.meta.admin_url'          => self::ADMIN_URL,
            'services.meta.graph_version'      => self::GRAPH_VERSION,
            'services.meta.timeout'            => 20,
            'services.admin_api.inbound_key'   => self::CLAVE_SALIENTE,
            'services.admin_api.api_key'       => self::CLAVE_ENTRANTE,
            'services.admin_api.require_api_key' => false,
        ]);

        Carbon::setTestNow(Carbon::parse(self::AHORA));
    }

    /**
     * Suelta el reloj fijo para no contaminar a los tests que corren después.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow(null);

        parent::tearDown();
    }

    /* ─────────────────────────────── conector ─────────────────────────────── */

    /**
     * La plataforma `meta` del catálogo (la crea el connect real con `firstOrCreate`; acá se crea igual si falta).
     * El slug va literal: la constante `Platform::SLUG_META` es parte de lo que se construye.
     *
     * @return \App\Models\Platform
     */
    protected function plataforma_meta()
    {
        return Platform::firstOrCreate(['slug' => 'meta'], ['name' => 'Meta', 'extra_config' => null]);
    }

    /**
     * Las preferencias no secretas de un conector Meta ya conectado (plan §2, decisión 3). Los `$cambios` pisan
     * valores sueltos; una clave en `null` deja ese dato sin elegir.
     *
     * @param  array  $cambios  Claves de `extra_config` a pisar.
     * @return array
     */
    protected function extra_config_conectada(array $cambios = [])
    {
        return array_merge([
            'tipo_token'                 => 'SYSTEM_USER',
            'scopes'                     => array_values(array_diff(self::PERMISOS, ['ads_management', 'business_management'])),
            'cuenta_meta_nombre'         => 'Usuario de sistema',
            'pagina_id'                  => '101',
            'pagina_nombre'              => 'Ferretería Prueba',
            'instagram_id'               => '201',
            'instagram_usuario'          => 'ferreteria.prueba',
            'cuenta_publicitaria_id'     => 'act_301',
            'cuenta_publicitaria_nombre' => 'Cuenta Principal',
            'cuenta_publicitaria_moneda' => 'ARS',
            'conectada_at'               => '2026-12-10 09:00:00',
        ], $cambios);
    }

    /**
     * El conector `meta` del dueño, conectado y con su token (cifrado por el cast del modelo).
     *
     * @param  array  $extra_config  Pisadas de `extra_config_conectada()`.
     * @param  array  $columnas  Columnas del conector a pisar (status, expires_at…).
     * @param  \App\Models\User|null  $duenio  Otro dueño (null = el del fixture).
     * @return \App\Models\PlatformConnector
     */
    protected function conector_meta_conectado(array $extra_config = [], array $columnas = [], $duenio = null)
    {
        $duenio = is_null($duenio) ? $this->dueno : $duenio;

        return PlatformConnector::create(array_merge([
            'user_id'          => $duenio->id,
            'platform_id'      => $this->plataforma_meta()->id,
            'status'           => PlatformConnector::STATUS_CONECTADO,
            'access_token'     => self::TOKEN,
            'platform_user_id' => self::META_USER_ID,
            'extra_config'     => $this->extra_config_conectada($extra_config),
        ], $columnas));
    }

    /**
     * El conector `meta` del dueño sin conectar (lo que existe antes del callback).
     *
     * @return \App\Models\PlatformConnector
     */
    protected function conector_meta_sin_conectar()
    {
        return PlatformConnector::create([
            'user_id'     => $this->dueno->id,
            'platform_id' => $this->plataforma_meta()->id,
            'status'      => PlatformConnector::STATUS_SIN_CONECTAR,
        ]);
    }

    /**
     * El conector `meta` del dueño tal como está en la base, o null si no existe.
     *
     * @param  int|null  $user_id
     * @return \App\Models\PlatformConnector|null
     */
    protected function conector_meta($user_id = null)
    {
        $plataforma = Platform::where('slug', 'meta')->first();

        if (is_null($plataforma)) {
            return null;
        }

        return PlatformConnector::where('user_id', is_null($user_id) ? $this->dueno->id : $user_id)
            ->where('platform_id', $plataforma->id)
            ->first();
    }

    /**
     * La fila cruda del conector (sin casts): sirve para probar que el token NO está en claro en la base.
     *
     * @param  int  $conector_id
     * @return object|null
     */
    protected function fila_cruda_del_conector($conector_id)
    {
        return DB::table('platform_connectors')->where('id', $conector_id)->first();
    }

    /* ─────────────────────────────── fakes: admin y Graph ─────────────────────────────── */

    /**
     * Registra los stubs HTTP del test y deja AL FINAL un comodín 599: cualquier pedido no previsto falla fuerte
     * en vez de salir a la red. Los patrones se escriben sin esquema (`graph.facebook.com/v24.0/...`).
     *
     * @param  array  $stubs  Patrón de URL => respuesta (`Http::response(...)`).
     * @return void
     */
    protected function fake_meta(array $stubs = [])
    {
        $stubs['*'] = Http::response(['error' => 'pedido sin stub en el test'], 599);

        Http::fake($stubs);
    }

    /**
     * URL completa de Graph para una ruta (`101/photos` → `https://graph.facebook.com/v24.0/101/photos`).
     *
     * @param  string  $ruta
     * @return string
     */
    protected function url_de_graph($ruta)
    {
        return self::GRAPH . '/' . ltrim($ruta, '/');
    }

    /**
     * Patrón de `Http::fake` para una ruta de Graph (con o sin query).
     *
     * @param  string  $ruta  Ruta (`me/accounts`) o con comodín (`me/accounts*`).
     * @return string
     */
    protected function patron_graph($ruta)
    {
        return 'graph.facebook.com/' . self::GRAPH_VERSION . '/' . ltrim($ruta, '/');
    }

    /**
     * La respuesta de `me/accounts` con las dos páginas de la escena: la 101 (con Instagram 201 y 1500 seguidores)
     * y la 102 (sin Instagram).
     *
     * @return array
     */
    protected function paginas_varias()
    {
        return ['data' => [
            [
                'id'                        => '101',
                'name'                      => 'Ferretería Prueba',
                'followers_count'           => 1500,
                'instagram_business_account' => ['id' => '201', 'username' => 'ferreteria.prueba'],
            ],
            ['id' => '102', 'name' => 'Otra Página', 'followers_count' => 0],
        ]];
    }

    /**
     * La respuesta de `me/accounts` con una sola página (la 101): se auto-elige al conectar.
     *
     * @return array
     */
    protected function pagina_unica()
    {
        return ['data' => [$this->paginas_varias()['data'][0]]];
    }

    /**
     * La respuesta de `me/adaccounts` con las dos cuentas publicitarias de la escena.
     *
     * @return array
     */
    protected function cuentas_varias()
    {
        return ['data' => [
            ['id' => 'act_301', 'name' => 'Cuenta Principal', 'currency' => 'ARS', 'account_status' => 1],
            ['id' => 'act_302', 'name' => 'Cuenta Secundaria', 'currency' => 'ARS', 'account_status' => 1],
        ]];
    }

    /**
     * La respuesta de `me/adaccounts` con una sola cuenta (la act_301): se auto-elige al conectar.
     *
     * @return array
     */
    protected function cuenta_unica()
    {
        return ['data' => [$this->cuentas_varias()['data'][0]]];
    }

    /**
     * El cuerpo de error de Graph (`error.code` incluido) para armar `Http::response($cuerpo, $status)`.
     *
     * @param  int  $codigo  Código de Meta (190 = token inválido o vencido).
     * @param  string  $mensaje
     * @return array
     */
    protected function error_de_graph($codigo, $mensaje = 'Error de prueba')
    {
        return ['error' => ['message' => $mensaje, 'type' => 'OAuthException', 'code' => $codigo]];
    }

    /**
     * La respuesta 200 del canje del ticket en el admin (CA4 / C4).
     *
     * @return array
     */
    protected function respuesta_de_canje()
    {
        return [
            'ok'            => true,
            'access_token'  => self::TOKEN,
            'token_type'    => 'SYSTEM_USER',
            'expires_at'    => null,
            'meta_user_id'  => self::META_USER_ID,
            'meta_user_name' => 'Usuario de sistema',
            'scopes'        => array_values(array_diff(self::PERMISOS, ['ads_management'])),
            'graph_version' => self::GRAPH_VERSION,
        ];
    }

    /**
     * Los stubs de una publicación completa: token de Página, foto, feed, contenedor de Instagram y publicación.
     *
     * @return array
     */
    protected function stubs_de_publicacion()
    {
        return [
            $this->patron_graph('101/photos')        => Http::response(['id' => '9', 'post_id' => '101_9'], 200),
            $this->patron_graph('101/feed')          => Http::response(['id' => '101_7'], 200),
            $this->patron_graph('201/media')         => Http::response(['id' => 'c1'], 200),
            $this->patron_graph('201/media_publish') => Http::response(['id' => 'm1'], 200),
            $this->patron_graph('101?*')             => Http::response(['access_token' => self::TOKEN_DE_PAGINA, 'id' => '101'], 200),
        ];
    }

    /* ─────────────────────────────── inspección de pedidos ─────────────────────────────── */

    /**
     * Los pedidos HTTP que salieron hacia Graph, en orden.
     *
     * @return array<int,\Illuminate\Http\Client\Request>
     */
    protected function pedidos_a_graph()
    {
        $pedidos = [];

        foreach (Http::recorded()->all() as $par) {
            if (strpos($par[0]->url(), 'graph.facebook.com') !== false) {
                $pedidos[] = $par[0];
            }
        }

        return $pedidos;
    }

    /**
     * Los pedidos a Graph que ESCRIBEN (todo lo que no es GET).
     *
     * @return array<int,\Illuminate\Http\Client\Request>
     */
    protected function escrituras_a_graph()
    {
        return array_values(array_filter($this->pedidos_a_graph(), function ($pedido) {
            return strtoupper($pedido->method()) !== 'GET';
        }));
    }

    /**
     * ¿El pedido es de ese método a esa ruta de Graph (ignora la query)?
     *
     * @param  \Illuminate\Http\Client\Request  $pedido
     * @param  string  $metodo
     * @param  string  $ruta  Ruta relativa a la versión (`101/photos`).
     * @return bool
     */
    protected function es_pedido($pedido, $metodo, $ruta)
    {
        $sin_query = explode('?', $pedido->url())[0];

        return strtoupper($pedido->method()) === strtoupper($metodo) && $sin_query === $this->url_de_graph($ruta);
    }

    /**
     * El pedido de ese método y ruta de Graph, o null si no salió.
     *
     * @param  string  $metodo
     * @param  string  $ruta
     * @return \Illuminate\Http\Client\Request|null
     */
    protected function pedido_a($metodo, $ruta)
    {
        foreach ($this->pedidos_a_graph() as $pedido) {
            if ($this->es_pedido($pedido, $metodo, $ruta)) {
                return $pedido;
            }
        }

        return null;
    }

    /**
     * Los parámetros de la query de un pedido GET.
     *
     * @param  \Illuminate\Http\Client\Request  $pedido
     * @return array
     */
    protected function query_de($pedido)
    {
        parse_str((string) parse_url($pedido->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * El token con el que salió un pedido (`Authorization: Bearer <token>`), o null.
     *
     * @param  \Illuminate\Http\Client\Request  $pedido
     * @return string|null
     */
    protected function bearer_de($pedido)
    {
        $cabecera = $pedido->header('Authorization');
        $valor = is_array($cabecera) && isset($cabecera[0]) ? $cabecera[0] : null;

        return is_string($valor) && strpos($valor, 'Bearer ') === 0 ? substr($valor, 7) : null;
    }

    /* ─────────────────────────────── escena del agente ─────────────────────────────── */

    /**
     * Una conversación del dueño (panel web) con su mensaje `assistant` listo y con acciones habilitadas, que es
     * donde el modelo deja las tarjetas. `$persona` es quien habla (null = el dueño).
     *
     * @param  \App\Models\User|null  $persona
     * @param  bool  $desatendido  true = el turno lo despertó una tarea programada (mensaje `tarea_programada`).
     * @return array{conversacion: \App\Models\AiConversation, assistant: \App\Models\AiMessage}
     */
    protected function turno_del_agente($persona = null, $desatendido = false)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversacion = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        if ($desatendido) {
            AiMessage::create([
                'ai_conversation_id' => $conversacion->id,
                'rol'                => 'user',
                'tipo'               => AiMessage::TIPO_TAREA_PROGRAMADA,
                'contenido'          => '[Tarea programada] Resumen semanal: contame cómo vienen los anuncios',
                'estado'             => 'listo',
            ]);
        }

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversacion->id,
            'rol'                  => 'assistant',
            'estado'               => 'listo',
            'contenido'            => 'Listo.',
            'acciones_habilitadas' => true,
        ]);

        return ['conversacion' => $conversacion, 'assistant' => $assistant];
    }

    /**
     * Ejecuta una herramienta como si la hubiera pedido el modelo, con el motor REAL del asistente.
     *
     * `rechazada` junta las tres formas en que una herramienta dice que no: el `is_error` del tool_result, un JSON
     * con `error` o con `ok:false`.
     *
     * @param  string  $nombre  Nombre de la herramienta.
     * @param  array  $input  Lo que mandó el modelo.
     * @param  array|null  $turno  Un `turno_del_agente()` (null = uno nuevo del dueño).
     * @return array{rechazada: bool, is_error: bool, texto: string, datos: array|null, turno: array}
     */
    protected function herramienta($nombre, array $input = [], $turno = null)
    {
        $turno = is_null($turno) ? $this->turno_del_agente() : $turno;

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_' . uniqid(),
            'name'  => $nombre,
            'input' => $input,
        ]], $turno['conversacion'], $turno['assistant']);

        $contenido = isset($resultados[0]['content']) ? $resultados[0]['content'] : '';
        $texto = is_string($contenido) ? $contenido : json_encode($contenido);
        $datos = json_decode($texto, true);
        $is_error = !empty($resultados[0]['is_error']);

        $rechazada = $is_error
            || (is_array($datos) && !empty($datos['error']))
            || (is_array($datos) && array_key_exists('ok', $datos) && $datos['ok'] === false);

        return [
            'rechazada' => $rechazada,
            'is_error'  => $is_error,
            'texto'     => $texto,
            'datos'     => is_array($datos) ? $datos : null,
            'turno'     => $turno,
        ];
    }

    /**
     * Afirma que una herramienta rechazó el pedido POR UNA REGLA DE NEGOCIO y no porque la herramienta no exista.
     *
     * 🔴 Sin esta segunda mitad, «se rechaza» pasaría en verde antes de construir nada (el motor contesta
     * «Tool desconocida» a cualquier nombre inventado) y el test no probaría la regla.
     *
     * @param  array  $resultado  Lo que devolvió `herramienta()` / `proponer_publicacion()`.
     * @param  string  $mensaje  Por qué tiene que rechazarse.
     * @return void
     */
    protected function assertRechazada(array $resultado, $mensaje)
    {
        $this->assertTrue($resultado['rechazada'], $mensaje . ' — vino aceptada: ' . substr($resultado['texto'], 0, 300));
        $this->assertStringNotContainsString(
            'Tool desconocida',
            $resultado['texto'],
            $mensaje . ' — se rechazó porque la herramienta no existe, no por la regla.'
        );
    }

    /**
     * Los nombres de las herramientas que `build_tools()` le ofrece al modelo en un turno.
     *
     * @param  array  $turno  Un `turno_del_agente()`.
     * @param  \App\Models\User|null  $owner  El dueño del comercio (null = el del fixture).
     * @return array<int,string>
     */
    protected function nombres_de_herramientas(array $turno, $owner = null)
    {
        $owner = is_null($owner) ? $this->dueno->fresh() : $owner;

        $herramientas = (new AsistenteIaService())->build_tools(true, false, $owner, false, $turno['conversacion']);

        return array_map(function ($definicion) {
            return $definicion['name'];
        }, $herramientas);
    }

    /**
     * Propone una publicación por la herramienta del agente y devuelve el resultado con su tarjeta (si dejó una).
     *
     * @param  array  $input  Lo que manda el modelo (`destinos`, `texto`, `imagen_url`, `programar_para`).
     * @param  array|null  $turno
     * @return array  El resultado de `herramienta()` más `tarjeta` (AiMessageAction|null).
     */
    protected function proponer_publicacion(array $input, $turno = null)
    {
        $resultado = $this->herramienta('proponer_publicacion_en_redes', $input, $turno);

        $resultado['tarjeta'] = AiMessageAction::where('ai_message_id', $resultado['turno']['assistant']->id)
            ->where('tipo', 'publicacion_meta')
            ->orderByDesc('id')
            ->first();

        return $resultado;
    }

    /**
     * Confirma una tarjeta con la ruta real del panel (el «Sí» del dueño).
     *
     * @param  \App\Models\AiMessageAction  $tarjeta
     * @param  array  $turno  El turno donde se propuso.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar_tarjeta($tarjeta, array $turno)
    {
        return $this->postJson('api/ai-conversations/' . $turno['conversacion']->id . '/acciones/' . $tarjeta->id . '/confirmar');
    }

    /**
     * Una publicación en `meta_publicaciones`, insertada directo (sin pasar por el agente) para los tests del
     * comando y de la cancelación. Devuelve el id.
     *
     * @param  array  $columnas  Columnas a pisar.
     * @return int
     */
    protected function publicacion_en_la_base(array $columnas = [])
    {
        return (int) DB::table('meta_publicaciones')->insertGetId(array_merge([
            'user_id'         => $this->dueno->id,
            'destinos'        => 'facebook',
            'texto'           => 'Llegaron las amoladoras',
            'imagen_url'      => null,
            'programada_para' => '2026-12-20 10:00:00',
            'estado'          => 'pendiente',
            'intentos'        => 0,
            'created_at'      => '2026-12-17 12:00:00',
            'updated_at'      => '2026-12-17 12:00:00',
        ], $columnas));
    }

    /**
     * La fila cruda de una publicación.
     *
     * @param  int  $id
     * @return object|null
     */
    protected function publicacion($id)
    {
        return DB::table('meta_publicaciones')->where('id', $id)->first();
    }

    /**
     * Un empleado del comercio (sin acceso de administrador) autenticado en la sesión del test.
     *
     * @return \App\Models\User
     */
    protected function actuar_como_empleado()
    {
        $empleado = User::create([
            'name'     => 'Empleado Meta',
            'email'    => 'meta-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        $this->actingAs($empleado, 'web');

        return $empleado;
    }

    /**
     * Quita la extensión `agentes_ia` al dueño (para los casos "sin Agentes de IA").
     *
     * @return void
     */
    protected function quitar_agentes_ia()
    {
        $fila = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        $this->dueno->extencions()->detach($fila->id);
        $this->dueno->load('extencions');
    }
}
