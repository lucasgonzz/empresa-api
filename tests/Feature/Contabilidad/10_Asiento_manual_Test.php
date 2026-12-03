<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - asientos manuales (CA13): solo se guardan si balancean, con lineas validas y
 * cuentas imputables; los asientos automaticos no se editan ni se borran a mano.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Asiento_manual_Test extends ContabilidadTestCase
{
    /**
     * CA13: Caja 100 D / Capital 90 H es 422 con el mensaje exacto y no escribe filas.
     *
     * @group contabilidad
     * @test
     */
    public function test_no_balancea_422()
    {
        $this->activar_contabilidad();

        $antes = $this->foto_de_asientos();

        $respuesta = $this->alta_manual('2030-06-05', 'No balancea', [['1.1.01.01', 100, 0], ['3.1', 0, 90]]);

        $respuesta->assertStatus(422);
        $this->assertEquals('El asiento no balancea: debe 100,00 y haber 90,00', $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto_de_asientos(), 'El 422 no escribe filas.');
    }

    /**
     * CA13: 100/100 es 201, con `num` consecutivo e `is_manual` = 1.
     *
     * @group contabilidad
     * @test
     */
    public function test_balanceado_201()
    {
        $this->activar_contabilidad();

        $ultimo_num = (int) DB::table('journal_entries')->where('user_id', $this->usuario()->id)->max('num');

        $primero = $this->alta_manual('2030-06-05', 'Primer manual', [['1.1.01.01', 100, 0], ['3.1', 0, 100]]);

        $primero->assertStatus(201);

        $segundo = $this->alta_manual('2030-06-06', 'Segundo manual', [['1.1.01.01', 0, 40], ['3.1', 40, 0]]);

        $segundo->assertStatus(201);

        $fila_1 = DB::table('journal_entries')->where('id', $primero->json('model.id'))->first();
        $fila_2 = DB::table('journal_entries')->where('id', $segundo->json('model.id'))->first();

        $this->assertNotNull($fila_1, 'El alta guarda el asiento.');
        $this->assertEquals(1, (int) $fila_1->is_manual);
        $this->assertEquals('active', $fila_1->status);
        $this->assertEquals($ultimo_num + 1, (int) $fila_1->num, 'La numeracion es consecutiva.');
        $this->assertEquals($ultimo_num + 2, (int) $fila_2->num, 'La numeracion sigue consecutiva.');
        $this->assertEquals('2030-06-05', substr((string) $fila_1->date, 0, 10));

        $this->assert_lineas($fila_1->id, ['1.1.01.01' => [100, 0], '3.1' => [0, 100]], 'Primer manual');
        $this->assert_balancea($fila_1->id);

        /* La respuesta trae el asiento completo con sus lineas. */
        $this->assertCount(2, $primero->json('model.lines'), 'La respuesta trae las dos lineas.');
    }

    /**
     * CA13: una cuenta padre (1.1.01) devuelve 422 con el mensaje exacto.
     *
     * @group contabilidad
     * @test
     */
    public function test_cuenta_padre_422()
    {
        $this->activar_contabilidad();

        $antes = $this->foto_de_asientos();

        $respuesta = $this->alta_manual('2030-06-05', 'Cuenta padre', [['1.1.01', 100, 0], ['3.1', 0, 100]]);

        $respuesta->assertStatus(422);
        $this->assertEquals('La cuenta 1.1.01 Caja y bancos agrupa otras cuentas: elegí una subcuenta.', $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto_de_asientos(), 'El 422 no escribe filas.');
    }

    /**
     * CA13: una linea con debe Y haber, y un asiento de una sola linea, son 422.
     *
     * @group contabilidad
     * @test
     */
    public function test_linea_con_debe_y_haber_y_linea_sola_422()
    {
        $this->activar_contabilidad();

        $antes = $this->foto_de_asientos();

        $this->alta_manual('2030-06-05', 'Linea con debe y haber', [['1.1.01.01', 100, 50], ['3.1', 0, 50]])->assertStatus(422);

        $this->alta_manual('2030-06-05', 'Una sola linea', [['1.1.01.01', 100, 0]])->assertStatus(422);

        $this->assertEquals($antes, $this->foto_de_asientos(), 'Los 422 no escriben filas.');
    }

    /**
     * CA13: PUT y DELETE de un asiento automatico son 422 con el mensaje exacto y no cambian nada.
     *
     * @group contabilidad
     * @test
     */
    public function test_automatico_no_se_edita()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo asiento automatico', 600);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1000);

        $this->procesar();

        $automatico = $this->activos_de('sales', $venta->id)[0];

        $antes = $this->foto_de_asientos();

        $mensaje = 'Los asientos automáticos se corrigen desde el comprobante que los generó.';

        $edicion = $this->putJson('api/contabilidad/asientos/'.$automatico->id, [
            'date'        => '2030-06-02',
            'description' => 'Intento de edicion',
            'lines'       => [
                ['accounting_account_id' => $this->cuenta_id('1.1.01.01'), 'debit' => 10, 'credit' => 0],
                ['accounting_account_id' => $this->cuenta_id('3.1'), 'debit' => 0, 'credit' => 10],
            ],
        ]);

        $edicion->assertStatus(422);
        $this->assertEquals($mensaje, $edicion->json('message'));

        $borrado = $this->deleteJson('api/contabilidad/asientos/'.$automatico->id);

        $borrado->assertStatus(422);
        $this->assertEquals($mensaje, $borrado->json('message'));

        $this->assertEquals($antes, $this->foto_de_asientos(), 'Ni PUT ni DELETE tocan el asiento automatico.');
        $this->assertEquals('active', DB::table('journal_entries')->where('id', $automatico->id)->value('status'));
    }

    /**
     * CA13 (complemento): un manual si se edita y se borra mientras el periodo esta abierto.
     *
     * @group contabilidad
     * @test
     */
    public function test_manual_se_edita_y_se_borra()
    {
        $this->activar_contabilidad();

        $alta = $this->alta_manual('2030-06-05', 'Manual a editar', [['1.1.01.01', 100, 0], ['3.1', 0, 100]]);

        $alta->assertStatus(201);

        $id = (int) $alta->json('model.id');

        $edicion = $this->putJson('api/contabilidad/asientos/'.$id, [
            'date'        => '2030-06-06',
            'description' => 'Manual editado',
            'lines'       => [
                ['accounting_account_id' => $this->cuenta_id('1.1.01.01'), 'debit' => 70, 'credit' => 0],
                ['accounting_account_id' => $this->cuenta_id('3.1'), 'debit' => 0, 'credit' => 70],
            ],
        ]);

        $edicion->assertStatus(200);

        $this->assertEquals('Manual editado', DB::table('journal_entries')->where('id', $id)->value('description'));
        $this->assert_lineas($id, ['1.1.01.01' => [70, 0], '3.1' => [0, 70]], 'Manual editado');

        $this->deleteJson('api/contabilidad/asientos/'.$id)->assertStatus(200);

        $this->assertEquals(0, DB::table('journal_entries')->where('id', $id)->count(), 'El manual borrado desaparece.');
        $this->assertEquals(0, DB::table('journal_entry_lines')->where('journal_entry_id', $id)->count(), 'Y sus lineas tambien.');
    }
}
