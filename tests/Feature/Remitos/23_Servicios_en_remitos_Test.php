<?php

namespace Tests\Feature\Remitos;

use App\Http\Controllers\Pdf\DeliveryNotePdf;
use App\Models\DeliveryNoteItem;
use Illuminate\Support\Facades\DB;

/**
 * Servicios en remitos (mision soporte-t251-m88, ticket 251) - lo basico: aparecen, se remiten en partes,
 * se anulan y no se remite de mas (CA1 a CA5 del plan).
 *
 * Escenario F (`venta_f`): venta por remitos (endpoint real) de A 10 x $100, B 5 x $200, C 3 x $50 y el
 * servicio "Colocación zz" 500 x $10 (total $7.150), con la opcion `delivery_notes_include_services`
 * PRENDIDA. Pendiente inicial: A 10, B 5, C 3, servicio 500; `pending_amount` 518.
 *
 * Estos tests FALLAN hoy porque la columna de la opcion no existe y la API no devuelve `services` ni acepta
 * renglones `service_id`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Servicios_en_remitos_Test extends RemitosTestCase
{
    use ServiciosEnRemitosEscenarios;

    /**
     * Escenario F con la opcion prendida: devuelve `escenario_servicios()` mas la venta y el servicio.
     *
     * @return array  ['d1', 'a', 'b', 'c', 'cliente', 'venta', 'servicio']
     */
    protected function escenario_f_prendido()
    {
        $e = $this->escenario_servicios();

        $this->prender_remitir_servicios(1);

        $e['venta'] = $this->venta_f($e);
        $e['servicio'] = $this->servicios_creados['Colocación zz'];

        return $e;
    }

    /**
     * CA1: con la opcion prendida, `sale/{id}` trae los tres articulos (pendiente 10/5/3, igual que hoy) y
     * `services` con el servicio 500 pedido; `pending-sales` trae la venta con 518 unidades por entregar,
     * sus tres articulos y el servicio pendiente.
     *
     * @group remitos
     * @test
     */
    public function test_pendiente_y_remitir_muestran_articulos_y_servicios()
    {
        $e = $this->escenario_f_prendido();

        $this->assertEquals(7150.0, round((float) $e['venta']->total, 2), 'Precondicion: la venta F vale 7.150.');

        $respuesta = $this->getJson('api/delivery-notes/sale/'.$e['venta']->id);

        $respuesta->assertStatus(200);

        /* Articulos: igual que hoy. */
        $pendientes = $this->pendiente_de($e['venta']);

        $this->assertCount(3, $pendientes, 'Los articulos siguen siendo tres.');
        $this->assertEquals(10.0, $pendientes[$e['a']->id]['pending']);
        $this->assertEquals(5.0, $pendientes[$e['b']->id]['pending']);
        $this->assertEquals(3.0, $pendientes[$e['c']->id]['pending']);

        /* Servicios: una fila con lo pedido, nada remitido ni acreditado. */
        $servicios = (array) $respuesta->json('services');

        $this->assertCount(1, $servicios, '`services` trae el servicio de la venta (una sola fila).');
        $this->assertEquals($e['servicio']->id, (int) $servicios[0]['service_id']);
        $this->assertSame('Colocación zz', $servicios[0]['service_name']);
        $this->assertEquals(500.0, (float) $servicios[0]['ordered']);
        $this->assertEquals(0.0, (float) $servicios[0]['delivered']);
        $this->assertEquals(0.0, (float) $servicios[0]['credited']);
        $this->assertEquals(500.0, (float) $servicios[0]['pending']);
        $this->assertEquals(10.0, (float) $servicios[0]['price'], 'El precio es el ya guardado en la venta.');

        /* Pendientes de remitir: 518 = 18 de articulos + 500 del servicio. */
        $fila = $this->fila_de_pendientes($e['venta']);

        $this->assertNotNull($fila, 'La venta F tiene que figurar en pending-sales.');
        $this->assertEquals(518.0, (float) $fila['pending_amount']);
        $this->assertEquals(518.0, (float) $fila['ordered_amount']);
        $this->assertCount(3, $fila['items'], '`items` sigue siendo sólo de articulos.');

        $this->assertArrayHasKey('services', $fila, 'La venta pendiente trae sus servicios.');
        $this->assertCount(1, $fila['services']);
        $this->assertEquals($e['servicio']->id, (int) $fila['services'][0]['service_id']);
        $this->assertSame('Colocación zz', $fila['services'][0]['service_name']);
        $this->assertEquals(500.0, (float) $fila['services'][0]['pending']);
    }

    /**
     * CA2: remitir 200 de los 500 del servicio da 201, un renglon con `service_id` (sin articulo, sin costo y sin
     * movimiento de stock) a $10, y deja pendiente 300. A, B y C no se tocan: ni stock, ni movimientos, ni
     * cuenta corriente del cliente.
     *
     * @group remitos
     * @test
     */
    public function test_remito_parcial_de_servicio_deja_300_sin_stock_ni_cuenta()
    {
        $e = $this->escenario_f_prendido();

        $stock_antes = $this->servicios_stock_abc($e);
        $saldo_antes = $this->saldo_del_cliente($e['cliente']);
        $cuenta_antes = $this->movimientos_de_cuenta_de($e['cliente']);

        $this->assertEquals(0, $this->servicios_movimientos_de_stock_de($e['venta']), 'Precondicion: la venta por remitos no movio stock.');

        $remito = $this->remito_de_servicios_ok($e['venta'], [[$e['servicio'], 200]]);

        $renglones = $this->servicios_renglones_de_remito($remito['id']);

        $this->assertCount(1, $renglones, 'El remito tiene un solo renglon.');
        $this->assertEquals($e['servicio']->id, (int) $renglones[0]->service_id);
        $this->assertNull($renglones[0]->article_id, 'El renglon de servicio no lleva articulo.');
        $this->assertEquals(200.0, (float) $renglones[0]->amount);
        $this->assertEquals(10.0, (float) $renglones[0]->price, 'Precio de la venta (foto), nada nuevo.');
        $this->assertNull($renglones[0]->unit_cost, 'Un servicio no tiene costo de stock.');
        $this->assertNull($renglones[0]->stock_movement_id, 'Un servicio no mueve stock.');
        $this->assertNull($renglones[0]->annul_stock_movement_id);

        $this->assertEquals($e['servicio']->id, (int) $remito['items'][0]['service_id'], 'La respuesta del POST trae `service_id` en el renglon.');
        $this->assertNull($remito['items'][0]['article_id']);

        /* Pendiente: servicio 300; los articulos intactos. */
        $this->assertEquals(300.0, $this->servicio_pendiente($e['venta'], $e['servicio']));

        $pendientes = $this->pendiente_de($e['venta']);

        $this->assertEquals(10.0, $pendientes[$e['a']->id]['pending']);
        $this->assertEquals(5.0, $pendientes[$e['b']->id]['pending']);
        $this->assertEquals(3.0, $pendientes[$e['c']->id]['pending']);

        $fila = $this->fila_de_pendientes($e['venta']);

        $this->assertEquals(318.0, (float) $fila['pending_amount'], '18 de articulos + 300 del servicio.');

        /* Sin stock, sin movimientos y sin plata. */
        $this->assertEquals(0, $this->servicios_movimientos_de_stock_de($e['venta']), 'Remitir un servicio no crea movimientos de stock.');
        $this->assertEquals($stock_antes, $this->servicios_stock_abc($e), 'El stock de A, B y C no cambia.');
        $this->assertEquals($saldo_antes, $this->saldo_del_cliente($e['cliente']), 'El saldo del cliente no cambia.');
        $this->assertEquals($cuenta_antes, $this->movimientos_de_cuenta_de($e['cliente']), 'No hay movimientos de cuenta corriente nuevos.');
    }

    /**
     * CA2: el listado de remitos trae el renglon de servicio con su nombre (`service.name`) y sin articulo, y
     * el PDF lo nombra con `DeliveryNotePdf::item_name`.
     *
     * @group remitos
     * @test
     */
    public function test_listado_trae_el_nombre_del_servicio()
    {
        $e = $this->escenario_f_prendido();

        $remito = $this->remito_de_servicios_ok($e['venta'], [[$e['servicio'], 200]]);

        $listado = $this->remito_del_listado($remito['id']);

        $this->assertNotNull($listado, 'El remito tiene que figurar en GET api/delivery-notes.');
        $this->assertCount(1, $listado['items']);
        $this->assertEquals($e['servicio']->id, (int) $listado['items'][0]['service_id']);
        $this->assertNull($listado['items'][0]['article_id']);
        $this->assertSame('Colocación zz', $listado['items'][0]['service']['name'], 'El listado trae el nombre del servicio.');

        /* Nombre del renglon en el PDF (sale de `item_name`, que mira el articulo o el servicio). */
        $item = DeliveryNoteItem::with('article', 'service')->where('delivery_note_id', $remito['id'])->first();

        $this->assertNotNull($item);
        $this->assertSame('Colocación zz', DeliveryNotePdf::item_name($item), 'El PDF nombra el renglon con el servicio.');
    }

    /**
     * CA3: remitir todo (A 10, B 5, C 3 y el servicio 500) saca la venta de pendientes de remitir; en `sale/{id}`
     * todo queda en 0 y el stock baja sólo A -10, B -5 y C -3. Lo mismo remitiendo el servicio en dos remitos
     * (200 y 300).
     *
     * @group remitos
     * @test
     */
    public function test_remito_total_saca_la_venta_de_pendientes()
    {
        $e = $this->escenario_f_prendido();

        $stock_inicial = $this->servicios_stock_abc($e);

        /* Un solo remito con todo. */
        $this->remito_de_servicios_ok($e['venta'], [[$e['a'], 10], [$e['b'], 5], [$e['c'], 3], [$e['servicio'], 500]]);

        $this->assertNull($this->fila_de_pendientes($e['venta']), 'La venta entregada completa no figura en pending-sales.');

        foreach ($this->pendiente_de($e['venta']) as $fila) {
            $this->assertEquals(0.0, $fila['pending'], 'Ningun articulo queda pendiente.');
        }

        $this->assertEquals(0.0, $this->servicio_pendiente($e['venta'], $e['servicio']), 'El servicio no queda pendiente.');

        $this->assertEquals(
            ['a' => $stock_inicial['a'] - 10, 'b' => $stock_inicial['b'] - 5, 'c' => $stock_inicial['c'] - 3],
            $this->servicios_stock_abc($e),
            'El stock baja sólo por los articulos.'
        );
        $this->assertEquals(3, $this->servicios_movimientos_de_stock_de($e['venta']), 'Tres movimientos (A, B y C): el servicio no crea ninguno.');

        /* Otra venta: el servicio en dos remitos (200 + 300) junto con los articulos. */
        $segunda = $this->venta_f($e);

        $this->remito_de_servicios_ok($segunda, [[$e['a'], 10], [$e['b'], 5], [$e['c'], 3], [$e['servicio'], 200]]);

        $this->assertNotNull($this->fila_de_pendientes($segunda), 'Con 300 del servicio por remitir sigue pendiente.');
        $this->assertEquals(300.0, (float) $this->fila_de_pendientes($segunda)['pending_amount'], 'Sólo queda el servicio.');

        $this->remito_de_servicios_ok($segunda, [[$e['servicio'], 300]]);

        $this->assertNull($this->fila_de_pendientes($segunda), 'Remitido todo en dos partes: la venta sale de pendientes.');
        $this->assertEquals(0.0, $this->servicio_pendiente($segunda, $e['servicio']));
    }

    /**
     * CA4: anular el remito de 200 devuelve la cantidad a pendiente (500), sin crear movimientos de stock y con
     * el renglon sin movimiento de anulacion. Un remito mixto (A 2 + servicio 100) anulado repone sólo A.
     *
     * @group remitos
     * @test
     */
    public function test_anular_devuelve_el_servicio_a_pendiente_sin_mover_stock()
    {
        $e = $this->escenario_f_prendido();

        $remito = $this->remito_de_servicios_ok($e['venta'], [[$e['servicio'], 200]]);

        $this->assertEquals(300.0, $this->servicio_pendiente($e['venta'], $e['servicio']), 'Precondicion: pendiente 300.');

        $anulado = $this->anular_remito($remito['id']);

        $anulado->assertStatus(200);

        $this->assertNotNull($this->remito_en_base($remito['id'])->annulled_at, 'El remito queda anulado.');
        $this->assertEquals(500.0, $this->servicio_pendiente($e['venta'], $e['servicio']), 'Anular devuelve el servicio a pendiente.');
        $this->assertEquals(0, $this->servicios_movimientos_de_stock_de($e['venta']), 'Anular un remito de servicio no crea movimientos.');

        $renglones = $this->servicios_renglones_de_remito($remito['id']);

        $this->assertNull($renglones[0]->annul_stock_movement_id, 'El renglon de servicio no tiene movimiento de anulacion.');
        $this->assertEquals(518.0, (float) $this->fila_de_pendientes($e['venta'])['pending_amount'], 'Vuelve a 518 por entregar.');

        /* Remito mixto: el articulo repone stock; el servicio no mueve nada. */
        $stock_antes = $this->servicios_stock_abc($e);

        $mixto = $this->remito_de_servicios_ok($e['venta'], [[$e['a'], 2], [$e['servicio'], 100]]);

        $this->assertEquals($stock_antes['a'] - 2, $this->servicios_stock_abc($e)['a'], 'Precondicion: A baja 2.');
        $this->assertEquals(1, $this->servicios_movimientos_de_stock_de($e['venta']), 'Un movimiento (el de A).');

        $this->anular_remito($mixto['id'])->assertStatus(200);

        $this->assertEquals($stock_antes, $this->servicios_stock_abc($e), 'Anular repone A y nada mas.');
        $this->assertEquals(2, $this->servicios_movimientos_de_stock_de($e['venta']), 'Remito y anulacion de A: el servicio no suma movimientos.');
        $this->assertEquals(500.0, $this->servicio_pendiente($e['venta'], $e['servicio']), 'El servicio vuelve a 500.');
        $this->assertEquals(10.0, $this->pendiente_de($e['venta'])[$e['a']->id]['pending'], 'A vuelve a 10.');
    }

    /**
     * CA5: no se remite mas que el pendiente del servicio. 501 con pendiente 500 es 422 con el mensaje exacto;
     * tras remitir 200, 301 es 422 ("quedan 300"); dos renglones del mismo servicio (150 + 151) suman 301 y
     * tambien fallan. En todos los casos no se crea remito ni se mueve stock.
     *
     * @group remitos
     * @test
     */
    public function test_no_se_remite_de_mas_del_servicio()
    {
        $e = $this->escenario_f_prendido();

        $stock_antes = $this->servicios_stock_abc($e);
        $remitos_antes = $this->cantidad_de_remitos();

        $exceso = $this->emitir_remito_de_servicios($e['venta'], [[$e['servicio'], 501]]);

        $exceso->assertStatus(422);
        $this->assertSame('Del servicio Colocación zz quedan 500 por remitir y el remito lleva 501', $exceso->json('message'));
        $this->assertEquals($remitos_antes, $this->cantidad_de_remitos(), 'No se creo ningun remito.');

        /* Mezclado con un articulo valido: todo o nada (misma transaccion). */
        $mezclado = $this->emitir_remito_de_servicios($e['venta'], [[$e['a'], 1], [$e['servicio'], 501]]);

        $mezclado->assertStatus(422);
        $this->assertEquals($remitos_antes, $this->cantidad_de_remitos(), 'El articulo valido tampoco se remitio.');
        $this->assertEquals($stock_antes, $this->servicios_stock_abc($e), 'El stock no cambia.');

        /* Despues de remitir 200 quedan 300. */
        $this->remito_de_servicios_ok($e['venta'], [[$e['servicio'], 200]]);

        $remitos_antes = $this->cantidad_de_remitos();

        $segundo = $this->emitir_remito_de_servicios($e['venta'], [[$e['servicio'], 301]]);

        $segundo->assertStatus(422);
        $this->assertSame('Del servicio Colocación zz quedan 300 por remitir y el remito lleva 301', $segundo->json('message'));

        /* Dos renglones del mismo servicio: se suman. */
        $doble = $this->emitir_remito_de_servicios($e['venta'], [[$e['servicio'], 150], [$e['servicio'], 151]]);

        $doble->assertStatus(422);
        $this->assertSame('Del servicio Colocación zz quedan 300 por remitir y el remito lleva 301', $doble->json('message'));

        $this->assertEquals($remitos_antes, $this->cantidad_de_remitos(), 'Ningun remito nuevo.');
        $this->assertEquals(300.0, $this->servicio_pendiente($e['venta'], $e['servicio']), 'El pendiente no se movio.');

        /* Remitir justo el pendiente sale bien. */
        $this->remito_de_servicios_ok($e['venta'], [[$e['servicio'], 150], [$e['servicio'], 150]]);

        $this->assertEquals(0.0, $this->servicio_pendiente($e['venta'], $e['servicio']));
    }

    /**
     * CA5: un servicio que no es de la venta, una muestra con servicio y un renglon con articulo Y servicio son
     * 422 con su mensaje, y no se crea nada.
     *
     * @group remitos
     * @test
     */
    public function test_servicio_ajeno_muestra_con_servicio_y_renglon_doble_son_422()
    {
        $e = $this->escenario_f_prendido();

        $mensajes = $this->servicios_mensajes();
        $remitos_antes = $this->cantidad_de_remitos();

        /* Servicio de otra venta / sin vender. */
        $ajeno = $this->servicio_propio('Flete zz', 30);

        $respuesta = $this->emitir_remito_de_servicios($e['venta'], [[$ajeno, 1]]);

        $respuesta->assertStatus(422);
        $this->assertSame('El servicio Flete zz no está en la venta.', $respuesta->json('message'));

        /* Muestra con servicio. */
        $muestra = $this->postJson('api/delivery-notes', [
            'type'           => 'sample',
            'client_token'   => 'zz-token-'.uniqid(),
            'client_id'      => $e['cliente']->id,
            'recipient_name' => 'Heladería Sur',
            'address_id'     => $e['d1']->id,
            'items'          => $this->servicios_renglones_payload([[$e['servicio'], 1]]),
        ]);

        $muestra->assertStatus(422);
        $this->assertSame($mensajes['muestra_con_servicio'], $muestra->json('message'));

        /* Renglon con articulo y servicio a la vez. */
        $los_dos = $this->postJson('api/delivery-notes', [
            'sale_id'      => $e['venta']->id,
            'type'         => 'delivery',
            'client_token' => 'zz-token-'.uniqid(),
            'items'        => [['article_id' => $e['a']->id, 'service_id' => $e['servicio']->id, 'amount' => 1]],
        ]);

        $los_dos->assertStatus(422);
        $this->assertSame($mensajes['los_dos'], $los_dos->json('message'));

        /* Renglon sin articulo ni servicio: el mismo 422 de hoy. */
        $ninguno = $this->postJson('api/delivery-notes', [
            'sale_id'      => $e['venta']->id,
            'type'         => 'delivery',
            'client_token' => 'zz-token-'.uniqid(),
            'items'        => [['amount' => 1]],
        ]);

        $ninguno->assertStatus(422);
        $this->assertSame($mensajes['ninguno'], $ninguno->json('message'));

        $this->assertEquals($remitos_antes, $this->cantidad_de_remitos(), 'No se creo ningun remito.');
        $this->assertEquals(0, DB::table('delivery_note_items')->whereNotNull('service_id')->count(), 'Ni renglones de servicio.');
    }
}
