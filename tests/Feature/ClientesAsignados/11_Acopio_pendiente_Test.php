<?php

namespace Tests\Feature\ClientesAsignados;

use App\Models\ExtencionEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 11 — misión soporte-t241-huecos (ronda 2): en el catálogo de selección de clientes
 * (`catalogo_de_seleccion`) el empleado limitado no puede recibir `tiene_acopio_pendiente` de clientes ajenos
 * (un acopio pendiente es un dato de ventas del cliente). Los asignados lo conservan; el dueño y el empleado no
 * limitado quedan idénticos. Para los ajenos el dato va en `null` (la SPA sólo muestra el aviso con `=== true`).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Acopio_pendiente_Test extends ClientesAsignadosTestCase
{
    /**
     * Le da la extensión `acopios` al dueño y arma un acopio pendiente para A1 (asignado) y B1 (ajeno).
     *
     * @return void
     */
    protected function armar_acopios()
    {
        $extension = ExtencionEmpresa::where('slug', 'acopios')->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => 'acopios', 'name' => 'Acopios']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extension->id]);

        foreach ([$this->cliente_a1, $this->cliente_b1] as $cliente) {
            $venta_id = DB::table('sales')->insertGetId([
                'user_id'   => $this->dueno->id,
                'client_id' => $cliente->id,
                'en_acopio' => true,
            ]);

            DB::table('article_sale')->insert([
                'article_id'       => 1,
                'sale_id'          => $venta_id,
                'amount'           => 3,
                'delivered_amount' => 0,
            ]);
        }
    }

    /**
     * Mapa id => tiene_acopio_pendiente de las filas del catálogo (o del listado) para los clientes del fixture.
     *
     * @param  array  $extra
     * @return array
     */
    protected function flags_del_catalogo(array $extra = [])
    {
        $respuesta = $this->postJson('api/global-search/client?page=1', $this->payload_global_search(array_merge([
            'catalogo_de_seleccion'     => 1,
            'clientes_acopio_pendiente' => true,
            'per_page'                  => 200,
        ], $extra)))->assertStatus(200);

        $flags = [];

        foreach ($this->filas_de($respuesta) as $fila) {
            $flags[(int) $fila['id']] = array_key_exists('tiene_acopio_pendiente', $fila) ? $fila['tiene_acopio_pendiente'] : 'ausente';
        }

        return $flags;
    }

    /**
     * El limitado (con `client.index` guardado) ve el dato de sus clientes y no el de los ajenos.
     *
     * @test
     */
    public function test_catalogo_oculta_el_acopio_pendiente_de_clientes_ajenos()
    {
        $this->armar_acopios();
        $this->prender_opcion(true);
        $this->como('vg');

        $flags = $this->flags_del_catalogo();

        $this->assertTrue($flags[(int) $this->cliente_a1->id], 'El asignado conserva el dato.');
        $this->assertFalse($flags[(int) $this->cliente_a2->id], 'El asignado sin acopio queda en false.');
        $this->assertNull($flags[(int) $this->cliente_b1->id], 'El acopio de un cliente ajeno no se revela.');
        $this->assertNull($flags[(int) $this->cliente_u1->id], 'Tampoco el de uno sin vendedor.');
    }

    /**
     * Dueño y empleado no limitado (o con la opción apagada) reciben el dato de todos, como hoy.
     *
     * @test
     */
    public function test_duenio_y_no_limitado_conservan_el_acopio_pendiente()
    {
        $this->armar_acopios();

        // Dueño con la opción prendida.
        $this->prender_opcion(true);
        $this->como($this->dueno);
        $flags = $this->flags_del_catalogo();
        $this->assertTrue($flags[(int) $this->cliente_b1->id]);
        $this->assertTrue($flags[(int) $this->cliente_a1->id]);

        // Empleado limitado con la opción apagada.
        $this->prender_opcion(false);
        $this->como('vg');
        $flags = $this->flags_del_catalogo();
        $this->assertTrue($flags[(int) $this->cliente_b1->id], 'Con la opción apagada no cambia nada.');
    }
}
