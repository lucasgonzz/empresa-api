<?php

namespace Tests\Feature\Caja;

use App\Http\Controllers\Helpers\caja\CajaAperturaHelper;
use App\Models\Address;
use App\Models\Caja;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\Expense;
use App\Models\MovimientoCaja;
use App\Models\MovimientoEntreCaja;
use App\Models\PendingCompleted;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Escenario compartido de la misión soporte-t249-m81 (ticket 249 de Trama, 20/12/2026).
 *
 * Un empleado con acceso a Tesorería veía y operaba cajas de otras sucursales por fuera de la lista
 * de Tesorería: la regla `CajaVisibilidadHelper::ve_en_tesoreria` sólo se aplicaba al listado de
 * cajas, aperturas y movimientos, pero NO a las transferencias entre cajas, a los gastos, a la
 * Agenda ni a los movimientos manuales. Los tests de 9_, 10_ y 11_ fijan que la regla se aplique en
 * cada endpoint que recibe un id de caja, SIN tocar Vender, cobros ni las operaciones automáticas.
 *
 * Esta clase es abstracta y su nombre no termina en `Test.php`: PHPUnit no la corre sola.
 *
 * Escenario (plan §6): sucursales A y B; empleados no administradores Brisa (A), Carla (A),
 * Beto (B) y Dani (sin sucursal); Admin (admin_access = 1). Todas las cajas abiertas:
 *  - Caja A: sucursal A, saldo 1000, Tesorería = [Brisa].
 *  - Caja A2: sucursal A, saldo 0, Tesorería = [Brisa].
 *  - Caja B: sucursal B, saldo 5000, Tesorería = [Beto].
 *  - Banco compartido: sin sucursal, saldo 20000, Vender = [Brisa, Beto], Tesorería = [Admin]
 *    (Brisa lo usa en Vender pero NO lo ve en Tesorería).
 *  - Banco visible: sin sucursal, saldo 0, Tesorería = [Brisa, Beto].
 *  - Caja libre: sin listas.
 *  - Caja de otro dueño: de un dueño creado en el test, abierta, saldo 777.
 *
 * @group caja
 */
abstract class TesoreriaPorSucursalTestCase extends EmpresaTestCase
{
    /** Saldo inicial de cada caja del escenario. */
    const SALDO_CAJA_A = 1000;
    const SALDO_CAJA_B = 5000;
    const SALDO_BANCO_COMPARTIDO = 20000;
    const SALDO_CAJA_OTRO_DUENO = 777;

    /** Permisos de operación de gastos y transferencias (PermisosCatalogoHelper, «Cajas y tesorería»). */
    const PERMISOS_DE_OPERACION = [
        'expense.store', 'expense.update', 'expense.delete',
        'movimiento_entre_caja.store', 'movimiento_entre_caja.update', 'movimiento_entre_caja.delete',
    ];

    /** Id que no existe en ninguna cuenta. */
    const ID_INEXISTENTE = 99999999;

    /** @var \App\Models\User Dueño del fixture de testing. */
    protected $owner;

    /** @var \App\Models\User Empleada de la sucursal A, no admin. */
    protected $brisa;

    /** @var \App\Models\User Empleada de la sucursal A, no admin, fuera de la lista de Caja A. */
    protected $carla;

    /** @var \App\Models\User Empleado de la sucursal B, no admin. */
    protected $beto;

    /** @var \App\Models\User Empleado sin sucursal, no admin. */
    protected $dani;

    /** @var \App\Models\User Empleada con admin_access. */
    protected $admin_empleada;

    /** @var \App\Models\Caja */
    protected $caja_a;

    /** @var \App\Models\Caja */
    protected $caja_a2;

    /** @var \App\Models\Caja */
    protected $caja_b;

    /** @var \App\Models\Caja */
    protected $banco_compartido;

    /** @var \App\Models\Caja */
    protected $banco_visible;

    /** @var \App\Models\Caja */
    protected $caja_libre;

    /** @var \App\Models\Caja Segunda caja sin listas (destino de transferencias que cualquiera puede operar). */
    protected $caja_libre_2;

    /** @var \App\Models\Caja Caja de un dueño distinto al del fixture. */
    protected $caja_otro_dueno;

    /** @var \App\Models\User Dueño distinto al del fixture. */
    protected $otro_dueno;

    /** @var \App\Models\Address Sucursal A. */
    protected $direccion_a;

    /** @var \App\Models\Address Sucursal B. */
    protected $direccion_b;

    /** @var string Sufijo único para reconocer lo creado por el test. */
    protected $sufijo;

    /**
     * Arma el escenario completo con datos propios (DatabaseTransactions lo revierte al terminar).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->sufijo = 'tp' . substr(uniqid(), -7);

        $this->direccion_a = Address::create(['street' => 'Sucursal A ' . $this->sufijo, 'user_id' => $this->owner->id]);
        $this->direccion_b = Address::create(['street' => 'Sucursal B ' . $this->sufijo, 'user_id' => $this->owner->id]);

        $this->brisa = $this->crear_empleado('Brisa', $this->direccion_a->id, 0);
        $this->carla = $this->crear_empleado('Carla', $this->direccion_a->id, 0);
        $this->beto = $this->crear_empleado('Beto', $this->direccion_b->id, 0);
        $this->dani = $this->crear_empleado('Dani', null, 0);
        $this->admin_empleada = $this->crear_empleado('Admin', $this->direccion_a->id, 1);

        // Las aperturas se hacen como dueño (el helper toma el usuario autenticado como empleado de apertura).
        $this->actuar_como($this->owner);

        $this->caja_a = $this->crear_caja_abierta('Caja A', $this->direccion_a->id, self::SALDO_CAJA_A);
        $this->caja_a2 = $this->crear_caja_abierta('Caja A2', $this->direccion_a->id, 0);
        $this->caja_b = $this->crear_caja_abierta('Caja B', $this->direccion_b->id, self::SALDO_CAJA_B);
        $this->banco_compartido = $this->crear_caja_abierta('Banco compartido', null, self::SALDO_BANCO_COMPARTIDO);
        $this->banco_visible = $this->crear_caja_abierta('Banco visible', null, 0);
        $this->caja_libre = $this->crear_caja_abierta('Caja libre', null, 0);
        $this->caja_libre_2 = $this->crear_caja_abierta('Caja libre 2', null, 0);

        // Listas de «Quiénes la ven en Tesorería» (treasury_users) y de «Quiénes la usan en Vender» (users).
        $this->caja_a->treasury_users()->attach($this->brisa->id);
        $this->caja_a2->treasury_users()->attach($this->brisa->id);
        $this->caja_b->treasury_users()->attach($this->beto->id);
        $this->banco_compartido->users()->attach([$this->brisa->id, $this->beto->id]);
        $this->banco_compartido->treasury_users()->attach($this->admin_empleada->id);
        $this->banco_visible->treasury_users()->attach([$this->brisa->id, $this->beto->id]);

        // Permisos de operación (ronda 2, H1): el servidor exige expense.* y movimiento_entre_caja.* a los
        // empleados no administradores. Brisa, Carla, Beto y Dani los tienen; las pruebas de «sin permiso» crean un empleado aparte.
        foreach ([$this->brisa, $this->carla, $this->beto, $this->dani] as $empleado) {
            $this->dar_permisos($empleado, self::PERMISOS_DE_OPERACION);
        }

        // Otro dueño con su propia caja abierta: no es de la cuenta de nadie del escenario.
        $this->otro_dueno = User::create([
            'name'         => 'Otro dueno ' . $this->sufijo,
            'company_name' => 'Comercio ajeno ' . $this->sufijo,
            'email'        => 'otro-dueno-' . $this->sufijo . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->caja_otro_dueno = Caja::create([
            'num'        => random_int(100000, 999999),
            'name'       => 'Caja otro dueno ' . $this->sufijo,
            'user_id'    => $this->otro_dueno->id,
            'address_id' => null,
            'saldo'      => self::SALDO_CAJA_OTRO_DUENO,
            'moneda_id'  => 1,
        ]);
        (new CajaAperturaHelper($this->caja_otro_dueno->id))->abrir_caja();
        $this->caja_otro_dueno = $this->caja_otro_dueno->fresh();
    }

    /**
     * Olvida los guards para no arrastrar usuarios al test siguiente.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Auth::forgetGuards();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Armado del escenario
    // ------------------------------------------------------------------

    /**
     * Crea un empleado colgado del dueño.
     *
     * @param string $nombre Nombre de pila.
     * @param int|null $address_id Sucursal del empleado (null = sin sucursal).
     * @param int $admin_access 1 si es administrador.
     * @return \App\Models\User
     */
    protected function crear_empleado($nombre, $address_id, $admin_access)
    {
        return User::create([
            'name'         => $nombre . ' ' . $this->sufijo,
            'company_name' => 'Ferreteria tesoreria por sucursal',
            'email'        => strtolower($nombre) . '-' . $this->sufijo . '@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => $this->owner->id,
            'address_id'   => $address_id,
            'admin_access' => $admin_access,
        ]);
    }

    /**
     * Crea una caja del dueño del fixture SIN abrirla.
     *
     * @param string $nombre Nombre base (se le agrega el sufijo del test).
     * @param int|null $address_id Sucursal de la caja.
     * @param float $saldo Saldo inicial.
     * @return \App\Models\Caja
     */
    protected function crear_caja_sin_apertura($nombre, $address_id, $saldo)
    {
        return Caja::create([
            'num'        => random_int(100000, 999999),
            'name'       => $nombre . ' ' . $this->sufijo,
            'user_id'    => $this->owner->id,
            'address_id' => $address_id,
            'saldo'      => $saldo,
            'moneda_id'  => 1,
        ]);
    }

    /**
     * Crea una caja del dueño y le abre un turno (apertura vigente), como lo hace la pantalla.
     *
     * @param string $nombre Nombre base.
     * @param int|null $address_id Sucursal de la caja.
     * @param float $saldo Saldo inicial.
     * @return \App\Models\Caja Caja refrescada, con `current_apertura_caja_id`.
     */
    protected function crear_caja_abierta($nombre, $address_id, $saldo)
    {
        $caja = $this->crear_caja_sin_apertura($nombre, $address_id, $saldo);

        (new CajaAperturaHelper($caja->id))->abrir_caja();

        return $caja->fresh();
    }

    /**
     * Cambia el usuario autenticado.
     *
     * @param \App\Models\User $user
     * @return void
     */
    protected function actuar_como($user)
    {
        Auth::forgetGuards();

        $this->actingAs($user, 'web');
    }

    /**
     * Da a un empleado los permisos indicados (los crea en el catálogo de la base de test si faltan).
     *
     * @param \App\Models\User $empleado
     * @param string[] $slugs Slugs de permiso.
     * @return void
     */
    protected function dar_permisos($empleado, array $slugs)
    {
        foreach ($slugs as $slug) {
            $permiso = \App\Models\PermissionEmpresa::where('slug', $slug)->first()
                ?? \App\Models\PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'Cajas']);

            $empleado->permissions()->syncWithoutDetaching([$permiso->id]);
        }
    }

    /**
     * Da a un empleado el permiso `expense.index` (la exportación de gastos lo pide).
     *
     * @param \App\Models\User $empleado
     * @return void
     */
    protected function dar_permiso_de_gastos($empleado)
    {
        $permiso = \App\Models\PermissionEmpresa::where('slug', 'expense.index')->first()
            ?? \App\Models\PermissionEmpresa::forceCreate(['slug' => 'expense.index', 'name' => 'Ver gastos', 'model_name' => 'Gastos']);

        $empleado->permissions()->attach($permiso->id);
    }

    // ------------------------------------------------------------------
    // Mensajes exactos del contrato (copiados del plan, no leídos del código)
    // ------------------------------------------------------------------

    /**
     * Mensaje del 403 cuando el actor no ve en Tesorería una caja que quiso operar.
     *
     * @param \App\Models\Caja[] $cajas Cajas no permitidas.
     * @return string
     */
    protected function mensaje_no_operable(array $cajas)
    {
        $nombres = [];

        foreach ($cajas as $caja) {
            $nombres[] = '«' . $caja->name . '»';
        }

        return 'No tenés permiso para operar la caja ' . implode(', ', $nombres)
            . '. Pedile al dueño que te agregue en «Quiénes la ven en Tesorería» de esa caja.';
    }

    /**
     * Mensaje del 422 cuando la caja no existe en la cuenta (inexistente o de otro dueño).
     *
     * @param int $caja_id
     * @return string
     */
    protected function mensaje_inexistente($caja_id)
    {
        return 'La caja N° ' . $caja_id . ' no existe en tu cuenta. Actualizá la pantalla y elegí otra.';
    }

    /**
     * Aserción del 403 de caja no operable: código, mensaje exacto y `cajas_no_permitidas`.
     *
     * @param \Illuminate\Testing\TestResponse $response
     * @param \App\Models\Caja[] $cajas Cajas que el servidor tiene que nombrar.
     * @param string $contexto Descripción del caso (para el mensaje de fallo).
     * @return void
     */
    protected function assert_403_no_operable($response, array $cajas, $contexto)
    {
        $response->assertStatus(403);

        $ids = [];

        foreach ($cajas as $caja) {
            $ids[] = (int) $caja->id;
        }

        $this->assertSame($this->mensaje_no_operable($cajas), $response->json('message'), $contexto . ': mensaje del 403.');
        $this->assertSame($ids, array_map('intval', (array) $response->json('cajas_no_permitidas')), $contexto . ': cajas_no_permitidas.');
    }

    /**
     * Aserción del 422 de caja inexistente / de otro dueño.
     *
     * @param \Illuminate\Testing\TestResponse $response
     * @param int $caja_id Id que el servidor tiene que nombrar.
     * @param string $contexto Descripción del caso.
     * @return void
     */
    protected function assert_422_inexistente($response, $caja_id, $contexto)
    {
        $response->assertStatus(422);

        $this->assertSame($this->mensaje_inexistente($caja_id), $response->json('message'), $contexto . ': mensaje del 422.');
    }

    // ------------------------------------------------------------------
    // Fotos «antes / después» para probar que no se escribió nada
    // ------------------------------------------------------------------

    /**
     * Foto de todo lo que una operación de plata puede escribir: conteos de tablas y saldos de las
     * cajas del escenario. Dos fotos iguales prueban que no hubo ninguna escritura.
     *
     * @return array
     */
    protected function foto()
    {
        $saldos = [];

        foreach ($this->todas_las_cajas() as $clave => $caja) {
            $saldos[$clave] = (float) Caja::find($caja->id)->saldo;
        }

        return [
            'expenses'            => Expense::count(),
            'pivot_de_gastos'     => DB::table('expense_current_acount_payment_method')->count(),
            'movimiento_cajas'    => MovimientoCaja::count(),
            'movimiento_entre'    => MovimientoEntreCaja::count(),
            'pending_completeds'  => PendingCompleted::count(),
            'saldos'              => $saldos,
        ];
    }

    /**
     * Las cajas del escenario por clave corta.
     *
     * @return array<string, \App\Models\Caja>
     */
    protected function todas_las_cajas()
    {
        return [
            'a'                => $this->caja_a,
            'a2'               => $this->caja_a2,
            'b'                => $this->caja_b,
            'banco_compartido' => $this->banco_compartido,
            'banco_visible'    => $this->banco_visible,
            'libre'            => $this->caja_libre,
            'otro_dueno'       => $this->caja_otro_dueno,
        ];
    }

    /**
     * Saldo actual de una caja, leído de la base.
     *
     * @param \App\Models\Caja $caja
     * @return float
     */
    protected function saldo_de($caja)
    {
        return (float) Caja::find($caja->id)->saldo;
    }

    // ------------------------------------------------------------------
    // Pedidos de uso común
    // ------------------------------------------------------------------

    /**
     * Fila de método de pago de un gasto (forma que manda MultiPaymentMethods) en efectivo.
     *
     * @param \App\Models\Caja|int $caja Caja o id de caja.
     * @param float $monto
     * @return array
     */
    protected function fila_de_pago($caja, $monto)
    {
        $metodo = CurrentAcountPaymentMethod::where('name', TestingFerreteriaSeeder::PAGO_EFECTIVO)->first();

        return [
            'current_acount_payment_method_id' => $metodo->id,
            'amount'                           => $monto,
            'caja_id'                          => is_object($caja) ? $caja->id : $caja,
            'moneda_id'                        => 1,
            'cotizacion'                       => null,
            'amount_cotizado'                  => null,
        ];
    }

    /**
     * POST api/expense con las filas de pago indicadas (el monto del gasto es la suma de las filas).
     *
     * @param array $filas Filas de `fila_de_pago()`.
     * @param string $marca Texto para reconocer el gasto en búsquedas (va a `observations`).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function post_gasto(array $filas, $marca = 'gasto')
    {
        $monto = 0;

        foreach ($filas as $fila) {
            $monto += $fila['amount'];
        }

        return $this->postJson('api/expense', [
            'amount'          => $monto,
            'moneda_id'       => 1,
            'importe_iva'     => 0,
            'observations'    => $marca . ' ' . $this->sufijo,
            'created_at'      => Carbon::now()->format('Y-m-d H:i:s'),
            'payment_methods' => $filas,
        ]);
    }

    /**
     * Crea un gasto como dueño (siempre permitido) y devuelve su modelo. Deja autenticado al dueño.
     *
     * @param array $filas Filas de pago ([] = gasto sin caja).
     * @param string $marca Texto para `observations`.
     * @return \App\Models\Expense
     */
    protected function gasto_del_dueno(array $filas, $marca)
    {
        $this->actuar_como($this->owner);

        $monto = 0;

        foreach ($filas as $fila) {
            $monto += $fila['amount'];
        }

        // Sin filas el gasto no tiene caja: se le da un monto fijo para que sea un gasto válido.
        if (count($filas) === 0) {
            $monto = 23;
        }

        $response = $this->postJson('api/expense', [
            'amount'          => $monto,
            'moneda_id'       => 1,
            'importe_iva'     => 0,
            'observations'    => $marca . ' ' . $this->sufijo,
            'created_at'      => Carbon::now()->format('Y-m-d H:i:s'),
            'payment_methods' => $filas,
        ]);

        $response->assertStatus(201);

        return Expense::findOrFail($response->json('model.id'));
    }

    /**
     * POST api/movimiento-entre-caja.
     *
     * @param int|null $from_caja_id Origen.
     * @param int|null $to_caja_id Destino.
     * @param float $monto
     * @return \Illuminate\Testing\TestResponse
     */
    protected function post_transferencia($from_caja_id, $to_caja_id, $monto)
    {
        $cuerpo = ['amount' => $monto];

        if (!is_null($from_caja_id)) {
            $cuerpo['from_caja_id'] = $from_caja_id;
        }

        if (!is_null($to_caja_id)) {
            $cuerpo['to_caja_id'] = $to_caja_id;
        }

        return $this->postJson('api/movimiento-entre-caja', $cuerpo);
    }

    /**
     * Crea una transferencia como dueño (siempre permitida) y devuelve su modelo. Deja autenticado al dueño.
     *
     * @param \App\Models\Caja $origen
     * @param \App\Models\Caja $destino
     * @param float $monto
     * @return \App\Models\MovimientoEntreCaja
     */
    protected function transferencia_del_dueno($origen, $destino, $monto)
    {
        $this->actuar_como($this->owner);

        $response = $this->post_transferencia($origen->id, $destino->id, $monto);

        $response->assertStatus(201);

        return MovimientoEntreCaja::findOrFail($response->json('model.id'));
    }

    /**
     * Ids de los modelos de una respuesta de listado o de búsqueda (`models` plano o paginado en `models.data`).
     *
     * @param \Illuminate\Testing\TestResponse $response
     * @return int[]
     */
    protected function ids_de($response)
    {
        $filas = $response->json('models');

        if (is_array($filas) && isset($filas['data'])) {
            $filas = $filas['data'];
        }

        $ids = [];

        foreach ((array) $filas as $fila) {
            $ids[] = (int) $fila['id'];
        }

        return $ids;
    }
}
