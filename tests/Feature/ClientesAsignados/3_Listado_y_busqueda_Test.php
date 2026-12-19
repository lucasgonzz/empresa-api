<?php

namespace Tests\Feature\ClientesAsignados;

/**
 * Archivo 3 — CA4 a CA7: con la opción PRENDIDA, el listado y la búsqueda de Clientes del empleado limitado traen
 * sólo los clientes de su vendedor.
 *
 * Antes de implementar fallan por la columna inexistente (`Unknown column 'assigned_clients_scope_enabled'`) y, una
 * vez creada, por el filtro que todavía no existe (el empleado seguiría viendo todos los clientes).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Listado_y_busqueda_Test extends ClientesAsignadosTestCase
{
    /**
     * Ids de los clientes del fixture que ve la persona actual por los tres caminos del listado.
     *
     * @return array  ['index' => [...], 'search' => [...], 'global' => [...]]
     */
    protected function lo_que_ve_del_fixture()
    {
        $listados = $this->listados_de_clientes();

        return [
            'index'  => $this->del_fixture($listados['index']),
            'search' => $this->del_fixture($listados['search']),
            'global' => $this->del_fixture($listados['global']),
        ];
    }

    /**
     * Esperado de un listado: los mismos ids por los tres caminos.
     *
     * @param  array  $clientes
     * @return array
     */
    protected function igual_por_los_tres(array $clientes)
    {
        $ids = $this->ids_de_clientes($clientes);

        return ['index' => $ids, 'search' => $ids, 'global' => $ids];
    }

    /**
     * CA4 — V1 ve exactamente {A1, A2} en `GET client`, `POST search/client` y `POST global-search/client`; V2
     * exactamente {B1}; U1 y X1 nunca. Antes de prender la opción V1 ve todo el comercio (la medición «apagada»).
     *
     * @test
     */
    public function test_cada_vendedor_ve_solo_sus_clientes()
    {
        $this->como('v1');

        $this->assertSame(
            $this->igual_por_los_tres([$this->cliente_a1, $this->cliente_a2, $this->cliente_b1, $this->cliente_u1]),
            $this->lo_que_ve_del_fixture(),
            'Apagada, V1 ve todo el comercio (así queda cada negocio existente).'
        );

        $this->prender_opcion(true);

        $this->como('v1');
        $this->assertSame($this->igual_por_los_tres([$this->cliente_a1, $this->cliente_a2]), $this->lo_que_ve_del_fixture(), 'V1 ve sólo A1 y A2.');

        $this->como('v2');
        $this->assertSame($this->igual_por_los_tres([$this->cliente_b1]), $this->lo_que_ve_del_fixture(), 'V2 ve sólo B1.');

        // El listado completo (no sólo los del fixture): ningún cliente de otro vendedor, sin vendedor o de otro comercio.
        $this->como('v1');
        $todos = $this->listados_de_clientes();

        foreach ($todos as $camino => $ids) {
            $this->assertSame($this->ids_de_clientes([$this->cliente_a1, $this->cliente_a2]), $ids, 'Ningún otro cliente por '.$camino.'.');
        }
    }

    /**
     * CA4 — los chips «Saldos filtrados» de `global-search/client` suman sólo los clientes visibles: V1 = 700 + 150.
     *
     * @test
     */
    public function test_saldos_filtrados_solo_de_sus_clientes()
    {
        $this->prender_opcion(true);

        $this->como('v1');

        $respuesta = $this->postJson('api/global-search/client?page=1', $this->payload_global_search())->assertStatus(200);

        $this->assertEqualsWithDelta(850, (float) $respuesta->json('saldos.saldo_pesos'), self::DELTA, 'V1: 700 de A1 + 150 de A2.');

        $this->como('v2');

        $respuesta = $this->postJson('api/global-search/client?page=1', $this->payload_global_search())->assertStatus(200);

        $this->assertEqualsWithDelta(400, (float) $respuesta->json('saldos.saldo_pesos'), self::DELTA, 'V2: sólo B1.');
    }

    /**
     * CA5 — una asignación vacía NO habilita acceso general: sin Perfil de Vendedor (VN), con un vendedor borrado
     * (VB) o de otro comercio (VO) las listas vienen vacías y A1 da 404 (ficha y cuenta corriente).
     *
     * @test
     */
    public function test_sin_perfil_o_perfil_borrado_no_ve_nada()
    {
        $this->prender_opcion(true);

        foreach (['vn', 'vb', 'vo'] as $clave) {
            $this->como($clave);

            $listados = $this->listados_de_clientes();

            foreach ($listados as $camino => $ids) {
                $this->assertSame([], $ids, $clave.' no ve ningún cliente por '.$camino.'.');
            }

            $this->getJson('api/client/'.$this->cliente_a1->id)->assertStatus(404);
            $this->getJson('api/current-acount/'.$this->cuenta_de($this->cliente_a1)->id.'/50')->assertStatus(404);
        }
    }

    /**
     * CA6 — con «Ver clientes» guardado PRIMA el limitado: VG ve exactamente lo mismo que V1, no puede abrir la
     * ficha ni la cuenta de un cliente ajeno y tampoco cobrar.
     *
     * @test
     */
    public function test_con_ver_clientes_guardado_prima_el_limitado()
    {
        $this->prender_opcion(true);

        $this->como('vg');

        $this->assertSame($this->igual_por_los_tres([$this->cliente_a1, $this->cliente_a2]), $this->lo_que_ve_del_fixture(), 'VG ve lo mismo que V1.');

        foreach ($this->listados_de_clientes() as $camino => $ids) {
            $this->assertSame($this->ids_de_clientes([$this->cliente_a1, $this->cliente_a2]), $ids, 'Ningún otro cliente por '.$camino.'.');
        }

        $this->getJson('api/client/'.$this->cliente_b1->id)->assertStatus(404);
        $this->getJson('api/current-acount/'.$this->cuenta_de($this->cliente_b1)->id.'/50')->assertStatus(404);

        $this->cobrar($this->cliente_a1, 50)->assertStatus(403);
        $this->assertEqualsWithDelta(700, $this->saldo_de($this->cliente_a1), self::DELTA, 'El cobro rechazado no tocó el saldo.');
    }

    /**
     * CA7 — el dueño pasa A2 de S1 a S2: sin nada más, V1 recibe 404 en la ficha y en la cuenta de A2 y V2 recibe
     * 200 con su saldo (150); las listas se actualizan solas.
     *
     * @test
     */
    public function test_cambio_de_asignacion_cambia_el_acceso()
    {
        $this->prender_opcion(true);

        $cuenta_a2 = $this->cuenta_de($this->cliente_a2);

        $this->como('v1');
        $this->getJson('api/client/'.$this->cliente_a2->id)->assertStatus(200);
        $this->getJson('api/current-acount/'.$cuenta_a2->id.'/50')->assertStatus(200);

        // El dueño reasigna el cliente (el formulario manda el cliente entero con el vendedor nuevo).
        $this->como($this->dueno);

        $payload = $this->cliente_a2->fresh()->toArray();
        $payload['seller_id'] = $this->vendedor_2->id;

        $this->putJson('api/client/'.$this->cliente_a2->id, $payload)->assertStatus(200);

        $this->assertSame($this->vendedor_2->id, (int) $this->cliente_a2->fresh()->seller_id, 'El dueño reasignó a A2.');

        $this->como('v1');
        $this->getJson('api/client/'.$this->cliente_a2->id)->assertStatus(404);
        $this->getJson('api/current-acount/'.$cuenta_a2->id.'/50')->assertStatus(404);
        $this->assertSame($this->ids_de_clientes([$this->cliente_a1]), $this->del_fixture($this->listados_de_clientes()['index']), 'V1 ya no ve a A2.');

        $this->como('v2');
        $this->getJson('api/client/'.$this->cliente_a2->id)->assertStatus(200);

        $respuesta = $this->getJson('api/current-acount/'.$cuenta_a2->id.'/50')->assertStatus(200);

        $this->assertEqualsWithDelta(150, (float) $respuesta->json('models.0.saldo'), self::DELTA, 'V2 lee el saldo de A2.');
        $this->assertSame(
            $this->ids_de_clientes([$this->cliente_a2, $this->cliente_b1]),
            $this->del_fixture($this->listados_de_clientes()['index']),
            'V2 ve a B1 y ahora también a A2.'
        );
    }
}
