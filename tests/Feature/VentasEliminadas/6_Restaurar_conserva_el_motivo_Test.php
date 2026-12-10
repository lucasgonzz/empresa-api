<?php

namespace Tests\Feature\VentasEliminadas;

use App\Http\Controllers\Helpers\sale\SaleDeletionReasonHelper;
use App\Models\SaleDeletionReason;
use App\Models\SaleDeletionRecord;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión ventas-eliminadas-y-devoluciones — CA8 de PLAN.md §6 (lado API).
 *
 * Restaurar una venta desde la papelera deja la venta viva y sin los datos de la baja (columnas en null),
 * pero el motivo y quién la eliminó quedan en el historial (`sale_deletion_records`), marcado con cuándo y
 * quién la restauró. Una segunda eliminación suma otro record.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group sales
 */
class Restaurar_conserva_el_motivo_Test extends EmpresaTestCase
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
     * @return \App\Models\Sale
     */
    protected function venta_cobrada()
    {
        $articulo = $this->articulo(TestingFerreteriaSeeder::ARTICULO_CENTINELA);

        return $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            1000,
            ['items' => [['is_article' => true, 'id' => $articulo->id, 'price_vender' => 1000, 'amount' => 1]]]
        );
    }

    /**
     * Elimina la venta con el cuerpo dado registrando los movimientos de caja nuevos para el cleanup.
     *
     * @param int $venta_id
     * @param array $cuerpo
     * @return void
     */
    protected function eliminar($venta_id, $cuerpo)
    {
        $antes = $this->max_id_movimiento_caja();

        $this->deleteJson('api/sale/'.$venta_id, array_merge(['exigir_motivo' => 1], $cuerpo))->assertStatus(200);

        $this->registrar_movimientos_caja_nuevos($antes);
    }

    /**
     * Restaura la venta de la papelera registrando los movimientos de caja nuevos para el cleanup.
     *
     * @param int $venta_id
     * @return void
     */
    protected function restaurar($venta_id)
    {
        $antes = $this->max_id_movimiento_caja();

        $this->putJson('api/papelera/restaurar/sale/'.$venta_id)->assertStatus(200);

        $this->registrar_movimientos_caja_nuevos($antes);
    }

    /**
     * CA8: eliminar con «Se cargó mal» y restaurar deja la venta viva y sin motivo, y el record conserva el
     * motivo con quién y cuándo la restauró; la venta abierta trae el historial.
     *
     * @test
     */
    public function restaurar_deja_el_motivo_en_el_historial()
    {
        SaleDeletionReasonHelper::sembrar_motivos_por_defecto($this->dueno->id);
        $motivo = SaleDeletionReason::where('user_id', $this->dueno->id)->where('name', 'Se cargó mal')->firstOrFail();

        $venta = $this->venta_cobrada();

        $this->eliminar($venta->id, ['sale_deletion_reason_id' => $motivo->id]);
        $this->restaurar($venta->id);

        $fila = DB::table('sales')->where('id', $venta->id)->first();

        $this->assertNull($fila->deleted_at, 'La venta no volvió a estar viva.');
        $this->assertNull($fila->sale_deletion_reason_id, 'Al restaurar se limpia el motivo de la venta.');
        $this->assertNull($fila->deletion_reason_text);
        $this->assertNull($fila->deleted_by_user_id);

        $record = SaleDeletionRecord::where('sale_id', $venta->id)->first();

        $this->assertNotNull($record, 'El historial de la baja tiene que sobrevivir a la restauración.');
        $this->assertSame('Se cargó mal', $record->motivo);
        $this->assertNotNull($record->restored_at);
        $this->assertEquals($this->dueno->id, $record->restored_by_user_id);
        $this->assertSame($this->dueno->name, $record->restored_by_name);

        $abierta = $this->getJson('api/sale/'.$venta->id);

        $abierta->assertStatus(200);
        $this->assertCount(1, $abierta->json('model.sale_deletion_records'), 'La venta abierta trae su historial de bajas.');
        $this->assertSame('Se cargó mal', $abierta->json('model.sale_deletion_records.0.motivo'));
    }

    /**
     * CA8: eliminar, restaurar y volver a eliminar deja dos records, cada uno con su motivo.
     *
     * @test
     */
    public function eliminar_dos_veces_deja_dos_records()
    {
        SaleDeletionReasonHelper::sembrar_motivos_por_defecto($this->dueno->id);
        $motivo = SaleDeletionReason::where('user_id', $this->dueno->id)->where('name', 'Se cargó mal')->firstOrFail();

        $venta = $this->venta_cobrada();

        $this->eliminar($venta->id, ['sale_deletion_reason_id' => $motivo->id]);
        $this->restaurar($venta->id);
        $this->eliminar($venta->id, ['deletion_reason_text' => 'Otra vez']);

        $records = SaleDeletionRecord::where('sale_id', $venta->id)->orderBy('id')->get();

        $this->assertCount(2, $records, 'Cada baja suma su propio record.');
        $this->assertSame('Se cargó mal', $records[0]->motivo);
        $this->assertNotNull($records[0]->restored_at);
        $this->assertSame('Otra vez', $records[1]->motivo);
        $this->assertNull($records[1]->restored_at);

        $fila = DB::table('sales')->where('id', $venta->id)->first();

        $this->assertNotNull($fila->deleted_at);
        $this->assertSame('Otra vez', $fila->deletion_reason_text);
    }
}
