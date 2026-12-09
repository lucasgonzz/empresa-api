<?php

namespace Tests\Feature\Importaciones;

/**
 * Importaciones (d3), CA8 - el IVA y las percepciones de importacion suman a la posicion de IVA pero NO ensucian el
 * libro de IVA compras (que compara el mayor de IVA credito fiscal contra el libro por documento), y un dueño sin
 * importaciones no gana cuentas nuevas al pedir la posicion.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Posicion_iva_y_libro_Test extends ImportacionesTestCase
{
    /**
     * Fila de un mes de la posicion de IVA.
     *
     * @param string $mes  'AAAA-MM'
     * @return array
     */
    protected function posicion_de($mes)
    {
        $respuesta = $this->getJson('api/contabilidad/posicion-iva?mes='.$mes);

        $respuesta->assertStatus(200);

        foreach ($respuesta->json('models') as $fila) {

            if ($fila['mes'] === $mes) {
                return $fila;
            }
        }

        $this->fail('La posicion de IVA no trae el mes '.$mes.'.');
    }

    /**
     * CA8: en la posicion de mayo 2030 el credito fiscal suma 2.142.000 y las percepciones 600.000 del despacho (se
     * miden por diferencia contra la posicion de antes del despacho).
     *
     * @group importaciones
     * @test
     */
    public function test_posicion_incluye_iva_de_importacion()
    {
        $this->assert_esquema();
        $this->escenario_contable_de_importacion();

        $antes = $this->posicion_de('2030-05');

        $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $this->procesar();

        $despues = $this->posicion_de('2030-05');

        $this->assertEqualsWithDelta(2142000, (float) $despues['credito_fiscal'] - (float) $antes['credito_fiscal'], self::DELTA, 'El IVA de importacion suma al credito fiscal.');
        $this->assertEqualsWithDelta(600000, (float) $despues['percepciones'] - (float) $antes['percepciones'], self::DELTA, 'La percepcion de IVA de aduana suma a las percepciones.');
    }

    /**
     * CA8: con un despacho y una compra comun (neto 10.000, IVA 2.100) en mayo, el cuadre del libro IVA compras sigue
     * en `cuadra = true` y el libro solo trae el IVA de la compra comun (el despacho tiene sus propios roles).
     *
     * @group importaciones
     * @test
     */
    public function test_libro_compras_sigue_cuadrando()
    {
        $this->assert_esquema();
        $this->escenario_contable_de_importacion();

        $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $local = $this->proveedor_con_cuit('Proveedor local del libro', '30712345671', 'Responsable inscripto');

        $this->mover_reloj('2030-05-15');

        $this->compra_con_alicuotas($local, 'A 0003-00001234', [['21', 10000, 2100]], 0, 0, '2030-05-15');

        $this->procesar();

        $respuesta = $this->getJson('api/contabilidad/libro-iva/compras?mes=2030-05');

        $respuesta->assertStatus(200);

        $this->assertTrue((bool) $respuesta->json('cuadra'), 'El libro de compras cuadra con el mayor de IVA credito fiscal.');
        $this->assertEqualsWithDelta(0, (float) $respuesta->json('diferencia'), self::DELTA, 'Sin diferencia entre libro y mayor.');
        $this->assertEqualsWithDelta(2100, (float) $respuesta->json('iva_libro'), self::DELTA, 'El libro solo tiene el IVA de la compra comun.');
        $this->assertEqualsWithDelta(2100, (float) $respuesta->json('iva_mayor'), self::DELTA, 'Y el mayor de vat_input tambien: el IVA del despacho va a su propia cuenta.');
    }

    /**
     * CA8: un dueño con contabilidad y SIN importaciones que pide la posicion de IVA no gana ninguna cuenta nueva (la
     * cantidad de `accounting_accounts` es igual antes y despues) y no existe ninguna cuenta de importacion.
     *
     * @group importaciones
     * @test
     */
    public function test_sin_importaciones_no_crea_cuentas()
    {
        $this->mover_reloj('2030-05-01');
        $this->activar_contabilidad();
        $this->mover_reloj('2030-06-01');

        $this->quitar_extension_importaciones();

        $antes = $this->cantidad_de_cuentas();

        $this->getJson('api/contabilidad/posicion-iva?mes=2030-05')->assertStatus(200);

        $this->assertSame($antes, $this->cantidad_de_cuentas(), 'Pedir la posicion no crea cuentas.');
        $this->assertSame(0, $this->cantidad_de_cuentas_de_importacion(), 'Sin importaciones no hay cuentas de importacion.');

        $this->dar_extension_importaciones();

        $this->getJson('api/contabilidad/posicion-iva?mes=2030-05')->assertStatus(200);

        $this->assertSame($antes, $this->cantidad_de_cuentas(), 'Con la extension pero sin despachos tampoco se crean cuentas al pedir la posicion.');
        $this->assertSame(0, $this->cantidad_de_cuentas_de_importacion());
    }
}
