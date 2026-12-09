<?php

namespace Tests\Feature\Importaciones;

/**
 * Importaciones (d3), CA9 - en una cuenta que NO recupera IVA (Monotributista) el IVA del despacho suma al costo; las
 * percepciones de IVA y de Ganancias siguen siendo credito. El asiento de registro no lleva linea de IVA de
 * importacion.
 *
 * Rojo esperado ANTES de construir: la ruta `POST api/import-dispatches` no existe (404 en vez de 201).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Cuenta_que_no_recupera_iva_Test extends ImportacionesTestCase
{
    /**
     * CA9: escenario CA4 con un Monotributista: costo a repartir 4.642.000 (2.500.000 + IVA 2.142.000), por valor: A
     * $11.713.600 y B $2.928.400. El asiento de registro: transito D 4.642.000, percepcion de IVA D 600.000 y de
     * Ganancias D 600.000 / caja a imputar H 5.842.000, sin IVA de importacion.
     *
     * @group importaciones
     * @test
     */
    public function test_iva_al_costo()
    {
        $this->assert_esquema();
        $this->mover_reloj('2030-05-01');
        $this->activar_contabilidad();
        $this->escenario_importacion();
        $this->fijar_condicion_iva('MT');
        $this->mover_reloj('2030-06-01');

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $respuesta = $this->vista_previa($despacho['id']);

        $respuesta->assertStatus(200);

        $this->assert_fila($respuesta, $this->articulo_a, 8000000, 3713600, 11713600, 117136);
        $this->assert_fila($respuesta, $this->articulo_b, 2000000, 928400, 2928400, 58568);

        $this->assertEqualsWithDelta(4642000, (float) $respuesta->json('totals.allocated_cost'), self::DELTA, 'El IVA suma al costo a repartir.');
        $this->assertEqualsWithDelta(0, (float) $respuesta->json('credits.vat'), self::DELTA, 'El IVA ya no es credito.');
        $this->assertEqualsWithDelta(600000, (float) $respuesta->json('credits.vat_perception'), self::DELTA, 'La percepcion de IVA sigue siendo credito.');
        $this->assertEqualsWithDelta(600000, (float) $respuesta->json('credits.income_tax_perception'), self::DELTA, 'La percepcion de Ganancias sigue siendo credito.');

        $this->procesar();

        $asiento = $this->asiento_vigente_de('import_dispatches', $despacho['id']);

        $this->assert_lineas_por_nombre($asiento->id, [
            self::CUENTA_TRANSITO             => [4642000, 0],
            self::CUENTA_PERCEPCION_IVA       => [600000, 0],
            self::CUENTA_PERCEPCION_GANANCIAS => [600000, 0],
            self::CUENTA_CAJA_A_IMPUTAR       => [0, 5842000],
        ], 'Asiento de registro de un Monotributista');
    }
}
