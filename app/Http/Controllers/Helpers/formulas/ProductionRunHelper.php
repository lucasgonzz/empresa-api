<?php

namespace App\Http\Controllers\Helpers\formulas;

use App\Http\Controllers\Helpers\lotes\LoteFefoHelper;
use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Address;
use App\Models\Article;
use App\Models\ArticleLot;
use App\Models\ProductionBatch;
use App\Models\ProductionBatchInput;
use App\Models\ProductionBatchStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Ordenes de produccion de un paso (mision formulas-produccion-lotes, a2a): plan / vista previa y
 * confirmacion.
 *
 * Una orden es un `ProductionBatch` con `is_production_run = 1`. El calculo se hace POR ORDEN (no
 * por unidad): tandas = unidades / rendimiento efectivo; cada insumo = cantidad en stock por
 * tanda x tandas (6 decimales), redondeada a 2 decimales (la precision del stock) antes de tocar
 * el motor. El stock se mueve SIEMPRE con `StockMovementController::crear`, que reparte entre
 * lotes (FEFO) cuando el articulo los usa; este helper solo le pasa los lotes elegidos y, para el
 * producto terminado, el lote nuevo con su vencimiento y costo.
 */
class ProductionRunHelper
{
    /** Concepto de stock con el que se descuenta cada insumo. */
    const CONCEPTO_INSUMO = 'Insumo de produccion';

    /** Concepto de stock con el que entra el producto terminado. */
    const CONCEPTO_PRODUCTO = 'Produccion';

    /**
     * Calcula la orden SIN escribir nada: insumos, lotes propuestos, faltantes, costos, codigo y
     * vencimiento del lote, avisos y errores. La usan la vista previa y la confirmacion.
     *
     * @param \App\Models\Recipe $recipe  Formula (receta del dueño).
     * @param array $data  amount, address_id, to_address_id, production_date, lot_code,
     *                     expiration_date, obtained_amount, inputs [{article_id, article_lot_id}].
     * @param int $user_id  Dueño.
     * @param bool $bloquear  true = candado sobre los lotes leidos (solo dentro de una transaccion).
     * @return array  tandas, inputs, materials_cost, total_cost, unit_cost, lot_code,
     *                expiration_date, production_date, obtained_amount, address_id, to_address_id,
     *                warnings, errors.
     */
    public static function plan($recipe, $data, $user_id, $bloquear = false)
    {
        $owner = User::find($user_id);

        $producto = Article::find($recipe->article_id);

        $parsed = FormulaHelper::parsed_from_recipe($recipe);

        // Textos para el usuario: lo que impide confirmar y lo que solo avisa.
        $errores = [];
        $avisos = [];

        $cantidad = isset($data['amount']) ? (float) $data['amount'] : 0.0;

        if ($cantidad <= 0) {
            $errores[] = 'Poné cuántas unidades querés producir.';
        }

        if (empty($parsed['lines'])) {
            $errores[] = 'La fórmula no tiene insumos cargados.';
        }

        if (is_null($producto)) {
            $errores[] = 'El producto de la fórmula ya no existe.';
        }

        $rendimiento = FormulaHelper::effective_yield($parsed['yield_amount'], $parsed['waste_percentage']);

        if ($rendimiento <= 0) {
            $errores[] = 'El rendimiento de la fórmula tiene que ser mayor a 0.';
            $rendimiento = 1.0;
        }

        // Tandas de la orden (6 decimales: 19 baldes / 1,9 = 10 tandas).
        $tandas = round($cantidad / $rendimiento, 6);

        // Depositos: el del pedido, si no el de la ruta por defecto, si no la sucursal principal.
        list($address_id, $to_address_id) = self::default_addresses($recipe, $data, $user_id);

        $fecha = !empty($data['production_date']) ? Carbon::parse($data['production_date'])->startOfDay() : Carbon::today();

        $obtenido = isset($data['obtained_amount']) && $data['obtained_amount'] !== '' && (float) $data['obtained_amount'] > 0
            ? (float) $data['obtained_amount']
            : $cantidad;

        // Lote elegido a mano por insumo: article_id => article_lot_id.
        $elegidos = [];

        if (!empty($data['inputs']) && is_array($data['inputs'])) {
            foreach ($data['inputs'] as $pedido) {
                if (!empty($pedido['article_id']) && !empty($pedido['article_lot_id'])) {
                    $elegidos[(int) $pedido['article_id']] = (int) $pedido['article_lot_id'];
                }
            }
        }

        $filas = [];

        $materiales = 0.0;

        foreach ($parsed['lines'] as $linea) {

            $fila = self::plan_de_insumo($linea, $tandas, $address_id, isset($elegidos[$linea['article']->id]) ? $elegidos[$linea['article']->id] : null, $owner, $bloquear, $errores, $avisos);

            $materiales += $fila['cost'];

            $filas[] = $fila;
        }

        $materiales = round($materiales, 2);

        $total = round($materiales * (1 + $parsed['fixed_cost_percentage'] / 100), 2);

        $costo_unitario = $obtenido > 0 ? round($total / $obtenido, 4) : 0.0;

        // Codigo y vencimiento del lote del producto.
        $codigo = '';

        $vencimiento = null;

        if (!is_null($producto)) {

            $codigo = isset($data['lot_code']) ? trim((string) $data['lot_code']) : '';

            if ($codigo === '') {
                $codigo = self::codigo_libre($producto, $fecha);
            } elseif (self::codigo_existe($producto, $codigo)) {
                $errores[] = 'Ya existe el lote '.$codigo.' de '.$producto->name.'. Elegí otro código.';
            }

            if (!empty($data['expiration_date'])) {
                $vencimiento = substr((string) $data['expiration_date'], 0, 10);
            } elseif ((int) $producto->vida_util_dias > 0) {
                $vencimiento = $fecha->copy()->addDays((int) $producto->vida_util_dias)->toDateString();
            }
        }

        return [
            'tandas'          => $tandas,
            'inputs'          => $filas,
            'materials_cost'  => $materiales,
            'total_cost'      => $total,
            'unit_cost'       => $costo_unitario,
            'fixed_cost_percentage' => $parsed['fixed_cost_percentage'],
            'amount'          => $cantidad,
            'obtained_amount' => $obtenido,
            'product_id'      => is_null($producto) ? null : $producto->id,
            'product_name'    => is_null($producto) ? null : $producto->name,
            'product_uses_lots' => is_null($producto) ? false : (bool) $producto->usa_lotes,
            'lot_code'        => $codigo,
            'expiration_date' => $vencimiento,
            'production_date' => $fecha->toDateString(),
            'address_id'      => $address_id,
            'to_address_id'   => $to_address_id,
            'warnings'        => $avisos,
            'errors'          => $errores,
        ];
    }

    /**
     * Depositos de una orden: el del pedido, si no el de la ruta por defecto de la formula, si no el
     * de la receta, si no la sucursal principal (el de destino cae al de origen). La usan `plan` y la
     * planificacion desde pedidos, para que las dos resuelvan lo mismo.
     *
     * @param \App\Models\Recipe $recipe
     * @param array $data  address_id, to_address_id (opcionales).
     * @param int $user_id  Dueño.
     * @return array  [address_id de origen, to_address_id de destino] (pueden ser null).
     */
    public static function default_addresses($recipe, $data, $user_id)
    {
        $ruta = FormulaHelper::default_route($recipe);

        $principal = Address::principal_de($user_id);

        $principal_id = is_null($principal) ? null : $principal->id;

        $address_id = self::primero_con_valor([
            isset($data['address_id']) ? $data['address_id'] : null,
            is_null($ruta) ? null : $ruta->from_address_id,
            $recipe->address_id,
            $principal_id,
        ]);

        $to_address_id = self::primero_con_valor([
            isset($data['to_address_id']) ? $data['to_address_id'] : null,
            is_null($ruta) ? null : $ruta->to_address_id,
            $address_id,
        ]);

        return [$address_id, $to_address_id];
    }

    /**
     * Calcula un insumo de la orden: cantidad exacta y a descontar, lotes propuestos, faltante y
     * costo estimado. Suma sus errores y avisos a las listas recibidas.
     *
     * @param array $linea  Linea de la formula (article, unit_row, formula_amount, formula_unit, stock_amount).
     * @param float $tandas
     * @param int|null $address_id  Deposito de donde salen los insumos.
     * @param int|null $lote_elegido  Lote pedido a mano (null = automatico).
     * @param \App\Models\User $owner
     * @param bool $bloquear
     * @param array $errores  Por referencia.
     * @param array $avisos  Por referencia.
     * @return array  Fila de la respuesta (ver docblock del TestCase del contrato).
     */
    protected static function plan_de_insumo($linea, $tandas, $address_id, $lote_elegido, $owner, $bloquear, &$errores, &$avisos)
    {
        $article = $linea['article'];

        // Cantidad exacta (6 decimales) y la que se descuenta (2 decimales, mitad hacia arriba).
        $exacta = round($linea['stock_amount'] * $tandas, 6);

        $a_descontar = round($exacta, 2, PHP_ROUND_HALF_UP);

        $etiqueta = FormulaUnitHelper::etiqueta_de_stock($linea['unit_row'], $article->medida);

        // Cantidades para los mensajes: con su equivalencia en la unidad base si el insumo va por bulto.
        $texto = function ($cantidad) use ($linea, $article, $etiqueta) {
            $equivalencia = FormulaUnitHelper::equivalencia($cantidad, $linea['unit_row'], $article->medida);
            return FormulaUnitHelper::formatear_cantidad($cantidad).' '.$etiqueta.(is_null($equivalencia) ? '' : ' ('.$equivalencia.')');
        };

        if ($exacta > 0 && $a_descontar <= 0) {

            $errores[] = $article->name.': la cantidad a descontar ('.$texto($exacta).') es menor que '.$texto(0.01).'. Cargá el insumo en gramos para poder descontarlo.';

        } elseif ($exacta > 0 && abs($a_descontar - $exacta) / $exacta > 0.01) {

            $avisos[] = $article->name.': se descuentan '.$texto($a_descontar).' en lugar de '.$texto($exacta).' (el stock se guarda con 2 decimales). Para dosis chicas, cargá el insumo en gramos.';
        }

        // Lotes propuestos, faltante y costo estimado.
        $lotes = [];
        $opciones = [];
        $faltante = 0.0;
        $costo = 0.0;
        $tomado_del_elegido = 0.0;

        if ($article->usa_lotes && $a_descontar > 0) {

            $partes = self::partes_por_lote($article, $address_id, $a_descontar, $lote_elegido, $bloquear, $errores, $tomado_del_elegido);

            $faltante = $partes['faltante'];

            $ids = [];

            foreach ($partes['partes'] as $parte) {
                $ids[] = $parte['article_lot_id'];
            }

            $filas_de_lotes = empty($ids) ? collect() : DB::table('article_lots')->whereIn('id', $ids)->get()->keyBy('id');

            foreach ($partes['partes'] as $parte) {

                $lote = $filas_de_lotes->get($parte['article_lot_id']);

                $costo_de_lote = InputCostHelper::lot_unit_cost($lote, $article, $owner);

                $costo += $parte['amount'] * $costo_de_lote;

                $lotes[] = [
                    'article_lot_id'  => $parte['article_lot_id'],
                    'code'            => is_null($lote) ? null : $lote->code,
                    'expiration_date' => is_null($lote) ? null : $lote->expiration_date,
                    'amount'          => $parte['amount'],
                    'unit_cost'       => round($costo_de_lote, 4),
                ];
            }

            // Lo que ningun lote cubre se valua al costo del articulo.
            $costo += $faltante * InputCostHelper::unit_cost($article, $owner);

            $opciones = self::lotes_con_saldo($article->id, $address_id);

        } elseif ($a_descontar > 0) {

            $faltante = max(0.0, round($a_descontar - self::stock_disponible($article, $address_id), 2));

            $costo = $a_descontar * InputCostHelper::unit_cost($article, $owner);
        }

        return [
            'article_id'     => (int) $article->id,
            'article_name'   => $article->name,
            'formula_amount' => (float) $linea['formula_amount'],
            'formula_unit'   => $linea['formula_unit'],
            'stock_unit'     => $etiqueta,
            // Equivalencia en la unidad base de lo que se descuenta y de lo que falta (null si no va por bulto).
            'stock_equivalent'    => FormulaUnitHelper::equivalencia($a_descontar, $linea['unit_row'], $article->medida),
            'shortage_equivalent' => FormulaUnitHelper::equivalencia($faltante, $linea['unit_row'], $article->medida),
            'unidad_medida_id' => $article->unidad_medida_id,
            'exact_amount'   => $exacta,
            'amount'         => $a_descontar,
            'uses_lots'      => (bool) $article->usa_lotes,
            'chosen_lot_id'  => $lote_elegido,
            'chosen_amount'  => $tomado_del_elegido,
            'lots'           => $lotes,
            'lot_options'    => $opciones,
            'shortage'       => round($faltante, 2),
            'cost'           => round($costo, 2),
        ];
    }

    /**
     * Reparte la cantidad de un insumo entre los lotes del deposito: primero el lote elegido (si
     * hay), el resto por FEFO sin volver a tocar ese lote. Es lo mismo que hace el motor de stock
     * al confirmar.
     *
     * @param \App\Models\Article $article
     * @param int|null $address_id
     * @param float $cantidad  A descontar (positiva).
     * @param int|null $lote_elegido
     * @param bool $bloquear
     * @param array $errores  Por referencia (lote elegido invalido).
     * @param float $tomado_del_elegido  Por referencia: cuanto sale del lote elegido.
     * @return array  ['partes' => [['article_lot_id', 'amount']], 'faltante' => float].
     */
    protected static function partes_por_lote($article, $address_id, $cantidad, $lote_elegido, $bloquear, &$errores, &$tomado_del_elegido)
    {
        $partes = [];

        $restante = $cantidad;

        $saldo_del_elegido = 0.0;

        if (!is_null($lote_elegido)) {

            $consulta_del_lote = ArticleLot::where('id', $lote_elegido)->where('article_id', $article->id);

            // Dentro de la confirmacion el lote y su saldo se leen con candado (igual que el FEFO).
            if ($bloquear) {
                $consulta_del_lote->lockForUpdate();
            }

            $lote = $consulta_del_lote->first();

            $saldo_del_elegido = is_null($lote) ? 0.0 : self::saldo_de_lote($lote->id, $address_id, $bloquear);

            if (is_null($lote) || $saldo_del_elegido <= 0) {

                $errores[] = $article->name.': el lote elegido no tiene saldo en este depósito.';
                $lote_elegido = null;
                $saldo_del_elegido = 0.0;

            } else {

                $tomado_del_elegido = round(min($saldo_del_elegido, $cantidad), 2);

                $partes[] = ['article_lot_id' => (int) $lote->id, 'amount' => $tomado_del_elegido];

                $restante = round($cantidad - $tomado_del_elegido, 2);
            }
        }

        if ($restante <= 0) {
            return ['partes' => $partes, 'faltante' => 0.0];
        }

        // FEFO sobre todos los lotes pidiendo de mas (lo que tiene el elegido) y sacando el elegido
        // de la lista: queda el orden FEFO de los demas, con capacidad suficiente.
        $propuesta = LoteFefoHelper::proponer($article->id, $address_id, $restante + $saldo_del_elegido, $bloquear);

        $faltante = $propuesta['faltante'];

        $acumulado = 0.0;

        foreach ($propuesta['partes'] as $parte) {

            if (!is_null($lote_elegido) && (int) $parte['article_lot_id'] === (int) $lote_elegido) {
                continue;
            }

            if ($restante - $acumulado <= 0) {
                break;
            }

            $tomado = round(min($parte['amount'], $restante - $acumulado), 2);

            $partes[] = ['article_lot_id' => (int) $parte['article_lot_id'], 'amount' => $tomado];

            $acumulado = round($acumulado + $tomado, 2);
        }

        return ['partes' => $partes, 'faltante' => max(0.0, round($restante - $acumulado, 2))];
    }

    /**
     * Lotes de un articulo con saldo en el deposito, en orden FEFO (para el selector de la vista
     * previa).
     *
     * @param int $article_id
     * @param int|null $address_id
     * @return array  [['article_lot_id', 'code', 'expiration_date', 'balance']]
     */
    protected static function lotes_con_saldo($article_id, $address_id)
    {
        $consulta = DB::table('article_lot_address')
            ->join('article_lots', 'article_lots.id', '=', 'article_lot_address.article_lot_id')
            ->where('article_lots.article_id', $article_id)
            ->where('article_lot_address.amount', '>', 0);

        if (is_null($address_id)) {
            $consulta->whereNull('article_lot_address.address_id');
        } else {
            $consulta->where('article_lot_address.address_id', $address_id);
        }

        $opciones = [];

        $filas = $consulta
            ->orderBy('article_lots.is_unidentified', 'desc')
            ->orderByRaw('article_lots.expiration_date IS NULL')
            ->orderBy('article_lots.expiration_date')
            ->orderBy('article_lots.id')
            ->select('article_lots.id as article_lot_id', 'article_lots.code', 'article_lots.expiration_date', 'article_lot_address.amount as balance')
            ->get();

        foreach ($filas as $fila) {
            $opciones[] = [
                'article_lot_id'  => (int) $fila->article_lot_id,
                'code'            => $fila->code,
                'expiration_date' => $fila->expiration_date,
                'balance'         => (float) $fila->balance,
            ];
        }

        return $opciones;
    }

    /**
     * Saldo de un lote en un deposito.
     *
     * @param int $lote_id
     * @param int|null $address_id
     * @param bool $bloquear  true = `lockForUpdate` (solo dentro de una transaccion).
     * @return float
     */
    protected static function saldo_de_lote($lote_id, $address_id, $bloquear = false)
    {
        $consulta = DB::table('article_lot_address')->where('article_lot_id', $lote_id);

        if (is_null($address_id)) {
            $consulta->whereNull('address_id');
        } else {
            $consulta->where('address_id', $address_id);
        }

        if ($bloquear) {
            $consulta->lockForUpdate();
        }

        return (float) $consulta->sum('amount');
    }

    /**
     * Stock que tiene un articulo SIN lotes para consumir en un deposito: la fila de ese deposito
     * en `address_article`; si el articulo no reparte por depositos, su stock global.
     *
     * @param \App\Models\Article $article
     * @param int|null $address_id
     * @return float
     */
    public static function stock_disponible($article, $address_id)
    {
        $filas = DB::table('address_article')->where('article_id', $article->id);

        if (!$filas->exists()) {
            return (float) $article->stock;
        }

        return (float) DB::table('address_article')
            ->where('article_id', $article->id)
            ->where('address_id', $address_id)
            ->sum('amount');
    }

    /**
     * Primer valor no vacio de una lista (para resolver depositos por defecto).
     *
     * @param array $valores
     * @return int|null
     */
    protected static function primero_con_valor($valores)
    {
        foreach ($valores as $valor) {
            if (!is_null($valor) && $valor !== '' && (int) $valor !== 0) {
                return (int) $valor;
            }
        }

        return null;
    }

    /**
     * Si el producto ya tiene un lote (o una orden vigente sin lotes) con ese codigo.
     *
     * @param \App\Models\Article $producto
     * @param string $codigo
     * @return bool
     */
    protected static function codigo_existe($producto, $codigo)
    {
        $en_lotes = DB::table('article_lots')
            ->where('article_id', $producto->id)
            ->where('code', $codigo)
            ->where('is_unidentified', 0)
            ->exists();

        if ($en_lotes) {
            return true;
        }

        return DB::table('production_batches')
            ->where('article_id', $producto->id)
            ->where('is_production_run', 1)
            ->where('lot_code', $codigo)
            ->whereNull('canceled_at')
            ->exists();
    }

    /**
     * Primer codigo libre `L-AAAAMMDD-NN` del producto para la fecha de produccion.
     *
     * @param \App\Models\Article $producto
     * @param \Carbon\Carbon $fecha
     * @return string
     */
    protected static function codigo_libre($producto, $fecha)
    {
        $numero = 1;

        do {
            $codigo = 'L-'.$fecha->format('Ymd').'-'.str_pad((string) $numero, 2, '0', STR_PAD_LEFT);
            $numero++;
        } while (self::codigo_existe($producto, $codigo));

        return $codigo;
    }

    /**
     * Texto "Faltan insumos: Leche 0,50 l." con los insumos que no alcanzan.
     *
     * @param array $plan  Resultado de `plan`.
     * @return string|null  null si no falta nada.
     */
    public static function mensaje_de_faltantes($plan)
    {
        $faltantes = [];

        foreach ($plan['inputs'] as $fila) {
            if ($fila['shortage'] > 0) {
                $faltantes[] = $fila['article_name'].' '.number_format($fila['shortage'], 2, ',', '').' '.$fila['stock_unit'].(is_null($fila['shortage_equivalent']) ? '' : ' ('.$fila['shortage_equivalent'].')');
            }
        }

        return empty($faltantes) ? null : 'Faltan insumos: '.implode(', ', $faltantes).'.';
    }

    /**
     * Confirma la orden: descuenta los insumos, da de alta el producto terminado (con su lote) y
     * guarda la orden con el costo real. Todo en una transaccion con candado sobre el dueño; un
     * `client_token` ya usado devuelve la orden que existia sin tocar stock.
     *
     * @param \App\Models\Recipe $recipe
     * @param array $data  Igual que `plan` mas `allow_missing_stock` y `client_token`.
     * @param int $user_id  Dueño.
     * @return array  [\App\Models\ProductionBatch $orden, bool $creada (false = ya existia)].
     * @throws \InvalidArgumentException  Con el texto que ve el usuario (nada se escribe).
     */
    public static function confirm($recipe, $data, $user_id)
    {
        return DB::transaction(function () use ($recipe, $data, $user_id) {

            // Candado del dueño: serializa confirmaciones simultaneas (doble clic, dos pestañas).
            User::where('id', $user_id)->lockForUpdate()->first();

            $token = isset($data['client_token']) ? trim((string) $data['client_token']) : '';

            if ($token !== '') {

                $existente = ProductionBatch::where('user_id', $user_id)
                    ->where('is_production_run', 1)
                    ->where('client_token', $token)
                    ->first();

                if (!is_null($existente)) {
                    return [$existente, false];
                }
            }

            // Orden planificada desde pedidos que se produce ahora (a2b): se bloquea y se validan sus reglas.
            $planificada = null;

            if (!empty($data['planned_run_id'])) {

                $planificada = ProductionBatch::where('id', $data['planned_run_id'])
                    ->where('user_id', $user_id)
                    ->where('is_production_run', 1)
                    ->lockForUpdate()
                    ->first();

                if (is_null($planificada)) {
                    throw new InvalidArgumentException('No encontramos la orden planificada.');
                }

                // Ya producida (doble clic): se devuelve tal cual, sin tocar stock.
                if ((int) $planificada->production_batch_status_id === self::status_id('closed', $user_id)) {
                    return [$planificada, false];
                }

                if (!is_null($planificada->canceled_at)) {
                    throw new InvalidArgumentException('La orden N° '.$planificada->run_number.' está anulada.');
                }

                if ((int) $planificada->recipe_id !== (int) $recipe->id) {
                    throw new InvalidArgumentException('La orden planificada es de otra fórmula.');
                }

                // Lo que no se pidio sale de la orden: cantidad, fecha y depositos.
                $data['amount'] = isset($data['amount']) && $data['amount'] !== '' ? $data['amount'] : $planificada->planned_amount;
                $data['production_date'] = !empty($data['production_date']) ? $data['production_date'] : substr((string) $planificada->production_date, 0, 10);
                $data['address_id'] = !empty($data['address_id']) ? $data['address_id'] : $planificada->address_id;
                $data['to_address_id'] = !empty($data['to_address_id']) ? $data['to_address_id'] : $planificada->to_address_id;
            }

            $plan = self::plan($recipe, $data, $user_id, true);

            if (!empty($plan['errors'])) {
                throw new InvalidArgumentException(implode(' ', $plan['errors']));
            }

            $mensaje_de_faltantes = self::mensaje_de_faltantes($plan);

            if (!is_null($mensaje_de_faltantes) && empty($data['allow_missing_stock'])) {
                throw new InvalidArgumentException($mensaje_de_faltantes);
            }

            return [self::aplicar($recipe, $plan, $token, $user_id, $planificada), true];
        });
    }

    /**
     * Escribe la orden y mueve el stock a partir de un plan ya validado. Va dentro de la
     * transaccion de `confirm`.
     *
     * @param \App\Models\Recipe $recipe
     * @param array $plan  Resultado de `plan` sin errores.
     * @param string $token  `client_token` ('' = sin token).
     * @param int $user_id
     * @param \App\Models\ProductionBatch|null $planificada  Orden planificada a producir (null = crea una nueva).
     * @return \App\Models\ProductionBatch
     */
    protected static function aplicar($recipe, $plan, $token, $user_id, $planificada = null)
    {
        $owner = User::find($user_id);

        $producto = Article::find($recipe->article_id);

        $ruta = FormulaHelper::default_route($recipe);

        $campos = [
            'article_id'                 => $recipe->article_id,
            'recipe_id'                  => $recipe->id,
            'recipe_route_id'            => is_null($ruta) ? null : $ruta->id,
            'production_batch_status_id' => self::status_id('closed', $user_id),
            'planned_amount'             => $plan['amount'],
            'employee_id'                => \App\Http\Controllers\Helpers\UserHelper::userId(false),
            'user_id'                    => $user_id,
            'is_production_run'          => 1,
            'production_date'            => $plan['production_date'],
            'lot_code'                   => $plan['lot_code'],
            'expiration_date'            => $plan['expiration_date'],
            'obtained_amount'            => $plan['obtained_amount'],
            'address_id'                 => $plan['address_id'],
            'to_address_id'              => $plan['to_address_id'],
            'batch_count'                => $plan['tandas'],
        ];

        if (is_null($planificada)) {

            // Numero correlativo de la orden dentro del dueño (el candado del dueño ya esta tomado).
            $numero = (int) ProductionBatch::where('user_id', $user_id)->where('is_production_run', 1)->max('run_number') + 1;

            $orden = ProductionBatch::create(array_merge($campos, [
                'run_number'   => $numero,
                'client_token' => $token === '' ? null : $token,
                'source'       => 'manual',
            ]));

        } else {

            // Producir una planificada: la MISMA orden pasa a cerrada, con su numero y su token.
            $orden = $planificada;
            $orden->update($campos);
            $numero = (int) $orden->run_number;
        }

        $motor = new StockMovementController();

        $observacion = 'Orden de produccion #'.$numero;

        // Costo real de los materiales: lo que de verdad salio de cada lote.
        $materiales = 0.0;

        foreach ($plan['inputs'] as $fila) {

            if ($fila['amount'] <= 0) {
                continue;
            }

            $article = Article::find($fila['article_id']);

            $movimiento = [
                'model_id'                     => $article->id,
                'amount'                       => -$fila['amount'],
                'concepto_stock_movement_name' => self::CONCEPTO_INSUMO,
                'observations'                 => $observacion,
                'from_address_id'              => $plan['address_id'],
            ];

            // Lote elegido: sale de ese lote lo que tenga (hasta lo necesario); el resto, FEFO.
            if (!empty($fila['chosen_lot_id']) && $fila['chosen_amount'] > 0) {
                $movimiento['lots'] = [['article_lot_id' => $fila['chosen_lot_id'], 'amount' => $fila['chosen_amount']]];
            }

            $stock_movement = $motor->crear($movimiento);

            if (is_null($stock_movement)) {
                throw new InvalidArgumentException('No se pudo descontar '.$article->name.' del depósito elegido.');
            }

            $costo_real = self::costo_real_del_movimiento($stock_movement, $article, $fila['amount'], $owner);

            $materiales += $costo_real;

            ProductionBatchInput::create([
                'user_id'             => $user_id,
                'production_batch_id' => $orden->id,
                'article_id'          => $article->id,
                'address_id'          => $plan['address_id'],
                'formula_amount'      => $fila['formula_amount'],
                'formula_unit'        => $fila['formula_unit'],
                'exact_amount'        => $fila['exact_amount'],
                'amount'              => $fila['amount'],
                'cost'                => $costo_real,
                'stock_movement_id'   => $stock_movement->id,
            ]);
        }

        $materiales = round($materiales, 2);

        $total = round($materiales * (1 + $plan['fixed_cost_percentage'] / 100), 2);

        $costo_unitario = $plan['obtained_amount'] > 0 ? round($total / $plan['obtained_amount'], 4) : 0.0;

        // Alta del producto terminado, con su lote cuando el articulo los usa.
        $alta = [
            'model_id'                     => $producto->id,
            'amount'                       => round($plan['obtained_amount'], 2),
            'concepto_stock_movement_name' => self::CONCEPTO_PRODUCTO,
            'observations'                 => $observacion,
        ];

        if (!is_null($plan['to_address_id'])) {
            $alta['to_address_id'] = $plan['to_address_id'];
        }

        if ($producto->usa_lotes) {
            $alta['lots'] = [[
                'code'                => $plan['lot_code'],
                'expiration_date'     => $plan['expiration_date'],
                'production_date'     => $plan['production_date'],
                'production_batch_id' => $orden->id,
                'cost'                => $costo_unitario,
                'amount'              => round($plan['obtained_amount'], 2),
            ]];
        }

        $stock_del_producto = $motor->crear($alta);

        if (is_null($stock_del_producto)) {
            throw new InvalidArgumentException('No se pudo dar de alta '.$producto->name.' en el depósito elegido.');
        }

        $orden->materials_cost = $materiales;
        $orden->total_cost = $total;
        $orden->unit_cost = $costo_unitario;
        $orden->output_stock_movement_id = $stock_del_producto->id;
        $orden->save();

        return $orden;
    }

    /**
     * Costo real de lo que descontó un movimiento de insumo: cada lote que dio stock a su costo
     * (por unidad de stock); lo que no salio de un lote con costo, al costo del articulo.
     *
     * @param \App\Models\StockMovement $stock_movement  Movimiento ya aplicado.
     * @param \App\Models\Article $article
     * @param float $descontado  Cantidad descontada (positiva).
     * @param \App\Models\User $owner
     * @return float
     */
    protected static function costo_real_del_movimiento($stock_movement, $article, $descontado, $owner)
    {
        if (!$article->usa_lotes) {
            return round($descontado * InputCostHelper::unit_cost($article, $owner), 2);
        }

        $firma = DB::table('stock_movement_lots')
            ->join('article_lots', 'article_lots.id', '=', 'stock_movement_lots.article_lot_id')
            ->where('stock_movement_lots.stock_movement_id', $stock_movement->id)
            ->where('stock_movement_lots.amount', '<', 0)
            ->select('stock_movement_lots.amount', 'article_lots.cost', 'article_lots.is_unidentified')
            ->get();

        $costo = 0.0;

        // Lo que la firma no explique (articulo que no repartio por lotes) va al costo del articulo.
        $explicado = 0.0;

        foreach ($firma as $parte) {
            $cantidad = abs((float) $parte->amount);
            $explicado += $cantidad;
            $costo += $cantidad * InputCostHelper::lot_unit_cost($parte, $article, $owner);
        }

        if ($descontado > $explicado) {
            $costo += ($descontado - $explicado) * InputCostHelper::unit_cost($article, $owner);
        }

        return round($costo, 2);
    }

    /**
     * Id del estado de orden por slug ('closed', 'canceled'); si el comercio no lo tiene sembrado
     * lo crea.
     *
     * @param string $slug
     * @param int $user_id
     * @return int
     */
    public static function status_id($slug, $user_id)
    {
        $estado = ProductionBatchStatus::where('slug', $slug)->first();

        if (is_null($estado)) {

            $nombres = ['open' => 'Abierto', 'closed' => 'Cerrado', 'canceled' => 'Cancelado'];

            $estado = ProductionBatchStatus::create([
                'name'    => isset($nombres[$slug]) ? $nombres[$slug] : $slug,
                'slug'    => $slug,
                'user_id' => $user_id,
            ]);
        }

        return (int) $estado->id;
    }
}
