<?php

namespace Tests\Feature\Remitos;

use App\Http\Controllers\Helpers\contabilidad\asientos\generators\CostOfSalesCalculator;
use App\Http\Controllers\Pdf\DeliveryNotePdf;
use App\Models\DeliveryNoteItem;
use App\Models\ExtencionEmpresa;
use App\Models\Service;
use Illuminate\Support\Facades\DB;

/**
 * Servicios en remitos (mision soporte-t251-m88, ticket 251) - la opcion apagada deja todo como hoy, la opcion
 * prendida no cambia lo que no es servicio, y la factura de remitos no se mueve (CA6 del plan).
 *
 * Estos tests son en buena parte de REGRESION ("igual que hoy"): lo que verifican de la salida actual pasa
 * antes y despues de la implementacion. Los que arman la opcion o leen la columna nueva fallan hoy porque
 * `users.delivery_notes_include_services` y `delivery_note_items.service_id` no existen.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Servicios_en_remitos_opcion_apagada_y_factura_Test extends RemitosTestCase
{
    use ServiciosEnRemitosEscenarios;
    use FacturaDeRemitosEscenarios;

    /**
     * Claves que hoy trae cada venta de `pending-sales`, ordenadas.
     *
     * @return array
     */
    protected function claves_de_venta_pendiente()
    {
        $claves = ['sale_id', 'num', 'client_id', 'client_name', 'created_at', 'ordered_amount', 'pending_amount', 'items'];

        sort($claves);

        return $claves;
    }

    /**
     * Le da al dueño la extension `formulas_produccion` (la crea en el catalogo si falta) para leer los pedidos
     * pendientes de Produccion.
     *
     * @return void
     */
    protected function dar_extencion_formulas()
    {
        $extencion = ExtencionEmpresa::where('slug', 'formulas_produccion')->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'formulas_produccion', 'name' => 'Fórmulas y producción']);
        }

        $this->usuario()->extencions()->syncWithoutDetaching([$extencion->id]);
    }

    /**
     * CA6: la opcion nace apagada (0 en un dueño recien creado). Con la venta F (servicio de 500) y la opcion
     * apagada, `sale/{id}` NO trae la clave `services` y sus `items` son los tres articulos de siempre;
     * `pending-sales` trae 18 pedidas y 18 por entregar, sin servicios y con exactamente las claves de hoy.
     *
     * @group remitos
     * @test
     */
    public function test_apagada_por_defecto_salida_identica()
    {
        $otro = $this->remitos_otro_duenio();

        $this->assertEquals(0, $this->servicios_opcion_guardada($otro), 'Un dueño nuevo nace con la opcion apagada.');
        $this->assertEquals(0, $this->servicios_opcion_guardada(), 'El dueño del fixture tambien.');

        $e = $this->escenario_servicios();
        $venta = $this->venta_f($e);

        $respuesta = $this->getJson('api/delivery-notes/sale/'.$venta->id);

        $respuesta->assertStatus(200);

        $this->assertArrayNotHasKey('services', $respuesta->json(), 'Apagada, `sale/{id}` no trae la clave `services`.');
        $this->assertCount(3, $respuesta->json('items'), 'Los items son los tres articulos.');

        foreach ($respuesta->json('items') as $item) {
            $this->assertArrayNotHasKey('service_id', $item);
            $this->assertNotNull($item['article_id']);
        }

        $pendientes = $this->pendiente_de($venta);

        $this->assertEquals(10.0, $pendientes[$e['a']->id]['pending']);
        $this->assertEquals(5.0, $pendientes[$e['b']->id]['pending']);
        $this->assertEquals(3.0, $pendientes[$e['c']->id]['pending']);

        $fila = $this->fila_de_pendientes($venta);

        $this->assertNotNull($fila);
        $this->assertEquals(18.0, (float) $fila['ordered_amount']);
        $this->assertEquals(18.0, (float) $fila['pending_amount']);
        $this->assertCount(3, $fila['items']);

        $claves = array_keys($fila);

        sort($claves);

        $this->assertSame($this->claves_de_venta_pendiente(), $claves, 'Apagada, la venta pendiente trae exactamente las claves de hoy.');
    }

    /**
     * CA6: con la opcion apagada, remitir un servicio es 422 con el mensaje del plan y no se crea nada; remitir
     * articulos sigue funcionando.
     *
     * @group remitos
     * @test
     */
    public function test_apagada_rechaza_remitir_servicio()
    {
        $e = $this->escenario_servicios();
        $venta = $this->venta_f($e);
        $servicio = $this->servicios_creados['Colocación zz'];

        $remitos_antes = $this->cantidad_de_remitos();

        $respuesta = $this->emitir_remito_de_servicios($venta, [[$servicio, 200]]);

        $respuesta->assertStatus(422);
        $this->assertSame($this->servicios_mensajes()['apagado'], $respuesta->json('message'));
        $this->assertEquals($remitos_antes, $this->cantidad_de_remitos(), 'No se creo ningun remito.');
        $this->assertEquals(0, DB::table('delivery_note_items')->whereNotNull('service_id')->count(), 'Ni renglones de servicio.');

        /* Mezclado con un articulo: tambien se rechaza entero. */
        $mezclado = $this->emitir_remito_de_servicios($venta, [[$e['a'], 2], [$servicio, 200]]);

        $mezclado->assertStatus(422);
        $this->assertEquals($remitos_antes, $this->cantidad_de_remitos(), 'El articulo tampoco se remito.');
        $this->assertEquals(0, $this->servicios_movimientos_de_stock_de($venta), 'Sin movimientos de stock.');

        /* Control: remitir articulos funciona como siempre. */
        $this->remito_ok($venta, [[$e['a'], 2]]);

        $this->assertEquals(8.0, $this->pendiente_de($venta)[$e['a']->id]['pending'], 'El articulo se remite igual.');
    }

    /**
     * CA6: con la opcion prendida y una venta SIN servicios, la salida es la de la opcion apagada: `sale/{id}`
     * trae `services` vacio y los mismos `items`; `pending-sales` es la misma (salvo la clave `services`); un
     * remito de sólo articulos guarda los mismos renglones (articulo, cantidad, precio y costo, con
     * `service_id` null) y el PDF da el mismo nombre.
     *
     * @group remitos
     * @test
     */
    public function test_prendida_sin_servicios_igual_que_apagada()
    {
        $e = $this->escenario_servicios();

        /* Opcion APAGADA. */
        $venta_apagada = $this->venta_por_remitos([[$e['a'], 10, 100], [$e['b'], 5, 200]], $e['cliente']);

        $sale_apagada = $this->getJson('api/delivery-notes/sale/'.$venta_apagada->id)->json();
        $fila_apagada = $this->fila_de_pendientes($venta_apagada);
        $remito_apagado = $this->remito_ok($venta_apagada, [[$e['a'], 4]]);

        /* Opcion PRENDIDA con una venta identica. */
        $this->prender_remitir_servicios(1);

        $venta_prendida = $this->venta_por_remitos([[$e['a'], 10, 100], [$e['b'], 5, 200]], $e['cliente']);

        $sale_prendida = $this->getJson('api/delivery-notes/sale/'.$venta_prendida->id)->json();
        $fila_prendida = $this->fila_de_pendientes($venta_prendida);

        $this->assertArrayHasKey('services', $sale_prendida, 'Prendida, `sale/{id}` trae `services`.');
        $this->assertSame([], $sale_prendida['services'], 'Sin servicios en la venta: lista vacia.');
        $this->assertEquals($sale_apagada['items'], $sale_prendida['items'], 'Los items son identicos con la opcion prendida.');

        unset($fila_prendida['services']);

        $this->assertEquals(
            array_diff_key($fila_apagada, ['sale_id' => 1, 'num' => 1, 'created_at' => 1]),
            array_diff_key($fila_prendida, ['sale_id' => 1, 'num' => 1, 'created_at' => 1]),
            'La venta pendiente es la misma con la opcion prendida.'
        );
        $this->assertEquals(15.0, (float) $fila_prendida['pending_amount']);

        /* Remito de sólo articulos: mismos renglones. */
        $remito_prendido = $this->remito_ok($venta_prendida, [[$e['a'], 4]]);

        $renglones_apagado = $this->servicios_renglones_de_remito($remito_apagado['id']);
        $renglones_prendido = $this->servicios_renglones_de_remito($remito_prendido['id']);

        $this->assertCount(1, $renglones_apagado);
        $this->assertCount(1, $renglones_prendido);

        foreach (['article_id', 'amount', 'price', 'unit_cost'] as $campo) {
            $this->assertEquals($renglones_apagado[0]->$campo, $renglones_prendido[0]->$campo, 'Mismo '.$campo.' en el renglon.');
        }

        $this->assertNull($renglones_prendido[0]->service_id, 'El renglon de articulo no lleva servicio.');
        $this->assertNotNull($renglones_prendido[0]->stock_movement_id, 'El articulo sigue moviendo stock.');

        $item_apagado = DeliveryNoteItem::with('article', 'service')->find($renglones_apagado[0]->id);
        $item_prendido = DeliveryNoteItem::with('article', 'service')->find($renglones_prendido[0]->id);

        $this->assertSame($e['a']->name, DeliveryNotePdf::item_name($item_apagado));
        $this->assertSame(DeliveryNotePdf::item_name($item_apagado), DeliveryNotePdf::item_name($item_prendido), 'El PDF da el mismo nombre.');
    }

    /**
     * CA6: un remito con servicio emitido con la opcion prendida sigue en el listado (con su servicio y su
     * nombre), se puede ver y se anula OK despues de apagar la opcion; el pendiente de pending-sales vuelve a
     * contar sólo articulos.
     *
     * @group remitos
     * @test
     */
    public function test_remito_historico_con_servicio_tras_apagar_se_lista_y_anula()
    {
        $e = $this->escenario_servicios();

        $this->prender_remitir_servicios(1);

        $venta = $this->venta_f($e);
        $servicio = $this->servicios_creados['Colocación zz'];

        $remito = $this->remito_de_servicios_ok($venta, [[$e['a'], 2], [$servicio, 200]]);

        $this->prender_remitir_servicios(0);

        $listado = $this->remito_del_listado($remito['id']);

        $this->assertNotNull($listado, 'El remito historico sigue en el listado.');
        $this->assertCount(2, $listado['items']);

        $de_servicio = null;

        foreach ($listado['items'] as $item) {
            if (!empty($item['service_id'])) {
                $de_servicio = $item;
            }
        }

        $this->assertNotNull($de_servicio, 'El renglon de servicio sigue listandose.');
        $this->assertSame('Colocación zz', $de_servicio['service']['name']);
        $this->assertEquals(200.0, (float) $de_servicio['amount']);

        $this->getJson('api/delivery-notes/'.$remito['id'])->assertStatus(200);

        /* Apagada, pending-sales cuenta sólo articulos: 8 (A) + 5 + 3. */
        $fila = $this->fila_de_pendientes($venta);

        $this->assertEquals(16.0, (float) $fila['pending_amount'], 'Apagada, sólo cuentan los articulos (A 8, B 5, C 3).');
        $this->assertArrayNotHasKey('services', $fila);

        /* Anular anda igual, con la opcion apagada. */
        $this->anular_remito($remito['id'])->assertStatus(200);

        $this->assertNotNull($this->remito_en_base($remito['id'])->annulled_at);
        $this->assertEquals(10.0, $this->pendiente_de($venta)[$e['a']->id]['pending'], 'A vuelve a 10.');

        /* Prendiendola de nuevo, el servicio vuelve a estar pendiente de 500. */
        $this->prender_remitir_servicios(1);

        $this->assertEquals(500.0, $this->servicio_pendiente($venta, $servicio), 'El servicio vuelve a 500 tras anular.');
    }

    /**
     * CA6: una venta con servicio que NO se entrega por remitos no aparece en pendientes de remitir, ni con la
     * opcion prendida ni apagada; y los pedidos pendientes de Produccion son los mismos con la opcion prendida
     * que apagada (sólo articulos).
     *
     * @group remitos
     * @test
     */
    public function test_venta_sin_remitos_no_aparece_y_produccion_igual()
    {
        $e = $this->escenario_servicios();

        $this->dar_extencion_formulas();

        $comun = $this->venta_por_remitos_con_servicios([[$e['a'], 4, 100]], [['Colocación zz', 500, 10]], $e['cliente'], ['uses_delivery_notes' => 0]);
        $por_remitos = $this->venta_f($e);

        /* Opcion apagada. */
        $this->assertNull($this->fila_de_pendientes($comun), 'Apagada: la venta comun no aparece.');
        $this->assertNotNull($this->fila_de_pendientes($por_remitos));

        $produccion_apagada = $this->getJson('api/production-plans/pending-orders');

        $produccion_apagada->assertStatus(200);

        /* Opcion prendida. */
        $this->prender_remitir_servicios(1);

        $this->assertNull($this->fila_de_pendientes($comun), 'Prendida: la venta comun tampoco aparece.');
        $this->assertEquals(518.0, (float) $this->fila_de_pendientes($por_remitos)['pending_amount']);

        $produccion_prendida = $this->getJson('api/production-plans/pending-orders');

        $produccion_prendida->assertStatus(200);

        $this->assertEquals($produccion_apagada->json('sales'), $produccion_prendida->json('sales'), 'Produccion devuelve lo mismo con la opcion prendida.');

        $ids = [];

        foreach ($produccion_prendida->json('sales') as $venta) {
            $ids[] = (int) $venta['sale_id'];

            foreach ($venta['items'] as $item) {
                $this->assertNotEmpty($item['article_id'], 'Produccion sólo ve articulos.');
                $this->assertArrayNotHasKey('service_id', $item);
            }

            $this->assertEquals(18.0, (float) $venta['pending_amount'], 'Produccion cuenta sólo las 18 unidades de articulos.');
        }

        $this->assertContains((int) $por_remitos->id, $ids, 'La venta por remitos esta en Produccion.');
        $this->assertNotContains((int) $comun->id, $ids, 'La venta comun no.');
    }

    /**
     * CA6, factura de remitos (venta A 5 x $100 + Flete 1 x $300): con la opcion prendida y el remito 1 = A 2 +
     * Flete 1, la vista previa es la misma que con la opcion apagada y el remito A 2: A 2 x 100 y el flete de
     * $300 una vez, total $500. Facturado, el remito 1 queda `invoiced_services` 1 y el renglon del servicio
     * `invoiced_amount` 0; el remito 2 (A 3) se factura a $300 sin flete.
     *
     * @group remitos
     * @test
     */
    public function test_factura_de_remitos_con_servicio_remitido_igual_que_hoy()
    {
        $e = $this->escenario_factura_sin_ventas();

        /* Opcion APAGADA: remito de A 2. */
        $venta_apagada = $this->venta_por_remitos_con_servicio([[$e['a'], 5, 100]], 300, $e['cliente']);
        $remito_apagado = $this->remito_ok($venta_apagada, [[$e['a'], 2]]);

        $previa_apagada = $this->vista_previa_de_factura($e['cliente'], [$remito_apagado['id']]);

        $previa_apagada->assertStatus(200);

        /* Opcion PRENDIDA: remito de A 2 + Flete 1. */
        $this->prender_remitir_servicios(1);

        $venta = $this->venta_por_remitos_con_servicio([[$e['a'], 5, 100]], 300, $e['cliente']);
        $flete = Service::where('name', 'Flete zz remitos')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($flete);

        $remito_1 = $this->remito_de_servicios_ok($venta, [[$e['a'], 2], [$flete, 1]]);

        $previa = $this->vista_previa_de_factura($e['cliente'], [$remito_1['id']]);

        $previa->assertStatus(200);

        $this->assertEquals($previa_apagada->json('items'), $previa->json('items'), 'Mismos renglones de articulo que con la opcion apagada.');
        $this->assertCount(1, $previa->json('items'));
        $this->assertEquals(2.0, (float) $previa->json('items.0.amount'));
        $this->assertEquals(100.0, (float) $previa->json('items.0.price'));
        $this->assertCount(1, $previa->json('services'), 'El flete sale una sola vez.');
        $this->assertSame('Flete zz remitos', $previa->json('services.0.name'));
        $this->assertEquals(300.0, (float) $previa->json('services.0.price'));
        $this->assertEquals(500.0, (float) $previa->json('total'), 'A 2 x 100 + flete 300.');
        $this->assertEquals((float) $previa_apagada->json('total'), (float) $previa->json('total'), 'El mismo total que apagada.');

        /* Facturado: servicios marcados, el renglon del servicio sin cantidad facturada. */
        $factura = $this->factura_ok($e['cliente'], [$remito_1['id']]);

        $this->assertEqualsWithDelta(500, (float) $this->venta_en_base($factura['id'])->total, 0.005, 'La factura vale 500.');
        $this->assertEquals(1, (int) $this->remito_en_base($remito_1['id'])->invoiced_services, 'El remito 1 lleva el servicio.');
        $this->assertEquals(1, DB::table('sale_service')->where('sale_id', $factura['id'])->count(), 'La factura lleva el flete una vez.');

        $renglon_servicio = DB::table('delivery_note_items')->where('delivery_note_id', $remito_1['id'])->where('service_id', $flete->id)->first();

        $this->assertNotNull($renglon_servicio);
        $this->assertEquals(0.0, (float) $renglon_servicio->invoiced_amount, 'El renglon del servicio no suma cantidad facturada.');

        $renglon_articulo = DB::table('delivery_note_items')->where('delivery_note_id', $remito_1['id'])->where('article_id', $e['a']->id)->first();

        $this->assertEquals(2.0, (float) $renglon_articulo->invoiced_amount, 'A se facturo 2.');

        /* El remito 2 (A 3) se factura a 300 sin flete. */
        $remito_2 = $this->remito_ok($venta, [[$e['a'], 3]]);
        $segunda = $this->factura_ok($e['cliente'], [$remito_2['id']]);

        $this->assertEqualsWithDelta(300, (float) $this->venta_en_base($segunda['id'])->total, 0.005, 'A 3 x 100, sin flete.');
        $this->assertEquals(0, (int) $this->remito_en_base($remito_2['id'])->invoiced_services);
        $this->assertEquals(0, DB::table('sale_service')->where('sale_id', $segunda['id'])->count(), 'La segunda factura no lleva el flete.');
    }

    /**
     * CA6: el costo de ventas por remitos (`CostOfSalesCalculator::for_sale_by_delivery_notes`) es el mismo
     * antes y despues de emitir un remito de sólo servicio.
     *
     * @group remitos
     * @test
     */
    public function test_costo_de_ventas_no_cambia_por_remito_de_servicio()
    {
        $e = $this->escenario_servicios();

        $this->prender_remitir_servicios(1);

        $venta = $this->venta_f($e);
        $servicio = $this->servicios_creados['Colocación zz'];

        $this->remito_ok($venta, [[$e['a'], 4]]);

        $costo_antes = CostOfSalesCalculator::for_sale_by_delivery_notes($venta->id, $this->usuario()->id);

        $this->assertGreaterThan(0, $costo_antes, 'Precondicion: A 4 remitido tiene costo.');

        $this->remito_de_servicios_ok($venta, [[$servicio, 200]]);

        $costo_despues = CostOfSalesCalculator::for_sale_by_delivery_notes($venta->id, $this->usuario()->id);

        $this->assertEquals($costo_antes, $costo_despues, 'Un remito de servicio no cambia el costo de ventas.');
    }
}
