<?php

namespace Tests\Feature\ClientesAsignados;

use App\Models\CurrentAcount;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 10 — misión soporte-t241-huecos: los cuatro huecos de lectura que dejó la revisión 2 de
 * soporte-t241-m78 (con la opción por negocio encendida, un empleado limitado deducía o leía datos de clientes
 * ajenos). Se prueba con V1 (vendedor S1: A1 y A2 son suyos; B1, U1 y X1 son ajenos).
 *
 *   1. `POST search-from-modal/client` con `props_to_filter` o `depends_on_key` sobre columnas de saldo.
 *   2. `POST global-search/client` en modo catálogo con `relation_props` sobre `current_acounts`, filtros de
 *      presencia sobre relaciones o filtros por columnas que no son de identificación.
 *   3. `GET pagado-por/{model}/{id}/{debe}/{haber}` devolvía movimientos de cualquier cliente.
 *   4. `papelera/client` listaba clientes con saldos y `papelera/restaurar*` dejaba restaurar.
 *
 * Dueño, empleado no limitado y opción apagada quedan idénticos.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Huecos_de_lectura_Test extends ClientesAsignadosTestCase
{
    /**
     * Ids de los clientes del fixture que devuelve `POST search-from-modal/client`.
     *
     * @param  array  $payload
     * @return array
     */
    protected function ids_del_modal(array $payload)
    {
        $respuesta = $this->postJson('api/search-from-modal/client', $payload)->assertStatus(200);

        return $this->del_fixture($this->ids_de($respuesta));
    }

    /**
     * Ids de los clientes del fixture que devuelve `POST global-search/client` como catálogo de selección.
     *
     * @param  array  $extra
     * @return array
     */
    protected function ids_del_catalogo(array $extra = [])
    {
        $respuesta = $this->postJson('api/global-search/client?page=1', $this->payload_global_search(array_merge([
            'catalogo_de_seleccion' => 1,
            'per_page'              => 200,
            'order_by'              => 'id',
            'order_direction'       => 'ASC',
        ], $extra)))->assertStatus(200);

        return $this->del_fixture($this->ids_de($respuesta));
    }

    /**
     * Ids de los movimientos de la cuenta corriente en pesos de un cliente.
     *
     * @param  \App\Models\Client  $cliente
     * @return array
     */
    protected function movimientos_de($cliente)
    {
        return CurrentAcount::where('credit_account_id', $this->cuenta_de($cliente)->id)->orderBy('id', 'ASC')->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
    }

    /**
     * Una fila de `pagado_por` del cliente (el cobro de 300 contra el saldo inicial de A1 o el que se arma de B1).
     *
     * @param  \App\Models\Client  $cliente
     * @return object
     */
    protected function fila_de_pagado_por($cliente)
    {
        $ids = $this->movimientos_de($cliente);

        $fila = DB::table('pagado_por')->where(function ($q) use ($ids) {
            $q->whereIn('debe_id', $ids)->orWhereIn('haber_id', $ids);
        })->first();

        $this->assertNotNull($fila, 'El fixture tiene que dejar una fila de pagado_por del cliente '.$cliente->id.'.');

        return $fila;
    }

    // ---------------------------------------------------------------------
    // Hueco 1 — search-from-modal/client
    // ---------------------------------------------------------------------

    /**
     * Buscar por una columna de saldo (con cualquier mayúscula) no devuelve la deuda de un cliente ajeno: el
     * limitado recibe lo mismo que si no hubiera pedido esa columna; el dueño sí puede buscar por saldo.
     *
     * @test
     */
    public function test_search_from_modal_no_busca_por_columnas_de_saldo()
    {
        $this->prender_opcion(true);
        $this->como('v1');

        foreach (['saldo_pesos', 'SALDO_PESOS', 'saldo_dolares', 'saldo'] as $columna) {
            $ids = $this->ids_del_modal(['query_value' => '400', 'props_to_filter' => [$columna]]);

            $this->assertNotContains((int) $this->cliente_b1->id, $ids, 'Buscar «400» en '.$columna.' no revela a B1.');
            $this->assertSame([], $ids, 'Una columna de saldo no es criterio de búsqueda del limitado ('.$columna.').');
        }

        // Lo de identificación sigue andando: el nombre encuentra a los clientes del fixture (catálogo completo).
        $por_nombre = $this->ids_del_modal(['query_value' => 'zz Cliente', 'props_to_filter' => ['name']]);

        $this->assertSame($this->del_fixture($this->ids_de_clientes([$this->cliente_a1, $this->cliente_a2, $this->cliente_b1, $this->cliente_u1])), $por_nombre);

        // El dueño conserva la búsqueda por saldo.
        $this->como($this->dueno);

        $dueno = $this->ids_del_modal(['query_value' => '400', 'props_to_filter' => ['saldo_pesos']]);

        $this->assertContains((int) $this->cliente_b1->id, $dueno);
        $this->assertNotContains((int) $this->cliente_a2->id, $dueno);
    }

    /**
     * `depends_on_key` / `depends_on_value` sobre una columna que no es de identificación se ignora para el limitado
     * (no se puede deducir qué cliente ajeno tiene tal saldo); el dueño sí filtra.
     *
     * @test
     */
    public function test_search_from_modal_ignora_depends_on_sobre_saldo()
    {
        $this->prender_opcion(true);
        $this->como('v1');

        $sin_dependencia = $this->ids_del_modal(['query_value' => 'zz Cliente', 'props_to_filter' => ['name']]);

        foreach (['saldo_pesos', 'SALDO_PESOS', 'saldo'] as $columna) {
            $this->assertSame(
                $sin_dependencia,
                $this->ids_del_modal(['query_value' => 'zz Cliente', 'props_to_filter' => ['name'], 'depends_on_key' => $columna, 'depends_on_value' => 400]),
                'depends_on_key='.$columna.' no recorta el catálogo del limitado.'
            );
        }

        $this->como($this->dueno);

        $this->assertSame(
            [(int) $this->cliente_b1->id],
            $this->ids_del_modal(['query_value' => 'zz Cliente', 'props_to_filter' => ['name'], 'depends_on_key' => 'saldo_pesos', 'depends_on_value' => 400]),
            'El dueño sí filtra por saldo.'
        );
    }

    /**
     * Con la opción apagada, el empleado con el permiso asignado busca por saldo como hoy.
     *
     * @test
     */
    public function test_opcion_apagada_search_from_modal_sin_cambios()
    {
        $this->prender_opcion(false);
        $this->como('v1');

        $ids = $this->ids_del_modal(['query_value' => '400', 'props_to_filter' => ['saldo_pesos']]);

        $this->assertContains((int) $this->cliente_b1->id, $ids);
    }

    // ---------------------------------------------------------------------
    // Hueco 2 — global-search/client en modo catálogo
    // ---------------------------------------------------------------------

    /**
     * Las relaciones (`current_acounts`) no son criterio del catálogo del limitado: con o sin `relation_props` el
     * resultado es el mismo.
     *
     * @test
     */
    public function test_catalogo_ignora_relation_props_de_movimientos()
    {
        $this->prender_opcion(true);
        $this->como('v1');

        $base = $this->ids_del_catalogo(['query_value' => '400', 'props' => ['name']]);

        $con_relacion = $this->ids_del_catalogo([
            'query_value'    => '400',
            'props'          => ['name'],
            'relation_props' => [['relation' => 'current_acounts', 'props' => ['debe'], 'keyword_mode' => 'alguna']],
        ]);

        $this->assertSame($base, $con_relacion, 'relation_props sobre current_acounts no acota el catálogo.');
        $this->assertNotContains((int) $this->cliente_b1->id, $con_relacion);

        // Con sólo la relación (sin props propias) tampoco aparece nadie por ella.
        $solo_relacion = $this->ids_del_catalogo([
            'query_value'    => '400',
            'relation_props' => [['relation' => 'current_acounts', 'props' => ['debe']]],
        ]);

        $this->assertNotContains((int) $this->cliente_b1->id, $solo_relacion);

        // El dueño conserva la búsqueda por relaciones.
        $this->como($this->dueno);

        $dueno = $this->ids_del_catalogo([
            'query_value'    => '400',
            'relation_props' => [['relation' => 'current_acounts', 'props' => ['debe']]],
        ]);

        $this->assertContains((int) $this->cliente_b1->id, $dueno);
    }

    /**
     * Un filtro de presencia (type `images`) sobre una relación de movimientos no recorta el catálogo del limitado.
     *
     * @test
     */
    public function test_catalogo_ignora_filtros_de_presencia_sobre_relaciones()
    {
        $this->prender_opcion(true);
        $this->como('v1');

        $base = $this->ids_del_catalogo();

        $presencia = [
            'key'          => 'current_acounts',
            'type'         => 'images',
            'checkbox'     => -1,
            'en_blanco'    => 0,
            'no_en_blanco' => 1,
        ];

        $this->assertSame($base, $this->ids_del_catalogo(['filters' => [$presencia]]), 'La presencia de movimientos no recorta el catálogo.');

        $presencia['no_en_blanco'] = 0;
        $presencia['en_blanco'] = 1;

        $this->assertSame($base, $this->ids_del_catalogo(['filters' => [$presencia]]), 'La ausencia de movimientos tampoco.');
    }

    /**
     * Sólo las columnas de identificación sirven de criterio del catálogo: un filtro por otra columna (acá, la marca
     * de pagos chequeados) no recorta, y un filtro por nombre sí.
     *
     * @test
     */
    public function test_catalogo_solo_acepta_columnas_de_identificacion()
    {
        DB::table('clients')->where('id', $this->cliente_b1->id)->update(['pagos_checkeados' => 1]);

        $this->prender_opcion(true);
        $this->como('v1');

        $base = $this->ids_del_catalogo();

        $this->assertSame(
            $base,
            $this->ids_del_catalogo(['extra_filters' => [['key' => 'pagos_checkeados', 'operator' => '=', 'value' => 1]]]),
            'Un filtro extra por una columna que no es de identificación no recorta.'
        );

        $this->assertSame(
            $base,
            $this->ids_del_catalogo(['order_by' => 'pagos_checkeados', 'order_direction' => 'DESC']),
            'Ordenar por esa columna no cambia nada.'
        );

        // Identificación: el limitado sigue pudiendo buscar y filtrar por nombre (con el nombre completo, que lleva
        // un uniqid único, así el resultado recorta de verdad y no depende del azar hexadecimal).
        $por_nombre = $this->ids_del_catalogo(['query_value' => $this->cliente_a1->name, 'props' => ['name']]);

        $this->assertSame([(int) $this->cliente_a1->id], $por_nombre, 'Buscar por nombre recorta el catálogo.');

        $filtro_nombre = [
            'key'          => 'name',
            'type'         => 'text',
            'checkbox'     => -1,
            'en_blanco'    => 0,
            'no_en_blanco' => 0,
            'que_contenga' => $this->cliente_b1->name,
            'igual_que'    => '',
            'menor_que'    => '',
            'mayor_que'    => '',
        ];

        $this->assertSame([(int) $this->cliente_b1->id], $this->ids_del_catalogo(['filters' => [$filtro_nombre]]), 'El filtro por nombre recorta el catálogo.');

        // El dueño conserva el filtro extra.
        $this->como($this->dueno);

        $dueno = $this->ids_del_catalogo(['extra_filters' => [['key' => 'pagos_checkeados', 'operator' => '=', 'value' => 1]]]);

        $this->assertContains((int) $this->cliente_b1->id, $dueno);
        $this->assertNotContains((int) $this->cliente_a1->id, $dueno);
    }

    // ---------------------------------------------------------------------
    // Hueco 3 — pagado-por
    // ---------------------------------------------------------------------

    /**
     * `GET pagado-por` devuelve los movimientos de un cliente asignado y 404 si el movimiento es de uno ajeno; sin
     * ids (debe 0 y haber 0) el limitado no recibe la tabla entera.
     *
     * @test
     */
    public function test_pagado_por_solo_de_clientes_asignados()
    {
        // B1 paga algo contra su saldo inicial: queda una fila de pagado_por ajena.
        $this->como($this->dueno);
        $this->cobrar($this->cliente_b1, 100)->assertStatus(201);

        $propia = $this->fila_de_pagado_por($this->cliente_a1);
        $ajena = $this->fila_de_pagado_por($this->cliente_b1);

        $this->prender_opcion(true);
        $this->como('v1');

        // Propia: lo de siempre.
        $respuesta = $this->getJson('api/pagado-por/client/'.$this->cliente_a1->id.'/'.(int) $propia->debe_id.'/0')->assertStatus(200);

        $this->assertNotEmpty($respuesta->json('models'), 'El limitado ve el pagado-por de su cliente.');

        // Ajena, por el debe y por el haber.
        $this->assertSame(404, $this->getJson('api/pagado-por/client/'.$this->cliente_b1->id.'/'.(int) $ajena->debe_id.'/0')->getStatusCode());
        $this->assertSame(404, $this->getJson('api/pagado-por/client/'.$this->cliente_b1->id.'/0/'.(int) $ajena->haber_id)->getStatusCode());

        // El id del cliente de la URL no engaña: lo que cuenta es de quién es el movimiento.
        $this->assertSame(404, $this->getJson('api/pagado-por/client/'.$this->cliente_a1->id.'/'.(int) $ajena->debe_id.'/0')->getStatusCode());

        // Sin ids no devuelve la tabla entera.
        $this->assertSame(404, $this->getJson('api/pagado-por/client/'.$this->cliente_a1->id.'/0/0')->getStatusCode());

        // Dueño: ve las dos.
        $this->como($this->dueno);

        $this->getJson('api/pagado-por/client/'.$this->cliente_b1->id.'/'.(int) $ajena->debe_id.'/0')->assertStatus(200);
    }

    /**
     * Con la opción apagada `pagado-por` responde como hoy aunque el empleado tenga el permiso.
     *
     * @test
     */
    public function test_opcion_apagada_pagado_por_sin_cambios()
    {
        $this->como($this->dueno);
        $this->cobrar($this->cliente_b1, 100)->assertStatus(201);

        $ajena = $this->fila_de_pagado_por($this->cliente_b1);

        $this->prender_opcion(false);
        $this->como('v1');

        $this->getJson('api/pagado-por/client/'.$this->cliente_b1->id.'/'.(int) $ajena->debe_id.'/0')->assertStatus(200);
    }

    // ---------------------------------------------------------------------
    // Hueco 4 — papelera de clientes
    // ---------------------------------------------------------------------

    /**
     * Con A1 y B1 en la papelera, el limitado no lista ni restaura clientes (404 el listado, 403 las restauraciones);
     * no se restaura nada. El dueño lista y restaura; la papelera de otros modelos del limitado queda igual.
     *
     * @test
     */
    public function test_papelera_de_clientes_cerrada_al_limitado()
    {
        DB::table('clients')->whereIn('id', [$this->cliente_a1->id, $this->cliente_b1->id])->update(['deleted_at' => now()]);

        $this->prender_opcion(true);
        $this->como('v1');

        $this->assertSame(404, $this->getJson('api/papelera/client')->getStatusCode(), 'El listado de la papelera de clientes da 404.');

        foreach ([$this->cliente_a1, $this->cliente_b1] as $cliente) {
            $this->assertSame(403, $this->putJson('api/papelera/restaurar/client/'.$cliente->id)->getStatusCode());
        }

        $this->assertSame(403, $this->postJson('api/papelera/restaurar-lote/client', ['ids' => [$this->cliente_a1->id, $this->cliente_b1->id]])->getStatusCode());
        $this->assertSame(403, $this->postJson('api/papelera/restaurar-filtrados/client', ['filters' => []])->getStatusCode());

        $this->assertSame(
            2,
            DB::table('clients')->whereIn('id', [$this->cliente_a1->id, $this->cliente_b1->id])->whereNotNull('deleted_at')->count(),
            'No se restauró ningún cliente.'
        );

        // Otros modelos: la papelera del limitado responde como siempre.
        $this->getJson('api/papelera/article')->assertStatus(200);

        // El dueño lista y restaura.
        $this->como($this->dueno);

        $lista = $this->getJson('api/papelera/client?per_page=200')->assertStatus(200);

        $this->assertContains((int) $this->cliente_b1->id, $this->ids_de($lista));

        $this->putJson('api/papelera/restaurar/client/'.$this->cliente_b1->id)->assertStatus(200);

        $this->assertNull(DB::table('clients')->where('id', $this->cliente_b1->id)->value('deleted_at'));
    }

    /**
     * Con la opción apagada la papelera de clientes responde como hoy aunque el empleado tenga el permiso.
     *
     * @test
     */
    public function test_opcion_apagada_papelera_sin_cambios()
    {
        DB::table('clients')->where('id', $this->cliente_b1->id)->update(['deleted_at' => now()]);

        $this->prender_opcion(false);
        $this->como('v1');

        $this->getJson('api/papelera/client?per_page=200')->assertStatus(200);
    }

    /**
     * El empleado con «Acceso de administrador» no queda limitado (decisión P2): busca por saldo y ve la papelera.
     *
     * @test
     */
    public function test_empleado_administrador_no_queda_limitado()
    {
        DB::table('clients')->where('id', $this->cliente_b1->id)->update(['deleted_at' => now()]);

        $this->prender_opcion(true);
        $this->como('va');

        $this->getJson('api/papelera/client?per_page=200')->assertStatus(200);

        $this->assertContains(
            (int) $this->cliente_u1->id,
            $this->ids_del_modal(['query_value' => '250', 'props_to_filter' => ['saldo_pesos']])
        );
    }
}
