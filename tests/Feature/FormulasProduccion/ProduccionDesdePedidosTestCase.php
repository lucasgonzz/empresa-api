<?php

namespace Tests\Feature\FormulasProduccion;

use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\ProductionBatch;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Remitos\RemitosEscenarios;

/**
 * Base comun de los tests de "Produccion desde pedidos" (mision produccion-desde-pedidos, bloque a2b).
 *
 * Hereda `FormulasProduccionTestCase` (a2a: formulas, ordenes, lotes) y suma el trait
 * `RemitosEscenarios` (a3a: ventas por remitos y remitos). HOY = 2027-01-01 (fijo, de `LotesTestCase`).
 *
 * ---------------------------------------------------------------------------------------------
 * CONTRATO DE LA API que fijan estos tests (el PLAN define el comportamiento; las claves del JSON
 * se fijan aca porque el PLAN no las enumera)
 * ---------------------------------------------------------------------------------------------
 *
 *  Pedidos pendientes
 *   - `GET api/production-plans/pending-orders` -> 200 `{sales: [...]}`: cada venta es la de
 *        `DeliveryNotePendingHelper::ventas_pendientes` (`sale_id`, `num`, `client_name`,
 *        `pending_amount`, `items` = [{`article_id`, `pending`}]). Sin `remitos_entregas`:
 *        200 `{requires_extension: 'remitos_entregas', sales: []}`.
 *
 *  Analisis (no escribe)
 *   - `POST api/production-plans/analyze` body `sale_ids` -> 200:
 *        `products` = [{`recipe_id`, `article_id`, `article_name`, `pending`, `stock_available`,
 *            `planned`, `to_produce`, `batch_count`, `unit_cost`, `sales` = [{`sale_id`, `num`,
 *            `client_name`, `pending`}]}],
 *        `without_formula` = [{`article_id`, `name`, `pending`, `stock_available`}],
 *        `with_variants` = [{`article_id`, `name`, `pending`, `message`}],
 *        `inputs` = [{`article_id`, `name`, `amount` (unidad de stock), `stock_unit`,
 *            `stock_available`, `shortage`}],
 *        `estimated_cost`, `warnings` (textos).
 *        Errores de negocio: 422 con `message`.
 *
 *  Generar ordenes planificadas
 *   - `POST api/production-plans` body `sale_ids`, `production_date`, `client_token`, `items`
 *        (opcional, [{`recipe_id`, `amount`}]) -> 201 `{models: [orden...], warnings: [textos]}`;
 *        con un `client_token` ya usado: 200 con las mismas ordenes. Cada orden es una fila de
 *        `production_batches` (`is_production_run = 1`, estado `open`, `source = 'orders'`).
 *
 *  Producir / anular una planificada (cambios a2a)
 *   - `POST api/production-runs` body `recipe_id`, `planned_run_id`, `client_token` (y, si hace
 *        falta, `allow_missing_stock`) -> 200/201 `{model: {id, ...}}` con la MISMA orden cerrada.
 *   - `POST api/production-runs/{id}/cancel` sobre una planificada -> 200, estado `canceled`.
 *
 *   - `GET api/production-runs/{id}` suma `model.sales` = [{`sale_id`, `num`, `client_name`, `amount`}]
 *        (los pedidos que cubre la orden).
 *
 *  Margen contra precio
 *   - `GET api/formulas` -> `models[i].margin`; `GET api/formulas/{id}` -> `margin` (al lado de
 *        `model` y `cost`). `margin` = {`sale_price`, `net_sale_price`, `margin_amount`,
 *        `margin_percentage`, `below_min_margin`}; sin precio de venta todo va en null.
 *   - `POST/PUT api/formulas` aceptan `cost_follows_formula` (0/1) y `min_margin_percentage`.
 *
 *  Parte de produccion
 *   - `ProductionRunSheetHelper::sheet(ProductionBatch $orden)` devuelve un array:
 *        `status` ('Planificada'|'Producida'|'Anulada'), `run_number`, `production_date` ('d/m/Y'),
 *        `article_name`, `amount`, `lot_code` (planificada: "L-... (propuesto)"), `expiration_date`
 *        ('d/m/Y'), `inputs` = [{`article_id`, `article_name`, `formula_amount` (total de la orden en
 *        unidad de formula), `formula_unit`, `stock_amount`, `stock_unit`, `lots` = [{`code`,
 *        `amount`, `expiration_date` ('d/m/Y')}], `shortage`}], `sales` = [{`sale_id`, `num`,
 *        `client_name`, `amount`}].
 *   - `ProductionRunSheetHelper::sheets_of_day(ProductionBatch $orden)`: lista de esos arrays (una
 *        por orden no anulada del mismo dueño y fecha, por `run_number`).
 *   - `GET production-run/pdf/{id}` (web) y `?day=1`: el PDF (los bytes empiezan con `%PDF`).
 *
 * Reglas de esta base
 *  - Todo se verifica leyendo la BASE, nunca el retorno de un helper (salvo los helpers de datos
 *    puros del parte, que son parte del contrato).
 *  - Cada test arma sus datos dentro de la transaccion (se revierten solos).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
abstract class ProduccionDesdePedidosTestCase extends FormulasProduccionTestCase
{
    use RemitosEscenarios;

    /**
     * Si el setUp le da al dueño la extension `remitos_entregas`.
     *
     * @var bool
     */
    protected $con_remitos = true;

    /**
     * Contador para generar un `client_token` distinto por cada pedido de planificacion.
     *
     * @var int
     */
    protected $contador_de_tokens_de_plan = 0;

    /**
     * setUp: lo de formulas y lotes, mas remitos (extension y conceptos).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->con_remitos) {
            $this->dar_extencion_remitos();
        }

        $this->asegurar_conceptos_remitos();
    }

    // ------------------------------------------------------------------------------------------
    // Escenario del PLAN (§6)
    // ------------------------------------------------------------------------------------------

    /**
     * Arma el escenario de pedidos del PLAN: la base de a2a (Leche con lotes L1/L2, Azucar,
     * Estabilizante, "Balde helado DDL" con la formula del PLAN) con el Balde en 14 unidades (lote
     * L0 que vence 01/06/2027), "Pote chocolate" (sin lotes, stock 0; Leche 1000 ml + Azucar 500 g,
     * rinde 1, fijos 0), "Cucurucho" (sin formula, stock 100) y dos ventas por remitos:
     *  - V1 a "Heladería Sur": Balde 20, Cucurucho 50.
     *  - V2 a "Heladería Centro": Balde 10, Pote 25, con un remito de Balde 2 (stock 12, pendiente 8).
     *
     * @return array  claves: a, leche, azucar, estabilizante, producto, balde, pote, cucurucho,
     *                lotes (code => id, de la leche), lote_l0, recipe_balde, recipe_pote, v1, v2,
     *                sur, centro, unidad_id, kilo_id, litro_id.
     */
    protected function escenario_pedidos()
    {
        $a = $this->sucursal();

        $unidad_id = $this->unidad('Unidad', 'unit', 1);
        $kilo_id   = $this->unidad('Kilo', 'mass', 1000);
        $litro_id  = $this->unidad('Litro', 'volume', 1000);

        /* Insumos: igual que la base de a2a. */
        list($leche, $lotes) = $this->articulo_con_lotes('Leche', [
            ['code' => 'L1', 'vence' => '2027-01-10', 'saldos' => [$a->id => 3]],
            ['code' => 'L2', 'vence' => '2027-01-20', 'saldos' => [$a->id => 40]],
        ]);

        DB::table('article_lots')->where('id', $lotes['L1'])->update(['cost' => 1100]);
        DB::table('article_lots')->where('id', $lotes['L2'])->update(['cost' => 1150]);

        $leche = $this->ajustar_articulo($leche, ['unidad_medida_id' => $litro_id, 'cost' => 1150]);

        $azucar = $this->articulo_con_stock('Azucar', [$a->id => 50]);
        $azucar = $this->ajustar_articulo($azucar, ['unidad_medida_id' => $kilo_id, 'cost' => 1500]);

        $estabilizante = $this->articulo_con_stock('Estabilizante', [$a->id => 5]);
        $estabilizante = $this->ajustar_articulo($estabilizante, ['unidad_medida_id' => $kilo_id, 'cost' => 20000]);

        /* Productos: el Balde ya tiene 14 en el lote L0 (usa lotes); el Pote no usa lotes. */
        list($balde, $lotes_balde) = $this->articulo_con_lotes('Balde helado DDL', [
            ['code' => 'L0', 'vence' => '2027-06-01', 'saldos' => [$a->id => 14]],
        ]);

        $balde = $this->ajustar_articulo($balde, ['unidad_medida_id' => $unidad_id, 'vida_util_dias' => 180]);

        $pote = $this->articulo_con_stock('Pote chocolate', []);
        $pote = $this->ajustar_articulo($pote, ['unidad_medida_id' => $unidad_id]);

        $cucurucho = $this->articulo_con_stock('Cucurucho', [$a->id => 100]);

        $e = [
            'a'             => $a,
            'leche'         => $leche,
            'azucar'        => $azucar,
            'estabilizante' => $estabilizante,
            'producto'      => $balde,
            'balde'         => $balde,
            'pote'          => $pote,
            'cucurucho'     => $cucurucho,
            'lotes'         => $lotes,
            'lote_l0'       => $lotes_balde['L0'],
            'unidad_id'     => $unidad_id,
            'kilo_id'       => $kilo_id,
            'litro_id'      => $litro_id,
        ];

        /* Formulas: la del PLAN para el Balde y la del Pote. */
        $e['recipe_balde'] = $this->guardar_formula($this->payload_formula($e));

        $e['recipe_pote'] = $this->guardar_formula([
            'article_id'            => $pote->id,
            'yield_amount'          => 1,
            'waste_percentage'      => 0,
            'fixed_cost_percentage' => 0,
            'inputs'                => [
                ['article_id' => $leche->id, 'formula_amount' => 1000, 'formula_unit' => 'ml'],
                ['article_id' => $azucar->id, 'formula_amount' => 500, 'formula_unit' => 'g'],
            ],
        ]);

        /* Pedidos: dos ventas por remitos. */
        $e['sur']    = $this->remitos_cliente('Heladería Sur');
        $e['centro'] = $this->remitos_cliente('Heladería Centro');

        $e['v1'] = $this->venta_por_remitos([[$balde, 20, 4000], [$cucurucho, 50, 100]], $e['sur']);
        $e['v2'] = $this->venta_por_remitos([[$balde, 10, 4000], [$pote, 25, 2500]], $e['centro']);

        /* Remito de V2: 2 baldes del lote L0 (el stock del Balde queda en 12). */
        $this->remito_ok($e['v2'], [[$balde, 2, [[$e['lote_l0'], 2]]]]);

        /* Precondicion (con lo que a3a ya hace hoy): el escenario es el del PLAN. */
        $this->assertEquals(12.0, $this->stock($balde), 'Precondicion: el Balde quedo en 12.');
        $this->assertEquals(20.0, $this->pendiente_de($e['v1'])[$balde->id]['pending'], 'Precondicion: V1 pide 20 Baldes.');
        $this->assertEquals(8.0, $this->pendiente_de($e['v2'])[$balde->id]['pending'], 'Precondicion: a V2 le faltan 8 Baldes.');
        $this->assertEquals(25.0, $this->pendiente_de($e['v2'])[$pote->id]['pending'], 'Precondicion: V2 pide 25 Potes.');

        return $e;
    }

    // ------------------------------------------------------------------------------------------
    // Llamadas a los endpoints nuevos
    // ------------------------------------------------------------------------------------------

    /**
     * Ids de las ventas para el cuerpo de un pedido.
     *
     * @param array $ventas  Lista de `Sale`.
     * @return array
     */
    protected function ids_de_ventas($ventas)
    {
        $ids = [];

        foreach ($ventas as $venta) {
            $ids[] = (int) $venta->id;
        }

        return $ids;
    }

    /**
     * Pide el analisis de produccion de unas ventas (no escribe).
     *
     * @param array $ventas  Lista de `Sale`.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function analizar($ventas)
    {
        return $this->postJson('api/production-plans/analyze', ['sale_ids' => $this->ids_de_ventas($ventas)]);
    }

    /**
     * Genera las ordenes planificadas de unas ventas, con la fecha 2027-01-02 y un token nuevo.
     *
     * @param array $ventas  Lista de `Sale`.
     * @param array $extra  Claves del cuerpo a pisar (production_date, client_token, items...).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function planificar($ventas, $extra = [])
    {
        $this->contador_de_tokens_de_plan++;

        return $this->postJson('api/production-plans', array_merge([
            'sale_ids'        => $this->ids_de_ventas($ventas),
            'production_date' => '2027-01-02',
            'client_token'    => 'plan-test-'.$this->contador_de_tokens_de_plan,
        ], $extra));
    }

    /**
     * Genera las ordenes planificadas de V1 + V2 (espera 201) y devuelve los ids de las ordenes en
     * orden de numero (la 1 es el Balde y la 2 el Pote).
     *
     * @param array $e  Escenario de `escenario_pedidos`.
     * @param array $extra
     * @return array  [id de la orden 1, id de la orden 2].
     */
    protected function planificar_v1_v2($e, $extra = [])
    {
        $respuesta = $this->planificar([$e['v1'], $e['v2']], $extra);

        $respuesta->assertStatus(201);

        $ordenes = $this->ordenes_planificadas();

        $this->assertCount(2, $ordenes, 'V1 + V2 generan dos ordenes planificadas.');

        return [(int) $ordenes[0]->id, (int) $ordenes[1]->id];
    }

    /**
     * Producto del analisis por articulo, o null si no esta.
     *
     * @param array $analisis  JSON del analisis.
     * @param int $article_id
     * @return array|null
     */
    protected function producto_del_analisis($analisis, $article_id)
    {
        foreach ($analisis['products'] as $producto) {
            if ((int) $producto['article_id'] === (int) $article_id) {
                return $producto;
            }
        }

        return null;
    }

    /**
     * Baja el parte de produccion por la ruta web y devuelve [respuesta, bytes del PDF].
     *
     * El PDF sale por dos caminos validos: un `echo` de fpdf (en CLI no manda cabeceras) o el cuerpo
     * de la respuesta. Se atrapa el `echo` con un buffer propio y se devuelve el que tenga contenido.
     *
     * @param int $orden_id
     * @param bool $del_dia  true = `?day=1`.
     * @return array  [\Illuminate\Testing\TestResponse, string]
     */
    protected function bajar_parte($orden_id, $del_dia = false)
    {
        ob_start();

        try {
            $respuesta = $this->get('production-run/pdf/'.$orden_id.($del_dia ? '?day=1' : ''));
        } finally {
            $salida = ob_get_clean();
        }

        $cuerpo = (string) $respuesta->getContent();

        return [$respuesta, $cuerpo !== '' ? $cuerpo : (string) $salida];
    }

    // ------------------------------------------------------------------------------------------
    // Costos de articulos (recalculo automatico, CA14-CA17)
    // ------------------------------------------------------------------------------------------

    /**
     * Cambia el costo de un articulo por la ficha (`PUT api/article/{id}`), como el formulario del
     * listado: manda el modelo entero con el costo nuevo.
     *
     * @param \App\Models\Article $articulo
     * @param float $costo
     * @return \Illuminate\Testing\TestResponse
     */
    protected function cambiar_costo_por_ficha($articulo, $costo)
    {
        $actual = Article::find($articulo->id);

        $payload = array_merge($actual->getAttributes(), [
            'id'                 => $actual->id,
            'cost'               => $costo,
            'cost_incluye_iva'   => 0,
            'price_types'        => [],
            'price_type_monedas' => [],
            'tags'               => [],
        ]);

        return $this->putJson('api/article/'.$actual->id, $payload);
    }

    /**
     * Compra recibida de un articulo con "actualizar precios" prendido (el costo del articulo pasa a
     * ser el de la compra), por el endpoint real.
     *
     * @param \App\Models\Article $articulo
     * @param \App\Models\Address $address  Deposito que recibe.
     * @param float $cantidad
     * @param float $costo
     * @return \App\Models\ProviderOrder
     */
    protected function comprar_con_costo($articulo, $address, $cantidad, $costo)
    {
        $payload = $this->payload_compra_de($articulo, $address, $cantidad, $costo);

        $payload['update_prices'] = 1;

        return $this->crear_compra_con($payload);
    }

    /**
     * Costo guardado de un articulo, leido de la base.
     *
     * @param \App\Models\Article|int $articulo
     * @return float
     */
    protected function costo_de($articulo)
    {
        $id = is_object($articulo) ? $articulo->id : $articulo;

        return (float) DB::table('articles')->where('id', $id)->value('cost');
    }

    /**
     * Eventos del historial de precios de un articulo con origen 'formula' (los que deja el
     * recalculo automatico del costo).
     *
     * @param \App\Models\Article|int $articulo
     * @return array  Lista de filas de `price_changes`.
     */
    protected function eventos_de_formula($articulo)
    {
        $id = is_object($articulo) ? $articulo->id : $articulo;

        return DB::table('price_changes')->where('article_id', $id)->where('origen', 'formula')->orderBy('id')->get()->all();
    }

    /**
     * Guarda la formula del PLAN para el producto del escenario base con el recalculo automatico
     * del costo prendido.
     *
     * @param array $e  Escenario de `escenario_base`.
     * @param array $extra  Claves a pisar.
     * @return int  Id de la receta.
     */
    protected function guardar_formula_con_costo_automatico($e, $extra = [])
    {
        return $this->guardar_formula($this->payload_formula($e, array_merge(['cost_follows_formula' => 1], $extra)));
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base
    // ------------------------------------------------------------------------------------------

    /**
     * Ordenes de produccion del dueño del fixture (`is_production_run = 1`) por numero de orden.
     *
     * @return array  Lista de filas (objetos).
     */
    protected function ordenes_de_produccion()
    {
        return DB::table('production_batches')
            ->where('user_id', $this->usuario()->id)
            ->where('is_production_run', 1)
            ->orderBy('run_number')
            ->get()
            ->all();
    }

    /**
     * Ordenes planificadas (`source = 'orders'`) del dueño del fixture por numero de orden.
     *
     * @return array  Lista de filas (objetos).
     */
    protected function ordenes_planificadas()
    {
        return DB::table('production_batches')
            ->where('user_id', $this->usuario()->id)
            ->where('is_production_run', 1)
            ->where('source', 'orders')
            ->orderBy('run_number')
            ->get()
            ->all();
    }

    /**
     * Pedidos que cubre una orden: [[sale_id, article_id, amount]] ordenados por venta.
     *
     * @param int $orden_id
     * @return array
     */
    protected function pedidos_de_orden($orden_id)
    {
        $filas = DB::table('production_batch_sales')
            ->where('production_batch_id', $orden_id)
            ->orderBy('sale_id')
            ->get();

        $resultado = [];

        foreach ($filas as $fila) {
            $resultado[] = [(int) $fila->sale_id, (int) $fila->article_id, (float) $fila->amount];
        }

        return $resultado;
    }

    /**
     * Cantidad de movimientos de stock de todo el sistema (para medir "no se movio nada").
     *
     * @return int
     */
    protected function cantidad_de_movimientos_de_stock()
    {
        return (int) DB::table('stock_movements')->count();
    }

    /**
     * Estado de una orden como slug ('open', 'closed', 'canceled').
     *
     * @param int $orden_id
     * @return string|null
     */
    protected function slug_de_estado_de_orden($orden_id)
    {
        $estado_id = DB::table('production_batches')->where('id', $orden_id)->value('production_batch_status_id');

        return DB::table('production_batch_statuses')->where('id', $estado_id)->value('slug');
    }

    /**
     * Le saca al dueño la extension `formulas_produccion` (sigue en el catalogo).
     *
     * @return void
     */
    protected function quitar_extencion_formulas()
    {
        $extencion = ExtencionEmpresa::where('slug', self::SLUG_FORMULAS)->first();

        if (!is_null($extencion)) {
            $this->usuario()->extencions()->detach($extencion->id);
        }
    }

    /**
     * Siembra una orden planificada de OTRO dueño (para probar que no se toca ni se baja).
     *
     * @return int  Id de la orden ajena.
     */
    protected function sembrar_orden_ajena()
    {
        $otro = $this->remitos_otro_duenio();

        $abierto = DB::table('production_batch_statuses')->where('slug', 'open')->value('id');

        $orden = ProductionBatch::create([
            'user_id'                    => $otro,
            'is_production_run'          => 1,
            'run_number'                 => 1,
            'production_batch_status_id' => $abierto,
            'planned_amount'             => 5,
        ]);

        return (int) $orden->id;
    }
}
