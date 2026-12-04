<?php

namespace App\Http\Controllers\Helpers\formulas;

use App\Http\Controllers\Helpers\remitos\DeliveryNotePendingHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\Address;
use App\Models\Article;
use App\Models\ProductionBatch;
use App\Models\ProductionBatchSale;
use App\Models\Recipe;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Produccion desde pedidos (mision produccion-desde-pedidos, a2b): a partir de las ventas por
 * remitos con algo pendiente, calcula cuanto hay que producir de cada producto con formula y genera
 * las ordenes de produccion PLANIFICADAS (estado abierto, no mueven stock).
 *
 * A producir = pendiente de los pedidos elegidos - stock del producto en su deposito de destino -
 * lo ya planificado en ordenes abiertas (minimo 0). El stock no se reserva por pedido.
 */
class ProductionPlanHelper
{
    /** Extension que hace falta ademas de `formulas_produccion`: de ahi salen los pedidos. */
    const EXTENSION_REMITOS = 'remitos_entregas';

    /** Texto del 422 cuando el comercio no tiene remitos. */
    const MENSAJE_SIN_REMITOS = 'Para producir desde pedidos activá la extensión Remitos y entregas.';

    /** Texto del 422 cuando ninguna venta elegida sirve. */
    const MENSAJE_SIN_PEDIDOS = 'Elegí al menos un pedido con algo por entregar.';

    /** Texto de los renglones con variante. */
    const MENSAJE_VARIANTES = 'Los artículos con variantes no se planifican desde pedidos: cargá la orden a mano.';

    /**
     * ¿El dueño tiene la extension de remitos?
     *
     * @param int $owner_id
     * @return bool
     */
    public static function has_remitos($owner_id)
    {
        return UserHelper::hasExtencion(self::EXTENSION_REMITOS, User::find($owner_id));
    }

    /**
     * Ventas por remitos con pendiente (la lista de la solapa "Desde pedidos").
     *
     * @param int $owner_id
     * @return array  Sin remitos: ['requires_extension' => 'remitos_entregas', 'sales' => []];
     *                si no, ['sales' => lista de `DeliveryNotePendingHelper::ventas_pendientes`].
     */
    public static function pending_orders($owner_id)
    {
        if (!self::has_remitos($owner_id)) {
            return ['requires_extension' => self::EXTENSION_REMITOS, 'sales' => []];
        }

        return ['sales' => DeliveryNotePendingHelper::ventas_pendientes($owner_id)];
    }

    /**
     * Analisis de produccion de unas ventas: no escribe nada.
     *
     * @param int $owner_id  Dueño.
     * @param array $sale_ids  Ventas elegidas (las ajenas, las que no son por remitos o sin pendiente se ignoran).
     * @param array $overrides  [recipe_id => cantidad a producir] que pisa lo calculado.
     * @return array  products, without_formula, with_variants, inputs, estimated_cost, warnings.
     * @throws \InvalidArgumentException  Sin remitos o sin ningun pedido valido.
     */
    public static function analyze($owner_id, $sale_ids, $overrides = [])
    {
        if (!self::has_remitos($owner_id)) {
            throw new InvalidArgumentException(self::MENSAJE_SIN_REMITOS);
        }

        $owner = User::find($owner_id);

        // Solo ventas del dueño, por remitos.
        $ventas = empty($sale_ids) ? collect() : Sale::where('user_id', $owner_id)
            ->where('uses_delivery_notes', 1)
            ->whereIn('id', array_map('intval', (array) $sale_ids))
            ->with('client:id,name')
            ->get(['id', 'num', 'client_id'])
            ->keyBy('id');

        $calculado = DeliveryNotePendingHelper::calcular($ventas->keys()->all());

        // Pendiente por producto (sin variante) y renglones con variante.
        $por_producto = [];
        $con_variantes = [];
        $hay_pedidos = false;

        foreach ($ventas as $venta_id => $venta) {

            foreach (isset($calculado[$venta_id]) ? $calculado[$venta_id] : [] as $renglon) {

                if ($renglon['pending'] <= 0) {
                    continue;
                }

                $hay_pedidos = true;

                $article_id = (int) $renglon['article_id'];

                if (!is_null($renglon['article_variant_id'])) {

                    if (!isset($con_variantes[$article_id])) {
                        $con_variantes[$article_id] = ['article_id' => $article_id, 'name' => $renglon['article_name'], 'pending' => 0.0, 'message' => self::MENSAJE_VARIANTES];
                    }

                    $con_variantes[$article_id]['pending'] += $renglon['pending'];

                    continue;
                }

                if (!isset($por_producto[$article_id])) {
                    $por_producto[$article_id] = ['name' => $renglon['article_name'], 'pending' => 0.0, 'sales' => []];
                }

                $por_producto[$article_id]['pending'] += $renglon['pending'];

                $por_producto[$article_id]['sales'][] = [
                    'sale_id'     => (int) $venta_id,
                    'num'         => $venta->num,
                    'client_name' => is_null($venta->client) ? null : $venta->client->name,
                    'pending'     => round($renglon['pending'], 2),
                ];
            }
        }

        if (!$hay_pedidos) {
            throw new InvalidArgumentException(self::MENSAJE_SIN_PEDIDOS);
        }

        $productos = [];
        $sin_formula = [];
        $insumos = [];
        $costo_estimado = 0.0;

        foreach ($por_producto as $article_id => $dato) {

            $article = Article::where('id', $article_id)->where('user_id', $owner_id)->first();

            $recipe = is_null($article) ? null : self::formula_del_producto($article_id, $owner_id);

            if (is_null($article)) {
                continue;
            }

            list($origen, $destino) = is_null($recipe) ? [null, null] : ProductionRunHelper::default_addresses($recipe, [], $owner_id);

            // Sin formula el stock se mira en la sucursal principal.
            $principal = is_null($recipe) ? Address::principal_de($owner_id) : null;

            $stock = ProductionRunHelper::stock_disponible($article, is_null($recipe) ? (is_null($principal) ? null : $principal->id) : $destino);

            if (is_null($recipe)) {

                $sin_formula[] = [
                    'article_id'      => (int) $article_id,
                    'name'            => $article->name,
                    'pending'         => round($dato['pending'], 2),
                    'stock_available' => round($stock, 2),
                ];

                continue;
            }

            $planificado = (float) ProductionBatch::where('user_id', $owner_id)
                ->where('is_production_run', 1)
                ->where('article_id', $article_id)
                ->where('production_batch_status_id', ProductionRunHelper::status_id('open', $owner_id))
                ->whereNull('canceled_at')
                ->sum('planned_amount');

            $parsed = FormulaHelper::parsed_from_recipe($recipe);

            $rendimiento = FormulaHelper::effective_yield($parsed['yield_amount'], $parsed['waste_percentage']);

            $a_producir = max(0.0, round($dato['pending'] - $stock - $planificado, 2));

            if (isset($overrides[$recipe->id])) {
                $a_producir = max(0.0, round((float) $overrides[$recipe->id], 2));
            }

            $tandas = $rendimiento > 0 ? round($a_producir / $rendimiento, 6) : 0.0;

            $costo = FormulaHelper::cost($parsed, $owner);

            $productos[] = [
                'recipe_id'       => (int) $recipe->id,
                'article_id'      => (int) $article_id,
                'article_name'    => $article->name,
                'pending'         => round($dato['pending'], 2),
                'stock_available' => round($stock, 2),
                'planned'         => round($planificado, 2),
                'to_produce'      => $a_producir,
                'batch_count'     => $tandas,
                'unit_cost'       => $costo['unit_cost'],
                'sales'           => $dato['sales'],
            ];

            $costo_estimado += $a_producir * $costo['unit_cost'];

            if ($a_producir <= 0) {
                continue;
            }

            // Insumos consolidados: lo de cada tanda en unidad de stock x tandas (6 decimales).
            foreach ($parsed['lines'] as $linea) {

                $id = (int) $linea['article']->id;

                if (!isset($insumos[$id])) {
                    $insumos[$id] = [
                        'article'  => $linea['article'],
                        'unit_row' => $linea['unit_row'],
                        'address'  => $origen,
                        'exact'    => 0.0,
                    ];
                }

                $insumos[$id]['exact'] += round($linea['stock_amount'] * $tandas, 6);
            }
        }

        usort($productos, function ($a, $b) {
            return strcmp($a['article_name'], $b['article_name']);
        });

        list($filas_de_insumos, $avisos) = self::insumos_consolidados($insumos);

        return [
            'products'        => $productos,
            'without_formula' => $sin_formula,
            'with_variants'   => array_values($con_variantes),
            'inputs'          => $filas_de_insumos,
            'estimated_cost'  => round($costo_estimado, 2),
            'warnings'        => $avisos,
        ];
    }

    /**
     * Genera las ordenes planificadas (una por producto con algo para producir). Todo en una
     * transaccion con candado del dueño; el mismo `client_token` devuelve las ordenes ya creadas.
     *
     * @param int $owner_id  Dueño.
     * @param array $data  sale_ids, production_date, client_token, items [{recipe_id, amount}].
     * @return array  [ordenes (lista de ProductionBatch), avisos (textos), creadas (bool)].
     * @throws \InvalidArgumentException  Con el texto que ve el usuario (nada se escribe).
     */
    public static function create($owner_id, $data)
    {
        return DB::transaction(function () use ($owner_id, $data) {

            // Candado del dueño: serializa dos clics o dos pestañas.
            User::where('id', $owner_id)->lockForUpdate()->first();

            $token = isset($data['client_token']) ? substr(trim((string) $data['client_token']), 0, 32) : '';

            if ($token !== '') {

                $existentes = ProductionBatch::where('user_id', $owner_id)
                    ->where('is_production_run', 1)
                    ->where('client_token', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $token).':%')
                    ->orderBy('run_number')
                    ->get();

                if ($existentes->count() > 0) {
                    return [$existentes->all(), [], false];
                }
            }

            // Cantidades editadas por el usuario: [recipe_id => cantidad].
            $overrides = [];

            foreach (isset($data['items']) && is_array($data['items']) ? $data['items'] : [] as $item) {
                if (isset($item['recipe_id']) && isset($item['amount'])) {
                    $overrides[(int) $item['recipe_id']] = (float) $item['amount'];
                }
            }

            $analisis = self::analyze($owner_id, isset($data['sale_ids']) ? $data['sale_ids'] : [], $overrides);

            $fecha = !empty($data['production_date']) ? Carbon::parse($data['production_date'])->toDateString() : Carbon::today()->toDateString();

            $numero = (int) ProductionBatch::where('user_id', $owner_id)->where('is_production_run', 1)->max('run_number');

            $ordenes = [];

            foreach ($analisis['products'] as $producto) {

                if ($producto['to_produce'] <= 0) {
                    continue;
                }

                $recipe = Recipe::where('id', $producto['recipe_id'])->where('user_id', $owner_id)->first();

                $ruta = FormulaHelper::default_route($recipe);

                list($origen, $destino) = ProductionRunHelper::default_addresses($recipe, [], $owner_id);

                $numero++;

                $orden = ProductionBatch::create([
                    'article_id'                 => $recipe->article_id,
                    'recipe_id'                  => $recipe->id,
                    'recipe_route_id'            => is_null($ruta) ? null : $ruta->id,
                    'production_batch_status_id' => ProductionRunHelper::status_id('open', $owner_id),
                    'planned_amount'             => $producto['to_produce'],
                    'batch_count'                => $producto['batch_count'],
                    'employee_id'                => UserHelper::userId(false),
                    'user_id'                    => $owner_id,
                    'is_production_run'          => 1,
                    'run_number'                 => $numero,
                    'production_date'            => $fecha,
                    'client_token'               => $token === '' ? null : $token.':'.$recipe->id,
                    'address_id'                 => $origen,
                    'to_address_id'              => $destino,
                    'source'                     => 'orders',
                ]);

                foreach ($producto['sales'] as $venta) {
                    ProductionBatchSale::create([
                        'user_id'             => $owner_id,
                        'production_batch_id' => $orden->id,
                        'sale_id'             => $venta['sale_id'],
                        'article_id'          => $producto['article_id'],
                        'amount'              => $venta['pending'],
                    ]);
                }

                $ordenes[] = $orden;
            }

            if (empty($ordenes)) {
                throw new InvalidArgumentException('No hay nada para producir con los pedidos elegidos.');
            }

            return [$ordenes, $analisis['warnings'], true];
        });
    }

    /**
     * Pedidos que cubre una orden, con numero y cliente de la venta.
     *
     * @param int $orden_id
     * @param int $owner_id
     * @return array  [['sale_id', 'num', 'client_name', 'amount']]
     */
    public static function sales_of_run($orden_id, $owner_id)
    {
        $filas = ProductionBatchSale::where('production_batch_id', $orden_id)
            ->where('user_id', $owner_id)
            ->orderBy('sale_id')
            ->get();

        if ($filas->isEmpty()) {
            return [];
        }

        $ventas = Sale::whereIn('id', $filas->pluck('sale_id')->all())->with('client:id,name')->get(['id', 'num', 'client_id'])->keyBy('id');

        $lista = [];

        foreach ($filas as $fila) {

            $venta = $ventas->get($fila->sale_id);

            $lista[] = [
                'sale_id'     => (int) $fila->sale_id,
                'num'         => is_null($venta) ? null : $venta->num,
                'client_name' => is_null($venta) || is_null($venta->client) ? null : $venta->client->name,
                'amount'      => (float) $fila->amount,
            ];
        }

        return $lista;
    }

    /**
     * Formula (receta con insumos en unidad de formula) de un producto del dueño, o null.
     *
     * @param int $article_id
     * @param int $owner_id
     * @return \App\Models\Recipe|null
     */
    protected static function formula_del_producto($article_id, $owner_id)
    {
        return Recipe::where('user_id', $owner_id)
            ->where('article_id', $article_id)
            ->whereIn('id', function ($consulta) {
                $consulta->select('recipe_routes.recipe_id')
                    ->from('recipe_routes')
                    ->join('article_recipe_route', 'article_recipe_route.recipe_route_id', '=', 'recipe_routes.id')
                    ->where('recipe_routes.is_default', 1)
                    ->whereNotNull('article_recipe_route.formula_unit');
            })
            ->orderBy('id', 'DESC')
            ->first();
    }

    /**
     * Pasa los insumos acumulados a filas con faltante y arma el aviso de faltantes.
     *
     * @param array $insumos  [article_id => ['article', 'unit_row', 'address', 'exact']].
     * @return array  [filas, avisos].
     */
    protected static function insumos_consolidados($insumos)
    {
        $filas = [];
        $faltantes = [];

        foreach ($insumos as $id => $insumo) {

            $article = $insumo['article'];

            $cantidad = round($insumo['exact'], 2, PHP_ROUND_HALF_UP);

            $disponible = ProductionRunHelper::stock_disponible($article, $insumo['address']);

            $faltante = max(0.0, round($cantidad - $disponible, 2));

            $etiqueta = FormulaUnitHelper::etiqueta_de_stock($insumo['unit_row'], $article->medida);

            $filas[] = [
                'article_id'      => (int) $id,
                'name'            => $article->name,
                'amount'          => $cantidad,
                'stock_unit'      => $etiqueta,
                'stock_equivalent' => FormulaUnitHelper::equivalencia($cantidad, $insumo['unit_row'], $article->medida),
                'stock_available' => round($disponible, 2),
                'shortage'        => $faltante,
            ];

            if ($faltante > 0) {

                $equivalencia = FormulaUnitHelper::equivalencia($faltante, $insumo['unit_row'], $article->medida);

                $faltantes[] = $article->name.' '.number_format($faltante, 2, ',', '').' '.$etiqueta.(is_null($equivalencia) ? '' : ' ('.$equivalencia.')');
            }
        }

        usort($filas, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        $avisos = empty($faltantes) ? [] : ['Faltan insumos para producir todo: '.implode(', ', $faltantes).'.'];

        return [$filas, $avisos];
    }
}
