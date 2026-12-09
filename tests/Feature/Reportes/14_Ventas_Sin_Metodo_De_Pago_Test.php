<?php

namespace Tests\Feature\Reportes;

use App\Models\Address;
use App\Models\Client;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\Expense;
use App\Models\Provider;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t177-m51 (ticket de soporte 177, cliente "2r", 29/11/2026): buscar un rango de
 * fechas en Reportes seguía tirando "Server Error" después de la misión m49.
 *
 * 🔴 QUÉ PROTEGE.
 *
 * `PerformanceHelper` arma el reparto por método de pago (`ingresos_mostrador`,
 * `ingresos_cuenta_corriente`, `payment_methods_gastos`, `pagos_a_proveedores`, el reparto por
 * empleado y por sucursal) con una clave por cada fila de `current_acount_payment_methods`. Pero
 * cuando una venta de mostrador, un cobro de cuenta corriente o un gasto no tenía método, el código
 * lo mandaba "a mano" al id 3 (el "Efectivo" del seeder de fábrica), y cuando traía el id de un
 * método que ya se borró indexaba una clave que no existe. En la base de 2r la tabla de métodos no
 * tiene id 3 (tiene 9 y 17 a 24), así que `ingresos_mostrador[3]['total'] += ...` reventaba con
 * `ErrorException: Undefined offset: 3` (34 errores en producción, rangos de junio a octubre).
 *
 * 🔴 LA REGLA (decisión del plan, §2.1):
 *
 *  - Sin método (null o 0): va a Efectivo (id 3) SI EXISTE; si no existe, al bucket
 *    "Sin método de pago / Otros" (id 0).
 *  - Método que no existe en el catálogo (id cargado y borrado después): siempre al bucket Otros.
 *  - Con el id 3 presente los números históricos NO cambian (guardas CA6/CA7/CA8-con-efectivo).
 *
 * 🔴 FIXTURE SINTÉTICO. Nada de datos de 2r ni de ningún cliente: el año 2007 está libre en
 * `tests/` (`grep -rlE "'2007-" tests | wc -l` da 0), así que los totales absolutos no se mezclan
 * con los de otros tests. La base de testing SÍ tiene el método 3; los tests "sin Efectivo" lo
 * borran DENTRO de la transacción de `DatabaseTransactions` (se revierte sola al terminar).
 * El método 999 es el "inexistente"; el test lo afirma con `assertFalse(...exists())`.
 *
 * Fixture "F" (ver `sembrar_fixture()`):
 *  - V1 venta de mostrador SIN método, 2007-06-15, $1000.
 *  - V2 venta de mostrador con método 999 (inexistente) en la cabecera, con empleado y sucursal,
 *    2007-08-10, $500.
 *  - V3 venta de mostrador cuyo pivote apunta al método 999, 2007-09-20, $400.
 *  - V4 venta de mostrador con Transferencia (id 4), 2007-10-05, $300.
 *  - P1 cobro de cliente de cuenta corriente sin métodos, 2007-09-05, $700.
 *  - G1 gasto sin método, 2007-07-01, $200.
 *  - PP1 pago a proveedor sin métodos, 2007-10-20, $300.
 *
 * Hoy fallan CA1 a CA6 y el primer caso de CA8; CA7 y el segundo caso de CA8 son guardas de no
 * regresión que pasan antes y después (están declaradas como tales en el plan, §7).
 *
 * PHP 7.4 (nada de `?->`, `match`, `str_contains` ni argumentos nombrados).
 *
 * @group reportes
 */
class Ventas_Sin_Metodo_De_Pago_Test extends EmpresaTestCase
{
    /** Delta para comparar floats, mismo criterio que el resto de la carpeta. */
    const DELTA = 0.01;

    /** Primer día del rango histórico (varios meses). */
    const DESDE = '2007-06-01';

    /** Último día del rango histórico (junio a octubre: 5 segmentos mensuales). */
    const HASTA = '2007-10-31';

    /** Id del método de pago "Efectivo" del seeder de fábrica, al que el código legacy mandaba lo "sin método". */
    const METODO_EFECTIVO = 3;

    /** Id de la Transferencia del seeder de fábrica (un método real y distinto de Efectivo). */
    const METODO_TRANSFERENCIA = 4;

    /** Id de un método que NO existe en el catálogo (el test lo comprueba). */
    const METODO_INEXISTENTE = 999;

    /** Id del bucket "Sin método de pago / Otros" que agrega la misión. */
    const METODO_OTROS = 0;

    /** Rótulo del bucket "Sin método de pago / Otros". */
    const NOMBRE_OTROS = 'Sin método de pago / Otros';

    /** @var \App\Models\User Dueño del fixture. */
    protected $dueno;

    /** @var \App\Models\Client|null Cliente del fixture (para los cobros de cuenta corriente). */
    protected $cliente;

    /** @var \App\Models\Provider|null Proveedor del fixture (para el pago a proveedor). */
    protected $proveedor;

    /**
     * Guarda el dueño, un cliente y un proveedor del fixture (EmpresaTestCase ya dejó autenticado
     * al dueño).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->cliente = Client::where('user_id', $this->dueno->id)->first();

        $this->proveedor = Provider::where('user_id', $this->dueno->id)->first();
    }

    // =============================================================================================
    // SIEMBRA
    // =============================================================================================

    /**
     * Borra el método "Efectivo" (id 3) de la base de testing, igual que en la base de 2r. Corre
     * dentro de la transacción del test, así que se revierte sola.
     *
     * @return void
     */
    protected function borrar_metodo_efectivo()
    {
        DB::table('current_acount_payment_methods')->where('id', self::METODO_EFECTIVO)->delete();

        $this->assertFalse(
            CurrentAcountPaymentMethod::where('id', self::METODO_EFECTIVO)->exists(),
            'El fixture necesita una base sin el método de pago id 3.'
        );
    }

    /**
     * Siembra una venta de mostrador terminada (sin cliente) con un `created_at` exacto.
     *
     * @param string   $momento       'Y-m-d H:i:s'.
     * @param float    $total
     * @param int|null $metodo_id     `sales.current_acount_payment_method_id` (null = sin método).
     * @param array    $extra         Columnas extra (employee_id, address_id...).
     * @return \App\Models\Sale
     */
    protected function venta_mostrador_en($momento, $total, $metodo_id = null, $extra = [])
    {
        $creada = Carbon::parse($momento);

        return Sale::create(array_merge([
            'user_id'                          => $this->dueno->id,
            'client_id'                        => null,
            'moneda_id'                        => 1,
            'total'                            => $total,
            'terminada'                        => 1,
            'current_acount_payment_method_id' => $metodo_id,
            /* Se pasa en el create a propósito: Eloquent respeta `created_at` si ya viene sucio. */
            'created_at'                       => $creada,
            'updated_at'                       => $creada,
        ], $extra));
    }

    /**
     * Siembra un gasto sin método de pago con un `created_at` exacto.
     *
     * @param string $momento
     * @param float  $monto
     * @return \App\Models\Expense
     */
    protected function gasto_en($momento, $monto)
    {
        $creado = Carbon::parse($momento);

        return Expense::create([
            'user_id'    => $this->dueno->id,
            'amount'     => $monto,
            'moneda_id'  => 1,
            'created_at' => $creado,
            'updated_at' => $creado,
        ]);
    }

    /**
     * Inserta un movimiento de cuenta corriente tipo "pago" directo en la tabla (es setup: lo que se
     * prueba es el reporte, no el flujo que crea el pago). Sin métodos de pago asociados.
     *
     * @param array $atributos Columnas que pisan los valores por defecto.
     * @return int Id insertado.
     */
    protected function sembrar_pago($atributos)
    {
        return DB::table('current_acounts')->insertGetId(array_merge([
            'user_id'    => $this->dueno->id,
            'haber'      => 1000,
            'status'     => 'pago_from_client',
            'detalle'    => 'soporte-t177-m51',
            'created_at' => '2007-09-05 10:00:00',
            'updated_at' => '2007-09-05 10:00:00',
        ], $atributos));
    }

    /**
     * Siembra el fixture "F" (ver el docblock de la clase).
     *
     * @param bool $con_inexistentes true = incluye V2 y V3 (métodos que no existen); false = sólo
     *                               V1, V4, P1, G1 y PP1 (datos válidos, para la guarda CA7).
     * @return void
     */
    protected function sembrar_fixture($con_inexistentes = true)
    {
        $this->assertFalse(
            CurrentAcountPaymentMethod::where('id', self::METODO_INEXISTENTE)->exists(),
            'El método 999 tiene que ser inexistente para que el fixture tenga sentido.'
        );

        /* V1: venta de mostrador sin método (la causa de 2r). */
        $this->venta_mostrador_en('2007-06-15 10:00:00', 1000);

        if ($con_inexistentes) {

            $deposito = Address::where('user_id', $this->dueno->id)->first();

            /* V2: método inexistente en la cabecera, con empleado y sucursal (rutas por empleado y por sucursal). */
            $this->venta_mostrador_en('2007-08-10 10:00:00', 500, self::METODO_INEXISTENTE, [
                'employee_id' => $this->dueno->id,
                'address_id'  => $deposito->id,
            ]);

            /* V3: sin método en la cabecera y con una fila de pivote hacia un método borrado. */
            $venta_con_pivote = $this->venta_mostrador_en('2007-09-20 10:00:00', 400);

            DB::table('current_acount_payment_method_sale')->insert([
                'current_acount_payment_method_id' => self::METODO_INEXISTENTE,
                'sale_id'                          => $venta_con_pivote->id,
                'amount'                           => 400,
                'created_at'                       => '2007-09-20 10:00:00',
                'updated_at'                       => '2007-09-20 10:00:00',
            ]);
        }

        /* V4: venta de mostrador con un método real (Transferencia). */
        $this->venta_mostrador_en('2007-10-05 10:00:00', 300, self::METODO_TRANSFERENCIA);

        /* P1: cobro de cuenta corriente de un cliente, sin métodos de pago. */
        $this->sembrar_pago([
            'client_id'  => $this->cliente->id,
            'haber'      => 700,
            'created_at' => '2007-09-05 10:00:00',
            'updated_at' => '2007-09-05 10:00:00',
        ]);

        /* G1: gasto sin método. */
        $this->gasto_en('2007-07-01 10:00:00', 200);

        /* PP1: pago a proveedor sin métodos. */
        $this->sembrar_pago([
            'provider_id' => $this->proveedor->id,
            'haber'       => 300,
            'created_at'  => '2007-10-20 10:00:00',
            'updated_at'  => '2007-10-20 10:00:00',
        ]);
    }

    // =============================================================================================
    // LECTURA
    // =============================================================================================

    /**
     * Pide Gráficos (reporte legado `GET api/company-performance/{desde}/{hasta}`).
     *
     * @param string $desde
     * @param string $hasta
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_graficos($desde = self::DESDE, $hasta = self::HASTA)
    {
        return $this->getJson('api/company-performance/'.$desde.'/'.$hasta);
    }

    /**
     * Suma los `pivot.amount` de los ítems de una lista (`ingresos_mostrador`, `gastos`...) que
     * tengan el id de método dado.
     *
     * @param array $lista     Lista de ítems `{id, name, pivot: {amount}}`.
     * @param int   $metodo_id
     * @return float
     */
    protected function monto_del_metodo($lista, $metodo_id)
    {
        $total = 0.0;

        foreach ($lista as $item) {
            if ((int) $item['id'] === (int) $metodo_id) {
                $total += (float) $item['pivot']['amount'];
            }
        }

        return $total;
    }

    /**
     * Ids de los ítems de una lista de repartos, ordenados, para compararlos.
     *
     * @param array $lista
     * @return array<int,int>
     */
    protected function ids_de($lista)
    {
        $ids = [];

        foreach ($lista as $item) {
            $ids[] = (int) $item['id'];
        }

        sort($ids);

        return $ids;
    }

    /**
     * Suma de todos los `pivot.amount` de una lista de repartos.
     *
     * @param array $lista
     * @return float
     */
    protected function suma_de_repartos($lista)
    {
        $total = 0.0;

        foreach ($lista as $item) {
            $total += (float) $item['pivot']['amount'];
        }

        return $total;
    }

    /**
     * Pide el Flujo de Caja y devuelve el array `flujo_caja`, o corta el test con el cuerpo
     * completo si la respuesta no fue 200.
     *
     * @param string $desde
     * @param string $hasta
     * @return array
     */
    protected function pedir_flujo_caja($desde = self::DESDE, $hasta = self::HASTA)
    {
        $respuesta = $this->getJson('api/reportes/flujo-caja?desde='.$desde.'&hasta='.$hasta.'&moneda=pesos');

        if ($respuesta->getStatusCode() !== 200) {
            $this->fail('GET api/reportes/flujo-caja devolvió '.$respuesta->getStatusCode().': '.$respuesta->getContent());
        }

        $cuerpo = json_decode($respuesta->getContent(), true);

        $this->assertArrayHasKey('flujo_caja', $cuerpo);

        return $cuerpo['flujo_caja'];
    }

    /**
     * Suma el `total` de las filas de un desglose por caja y método que tengan el método dado, y
     * cuenta cuántas filas hay.
     *
     * @param array $desglose  Filas `{current_acount_payment_method_id, caja_id, total}`.
     * @param int   $metodo_id
     * @return array [suma, cantidad_de_filas]
     */
    protected function filas_del_metodo($desglose, $metodo_id)
    {
        $suma = 0.0;
        $cantidad = 0;

        foreach ($desglose as $fila) {
            if ((int) $fila['current_acount_payment_method_id'] === (int) $metodo_id) {
                $suma += (float) $fila['total'];
                $cantidad++;
            }
        }

        return [$suma, $cantidad];
    }

    // =============================================================================================
    // CA1 a CA4: base SIN el método 3
    // =============================================================================================

    /**
     * CA1 (causa de 2r): con el id 3 borrado, un rango de junio a octubre con ventas sin método y
     * con método inexistente responde 201 (hoy 500 "Undefined offset: 3") y los totales escalares
     * son los correctos.
     *
     * @test
     */
    public function test_rango_junio_octubre_sin_metodo_efectivo_no_rompe()
    {
        $this->borrar_metodo_efectivo();
        $this->sembrar_fixture();

        $respuesta = $this->pedir_graficos();

        $this->assertSame(201, $respuesta->getStatusCode(), 'El rango jun-oct sin Efectivo no puede romper: '.substr($respuesta->getContent(), 0, 300));

        $this->assertCount(5, $respuesta->json('meses_anteriores'), 'Junio a octubre son cinco segmentos mensuales.');

        $modelo = $respuesta->json('model');

        $this->assertEqualsWithDelta(2200, (float) $modelo['total_pagado_mostrador'], self::DELTA);
        $this->assertEqualsWithDelta(700, (float) $modelo['total_pagado_a_cuenta_corriente'], self::DELTA);
        $this->assertEqualsWithDelta(200, (float) $modelo['total_gastos'], self::DELTA);
        $this->assertEqualsWithDelta(300, (float) $modelo['total_pagado_a_proveedores'], self::DELTA);
    }

    /**
     * CA2: lo que no tiene método (o lo tiene borrado) se ve como "Sin método de pago / Otros" y el
     * reparto por método cierra contra `total_pagado_mostrador`.
     *
     * @test
     */
    public function test_sin_metodo_e_inexistente_van_al_bucket_otros_y_el_reparto_cierra()
    {
        $this->borrar_metodo_efectivo();
        $this->sembrar_fixture();

        $respuesta = $this->pedir_graficos();
        $respuesta->assertStatus(201);

        $modelo = $respuesta->json('model');

        /* Mostrador: V1 + V2 + V3 = 1900 en Otros, V4 = 300 en Transferencia, nada en el 3. */
        $this->assertEqualsWithDelta(1900, $this->monto_del_metodo($modelo['ingresos_mostrador'], self::METODO_OTROS), self::DELTA);
        $this->assertEqualsWithDelta(300, $this->monto_del_metodo($modelo['ingresos_mostrador'], self::METODO_TRANSFERENCIA), self::DELTA);
        $this->assertNotContains(self::METODO_EFECTIVO, $this->ids_de($modelo['ingresos_mostrador']), 'No puede haber ítem id 3 si el método no existe.');

        /* El ítem del bucket trae el rótulo que lee la SPA (`metodo.name`). */
        $nombres = [];
        foreach ($modelo['ingresos_mostrador'] as $item) {
            if ((int) $item['id'] === self::METODO_OTROS) {
                $nombres[] = $item['name'];
            }
        }
        $this->assertSame([self::NOMBRE_OTROS], $nombres);

        /* El reparto cierra: la suma de todos los métodos es el total cobrado en mostrador. */
        $this->assertEqualsWithDelta(
            (float) $modelo['total_pagado_mostrador'],
            $this->suma_de_repartos($modelo['ingresos_mostrador']),
            self::DELTA
        );

        /* Cobros de cuenta corriente y gastos sin método también van a Otros. */
        $this->assertEqualsWithDelta(700, $this->monto_del_metodo($modelo['ingresos_cuenta_corriente'], self::METODO_OTROS), self::DELTA);
        $this->assertEqualsWithDelta(200, $this->monto_del_metodo($modelo['gastos'], self::METODO_OTROS), self::DELTA);
    }

    /**
     * CA3: el bucket NO viaja en los repartos por empleado ni por sucursal (los gráficos de la SPA
     * indexan por el catálogo de métodos y un id 0 los rompería en el navegador), y V2, que tiene
     * empleado y sucursal con un método inexistente, ya no revienta.
     *
     * @test
     */
    public function test_graficos_de_empleado_y_sucursal_no_reciben_el_bucket()
    {
        $this->borrar_metodo_efectivo();
        $this->sembrar_fixture();

        $respuesta = $this->pedir_graficos();
        $respuesta->assertStatus(201);

        $modelo = $respuesta->json('model');

        foreach (['users_payment_methods_formated', 'addresses_payment_methods_formated'] as $clave) {

            $this->assertArrayHasKey($clave, $modelo);

            foreach ($modelo[$clave] as $fila) {
                foreach ($fila['payment_methods'] as $metodo) {
                    $this->assertNotSame(self::METODO_OTROS, (int) $metodo['id'], 'El id 0 no puede llegar a '.$clave);
                    $this->assertNotSame(self::METODO_INEXISTENTE, (int) $metodo['id'], 'El id inexistente no puede llegar a '.$clave);
                }
            }
        }
    }

    /**
     * CA4: un solo día, sin Efectivo, también anda y el bucket aparece.
     *
     * @test
     */
    public function test_un_solo_dia_sin_metodo_efectivo()
    {
        $this->borrar_metodo_efectivo();
        $this->sembrar_fixture();

        $respuesta = $this->pedir_graficos('2007-06-15', '2007-06-15');

        $this->assertSame(201, $respuesta->getStatusCode(), 'Un solo día sin Efectivo no puede romper: '.substr($respuesta->getContent(), 0, 300));

        $modelo = $respuesta->json('model');

        $this->assertEqualsWithDelta(1000, (float) $modelo['total_pagado_mostrador'], self::DELTA);
        $this->assertEqualsWithDelta(1000, $this->monto_del_metodo($modelo['ingresos_mostrador'], self::METODO_OTROS), self::DELTA);
    }

    /**
     * CA5: el tablero del día (`GET api/company-performance` sin fechas, snapshot persistido) no
     * revienta sin Efectivo, persiste la fila del bucket (método 0) y la devuelve.
     *
     * @test
     */
    public function test_tablero_del_dia_persiste_y_muestra_el_bucket()
    {
        $this->borrar_metodo_efectivo();

        $base = $this->getJson('api/company-performance?forzar=1');
        $base->assertStatus(201);

        $monto_base = $this->monto_del_metodo($base->json('model.ingresos_mostrador'), self::METODO_OTROS);

        /* Venta de mostrador sin método de hoy: va al bucket Otros del snapshot del día. */
        $this->venta_mostrador_en(Carbon::now()->format('Y-m-d H:i:s'), 1000);

        $respuesta = $this->getJson('api/company-performance?forzar=1');

        $this->assertSame(201, $respuesta->getStatusCode(), 'El tablero del día sin Efectivo no puede romper: '.substr($respuesta->getContent(), 0, 300));

        $this->assertEqualsWithDelta(
            $monto_base + 1000,
            $this->monto_del_metodo($respuesta->json('model.ingresos_mostrador'), self::METODO_OTROS),
            self::DELTA
        );

        /* La fila del bucket quedó persistida en el pivote del snapshot. */
        $this->assertTrue(
            DB::table('company_performance_ingresos_mostrador')
                ->where('company_performance_id', $respuesta->json('model.id'))
                ->where('current_acount_payment_method_id', self::METODO_OTROS)
                ->exists(),
            'Falta la fila de pivote del bucket (método 0) en company_performance_ingresos_mostrador.'
        );
    }

    // =============================================================================================
    // CA6 y CA7: base CON el método 3
    // =============================================================================================

    /**
     * CA6: con Efectivo presente lo "sin método" sigue yendo a Efectivo (regla histórica) y lo que
     * apunta a un método inexistente va a Otros (hoy revienta con "Undefined offset: 999").
     *
     * @test
     */
    public function test_con_efectivo_presente_sin_metodo_sigue_en_efectivo_e_inexistente_va_a_otros()
    {
        $this->assertTrue(CurrentAcountPaymentMethod::where('id', self::METODO_EFECTIVO)->exists(), 'La base de testing debe tener el método 3.');

        $this->sembrar_fixture();

        $respuesta = $this->pedir_graficos();

        $this->assertSame(201, $respuesta->getStatusCode(), 'Un método inexistente no puede romper el rango: '.substr($respuesta->getContent(), 0, 300));

        $modelo = $respuesta->json('model');

        /* Mostrador: V1 + V3 (sin método vigente) en Efectivo, V2 (999) en Otros, V4 en Transferencia. */
        $this->assertEqualsWithDelta(1400, $this->monto_del_metodo($modelo['ingresos_mostrador'], self::METODO_EFECTIVO), self::DELTA);
        $this->assertEqualsWithDelta(500, $this->monto_del_metodo($modelo['ingresos_mostrador'], self::METODO_OTROS), self::DELTA);
        $this->assertEqualsWithDelta(300, $this->monto_del_metodo($modelo['ingresos_mostrador'], self::METODO_TRANSFERENCIA), self::DELTA);
        $this->assertEqualsWithDelta(
            (float) $modelo['total_pagado_mostrador'],
            $this->suma_de_repartos($modelo['ingresos_mostrador']),
            self::DELTA
        );

        /* Cuenta corriente y gastos: todo a Efectivo y sin bucket Otros. */
        $this->assertEqualsWithDelta(700, $this->monto_del_metodo($modelo['ingresos_cuenta_corriente'], self::METODO_EFECTIVO), self::DELTA);
        $this->assertNotContains(self::METODO_OTROS, $this->ids_de($modelo['ingresos_cuenta_corriente']));
        $this->assertEqualsWithDelta(200, $this->monto_del_metodo($modelo['gastos'], self::METODO_EFECTIVO), self::DELTA);
        $this->assertNotContains(self::METODO_OTROS, $this->ids_de($modelo['gastos']));
    }

    /**
     * CA7 (GUARDA DE NO REGRESIÓN, pasa hoy y después de la misión; no es un rojo): con Efectivo
     * presente y sólo datos válidos el reparto es el de siempre y no aparece ningún bucket Otros.
     *
     * @test
     */
    public function test_con_efectivo_presente_y_datos_validos_el_reparto_no_cambia()
    {
        $this->sembrar_fixture(false);

        $respuesta = $this->pedir_graficos();
        $respuesta->assertStatus(201);

        $modelo = $respuesta->json('model');

        $this->assertEqualsWithDelta(1000, $this->monto_del_metodo($modelo['ingresos_mostrador'], self::METODO_EFECTIVO), self::DELTA);
        $this->assertEqualsWithDelta(300, $this->monto_del_metodo($modelo['ingresos_mostrador'], self::METODO_TRANSFERENCIA), self::DELTA);
        $this->assertEqualsWithDelta(700, $this->monto_del_metodo($modelo['ingresos_cuenta_corriente'], self::METODO_EFECTIVO), self::DELTA);
        $this->assertEqualsWithDelta(200, $this->monto_del_metodo($modelo['gastos'], self::METODO_EFECTIVO), self::DELTA);

        /* Mismo reparto que antes: exactamente los ids del catálogo, sin el 0. */
        $ids_del_catalogo = CurrentAcountPaymentMethod::pluck('id')->map(function ($id) {
            return (int) $id;
        })->toArray();
        sort($ids_del_catalogo);

        $this->assertSame($ids_del_catalogo, $this->ids_de($modelo['ingresos_mostrador']));
        $this->assertNotContains(self::METODO_OTROS, $this->ids_de($modelo['ingresos_cuenta_corriente']));
        $this->assertNotContains(self::METODO_OTROS, $this->ids_de($modelo['gastos']));
    }

    // =============================================================================================
    // CA8: Flujo de Caja
    // =============================================================================================

    /**
     * CA8 (primer caso): sin Efectivo, el Flujo de Caja manda lo "sin método" a la fila id 0
     * ("Sin método" en la SPA) y no a un id 3 que no existe (hoy sale con id 3 y la SPA lo rotula
     * "Método #3").
     *
     * @test
     */
    public function test_flujo_de_caja_sin_efectivo_usa_el_bucket_otros()
    {
        $this->borrar_metodo_efectivo();
        $this->sembrar_fixture();

        $flujo = $this->pedir_flujo_caja();

        /* Ingresos sin método: V1 1000 + V3 400 + P1 700 (V2 sale con su propio id 999: otro tema). */
        list($ingresos_otros, $filas_otros) = $this->filas_del_metodo($flujo['ingresos_por_caja_metodo'], self::METODO_OTROS);
        list($ingresos_en_3, $filas_en_3) = $this->filas_del_metodo($flujo['ingresos_por_caja_metodo'], self::METODO_EFECTIVO);

        $this->assertEqualsWithDelta(2100, $ingresos_otros, self::DELTA, 'Los ingresos sin método tienen que salir en el id 0.');
        $this->assertSame(0, $filas_en_3, 'No puede haber ingresos en el id 3 si el método no existe.');

        /* Egresos sin método: G1 200 + PP1 300. */
        list($egresos_otros, $filas_egresos_otros) = $this->filas_del_metodo($flujo['egresos_por_caja_metodo'], self::METODO_OTROS);
        list($egresos_en_3, $filas_egresos_en_3) = $this->filas_del_metodo($flujo['egresos_por_caja_metodo'], self::METODO_EFECTIVO);

        $this->assertEqualsWithDelta(500, $egresos_otros, self::DELTA, 'Los egresos sin método tienen que salir en el id 0.');
        $this->assertSame(0, $filas_egresos_en_3, 'No puede haber egresos en el id 3 si el método no existe.');
    }

    /**
     * CA8 (segundo caso, GUARDA, pasa hoy y después): con Efectivo presente el Flujo de Caja sigue
     * mandando lo "sin método" al id 3 y no aparece ninguna fila id 0.
     *
     * @test
     */
    public function test_flujo_de_caja_con_efectivo_no_cambia()
    {
        $this->assertTrue(CurrentAcountPaymentMethod::where('id', self::METODO_EFECTIVO)->exists(), 'La base de testing debe tener el método 3.');

        $this->sembrar_fixture();

        $flujo = $this->pedir_flujo_caja();

        list($ingresos_en_3, $filas) = $this->filas_del_metodo($flujo['ingresos_por_caja_metodo'], self::METODO_EFECTIVO);
        list($ingresos_otros, $filas_otros) = $this->filas_del_metodo($flujo['ingresos_por_caja_metodo'], self::METODO_OTROS);

        $this->assertEqualsWithDelta(2100, $ingresos_en_3, self::DELTA);
        $this->assertSame(0, $filas_otros, 'Con Efectivo presente no hay fila id 0 en ingresos.');

        list($egresos_en_3, $filas_egresos) = $this->filas_del_metodo($flujo['egresos_por_caja_metodo'], self::METODO_EFECTIVO);
        list($egresos_otros, $filas_egresos_otros) = $this->filas_del_metodo($flujo['egresos_por_caja_metodo'], self::METODO_OTROS);

        $this->assertEqualsWithDelta(500, $egresos_en_3, self::DELTA);
        $this->assertSame(0, $filas_egresos_otros, 'Con Efectivo presente no hay fila id 0 en egresos.');
    }
}
