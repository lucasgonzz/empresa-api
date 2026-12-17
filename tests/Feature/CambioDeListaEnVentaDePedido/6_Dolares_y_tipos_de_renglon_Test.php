<?php

namespace Tests\Feature\CambioDeListaEnVentaDePedido;

use App\Models\ArticlePriceTypeMoneda;
use App\Models\Sale;
use App\Models\Service;

/**
 * Misión soporte-t205-m68, CA9: la regla de «precio comprobable» en el SERVIDOR en negocios que venden
 * en dólares y con renglones que no son artículos con precio de lista.
 *
 * REGLA (PLAN §2.2, espejo de `aplicar_tipos_de_precio` de la SPA): si el dueño vende en dólares Y el
 * artículo tiene alguna fila en `article_price_type_monedas`, tiene que existir la fila
 * (lista, moneda de la venta) con `final_price` > 0; si no, se mira `article_price_type`. Los
 * servicios no tienen precio de lista y no se evalúan. Un precio escrito a mano en un artículo que SÍ
 * tiene precio en la lista elegida pasa y guarda el precio que vino.
 *
 * ESTADO ESPERADO ANTES DE IMPLEMENTAR:
 *  - ROJO: test_dolares_exige_fila_de_moneda (hoy la clave se ignora y el PUT guarda con 200).
 *  - VERDE, GUARDIAS: test_servicio_no_bloquea y test_precio_a_mano_con_precio_en_lista_pasa. Fijan que la
 *    implementación no bloquea renglones que el plan declara fuera de la regla, y que el caso «con
 *    fila de moneda» de la regla en dólares pasa.
 *
 * @group cambio_de_lista
 */
class Dolares_y_tipos_de_renglon_Test extends CambioDeListaTestCase
{
    /**
     * Deja al dueño vendiendo en dólares y a A con filas por moneda.
     *
     * @param  array  $filas  [[price_type_id, moneda_id, final_price], …]
     * @return void
     */
    protected function vender_en_dolares_con_filas_de_moneda_en_a($filas)
    {
        $this->usuario->vende_en_dolares = 1;
        $this->usuario->save();

        foreach ($filas as $fila) {

            ArticlePriceTypeMoneda::create([
                'article_id'    => $this->article_a->id,
                'price_type_id' => $fila[0],
                'moneda_id'     => $fila[1],
                'final_price'   => $fila[2],
            ]);
        }
    }

    /**
     * CA9: con el negocio vendiendo en dólares y A con filas por moneda, hace falta la fila
     * (MAYORISTA, moneda de la venta). Con ella el cambio pasa; sin ella da 422 aunque exista la fila
     * de `article_price_type`.
     *
     * @test
     */
    public function test_dolares_exige_fila_de_moneda()
    {
        // Sin la fila (MAYORISTA, pesos): sólo hay una de LISTA 1 en pesos y una de MAYORISTA en dólares.
        $this->vender_en_dolares_con_filas_de_moneda_en_a([
            [$this->lista_1->id, self::PESOS, self::A_EN_L1],
            [$this->mayorista->id, self::DOLARES, 0.67],
        ]);

        $response = $this->put_venta($this->venta, $this->payload_de_cambio(
            $this->mayorista,
            self::A_EN_MAY,
            self::B_EN_MAY,
            self::TOTAL_EN_MAY
        ));

        $this->assertEquals(422, $response->getStatusCode(), 'A no tiene fila (MAYORISTA, pesos) en article_price_type_monedas: tenía que dar 422 aunque exista la fila de article_price_type. Cuerpo: '.substr($response->getContent(), 0, 500));
        $this->assertEquals('cambio_de_lista', $response->json('motivo'));
        $this->assertCount(1, $response->json('renglones_sin_precio'));
        $this->assertEquals($this->article_a->id, $response->json('renglones_sin_precio.0.article_id'));
        $this->assertEquals('sin_precio_en_la_lista', $response->json('renglones_sin_precio.0.motivo'));

        $this->assert_sin_cambios('CA9 sin la fila de moneda');

        // Con la fila (MAYORISTA, pesos) = 800 el cambio pasa y se guarda el precio.
        ArticlePriceTypeMoneda::create([
            'article_id'    => $this->article_a->id,
            'price_type_id' => $this->mayorista->id,
            'moneda_id'     => self::PESOS,
            'final_price'   => self::A_EN_MAY,
        ]);

        $this->editar_ok($this->venta, $this->payload_de_cambio(
            $this->mayorista,
            self::A_EN_MAY,
            self::B_EN_MAY,
            self::TOTAL_EN_MAY
        ));

        $this->assertEquals($this->mayorista->id, Sale::find($this->venta->id)->price_type_id, 'Con la fila de moneda el cambio tiene que guardarse.');
        $this->assertEqualsWithDelta(self::A_EN_MAY, $this->renglones_guardados()['a']['price'], self::DELTA);
    }

    /**
     * CA9: un renglón de servicio no se evalúa y no bloquea el cambio de lista.
     *
     * @test
     */
    public function test_servicio_no_bloquea()
    {
        $servicio = Service::create([
            'name'    => 'zz Servicio cambio de lista',
            'price'   => 50,
            'user_id' => $this->usuario->id,
        ]);

        $renglones = $this->renglones_de_la_venta(self::A_EN_MAY, self::B_EN_MAY);

        $renglones[] = [
            'is_service'   => true,
            'id'           => $servicio->id,
            'name'         => $servicio->name,
            'price_vender' => 50.0,
            'amount'       => 1,
        ];

        $this->editar_ok($this->venta, $this->payload_de_cambio(
            $this->mayorista,
            self::A_EN_MAY,
            self::B_EN_MAY,
            self::TOTAL_EN_MAY + 50,
            ['items' => $renglones]
        ));

        $this->assertEquals($this->mayorista->id, Sale::find($this->venta->id)->price_type_id, 'Un servicio no tiene precio de lista: no puede bloquear el cambio.');
    }

    /**
     * CA9: un artículo con precio escrito a mano (`price_vender_personalizado`) cuyo artículo SÍ tiene
     * precio en la lista elegida pasa, y se guarda el precio que vino (no el de la lista).
     *
     * @test
     */
    public function test_precio_a_mano_con_precio_en_lista_pasa()
    {
        $renglones = $this->renglones_de_la_venta(750, self::B_EN_MAY);
        $renglones[0]['price_vender_personalizado'] = 750;

        // 750 × 2 × 0,9 + 400 × 3 = 1.350 + 1.200.
        $this->editar_ok($this->venta, $this->payload_de_cambio(
            $this->mayorista,
            750,
            self::B_EN_MAY,
            2550,
            ['items' => $renglones]
        ));

        $this->assertEquals($this->mayorista->id, Sale::find($this->venta->id)->price_type_id);
        $this->assertEqualsWithDelta(750, $this->renglones_guardados()['a']['price'], self::DELTA, 'Se guarda el precio que vino, no el de la lista.');
    }
}
