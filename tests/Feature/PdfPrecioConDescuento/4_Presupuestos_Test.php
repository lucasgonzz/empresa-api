<?php

namespace Tests\Feature\PdfPrecioConDescuento;

use App\Http\Controllers\Helpers\BudgetHelper;
use App\Http\Controllers\Helpers\PdfDocument\BudgetPdfDocument;
use App\Http\Controllers\Pdf\BudgetPdf;
use App\Models\Budget;
use App\Models\Discount;
use App\Models\IvaCondition;
use App\Models\Surchage;

/**
 * Archivo 4 — CA11 y CA12: el PDF de un presupuesto con la opción prendida muestra en «Precio» el unitario con la
 * bonificación del renglón (`pivot->bonus`), y NADA más cambia: ni el «Sub total» del renglón, ni el pie (descuento
 * y recargo generales del presupuesto, desglose de IVA), ni el total.
 *
 * Los dos caminos de impresión de un presupuesto:
 *  - con diseño (`ProfileDocumentPdf` + `BudgetPdfDocument`, el diseño «Presupuesto» del negocio);
 *  - sin diseño (`BudgetPdf`, el presupuesto de siempre: columnas «Precio / Cant / Bonif / Importe»).
 *
 * Cada test mide primero con la opción APAGADA (los valores de hoy, «$611» y «$14.414,29») y recién después
 * prende la opción: antes de implementar eso falla con «Unknown column 'pdf_unit_price_with_line_discount'».
 *
 * El presupuesto es de un dueño PROPIO con sus diseños sembrados (el comercio del fixture no trae el diseño de
 * presupuesto), así que `prender_opcion()` apunta a ese dueño.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group presupuestos
 * @group pdf_precio_con_descuento
 */
class Presupuestos_Test extends PdfPrecioConDescuentoTestCase
{
    /**
     * Cada test arranca con un dueño propio con sus diseños de presupuesto, logueado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->usar_dueno_con_disenos();
    }

    /**
     * Los textos del presupuesto con diseño (`ProfileDocumentPdf`), con el diseño «Presupuesto» del dueño.
     *
     * @param  \App\Models\Budget  $presupuesto
     * @return array<int, string>
     */
    protected function textos_con_diseno($presupuesto)
    {
        return $this->textos($this->renderizar(new BudgetPdfDocument(Budget::find($presupuesto->id)), $this->diseno('budget', 'Presupuesto')));
    }

    /**
     * Los textos del presupuesto sin diseño (`BudgetPdf`), con precios y sin imágenes.
     *
     * @param  \App\Models\Budget  $presupuesto
     * @return array<int, string>
     */
    protected function textos_legacy($presupuesto)
    {
        $pdf = new BudgetPdf(Budget::find($presupuesto->id), 1, 0, false);
        $pdf->SetCompression(false);

        return $this->textos($pdf->Output('S'));
    }

    /**
     * Los dos caminos de impresión de un presupuesto.
     *
     * @return array<string, array>
     */
    public function caminos()
    {
        return [
            'con diseno (ProfileDocumentPdf)' => ['con_diseno'],
            'sin diseno (BudgetPdf)'          => ['legacy'],
        ];
    }

    /**
     * Textos del presupuesto con el camino pedido.
     *
     * @param  string              $camino  'con_diseno' | 'legacy'
     * @param  \App\Models\Budget  $presupuesto
     * @return array<int, string>
     */
    protected function textos_del_camino($camino, $presupuesto)
    {
        return $camino === 'legacy' ? $this->textos_legacy($presupuesto) : $this->textos_con_diseno($presupuesto);
    }

    /**
     * Las celdas de un renglón del presupuesto: el nombre y las siguientes (cantidad, precio, bonificación, importe,
     * según el camino). Se pide un tramo generoso y se afirma por pertenencia, porque una celda vacía (el renglón sin
     * bonificación) no dibuja ningún texto.
     *
     * @param  array<int, string>  $textos
     * @param  string              $nombre
     * @return array<int, string>
     */
    protected function celdas_de($textos, $nombre)
    {
        return array_slice($this->celdas_del_renglon($textos, $nombre, 5), 1);
    }

    /**
     * CA11 — presupuesto con R1 y R2 bonificados al 8 % y un renglón sin bonificación, en los dos caminos:
     * apagada, Precio «$611», «$14.414,29» y «$611»; prendida, «$562,12», «$13.261,15» y «$611»; Sub total
     * «$8.431,80» y «$26.522,29» (el de R2 NO se recalcula desde el unitario redondeado); el total del presupuesto
     * (`BudgetHelper::getTotal`) y todo el resto del PDF son idénticos.
     *
     * @test
     * @dataProvider caminos
     *
     * @param  string  $camino
     * @return void
     */
    public function test_presupuesto_con_y_sin_diseno($camino)
    {
        $presupuesto = $this->presupuesto_con_renglones($this->renglones_de_presupuesto(), ['total' => 35565.09]);
        $total_antes = BudgetHelper::getTotal($presupuesto);

        $apagada = $this->textos_del_camino($camino, $presupuesto);

        $r1 = $this->celdas_de($apagada, 'Renglon R1');
        $r2 = $this->celdas_de($apagada, 'Renglon R2');

        $this->assertContains('$611', $r1, 'Hoy: R1 muestra el precio sin bonificación.');
        $this->assertContains('$8.431,80', $r1, 'Hoy: el Sub total de R1 lleva la bonificación.');
        $this->assertContains('$14.414,29', $r2, 'Hoy: R2.');
        $this->assertContains('$26.522,29', $r2, 'Hoy: el Sub total de R2.');

        $this->prender_opcion();

        $prendida = $this->textos_del_camino($camino, $presupuesto);

        $r1 = $this->celdas_de($prendida, 'Renglon R1');
        $r2 = $this->celdas_de($prendida, 'Renglon R2');
        $r3 = $this->celdas_de($prendida, 'Renglon R3');

        $this->assertContains('$562,12', $r1, 'R1: Precio con la bonificación del 8 %.');
        $this->assertNotContains('$611', $r1, 'R1: ya no muestra el precio sin bonificación.');
        $this->assertContains('$8.431,80', $r1, 'R1: el Sub total no cambia.');
        $this->assertContains('$13.261,15', $r2, 'R2: el unitario redondeado a dos decimales.');
        $this->assertContains('$26.522,29', $r2, 'R2: el Sub total NO se recalcula desde el unitario redondeado.');
        $this->assertNotContains('$26.522,30', $prendida, 'Nunca 13.261,15 × 2.');
        $this->assertContains('$611', $r3, 'R3 (sin bonificación): sin cambio.');

        $this->assert_solo_cambian_los_precios($apagada, $prendida, [
            ['$611', '$562,12'],
            ['$14.414,29', '$13.261,15'],
        ]);

        $this->assertSame($total_antes, BudgetHelper::getTotal(Budget::find($presupuesto->id)), 'El total del presupuesto (BudgetHelper::getTotal) no cambia.');
    }

    /**
     * CA11 — descuento y recargo generales del presupuesto: siguen discriminados al pie (no se prorratean en el
     * unitario) y el pie es idéntico texto a texto con la opción apagada y prendida.
     *
     * @test
     * @dataProvider caminos
     *
     * @param  string  $camino
     * @return void
     */
    public function test_descuento_general_del_presupuesto_sigue_al_pie($camino)
    {
        $presupuesto = $this->presupuesto_con_renglones([$this->renglones_de_presupuesto()[0]], ['total' => 8431.80]);

        $descuento = Discount::create(['name' => 'Descuento general presupuesto', 'percentage' => 10, 'user_id' => $this->dueno->id]);
        $recargo = Surchage::create(['name' => 'Recargo general presupuesto', 'percentage' => 5, 'user_id' => $this->dueno->id]);

        $presupuesto->discounts()->attach($descuento->id, ['percentage' => 10]);
        $presupuesto->surchages()->attach($recargo->id, ['percentage' => 5]);

        $apagada = $this->textos_del_camino($camino, $presupuesto);

        $this->assertContains('$611', $this->celdas_de($apagada, 'Renglon R1'), 'Hoy: R1.');
        $this->assertStringContainsString('10', implode(' | ', $apagada), 'Guarda: el pie discrimina el descuento general.');

        $this->prender_opcion();

        $prendida = $this->textos_del_camino($camino, $presupuesto);

        $this->assertContains('$562,12', $this->celdas_de($prendida, 'Renglon R1'), 'Precio sólo con la bonificación del renglón (sin prorratear el descuento general).');
        $this->assert_solo_cambian_los_precios($apagada, $prendida, [['$611', '$562,12']], 'El pie del presupuesto no cambia.');
    }

    /**
     * CA12 — presupuesto con desglose de IVA (`show_budget_iva_breakdown`, cliente Responsable inscripto) y R1 al 21
     * % con bonificación del 8 %: apagada, Precio neto «$504,96» (611 / 1,21); prendida, «$464,56» (el neto con la
     * bonificación); el pie (Subtotal neto, IVA, Total con IVA) es idéntico.
     *
     * @test
     */
    public function test_presupuesto_con_desglose_de_iva()
    {
        $perfil = $this->diseno('budget', 'Presupuesto');
        $perfil->show_budget_iva_breakdown = true;

        $articulo = $this->crear_articulo('Renglon R1', ['costo_real' => 5]);
        $cliente = $this->crear_cliente();
        $cliente->update(['iva_condition_id' => IvaCondition::where('name', 'Responsable inscripto')->firstOrFail()->id]);

        $respuesta = $this->postJson('api/budget', [
            'budget_status_id'      => 1,
            'client_id'             => $cliente->id,
            'discount_stock'        => 0,
            'iva_aplicado'          => 1,
            'discounts_in_services' => 1,
            'surchages_in_services' => 1,
            'total'                 => 8431.80,
            'articles'              => [[
                'id'           => $articulo->id,
                'name'         => $articulo->name,
                'amount'       => 15,
                'price'        => 611,
                'costo_real'   => 5,
                'bonus'        => 8,
                'location'     => null,
                'pdf_iva_rate' => 21,
            ]],
            'discounts'             => [],
            'surchages'             => [],
            'services'              => [],
            'promocion_vinotecas'   => [],
            'combos'                => [],
        ])->assertCreated();

        $presupuesto_id = $respuesta->json('model.id');

        $render = function () use ($presupuesto_id, $perfil) {
            return $this->textos($this->renderizar(new BudgetPdfDocument(Budget::findOrFail($presupuesto_id)), $perfil));
        };

        $apagada = $render();

        $this->assertContains('$504,96', $this->celdas_de($apagada, 'Renglon R1'), 'Hoy: el Precio neto (611 / 1,21).');
        $this->assertContains('Precio sin IVA', $apagada, 'Guarda: el desglose de IVA está a la vista.');
        $this->assertContains('Total con IVA: $8.431,80', $apagada, 'Guarda: el pie del desglose.');

        $this->prender_opcion();

        $prendida = $render();

        $this->assertContains('$464,56', $this->celdas_de($prendida, 'Renglon R1'), 'Precio neto con la bonificación: 504,9587 × 0,92.');
        $this->assertNotContains('$504,96', $prendida, 'Ya no muestra el neto sin bonificación.');
        $this->assert_solo_cambian_los_precios($apagada, $prendida, [['$504,96', '$464,56']], 'Neto, IVA y total del pie no cambian.');
    }

    /**
     * CA11 — «Precio» del presupuesto con diseño no cambia cuando el renglón no tiene bonificación (null) ni cuando
     * la tiene en cero: el texto de la celda es el mismo string de hoy.
     *
     * @test
     */
    public function test_renglones_sin_bonificacion_no_cambian()
    {
        $presupuesto = $this->presupuesto_con_renglones([
            ['nombre' => 'Renglon R3', 'price' => 611, 'amount' => 1, 'bonus' => null],
            ['nombre' => 'Renglon R4', 'price' => 611, 'amount' => 1, 'bonus' => 0],
        ], ['total' => 1222]);

        $apagada = $this->textos_con_diseno($presupuesto);

        $this->assertContains('$611', $this->celdas_de($apagada, 'Renglon R3'), 'Hoy: R3.');
        $this->assertContains('$611', $this->celdas_de($apagada, 'Renglon R4'), 'Hoy: R4.');

        $this->prender_opcion();

        $prendida = $this->textos_con_diseno($presupuesto);

        $this->assert_solo_cambian_los_precios($apagada, $prendida, [], 'Sin bonificación no cambia ningún texto.');
        $this->assertSame($apagada, $prendida, 'Mismos textos, en el mismo orden.');
    }
}
