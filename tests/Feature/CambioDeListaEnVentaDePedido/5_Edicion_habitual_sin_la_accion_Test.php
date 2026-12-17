<?php

namespace Tests\Feature\CambioDeListaEnVentaDePedido;

use App\Models\Sale;

/**
 * Misión soporte-t205-m68, CA8: la edición HABITUAL de una venta de pedido web no cambia. Sin la
 * clave `cambio_de_lista_de_precios` el servidor no valida precios contra la lista ni permisos
 * nuevos: guarda lo que manda el front, como hoy.
 *
 * ESTADO ESPERADO ANTES DE IMPLEMENTAR: VERDE. Son GUARDIAS de comportamiento existente: fijan que
 * la implementación no endurece la edición habitual (decisión del pedido: "conservar el flujo de
 * edición habitual").
 *
 * @group cambio_de_lista
 */
class Edicion_habitual_sin_la_accion_Test extends CambioDeListaTestCase
{
    /**
     * CA8: PUT SIN la clave, con la lista PARCIAL (que no tiene precio de B) y B a 450: 200 y se guarda
     * tal cual (450 y PARCIAL), sin validar precios contra la lista.
     *
     * @test
     */
    public function test_sin_la_clave_guarda_como_hoy()
    {
        $response = $this->put_venta($this->venta, $this->payload_de_cambio(
            $this->parcial,
            self::A_EN_PARCIAL,
            450,
            1980 + 1350,
            [],
            false
        ));

        $this->assertEquals(200, $response->getStatusCode(), 'La edición habitual sin la clave tiene que seguir dando 200. Cuerpo: '.substr($response->getContent(), 0, 600));

        $venta = Sale::find($this->venta->id);

        $this->assertEquals($this->parcial->id, $venta->price_type_id, 'Sin la clave se guarda la lista que manda el front, aunque le falte un precio.');

        $renglones = $this->renglones_guardados();

        $this->assertEquals(900.0, $renglones['a']['price'], 'Sin la clave se guarda el precio de A que manda el front.');
        $this->assertEquals(450.0, $renglones['b']['price'], 'Sin la clave se guarda el precio de B que manda el front, aunque PARCIAL no lo tenga.');
    }

    /**
     * CA8: un empleado SIN `sale.update` que edita SIN la clave sigue recibiendo 200 (hoy el servidor
     * no verifica ese permiso en la edición habitual: es deuda declarada del plan, no se endurece acá).
     *
     * @test
     */
    public function test_empleado_sin_permiso_sin_la_clave_como_hoy()
    {
        $this->actuar_como_empleado([]);

        $response = $this->put_venta($this->venta, $this->payload_de_cambio(
            $this->lista_1,
            self::A_EN_L1,
            self::B_EN_L1,
            self::TOTAL_EN_L1,
            [],
            false
        ));

        $this->assertEquals(200, $response->getStatusCode(), 'La edición habitual de un empleado sin la clave tiene que seguir dando 200. Cuerpo: '.substr($response->getContent(), 0, 600));
    }
}
