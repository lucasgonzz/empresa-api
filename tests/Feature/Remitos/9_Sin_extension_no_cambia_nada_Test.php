<?php

namespace Tests\Feature\Remitos;

use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * Remitos y entregas (a3a) - un comercio SIN la extension no ve ni sufre cambios.
 *
 * Cubre CA20: sin `remitos_entregas` los endpoints de remitos contestan 403; una venta que pide
 * `uses_delivery_notes` descuenta stock como siempre y queda sin la marca; y las operaciones de
 * venta (crear, editar, borrar, devolver y unidades entregadas) no ejecutan ni una SQL que
 * mencione remitos (cero costo para quien no los usa). La misma regla vale con la extension
 * prendida pero sin la marca en la venta (guardas por atributo ya cargado, plan 4 inciso d).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Sin_extension_no_cambia_nada_Test extends RemitosTestCase
{
    /** Este dueño NO tiene la extension de remitos ni la de lotes. */
    protected $con_remitos = false;

    /** Tampoco la de lotes (la base de lotes la daria por defecto). */
    protected $con_extension = false;

    /**
     * CA20: todos los endpoints de remitos son 403 sin la extension.
     *
     * @group remitos
     * @test
     */
    public function test_endpoints_403_sin_extension()
    {
        $e = $this->escenario_remitos();

        $this->getJson('api/delivery-notes')->assertStatus(403);
        $this->getJson('api/delivery-notes/pending-sales')->assertStatus(403);
        $this->getJson('api/delivery-notes/sale/1')->assertStatus(403);
        $this->getJson('api/delivery-notes/1')->assertStatus(403);
        $this->postJson('api/delivery-notes/1/annul')->assertStatus(403);

        $this->emitir_muestra([[$e['a'], 1]], ['client_id' => $e['cliente']->id, 'address_id' => $e['d1']->id])->assertStatus(403);

        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El stock no cambia.');
        $this->assertEquals(0, $this->cantidad_de_remitos(), 'No se creo ningun remito.');
    }

    /**
     * CA20: sin la extension, una venta que pide `uses_delivery_notes` descuenta como hoy (A 50 a 38)
     * y queda sin la marca; la consulta de insercion de la venta no menciona la columna.
     *
     * @group remitos
     * @test
     */
    public function test_venta_con_la_marca_sin_extension_descuenta_como_hoy()
    {
        $e = $this->escenario_remitos();

        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        $venta = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);

        $this->assertEquals(38.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Sin la extension la venta descuenta como siempre.');

        $guardada = Sale::find($venta->id);

        $this->assertNotNull($guardada->uses_delivery_notes, 'La columna uses_delivery_notes tiene que existir con default 0.');
        $this->assertEquals(0, (int) $guardada->uses_delivery_notes, 'Sin la extension la venta no queda marcada.');
        $this->assertEquals(1, (int) $guardada->discount_stock, 'discount_stock sigue en 1.');

        foreach ($consultas as $sql) {

            if (stripos($sql, 'insert into `sales`') !== false) {
                $this->assertStringNotContainsString('uses_delivery_notes', $sql, 'El INSERT de la venta no menciona la columna nueva.');
            }
        }
    }

    /**
     * Control del test anterior: con la extension, la misma venta SI queda por remitos (sin eso, el
     * "sin extension" podria pasar por no tener la funcion).
     *
     * @group remitos
     * @test
     */
    public function test_control_con_la_extension_la_misma_venta_queda_por_remitos()
    {
        $e = $this->escenario_remitos();

        $this->dar_extencion_remitos();

        $venta = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);

        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Con la extension la venta por remitos no descuenta.');
        $this->assertEquals(1, (int) Sale::find($venta->id)->uses_delivery_notes, 'Queda marcada.');
    }

    /**
     * Corre las operaciones de venta (crear con y sin la marca, editar, unidades entregadas,
     * devolver y borrar) y devuelve las SQL ejecutadas.
     *
     * @param array $e
     * @return array
     */
    protected function sql_de_las_operaciones_de_venta($e)
    {
        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        /* Crear: sin la marca y con la marca (sin extension se ignora). */
        $normal = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['a'], 4, 100]]);
        $con_marca = $this->venta_por_remitos([[$e['b'], 3, 200]], $e['cliente']);

        /* Editar. */
        $this->remitos_avanzar_reloj();
        $this->actualizar_venta($normal, $this->remitos_items([[$e['a'], 5, 100]]), ['client_id' => $e['cliente']->id])->assertStatus(200);

        /* Unidades entregadas. */
        $this->putJson('api/sale/unidades-entregadas/'.$normal->id, [
            'articles' => [['id' => $e['a']->id, 'add_delivered_amount' => 1, 'article_variant_id' => 0]],
        ])->assertStatus(200);

        /* Devolver. */
        $this->devolver_de_venta($con_marca, $e['b'], 3, 1, 200, ['generar_current_acount' => 0])->assertStatus(201);

        /* Borrar. */
        $this->deleteJson('api/sale/'.$normal->id)->assertStatus(200);
        $this->deleteJson('api/sale/'.$con_marca->id)->assertStatus(200);

        return $consultas;
    }

    /**
     * Las SQL que mencionan remitos (tablas, columna o modelo).
     *
     * @param array $consultas
     * @return array
     */
    protected function consultas_de_remitos($consultas)
    {
        $halladas = [];

        foreach ($consultas as $sql) {

            if (stripos($sql, 'delivery_note') !== false) {
                $halladas[] = $sql;
            }
        }

        return $halladas;
    }

    /**
     * CA20: sin la extension, crear, editar, entregar unidades, devolver y borrar una venta no
     * ejecutan ni una SQL que mencione delivery_note.
     *
     * @group remitos
     * @test
     */
    public function test_cero_sql_de_remitos_sin_extension()
    {
        $e = $this->escenario_remitos();

        $consultas = $this->sql_de_las_operaciones_de_venta($e);

        $this->assertGreaterThan(0, count($consultas), 'El listener tiene que haber visto las consultas de las operaciones.');

        $halladas = $this->consultas_de_remitos($consultas);

        $this->assertCount(0, $halladas, 'Sin la extension no puede haber SQL de remitos. Primera: '.(isset($halladas[0]) ? $halladas[0] : ''));
    }

    /**
     * Plan 4 inciso d: con la extension prendida pero sin la marca en la venta, las mismas
     * operaciones tampoco ejecutan SQL de remitos (la guarda mira el atributo ya cargado).
     *
     * @group remitos
     * @test
     */
    public function test_cero_sql_de_remitos_con_extension_y_sin_la_marca()
    {
        $e = $this->escenario_remitos();

        $this->dar_extencion_remitos();

        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        $normal = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['a'], 4, 100]]);

        $this->remitos_avanzar_reloj();
        $this->actualizar_venta($normal, $this->remitos_items([[$e['a'], 5, 100]]), ['client_id' => $e['cliente']->id])->assertStatus(200);

        $this->putJson('api/sale/unidades-entregadas/'.$normal->id, [
            'articles' => [['id' => $e['a']->id, 'add_delivered_amount' => 1, 'article_variant_id' => 0]],
        ])->assertStatus(200);

        $this->devolver_de_venta($normal, $e['a'], 5, 1, 100, ['generar_current_acount' => 0])->assertStatus(201);

        $this->deleteJson('api/sale/'.$normal->id)->assertStatus(200);

        $this->assertGreaterThan(0, count($consultas), 'El listener tiene que haber visto las consultas de las operaciones.');

        $halladas = $this->consultas_de_remitos($consultas);

        $this->assertCount(0, $halladas, 'Una venta comun no puede ejecutar SQL de remitos. Primera: '.(isset($halladas[0]) ? $halladas[0] : ''));
    }
}
