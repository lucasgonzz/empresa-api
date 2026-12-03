<?php

namespace Tests\Feature\Remitos;

/**
 * Ronda 3 de la mision remitos-entregas (a3a): el pendiente de remitir con notas de credito.
 *
 * Regla: neto_afuera = lo que la venta tiene sacado del stock segun su libro (remitos vigentes, NC y
 * anulaciones, con signo) y pendiente = max(pedido - acreditado por NC - neto_afuera, 0). Una NC sobre
 * un remito vigente no puede contarse dos veces (como acreditado y como menos entregado).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Pendiente_con_nc_y_remito_vigente_Test extends RemitosTestCase
{
    public function test_nc_sobre_un_remito_vigente_no_se_cuenta_dos_veces()
    {
        $d1 = $this->sucursal();
        $a = $this->remitos_articulo('zz Remito ronda3 NC vigente', 60, [$d1->id => 50]);
        $cliente = $this->remitos_cliente('Heladería Sur');

        $venta = $this->venta_por_remitos([[$a, 12, 100]], $cliente);
        $this->remito_ok($venta, [[$a, 6]]);
        $this->devolver_de_venta($venta, $a, 12, 2, 100)->assertStatus(201);

        $this->assertEquals(46.0, $this->stock_en_deposito($a, $d1->id), 'Precondicion: 50 - 6 + 2.');
        $this->assertEquals(6.0, $this->pendiente_de($venta)[$a->id]['pending'], 'Pedido 12 - NC 2 - 4 que siguen afuera = 6.');

        $this->remito_ok($venta, [[$a, 6]]);

        $this->assertEquals(40.0, $this->stock_en_deposito($a, $d1->id), 'El cliente termina con 10 unidades: 12 pedidas - 2 acreditadas.');
        $this->assertEquals(0.0, $this->pendiente_de($venta)[$a->id]['pending'], 'Nada mas por remitir.');
    }

    /**
     * Venta 10 con stock inicial 50: remitos de 6 y de 4 (stock 40), NC de 3 (43), se anula el de 6 y
     * vuelven 6 (49). Afuera queda 1 (10 sacadas - 3 de la NC - 6 de la anulacion), asi que el
     * pendiente es 10 - 3 - 1 = 6. Remitir 6 deja el stock en 43: el cliente termina con 7 unidades
     * netas (10 pedidas - 3 acreditadas), o sea 50 - 7.
     */
    public function test_anular_un_remito_con_nc_y_remitir_el_pendiente()
    {
        $d1 = $this->sucursal();
        $a = $this->remitos_articulo('zz Remito ronda3 anular y remitir', 60, [$d1->id => 50]);
        $cliente = $this->remitos_cliente('Heladería Sur');

        $venta = $this->venta_por_remitos([[$a, 10, 100]], $cliente);
        $primero = $this->remito_ok($venta, [[$a, 6]]);
        $this->remito_ok($venta, [[$a, 4]]);
        $this->devolver_de_venta($venta, $a, 10, 3, 100)->assertStatus(201);
        $this->anular_remito($primero['id'])->assertStatus(200);

        $this->assertEquals(49.0, $this->stock_en_deposito($a, $d1->id), 'Precondicion: 50 - 10 + 3 + 6.');
        $this->assertEquals(6.0, $this->pendiente_de($venta)[$a->id]['pending'], 'Pedido 10 - NC 3 - 1 afuera = 6.');

        $this->remito_ok($venta, [[$a, 6]]);

        $this->assertEquals(43.0, $this->stock_en_deposito($a, $d1->id), 'El cliente termina con 7 unidades netas (10 - 3).');
        $this->assertEquals(0.0, $this->pendiente_de($venta)[$a->id]['pending'], 'Nada mas por remitir.');
    }

    public function test_la_venta_con_nc_sigue_en_pendientes_de_remitir()
    {
        $d1 = $this->sucursal();
        $a = $this->remitos_articulo('zz Remito ronda3 pendientes', 60, [$d1->id => 50]);
        $cliente = $this->remitos_cliente('Heladería Sur');

        $venta = $this->venta_por_remitos([[$a, 10, 100]], $cliente);
        $this->remito_ok($venta, [[$a, 8]]);
        $this->devolver_de_venta($venta, $a, 10, 2, 100)->assertStatus(201);

        $respuesta = $this->getJson('api/delivery-notes/pending-sales');
        $respuesta->assertStatus(200);

        $fila = null;

        foreach ($respuesta->json('models') as $modelo) {
            if ((int) $modelo['sale_id'] === (int) $venta->id) {
                $fila = $modelo;
            }
        }

        $this->assertNotNull($fila, 'La venta sigue con pendiente: 10 - 2 NC - 6 afuera = 2.');
        $this->assertEquals(2.0, (float) $fila['pending_amount']);
    }
}
