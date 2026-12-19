<?php

namespace Tests\Feature\ClientesAsignados;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\PermissionEmpresa;
use App\Models\Seller;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Base común de la suite «consulta de cuentas corrientes limitada a los clientes asignados al vendedor»
 * (misión soporte-t241-m78, ticket de soporte #241 de un comercio).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUE SE PRUEBA Y POR QUE
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Con la opción NUEVA por negocio `users.assigned_clients_scope_enabled` prendida (apagada por defecto) y el
 *  permiso NUEVO `client.index.only_assigned` asignado a un empleado, ese empleado sólo ve los clientes cuyo
 *  vendedor (`clients.seller_id`) es el de su «Perfil de Vendedor» (`users.seller_id`), sólo lee sus saldos y
 *  movimientos, y no puede cobrar, editar ni ajustar nada. Con la opción apagada todo es exactamente como hoy.
 *
 *  Contrato que nombran estos tests (PLAN §2):
 *    - columna `users.assigned_clients_scope_enabled` (boolean, default false), en la fila del dueño;
 *    - permiso `client.index.only_assigned` en el catálogo, grupo «Clientes», después de `client.index`;
 *    - helper `App\Http\Controllers\Helpers\AssignedClientsScopeHelper` (`is_limited()`);
 *    - clave `assigned_clients_scope` y permisos efectivos en el payload de `GET api/user`;
 *    - marca `catalogo_de_seleccion` de los buscadores (catálogo completo sin saldos ajenos);
 *    - 403 con el mensaje de `MENSAJE_SOLO_LECTURA` en toda escritura de clientes / cuenta corriente.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  FIXTURE (PLAN §6)
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Dueño D = comercio del `TestingFerreteriaSeeder`; vendedores S1 y S2 de D; clientes de D: A1 y A2 con S1, B1 con
 *  S2, U1 sin vendedor; cliente X1 de un segundo comercio D2 (con un vendedor S3 de D2). Saldos armados con los
 *  endpoints reales: A1 saldo inicial debe 1.000 y pago 300 (saldo 700, dos movimientos); A2 150; B1 400; U1 250;
 *  X1 900. Empleados de D: V1 (S1), V2 (S2), VG (S1 + «Ver clientes»), VN (sin perfil), VB (perfil a un vendedor
 *  borrado), VO (perfil a un vendedor de otro comercio), VA («Acceso de administrador»), VC (sólo «Ver clientes»);
 *  todos con el permiso limitado salvo VC.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  COMO ESTA ARMADO (para que el rojo sea por lo que falta construir)
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  1. Todo el fixture se arma con lo que ya existe (clientes, vendedores, cuentas, endpoints de saldo inicial y de
 *     pago). Lo único que depende del código nuevo es (a) el permiso `client.index.only_assigned`
 *     (`permiso_limitado()` falla con su slug mientras el catálogo no lo cree) y (b) prender la opción, que va por
 *     query (`prender_opcion()`): antes de la migración falla con «Unknown column». Nunca por el armado.
 *  2. Para actuar como otra persona se usa `como()`: `actingAs($empleado, 'web')` y se olvida `session('auth_user')`,
 *     porque `UserHelper::user()` lee esa sesión ANTES que `Auth::user()` y `GET api/user` la deja cargada
 *     (`UserHelper::set_sessions()`): sin olvidarla, el siguiente request correría como la persona anterior.
 *
 * Todo corre dentro de la transacción de `EmpresaTestCase` (`DatabaseTransactions`), nunca `RefreshDatabase`.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
abstract class ClientesAsignadosTestCase extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** Columna de la opción por negocio (contrato del plan §2.1). */
    const COLUMNA = 'assigned_clients_scope_enabled';

    /** Slug del permiso nuevo (contrato del plan §2.2). */
    const SLUG_LIMITADO = 'client.index.only_assigned';

    /** Etiqueta con la que tiene que quedar el cambio de la opción en el registro de cambios del perfil. */
    const ETIQUETA = 'Vendedores: consulta de cuentas corrientes sólo de sus clientes asignados';

    /** Mensaje del 403 de toda escritura del empleado limitado (plan §2.3, `deny_write_response()`). */
    const MENSAJE_SOLO_LECTURA = 'Tu usuario sólo puede consultar las cuentas corrientes de tus clientes asignados.';

    /** Permisos que el vendedor típico tiene guardados (todos salvo «Ver clientes», que el limitado reemplaza). */
    const PERMISOS_DEL_VENDEDOR = [
        'client.store',
        'client.update',
        'client.delete',
        'client.excel.import',
        'client.excel.export',
        'payment_plan.store',
        'payment_plan.update',
    ];

    /** Delta para comparar montos. */
    const DELTA = 0.01;

    /** @var \App\Models\User El comercio (dueño) del fixture. */
    protected $dueno;

    /** @var \App\Models\User Otro comercio (D2). */
    protected $otro_dueno;

    /** @var \App\Models\Seller Vendedor 1 de D. */
    protected $vendedor_1;

    /** @var \App\Models\Seller Vendedor 2 de D. */
    protected $vendedor_2;

    /** @var \App\Models\Seller Vendedor 3, de D2. */
    protected $vendedor_otro_comercio;

    /** @var int Id de un vendedor de D que ya no existe (para VB). */
    protected $vendedor_borrado_id;

    /** @var \App\Models\Client Cliente A1 (vendedor S1, saldo 700, dos movimientos). */
    protected $cliente_a1;

    /** @var \App\Models\Client Cliente A2 (vendedor S1, saldo 150). */
    protected $cliente_a2;

    /** @var \App\Models\Client Cliente B1 (vendedor S2, saldo 400). */
    protected $cliente_b1;

    /** @var \App\Models\Client Cliente U1 (sin vendedor, saldo 250). */
    protected $cliente_u1;

    /** @var \App\Models\Client Cliente X1 (de D2, saldo 900). */
    protected $cliente_x1;

    /** @var array Empleados del fixture por clave (v1, v2, vg, vn, vb, vo, va, vc); se crean al pedir el primero (`empleado()`). */
    protected $empleados = [];

    /**
     * Arma el fixture completo del plan §6 y deja logueado al dueño.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->assertNotNull($this->dueno, 'Falta el usuario del fixture.');

        $this->armar_comercios_y_vendedores();
        $this->armar_clientes_con_saldos();

        $this->como($this->dueno);
    }

    /**
     * Deshace lo que el trait de escenarios de plata haya tocado (cajas abiertas, cobros).
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Armado del fixture
    // ---------------------------------------------------------------------

    /**
     * Crea el segundo comercio y los vendedores S1, S2 (de D), S3 (de D2) y un vendedor de D que se borra enseguida.
     *
     * @return void
     */
    protected function armar_comercios_y_vendedores()
    {
        $this->otro_dueno = User::create([
            'name'     => 'zz Otro comercio de clientes asignados',
            'email'    => 'zz-otro-comercio-asignados-'.uniqid().'@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        $this->vendedor_1 = $this->crear_vendedor($this->dueno->id, 'zz Vendedor 1');
        $this->vendedor_2 = $this->crear_vendedor($this->dueno->id, 'zz Vendedor 2');
        $this->vendedor_otro_comercio = $this->crear_vendedor($this->otro_dueno->id, 'zz Vendedor del otro comercio');

        // Un vendedor que se borra: `SellerController::destroy` es borrado duro y no limpia `users.seller_id`.
        $borrado = $this->crear_vendedor($this->dueno->id, 'zz Vendedor borrado');
        $this->vendedor_borrado_id = $borrado->id;
        Seller::where('id', $borrado->id)->delete();
    }

    /**
     * Crea los cinco clientes y les arma el saldo con los endpoints reales (saldo inicial y pago).
     *
     * @return void
     */
    protected function armar_clientes_con_saldos()
    {
        $caja = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $this->asegurar_caja_abierta($caja);

        $this->cliente_a1 = $this->crear_cliente($this->dueno->id, 'zz Cliente A1', $this->vendedor_1->id);
        $this->cliente_a2 = $this->crear_cliente($this->dueno->id, 'zz Cliente A2', $this->vendedor_1->id);
        $this->cliente_b1 = $this->crear_cliente($this->dueno->id, 'zz Cliente B1', $this->vendedor_2->id);
        $this->cliente_u1 = $this->crear_cliente($this->dueno->id, 'zz Cliente U1', null);
        $this->cliente_x1 = $this->crear_cliente($this->otro_dueno->id, 'zz Cliente X1', $this->vendedor_otro_comercio->id);

        $this->como($this->dueno);

        $this->saldo_inicial($this->cliente_a1, 1000);
        $this->cobrar($this->cliente_a1, 300)->assertStatus(201);
        $this->saldo_inicial($this->cliente_a2, 150);
        $this->saldo_inicial($this->cliente_b1, 400);
        $this->saldo_inicial($this->cliente_u1, 250);

        // X1 lo carga su propio dueño (el dueño de D no puede escribir en una cuenta ajena).
        $this->como($this->otro_dueno);
        $this->saldo_inicial($this->cliente_x1, 900);
    }

    /**
     * Un empleado del fixture por su clave (v1, v2, vg, vn, vb, vo, va, vc). Los ocho se crean la primera vez que se
     * pide uno (no en `setUp()`): así los tests que sólo miden la opción o el catálogo fallan por SU motivo y no por
     * el permiso que todavía no existe.
     *
     * @param  string  $clave
     * @return \App\Models\User
     */
    protected function empleado($clave)
    {
        if (!count($this->empleados)) {
            $this->armar_empleados();
        }

        return $this->empleados[$clave];
    }

    /**
     * Crea los ocho empleados del fixture con sus permisos guardados.
     *
     * @return void
     */
    protected function armar_empleados()
    {
        $limitado = $this->permiso_limitado();

        $con_limitado = array_merge([self::SLUG_LIMITADO], self::PERMISOS_DEL_VENDEDOR);

        $this->empleados['v1'] = $this->crear_empleado('V1', $this->vendedor_1->id, $con_limitado);
        $this->empleados['v2'] = $this->crear_empleado('V2', $this->vendedor_2->id, $con_limitado);
        $this->empleados['vg'] = $this->crear_empleado('VG', $this->vendedor_1->id, array_merge(['client.index'], $con_limitado));
        $this->empleados['vn'] = $this->crear_empleado('VN', null, [self::SLUG_LIMITADO]);
        $this->empleados['vb'] = $this->crear_empleado('VB', $this->vendedor_borrado_id, [self::SLUG_LIMITADO]);
        $this->empleados['vo'] = $this->crear_empleado('VO', $this->vendedor_otro_comercio->id, [self::SLUG_LIMITADO]);
        $this->empleados['va'] = $this->crear_empleado('VA', $this->vendedor_1->id, [self::SLUG_LIMITADO], ['admin_access' => 1]);
        $this->empleados['vc'] = $this->crear_empleado('VC', null, ['client.index']);

        $this->assertNotNull($limitado->id);
    }

    /**
     * Un vendedor del comercio indicado.
     *
     * @param  int     $user_id
     * @param  string  $nombre
     * @return \App\Models\Seller
     */
    protected function crear_vendedor($user_id, $nombre)
    {
        return Seller::create([
            'num'     => (int) Seller::where('user_id', $user_id)->max('num') + 1,
            'name'    => $nombre.' '.uniqid(),
            'user_id' => $user_id,
        ]);
    }

    /**
     * Un cliente con sus cuentas corrientes (pesos y dólares).
     *
     * @param  int       $user_id
     * @param  string    $nombre
     * @param  int|null  $seller_id
     * @return \App\Models\Client
     */
    protected function crear_cliente($user_id, $nombre, $seller_id)
    {
        $cliente = Client::create([
            'num'       => (int) Client::where('user_id', $user_id)->max('num') + 1,
            'name'      => $nombre.' '.uniqid(),
            'user_id'   => $user_id,
            'seller_id' => $seller_id,
        ]);

        CreditAccountHelper::crear_credit_accounts('client', $cliente->id, $user_id);

        return $cliente;
    }

    /**
     * Un empleado del comercio D con el perfil de vendedor y los permisos guardados que se pidan (por slug).
     *
     * @param  string    $etiqueta   Para el nombre y el mail.
     * @param  int|null  $seller_id  «Perfil de Vendedor» (`users.seller_id`).
     * @param  array     $slugs      Permisos guardados.
     * @param  array     $extra      Atributos extra del usuario.
     * @return \App\Models\User
     */
    protected function crear_empleado($etiqueta, $seller_id, array $slugs, array $extra = [])
    {
        $empleado = User::create(array_merge([
            'name'       => 'zz Empleado '.$etiqueta.' asignados',
            'email'      => 'zz-empleado-'.strtolower($etiqueta).'-asignados-'.uniqid().'@example.test',
            'password'   => bcrypt('secreto-de-prueba'),
            'owner_id'   => $this->dueno->id,
            'seller_id'  => $seller_id,
        ], $extra));

        $ids = [];

        foreach ($slugs as $slug) {
            $ids[] = $this->permiso($slug)->id;
        }

        $empleado->permissions()->attach($ids);

        return $empleado;
    }

    // ---------------------------------------------------------------------
    // Permisos y opción
    // ---------------------------------------------------------------------

    /**
     * El permiso nuevo. Falla con su slug mientras el catálogo no lo cree: es el motivo esperado antes de implementar.
     *
     * @return \App\Models\PermissionEmpresa
     */
    protected function permiso_limitado()
    {
        $permiso = PermissionEmpresa::where('slug', self::SLUG_LIMITADO)->first();

        $this->assertNotNull(
            $permiso,
            'Falta el permiso «'.self::SLUG_LIMITADO.'» en permission_empresas (el catálogo de permisos y su seeder tienen que crearlo).'
        );

        return $permiso;
    }

    /**
     * Un permiso por slug. El nuevo se exige tal cual (`permiso_limitado()`); los que ya existen en el sistema se
     * crean con su slug si la base de testing no los tiene sembrados.
     *
     * @param  string  $slug
     * @return \App\Models\PermissionEmpresa
     */
    protected function permiso($slug)
    {
        if ($slug === self::SLUG_LIMITADO) {
            return $this->permiso_limitado();
        }

        $permiso = PermissionEmpresa::where('slug', $slug)->first();

        if (is_null($permiso)) {
            $permiso = PermissionEmpresa::forceCreate([
                'slug'       => $slug,
                'name'       => $slug,
                'model_name' => 'Clientes',
            ]);
        }

        return $permiso;
    }

    /**
     * Prende o apaga la opción por negocio. Va por query a propósito: si la columna no existe, el test falla ACÁ con
     * «Unknown column» (el motivo esperado antes de implementar).
     *
     * @param  bool      $prendida
     * @param  int|null  $user_id   Usuario a tocar (null = el dueño del fixture).
     * @return void
     */
    protected function prender_opcion($prendida = true, $user_id = null)
    {
        DB::table('users')
            ->where('id', is_null($user_id) ? $this->dueno->id : $user_id)
            ->update([self::COLUMNA => $prendida ? 1 : 0]);
    }

    /**
     * Lee la opción por negocio por query, sin pasar por el cast del modelo.
     *
     * @param  int  $user_id
     * @return int
     */
    protected function valor_de_la_opcion($user_id)
    {
        return (int) DB::table('users')->where('id', $user_id)->value(self::COLUMNA);
    }

    /**
     * Payload que postea el formulario de configuración: el modelo entero SIN la opción, más los cambios pedidos.
     *
     * @param  \App\Models\User  $user
     * @param  array             $cambios
     * @return array
     */
    protected function payload_formulario($user, $cambios = [])
    {
        $payload = User::find($user->id)->toArray();

        unset($payload[self::COLUMNA]);

        return array_merge($payload, $cambios);
    }

    // ---------------------------------------------------------------------
    // Sesión: actuar como otra persona
    // ---------------------------------------------------------------------

    /**
     * Pasa a actuar como la persona indicada. Olvida `session('auth_user')`/`session('owner')` (que `GET api/user`
     * deja cargadas), suelta los guards con el usuario anterior y recarga el usuario desde la base (con permisos frescos).
     *
     * @param  \App\Models\User|string  $persona  Un usuario o la clave de `$this->empleados`.
     * @return \App\Models\User
     */
    protected function como($persona)
    {
        if (is_string($persona)) {
            $persona = $this->empleado($persona);
        }

        session()->forget(['auth_user', 'owner']);

        // Los guards (el de sanctum, sobre todo) guardan el usuario del request anterior: se los suelta para que
        // el próximo request corra como la persona nueva.
        $this->app['auth']->forgetGuards();

        $fresco = User::find($persona->id);

        $this->actingAs($fresco, 'web');

        return $fresco;
    }

    // ---------------------------------------------------------------------
    // Operaciones sobre la cuenta corriente (endpoints reales)
    // ---------------------------------------------------------------------

    /**
     * La cuenta corriente en pesos de un cliente.
     *
     * @param  \App\Models\Client  $cliente
     * @return \App\Models\CreditAccount
     */
    protected function cuenta_de($cliente)
    {
        return CreditAccount::where('model_name', 'client')
                            ->where('model_id', $cliente->id)
                            ->where('moneda_id', 1)
                            ->first();
    }

    /**
     * Saldo inicial al debe, por `POST api/current-acount/saldo-inicial` (formato del test `10_Saldo_inicial`).
     * Aserta el 201: es parte del armado.
     *
     * @param  \App\Models\Client  $cliente
     * @param  float               $monto
     * @return void
     */
    protected function saldo_inicial($cliente, $monto)
    {
        $cuenta = $this->cuenta_de($cliente);

        $respuesta = $this->postJson('api/current-acount/saldo-inicial', [
            'credit_account_id' => $cuenta->id,
            'model_name'        => 'client',
            'model_id'          => $cliente->id,
            'is_for_debe'       => true,
            'saldo_inicial'     => $monto,
        ]);

        $this->assertSame(201, $respuesta->getStatusCode(), 'El saldo inicial de '.$cliente->name.' dio '.$respuesta->getStatusCode().': '.substr((string) $respuesta->getContent(), 0, 300));
    }

    /**
     * Payload de `POST api/current-acount/pago` (formato del trait `EscenariosDePlata::cobrar_cuenta_corriente`).
     *
     * @param  \App\Models\Client  $cliente
     * @param  float               $monto
     * @return array
     */
    protected function payload_pago($cliente, $monto)
    {
        $caja = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $metodo = $this->resolver_metodo_pago_por_nombre(TestingFerreteriaSeeder::PAGO_EFECTIVO);

        return [
            'description'                    => 'Cobro de prueba de clientes asignados',
            'credit_account_id'              => $this->cuenta_de($cliente)->id,
            'is_provisorio'                  => 0,
            'model_name'                     => 'client',
            'model_id'                       => $cliente->id,
            'haber'                          => $monto,
            'current_date'                   => 1,
            'current_acount_payment_methods' => [
                [
                    'current_acount_payment_method_id' => $metodo->id,
                    'amount'                           => $monto,
                    'caja_id'                          => $caja->id,
                ],
            ],
        ];
    }

    /**
     * Cobra a un cliente por `POST api/current-acount/pago` con la persona actual. No aserta el status.
     *
     * @param  \App\Models\Client  $cliente
     * @param  float               $monto
     * @return \Illuminate\Testing\TestResponse
     */
    protected function cobrar($cliente, $monto)
    {
        return $this->postJson('api/current-acount/pago', $this->payload_pago($cliente, $monto));
    }

    /**
     * Saldo de la cuenta en pesos de un cliente, leído de la base.
     *
     * @param  \App\Models\Client  $cliente
     * @return float
     */
    protected function saldo_de($cliente)
    {
        return round((float) CreditAccount::find($this->cuenta_de($cliente)->id)->saldo, 2);
    }

    // ---------------------------------------------------------------------
    // Lectura de respuestas
    // ---------------------------------------------------------------------

    /**
     * Los clientes de una respuesta de listado o búsqueda (`models.data`, `models` o `data`).
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return array
     */
    protected function filas_de($respuesta)
    {
        $json = $respuesta->json();

        $filas = isset($json['models']) ? $json['models'] : (isset($json['data']) ? $json['data'] : []);

        if (is_array($filas) && array_key_exists('data', $filas)) {
            $filas = $filas['data'];
        }

        return is_array($filas) ? $filas : [];
    }

    /**
     * Los ids de una respuesta de listado, ordenados.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return array
     */
    protected function ids_de($respuesta)
    {
        $ids = [];

        foreach ($this->filas_de($respuesta) as $fila) {
            $ids[] = (int) $fila['id'];
        }

        sort($ids);

        return $ids;
    }

    /**
     * Ids ordenados de los clientes pedidos.
     *
     * @param  array  $clientes
     * @return array
     */
    protected function ids_de_clientes(array $clientes)
    {
        $ids = [];

        foreach ($clientes as $cliente) {
            $ids[] = (int) $cliente->id;
        }

        sort($ids);

        return $ids;
    }

    /**
     * Los cinco clientes del fixture.
     *
     * @return array
     */
    protected function todos_los_clientes()
    {
        return [$this->cliente_a1, $this->cliente_a2, $this->cliente_b1, $this->cliente_u1, $this->cliente_x1];
    }

    /**
     * Lo que ve una persona en `GET api/client` (todas las páginas que entran en 2000), `POST api/search/client` y
     * `POST api/global-search/client` (sin marca), como ids ordenados.
     *
     * @return array  ['index' => [...], 'search' => [...], 'global' => [...]]
     */
    protected function listados_de_clientes()
    {
        return [
            'index'  => $this->ids_de($this->getJson('api/client?per_page=2000')->assertStatus(200)),
            'search' => $this->ids_de($this->postJson('api/search/client', ['filters' => []])->assertStatus(200)),
            'global' => $this->ids_de($this->postJson('api/global-search/client?page=1', $this->payload_global_search(['per_page' => 200]))->assertStatus(200)),
        ];
    }

    /**
     * Payload de `POST api/global-search/client` como lo manda el buscador del listado.
     *
     * @param  array  $overrides
     * @return array
     */
    protected function payload_global_search(array $overrides = [])
    {
        return array_merge([
            'query_value'    => '',
            'props'          => [],
            'relation_props' => [],
            'extra_filters'  => [],
            'filters'        => [],
            'conector'       => 'or',
        ], $overrides);
    }

    /**
     * Ids de los clientes del fixture (sólo los cinco) presentes en una lista de ids.
     *
     * @param  array  $ids
     * @return array
     */
    protected function del_fixture(array $ids)
    {
        $propios = $this->ids_de_clientes($this->todos_los_clientes());

        $presentes = array_values(array_intersect($ids, $propios));

        sort($presentes);

        return $presentes;
    }
}
