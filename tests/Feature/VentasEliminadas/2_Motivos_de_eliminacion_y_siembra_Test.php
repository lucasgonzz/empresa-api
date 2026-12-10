<?php

namespace Tests\Feature\VentasEliminadas;

use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Http\Controllers\Helpers\sale\SaleDeletionReasonHelper;
use App\Models\SaleDeletionReason;
use App\Models\User;
use Database\Seeders\SaleDeletionReasonSeeder;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión ventas-eliminadas-y-devoluciones — CA2, CA7 y CA9 de PLAN.md §6 (lado API).
 *
 * - CA2: los motivos de eliminación se administran por negocio (`api/sale-deletion-reason`): crear uno
 *   nuevo lo normaliza y no duplica, el nombre vacío se rechaza y borrarlo lo saca de la lista pero la
 *   venta que lo usó lo sigue mostrando en el reporte.
 * - CA7: los tres motivos por defecto se siembran sólo a dueños (`owner_id` null), de forma idempotente
 *   (seeder standalone para las bases existentes y observer para los dueños nuevos).
 * - CA9: las dos tablas nuevas quedan clasificadas para el reset de datos de negocio.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group sales
 */
class Motivos_de_eliminacion_y_siembra_Test extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** Los tres motivos que arrancan cargados en cada negocio. */
    const MOTIVOS_POR_DEFECTO = ['Se canceló la venta', 'Se cargó mal', 'El cliente se arrepintió'];

    /** @var User Dueño del fixture (usuario autenticado de los tests). */
    protected $dueno;

    /**
     * Carga el dueño del fixture.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
    }

    /**
     * Libera lo que creó el trait de escenarios antes del rollback de la transacción.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        parent::tearDown();
    }

    /**
     * Crea un usuario dueño nuevo (sin owner_id), sin sembrarle nada a mano.
     *
     * @return \App\Models\User
     */
    protected function dueno_nuevo()
    {
        return User::create([
            'name'         => 'Dueño siembra '.uniqid(),
            'company_name' => 'Negocio siembra',
            'email'        => 'siembra-'.uniqid().'@test.local',
            'password'     => Hash::make('x'),
        ]);
    }

    /**
     * Crea un empleado (owner_id del dueño dado).
     *
     * @param int $dueno_id
     * @return \App\Models\User
     */
    protected function empleado_de($dueno_id)
    {
        return User::create([
            'name'         => 'Empleado siembra '.uniqid(),
            'company_name' => 'Negocio siembra',
            'email'        => 'siembra-emp-'.uniqid().'@test.local',
            'password'     => Hash::make('x'),
            'owner_id'     => $dueno_id,
        ]);
    }

    /**
     * Nombres de los motivos vivos de un usuario.
     *
     * @param int $user_id
     * @return array
     */
    protected function nombres_vivos($user_id)
    {
        return SaleDeletionReason::where('user_id', $user_id)->orderBy('id')->pluck('name')->all();
    }

    // ---------------------------------------------------------------------------------------------
    // CA2 — administrar motivos
    // ---------------------------------------------------------------------------------------------

    /**
     * CA2: crear un motivo recorta el nombre, repetirlo (sin importar mayúsculas) devuelve el mismo y la
     * lista del negocio trae los tres por defecto más el nuevo.
     *
     * @test
     */
    public function crear_motivo_normaliza_y_no_duplica()
    {
        SaleDeletionReasonHelper::sembrar_motivos_por_defecto($this->dueno->id);

        $primero = $this->postJson('api/sale-deletion-reason', ['name' => ' Error de precio ']);

        $primero->assertStatus(201);
        $this->assertSame('Error de precio', $primero->json('model.name'));

        $repetido = $this->postJson('api/sale-deletion-reason', ['name' => 'error de precio']);

        $repetido->assertStatus(200);
        $this->assertEquals($primero->json('model.id'), $repetido->json('model.id'), 'Repetir el nombre no debe crear otro motivo.');

        $lista = $this->getJson('api/sale-deletion-reason');

        $lista->assertStatus(200);

        $nombres = array_column($lista->json('models'), 'name');

        $this->assertCount(4, $nombres, 'Tienen que estar los 3 por defecto y el nuevo, sin duplicados.');
        $this->assertContains('Error de precio', $nombres);

        foreach (self::MOTIVOS_POR_DEFECTO as $por_defecto) {
            $this->assertContains($por_defecto, $nombres);
        }
    }

    /**
     * CA2: un nombre vacío o de sólo espacios se rechaza con el mensaje de siempre.
     *
     * @test
     */
    public function nombre_vacio_422()
    {
        $respuesta = $this->postJson('api/sale-deletion-reason', ['name' => '   ']);

        $respuesta->assertStatus(422);
        $this->assertSame('Escribí el nombre del motivo.', $respuesta->json('message'));
    }

    /**
     * CA2: borrar un motivo lo saca de la lista, pero la venta eliminada con él lo sigue mostrando.
     *
     * @test
     */
    public function borrar_motivo_lo_saca_de_la_lista_pero_no_del_reporte()
    {
        $creado = $this->postJson('api/sale-deletion-reason', ['name' => 'Error de precio']);
        $creado->assertStatus(201);
        $motivo_id = $creado->json('model.id');

        $articulo = $this->articulo(TestingFerreteriaSeeder::ARTICULO_CENTINELA);

        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000,
            ['items' => [['is_article' => true, 'id' => $articulo->id, 'price_vender' => 1000, 'amount' => 1]]]
        );

        $this->deleteJson('api/sale/'.$venta->id, [
            'exigir_motivo'           => 1,
            'sale_deletion_reason_id' => $motivo_id,
        ])->assertStatus(200);

        $this->deleteJson('api/sale-deletion-reason/'.$motivo_id)->assertStatus(200);

        $ids_en_la_lista = array_column($this->getJson('api/sale-deletion-reason')->json('models'), 'id');
        $this->assertNotContains($motivo_id, $ids_en_la_lista, 'El motivo borrado sigue en la lista.');

        $hoy = Carbon::now()->format('Y-m-d');
        $reporte = $this->getJson('api/reportes/ventas-eliminadas?desde='.$hoy.'&hasta='.$hoy);

        $reporte->assertStatus(200);

        $fila = null;
        foreach ($reporte->json('ventas') as $candidata) {
            if ((int) $candidata['id'] === (int) $venta->id) {
                $fila = $candidata;
            }
        }

        $this->assertNotNull($fila, 'La venta eliminada no aparece en el reporte.');
        $this->assertSame('Error de precio', $fila['motivo'], 'El motivo borrado tiene que seguir nombrando a la venta.');
    }

    // ---------------------------------------------------------------------------------------------
    // CA7 — siembra sólo a dueños, idempotente
    // ---------------------------------------------------------------------------------------------

    /**
     * CA7: el seeder corrido dos veces deja a un dueño con exactamente los 3 motivos y a un empleado con 0.
     *
     * @test
     */
    public function seeder_solo_duenos_e_idempotente()
    {
        $dueno = $this->dueno_nuevo();
        $empleado = $this->empleado_de($dueno->id);

        (new SaleDeletionReasonSeeder())->run();
        (new SaleDeletionReasonSeeder())->run();

        $this->assertEqualsCanonicalizing(self::MOTIVOS_POR_DEFECTO, $this->nombres_vivos($dueno->id));
        $this->assertSame(0, SaleDeletionReason::withTrashed()->where('user_id', $empleado->id)->count(), 'Un empleado no tiene motivos propios.');
    }

    /**
     * CA7: si el dueño borró un motivo por defecto, volver a correr el seeder no lo resucita.
     *
     * @test
     */
    public function seeder_no_resucita_un_motivo_borrado()
    {
        $dueno = $this->dueno_nuevo();

        (new SaleDeletionReasonSeeder())->run();

        SaleDeletionReason::where('user_id', $dueno->id)->where('name', 'Se cargó mal')->firstOrFail()->delete();

        (new SaleDeletionReasonSeeder())->run();

        $this->assertCount(2, $this->nombres_vivos($dueno->id), 'El motivo que el dueño borró volvió a la lista.');
        $this->assertNotContains('Se cargó mal', $this->nombres_vivos($dueno->id));
        $this->assertSame(3, SaleDeletionReason::withTrashed()->where('user_id', $dueno->id)->count(), 'No debe duplicar el borrado.');
    }

    /**
     * CA7: crear un dueño lo deja con los 3 motivos (observer de User); crear un empleado no le crea ninguno.
     *
     * @test
     */
    public function observer_siembra_al_dueno_nuevo_y_no_al_empleado()
    {
        $dueno = $this->dueno_nuevo();

        $this->assertEqualsCanonicalizing(self::MOTIVOS_POR_DEFECTO, $this->nombres_vivos($dueno->id), 'El dueño nuevo tiene que nacer con los tres motivos.');

        $empleado = $this->empleado_de($dueno->id);

        $this->assertSame(0, SaleDeletionReason::withTrashed()->where('user_id', $empleado->id)->count(), 'El empleado no debe recibir motivos.');
    }

    /**
     * CA7: el seeder itera sólo dueños y por tandas (regla de seeders del proyecto), mirando su código.
     *
     * @test
     */
    public function seeder_itera_owners_con_chunkById()
    {
        $ruta = database_path('seeders/SaleDeletionReasonSeeder.php');

        $this->assertFileExists($ruta, 'Falta el seeder standalone para las bases existentes.');

        $codigo = file_get_contents($ruta);

        $this->assertStringContainsString("whereNull('owner_id')", $codigo, 'El seeder tiene que iterar sólo dueños.');
        $this->assertStringContainsString('chunkById(200', $codigo, 'El seeder tiene que iterar por tandas de 200.');
        $this->assertStringNotContainsString('User::all()', $codigo);
    }

    // ---------------------------------------------------------------------------------------------
    // CA9 — tablas nuevas clasificadas para el reset
    // ---------------------------------------------------------------------------------------------

    /**
     * CA9: el historial de bajas se vacía en el reset y los motivos se conservan como configuración.
     *
     * @test
     */
    public function tablas_nuevas_clasificadas_para_el_reset()
    {
        $this->assertContains('sale_deletion_records', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR);
        $this->assertContains('sale_deletion_reasons', CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION);

        $sin_clasificar = CatalogoDeTablasDelResetHelper::tablas_sin_clasificar();

        $this->assertNotContains('sale_deletion_records', $sin_clasificar);
        $this->assertNotContains('sale_deletion_reasons', $sin_clasificar);
    }
}
