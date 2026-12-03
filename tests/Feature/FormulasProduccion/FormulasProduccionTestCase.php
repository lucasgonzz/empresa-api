<?php

namespace Tests\Feature\FormulasProduccion;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\OrderProductionStatus;
use App\Models\ProductionBatch;
use App\Models\ProductionBatchMovementType;
use App\Models\ProductionBatchStatus;
use App\Models\Recipe;
use App\Models\RecipeRoute;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Lotes\LotesTestCase;

/**
 * Base comun de los tests de "Formulas y produccion" (mision formulas-produccion-lotes, bloque a2a).
 *
 * Hereda `LotesTestCase` (a1): de ahi salen la fecha fija (HOY = 2027-01-01 10:00), la extension de
 * lotes dada al dueño, los articulos con lotes sembrados y la lectura del invariante de lotes.
 *
 * ---------------------------------------------------------------------------------------------
 * CONTRATO DE LA API que fijan estos tests (el PLAN define el comportamiento; las claves del JSON
 * se fijan aca porque el PLAN no las enumera)
 * ---------------------------------------------------------------------------------------------
 *
 *  Formula (receta del producto + su ruta por defecto):
 *   - `POST api/formulas`            body: `article_id`, `yield_amount`, `waste_percentage`,
 *        `fixed_cost_percentage`, `inputs` = [{`article_id`, `formula_amount` (por tanda),
 *        `formula_unit`}]. Responde 201 `{model: {id, ...}}` (el `id` es el de la receta).
 *   - `PUT api/formulas/{id}`        mismo body. 200.
 *   - `GET api/formulas/{id}`        `{model, cost}`.
 *   - `POST api/formulas/preview-cost` mismo body que el store, no escribe: `{cost}`.
 *   - `POST api/formulas/{id}/use-cost` copia el costo por unidad al costo del articulo.
 *   - `cost` = `{lines: [{article_id, stock_amount, cost}], materials_cost, cost_with_fixed, unit_cost}`.
 *
 *  Orden de produccion:
 *   - `POST api/production-runs/preview` body: `recipe_id`, `amount`, `address_id`, `to_address_id`,
 *        `production_date`, `lot_code`, `expiration_date`, `obtained_amount`, `inputs` =
 *        [{`article_id`, `article_lot_id`}], `allow_missing_stock`, `client_token`.
 *        Responde 200 con: `tandas`, `inputs` = [{`article_id`, `formula_amount`, `formula_unit`,
 *        `exact_amount`, `amount` (en unidad de stock, ya redondeado), `lots` = [{`article_lot_id`,
 *        `code`, `expiration_date`, `amount`}], `shortage`, `cost`}], `materials_cost`,
 *        `total_cost`, `unit_cost`, `lot_code`, `expiration_date`, `warnings` (textos), `errors` (textos).
 *   - `POST api/production-runs`     mismo body. 201 `{model: {id, ...}}`; si el `client_token` ya
 *        existe devuelve 200 con la misma orden. Los 422 traen `message`.
 *   - `POST api/production-runs/{id}/cancel` 200 (anular).
 *   - Las ordenes viven en `production_batches` con `is_production_run = 1`.
 *
 *  Trazabilidad (`GET api/article-lots/{id}/trazabilidad`), filas nuevas:
 *   - `tipo = produccion` (en `de_donde_vino`): `production_batch_id`, `run_number`, `production_date`,
 *        `amount` y `inputs` = [{`article_id`, `article_name`, `lot_code`, `expiration_date`, `amount`}].
 *   - `tipo = consumo_produccion` (en `a_donde_fue`): `production_batch_id`, `run_number`,
 *        `product_name`, `product_lot_code`, `amount` (con signo).
 *
 * ---------------------------------------------------------------------------------------------
 * Reglas de esta base
 * ---------------------------------------------------------------------------------------------
 *  - Nada se supone de la base clonada: unidades de medida, estados de orden y la extension se
 *    arman DENTRO de la transaccion del test (se revierten solas). La base de testing puede venir
 *    sembrada o vacia; los tests funcionan igual.
 *  - Los nombres de los articulos del escenario son los que aparecen en los mensajes del PLAN
 *    (Leche, Estabilizante, Colorante, Cinta, "Balde helado DDL"): no llevan prefijo.
 *  - Todo se verifica leyendo la BASE, nunca el retorno de un helper.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
abstract class FormulasProduccionTestCase extends LotesTestCase
{
    /** Slug de la extension que gatea el modulo nuevo. */
    const SLUG_FORMULAS = 'formulas_produccion';

    /**
     * Si el setUp le da al dueño la extension `formulas_produccion`. Las clases de "sin extension"
     * lo apagan.
     *
     * @var bool
     */
    protected $con_formulas = true;

    /**
     * Contador para generar un `client_token` distinto por cada apertura de formulario simulada.
     *
     * @var int
     */
    protected $contador_de_tokens = 0;

    /**
     * setUp: deja los estados de orden y, si corresponde, la extension de formulas.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->asegurar_estados_de_orden();

        if ($this->con_formulas) {
            $this->dar_extencion_formulas();
        }
    }

    // ------------------------------------------------------------------------------------------
    // Extension, estados y unidades (precondiciones armadas dentro de la transaccion)
    // ------------------------------------------------------------------------------------------

    /**
     * Crea (si falta) la fila de la extension en el catalogo, sin asignarla a nadie.
     *
     * @return \App\Models\ExtencionEmpresa
     */
    protected function asegurar_extencion_formulas_en_catalogo()
    {
        $extencion = ExtencionEmpresa::where('slug', self::SLUG_FORMULAS)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG_FORMULAS,
                'name' => 'Fórmulas y producción',
            ]);
        }

        return $extencion;
    }

    /**
     * Le asigna al dueño de testing la extension `formulas_produccion`.
     *
     * @return \App\Models\ExtencionEmpresa
     */
    protected function dar_extencion_formulas()
    {
        $extencion = $this->asegurar_extencion_formulas_en_catalogo();

        $this->usuario()->extencions()->syncWithoutDetaching([$extencion->id]);

        return $extencion;
    }

    /**
     * Deja los tres estados de orden (Abierto, Cerrado, Cancelado). La base de testing no los trae
     * sembrados; el `slug` es unico global, por eso se busca antes de crear.
     *
     * @return void
     */
    protected function asegurar_estados_de_orden()
    {
        $estados = ['open' => 'Abierto', 'closed' => 'Cerrado', 'canceled' => 'Cancelado'];

        foreach ($estados as $slug => $nombre) {

            if (!ProductionBatchStatus::where('slug', $slug)->exists()) {
                ProductionBatchStatus::create([
                    'name'    => $nombre,
                    'slug'    => $slug,
                    'user_id' => $this->usuario()->id,
                ]);
            }
        }
    }

    /**
     * Id del estado de orden por slug ('closed', 'canceled').
     *
     * @param string $slug
     * @return int
     */
    protected function estado_de_orden_id($slug)
    {
        return (int) ProductionBatchStatus::where('slug', $slug)->value('id');
    }

    /**
     * Deja una unidad de medida con su magnitud y su factor base, buscandola por nombre (si no
     * existe la crea). `unidad_medidas` es un catalogo global sin user_id.
     *
     * @param string $nombre
     * @param string|null $magnitud  'mass', 'volume', 'length', 'unit' o null.
     * @param float|null $factor  Factor a la unidad base (g, ml, cm, unidad).
     * @return int  id de la unidad.
     */
    protected function unidad($nombre, $magnitud, $factor)
    {
        $fila = DB::table('unidad_medidas')->where('name', $nombre)->orderBy('id')->first();

        if (is_null($fila)) {
            $id = DB::table('unidad_medidas')->insertGetId([
                'name'       => $nombre,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $id = (int) $fila->id;
        }

        DB::table('unidad_medidas')->where('id', $id)->update([
            'magnitude'   => $magnitud,
            'base_factor' => $factor,
        ]);

        return (int) $id;
    }

    // ------------------------------------------------------------------------------------------
    // Escenario base del PLAN (§6)
    // ------------------------------------------------------------------------------------------

    /**
     * Cambia atributos de un articulo por SQL y recalcula su precio por el camino real
     * (`setFinalPrice`), como lo hace `crear_articulo`.
     *
     * @param \App\Models\Article $articulo
     * @param array $atributos
     * @return \App\Models\Article
     */
    protected function ajustar_articulo($articulo, $atributos)
    {
        DB::table('articles')->where('id', $articulo->id)->update($atributos);

        ArticleHelper::setFinalPrice(Article::find($articulo->id), $this->usuario()->id);

        return Article::find($articulo->id);
    }

    /**
     * Arma el escenario del PLAN: Leche (Litro, costo 1150; L1 3 l vence 10/01/2027 a 1100 y L2 40 l
     * vence 20/01/2027 a 1150), Azucar (Kilo, 1500, stock 50), Estabilizante (Kilo, 20000, stock 5)
     * y el producto "Balde helado DDL" (Unidad, vida util 180 dias). Todo en la sucursal principal.
     *
     * @param bool $con_lotes  false = Leche sin lotes (stock 43) y producto sin lotes.
     * @return array  claves: a (Address), leche, azucar, estabilizante, producto, lotes (code => id),
     *                unidad_id, kilo_id, litro_id.
     */
    protected function escenario_base($con_lotes = true)
    {
        $a = $this->sucursal();

        $unidad_id = $this->unidad('Unidad', 'unit', 1);
        $kilo_id   = $this->unidad('Kilo', 'mass', 1000);
        $litro_id  = $this->unidad('Litro', 'volume', 1000);

        $lotes = [];

        if ($con_lotes) {

            list($leche, $lotes) = $this->articulo_con_lotes('Leche', [
                ['code' => 'L1', 'vence' => '2027-01-10', 'saldos' => [$a->id => 3]],
                ['code' => 'L2', 'vence' => '2027-01-20', 'saldos' => [$a->id => 40]],
            ]);

            DB::table('article_lots')->where('id', $lotes['L1'])->update(['cost' => 1100]);
            DB::table('article_lots')->where('id', $lotes['L2'])->update(['cost' => 1150]);

        } else {

            $leche = $this->articulo_con_stock('Leche', [$a->id => 43]);
        }

        $leche = $this->ajustar_articulo($leche, ['unidad_medida_id' => $litro_id, 'cost' => 1150]);

        $azucar = $this->articulo_con_stock('Azucar', [$a->id => 50]);
        $azucar = $this->ajustar_articulo($azucar, ['unidad_medida_id' => $kilo_id, 'cost' => 1500]);

        $estabilizante = $this->articulo_con_stock('Estabilizante', [$a->id => 5]);
        $estabilizante = $this->ajustar_articulo($estabilizante, ['unidad_medida_id' => $kilo_id, 'cost' => 20000]);

        $producto = $this->articulo_con_stock('Balde helado DDL', []);
        $producto = $this->ajustar_articulo($producto, ['unidad_medida_id' => $unidad_id, 'vida_util_dias' => 180]);

        if ($con_lotes) {
            $this->activar_lotes($producto, 1)->assertStatus(200);
            $producto = Article::find($producto->id);
        }

        return [
            'a'             => $a,
            'leche'         => $leche,
            'azucar'        => $azucar,
            'estabilizante' => $estabilizante,
            'producto'      => $producto,
            'lotes'         => $lotes,
            'unidad_id'     => $unidad_id,
            'kilo_id'       => $kilo_id,
            'litro_id'      => $litro_id,
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Llamadas a los endpoints nuevos
    // ------------------------------------------------------------------------------------------

    /**
     * Insumos de la formula del PLAN: Leche 2900 ml, Azucar 800 g, Estabilizante 15 g (por tanda).
     *
     * @param array $e  Escenario de `escenario_base`.
     * @return array
     */
    protected function insumos_base($e)
    {
        return [
            ['article_id' => $e['leche']->id, 'formula_amount' => 2900, 'formula_unit' => 'ml'],
            ['article_id' => $e['azucar']->id, 'formula_amount' => 800, 'formula_unit' => 'g'],
            ['article_id' => $e['estabilizante']->id, 'formula_amount' => 15, 'formula_unit' => 'g'],
        ];
    }

    /**
     * Body de la formula del PLAN (rinde 2, merma 0 %, costos fijos 10 %).
     *
     * @param array $e  Escenario.
     * @param array $extra  Claves a pisar.
     * @return array
     */
    protected function payload_formula($e, $extra = [])
    {
        return array_merge([
            'article_id'            => $e['producto']->id,
            'yield_amount'          => 2,
            'waste_percentage'      => 0,
            'fixed_cost_percentage' => 10,
            'inputs'                => $this->insumos_base($e),
        ], $extra);
    }

    /**
     * Guarda una formula por el endpoint real y devuelve el id de la receta.
     *
     * @param array $payload
     * @return int
     */
    protected function guardar_formula($payload)
    {
        $respuesta = $this->postJson('api/formulas', $payload);

        $respuesta->assertStatus(201);

        $id = $respuesta->json('model.id');

        $this->assertNotNull($id, 'El POST de la formula tiene que devolver model.id.');

        return (int) $id;
    }

    /**
     * Body de una orden de produccion en la sucursal principal, con un `client_token` nuevo.
     *
     * @param int $recipe_id
     * @param float $cantidad
     * @param array $extra  Claves a pisar.
     * @return array
     */
    protected function payload_orden($recipe_id, $cantidad, $extra = [])
    {
        $this->contador_de_tokens++;

        $a = $this->sucursal();

        return array_merge([
            'recipe_id'     => $recipe_id,
            'amount'        => $cantidad,
            'address_id'    => $a->id,
            'to_address_id' => $a->id,
            'client_token'  => 'tok-formulas-'.$this->contador_de_tokens,
        ], $extra);
    }

    /**
     * Confirma una orden por el endpoint real (espera 201) y devuelve el id.
     *
     * @param int $recipe_id
     * @param float $cantidad
     * @param array $extra
     * @return int
     */
    protected function confirmar_orden($recipe_id, $cantidad, $extra = [])
    {
        $respuesta = $this->postJson('api/production-runs', $this->payload_orden($recipe_id, $cantidad, $extra));

        $respuesta->assertStatus(201);

        $id = $respuesta->json('model.id');

        $this->assertNotNull($id, 'El POST de la orden tiene que devolver model.id.');

        return (int) $id;
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base
    // ------------------------------------------------------------------------------------------

    /**
     * Fila de una orden de produccion.
     *
     * @param int $id
     * @return object|null
     */
    protected function orden($id)
    {
        return DB::table('production_batches')->where('id', $id)->first();
    }

    /**
     * Fila del pivot de la ruta por defecto de una formula para un insumo.
     *
     * @param int $recipe_id
     * @param int $article_id
     * @return object|null
     */
    protected function pivot_de_formula($recipe_id, $article_id)
    {
        return DB::table('article_recipe_route')
            ->join('recipe_routes', 'recipe_routes.id', '=', 'article_recipe_route.recipe_route_id')
            ->where('recipe_routes.recipe_id', $recipe_id)
            ->where('recipe_routes.is_default', 1)
            ->where('article_recipe_route.article_id', $article_id)
            ->select('article_recipe_route.*')
            ->first();
    }

    /**
     * Linea de un insumo dentro de la lista de la vista previa o del costo.
     *
     * @param array $filas
     * @param int $article_id
     * @return array|null
     */
    protected function fila_de_articulo($filas, $article_id)
    {
        foreach ($filas as $fila) {
            if ((int) $fila['article_id'] === (int) $article_id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * Cantidad que la vista previa propone sacar de un lote, o null si no lo propone.
     *
     * @param array $fila  Fila de insumo de la vista previa.
     * @param int $lote_id
     * @return float|null
     */
    protected function parte_del_lote($fila, $lote_id)
    {
        foreach ($fila['lots'] as $parte) {
            if ((int) $parte['article_lot_id'] === (int) $lote_id) {
                return (float) $parte['amount'];
            }
        }

        return null;
    }

    /**
     * Cantidad de movimientos de stock de un articulo con un concepto.
     *
     * @param \App\Models\Article $articulo
     * @param string $concepto
     * @return int
     */
    protected function cantidad_de_movimientos($articulo, $concepto)
    {
        return $this->movimientos($articulo, $concepto)->count();
    }

    /**
     * Verifica el invariante de lotes de un articulo en la sucursal principal.
     *
     * @param \App\Models\Article $articulo
     * @return void
     */
    protected function assert_invariante_en_principal($articulo)
    {
        $this->assert_invariante($articulo, $this->sucursal()->id);
    }

    // ------------------------------------------------------------------------------------------
    // Fixture de Produccion V2 (la base de testing no trae nada sembrado de produccion)
    // ------------------------------------------------------------------------------------------

    /**
     * Arma un lote de Produccion V2: un insumo con stock global 100, un producto con stock 0, una
     * receta con su ruta (el insumo se consume en el estado "Corte"), el lote V2 y un tipo de
     * movimiento. Mismo armado que `ProduccionV2TestCase`, que no se puede heredar desde aca.
     *
     * @return array  claves: insumo, producto, lote, tipo, estado.
     */
    protected function armar_v2()
    {
        $user_id = $this->usuario()->id;

        $insumo = Article::create(['name' => 'zz Insumo V2', 'stock' => 100, 'cost' => 100, 'status' => 'active', 'user_id' => $user_id]);

        $producto = Article::create(['name' => 'zz Producto V2', 'stock' => 0, 'cost' => 100, 'status' => 'active', 'user_id' => $user_id]);

        $estado = OrderProductionStatus::create(['name' => 'Corte', 'position' => 1, 'user_id' => $user_id]);

        $receta = Recipe::create(['name' => $producto->name, 'article_id' => $producto->id, 'user_id' => $user_id]);

        $ruta = RecipeRoute::create(['recipe_id' => $receta->id, 'is_default' => 0]);

        $ruta->articles()->attach($insumo->id, [
            'amount'                     => 2,
            'order_production_status_id' => $estado->id,
        ]);

        $en_proceso = ProductionBatchStatus::where('slug', 'in_progress')->first();

        if (is_null($en_proceso)) {
            $en_proceso = ProductionBatchStatus::create(['name' => 'En proceso', 'slug' => 'in_progress', 'user_id' => $user_id]);
        }

        $lote = ProductionBatch::create([
            'article_id'                 => $producto->id,
            'recipe_id'                  => $receta->id,
            'recipe_route_id'            => $ruta->id,
            'production_batch_status_id' => $en_proceso->id,
            'planned_amount'             => 10,
            'user_id'                    => $user_id,
        ]);

        $tipo = ProductionBatchMovementType::where('slug', 'start')->first();

        if (is_null($tipo)) {
            $tipo = ProductionBatchMovementType::create(['name' => 'Inicio', 'slug' => 'start', 'user_id' => $user_id]);
        }

        return [
            'insumo'   => $insumo,
            'producto' => $producto,
            'lote'     => $lote,
            'tipo'     => $tipo,
            'estado'   => $estado,
        ];
    }

    /**
     * Body de un movimiento V2 hacia el estado "Corte" (consume 2 insumos por unidad).
     *
     * @param array $v2  Resultado de `armar_v2`.
     * @param int $cantidad
     * @return array
     */
    protected function payload_movimiento_v2($v2, $cantidad)
    {
        return [
            'production_batch_id'               => $v2['lote']->id,
            'production_batch_movement_type_id' => $v2['tipo']->id,
            'to_order_production_status_id'     => $v2['estado']->id,
            'amount'                            => $cantidad,
        ];
    }
}
