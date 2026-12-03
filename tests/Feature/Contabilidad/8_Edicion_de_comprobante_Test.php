<?php

namespace Tests\Feature\Contabilidad;

/**
 * Contabilidad (b1) - editar un comprobante ya asentado (CA11): el asiento viejo se revierte y
 * aparece uno nuevo con la version siguiente.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Edicion_de_comprobante_Test extends ContabilidadTestCase
{
    /**
     * CA11: venta sin factura de 1 u x 1.000 (costo 600) editada a 2 u (2.000): tres asientos del
     * origen (v1 `reversed`, su `reversal` y v2 `active` con `version` 2) y saldos Deudores 2.000,
     * Ventas 2.000 y costo de ventas 1.200.
     *
     * @group contabilidad
     * @test
     */
    public function test_editar_venta_contraasiento_y_version_2()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo venta editada', 600);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1000);

        $this->procesar();

        $this->assertCount(1, $this->activos_de('sales', $venta->id), 'Precondicion: la venta tiene su asiento.');

        $this->editar_venta_de_una_linea($venta, $articulo, 2, 1000)->assertStatus(200);

        $this->procesar();

        $asientos = $this->asientos_de('sales', $venta->id);

        $this->assertCount(3, $asientos, 'Original, contraasiento y version nueva.');
        $this->assertEquals(['reversed', 'reversal', 'active'], $asientos->pluck('status')->all());
        $this->assertEquals(1, (int) $asientos[0]->version, 'El original es la version 1.');
        $this->assertEquals(2, (int) $asientos[2]->version, 'El nuevo es la version 2.');
        $this->assertEquals($asientos[0]->id, (int) $asientos[1]->reverses_entry_id, 'El contraasiento apunta al original.');
        $this->assertNotEquals($asientos[0]->hash, $asientos[2]->hash, 'Distinto contenido, distinto hash.');

        $this->assert_lineas($asientos[2]->id, [
            '1.1.03'    => [2000, 0],
            '4.1'       => [0, 2000],
            '5.1'       => [1200, 0],
            '1.1.06.01' => [0, 1200],
        ], 'Asiento version 2');

        $this->assertEqualsWithDelta(2000, $this->delta('1.1.03'), self::DELTA, 'Deudores');
        $this->assertEqualsWithDelta(-2000, $this->delta('4.1'), self::DELTA, 'Ventas');
        $this->assertEqualsWithDelta(1200, $this->delta('5.1'), self::DELTA, 'Costo de mercaderias vendidas');
    }

    /**
     * CA11 (control): guardar la venta sin cambiar nada de lo que se asienta no genera asientos nuevos.
     *
     * @group contabilidad
     * @test
     */
    public function test_guardar_sin_cambios_no_genera_version_nueva()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo venta sin cambios', 600);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1000);

        $this->procesar();

        $antes = $this->asientos_de('sales', $venta->id);

        $this->editar_venta_de_una_linea($venta, $articulo, 1, 1000)->assertStatus(200);

        $this->procesar();

        $despues = $this->asientos_de('sales', $venta->id);

        $this->assertCount(count($antes), $despues, 'Mismo contenido, mismo hash: no hay version nueva.');
        $this->assertEquals($antes[0]->id, $this->activos_de('sales', $venta->id)[0]->id);
    }
}
