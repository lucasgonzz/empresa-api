<?php

namespace Tests\Feature\FormulasProduccion;

use Illuminate\Support\Facades\DB;

/**
 * Formulas y produccion (a2a) - la orden funciona sin la extension de lotes.
 *
 * Cubre CA15: dueño con `formulas_produccion` pero SIN `lotes_vencimientos`, con insumos y
 * producto que no usan lotes: la orden descuenta y da de alta por stock comun, guarda el codigo de
 * lote solo en la orden y no crea ningun lote.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Orden_sin_lotes_Test extends FormulasProduccionTestCase
{
    /** Este dueño NO tiene la extension de lotes. */
    protected $con_extension = false;

    /**
     * CA15: orden de 12 baldes con todo sin lotes.
     *
     * @group formulas
     * @test
     */
    public function test_orden_sin_extension_de_lotes()
    {
        $e = $this->escenario_base(false);
        $a = $e['a'];

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $lotes_antes = DB::table('article_lots')->count();

        /* Sin address_id: tiene que caer en la sucursal principal (donde esta el stock). */
        $orden_id = $this->confirmar_orden($recipe_id, 12, [
            'production_date' => '2026-12-01',
            'address_id'      => null,
            'to_address_id'   => null,
        ]);

        $this->assertEquals(25.6, $this->stock($e['leche']), 'Leche 43 - 17,40.');
        $this->assertEquals(25.6, $this->stock_en_deposito($e['leche'], $a->id));
        $this->assertEquals(45.2, $this->stock($e['azucar']));
        $this->assertEquals(12.0, $this->stock($e['producto']), 'El producto entra por stock comun.');

        $this->assertSame('L-20261201-01', $this->orden($orden_id)->lot_code, 'El codigo queda solo en la orden.');

        $this->assertEquals($lotes_antes, DB::table('article_lots')->count(), 'No se crea ningun lote.');
    }
}
