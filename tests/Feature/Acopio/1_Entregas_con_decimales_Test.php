<?php

namespace Tests\Feature\Acopio;

use Illuminate\Support\Facades\DB;
use Tests\Feature\VariantesEnVenta\VariantesEnVentaTestCase;

/**
 * Misión `compras-cantidades-decimales` (3/12/2026) — criterio de aceptación CA7 (acopio).
 *
 * `AcopioHelper::set_delivered_amount()` casteaba `add_delivered_amount` con `(int)`: entregar
 * 1,5 de una venta de 2,5 grababa 1 aunque las columnas destino (`article_sale.delivered_amount`
 * y `acopio_article_delivery_article.amount`) ya son decimales. Se le pega al endpoint real
 * `PUT api/sale/unidades-entregadas/{id}` con una venta de 2,5 del artículo testigo.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados,
 * union types, promoción de constructor, readonly, enum ni #[...].
 *
 * @group acopio
 */
class Entregas_con_decimales_Test extends VariantesEnVentaTestCase
{
    /**
     * Crea la venta de 2,5 del testigo y devuelve [escenario, venta].
     *
     * @return array{0:array,1:\App\Models\Sale}
     */
    protected function venta_de_dos_y_medio()
    {
        $e = $this->escenario();

        $venta = $this->crear_venta([
            $this->renglon_testigo($e, 2.5),
        ], ['address_id' => $e['suc1']->id]);

        return [$e, $venta];
    }

    /**
     * Entrega por el endpoint real.
     *
     * @param \App\Models\Sale $venta
     * @param array $e Escenario.
     * @param float $cantidad Unidades que se entregan ahora.
     * @return void
     */
    protected function entregar($venta, $e, $cantidad)
    {
        $this->putJson('api/sale/unidades-entregadas/'.$venta->id, [
            'articles' => [
                ['id' => $e['testigo']->id, 'add_delivered_amount' => $cantidad],
            ],
        ])->assertStatus(200);
    }

    /**
     * Suma de lo registrado en las entregas de acopio de la venta para el testigo.
     *
     * @param \App\Models\Sale $venta
     * @param array $e
     * @return float
     */
    protected function suma_de_entregas($venta, $e)
    {
        return (float) DB::table('acopio_article_delivery_article')
                            ->join('acopio_article_deliveries', 'acopio_article_deliveries.id', '=', 'acopio_article_delivery_article.acopio_article_delivery_id')
                            ->where('acopio_article_deliveries.sale_id', $venta->id)
                            ->where('acopio_article_delivery_article.article_id', $e['testigo']->id)
                            ->sum('acopio_article_delivery_article.amount');
    }

    /**
     * CA7 — entregar 1,5 de 2,5: queda 1,50 entregado (no 1), el registro de la entrega dice 1,50
     * y la venta sigue en acopio (falta 1).
     *
     * @test
     */
    public function entregar_uno_y_medio_de_dos_y_medio_deja_acopio_abierto()
    {
        list($e, $venta) = $this->venta_de_dos_y_medio();

        $this->entregar($venta, $e, 1.5);

        $this->assertEqualsWithDelta(1.5, (float) $this->fila_de($venta, $e['testigo'], null)->delivered_amount, 0.001, 'article_sale.delivered_amount tiene que ser 1,50 (con el cast a entero quedaba en 1).');
        $this->assertEqualsWithDelta(1.5, $this->suma_de_entregas($venta, $e), 0.001, 'La entrega registrada tiene que ser 1,50.');
        $this->assertSame(1, (int) DB::table('sales')->where('id', $venta->id)->value('en_acopio'), 'Con 1,5 de 2,5 entregado la venta sigue en acopio.');
    }

    /**
     * CA7 — segunda entrega de 1: el total entregado es 2,50, igual a lo vendido, y la venta sale
     * de acopio.
     *
     * @test
     */
    public function completar_la_entrega_cierra_el_acopio()
    {
        list($e, $venta) = $this->venta_de_dos_y_medio();

        $this->entregar($venta, $e, 1.5);
        $this->entregar($venta, $e, 1);

        $this->assertEqualsWithDelta(2.5, (float) $this->fila_de($venta, $e['testigo'], null)->delivered_amount, 0.001, 'article_sale.delivered_amount tiene que ser 2,50 tras la segunda entrega.');
        $this->assertEqualsWithDelta(2.5, $this->suma_de_entregas($venta, $e), 0.001, 'Las entregas registradas tienen que sumar 2,50.');
        $this->assertSame(0, (int) DB::table('sales')->where('id', $venta->id)->value('en_acopio'), 'Con todo entregado la venta sale de acopio.');
    }
}
