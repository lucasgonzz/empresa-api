<?php

namespace Tests\Feature\Importaciones;

/**
 * Importaciones (d3), CA4 - el IVA y las percepciones de aduana son credito fiscal, NO costo (cuenta Responsable
 * Inscripto): solo el neto de cada gasto se reparte al costo de los insumos.
 *
 * Rojo esperado ANTES de construir: la ruta `POST api/import-dispatches` no existe (404 en vez de 201).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Gastos_y_creditos_fiscales_Test extends ImportacionesTestCase
{
    /**
     * CA4: flete 1.000.000; derechos 1.000.000 (IVA 2.100.000, percepcion de IVA 600.000 y de Ganancias 600.000); tasa
     * de estadistica 300.000; despachante 200.000 (IVA 42.000). Costo a repartir 2.500.000 por valor: A $10.000.000
     * (100.000 c/u) y B $2.500.000 (50.000 c/u). Creditos informados: IVA 2.142.000, percepcion de IVA 600.000 y de
     * Ganancias 600.000 (ninguno entra al costo).
     *
     * @group importaciones
     * @test
     */
    public function test_iva_y_percepciones_no_van_al_costo()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $respuesta = $this->vista_previa($despacho['id']);

        $respuesta->assertStatus(200);

        $this->assert_fila($respuesta, $this->articulo_a, 8000000, 2000000, 10000000, 100000);
        $this->assert_fila($respuesta, $this->articulo_b, 2000000, 500000, 2500000, 50000);

        $this->assertEqualsWithDelta(2500000, (float) $respuesta->json('totals.allocated_cost'), self::DELTA, 'Solo el neto de los gastos es costo.');
        $this->assertEqualsWithDelta(12500000, (float) $respuesta->json('totals.total_cost'), self::DELTA);

        $this->assertEqualsWithDelta(2142000, (float) $respuesta->json('credits.vat'), self::DELTA, 'IVA de los derechos (2.100.000) y del despachante (42.000).');
        $this->assertEqualsWithDelta(600000, (float) $respuesta->json('credits.vat_perception'), self::DELTA, 'Percepcion de IVA.');
        $this->assertEqualsWithDelta(600000, (float) $respuesta->json('credits.income_tax_perception'), self::DELTA, 'Percepcion de Ganancias.');
        $this->assertEqualsWithDelta(0, (float) $respuesta->json('credits.iibb_perception'), self::DELTA, 'Sin percepcion de IIBB.');
    }
}
