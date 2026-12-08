<?php

namespace Tests\Feature\Importaciones;

use Illuminate\Support\Facades\DB;

/**
 * Importaciones (d3), ronda 3 - el redondeo del total de la compra a 2 decimales en dolares deja hasta medio centavo
 * por el tipo de cambio de diferencia contra la suma de los renglones: se absorbe SIEMPRE, en el renglon de mayor FOB en
 * pesos, y Mercaderia en transito queda exactamente en cero.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_3_Test extends ImportacionesTestCase
{
    /**
     * Crea el despacho, lo liquida, procesa y verifica el transito en cero y el total liquidado contra la compra.
     *
     * @param array $items  Renglones.
     * @param float $tipo_de_cambio
     * @return int  Id del despacho.
     */
    protected function liquidar_y_medir_el_transito($items, $tipo_de_cambio)
    {
        $despacho = $this->crear_despacho(['items' => $items, 'exchange_rate' => $tipo_de_cambio]);

        $compra = $this->compra_del_despacho($despacho['id']);

        $this->liquidar($despacho['id'])->assertStatus(200);

        $this->procesar();

        $liquidacion = DB::table('import_dispatch_settlements')->where('import_dispatch_id', $despacho['id'])->first();

        $this->assertEqualsWithDelta(round((float) $compra->total * $tipo_de_cambio, 2), (float) $liquidacion->total_cost, 0.0001, 'La liquidacion sale de la misma base que la compra.');
        $this->assertEqualsWithDelta(0, $this->delta_por_nombre(self::CUENTA_TRANSITO), 0.0001, 'El transito queda exactamente en cero.');

        return $despacho['id'];
    }

    /**
     * 2,5 kg x 1,25 u$s a TC 1.000: la compra redondea a 3,13 u$s (3.130) y los renglones suman 3.125: el transito queda
     * en 0 igual.
     *
     * @group importaciones
     * @test
     */
    public function test_cinco_pesos_de_redondeo_no_quedan_en_transito()
    {
        $this->assert_esquema();
        $this->escenario_contable_de_importacion();

        $this->liquidar_y_medir_el_transito([$this->renglon_de_despacho($this->articulo_a, 2.5, 1.25)], 1000);
    }

    /**
     * Dos renglones a TC 1.450 con 53,0862 u$s en total (el redondeo de la compra deja unos 7 pesos): transito en 0.
     *
     * @group importaciones
     * @test
     */
    public function test_tipo_de_cambio_1450_deja_el_transito_en_cero()
    {
        $this->assert_esquema();
        $this->escenario_contable_de_importacion();

        $this->liquidar_y_medir_el_transito([
            $this->renglon_de_despacho($this->articulo_a, 3, 12.3456),
            $this->renglon_de_despacho($this->articulo_b, 1, 16.0494),
        ], 1450);
    }

    /**
     * 100 u x 80 u$s mas 1 u x 0,0049 u$s: el residuo va al renglon grande y el chico queda con su costo propio (4,90
     * pesos), mayor a cero.
     *
     * @group importaciones
     * @test
     */
    public function test_el_residuo_va_al_renglon_de_mayor_fob_y_el_chico_conserva_su_costo()
    {
        $this->assert_esquema();
        $this->escenario_contable_de_importacion();

        $id = $this->liquidar_y_medir_el_transito([
            $this->renglon_de_despacho($this->articulo_a, 100, 80),
            $this->renglon_de_despacho($this->articulo_b, 1, 0.0049),
        ], 1000);

        $chico = DB::table('import_dispatch_items')->where('import_dispatch_id', $id)->where('article_id', $this->articulo_b->id)->first();
        $grande = DB::table('import_dispatch_items')->where('import_dispatch_id', $id)->where('article_id', $this->articulo_a->id)->first();

        $this->assertEqualsWithDelta(4.9, (float) $chico->unit_cost, 0.0001, 'El renglon chico conserva su costo propio (0,0049 x 1.000).');
        $this->assertGreaterThan(0, (float) $chico->unit_cost);
        $this->assertEqualsWithDelta(79999.951, (float) $grande->unit_cost, 0.0001, 'El renglon grande absorbe el residuo.');
    }
}
