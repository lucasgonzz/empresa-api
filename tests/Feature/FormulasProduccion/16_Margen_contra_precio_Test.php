<?php

namespace Tests\Feature\FormulasProduccion;

use App\Models\Iva;
use Illuminate\Support\Facades\DB;

/**
 * Produccion desde pedidos (a2b) - margen de la formula contra el precio de venta.
 *
 * Cubre CA16: el costo de la formula (2.659,25) contra el precio final del producto (4.840 con IVA
 * 21 %), sobre el precio neto cuando el IVA participa del precio y sobre el precio tal cual cuando
 * no (monotributo migrado), con margen minimo opcional por formula; sin precio, todo en null.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Margen_contra_precio_Test extends ProduccionDesdePedidosTestCase
{
    /** Este archivo no usa pedidos: no hace falta la extension de remitos. */
    protected $con_remitos = false;

    /**
     * Arma el Balde con su formula (margen minimo 35 %), le pone precio final 4.840 con IVA 21 % y
     * deja la condicion fiscal del comercio como se pide.
     *
     * @param bool $iva_participa  true = Responsable Inscripto (el IVA participa del precio);
     *                             false = Monotributista migrado (no participa).
     * @param float|null $precio_final  null = el producto no tiene precio.
     * @return array  [escenario, id de la receta].
     */
    protected function armar_margen($iva_participa, $precio_final = 4840)
    {
        $e = $this->escenario_base();

        $recipe_id = $this->guardar_formula($this->payload_formula($e, ['min_margin_percentage' => 35]));

        $iva_21 = Iva::where('percentage', 21)->first();

        $this->assertNotNull($iva_21, 'El fixture tiene la alicuota del 21 %.');

        DB::table('articles')->where('id', $e['producto']->id)->update([
            'iva_id'      => $iva_21->id,
            'final_price' => $precio_final,
        ]);

        DB::table('users')->where('id', $this->usuario()->id)->update([
            'usar_condicion_fiscal_en_costeo' => 1,
            'condicion_iva_precios'           => $iva_participa ? 'RRII' : 'MT',
        ]);

        return [$e, $recipe_id];
    }

    /**
     * Margen de una formula leido de los dos endpoints (listado y detalle); verifica que coinciden.
     *
     * @param int $recipe_id
     * @return array  El `margin` de la formula.
     */
    protected function margen_de($recipe_id)
    {
        $detalle = $this->getJson('api/formulas/'.$recipe_id);

        $detalle->assertStatus(200);

        $margen_detalle = $detalle->json('margin');

        $this->assertIsArray($margen_detalle, 'GET api/formulas/{id} trae `margin`.');

        $listado = $this->getJson('api/formulas');

        $listado->assertStatus(200);

        $margen_listado = null;

        foreach ($listado->json('models') as $modelo) {
            if ((int) $modelo['id'] === (int) $recipe_id) {
                $margen_listado = isset($modelo['margin']) ? $modelo['margin'] : null;
            }
        }

        $this->assertIsArray($margen_listado, 'GET api/formulas trae `margin` en cada formula.');
        $this->assertEquals($margen_detalle, $margen_listado, 'El listado y el detalle dicen lo mismo.');

        return $margen_detalle;
    }

    /**
     * CA16 (IVA participa): neto 4.000, ganancia 1.340,75, 33,52 % y por debajo del 35 % minimo.
     *
     * @group formulas
     * @test
     */
    public function test_margen_con_iva_que_participa()
    {
        list($e, $recipe_id) = $this->armar_margen(true);

        $margen = $this->margen_de($recipe_id);

        $this->assertEqualsWithDelta(4840.0, (float) $margen['sale_price'], 0.005);
        $this->assertEqualsWithDelta(4000.0, (float) $margen['net_sale_price'], 0.005, 'El precio neto es 4.840 / 1,21.');
        $this->assertEqualsWithDelta(1340.75, (float) $margen['margin_amount'], 0.005);
        $this->assertEqualsWithDelta(33.52, (float) $margen['margin_percentage'], 0.005);
        $this->assertTrue((bool) $margen['below_min_margin'], '33,52 % esta por debajo del 35 % minimo.');
    }

    /**
     * CA16 (IVA no participa): el precio se toma tal cual (4.840), 45,06 %, por encima del minimo.
     *
     * @group formulas
     * @test
     */
    public function test_margen_sin_iva()
    {
        list($e, $recipe_id) = $this->armar_margen(false);

        $margen = $this->margen_de($recipe_id);

        $this->assertEqualsWithDelta(4840.0, (float) $margen['net_sale_price'], 0.005, 'Sin IVA en el precio, el neto es el precio.');
        $this->assertEqualsWithDelta(2180.75, (float) $margen['margin_amount'], 0.005);
        $this->assertEqualsWithDelta(45.06, (float) $margen['margin_percentage'], 0.005);
        $this->assertFalse((bool) $margen['below_min_margin']);
    }

    /**
     * CA16 (sin precio): un producto sin precio final no tiene margen.
     *
     * @group formulas
     * @test
     */
    public function test_sin_precio()
    {
        list($e, $recipe_id) = $this->armar_margen(true, null);

        $margen = $this->margen_de($recipe_id);

        $this->assertNull($margen['sale_price']);
        $this->assertNull($margen['net_sale_price']);
        $this->assertNull($margen['margin_amount']);
        $this->assertNull($margen['margin_percentage']);
        $this->assertEmpty($margen['below_min_margin'], 'Sin precio no se avisa de margen bajo.');
    }
}
