<?php

namespace Tests\Feature\ClientesAsignados;

/**
 * Archivo 6 — CA12 (decisión P1=(a) del PLAN §12): en los buscadores de selección (Vender, Presupuestos) el vendedor
 * limitado sigue eligiendo cualquier cliente del comercio, como hoy, pero SIN ver los saldos de los no asignados.
 *
 * Los buscadores de selección mandan la marca `catalogo_de_seleccion` (global-search) o son los endpoints
 * `search-from-modal/client` y `client/index/offline`: devuelven el catálogo completo con saldos y cuentas
 * corrientes de los ajenos vaciados. Para el dueño y para el empleado sin la limitación la respuesta es idéntica con
 * y sin la marca.
 *
 * Antes de implementar fallan por la columna inexistente y, una vez creada, porque los saldos de B1 y U1 se
 * filtrarían tal cual.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Catalogos_de_seleccion_Test extends ClientesAsignadosTestCase
{
    /**
     * Los tres caminos de selección, cada uno con la persona actual.
     *
     * @return array  ['global' => response, 'modal' => response, 'offline' => response]
     */
    protected function catalogos()
    {
        return [
            'global'  => $this->postJson('api/global-search/client?page=1', $this->payload_global_search(['catalogo_de_seleccion' => 1, 'per_page' => 200]))->assertStatus(200),
            'modal'   => $this->postJson('api/search-from-modal/client', ['query_value' => 'zz Cliente', 'props_to_filter' => ['name']])->assertStatus(200),
            'offline' => $this->getJson('api/client/index/offline?per_page=1000')->assertStatus(200),
        ];
    }

    /**
     * La fila de un cliente en una respuesta de catálogo.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @param  \App\Models\Client                $cliente
     * @return array|null
     */
    protected function fila_de($respuesta, $cliente)
    {
        foreach ($this->filas_de($respuesta) as $fila) {
            if ((int) $fila['id'] === (int) $cliente->id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * CA12 — V1 recibe a A1, A2, B1 y U1 (no a X1) por los tres caminos; B1 y U1 con `saldo`, `saldo_pesos` y
     * `saldo_dolares` en null y `credit_accounts` vacío; A1 con su saldo (700) y su cuenta en pesos.
     *
     * @test
     */
    public function test_catalogo_completo_sin_saldos_de_los_ajenos()
    {
        $this->prender_opcion(true);

        $this->como('v1');

        foreach ($this->catalogos() as $camino => $respuesta) {

            $this->assertSame(
                $this->ids_de_clientes([$this->cliente_a1, $this->cliente_a2, $this->cliente_b1, $this->cliente_u1]),
                $this->del_fixture($this->ids_de($respuesta)),
                'El catálogo de selección ('.$camino.') trae A1, A2, B1 y U1, nunca X1.'
            );

            foreach ([$this->cliente_b1, $this->cliente_u1] as $ajeno) {
                $fila = $this->fila_de($respuesta, $ajeno);

                $this->assertNotNull($fila, 'El cliente ajeno se puede elegir ('.$camino.').');

                foreach (['saldo', 'saldo_pesos', 'saldo_dolares'] as $campo) {
                    $this->assertNull($fila[$campo], $campo.' del cliente ajeno ('.$ajeno->name.') viene vacío por '.$camino.'.');
                }

                $this->assertSame([], isset($fila['credit_accounts']) ? $fila['credit_accounts'] : [], 'Sin cuentas corrientes del cliente ajeno por '.$camino.'.');
            }

            $a1 = $this->fila_de($respuesta, $this->cliente_a1);

            $this->assertNotNull($a1);
            $this->assertEqualsWithDelta(700, (float) $a1['saldo_pesos'], self::DELTA, 'A1 conserva su saldo por '.$camino.'.');

            if ($camino !== 'offline') {
                $this->assertNotEmpty($a1['credit_accounts'], 'A1 conserva su cuenta corriente por '.$camino.'.');
            }
        }

        // Los chips agregados de la búsqueda de selección suman sólo los asignados (A1 700 + A2 150).
        $global = $this->postJson('api/global-search/client?page=1', $this->payload_global_search(['catalogo_de_seleccion' => 1, 'per_page' => 200]))->assertStatus(200);

        $this->assertEqualsWithDelta(850, (float) $global->json('saldos.saldo_pesos'), self::DELTA, 'Saldos filtrados: sólo los asignados.');
    }

    /**
     * CA12 — para el dueño y para VC la respuesta del buscador es idéntica con y sin la marca de selección, y trae
     * los saldos de todos (nada cambia con la opción prendida).
     *
     * @test
     */
    public function test_dueno_y_ver_clientes_reciben_lo_mismo_con_y_sin_la_marca()
    {
        $this->prender_opcion(true);

        foreach ([$this->dueno, 'vc', 'va'] as $persona) {
            $this->como($persona);

            $sin_marca = $this->postJson('api/global-search/client?page=1', $this->payload_global_search(['per_page' => 200]))->assertStatus(200);
            $con_marca = $this->postJson('api/global-search/client?page=1', $this->payload_global_search(['catalogo_de_seleccion' => 1, 'per_page' => 200]))->assertStatus(200);

            $this->assertEquals($sin_marca->json(), $con_marca->json(), 'La marca no cambia nada para quien no está limitado.');

            $fila = $this->fila_de($con_marca, $this->cliente_b1);

            $this->assertNotNull($fila);
            $this->assertEqualsWithDelta(400, (float) $fila['saldo_pesos'], self::DELTA, 'B1 conserva su saldo para quien no está limitado.');
            $this->assertNotEmpty($fila['credit_accounts']);
        }
    }

    /**
     * CA12 — con la opción apagada el empleado con el permiso guardado recibe los saldos de todos (como hoy), con y
     * sin la marca.
     *
     * @test
     */
    public function test_apagada_el_catalogo_trae_todos_los_saldos()
    {
        $this->como('v1');

        foreach ($this->catalogos() as $camino => $respuesta) {
            $fila = $this->fila_de($respuesta, $this->cliente_b1);

            $this->assertNotNull($fila, 'B1 está en el catálogo ('.$camino.').');
            $this->assertEqualsWithDelta(400, (float) $fila['saldo_pesos'], self::DELTA, 'Apagada, B1 conserva su saldo por '.$camino.'.');
        }
    }
}
