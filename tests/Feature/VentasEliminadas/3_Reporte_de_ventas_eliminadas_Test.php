<?php

namespace Tests\Feature\VentasEliminadas;

use App\Http\Controllers\Helpers\sale\SaleDeletionReasonHelper;
use App\Models\Client;
use App\Models\SaleDeletionReason;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión ventas-eliminadas-y-devoluciones — CA3 de PLAN.md §6 (lado API).
 *
 * `GET api/reportes/ventas-eliminadas?desde&hasta` devuelve la cantidad y el total de las ventas
 * eliminadas en el período (por fecha de eliminación) y la lista con el motivo y quién la eliminó;
 * `GET api/reportes/ventas-eliminadas/{id}` abre una de ellas con sus artículos. Ambos piden el permiso
 * `sale.index`.
 *
 * Las mediciones son por DELTA contra la lectura previa del mismo rango: el fixture puede traer ventas
 * eliminadas de otras corridas.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group sales
 */
class Reporte_de_ventas_eliminadas_Test extends EmpresaTestCase
{
    use EscenariosDePlata;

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
     * Venta de mostrador cobrada en efectivo con un renglón del artículo del fixture.
     *
     * @param float $precio Precio unitario.
     * @param int $cantidad
     * @param bool $con_cliente Si va asociada al cliente de contado del fixture.
     * @return \App\Models\Sale
     */
    protected function venta($precio, $cantidad, $con_cliente = true)
    {
        $articulo = $this->articulo(TestingFerreteriaSeeder::ARTICULO_CENTINELA);

        $extra = ['items' => [[
            'is_article'   => true,
            'id'           => $articulo->id,
            'price_vender' => $precio,
            'amount'       => $cantidad,
        ]]];

        if ($con_cliente) {
            $cliente = Client::where('name', TestingFerreteriaSeeder::CLIENTE_CONTADO)->where('user_id', $this->dueno->id)->firstOrFail();
            $extra['client_id'] = $cliente->id;
        }

        return $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            $precio * $cantidad,
            $extra
        );
    }

    /**
     * Elimina la venta por la API real con el cuerpo dado.
     *
     * @param \App\Models\Sale $venta
     * @param array $cuerpo
     * @return void
     */
    protected function eliminar($venta, $cuerpo)
    {
        $antes = $this->max_id_movimiento_caja();

        $this->deleteJson('api/sale/'.$venta->id, array_merge(['exigir_motivo' => 1], $cuerpo))->assertStatus(200);

        $this->registrar_movimientos_caja_nuevos($antes);
    }

    /**
     * Pide el reporte del rango (Y-m-d) y devuelve la respuesta.
     *
     * @param string $desde
     * @param string $hasta
     * @return \Illuminate\Testing\TestResponse
     */
    protected function reporte($desde, $hasta)
    {
        return $this->getJson('api/reportes/ventas-eliminadas?desde='.$desde.'&hasta='.$hasta);
    }

    /**
     * Fila de la lista del reporte con ese id de venta, o null.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param int $venta_id
     * @return array|null
     */
    protected function fila($respuesta, $venta_id)
    {
        foreach ((array) $respuesta->json('ventas') as $fila) {
            if ((int) $fila['id'] === (int) $venta_id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * Usuario empleado del dueño, sin ningún permiso.
     *
     * @return \App\Models\User
     */
    protected function empleado_sin_permisos()
    {
        return User::create([
            'name'         => 'Empleado sin permisos '.uniqid(),
            'company_name' => 'Negocio reporte',
            'email'        => 'reporte-emp-'.uniqid().'@test.local',
            'password'     => Hash::make('x'),
            'owner_id'     => $this->dueno->id,
        ]);
    }

    /**
     * CA3: suma +2 a la cantidad y +5.500 al total de hoy; la venta eliminada hace 40 días no entra en
     * hoy pero sí en su propio rango.
     *
     * @test
     */
    public function cantidad_y_total_del_periodo_por_fecha_de_eliminacion()
    {
        SaleDeletionReasonHelper::sembrar_motivos_por_defecto($this->dueno->id);
        $motivo = SaleDeletionReason::where('user_id', $this->dueno->id)->where('name', 'Se canceló la venta')->firstOrFail();

        $hoy = Carbon::now()->format('Y-m-d');
        $hace_40_dias = Carbon::now()->subDays(40)->format('Y-m-d');

        $antes_hoy = $this->reporte($hoy, $hoy);
        $antes_hoy->assertStatus(200);

        $venta_a = $this->venta(1000, 2);
        $venta_b = $this->venta(3500, 1);
        $venta_c = $this->venta(1000, 1);

        $this->eliminar($venta_a, ['sale_deletion_reason_id' => $motivo->id]);
        $this->eliminar($venta_b, ['deletion_reason_text' => 'Cliente duplicado']);
        $this->eliminar($venta_c, ['deletion_reason_text' => 'Venta vieja']);

        // La venta C se eliminó "hace 40 días": se le mueve la fecha de eliminación.
        DB::table('sales')->where('id', $venta_c->id)->update(['deleted_at' => Carbon::now()->subDays(40)->format('Y-m-d H:i:s')]);

        $despues_hoy = $this->reporte($hoy, $hoy);
        $despues_hoy->assertStatus(200);

        $this->assertEquals(2, $despues_hoy->json('cantidad') - $antes_hoy->json('cantidad'), 'Hoy tienen que sumar exactamente las ventas A y B.');
        $this->assertEqualsWithDelta(5500, (float) $despues_hoy->json('total_pesos') - (float) $antes_hoy->json('total_pesos'), 0.01);

        $this->assertNull($this->fila($despues_hoy, $venta_c->id), 'La venta eliminada hace 40 días no entra en el reporte de hoy.');

        $fila_a = $this->fila($despues_hoy, $venta_a->id);
        $fila_b = $this->fila($despues_hoy, $venta_b->id);

        $this->assertNotNull($fila_a, 'Falta la venta A en el reporte.');
        $this->assertNotNull($fila_b, 'Falta la venta B en el reporte.');
        $this->assertEquals(2000, $fila_a['total']);
        $this->assertEquals(3500, $fila_b['total']);

        $antiguo = $this->reporte($hace_40_dias, $hace_40_dias);
        $antiguo->assertStatus(200);

        $fila_c = $this->fila($antiguo, $venta_c->id);

        $this->assertNotNull($fila_c, 'La venta C tiene que estar en el rango de hace 40 días.');
        $this->assertEquals(1000, $fila_c['total']);
        $this->assertNull($this->fila($antiguo, $venta_a->id));
    }

    /**
     * CA3: cada fila trae las fechas, el cliente, el total, el motivo y quién la eliminó.
     *
     * @test
     */
    public function la_lista_trae_motivo_y_quien()
    {
        SaleDeletionReasonHelper::sembrar_motivos_por_defecto($this->dueno->id);
        $motivo = SaleDeletionReason::where('user_id', $this->dueno->id)->where('name', 'Se canceló la venta')->firstOrFail();

        $venta_a = $this->venta(1000, 2);
        $venta_b = $this->venta(3500, 1, false);

        $this->eliminar($venta_a, ['sale_deletion_reason_id' => $motivo->id]);
        $this->eliminar($venta_b, ['deletion_reason_text' => 'Cliente duplicado']);

        $hoy = Carbon::now()->format('Y-m-d');
        $respuesta = $this->reporte($hoy, $hoy);
        $respuesta->assertStatus(200);

        $fila_a = $this->fila($respuesta, $venta_a->id);
        $fila_b = $this->fila($respuesta, $venta_b->id);

        $this->assertNotNull($fila_a);
        $this->assertNotNull($fila_b);

        $this->assertSame('Se canceló la venta', $fila_a['motivo']);
        $this->assertSame('Cliente duplicado', $fila_b['motivo']);
        $this->assertSame($this->dueno->name, $fila_a['eliminada_por']);
        $this->assertSame(TestingFerreteriaSeeder::CLIENTE_CONTADO, $fila_a['cliente']);
        $this->assertNull($fila_b['cliente'], 'Una venta sin cliente viene con cliente null.');
        $this->assertEquals($venta_a->num, $fila_a['num']);
        $this->assertNotEmpty($fila_a['fecha_venta']);
        $this->assertStringStartsWith($hoy, $fila_a['fecha_eliminacion']);
        $this->assertEquals(1, $fila_a['moneda_id']);
    }

    /**
     * CA3: abrir una venta eliminada devuelve la venta con sus artículos y su `deleted_at`.
     *
     * @test
     */
    public function abrir_una_eliminada_trae_sus_articulos()
    {
        $venta = $this->venta(1000, 2);

        $this->eliminar($venta, ['deletion_reason_text' => 'Prueba']);

        $respuesta = $this->getJson('api/reportes/ventas-eliminadas/'.$venta->id);

        $respuesta->assertStatus(200);
        $this->assertEquals($venta->id, $respuesta->json('model.id'));
        $this->assertNotNull($respuesta->json('model.deleted_at'), 'La venta abierta tiene que traer su deleted_at.');
        $this->assertCount(1, $respuesta->json('model.articles'));
        $this->assertEquals(2, $respuesta->json('model.articles.0.pivot.amount'));
    }

    /**
     * CA3: una venta viva da 404 y un empleado sin `sale.index` recibe 403 en los dos endpoints.
     *
     * @test
     */
    public function venta_viva_404_y_sin_permiso_403()
    {
        $viva = $this->venta(1000, 1);
        $eliminada = $this->venta(1000, 1);
        $this->eliminar($eliminada, ['deletion_reason_text' => 'Prueba']);

        $this->getJson('api/reportes/ventas-eliminadas/'.$viva->id)->assertStatus(404);

        $this->actingAs($this->empleado_sin_permisos(), 'web');

        $hoy = Carbon::now()->format('Y-m-d');

        $lista = $this->reporte($hoy, $hoy);
        $lista->assertStatus(403);
        $this->assertSame('No tenés permiso para ver las ventas.', $lista->json('message'));

        $this->getJson('api/reportes/ventas-eliminadas/'.$eliminada->id)->assertStatus(403);
    }

    /**
     * CA3: un rango invertido o una fecha que no es fecha se rechazan con 422.
     *
     * @test
     */
    public function rango_invalido_422()
    {
        $this->reporte('2026-12-10', '2026-12-01')->assertStatus(422);
        $this->reporte('no-es-una-fecha', '2026-12-01')->assertStatus(422);
        $this->getJson('api/reportes/ventas-eliminadas')->assertStatus(422);
    }
}
