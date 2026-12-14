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

    /* ═══════════════════════════════════════════════════════════════════════════════════════════════
     * Misión meta-campanas-agente (14/12/2026), ETAPA E1 — helpers de los tests 10 a 18.
     *
     * 🔴 SÓLO AGREGADOS: ningún helper de arriba cambia de comportamiento (los tests 1 a 9 no los usan prendidos).
     * Todo con `fake_meta()` (comodín final 599): ningún test sale a Meta.
     * ═══════════════════════════════════════════════════════════════════════════════════════════════ */

    /** Las lecturas nuevas del agente de anuncios, en el orden en que se ofrecen (plan E1.3). */
    const LECTURAS_DE_ANUNCIOS = [
        'buscar_intereses_en_meta',
        'buscar_ubicaciones_en_meta',
        'estimar_publico_en_meta',
        'consultar_campanas_en_meta',
        'consultar_publicos_en_meta',
        'consultar_metricas_de_anuncios',
    ];

    /** Las escrituras libres nuevas (siempre en pausa, sin tarjeta), en el orden del plan E1.3. */
    const ESCRITURAS_DE_ANUNCIOS = [
        'armar_embudo_en_meta',
        'crear_publico_en_meta',
        'editar_conjunto_en_meta',
        'subir_video_a_meta',
        'crear_anuncio_en_meta',
        'pausar_en_meta',
    ];

    /** Las dos que dejan tarjeta (la única puerta a gastar plata), en el orden del plan E1.3. */
    const TARJETAS_DE_ANUNCIOS = [
        'proponer_gasto_en_meta',
        'proponer_lista_de_clientes_en_meta',
    ];

    /** Ids de la escena de la campaña (numéricos, como los de Meta: la lista blanca pide `[0-9]+`). */
    const CAMPANA_ID = '5101';
    const CONJUNTO_FRIO_ID = '5201';
    const CONJUNTO_REMARKETING_ID = '5202';
    const ANUNCIO_FRIO_ID = '5301';
    const ANUNCIO_REMARKETING_ID = '5302';
    const CREATIVO_ID = '5401';
    const PUBLICO_INTERACCION_ID = '5501';
    const PUBLICO_VIDEO_ID = '5502';
    const VIDEO_ID = '5601';

    /** Nombre del comercio de la escena (`users.company_name`): con él se nombran campañas, conjuntos y públicos. */
    const COMERCIO = 'Ferretería X';

    /**
     * Prende el interruptor propio de anuncios (`META_ANUNCIOS_DISPONIBLE`, plan D1). Por defecto está APAGADO: con
     * él apagado las herramientas nuevas no se ofrecen y `MetaGraphClient` rechaza toda ruta de anuncios.
     *
     * @return void
     */
    protected function prender_anuncios()
    {
        config(['services.meta.anuncios_disponibles' => true]);
    }

    /**
     * Anuncios prendidos + el dueño conectado con TODOS los permisos (incluido `ads_management`) + el comercio con
     * nombre (`Ferretería X`) + la espera de video instantánea.
     *
     * @param  array  $extra_config  Pisadas de `extra_config_conectada()`.
     * @return \App\Models\PlatformConnector
     */
    protected function conector_con_anuncios(array $extra_config = [])
    {
        $this->prender_anuncios();
        $this->nombrar_comercio(self::COMERCIO);

        // Espera de video sin dormir: pausa de 0 s entre lecturas y como mucho 5 lecturas (contrato de E1: 18_…).
        config([
            'services.meta.video_espera_segundos' => 0,
            'services.meta.video_lecturas_maximas' => 5,
        ]);

        return $this->conector_meta_conectado(array_merge(['scopes' => self::PERMISOS], $extra_config));
    }

    /**
     * Le pone nombre comercial al dueño (`users.company_name`).
     *
     * @param  string  $nombre
     * @return void
     */
    protected function nombrar_comercio($nombre)
    {
        DB::table('users')->where('id', $this->dueno->id)->update(['company_name' => $nombre]);

        $this->dueno = $this->dueno->fresh();
    }

    /**
     * Todas las herramientas nuevas del agente de anuncios (14), en el orden del plan.
     *
     * @return array<int,string>
     */
    protected function herramientas_de_anuncios()
    {
        return array_merge(self::LECTURAS_DE_ANUNCIOS, self::ESCRITURAS_DE_ANUNCIOS, self::TARJETAS_DE_ANUNCIOS);
    }

    /**
     * Lo que Graph contesta a `GET act_301?fields=...`: moneda, mínimos de la cuenta y términos de públicos.
     * Unidades menores de la moneda (ARS offset 100): mínimo diario ARS 500 y mínimo de tope ARS 120.000.
     *
     * @param  array  $cambios  Campos a pisar (`tos_accepted`, `user_tos_accepted`, `min_daily_budget`…).
     * @return array
     */
    protected function cuenta_publicitaria_en_meta(array $cambios = [])
    {
        return array_merge([
            'id'                           => 'act_301',
            'currency'                     => 'ARS',
            'min_daily_budget'             => '50000',
            'min_campaign_group_spend_cap' => '12000000',
            'tos_accepted'                 => ['custom_audience_tos' => 1],
        ], $cambios);
    }

    /**
     * Una respuesta que inventa ids correlativos (`{"id": "5101"}`, `{"id": "5102"}`…) en cada pedido que recibe:
     * sirve para las rutas de creación (`act_301/campaigns`, `…/adsets`, etc.).
     *
     * @param  int  $primero  El primer id que reparte.
     * @return \Closure
     */
    protected function creador_de_ids($primero)
    {
        $siguiente = (int) $primero;

        return function ($pedido) use (&$siguiente) {

            $id = (string) $siguiente;
            $siguiente++;

            return Http::response(['id' => $id], 200);
        };
    }

    /**
     * Los stubs de la escena completa de anuncios (todo lo que arma el embudo y los anuncios), listos para
     * `fake_meta()`. `$sobre` GANA sobre los de acá (se registra primero: Laravel usa el primer stub que coincide).
     *
     * Rutas de creación (POST, sin query): campañas 5101…, conjuntos 5201…, anuncios 5301…, creativos 5401…,
     * públicos 5501…, videos 5601…. Lecturas: la cuenta (`act_301?fields=…`), la lista de públicos con 5.000
     * personas cada uno, los videos de la Página (7001 y 7002) y la validación de intereses (todos válidos).
     *
     * @param  array  $sobre  Patrón => respuesta que pisan o suman.
     * @return array
     */
    protected function stubs_de_anuncios(array $sobre = [])
    {
        $por_defecto = [
            $this->patron_graph('act_301?*')             => Http::response($this->cuenta_publicitaria_en_meta(), 200),
            $this->patron_graph('act_301/campaigns')     => $this->creador_de_ids(5101),
            $this->patron_graph('act_301/adsets')        => $this->creador_de_ids(5201),
            $this->patron_graph('act_301/ads')           => $this->creador_de_ids(5301),
            $this->patron_graph('act_301/adcreatives')   => $this->creador_de_ids(5401),
            $this->patron_graph('act_301/customaudiences') => $this->creador_de_ids(5501),
            $this->patron_graph('act_301/advideos')      => $this->creador_de_ids(5601),
            $this->patron_graph('act_301/customaudiences?*') => Http::response(['data' => [
                ['id' => self::PUBLICO_INTERACCION_ID, 'name' => self::COMERCIO . ' | Interacción 30 d', 'approximate_count_lower_bound' => 5000],
                ['id' => self::PUBLICO_VIDEO_ID, 'name' => self::COMERCIO . ' | Video 50 % 30 d', 'approximate_count_lower_bound' => 5000],
            ]], 200),
            $this->patron_graph('101/videos*')           => Http::response(['data' => [['id' => '7001'], ['id' => '7002']]], 200),
            $this->patron_graph('search?*')              => Http::response(['data' => [
                ['id' => '6003139266461', 'name' => 'Ferretería', 'valid' => true],
                ['id' => '6003348604581', 'name' => 'Bricolaje', 'valid' => true],
            ]], 200),
        ];

        return $sobre + $por_defecto;
    }

    /**
     * Inserta una fila en el registro local `meta_objetos_publicitarios` (plan D7) sin pasar por el agente.
     * Los importes van en UNIDADES MENORES (ARS: centavos), como en Meta.
     *
     * @param  string  $nivel  campaign | adset | ad | creative | audience | video.
     * @param  string  $meta_id  Id del objeto en Meta.
     * @param  array  $columnas  Columnas a pisar.
     * @return int  El id de la fila.
     */
    protected function objeto_publicitario($nivel, $meta_id, array $columnas = [])
    {
        return (int) DB::table('meta_objetos_publicitarios')->insertGetId(array_merge([
            'owner_id'               => $this->dueno->id,
            'cuenta_publicitaria_id' => 'act_301',
            'nivel'                  => $nivel,
            'meta_id'                => (string) $meta_id,
            'padre_meta_id'          => null,
            'nombre'                 => 'Objeto ' . $meta_id,
            'etapa'                  => null,
            'estado_meta'            => 'PAUSED',
            'presupuesto_diario'     => null,
            'spend_cap'              => null,
            'created_at'             => '2026-12-17 11:00:00',
            'updated_at'             => '2026-12-17 11:00:00',
        ], $columnas));
    }

    /**
     * Registra la campaña del embudo tal como la deja `armar_embudo_en_meta` (más dos anuncios): campaña 5101
     * (tope ARS 300.000), conjuntos 5201 «1 Frío» (ARS 8.000 por día) y 5202 «2 Remarketing» (ARS 2.000 por día), y
     * un anuncio por conjunto (5301 y 5302). Presupuesto diario total: ARS 10.000.
     *
     * @param  string  $estado  Estado conocido de TODOS (PAUSED o ACTIVE).
     * @return void
     */
    protected function registrar_embudo($estado = 'PAUSED')
    {
        $this->nombrar_comercio(self::COMERCIO);

        $this->objeto_publicitario('campaign', self::CAMPANA_ID, [
            'nombre' => self::COMERCIO . ' | Embudo', 'estado_meta' => $estado, 'spend_cap' => 30000000,
        ]);
        $this->objeto_publicitario('adset', self::CONJUNTO_FRIO_ID, [
            'nombre' => self::COMERCIO . ' | Embudo | 1 Frío', 'etapa' => 'frio', 'estado_meta' => $estado,
            'presupuesto_diario' => 800000, 'padre_meta_id' => self::CAMPANA_ID,
        ]);
        $this->objeto_publicitario('adset', self::CONJUNTO_REMARKETING_ID, [
            'nombre' => self::COMERCIO . ' | Embudo | 2 Remarketing', 'etapa' => 'remarketing', 'estado_meta' => $estado,
            'presupuesto_diario' => 200000, 'padre_meta_id' => self::CAMPANA_ID,
        ]);
        $this->objeto_publicitario('ad', self::ANUNCIO_FRIO_ID, [
            'nombre' => 'Anuncio frío', 'estado_meta' => $estado, 'padre_meta_id' => self::CONJUNTO_FRIO_ID,
        ]);
        $this->objeto_publicitario('ad', self::ANUNCIO_REMARKETING_ID, [
            'nombre' => 'Anuncio remarketing', 'estado_meta' => $estado, 'padre_meta_id' => self::CONJUNTO_REMARKETING_ID,
        ]);
    }

    /**
     * Los stubs de los cinco objetos del embudo en Meta: la lectura `GET <id>?fields=…` (con el estado y el
     * presupuesto que Meta tiene hoy) y la escritura `POST <id>` (`{"success": true}`).
     *
     * @param  array  $campos_por_id  `[id => [campo => valor]]` que pisan lo que Meta devuelve por defecto.
     * @return array
     */
    protected function stubs_del_embudo_en_meta(array $campos_por_id = [])
    {
        $de_hoy = [
            self::CAMPANA_ID              => ['status' => 'PAUSED', 'spend_cap' => '30000000'],
            self::CONJUNTO_FRIO_ID        => ['status' => 'PAUSED', 'daily_budget' => '800000'],
            self::CONJUNTO_REMARKETING_ID => ['status' => 'PAUSED', 'daily_budget' => '200000'],
            self::ANUNCIO_FRIO_ID         => ['status' => 'PAUSED'],
            self::ANUNCIO_REMARKETING_ID  => ['status' => 'PAUSED'],
        ];

        $stubs = [];

        foreach ($de_hoy as $id => $campos) {

            $campos = array_merge(['id' => (string) $id], $campos, isset($campos_por_id[$id]) ? $campos_por_id[$id] : []);

            $stubs[$this->patron_graph($id . '?*')] = Http::response($campos, 200);
            $stubs[$this->patron_graph((string) $id)] = Http::response(['success' => true], 200);
        }

        return $stubs;
    }

    /**
     * Las filas del registro `meta_objetos_publicitarios` del dueño (de la más vieja a la más nueva).
     *
     * @param  string|null  $nivel  Sólo ese nivel (null = todos).
     * @return array<int,object>
     */
    protected function registro_publicitario($nivel = null)
    {
        $consulta = DB::table('meta_objetos_publicitarios')->where('owner_id', $this->dueno->id)->orderBy('id');

        if (!is_null($nivel)) {

            $consulta->where('nivel', $nivel);
        }

        return $consulta->get()->all();
    }

    /**
     * La fila del registro de un objeto de Meta, o null.
     *
     * @param  string  $meta_id
     * @return object|null
     */
    protected function objeto_del_registro($meta_id)
    {
        return DB::table('meta_objetos_publicitarios')
            ->where('owner_id', $this->dueno->id)
            ->where('meta_id', (string) $meta_id)
            ->first();
    }

    /**
     * Las escrituras que salieron a Graph como `[{metodo, ruta, datos}]` (ruta relativa a la versión, sin query).
     *
     * @return array<int,array>
     */
    protected function escrituras_con_ruta()
    {
        $salida = [];

        foreach ($this->escrituras_a_graph() as $pedido) {

            $salida[] = [
                'metodo' => strtoupper($pedido->method()),
                'ruta'   => str_replace(self::GRAPH . '/', '', explode('?', $pedido->url())[0]),
                'datos'  => $pedido->data(),
            ];
        }

        return $salida;
    }

    /**
     * Los cuerpos de las escrituras de un método a una ruta, en orden.
     *
     * @param  string  $metodo
     * @param  string  $ruta
     * @return array<int,array>
     */
    protected function cuerpos_de($metodo, $ruta)
    {
        $cuerpos = [];

        foreach ($this->escrituras_con_ruta() as $escritura) {

            if ($escritura['metodo'] === strtoupper($metodo) && $escritura['ruta'] === $ruta) {

                $cuerpos[] = $escritura['datos'];
            }
        }

        return $cuerpos;
    }

    /**
     * Todo lo que se le escribió a una ruta, fusionado en un solo array (sirve cuando un objeto recibe su `status`
     * y su `end_time` en pedidos separados o juntos: al test le da igual).
     *
     * @param  string  $ruta
     * @return array
     */
    protected function escrito_en($ruta)
    {
        $fusion = [];

        foreach ($this->cuerpos_de('POST', $ruta) as $cuerpo) {

            $fusion = array_merge($fusion, is_array($cuerpo) ? $cuerpo : []);
        }

        return $fusion;
    }

    /**
     * Un valor que Graph recibe como objeto: el cliente manda JSON, pero un campo puede viajar como string JSON
     * (así lo pide el Marketing API en formularios). El test acepta las dos formas.
     *
     * @param  mixed  $valor
     * @return mixed
     */
    protected function decodificado($valor)
    {
        if (is_string($valor)) {

            $decodificado = json_decode($valor, true);

            return json_last_error() === JSON_ERROR_NONE ? $decodificado : $valor;
        }

        return $valor;
    }

    /**
     * Una respuesta de `act_301/insights` que contesta según el `level` pedido (adset, ad o campaign). `$filas` se
     * pasa POR REFERENCIA: un test puede cambiar lo que Meta devuelve entre una llamada y otra de la herramienta.
     *
     * @param  array  $filas  `[level => [fila, …]]`.
     * @return \Closure
     */
    protected function insights_por_nivel(array &$filas)
    {
        return function ($pedido) use (&$filas) {

            parse_str((string) parse_url($pedido->url(), PHP_URL_QUERY), $query);

            $nivel = isset($query['level']) ? $query['level'] : 'campaign';

            return Http::response(['data' => isset($filas[$nivel]) ? $filas[$nivel] : []], 200);
        };
    }

    /**
     * Una fila de insights a nivel conjunto (o anuncio) con los campos que pide el contrato de E1 (plan D11).
     *
     * @param  array  $cambios  Campos a pisar.
     * @return array
     */
    protected function fila_de_insights(array $cambios = [])
    {
        return array_merge([
            'campaign_id'   => self::CAMPANA_ID,
            'adset_id'      => self::CONJUNTO_FRIO_ID,
            'adset_name'    => self::COMERCIO . ' | Embudo | 1 Frío',
            'date_start'    => '2026-12-15',
            'date_stop'     => '2026-12-15',
            'spend'         => '1000.00',
            'impressions'   => '10000',
            'reach'         => '5000',
            'clicks'        => '200',
            'ctr'           => '2.00',
            'frequency'     => '1.50',
            'actions'       => [],
        ], $cambios);
    }

    /**
     * Las `actions` de Meta para N conversaciones iniciadas (el único resultado de la receta sin tienda).
     *
     * @param  int  $cantidad
     * @return array
     */
    protected function conversaciones($cantidad)
    {
        return [['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => (string) $cantidad]];
    }

    /**
     * Una tarjeta `gasto_meta` ya RESERVADA (`en_curso`, la reserva de dos etapas del ejecutor) con la lista cerrada
     * de operaciones en `datos['operaciones']` (`[{objeto_id, campo, valor}]`). Sirve para probar
     * `AutorizacionDeGastoMeta::desde_tarjeta()` sin pasar por el agente.
     *
     * @param  array  $turno  Un `turno_del_agente()`.
     * @param  array  $operaciones  `[{objeto_id, campo, valor}]`.
     * @param  array  $cambios  Columnas a pisar (`estado`, `tipo`, `user_id`…).
     * @return \App\Models\AiMessageAction
     */
    protected function tarjeta_de_gasto_reservada(array $turno, array $operaciones, array $cambios = [])
    {
        return AiMessageAction::create(array_merge([
            'ai_conversation_id' => $turno['conversacion']->id,
            'ai_message_id'      => $turno['assistant']->id,
            'user_id'            => $this->dueno->id,
            'auth_user_id'       => $this->dueno->id,
            'tipo'               => 'gasto_meta',
            'clave'              => 'gasto_meta:' . uniqid(),
            'estado'             => AiMessageAction::ESTADO_EN_CURSO,
            'datos'              => ['operaciones' => $operaciones],
            'presentacion'       => ['titulo' => 'Activar anuncios', 'renglones' => [], 'aviso' => ''],
        ], $cambios));
    }

    /**
     * La última tarjeta de un tipo que dejó el agente en el mensaje de un turno.
     *
     * @param  array  $turno
     * @param  string  $tipo
     * @return \App\Models\AiMessageAction|null
     */
    protected function tarjeta_del_turno(array $turno, $tipo)
    {
        return AiMessageAction::where('ai_message_id', $turno['assistant']->id)
            ->where('tipo', $tipo)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Propone un gasto por la herramienta del agente y devuelve el resultado con su tarjeta `gasto_meta` (si dejó una).
     *
     * @param  array  $input  Lo que manda el modelo (`operacion`, `objeto_ids`, …).
     * @param  array|null  $turno
     * @return array  El resultado de `herramienta()` más `tarjeta` (AiMessageAction|null).
     */
    protected function proponer_gasto(array $input, $turno = null)
    {
        $resultado = $this->herramienta('proponer_gasto_en_meta', $input, $turno);

        $resultado['tarjeta'] = $this->tarjeta_del_turno($resultado['turno'], 'gasto_meta');

        return $resultado;
    }

    /**
     * La presentación de una tarjeta con los renglones indexados por etiqueta (`['Qué' => '…', …]`), para mirarlos
     * sin depender del orden.
     *
     * @param  \App\Models\AiMessageAction  $tarjeta
     * @return array{titulo: string, renglones: array<string,string>, aviso: string}
     */
    protected function presentacion_de($tarjeta)
    {
        $presentacion = is_array($tarjeta->presentacion) ? $tarjeta->presentacion : [];
        $renglones = [];

        foreach ((isset($presentacion['renglones']) ? $presentacion['renglones'] : []) as $renglon) {

            $renglones[(string) $renglon['etiqueta']] = (string) $renglon['valor'];
        }

        return [
            'titulo'    => isset($presentacion['titulo']) ? (string) $presentacion['titulo'] : '',
            'renglones' => $renglones,
            'aviso'     => isset($presentacion['aviso']) ? (string) $presentacion['aviso'] : '',
        ];
    }

    /**
     * Lo que manda el modelo a `armar_embudo_en_meta` en el caso base de la escena (plan CA5): total diario ARS
     * 10.000, tope total ARS 300.000, ciudad con su key de búsqueda y 20 km de radio, edad 25 a 55 y dos intereses
     * con ids reales de la búsqueda.
     *
     * @param  array  $cambios  Campos a pisar (un valor `null` saca el campo).
     * @return array
     */
    protected function pedido_de_embudo(array $cambios = [])
    {
        $pedido = array_merge([
            'presupuesto_diario_total' => 10000,
            'tope_total'               => 300000,
            'ubicacion'                => ['tipo' => 'ciudad', 'key' => '2420605', 'nombre' => 'Rafaela', 'radio_km' => 20],
            'edad_min'                 => 25,
            'edad_max'                 => 55,
            'intereses'                => [
                ['id' => '6003139266461', 'nombre' => 'Ferretería'],
                ['id' => '6003348604581', 'nombre' => 'Bricolaje'],
            ],
        ], $cambios);

        return array_filter($pedido, function ($valor) {
            return !is_null($valor);
        });
    }

    /* ═══════════════════════════════════════════════════════════════════════════════════════════════
     * Misión meta-campanas-agente (14/12/2026), ETAPA E3 — helpers de los tests 25 y 26 (inventario de videos y guiones).
     * 🔴 SÓLO AGREGADOS: ningún helper de arriba cambia. Todo con `fake_meta()` (comodín final 599).
     * ═══════════════════════════════════════════════════════════════════════════════════════════════ */

    /** Las lecturas de videos y guiones (sirven también en un turno desatendido). */
    const LECTURAS_DE_VIDEOS = [
        'consultar_videos_de_redes',
        'consultar_guiones_de_video',
        'consultar_videos_para_anuncios',
    ];

    /** Las escrituras de videos: el guion (local) y la tarjeta de publicar un reel (en un turno desatendido no se hacen). */
    const ESCRITURAS_DE_VIDEOS = [
        'guardar_guion_de_video',
        'proponer_publicacion_de_video',
    ];

    /** Los dos permisos de métricas que hay que tener para ver reproducciones y retención. */
    const PERMISOS_DE_METRICAS = ['read_insights', 'instagram_manage_insights'];

    /** Métricas vigentes de un video de Página (enmienda 13: nunca `total_video_impressions` ni parecidas). */
    const METRICAS_DE_VIDEO_DE_PAGINA = 'total_video_views,total_video_avg_time_watched,total_video_complete_views';

    /** Métricas vigentes de un reel de Instagram (enmienda 13: nunca `plays`, `impressions` ni `video_views`). */
    const METRICAS_DE_REEL = 'views,reach,saved,shares,total_interactions,ig_reels_avg_watch_time';

    /**
     * Las herramientas de videos y guiones, en el orden en que se ofrecen (a continuación de las 14 de anuncios).
     *
     * @return array<int,string>
     */
    protected function herramientas_de_videos()
    {
        return [
            'consultar_videos_de_redes',
            'guardar_guion_de_video',
            'consultar_guiones_de_video',
            'consultar_videos_para_anuncios',
            'proponer_publicacion_de_video',
        ];
    }

    /**
     * El conector con anuncios y los dos permisos de métricas (`read_insights`, `instagram_manage_insights`).
     *
     * @param  array  $extra_config  Pisadas de `extra_config_conectada()`.
     * @return \App\Models\PlatformConnector
     */
    protected function conector_con_metricas(array $extra_config = [])
    {
        return $this->conector_con_anuncios(array_merge([
            'scopes' => array_merge(self::PERMISOS, self::PERMISOS_DE_METRICAS),
        ], $extra_config));
    }

    /**
     * Los 5 videos de la Página de la escena (lo que contesta `GET 101/videos`). Duraciones, fechas y textos fijan la
     * propuesta por etapa: 8003 es un testimonio con envío (remarketing) y 8005 nombra a la «amoladora bosch» (carrito).
     *
     * @return array
     */
    protected function videos_de_pagina_en_meta()
    {
        $fila = function ($id, $titulo, $descripcion, $largo, $dia, $comentarios, $reacciones) {
            return [
                'id'            => $id,
                'title'         => $titulo,
                'description'   => $descripcion,
                'length'        => $largo,
                'created_time'  => '2026-12-' . $dia . 'T10:00:00+0000',
                'permalink_url' => '/101/videos/' . $id . '/',
                'comments'      => ['summary' => ['total_count' => $comentarios]],
                'reactions'     => ['summary' => ['total_count' => $reacciones]],
            ];
        };

        return ['data' => [
            $fila('8001', 'Presentación del local', 'Un recorrido por la ferretería', 60.0, '10', 4, 12),
            $fila('8002', 'Cómo elegir un taladro', 'Tips para no equivocarte', 30.0, '11', 2, 30),
            $fila('8003', 'Opinión de Marta', 'Testimonio de Marta: le llegó el envío en un día', 40.0, '12', 7, 55),
            $fila('8004', 'Oferta de la semana', 'Pinturas con descuento', 20.0, '13', 0, 3),
            $fila('8005', 'La amoladora en acción', 'Mirá la amoladora bosch cortando hierro', 50.0, '14', 1, 9),
        ]];
    }

    /**
     * Las métricas de un video de Página tal como las devuelve Graph (`values[0].value`).
     *
     * @param  int  $reproducciones  `total_video_views`.
     * @param  int  $milisegundos  `total_video_avg_time_watched` (en milisegundos).
     * @param  int  $completas  `total_video_complete_views`.
     * @return array
     */
    protected function metricas_de_video_de_pagina($reproducciones, $milisegundos, $completas = 0)
    {
        return ['data' => [
            ['name' => 'total_video_views', 'period' => 'lifetime', 'values' => [['value' => $reproducciones]]],
            ['name' => 'total_video_avg_time_watched', 'period' => 'lifetime', 'values' => [['value' => $milisegundos]]],
            ['name' => 'total_video_complete_views', 'period' => 'lifetime', 'values' => [['value' => $completas]]],
        ]];
    }

    /**
     * Los stubs de la escena de videos: token de Página, los 5 videos y sus métricas, un reel y una foto de Instagram y
     * las métricas del reel. Retención = tiempo promedio / duración: 8001 75 %, 8002 80 %, 8003 30 %, 8004 95 % (sólo
     * 50 reproducciones: no entra al frío), 8005 60 %. `$sobre` GANA sobre los de acá (se registra primero).
     *
     * @param  array  $sobre  Patrón => respuesta que pisan o suman.
     * @return array
     */
    protected function stubs_de_videos_de_redes(array $sobre = [])
    {
        $por_defecto = [
            $this->patron_graph('101?*')                 => Http::response(['access_token' => self::TOKEN_DE_PAGINA, 'id' => '101'], 200),
            $this->patron_graph('101/videos*')           => Http::response($this->videos_de_pagina_en_meta(), 200),
            $this->patron_graph('8001/video_insights*')  => Http::response($this->metricas_de_video_de_pagina(1200, 45000, 300), 200),
            $this->patron_graph('8002/video_insights*')  => Http::response($this->metricas_de_video_de_pagina(900, 24000, 400), 200),
            $this->patron_graph('8003/video_insights*')  => Http::response($this->metricas_de_video_de_pagina(5000, 12000, 100), 200),
            $this->patron_graph('8004/video_insights*')  => Http::response($this->metricas_de_video_de_pagina(50, 19000, 40), 200),
            $this->patron_graph('8005/video_insights*')  => Http::response($this->metricas_de_video_de_pagina(300, 30000, 80), 200),
            $this->patron_graph('201/media?*')           => Http::response(['data' => [
                [
                    'id' => '9001', 'caption' => 'Hasta 6 cuotas sin interés en herramienta eléctrica', 'media_type' => 'VIDEO',
                    'media_product_type' => 'REELS', 'timestamp' => '2026-12-15T10:00:00+0000',
                    'permalink' => 'https://www.instagram.com/reel/AAA/', 'like_count' => 40, 'comments_count' => 3,
                ],
                [
                    'id' => '9002', 'caption' => 'Foto del local', 'media_type' => 'IMAGE', 'media_product_type' => 'FEED',
                    'timestamp' => '2026-12-15T11:00:00+0000', 'permalink' => 'https://www.instagram.com/p/BBB/', 'like_count' => 9, 'comments_count' => 0,
                ],
            ]], 200),
            $this->patron_graph('9001/insights*')        => Http::response(['data' => [
                ['name' => 'views', 'period' => 'lifetime', 'values' => [['value' => 2000]]],
                ['name' => 'reach', 'period' => 'lifetime', 'values' => [['value' => 1500]]],
                ['name' => 'saved', 'period' => 'lifetime', 'values' => [['value' => 20]]],
                ['name' => 'shares', 'period' => 'lifetime', 'values' => [['value' => 15]]],
                ['name' => 'total_interactions', 'period' => 'lifetime', 'values' => [['value' => 80]]],
                ['name' => 'ig_reels_avg_watch_time', 'period' => 'lifetime', 'values' => [['value' => 8000]]],
            ]], 200),
        ];

        return $sobre + $por_defecto;
    }

    /**
     * Los videos que devolvió `consultar_videos_de_redes`, indexados por id.
     *
     * @param  array  $resultado  Lo que devolvió `herramienta()`.
     * @return array<string,array>
     */
    protected function videos_por_id(array $resultado)
    {
        $por_id = [];

        foreach ((isset($resultado['datos']['videos']) ? $resultado['datos']['videos'] : []) as $video) {
            $por_id[(string) $video['id']] = $video;
        }

        return $por_id;
    }
}
