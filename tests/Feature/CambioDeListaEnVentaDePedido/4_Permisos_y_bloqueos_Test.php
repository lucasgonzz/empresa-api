<?php

namespace Tests\Feature\CambioDeListaEnVentaDePedido;

use App\Models\AfipTicket;
use App\Models\Caja;
use App\Models\Combo;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * Misión soporte-t205-m68, CA5, CA6 y CA7: permisos, ventas bloqueadas y alcance de la acción en el
 * SERVIDOR (el pedido dice «respetando sus permisos y bloqueos también en el servidor»).
 *
 * CONTRATO (PLAN §2.5 B): con `cambio_de_lista_de_precios: true`
 *  - 409 de siempre si la venta no se puede editar (CAE, cerrada, caja): corre ANTES y no cambia;
 *  - 403 `{sin_permiso: true, motivo: "cambio_de_lista"}` si el usuario no es administrador y le
 *    falta `sale.update` o tiene `vender.prohibir_camibar_lista_de_precios`;
 *  - 422 `motivo: "cambio_de_lista"` si la venta no es de un pedido web, si falta una lista del
 *    negocio o si un renglón es un combo o una variante ajena.
 *  Cada rechazo deja la venta, la cuenta corriente, el stock y el pedido IDÉNTICOS.
 *
 * ESTADO ESPERADO ANTES DE IMPLEMENTAR:
 *  - ROJO: test_empleado_sin_sale_update_403, test_empleado_con_prohibicion_403, test_venta_sin_pedido_422,
 *    test_lista_faltante_o_ajena_422 (el caso de la lista ajena y el de la clave sin lista), test_combo_bloquea,
 *    test_variante_ajena_bloquea. Hoy la API ignora la clave y guarda con 200.
 *  - VERDE, GUARDIAS: test_empleado_con_permiso_200, test_empleado_admin_access_200 (la implementación no
 *    puede bloquear a quien sí puede), test_venta_con_caja_409, test_venta_cerrada_409,
 *    test_venta_facturada_409 (el 409 ya existe; fijan que la clave nueva no lo saltea) y el caso
 *    «price_type_id null» de test_lista_faltante_o_ajena_422, que hoy ya da 422 por la lista obligatoria.
 *
 * @group cambio_de_lista
 */
class Permisos_y_bloqueos_Test extends CambioDeListaTestCase
{
    /**
     * El PUT que pasa la venta a MAYORISTA con la clave nueva (los precios de CA2).
     *
     * @param  array  $overrides
     * @return \Illuminate\Testing\TestResponse
     */
    protected function put_a_mayorista($overrides = [])
    {
        return $this->put_venta($this->venta, $this->payload_de_cambio(
            $this->mayorista,
            self::A_EN_MAY,
            self::B_EN_MAY,
            self::TOTAL_EN_MAY,
            $overrides
        ));
    }

    // ------------------------------------------------------------------------------------------
    // CA5 — permisos
    // ------------------------------------------------------------------------------------------

    /**
     * CA5: un empleado SIN `sale.update` recibe 403 con `sin_permiso`. Nada cambia.
     *
     * @test
     */
    public function test_empleado_sin_sale_update_403()
    {
        $this->actuar_como_empleado([]);

        $response = $this->put_a_mayorista();

        $this->assertEquals(403, $response->getStatusCode(), 'Sin sale.update el cambio de lista tenía que dar 403. Cuerpo: '.substr($response->getContent(), 0, 500));
        $this->assertTrue((bool) $response->json('sin_permiso'));
        $this->assertEquals('cambio_de_lista', $response->json('motivo'));
        $this->assertEquals('No tenés permiso para cambiar la lista de precios de esta venta.', $response->json('message'));

        $this->actuar_como_dueno();
        $this->assert_sin_cambios('CA5 sin sale.update');
    }

    /**
     * CA5: un empleado con `sale.update` pero con la prohibición de cambiar la lista recibe 403.
     *
     * @test
     */
    public function test_empleado_con_prohibicion_403()
    {
        $this->actuar_como_empleado(['sale.update', 'vender.prohibir_camibar_lista_de_precios']);

        $response = $this->put_a_mayorista();

        $this->assertEquals(403, $response->getStatusCode(), 'Con la prohibición de cambiar la lista tenía que dar 403. Cuerpo: '.substr($response->getContent(), 0, 500));
        $this->assertTrue((bool) $response->json('sin_permiso'));
        $this->assertEquals('cambio_de_lista', $response->json('motivo'));

        $this->actuar_como_dueno();
        $this->assert_sin_cambios('CA5 con prohibición');
    }

    /**
     * CA5 (guardia): un empleado con `sale.update` y sin la prohibición pasa la venta a MAYORISTA.
     *
     * @test
     */
    public function test_empleado_con_permiso_200()
    {
        $this->actuar_como_empleado(['sale.update']);

        $response = $this->put_a_mayorista();

        $this->assertEquals(200, $response->getStatusCode(), 'Con sale.update el cambio de lista tenía que dar 200. Cuerpo: '.substr($response->getContent(), 0, 500));

        $venta = Sale::find($this->venta->id);

        $this->assertEquals($this->mayorista->id, $venta->price_type_id);
        $this->assertEqualsWithDelta(self::TOTAL_EN_MAY, (float) $venta->total, self::DELTA);
    }

    /**
     * CA5 (guardia): un empleado con `admin_access` pasa aunque no tenga `sale.update` y aunque tenga
     * la prohibición (el administrador no está sujeto a esos permisos).
     *
     * @test
     */
    public function test_empleado_admin_access_200()
    {
        $this->actuar_como_empleado(['vender.prohibir_camibar_lista_de_precios'], 1);

        $response = $this->put_a_mayorista();

        $this->assertEquals(200, $response->getStatusCode(), 'Un empleado administrador tenía que poder cambiar la lista. Cuerpo: '.substr($response->getContent(), 0, 500));

        $this->assertEquals($this->mayorista->id, Sale::find($this->venta->id)->price_type_id);
    }

    // ------------------------------------------------------------------------------------------
    // CA6 — venta bloqueada (el 409 existe hoy: son guardias)
    // ------------------------------------------------------------------------------------------

    /**
     * Afirma que el PUT con la clave a una venta bloqueada da 409 con el mensaje de siempre y no
     * cambia nada.
     *
     * @param  string  $fragmento  Parte del mensaje del 409.
     * @param  string  $contexto
     * @return void
     */
    protected function assert_409_y_sin_cambios($fragmento, $contexto)
    {
        // La foto se retoma con la marca de bloqueo ya puesta: lo que no puede cambiar es lo demás.
        $this->foto_inicial = $this->foto_de_referencia();

        $response = $this->put_a_mayorista();

        $this->assertEquals(409, $response->getStatusCode(), $contexto.': la venta bloqueada tenía que dar 409 aunque llegue la clave nueva. Cuerpo: '.substr($response->getContent(), 0, 500));
        $this->assertStringContainsString($fragmento, (string) $response->json('message'), $contexto.': mensaje del 409.');

        $this->assert_sin_cambios($contexto);
    }

    /**
     * CA6: una venta con `caja_id` (movió una caja) da 409.
     *
     * @test
     */
    public function test_venta_con_caja_409()
    {
        DB::table('sales')->where('id', $this->venta->id)->update(['caja_id' => $this->caja_pesos->id]);

        $this->assert_409_y_sin_cambios('movio una caja', 'CA6 caja');
    }

    /**
     * CA6: una venta cerrada da 409.
     *
     * @test
     */
    public function test_venta_cerrada_409()
    {
        DB::table('sales')->where('id', $this->venta->id)->update(['is_cerrada' => 1]);

        $this->assert_409_y_sin_cambios('cerrada', 'CA6 cerrada');
    }

    /**
     * CA6: una venta con comprobante de ARCA con CAE da 409.
     *
     * @test
     */
    public function test_venta_facturada_409()
    {
        AfipTicket::create([
            'sale_id'            => $this->venta->id,
            'resultado'          => 'A',
            'importe_total'      => $this->venta->total,
            'afip_fecha_emision' => date('Y-m-d'),
            'cbte_numero'        => (string) $this->venta->id,
            'cbte_letra'         => 'B',
            'cbte_tipo'          => 6,
            'cuit_negocio'       => '20000000000',
            'cae'                => '70123456789012',
        ]);

        $this->assert_409_y_sin_cambios('facturada', 'CA6 facturada');
    }

    // ------------------------------------------------------------------------------------------
    // CA7 — alcance de la acción
    // ------------------------------------------------------------------------------------------

    /**
     * CA7: una venta que NO viene de un pedido web (sin `order_id` o con 0) da 422.
     *
     * @test
     */
    public function test_venta_sin_pedido_422()
    {
        foreach ([null, 0] as $order_id) {

            DB::table('sales')->where('id', $this->venta->id)->update(['order_id' => $order_id]);

            $this->foto_inicial = $this->foto_de_referencia();

            $etiqueta = is_null($order_id) ? 'null' : (string) $order_id;

            $response = $this->put_a_mayorista();

            $this->assertEquals(422, $response->getStatusCode(), 'Una venta con order_id '.$etiqueta.' no es de un pedido web: tenía que dar 422. Cuerpo: '.substr($response->getContent(), 0, 500));
            $this->assertEquals('cambio_de_lista', $response->json('motivo'));
            $this->assertEquals('El cambio de lista en bloque es sólo para ventas de pedidos web.', $response->json('message'));

            $this->assert_sin_cambios('CA7 order_id '.$etiqueta);
        }
    }

    /**
     * CA7: la clave sin `price_type_id`, con una lista ajena o con una inexistente da 422 sin cambios.
     * El caso `price_type_id` null ya lo frena hoy la lista obligatoria (guardia): sólo se exige el 422.
     *
     * @test
     */
    public function test_lista_faltante_nula_o_ajena_422()
    {
        // Lista de OTRO dueño: existe, pero no es de este negocio.
        $lista_ajena = $this->crear_lista('zz LISTA AJENA', 7);
        $lista_ajena->user_id = $this->cliente_de_otro_comercio()->user_id;
        $lista_ajena->save();

        // La clave sin price_type_id: el payload no lo trae.
        $payload = $this->payload_de_cambio($this->mayorista, self::A_EN_MAY, self::B_EN_MAY, self::TOTAL_EN_MAY);
        unset($payload['price_type_id']);

        $response = $this->put_venta($this->venta, $payload);

        $this->assertEquals(422, $response->getStatusCode(), 'La clave sin price_type_id tenía que dar 422. Cuerpo: '.substr($response->getContent(), 0, 500));
        $this->assertEquals('cambio_de_lista', $response->json('motivo'));
        $this->assert_sin_cambios('CA7 sin price_type_id');

        // Lista ajena e inexistente: 422 con el motivo del cambio de lista.
        foreach ([$lista_ajena->id, 999999999] as $lista_id) {

            $response = $this->put_a_mayorista(['price_type_id' => $lista_id]);

            $this->assertEquals(422, $response->getStatusCode(), 'La lista '.$lista_id.' no es del negocio: tenía que dar 422. Cuerpo: '.substr($response->getContent(), 0, 500));
            $this->assertEquals('cambio_de_lista', $response->json('motivo'));
            $this->assertEquals('La lista de precios elegida no existe en este negocio.', $response->json('message'));

            $this->assert_sin_cambios('CA7 lista '.$lista_id);
        }

        // price_type_id null: hoy ya lo frena la lista obligatoria (guardia), sin `motivo` propio.
        $response = $this->put_a_mayorista(['price_type_id' => null]);

        $this->assertEquals(422, $response->getStatusCode(), 'price_type_id null tenía que dar 422. Cuerpo: '.substr($response->getContent(), 0, 500));

        $this->assert_sin_cambios('CA7 price_type_id null');
    }

    /**
     * CA7: un renglón combo bloquea (los combos no se pasan de lista) con `motivo` `combo`.
     *
     * @test
     */
    public function test_combo_bloquea()
    {
        $combo = Combo::create([
            'num'     => 9802,
            'name'    => 'zz Combo cambio de lista',
            'price'   => 100,
            'cost'    => 0,
            'user_id' => $this->usuario->id,
        ]);

        $renglones = $this->renglones_de_la_venta(self::A_EN_MAY, self::B_EN_MAY);

        $renglones[] = [
            'is_combo'     => true,
            'id'           => $combo->id,
            'name'         => $combo->name,
            'price'        => $combo->price,
            'price_vender' => 100.0,
            'amount'       => 1,
            // Un combo sin componentes, como lo manda VENDER cuando el combo no trae artículos.
            'articles'     => [],
        ];

        $response = $this->put_a_mayorista(['items' => $renglones, 'total' => self::TOTAL_EN_MAY + 100, 'sub_total' => self::TOTAL_EN_MAY + 100]);

        $this->assertEquals(422, $response->getStatusCode(), 'Un combo bloquea el cambio de lista: tenía que dar 422. Cuerpo: '.substr($response->getContent(), 0, 500));
        $this->assertEquals('cambio_de_lista', $response->json('motivo'));

        $motivos = [];

        foreach ($response->json('renglones_sin_precio') as $renglon) {
            $motivos[] = $renglon['motivo'];
        }

        $this->assertEquals(['combo'], $motivos, 'El detalle tiene que marcar sólo el combo, con motivo combo.');

        $this->assert_sin_cambios('CA7 combo');
    }

    /**
     * CA7: un `article_variant_id` que no es del artículo bloquea con `variante_no_encontrada`.
     *
     * @test
     */
    public function test_variante_ajena_bloquea()
    {
        // A recibe la variante Negra, que es de B.
        $renglones = $this->renglones_de_la_venta(self::A_EN_MAY, self::B_EN_MAY);
        $renglones[0]['article_variant_id'] = $this->negra->id;

        $response = $this->put_a_mayorista(['items' => $renglones]);

        $this->assertEquals(422, $response->getStatusCode(), 'Una variante que no es del artículo bloquea: tenía que dar 422. Cuerpo: '.substr($response->getContent(), 0, 500));
        $this->assertEquals('cambio_de_lista', $response->json('motivo'));
        $this->assertCount(1, $response->json('renglones_sin_precio'));
        $this->assertEquals($this->article_a->id, $response->json('renglones_sin_precio.0.article_id'));
        $this->assertEquals('variante_no_encontrada', $response->json('renglones_sin_precio.0.motivo'));

        $this->assert_sin_cambios('CA7 variante ajena');
    }
}
