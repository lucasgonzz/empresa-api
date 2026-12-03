<?php

namespace Tests\Feature\Remitos;

use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * Factura de remitos (a3b) - elegibilidad, "nunca dos veces", rechazo de ARCA y guardas sobre lo
 * facturado.
 *
 * Cubre CA9 (un remito facturado no se factura de nuevo y el doble clic no duplica), CA10 (cada motivo
 * por el que un remito no se puede elegir responde 422 con su mensaje y no graba nada; otro dueño 404),
 * CA11 (ARCA rechaza: la contenedora y el remito tomado quedan, y al borrar la contenedora el remito
 * vuelve a ser facturable) y CA12 (un remito facturado no se anula, su venta no se borra ni se factura
 * suelta ni se consolida).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Factura_de_remitos_elegibilidad_y_guardas_Test extends RemitosTestCase
{
    use FacturaDeRemitosEscenarios;

    /**
     * Factura una venta SUELTA con el endpoint de siempre (`POST api/afip-ticket`).
     *
     * @param \App\Models\Sale $venta
     * @return \Illuminate\Testing\TestResponse
     */
    protected function facturar_venta_suelta($venta)
    {
        return $this->postJson('api/afip-ticket', [
            'sale_id'                    => $venta->id,
            'ventas_afip_information_id' => $this->emisor_fiscal->id,
            'afip_tipo_comprobante_id'   => $this->tipo_factura_a->id,
            'afip_fecha_emision'         => date('Y-m-d'),
        ]);
    }

    /**
     * Consolida ventas enteras con el endpoint de siempre (`POST api/sales/consolidar-facturacion`).
     *
     * @param array $venta_ids
     * @param \App\Models\Client $cliente
     * @return \Illuminate\Testing\TestResponse
     */
    protected function consolidar_ventas($venta_ids, $cliente)
    {
        return $this->postJson('api/sales/consolidar-facturacion', [
            'sale_ids'                 => $venta_ids,
            'client_id'                => $cliente->id,
            'afip_information_id'      => $this->emisor_fiscal->id,
            'afip_tipo_comprobante_id' => $this->tipo_factura_a->id,
        ]);
    }

    /**
     * Pide una factura de remitos que tiene que ser rechazada (422) con un fragmento en `message`, y
     * verifica que no se grabo nada: mismas contenedoras, mismos comprobantes y los remitos sin tomar.
     *
     * @param \App\Models\Client|int $cliente
     * @param array $remito_ids
     * @param string $fragmento
     * @param string $contexto
     * @param array $tomados_por  [remito_id => contenedora_id] de los remitos que YA estaban facturados antes del
     *                            pedido: tienen que seguir atados a la MISMA contenedora (no a null ni a otra).
     * @return void
     */
    protected function assert_factura_rechazada($cliente, $remito_ids, $fragmento, $contexto, $tomados_por = [])
    {
        $contenedoras = $this->cantidad_de_contenedoras();
        $comprobantes = $this->cantidad_de_comprobantes();
        $movimientos = $this->cantidad_de_movimientos_de_stock();

        $respuesta = $this->facturar_remitos($cliente, $remito_ids);

        $respuesta->assertStatus(422);

        $this->assertStringContainsString($fragmento, (string) $respuesta->json('message'), $contexto.': mensaje.');
        $this->assertEquals($contenedoras, $this->cantidad_de_contenedoras(), $contexto.': no se creo ninguna contenedora.');
        $this->assertEquals($comprobantes, $this->cantidad_de_comprobantes(), $contexto.': no se creo ningun comprobante.');
        $this->assertEquals($movimientos, $this->cantidad_de_movimientos_de_stock(), $contexto.': no se movio stock.');

        foreach ($remito_ids as $remito_id) {

            if (isset($tomados_por[$remito_id])) {
                $this->assertEquals($tomados_por[$remito_id], $this->contenedora_de_remito($remito_id), $contexto.': el remito '.$remito_id.' sigue en su misma factura.');
            } elseif (!is_null(DB::table('delivery_notes')->where('id', $remito_id)->first())) {
                $this->assertNull($this->contenedora_de_remito($remito_id), $contexto.': el remito '.$remito_id.' no queda tomado.');
            }
        }
    }

    /**
     * CA9: facturar R1 otra vez es 422 "El remito N° X ya está en la factura de remitos N° Y" sin
     * contenedora ni comprobante nuevos; y la misma seleccion (R2) enviada dos veces seguidas deja UNA
     * contenedora y UN comprobante, con la segunda respuesta en 422.
     *
     * @group remitos
     * @test
     */
    public function test_nunca_dos_veces()
    {
        $e = $this->escenario_factura_de_remitos();

        $factura = $this->factura_ok($e['cliente'], [$e['r1']['id']]);

        $fragmento = 'El remito N° '.$e['r1']['num'].' ya está en la factura de remitos N° '.$factura['num'];

        $this->assert_factura_rechazada($e['cliente'], [$e['r1']['id']], $fragmento, 'R1 de nuevo', [$e['r1']['id'] => $factura['id']]);

        $this->assertEquals($factura['id'], $this->contenedora_de_remito($e['r1']['id']), 'R1 sigue atado a su factura.');

        /* Doble clic: la misma seleccion dos veces seguidas. */
        $contenedoras = $this->cantidad_de_contenedoras();
        $comprobantes = $this->cantidad_de_comprobantes();

        $primera = $this->facturar_remitos($e['cliente'], [$e['r2']['id']]);
        $segunda = $this->facturar_remitos($e['cliente'], [$e['r2']['id']]);

        $primera->assertStatus(201);
        $segunda->assertStatus(422);

        $this->assertStringContainsString('ya está en la factura de remitos', (string) $segunda->json('message'));
        $this->assertEquals($contenedoras + 1, $this->cantidad_de_contenedoras(), 'Una sola contenedora nueva.');
        $this->assertEquals($comprobantes + 1, $this->cantidad_de_comprobantes(), 'Un solo comprobante nuevo.');
        $this->assertEquals(2, $this->arca->emisiones, 'ARCA recibio dos pedidos en total (R1 y R2), no tres.');
    }

    /**
     * Casos de elegibilidad de CA10 (cada uno es un motivo distinto de rechazo).
     *
     * @return array
     */
    public function casos_de_elegibilidad()
    {
        return [
            'remito de muestra'                 => ['muestra'],
            'remito anulado'                    => ['anulado'],
            'remito de otro cliente'            => ['otro_cliente'],
            'venta con CAE propio'              => ['venta_con_cae_propio'],
            'venta en una consolidacion viva'   => ['venta_consolidada'],
            'ventas en pesos y en dolares'      => ['monedas_mezcladas'],
            'lista vacia'                       => ['lista_vacia'],
            'remito de otro dueño'              => ['otro_duenio'],
        ];
    }

    /**
     * CA10: cada motivo de inelegibilidad responde con su mensaje, sin grabar nada (el remito de otro
     * dueño responde 404).
     *
     * @group remitos
     * @test
     * @dataProvider casos_de_elegibilidad
     * @param string $caso
     */
    public function test_elegibilidad($caso)
    {
        $e = $this->escenario_factura_de_remitos();

        if ($caso === 'muestra') {

            $muestra = $this->muestra_ok([[$e['c'], 1]], ['client_id' => $e['cliente']->id, 'address_id' => $e['d1']->id]);

            $this->assert_factura_rechazada($e['cliente'], [$muestra['id']], 'El remito N° '.$muestra['num'].' es de muestra: no se factura', 'Muestra');

            return;
        }

        if ($caso === 'anulado') {

            $remito = $this->remito_ok($e['v1'], [[$e['a'], 2]]);

            $this->anular_remito($remito['id'])->assertStatus(200);

            $this->assert_factura_rechazada($e['cliente'], [$remito['id']], 'El remito N° '.$remito['num'].' está anulado', 'Anulado');

            return;
        }

        if ($caso === 'otro_cliente') {

            $otro = $this->factura_cliente_nuevo('Almacén Norte');
            $venta_ajena = $this->venta_por_remitos([[$e['c'], 4, 50]], $otro);
            $remito_ajeno = $this->remito_ok($venta_ajena, [[$e['c'], 2]]);

            $this->assert_factura_rechazada($e['cliente'], [$e['r1']['id'], $remito_ajeno['id']], 'El remito N° '.$remito_ajeno['num'].' es de otro cliente', 'Otro cliente');

            return;
        }

        if ($caso === 'venta_con_cae_propio') {

            $this->facturar_venta_suelta($e['v1'])->assertSuccessful();

            $this->assertEquals(1, DB::table('afip_tickets')->where('sale_id', $e['v1']->id)->where('resultado', 'A')->count(), 'Precondicion: V1 quedo con su propio CAE.');

            $this->assert_factura_rechazada($e['cliente'], [$e['r1']['id']], 'La venta N° '.($e['v1']->num ?: $e['v1']->id).' ya tiene factura propia', 'Venta con CAE propio');

            return;
        }

        if ($caso === 'venta_consolidada') {

            $this->consolidar_ventas([$e['v2']->id], $e['cliente'])->assertStatus(201);

            $this->assertNotNull(Sale::find($e['v2']->id)->consolidacion_facturacion_id, 'Precondicion: V2 quedo dentro de una consolidacion.');

            $this->assert_factura_rechazada($e['cliente'], [$e['r2']['id']], 'La venta N° '.($e['v2']->num ?: $e['v2']->id).' ya está incluida en la consolidación', 'Venta consolidada');

            return;
        }

        if ($caso === 'monedas_mezcladas') {

            DB::table('sales')->where('id', $e['v2']->id)->update(['moneda_id' => 2, 'valor_dolar' => 1000]);

            $this->assert_factura_rechazada($e['cliente'], [$e['r1']['id'], $e['r2']['id']], 'la misma moneda', 'Pesos y dolares');

            return;
        }

        if ($caso === 'lista_vacia') {

            $contenedoras = $this->cantidad_de_contenedoras();

            $respuesta = $this->facturar_remitos($e['cliente'], []);

            $respuesta->assertStatus(422);

            $this->assertNotEmpty($respuesta->json('message'), 'La lista vacia explica por que.');
            $this->assertEquals($contenedoras, $this->cantidad_de_contenedoras());

            return;
        }

        /* Remito de otro dueño: 404 y nada grabado. */
        $otro_duenio = $this->remitos_otro_duenio();
        $remito_ajeno_id = $this->remitos_sembrar_remito_ajeno($otro_duenio, 9001);

        $contenedoras = $this->cantidad_de_contenedoras();

        $this->facturar_remitos($e['cliente'], [$e['r1']['id'], $remito_ajeno_id])->assertStatus(404);

        $this->assertEquals($contenedoras, $this->cantidad_de_contenedoras(), 'Otro dueño: no se creo nada.');
        $this->assertNull($this->contenedora_de_remito($e['r1']['id']), 'Otro dueño: R1 no queda tomado.');
    }

    /**
     * CA11: ARCA rechaza. Se fija como control lo que hace `POST sales/consolidar-facturacion` con el
     * mismo transporte (el status) y la factura de remitos responde igual: la contenedora existe con
     * comprobante `resultado 'R'` y sin CAE, R1 sigue tomado (no esta en `invoiceable`) y la respuesta
     * informa el rechazo. Si la contenedora se borra (se saca su comprobante rechazado y se borra la
     * venta), R1 vuelve a `invoiceable` y se puede facturar con ARCA autorizando.
     *
     * @group remitos
     * @test
     */
    public function test_arca_rechaza_y_contenedora_borrada()
    {
        $e = $this->escenario_factura_de_remitos();

        $this->arca->modo = 'rechazo';

        /* Control: lo que responde la consolidacion de siempre con ARCA rechazando. */
        $comun = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['c'], 2, 50]]);

        $control = $this->consolidar_ventas([$comun->id], $e['cliente']);

        $this->assertContains($control->getStatusCode(), [201, 422], 'Control: la consolidacion con rechazo responde 201 o 422.');

        $emisiones = $this->arca->emisiones;

        $this->assertEquals(1, $emisiones, 'Control: la consolidacion le pidio el CAE a ARCA una vez.');

        /* La factura de remitos con el mismo transporte. */
        $respuesta = $this->facturar_remitos($e['cliente'], [$e['r1']['id']]);

        $this->assertEquals($control->getStatusCode(), $respuesta->getStatusCode(), 'Mismo comportamiento que la consolidacion con rechazo de ARCA.');
        $this->assertEquals($emisiones + 1, $this->arca->emisiones, 'ARCA recibio el pedido de la factura de remitos.');

        $factura_id = $this->contenedora_de_remito($e['r1']['id']);

        $this->assertNotNull($factura_id, 'R1 queda tomado por la contenedora aunque ARCA rechace.');

        $tickets = DB::table('afip_tickets')->where('sale_id', $factura_id)->get();

        $this->assertCount(1, $tickets, 'La contenedora tiene su comprobante.');
        $this->assertEquals('R', $tickets[0]->resultado, 'Rechazado.');
        $this->assertEmpty($tickets[0]->cae, 'Sin CAE.');

        if ($respuesta->getStatusCode() === 201) {
            $this->assertEquals('R', $respuesta->json('model.afip_tickets.0.resultado'), 'La respuesta informa el rechazo en el comprobante.');
        } else {
            $this->assertNotEmpty($respuesta->json('message'), 'La respuesta informa el rechazo.');
        }

        $this->assertNotContains((int) $e['r1']['id'], $this->ids_de_remitos_facturables(), 'R1 no es facturable mientras la contenedora viva lo tenga.');

        /* Se borra la contenedora: primero su comprobante rechazado, despues la venta. */
        $this->deleteJson('api/afip-ticket/'.$tickets[0]->id)->assertStatus(200);
        $this->deleteJson('api/sale/'.$factura_id)->assertStatus(200);

        $this->assertNotNull(DB::table('sales')->where('id', $factura_id)->value('deleted_at'), 'Precondicion: la contenedora quedo borrada (soft delete).');

        $this->assertContains((int) $e['r1']['id'], $this->ids_de_remitos_facturables(), 'Con la contenedora borrada R1 vuelve a ser facturable.');

        $this->arca->modo = 'ok';

        $nueva = $this->factura_ok($e['cliente'], [$e['r1']['id']]);

        $this->assertNotEquals($factura_id, $nueva['id'], 'Una contenedora nueva.');
        $this->assertEquals($nueva['id'], $this->contenedora_de_remito($e['r1']['id']), 'R1 atado a la factura nueva.');
        $this->assertEquals([$e['a']->id => 6.0], $this->cantidad_facturada_de_remito($e['r1']['id']), 'La cantidad facturada se cuenta una vez.');
    }

    /**
     * CA12: con R1 facturado, anular R1 es 422 "El remito N° X está en la factura de remitos N° Y", borrar
     * V1 es 422 y V1 sigue, facturar V1 suelta (`POST api/afip-ticket`) es 422 "tiene remitos facturados"
     * sin crear comprobante y consolidar V1 es 422. Sin remitos facturados (V2) la venta sigue pudiendo
     * facturarse suelta como hoy y despues sus remitos no son elegibles.
     *
     * @group remitos
     * @test
     */
    public function test_guardas_sobre_lo_facturado()
    {
        $e = $this->escenario_factura_de_remitos();

        $factura = $this->factura_ok($e['cliente'], [$e['r1']['id']]);

        /* Anular el remito facturado. */
        $respuesta = $this->anular_remito($e['r1']['id']);

        $respuesta->assertStatus(422);

        $this->assertStringContainsString('El remito N° '.$e['r1']['num'].' está en la factura de remitos N° '.$factura['num'], (string) $respuesta->json('message'));
        $this->assertNull($this->remito_en_base($e['r1']['id'])->annulled_at, 'El remito sigue vigente.');

        /* Borrar la venta. */
        $this->deleteJson('api/sale/'.$e['v1']->id)->assertStatus(422);

        $this->assertNull(DB::table('sales')->where('id', $e['v1']->id)->value('deleted_at'), 'V1 sigue.');

        /* Facturar la venta suelta. */
        $tickets = DB::table('afip_tickets')->count();

        $suelta = $this->facturar_venta_suelta($e['v1']);

        $suelta->assertStatus(422);

        $this->assertStringContainsString('tiene remitos facturados', (string) $suelta->json('message'));
        $this->assertEquals(0, DB::table('afip_tickets')->where('sale_id', $e['v1']->id)->count(), 'No se creo comprobante para V1.');
        $this->assertEquals($tickets, DB::table('afip_tickets')->count(), 'Ningun comprobante nuevo.');

        /* Consolidar la venta entera. */
        $contenedoras = $this->cantidad_de_contenedoras();

        $this->consolidar_ventas([$e['v1']->id], $e['cliente'])->assertStatus(422);

        $this->assertEquals($contenedoras, $this->cantidad_de_contenedoras(), 'No se creo una consolidacion.');
        $this->assertNull(Sale::find($e['v1']->id)->consolidacion_facturacion_id, 'V1 no queda consolidada.');

        /* Sin remitos facturados, V2 se factura suelta como hoy (y sus remitos dejan de ser elegibles). */
        $this->facturar_venta_suelta($e['v2'])->assertSuccessful();

        $this->assertEquals(1, DB::table('afip_tickets')->where('sale_id', $e['v2']->id)->where('resultado', 'A')->count(), 'V2 quedo facturada suelta.');

        $this->assert_factura_rechazada($e['cliente'], [$e['r2']['id']], 'ya tiene factura propia', 'V2 facturada suelta');
    }
}
