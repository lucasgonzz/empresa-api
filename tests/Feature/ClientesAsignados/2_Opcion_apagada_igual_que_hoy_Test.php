<?php

namespace Tests\Feature\ClientesAsignados;

/**
 * Archivo 2 — CA3: con la opción APAGADA (como queda todo negocio existente) el sistema es exactamente el de hoy,
 * aunque el empleado ya tenga guardado el permiso nuevo.
 *
 * Nunca prende la opción: lo que se mide es el comportamiento que hoy tienen los negocios y que no puede cambiar.
 * El único motivo por el que fallan antes de implementar es que el permiso `client.index.only_assigned` todavía no
 * existe (el fixture no puede dárselo a V1 y VG); con el permiso creado y sin filtro, todo lo demás ya se cumple.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Opcion_apagada_igual_que_hoy_Test extends ClientesAsignadosTestCase
{
    /**
     * CA3 — el listado y las búsquedas de V1 y VG (con el permiso guardado) traen el mismo conjunto que los de VC
     * (sólo «Ver clientes»): A1, A2, B1 y U1, nunca X1 (otro comercio).
     *
     * @test
     */
    public function test_apagada_el_listado_y_la_busqueda_son_los_de_hoy()
    {
        $propios = $this->ids_de_clientes([$this->cliente_a1, $this->cliente_a2, $this->cliente_b1, $this->cliente_u1]);

        $this->como('vc');
        $de_vc = $this->listados_de_clientes();

        foreach ($de_vc as $camino => $ids) {
            $this->assertSame($propios, $this->del_fixture($ids), 'VC ve los clientes del comercio por '.$camino.'.');
        }

        foreach (['v1', 'vg', 'v2'] as $clave) {
            $this->como($clave);

            $this->assertSame($de_vc, $this->listados_de_clientes(), $clave.' con la opción apagada ve lo mismo que VC.');
        }
    }

    /**
     * CA3 — con la opción apagada V1 lee la cuenta corriente de un cliente que no es suyo (B1) como hoy: 200, con
     * sus movimientos y su saldo; y la de A1 también.
     *
     * @test
     */
    public function test_apagada_la_cuenta_corriente_ajena_se_lee_como_hoy()
    {
        $this->como('v1');

        $cuenta_b1 = $this->cuenta_de($this->cliente_b1);

        $respuesta = $this->getJson('api/current-acount/'.$cuenta_b1->id.'/50')->assertStatus(200);

        $this->assertCount(1, $respuesta->json('models'), 'B1 tiene su saldo inicial.');
        $this->assertEqualsWithDelta(400, (float) $respuesta->json('models.0.saldo'), self::DELTA);

        $cuenta_a1 = $this->cuenta_de($this->cliente_a1);

        $respuesta = $this->getJson('api/current-acount/'.$cuenta_a1->id.'/50')->assertStatus(200);

        $this->assertCount(2, $respuesta->json('models'), 'A1: saldo inicial y pago.');

        $this->getJson('api/client/'.$this->cliente_b1->id)->assertStatus(200);
    }

    /**
     * CA3 — con la opción apagada el empleado cobra como hoy: `POST current-acount/pago` de V1 sobre B1 responde 201
     * y el saldo de B1 baja.
     *
     * @test
     */
    public function test_apagada_el_empleado_cobra_como_hoy()
    {
        $this->como('v1');

        $this->assertEqualsWithDelta(400, $this->saldo_de($this->cliente_b1), self::DELTA);

        $this->cobrar($this->cliente_b1, 100)->assertStatus(201);

        $this->assertEqualsWithDelta(300, $this->saldo_de($this->cliente_b1), self::DELTA, 'El cobro bajó el saldo de B1.');
    }

    /**
     * CA3 — el payload de `GET api/user` de V1 no trae la clave `assigned_clients_scope` y sus `permissions` son
     * exactamente los guardados; un empleado con SÓLO el permiso limitado no recibe `client.index` (no ve Clientes).
     *
     * @test
     */
    public function test_apagada_el_payload_de_sesion_es_el_de_hoy()
    {
        $this->como('v1');

        $respuesta = $this->getJson('api/user')->assertStatus(200);

        $this->assertArrayNotHasKey('assigned_clients_scope', $respuesta->json('user'), 'Apagada, la clave nueva no viaja.');

        $guardados = array_merge([self::SLUG_LIMITADO], self::PERMISOS_DEL_VENDEDOR);
        $recibidos = array_column($respuesta->json('user.permissions'), 'slug');

        sort($guardados);
        sort($recibidos);

        $this->assertSame($guardados, $recibidos, 'Los permisos del payload son exactamente los guardados.');

        // Sólo el limitado: sin «Ver clientes» no se ve la vista Clientes (con la opción apagada el permiso no hace nada).
        $this->como('vn');

        $respuesta = $this->getJson('api/user')->assertStatus(200);

        $this->assertArrayNotHasKey('assigned_clients_scope', $respuesta->json('user'));
        $this->assertSame([self::SLUG_LIMITADO], array_column($respuesta->json('user.permissions'), 'slug'), 'VN sólo tiene el limitado.');
        $this->assertNotContains('client.index', array_column($respuesta->json('user.permissions'), 'slug'), 'Sin «Ver clientes» no ve Clientes.');
    }
}
