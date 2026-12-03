<?php

namespace Tests\Feature\Contabilidad;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - regeneracion idempotente (CA15): procesar y conciliar dos veces deja los mismos
 * asientos con los mismos hashes, y la conciliacion recupera lo que se escribio sin pasar por los
 * observers (por ejemplo una importacion).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Regeneracion_idempotente_Test extends ContabilidadTestCase
{
    /**
     * Foto de los asientos del dueño: `[id => hash]` de todos, en orden de id.
     *
     * @return array
     */
    protected function foto_de_hashes()
    {
        return DB::table('journal_entries')
            ->where('user_id', $this->usuario()->id)
            ->orderBy('id')
            ->pluck('hash', 'id')
            ->all();
    }

    /**
     * Escenario chico: venta con factura, compra con factura y gasto.
     *
     * @return void
     */
    protected function armar_escenario_chico()
    {
        $this->activar_contabilidad();

        $mostrador = $this->crear_caja_abierta('Mostrador');

        $articulo = $this->articulo_con_costo('zz Articulo regeneracion', 600);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1210);
        $this->facturar_venta($venta, 210);

        $proveedor = $this->crear_proveedor_cc('zz Proveedor regeneracion');
        $this->compra_con_factura($proveedor, 10000, 2100, 300, 250, '2030-06-01');

        $this->crear_gasto_en_efectivo($this->crear_concepto_de_gasto('Luz'), 1210, 210, $mostrador);
    }

    /**
     * CA15: `contabilidad:procesar` 2 veces y `contabilidad:conciliar --desde=2030-06-01` 2 veces dan la
     * misma cantidad de asientos y los mismos hashes.
     *
     * @group contabilidad
     * @test
     */
    public function test_procesar_y_conciliar_dos_veces_no_duplica()
    {
        $this->armar_escenario_chico();

        $this->procesar();

        $primera = $this->foto_de_hashes();

        $this->assertGreaterThan(1, count($primera), 'Precondicion: el escenario genero asientos (ademas de los saldos iniciales).');

        $this->procesar();

        $this->assertEquals($primera, $this->foto_de_hashes(), 'Procesar de nuevo no cambia nada.');

        $this->conciliar('2030-06-01');

        $this->assertEquals($primera, $this->foto_de_hashes(), 'Conciliar la primera vez no duplica ni cambia hashes.');

        $this->conciliar('2030-06-01');

        $this->assertEquals($primera, $this->foto_de_hashes(), 'Conciliar la segunda vez tampoco.');

        $this->assertEquals(
            0,
            DB::table('journal_entries')->where('user_id', $this->usuario()->id)->whereIn('status', ['reversed', 'reversal'])->count(),
            'Regenerar lo que no cambio no produce contraasientos.'
        );
    }

    /**
     * CA15: un gasto insertado con `DB::table` (sin observer) no aparece al procesar, aparece despues
     * de la primera conciliacion y no se duplica en la segunda.
     *
     * @group contabilidad
     * @test
     */
    public function test_conciliar_recupera_escritura_sin_observer()
    {
        $this->activar_contabilidad();

        $mostrador = $this->crear_caja_abierta('Mostrador');

        $concepto = $this->crear_concepto_de_gasto('Luz');

        $ahora = Carbon::now()->format('Y-m-d H:i:s');

        $gasto_id = DB::table('expenses')->insertGetId([
            'num'                => (int) DB::table('expenses')->where('user_id', $this->usuario()->id)->max('num') + 1,
            'expense_concept_id' => $concepto->id,
            'amount'             => 1210,
            'importe_iva'        => 210,
            'moneda_id'          => 1,
            'observations'       => 'Gasto importado sin observer',
            'caja_id'            => 0,
            'user_id'            => $this->usuario()->id,
            'created_at'         => $ahora,
            'updated_at'         => $ahora,
        ]);

        DB::table('expense_current_acount_payment_method')->insert([
            'expense_id'                       => $gasto_id,
            'current_acount_payment_method_id' => $this->metodo_de_pago('Efectivo')->id,
            'amount'                           => 1210,
            'caja_id'                          => $mostrador->id,
            'moneda_id'                        => 1,
        ]);

        $this->procesar();

        $this->assertCount(0, $this->asientos_de('expenses', $gasto_id), 'Sin observer ni conciliacion, el gasto no genera asiento.');

        $this->conciliar('2030-06-01');

        $this->assertCount(1, $this->activos_de('expenses', $gasto_id), 'La conciliacion recupera el gasto.');

        $this->assertEqualsWithDelta(1000, $this->delta_por_nombre('Luz'), self::DELTA, 'Subcuenta del concepto');
        $this->assertEqualsWithDelta(210, $this->delta('1.1.05.01'), self::DELTA, 'IVA credito fiscal');
        $this->assertEqualsWithDelta(-1210, $this->delta_por_nombre('Mostrador'), self::DELTA, 'Caja');

        $this->conciliar('2030-06-01');

        $this->assertCount(1, $this->asientos_de('expenses', $gasto_id), 'Conciliar otra vez no lo duplica.');
    }

    /**
     * CA15 (borrado sin observer): un gasto borrado con `DB::table` deja su asiento activo hasta la
     * conciliacion, que lo contraasienta.
     *
     * @group contabilidad
     * @test
     */
    public function test_conciliar_contraasienta_un_documento_borrado_sin_observer()
    {
        $this->activar_contabilidad();

        $mostrador = $this->crear_caja_abierta('Mostrador');

        $gasto = $this->crear_gasto_en_efectivo($this->crear_concepto_de_gasto('Luz'), 1210, 210, $mostrador);

        $this->procesar();

        $this->assertCount(1, $this->activos_de('expenses', $gasto->id), 'Precondicion: el gasto tiene su asiento.');

        DB::table('expense_current_acount_payment_method')->where('expense_id', $gasto->id)->delete();
        DB::table('expenses')->where('id', $gasto->id)->delete();

        $this->conciliar('2030-06-01');

        $this->assertCount(0, $this->activos_de('expenses', $gasto->id), 'No queda asiento activo de un documento que ya no existe.');
        $this->assertEquals(['reversed', 'reversal'], $this->asientos_de('expenses', $gasto->id)->pluck('status')->all());
        $this->assertEqualsWithDelta(0, $this->delta_por_nombre('Luz'), self::DELTA, 'Subcuenta del concepto vuelve a 0');
    }
}
