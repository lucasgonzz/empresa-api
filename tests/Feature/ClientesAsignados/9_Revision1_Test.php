<?php

namespace Tests\Feature\ClientesAsignados;

use App\Models\CurrentAcount;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 9 — ronda 2 de la misión (hallazgos de la revisión 1):
 *   1. el PDF de un MOVIMIENTO (`current-acount/pdf/{movimiento}/0`) se controla como movimiento, no como cuenta;
 *   2. `search-from-modal` acota `credit_account` y `current_acount` como el resto de los buscadores;
 *   3. en el catálogo de selección de clientes los filtros y el orden por saldo no actúan sobre clientes ajenos
 *      (no se puede deducir la deuda de un cliente que no es del vendedor).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Revision1_Test extends ClientesAsignadosTestCase
{
    /**
     * El movimiento más viejo (el saldo inicial) de un cliente: su PDF no arma nada con el logo inalcanzable.
     *
     * @param  \App\Models\Client  $cliente
     * @return \App\Models\CurrentAcount
     */
    protected function primer_movimiento($cliente)
    {
        return CurrentAcount::where('credit_account_id', $this->cuenta_de($cliente)->id)->orderBy('id', 'ASC')->first();
    }

    /**
     * Filtro de columna `saldo_pesos > N` con la forma que arma la SPA (ColumnFiltersHelper).
     *
     * @param  int  $monto
     * @return array
     */
    protected function filtro_saldo_mayor_que($monto)
    {
        return [
            'key'          => 'saldo_pesos',
            'type'         => 'number',
            'checkbox'     => -1,
            'en_blanco'    => 0,
            'no_en_blanco' => 0,
            'que_contenga' => '',
            'igual_que'    => '',
            'menor_que'    => '',
            'mayor_que'    => $monto,
        ];
    }

    /**
     * Punto 1 — V1 pide el PDF de un movimiento de B1 con cantidad 0: 404; el de un movimiento de A1 no da 404.
     *
     * @test
     */
    public function test_pdf_de_un_movimiento_ajeno_con_cantidad_cero_da_404()
    {
        $this->prender_opcion(true);

        // Logo inalcanzable: si el guardián dejara pasar, el PDF falla con 500 y no termina el proceso con `exit`.
        DB::table('users')->where('id', $this->dueno->id)->update(['image_url' => 'http://127.0.0.1:9/zz-sin-logo.png']);

        $this->como('v1');

        foreach ([$this->cliente_b1, $this->cliente_u1] as $ajeno) {
            $this->assertSame(
                404,
                $this->get('current-acount/pdf/'.$this->primer_movimiento($ajeno)->id.'/0')->getStatusCode(),
                'El PDF del movimiento de un cliente ajeno con cantidad 0 da 404.'
            );
        }

    }

    /**
     * Punto 2 — `POST search-from-modal/credit_account` no trae cuentas de B1, U1 ni X1 y sí las de A1 y A2.
     *
     * @test
     */
    public function test_search_from_modal_de_cuentas_no_trae_ajenas()
    {
        $this->prender_opcion(true);
        $this->como('v1');

        $respuesta = $this->postJson('api/search-from-modal/credit_account', [
            'query_value'     => 'client',
            'props_to_filter' => ['model_name'],
        ])->assertStatus(200);

        $clientes = [];

        foreach ($this->filas_de($respuesta) as $fila) {
            if (isset($fila['model_name']) && $fila['model_name'] === 'client') {
                $clientes[] = (int) $fila['model_id'];
            }
        }

        $ajenos = $this->ids_de_clientes([$this->cliente_b1, $this->cliente_u1, $this->cliente_x1]);

        $this->assertSame([], array_values(array_intersect($clientes, $ajenos)), 'Sin cuentas de clientes ajenos.');
        $this->assertContains((int) $this->cliente_a1->id, $clientes);
        $this->assertContains((int) $this->cliente_a2->id, $clientes);
    }

    /**
     * Punto 3 — en el catálogo de selección V1 recibe el mismo conjunto y el mismo orden con un filtro por
     * `saldo_pesos > 300`, con orden por `saldo_pesos` y con el criterio de texto sobre el saldo que sin ellos.
     *
     * @test
     */
    public function test_el_catalogo_ignora_filtros_y_orden_por_saldo()
    {
        $this->prender_opcion(true);
        $this->como('v1');

        $base = $this->postJson('api/global-search/client?page=1', $this->payload_global_search([
            'catalogo_de_seleccion' => 1,
            'per_page'              => 200,
            'order_by'              => 'id',
            'order_direction'       => 'ASC',
        ]))->assertStatus(200);

        $esperado = array_map('intval', array_column($this->filas_de($base), 'id'));

        $variantes = [
            'filtro' => ['filters' => [$this->filtro_saldo_mayor_que(300)]],
            'orden'  => ['order_by' => 'saldo_pesos', 'order_direction' => 'DESC'],
            'texto'  => ['query_value' => '400', 'props' => ['saldo_pesos']],
        ];

        foreach ($variantes as $nombre => $extra) {
            $payload = array_merge([
                'catalogo_de_seleccion' => 1,
                'per_page'              => 200,
                'order_by'              => 'id',
                'order_direction'       => 'ASC',
            ], $extra);

            $respuesta = $this->postJson('api/global-search/client?page=1', $this->payload_global_search($payload))->assertStatus(200);

            $obtenido = array_map('intval', array_column($this->filas_de($respuesta), 'id'));

            if ($nombre === 'orden') {
                // El orden por saldo se ignora: queda el orden de siempre (created_at DESC con desempate por id).
                sort($obtenido);
                $this->assertSame($esperado, $obtenido, 'El orden por saldo no cambia el conjunto.');

                $sin_orden = $this->postJson('api/global-search/client?page=1', $this->payload_global_search([
                    'catalogo_de_seleccion' => 1, 'per_page' => 200,
                ]))->assertStatus(200);

                $this->assertSame(
                    array_map('intval', array_column($this->filas_de($sin_orden), 'id')),
                    array_map('intval', array_column($this->filas_de($respuesta), 'id')),
                    'El orden por saldo se ignora en el catálogo de selección.'
                );

                continue;
            }

            $this->assertSame($esperado, $obtenido, 'El catálogo ignora el criterio por saldo ('.$nombre.').');
        }

        // El dueño conserva el filtro por saldo: sólo clientes con saldo mayor a 300 (A1 700 y B1 400, U1 250 no).
        $this->como($this->dueno);

        $dueno = $this->postJson('api/global-search/client?page=1', $this->payload_global_search([
            'catalogo_de_seleccion' => 1,
            'per_page'              => 200,
            'filters'               => [$this->filtro_saldo_mayor_que(300)],
        ]))->assertStatus(200);

        $ids = array_map('intval', array_column($this->filas_de($dueno), 'id'));

        $this->assertContains((int) $this->cliente_b1->id, $ids);
        $this->assertNotContains((int) $this->cliente_u1->id, $ids, 'El dueño sí filtra por saldo.');
    }
}
