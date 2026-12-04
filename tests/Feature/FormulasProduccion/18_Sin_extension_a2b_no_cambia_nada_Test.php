<?php

namespace Tests\Feature\FormulasProduccion;

use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Produccion desde pedidos (a2b) - un comercio SIN la extension no ve ni sufre cambios, y el reset
 * conoce la tabla nueva.
 *
 * Cubre CA17: los endpoints nuevos contestan 403 sin `formulas_produccion`; cambiar el costo de un
 * articulo por la ficha y recibir una compra ejecutan las MISMAS consultas que antes de la mision
 * (el gancho nuevo del historial de precios no suma ni una) y ninguna SQL nombra lo nuevo; con la
 * extension pero sin formulas con la opcion prendida, un cambio de costo no escribe nada en el
 * producto. Cubre CA18 (parte del reset): `production_batch_sales` se vacia con el reset.
 *
 * El test de a2a `8_Sin_extension_no_cambia_nada_Test` (162 consultas por venta) sigue verde sin
 * tocarlo.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Sin_extension_a2b_no_cambia_nada_Test extends ProduccionDesdePedidosTestCase
{
    /** Este dueño NO tiene la extension de formulas (el de las otras clases si). */
    protected $con_formulas = false;

    /** Ni la de remitos: hay que medir un comercio sin nada de esto. */
    protected $con_remitos = false;

    /**
     * Cantidad de consultas SQL de un cambio de costo por la ficha (`PUT api/article/{id}`) de un
     * articulo comun, medida en develop ANTES de esta mision (con una operacion de calentamiento
     * igual en el mismo test). Si la rama nueva agrega una sola consulta al camino de un dueño sin
     * la extension, este numero se rompe: es la medicion de "delta 0" del PLAN (CA17).
     */
    const CONSULTAS_DE_UNA_FICHA_EN_LA_LINEA_BASE = 68;

    /**
     * Cantidad de consultas SQL de una compra recibida que cambia el costo de un articulo comun
     * (`POST api/provider-order`, con "actualizar precios"), medida en develop ANTES de esta mision
     * (con una compra de calentamiento igual en el mismo test).
     */
    const CONSULTAS_DE_UNA_COMPRA_EN_LA_LINEA_BASE = 122;

    /**
     * CA17: los tres endpoints nuevos devuelven 403 sin la extension.
     *
     * @group formulas
     * @test
     */
    public function test_endpoints_403()
    {
        /* La extension existe en el catalogo pero este dueño no la tiene. */
        $this->asegurar_extencion_formulas_en_catalogo();

        $this->getJson('api/production-plans/pending-orders')->assertStatus(403);
        $this->postJson('api/production-plans/analyze', ['sale_ids' => [1]])->assertStatus(403);
        $this->postJson('api/production-plans', ['sale_ids' => [1], 'client_token' => 'plan-sin-ext'])->assertStatus(403);
    }

    /**
     * CA17: la ficha con cambio de costo y la compra recibida con cambio de costo hacen las mismas
     * consultas que en la linea base y ninguna SQL nombra lo nuevo.
     *
     * @group formulas
     * @test
     */
    public function test_ficha_y_compra_sin_consultas_nuevas()
    {
        $a = $this->sucursal();

        $articulo = $this->articulo_con_stock('zz Articulo comun a2b', [$a->id => 50]);

        /* Calentamiento: una ficha y una compra iguales, para llenar caches y dejar estable el estado. */
        $this->cambiar_costo_por_ficha($articulo, 110)->assertStatus(200);
        $this->comprar_con_costo($articulo, $a, 1, 120);

        $consultas = [];

        \Illuminate\Support\Facades\DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        /* Ficha medida. */
        $antes_de_la_ficha = count($consultas);

        $this->cambiar_costo_por_ficha($articulo, 130)->assertStatus(200);

        $consultas_de_la_ficha = count($consultas) - $antes_de_la_ficha;

        $this->assertEquals(130.0, $this->costo_de($articulo), 'La ficha guardo el costo.');

        /* Compra medida. */
        $antes_de_la_compra = count($consultas);

        $this->comprar_con_costo($articulo, $a, 1, 140);

        $consultas_de_la_compra = count($consultas) - $antes_de_la_compra;

        $this->assertEquals(140.0, $this->costo_de($articulo), 'La compra cambio el costo.');

        /* Ninguna SQL menciona lo nuevo. */
        $prohibidas = ['cost_follows_formula', 'min_margin_percentage', 'production_batch_sales', 'batch_count'];

        foreach ($consultas as $sql) {
            foreach ($prohibidas as $palabra) {
                $this->assertStringNotContainsString($palabra, $sql, 'Un dueño sin la extension no puede ejecutar SQL de '.$palabra.'.');
            }
        }

        $this->assertGreaterThan(0, count($consultas), 'El listener vio las consultas.');

        /* Delta 0 contra la linea base. */
        $this->assertSame(
            self::CONSULTAS_DE_UNA_FICHA_EN_LA_LINEA_BASE,
            $consultas_de_la_ficha,
            'La ficha con cambio de costo de un dueño sin la extension tiene que hacer las mismas consultas que antes de la mision.'
        );

        $this->assertSame(
            self::CONSULTAS_DE_UNA_COMPRA_EN_LA_LINEA_BASE,
            $consultas_de_la_compra,
            'La compra con cambio de costo de un dueño sin la extension tiene que hacer las mismas consultas que antes de la mision.'
        );
    }

    /**
     * CA17 (con extension, sin opcion): un cambio de costo del insumo no escribe en el producto ni
     * deja eventos 'formula' si ninguna formula tiene prendida la opcion.
     *
     * @group formulas
     * @test
     */
    public function test_con_extension_sin_opcion_no_escribe()
    {
        $this->dar_extencion_formulas();

        $this->assertTrue(Schema::hasColumn('recipes', 'cost_follows_formula'), 'Falta la columna recipes.cost_follows_formula.');

        $e = $this->escenario_base();

        $recipe_id = $this->guardar_formula($this->payload_formula($e, ['cost_follows_formula' => 0]));

        $this->assertEquals(0, (int) DB::table('recipes')->where('id', $recipe_id)->value('cost_follows_formula'), 'Precondicion: la opcion esta apagada (hace falta que la columna exista).');

        $this->postJson('api/formulas/'.$recipe_id.'/use-cost')->assertStatus(200);

        $costo_del_producto = $this->costo_de($e['producto']);

        /* Se escuchan las escrituras a `articles` durante el cambio de costo del insumo. */
        $escrituras = [];

        DB::listen(function ($consulta) use (&$escrituras) {

            if (stripos($consulta->sql, 'update `articles`') === 0 && !empty($consulta->bindings)) {
                $escrituras[] = (int) end($consulta->bindings);
            }
        });

        $this->cambiar_costo_por_ficha($e['azucar'], 1700)->assertStatus(200);

        $this->assertEquals(1700.0, $this->costo_de($e['azucar']), 'Precondicion: el insumo cambio de costo.');
        $this->assertEquals($costo_del_producto, $this->costo_de($e['producto']), 'El producto conserva su costo.');
        $this->assertNotContains((int) $e['producto']->id, $escrituras, 'Nada escribe en la fila del producto.');
        $this->assertCount(0, $this->eventos_de_formula($e['producto']), 'Ningun evento con origen formula.');
    }

    /**
     * CA18 (reset): la tabla nueva se vacia con el reset de datos del cliente.
     *
     * @group formulas
     * @test
     */
    public function test_el_reset_vacia_production_batch_sales()
    {
        $this->assertContains(
            'production_batch_sales',
            CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR,
            'production_batch_sales es un dato de negocio: va en TABLAS_A_VACIAR.'
        );
    }
}
