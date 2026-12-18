<?php

namespace Tests\Feature\CambioDeListaEnVentaDePedido;

use App\Models\Combo;
use App\Models\Sale;

/**
 * Misión soporte-t205-m68, ronda 2 (hallazgo MAYOR de la revisión B): el flujo que indica la vista
 * previa para un combo («sacalo de la venta, aplicá la lista y volvé a agregarlo») tiene que poder
 * GUARDARSE. Vender precia el combo re-agregado con la lista vigente (la nueva), y la SPA lo marca con
 * `added_after_list_change: true`; con esa marca el combo NO bloquea el cambio de lista.
 *
 * Un combo SIN la marca sigue bloqueando con motivo `combo` (lo fija test_combo_bloquea).
 *
 * @group cambio_de_lista
 */
class Combo_agregado_despues_del_cambio_Test extends CambioDeListaTestCase
{
    /**
     * Crea el combo de prueba.
     *
     * @return \App\Models\Combo
     */
    protected function crear_combo()
    {
        return Combo::create([
            'num'     => 9803,
            'name'    => 'zz Combo agregado despues',
            'price'   => 100,
            'cost'    => 0,
            'user_id' => $this->usuario->id,
        ]);
    }

    /**
     * Renglones de la venta a MAYORISTA más un combo.
     *
     * @param  \App\Models\Combo  $combo
     * @param  bool  $marcado  true agrega la marca `added_after_list_change`.
     * @return array
     */
    protected function renglones_con_combo($combo, $marcado)
    {
        $renglones = $this->renglones_de_la_venta(self::A_EN_MAY, self::B_EN_MAY);

        $combo_renglon = [
            'is_combo'     => true,
            'id'           => $combo->id,
            'name'         => $combo->name,
            'price'        => $combo->price,
            'price_vender' => 100.0,
            'amount'       => 1,
            'articles'     => [],
        ];

        if ($marcado) {
            $combo_renglon['added_after_list_change'] = true;
        }

        $renglones[] = $combo_renglon;

        return $renglones;
    }

    /**
     * Combo marcado como agregado después del cambio: el PUT guarda la misma venta, con un solo
     * débito en cuenta corriente por el total nuevo.
     *
     * @test
     */
    public function test_combo_agregado_despues_del_cambio_se_guarda()
    {
        $combo = $this->crear_combo();

        $total = self::TOTAL_EN_MAY + 100;

        $this->editar_ok($this->venta, $this->payload_de_cambio($this->mayorista, self::A_EN_MAY, self::B_EN_MAY, $total, [
            'items' => $this->renglones_con_combo($combo, true),
        ]));

        $this->assertEquals(1, Sale::where('order_id', $this->pedido->id)->count(), 'Tiene que seguir habiendo UNA sola venta del pedido.');
        $this->assertEquals($this->venta->id, Sale::where('order_id', $this->pedido->id)->value('id'), 'Tiene que ser la misma venta.');

        $venta = Sale::find($this->venta->id);

        $this->assertEquals($this->mayorista->id, $venta->price_type_id, 'La venta queda en MAYORISTA.');
        $this->assertEqualsWithDelta($total, (float) $venta->total, self::DELTA, 'Total con el combo.');

        $debitos = $this->debitos_de_la_venta($this->venta);

        $this->assertCount(1, $debitos, 'Un solo débito de la venta.');
        $this->assertEqualsWithDelta($total, (float) $debitos->first()->debe, self::DELTA, 'El débito vale el total nuevo.');

        $this->assert_saldo_independiente($this->cliente, self::PESOS, $this->saldo_inicial + ($total - self::TOTAL_EN_L1), 'combo marcado');
    }

    /**
     * El mismo combo SIN la marca sigue bloqueando (no se abre un hueco para renglones viejos).
     *
     * @test
     */
    public function test_combo_sin_marca_sigue_bloqueando()
    {
        $combo = $this->crear_combo();

        $total = self::TOTAL_EN_MAY + 100;

        $response = $this->putJson('api/sale/'.$this->venta->id, $this->payload_de_cambio($this->mayorista, self::A_EN_MAY, self::B_EN_MAY, $total, [
            'items' => $this->renglones_con_combo($combo, false),
        ]));

        $this->assertEquals(422, $response->getStatusCode(), 'Un combo sin marca bloquea. Cuerpo: '.substr($response->getContent(), 0, 400));
        $this->assertEquals('combo', $response->json('renglones_sin_precio.0.motivo'));
    }
}
