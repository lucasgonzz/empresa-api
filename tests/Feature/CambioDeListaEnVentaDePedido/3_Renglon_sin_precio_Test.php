<?php

namespace Tests\Feature\CambioDeListaEnVentaDePedido;

use Illuminate\Support\Facades\DB;

/**
 * Misión soporte-t205-m68, CA4: no se guarda un CAMBIO PARCIAL de lista. Si algún renglón no tiene
 * un precio comprobable en la lista elegida, el servidor responde 422 y no escribe NADA.
 *
 * CONTRATO (PLAN §2.5 B, paso 4): 422 con `motivo: "cambio_de_lista"`, `renglones_sin_precio`
 * (`[{article_id, article_variant_id, name, motivo}]`, con `motivo` `sin_precio_en_la_lista`) y un
 * `message` que nombra los artículos y la lista. Un precio nulo o 0 en la lista cuenta como «sin
 * precio» (P5). Después del rechazo la foto de la venta, el débito de cuenta corriente, el stock y el
 * pedido quedan IDÉNTICOS.
 *
 * ESTADO ESPERADO ANTES DE IMPLEMENTAR: ROJO. Hoy el servidor ignora la clave y guarda (200), así
 * que el primer assert (422) falla y la venta queda cambiada.
 *
 * @group cambio_de_lista
 */
class Renglon_sin_precio_Test extends CambioDeListaTestCase
{
    /**
     * CA4: PARCIAL no tiene precio para B/Negra. El PUT con la clave devuelve 422 y no cambia nada.
     *
     * @test
     */
    public function test_lista_sin_precio_para_un_renglon_no_guarda_nada()
    {
        $debito_antes = $this->debitos_de_la_venta($this->venta)->first();

        $response = $this->put_venta($this->venta, $this->payload_de_cambio(
            $this->parcial,
            self::A_EN_PARCIAL,
            450,
            1620 + 1350
        ));

        $this->assertEquals(422, $response->getStatusCode(), 'Un renglón sin precio en la lista no se puede guardar: tenía que dar 422. Cuerpo: '.substr($response->getContent(), 0, 500));

        $cuerpo = $response->json();

        $this->assertEquals('cambio_de_lista', $cuerpo['motivo']);

        // El detalle: sólo B/Negra, con su motivo.
        $this->assertCount(1, $cuerpo['renglones_sin_precio'], 'Sólo B/Negra no tiene precio en PARCIAL.');
        $this->assertEquals($this->article_b->id, $cuerpo['renglones_sin_precio'][0]['article_id']);
        $this->assertEquals($this->negra->id, $cuerpo['renglones_sin_precio'][0]['article_variant_id']);
        $this->assertEquals('sin_precio_en_la_lista', $cuerpo['renglones_sin_precio'][0]['motivo']);

        // El mensaje nombra el artículo y la lista.
        $this->assertStringContainsString('zz Manija', $cuerpo['message']);
        $this->assertStringContainsString('zz PARCIAL', $cuerpo['message']);

        // Nada se escribió: la foto es idéntica y el débito conserva su id.
        $this->assert_sin_cambios('CA4 PARCIAL');

        $debito_despues = $this->debitos_de_la_venta($this->venta)->first();

        $this->assertEquals($debito_antes->id, $debito_despues->id, 'El débito de cuenta corriente no puede haberse recreado.');
    }

    /**
     * CA4: una fila de MAYORISTA con `final_price` 0 o nulo para A también bloquea (no es un precio
     * comprobable), aunque la fila exista.
     *
     * @test
     */
    public function test_precio_cero_y_nulo_bloquean()
    {
        foreach ([0, null] as $valor) {

            DB::table('article_price_type')
                ->where('article_id', $this->article_a->id)
                ->where('price_type_id', $this->mayorista->id)
                ->update(['final_price' => $valor]);

            $etiqueta = is_null($valor) ? 'nulo' : (string) $valor;

            $response = $this->put_venta($this->venta, $this->payload_de_cambio(
                $this->mayorista,
                self::A_EN_MAY,
                self::B_EN_MAY,
                self::TOTAL_EN_MAY
            ));

            $this->assertEquals(422, $response->getStatusCode(), 'A con final_price '.$etiqueta.' en MAYORISTA no tiene precio comprobable: tenía que dar 422. Cuerpo: '.substr($response->getContent(), 0, 500));

            $cuerpo = $response->json();

            $this->assertEquals('cambio_de_lista', $cuerpo['motivo']);
            $this->assertCount(1, $cuerpo['renglones_sin_precio']);
            $this->assertEquals($this->article_a->id, $cuerpo['renglones_sin_precio'][0]['article_id']);
            $this->assertEquals('sin_precio_en_la_lista', $cuerpo['renglones_sin_precio'][0]['motivo']);

            $this->assert_sin_cambios('CA4 MAYORISTA con precio '.$etiqueta);
        }
    }
}
