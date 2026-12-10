<?php

namespace Tests\Feature\FormulasProduccion;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Formulas y produccion (a2a) - un comercio SIN la extension no ve ni sufre cambios.
 *
 * Cubre CA16: los endpoints nuevos contestan 403 sin `formulas_produccion`, y las operaciones
 * de siempre (venta, compra, transferencia y movimiento de Produccion V2) no ejecutan ni una
 * SQL que nombre lo nuevo ni hacen una consulta de mas.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Sin_extension_no_cambia_nada_Test extends FormulasProduccionTestCase
{
    /** Este dueño NO tiene la extension de formulas (si tiene la de lotes). */
    protected $con_formulas = false;

    /**
     * Cantidad de consultas SQL que hace una venta de un articulo comun, medida en develop ANTES de
     * esta mision (con una venta de calentamiento previa en el mismo test). Si la rama nueva
     * agrega una sola consulta al camino de venta de un dueño sin la extension, este numero se
     * rompe: es la medicion de "delta 0" del PLAN (CA16).
     *
     * 10/12/2026, misión ventas-eliminadas-y-devoluciones: +1 por el eager load de sale_deletion_records en Sale::withAll (historial de eliminaciones de la venta); el delta 0 de fórmulas se sigue midiendo contra este número.
     */
    const CONSULTAS_DE_UNA_VENTA_EN_LA_LINEA_BASE = 163;

    /**
     * CA16: los once endpoints nuevos devuelven 403 sin la extension.
     *
     * @group formulas
     * @test
     */
    public function test_endpoints_403()
    {
        /* La extension existe en el catalogo pero este dueño no la tiene. */
        $this->asegurar_extencion_formulas_en_catalogo();

        $this->getJson('api/formulas')->assertStatus(403);
        $this->getJson('api/formulas/1')->assertStatus(403);
        $this->postJson('api/formulas', [])->assertStatus(403);
        $this->putJson('api/formulas/1', [])->assertStatus(403);
        $this->postJson('api/formulas/preview-cost', [])->assertStatus(403);
        $this->postJson('api/formulas/1/use-cost')->assertStatus(403);
        $this->getJson('api/production-runs')->assertStatus(403);
        $this->getJson('api/production-runs/1')->assertStatus(403);
        $this->postJson('api/production-runs', [])->assertStatus(403);
        $this->postJson('api/production-runs/preview', [])->assertStatus(403);
        $this->postJson('api/production-runs/1/cancel')->assertStatus(403);
    }

    /**
     * CA16: venta, compra, transferencia y movimiento V2 sin SQL de la funcion nueva y sin
     * consultas de mas en la venta.
     *
     * @group formulas
     * @test
     */
    public function test_venta_compra_transferencia_y_v2_sin_sql_nueva()
    {
        /* Precondicion: el esquema nuevo existe, si no la ausencia de SQL no probaria nada. */
        $this->assertTrue(Schema::hasTable('production_batch_inputs'), 'Existe la tabla production_batch_inputs.');
        $this->assertTrue(Schema::hasColumn('production_batches', 'is_production_run'), 'Existe production_batches.is_production_run.');
        $this->assertTrue(Schema::hasColumn('recipes', 'yield_amount'), 'Existe recipes.yield_amount.');
        $this->assertTrue(Schema::hasColumn('unidad_medidas', 'magnitude'), 'Existe unidad_medidas.magnitude.');

        $a = $this->sucursal();
        $b = $this->segunda_sucursal();

        $articulo = $this->articulo_con_stock('zz Articulo comun formulas', [$a->id => 200]);

        $v2 = $this->armar_v2();

        /* Venta de calentamiento: llena caches y deja el estado estable para medir. */
        $this->crear_venta([['article' => $articulo, 'amount' => 1, 'price' => 100]]);

        /* SQL ejecutadas por cada operacion. */
        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        /* Venta medida. */
        $antes_de_la_venta = count($consultas);

        $this->crear_venta([['article' => $articulo, 'amount' => 10, 'price' => 100]]);

        $consultas_de_la_venta = count($consultas) - $antes_de_la_venta;

        /* Compra. */
        $this->crear_compra_con($this->payload_compra_de($articulo, $a, 5, 100));

        /* Transferencia. */
        $this->transferir($articulo, $a, $b, 20);

        /* Movimiento V2: 5 unidades hacia "Corte" consumen 10 insumos. */
        $this->postJson('api/production-batch-movement', $this->payload_movimiento_v2($v2, 5))->assertStatus(201);

        $this->assertEquals(90.0, (float) $v2['insumo']->fresh()->stock, 'El movimiento V2 funciona como siempre.');

        /* Ninguna SQL menciona lo nuevo. */
        $prohibidas = ['production_batch_inputs', 'formula_amount', 'formula_unit', 'yield_amount', 'magnitude', 'is_production_run'];

        foreach ($consultas as $sql) {
            foreach ($prohibidas as $palabra) {
                $this->assertStringNotContainsString($palabra, $sql, 'Un dueño sin la extension no puede ejecutar SQL de '.$palabra.'.');
            }
        }

        $this->assertGreaterThan(0, count($consultas), 'El listener vio las consultas.');

        /* Delta 0 contra la linea base. */
        $this->assertSame(
            self::CONSULTAS_DE_UNA_VENTA_EN_LA_LINEA_BASE,
            $consultas_de_la_venta,
            'La venta de un dueño sin la extension tiene que hacer las mismas consultas que antes de la mision.'
        );
    }
}
