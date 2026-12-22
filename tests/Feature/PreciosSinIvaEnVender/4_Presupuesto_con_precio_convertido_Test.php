<?php

namespace Tests\Feature\PreciosSinIvaEnVender;

use App\Http\Controllers\Helpers\PdfDocument\BudgetPdfDocument;
use App\Models\Budget;
use App\Models\IvaCondition;
use App\Models\Sale;
use Tests\Concerns\DocumentosParaPdf;
use Tests\Feature\Pdf\Concerns\ComprobantesConDisenoDePagina;

/**
 * CA20 de la misión soporte-t251-m83: presupuesto con precio convertido (REGRESIÓN DECLARADA).
 *
 * Un presupuesto para un cliente RI creado desde Vender con la opción prendida manda el renglón con el precio
 * FINAL (`price` 1210, `bonus` 0, `pdf_iva_rate` 21) y `total` 1210, exactamente como hoy. Estos tests fijan que:
 *   - el presupuesto guarda total y precio de pivot sin tocarlos;
 *   - al confirmarlo la venta queda con el mismo renglón y el mismo total (sin IVA duplicado);
 *   - el PDF con `show_budget_iva_breakdown` imprime neto 1.000, IVA 21 % 210 y total 1.210;
 *   - un presupuesto histórico sin `pdf_iva_rate` conserva su total y su PDF («Desglose de IVA no disponible»).
 *
 * PASAN HOY y tienen que seguir pasando después de la implementación sin tocarse.
 */
class Presupuesto_con_precio_convertido_Test extends PreciosSinIvaEnVenderTestCase
{
    use DocumentosParaPdf;
    use ComprobantesConDisenoDePagina;

    /**
     * Prepara los diseños de PDF del dueño del fixture y le da condición RI a su cliente.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_disenos_de_pdf();

        $this->assertSame(
            'Responsable inscripto',
            IvaCondition::find($this->cliente_ri->iva_condition_id)->name,
            'El cliente del presupuesto tiene que ser Responsable inscripto.'
        );
    }

    /**
     * Perfil de PDF de presupuesto con el desglose de IVA activo (en memoria, sin guardar).
     *
     * @return \App\Models\PdfColumnProfile
     */
    protected function perfil_con_desglose()
    {
        $perfil = $this->diseno('budget', 'Presupuesto');

        $perfil->show_budget_iva_breakdown = true;

        return $perfil;
    }

    /**
     * Renderiza el PDF del presupuesto sin salir a internet: el dueño del fixture trae la URL del logo de
     * ComercioCity y el test de empresa-api no puede pedirla (la barrera de streams lo bloquea).
     *
     * @param  \App\Models\Budget            $presupuesto  Presupuesto a imprimir.
     * @param  \App\Models\PdfColumnProfile  $perfil       Diseño con el que se imprime.
     * @return string  Contenido del PDF con los streams sin comprimir.
     */
    protected function pdf_del_presupuesto($presupuesto, $perfil)
    {
        return $this->sin_red_https(function () use ($presupuesto, $perfil) {
            return $this->renderizar(new BudgetPdfDocument($presupuesto), $perfil);
        });
    }

    /**
     * CA20: crear el presupuesto con el renglón convertido conserva total y precio; confirmarlo crea la venta
     * con el mismo renglón y el mismo total, sin IVA duplicado.
     *
     * @return void
     */
    public function test_crea_confirma_sin_duplicar_iva()
    {
        $renglon = $this->renglon_de_presupuesto('Articulo convertido del presupuesto', 1210, 21);

        $presupuesto = $this->guardar_presupuesto($this->datos_de_presupuesto(1210, [$renglon]));

        $this->assertEqualsWithDelta(1210.00, (float) $presupuesto->total, self::DELTA, 'budget.total es el final.');
        $this->assertEqualsWithDelta(
            1210.00,
            (float) $presupuesto->articles->first()->pivot->price,
            self::DELTA,
            'El precio del pivot es el final que mandó la SPA.'
        );

        // Confirmar el presupuesto crea la venta. Cliente con cuenta corriente para que el alta no reviente.
        $this->asegurar_cuenta_del_cliente($this->cliente_ri);

        $this->postJson('api/budget/'.$presupuesto->id.'/confirmar')->assertStatus(200);

        $venta = Sale::where('budget_id', $presupuesto->id)->first();

        $this->assertNotNull($venta, 'Confirmar tiene que haber creado la venta.');
        $this->assertEqualsWithDelta(1210.00, (float) $venta->total, self::DELTA, 'La venta conserva el total: sin IVA duplicado.');
        $this->assertEqualsWithDelta(
            1210.00,
            (float) $venta->articles()->first()->pivot->price,
            self::DELTA,
            'El renglón de la venta conserva el precio final del presupuesto.'
        );
        $this->assertEqualsWithDelta(
            1210.00,
            (float) Budget::find($presupuesto->id)->total,
            self::DELTA,
            'Confirmar no altera el total del presupuesto.'
        );
    }

    /**
     * CA20: el PDF con `show_budget_iva_breakdown` imprime neto 1.000, IVA 21 % 210 y total 1.210.
     *
     * @return void
     */
    public function test_pdf_con_desglose()
    {
        $renglon = $this->renglon_de_presupuesto('Articulo convertido del PDF', 1210, 21);

        $presupuesto = $this->guardar_presupuesto($this->datos_de_presupuesto(1210, [$renglon]));

        $pdf = $this->pdf_del_presupuesto($presupuesto, $this->perfil_con_desglose());

        $this->assertDibujaTexto('Precio sin IVA', $pdf);
        $this->assertDibujaTexto('$1.000', $pdf, 'Precio unitario neto.');
        $this->assertDibujaTexto('Subtotal neto: $1.000', $pdf);
        $this->assertDibujaTexto('IVA 21%: $210', $pdf);
        $this->assertDibujaTexto('Total con IVA: $1.210', $pdf);
        $this->assertNoDibujaTexto('Desglose de IVA no disponible', $pdf);
    }

    /**
     * CA20: un presupuesto histórico creado sin `pdf_iva_rate` conserva su total y su PDF: sin evidencia de IVA
     * el PDF dice «Desglose de IVA no disponible» y no inventa neto ni IVA.
     *
     * @return void
     */
    public function test_historico_sin_evidencia_igual()
    {
        $renglon = $this->renglon_de_presupuesto('Articulo historico sin evidencia', 1210, null);

        $presupuesto = $this->guardar_presupuesto($this->datos_de_presupuesto(1210, [$renglon]));

        $this->assertEqualsWithDelta(1210.00, (float) $presupuesto->total, self::DELTA, 'El total del histórico se conserva.');
        $this->assertEqualsWithDelta(
            1210.00,
            (float) $presupuesto->articles->first()->pivot->price,
            self::DELTA,
            'El precio del pivot del histórico se conserva.'
        );

        $pdf = $this->pdf_del_presupuesto($presupuesto, $this->perfil_con_desglose());

        $this->assertDibujaTexto('$1.210', $pdf, 'Precio unitario original.');
        $this->assertDibujaTexto('Total: $1.210', $pdf);
        $this->assertDibujaTexto('Desglose de IVA no disponible', $pdf);
        $this->assertNoDibujaTexto('Precio sin IVA', $pdf);
        $this->assertNoDibujaTexto('IVA 21%: $210', $pdf);
    }
}
