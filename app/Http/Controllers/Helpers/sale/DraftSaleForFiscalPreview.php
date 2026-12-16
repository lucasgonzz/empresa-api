<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\Helpers\puntos\PuntosCanjeHelper;
use App\Http\Controllers\Helpers\puntos\PuntosConfigHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Models\AfipTicket;
use App\Models\Article;
use App\Models\Combo;
use App\Models\Discount;
use App\Models\PromocionVinoteca;
use App\Models\Sale;
use App\Models\Service;
use App\Models\Surchage;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Arma EN MEMORIA la venta que Vender está cargando, para poder calcular sus importes fiscales con el mismo
 * código de la emisión (`AfipHelper::getImportes()`) sin guardar nada (misión soporte-t205-m75, ticket #205).
 *
 * Es el espejo de lo que hace `POST api/sale` (`SaleController::store()` + `SaleHelper::attachProperies()`),
 * pero sin escribir: la `Sale` nunca se persiste, los renglones son modelos clonados con un pivot en memoria
 * y los descuentos/recargos de venta se arman con el porcentaje del borrador, sin consultar la base. Las
 * únicas consultas son LECTURAS (artículos, servicios, combos y promociones del dueño, y su programa de puntos).
 *
 * Reglas que replica de la guarda de la venta real (se llaman los mismos getters estáticos de `SaleHelper`):
 *   - artículo con `varios_precios`: un renglón por fila válida (`filas_validas_de_varios_precios` /
 *     `fila_de_varios_precios`);
 *   - artículo común: sólo entra con cantidad mayor que cero (o en una venta a chequear);
 *   - pivot: precio, cantidad, descuento de renglón y alícuota de IVA como los resuelve el guardado.
 *
 * Aislamiento entre cuentas: todo ítem se busca con `user_id` del dueño. Un ítem que no es del dueño es
 * indistinguible de uno que no existe (el llamador responde 422 sin nombrar nada).
 */
class DraftSaleForFiscalPreview
{
    /**
     * Construye la venta en memoria y el ticket sin guardar con los que se llama al cálculo de la emisión.
     *
     * @param  \Illuminate\Http\Request       $request          Borrador (subconjunto del request de `POST api/sale`).
     * @param  \App\Models\User               $dueno            Dueño de la cuenta (los datos se leen siempre de él).
     * @param  \App\Models\AfipInformation    $punto_de_venta   Punto de venta del dueño ya verificado.
     * @return array  ['item_no_encontrado' => bool, 'sale', 'ticket', 'articles', 'services', 'combos', 'promocion_vinotecas',
     *                 'hay_renglones' => bool]. Con `item_no_encontrado` verdadero el resto viene en null.
     * @throws \InvalidArgumentException Si el borrador trae un renglón sin precio, sin cantidad o con un dato no numérico.
     * @throws \Illuminate\Validation\ValidationException Si un artículo con varios precios trae una fila incompleta.
     */
    public static function build($request, $dueno, $punto_de_venta)
    {
        /** @var array $items Renglones del borrador (cualquier otra cosa se toma como lista vacía). */
        $items = is_array($request->input('items')) ? $request->input('items') : [];

        /** @var array|null $catalogo Modelos del dueño por tipo e id; null si algún ítem no es del dueño. */
        $catalogo = self::buscar_items_del_dueno($items, $dueno);

        if (is_null($catalogo)) {
            return ['item_no_encontrado' => true];
        }

        /** @var \App\Models\Sale $sale Venta en memoria: nunca se persiste. */
        $sale = self::armar_venta($request, $dueno, $punto_de_venta);

        /** @var \Illuminate\Database\Eloquent\Collection $articles Renglones de artículos con su pivot. */
        $articles = self::armar_renglones_de_articulos($sale, $items, $catalogo['article']);

        /** @var \Illuminate\Database\Eloquent\Collection $services Renglones de servicios con su pivot. */
        $services = self::armar_renglones_simples($items, 'is_service', $catalogo['service'], true);

        /** @var \Illuminate\Database\Eloquent\Collection $combos Renglones de combos con su pivot. */
        $combos = self::armar_renglones_simples($items, 'is_combo', $catalogo['combo'], false);

        /** @var \Illuminate\Database\Eloquent\Collection $promociones Renglones de promociones de vinoteca con su pivot. */
        $promociones = self::armar_renglones_simples($items, 'is_promocion_vinoteca', $catalogo['promocion'], false);

        $sale->setRelation('articles', $articles);
        $sale->setRelation('services', $services);
        $sale->setRelation('combos', $combos);
        $sale->setRelation('promocion_vinotecas', $promociones);
        $sale->setRelation('discounts', self::armar_ajustes($request->input('discounts'), Discount::class));
        $sale->setRelation('surchages', self::armar_ajustes($request->input('surchages'), Surchage::class));

        /** @var \App\Models\AfipTicket $ticket Ticket SIN guardar, como el que arma `SaleHelper::set_total_a_facturar()`. */
        $ticket = new AfipTicket();
        $ticket->afip_information_id = $punto_de_venta->id;
        $ticket->afip_tipo_comprobante_id = $request->input('afip_tipo_comprobante_id');
        $ticket->facturar_importe_personalizado = null;
        $ticket->setRelation('afip_information', $punto_de_venta);
        $ticket->setRelation('sale', $sale);

        return [
            'item_no_encontrado'  => false,
            'sale'                => $sale,
            'ticket'              => $ticket,
            'articles'            => $articles,
            'services'            => $services,
            'combos'              => $combos,
            'promocion_vinotecas' => $promociones,
            'hay_renglones'       => ($articles->count() + $services->count() + $combos->count() + $promociones->count()) > 0,
        ];
    }

    /**
     * Busca, con una consulta por tipo y siempre acotada al dueño, todos los ítems que nombra el borrador.
     *
     * @param  array             $items  Renglones del borrador.
     * @param  \App\Models\User  $dueno  Dueño de la cuenta.
     * @return array|null  ['article' => [id => Article], 'service' => [...], 'combo' => [...], 'promocion' => [...]],
     *                     o null si algún renglón tiene un id inválido o que no pertenece al dueño.
     */
    protected static function buscar_items_del_dueno($items, $dueno)
    {
        /** @var array $ids_por_tipo Ids pedidos por tipo de renglón (clave = id, para no repetir). */
        $ids_por_tipo = ['article' => [], 'service' => [], 'combo' => [], 'promocion' => []];

        /** @var array $marca_por_tipo Marca del renglón en el borrador que corresponde a cada tipo. */
        $marca_por_tipo = [
            'article'   => 'is_article',
            'service'   => 'is_service',
            'combo'     => 'is_combo',
            'promocion' => 'is_promocion_vinoteca',
        ];

        foreach ($items as $item) {

            if (!is_array($item)) {
                continue;
            }

            foreach ($marca_por_tipo as $tipo => $marca) {

                if (!isset($item[$marca])) {
                    continue;
                }

                // Un renglón sin id numérico no se puede ubicar en la cuenta: se trata como ítem inexistente.
                if (!isset($item['id']) || !is_numeric($item['id']) || (int) $item['id'] <= 0) {
                    return null;
                }

                $ids_por_tipo[$tipo][(int) $item['id']] = true;
            }
        }

        /** @var array $catalogo Modelos encontrados, indexados por id. */
        $catalogo = ['article' => [], 'service' => [], 'combo' => [], 'promocion' => []];

        foreach ($ids_por_tipo as $tipo => $ids) {

            if (count($ids) == 0) {
                continue;
            }

            /** @var array $ids_pedidos Ids a buscar. */
            $ids_pedidos = array_keys($ids);

            if ($tipo == 'article') {
                // Sin la columna `embedding` (29 KB por fila que acá no se usa) y con el IVA ya cargado.
                $modelos = Article::sinEmbedding()->withTrashed()->with('iva')
                    ->where('articles.user_id', $dueno->id)->whereIn('articles.id', $ids_pedidos)->get();
            } elseif ($tipo == 'service') {
                $modelos = Service::where('user_id', $dueno->id)->whereIn('id', $ids_pedidos)->get();
            } elseif ($tipo == 'combo') {
                $modelos = Combo::withTrashed()->where('user_id', $dueno->id)->whereIn('id', $ids_pedidos)->get();
            } else {
                $modelos = PromocionVinoteca::withTrashed()->where('user_id', $dueno->id)->whereIn('id', $ids_pedidos)->get();
            }

            foreach ($modelos as $modelo) {
                $catalogo[$tipo][(int) $modelo->id] = $modelo;
            }

            // Si falta alguno, no es de la cuenta (o no existe): no se distingue.
            if (count($catalogo[$tipo]) != count($ids_pedidos)) {
                return null;
            }
        }

        return $catalogo;
    }

    /**
     * Arma la `Sale` en memoria con los campos que lee el cálculo fiscal, normalizados igual que en el alta real.
     *
     * @param  \Illuminate\Http\Request       $request         Borrador.
     * @param  \App\Models\User               $dueno           Dueño de la cuenta.
     * @param  \App\Models\AfipInformation    $punto_de_venta  Punto de venta del dueño.
     * @return \App\Models\Sale  Venta sin guardar y sin relaciones (se las pone `build()`).
     */
    protected static function armar_venta($request, $dueno, $punto_de_venta)
    {
        /** @var \App\Models\Sale $sale Venta en memoria. */
        $sale = new Sale();

        /** @var mixed $to_check Venta a chequear: 0 por defecto, como en el alta. */
        $to_check = !is_null($request->input('to_check')) ? $request->input('to_check') : 0;

        $sale->forceFill([
            'user_id'                            => $dueno->id,
            'client_id'                          => $request->input('client_id'),
            'afip_information_id'                => $punto_de_venta->id,
            'afip_tipo_comprobante_id'           => $request->input('afip_tipo_comprobante_id'),
            // Default 1 cuando la clave no viaja, igual que `SaleController::store()`.
            'discounts_in_services'              => !is_null($request->input('discounts_in_services')) ? $request->input('discounts_in_services') : 1,
            'surchages_in_services'              => !is_null($request->input('surchages_in_services')) ? $request->input('surchages_in_services') : 1,
            'aplicar_descuentos_directo_a_items' => $request->input('aplicar_descuentos_directo_a_items'),
            'aplicar_recargos_directo_a_items'   => $request->input('aplicar_recargos_directo_a_items'),
            'descuento'                          => round((float) $request->input('descuento'), 2, PHP_ROUND_HALF_UP),
            'moneda_id'                          => CotizacionDeVentaHelper::normalizar_moneda_id($request->input('moneda_id')),
            'valor_dolar'                        => CotizacionDeVentaHelper::valor_dolar_para_guardar($request->input('valor_dolar')),
            'total'                              => $request->input('total'),
            'to_check'                           => $to_check,
            'confirmed'                          => SaleHelper::get_confirmed($to_check),
            'is_consolidacion_facturacion'       => 0,
        ]);

        /** @var float|null $forzar_total_monto Monto del total forzado normalizado (null = no se forzó). */
        $forzar_total_monto = SaleHelper::normalized_forzar_total_monto($request);

        if (!is_null($forzar_total_monto)) {
            $sale->forzar_total_monto = $forzar_total_monto;
        }

        /** @var float $puntos_canjeados Puntos que el cliente quiere canjear (el endpoint ya validó el canje). */
        $puntos_canjeados = is_numeric($request->input('puntos_canjeados')) ? (float) $request->input('puntos_canjeados') : 0.0;

        if ($puntos_canjeados > PuntosCanjeHelper::DELTA && !empty($sale->client_id)) {

            /** @var mixed $sistema Programa de puntos activo del dueño (null si no tiene). */
            $sistema = PuntosConfigHelper::programa_activo($dueno->id);

            if (!is_null($sistema)) {
                // El descuento lo recalcula el servidor, como `PuntosCanjeHelper::aplicar()`.
                $sale->descuento_puntos = PuntosCanjeHelper::calcular_descuento($puntos_canjeados, $sistema);
            }
        }

        return $sale;
    }

    /**
     * Arma los renglones de artículos con su pivot en memoria, con la misma expansión que `attachArticles()`.
     *
     * @param  \App\Models\Sale  $sale      Venta en memoria (para `confirmed` y el chequeo).
     * @param  array             $items     Renglones del borrador.
     * @param  array             $articulos Artículos del dueño por id.
     * @return \Illuminate\Database\Eloquent\Collection  Un artículo clonado por renglón, con la relación `pivot`.
     */
    protected static function armar_renglones_de_articulos($sale, $items, $articulos)
    {
        /** @var \Illuminate\Database\Eloquent\Collection $renglones Resultado. */
        $renglones = new EloquentCollection();

        foreach ($items as $item) {

            if (!is_array($item) || !isset($item['is_article'])) {
                continue;
            }

            if (SaleHelper::tiene_varios_precios($item)) {

                /** @var array|null $filas_validas Filas con precio, o null si trae una fila vacía (se toma como renglón común). */
                $filas_validas = SaleHelper::filas_validas_de_varios_precios($item, $sale);

                if (is_null($filas_validas)) {
                    unset($item['varios_precios']);
                } else {
                    $item['varios_precios'] = $filas_validas;
                }
            }

            if (SaleHelper::tiene_varios_precios($item)) {

                // Cada fila ES un renglón con otro precio y otra cantidad.
                foreach ($item['varios_precios'] as $otro_precio) {
                    $renglones->push(self::armar_renglon_de_articulo($sale, SaleHelper::fila_de_varios_precios($item, $otro_precio), $articulos));
                }

                continue;
            }

            /** @var float $cantidad Cantidad del renglón (no numérica = 0). */
            $cantidad = SaleHelper::getAmount($sale, self::con_cantidad($item));

            if (($sale->to_check || $sale->checked) || $cantidad > 0) {
                $renglones->push(self::armar_renglon_de_articulo($sale, $item, $articulos));
            }
        }

        return $renglones;
    }

    /**
     * Asegura que el renglón tenga la clave `amount` (un borrador sin cantidad cuenta como cantidad cero).
     *
     * @param  array  $item  Renglón del borrador.
     * @return array
     */
    protected static function con_cantidad($item)
    {
        if (!array_key_exists('amount', $item)) {
            $item['amount'] = 0;
        }

        return $item;
    }

    /**
     * Un renglón de artículo: clon del modelo del dueño con el pivot que arma `attachArticle()`.
     *
     * @param  \App\Models\Sale  $sale       Venta en memoria.
     * @param  array             $item       Renglón (o fila de varios precios ya expandida).
     * @param  array             $articulos  Artículos del dueño por id.
     * @return \App\Models\Article
     * @throws \InvalidArgumentException Si el renglón no trae un precio numérico.
     */
    protected static function armar_renglon_de_articulo($sale, $item, $articulos)
    {
        $item = self::con_cantidad($item);

        if (!isset($item['price_vender']) || !is_numeric($item['price_vender'])) {
            throw new \InvalidArgumentException('Falta el precio de un artículo de la venta.');
        }

        /** @var \App\Models\Article $renglon Clon: el mismo artículo puede estar en dos renglones con precios distintos. */
        $renglon = clone $articulos[(int) $item['id']];

        $renglon->setRelation('pivot', (new Pivot())->forceFill([
            'price'          => $item['price_vender'],
            'amount'         => SaleHelper::getAmount($sale, $item),
            'discount'       => SaleHelper::getDiscount($item),
            'iva_percentage' => SaleHelper::get_iva_percentage_for_pivot($item),
        ]));

        return $renglon;
    }

    /**
     * Renglones de servicios, combos o promociones: clon del modelo del dueño con su pivot (precio y cantidad).
     *
     * @param  array   $items     Renglones del borrador.
     * @param  string  $marca     Marca del tipo de renglón (`is_service`, `is_combo`, `is_promocion_vinoteca`).
     * @param  array   $modelos   Modelos del dueño por id.
     * @param  bool    $con_descuento  Si el pivot lleva el descuento de renglón (sólo los servicios).
     * @return \Illuminate\Database\Eloquent\Collection
     * @throws \InvalidArgumentException Si el renglón no trae precio o cantidad numéricos.
     */
    protected static function armar_renglones_simples($items, $marca, $modelos, $con_descuento)
    {
        /** @var \Illuminate\Database\Eloquent\Collection $renglones Resultado. */
        $renglones = new EloquentCollection();

        foreach ($items as $item) {

            if (!is_array($item) || !isset($item[$marca])) {
                continue;
            }

            if (!isset($item['price_vender']) || !is_numeric($item['price_vender']) || !isset($item['amount']) || !is_numeric($item['amount'])) {
                throw new \InvalidArgumentException('Falta el precio o la cantidad de un renglón de la venta.');
            }

            /** @var array $datos_pivot Precio y cantidad del renglón. */
            $datos_pivot = [
                'price'  => $item['price_vender'],
                'amount' => (float) $item['amount'],
            ];

            if ($con_descuento) {
                $datos_pivot['discount'] = SaleHelper::getDiscount($item);
            }

            /** @var \Illuminate\Database\Eloquent\Model $renglon Clon del modelo del dueño. */
            $renglon = clone $modelos[(int) $item['id']];

            $renglon->setRelation('pivot', (new Pivot())->forceFill($datos_pivot));

            $renglones->push($renglon);
        }

        return $renglones;
    }

    /**
     * Descuentos o recargos de la venta: sólo importa el porcentaje del borrador, no se consulta la base.
     *
     * @param  mixed   $ajustes  Lista `[{id, percentage}]` del borrador.
     * @param  string  $clase    `Discount::class` o `Surchage::class`.
     * @return \Illuminate\Database\Eloquent\Collection
     * @throws \InvalidArgumentException Si algún porcentaje no es numérico.
     */
    protected static function armar_ajustes($ajustes, $clase)
    {
        /** @var \Illuminate\Database\Eloquent\Collection $coleccion Resultado. */
        $coleccion = new EloquentCollection();

        if (!is_array($ajustes)) {
            return $coleccion;
        }

        foreach ($ajustes as $ajuste) {

            if (!is_array($ajuste) || !isset($ajuste['percentage']) || !is_numeric($ajuste['percentage'])) {
                throw new \InvalidArgumentException('Falta el porcentaje de un descuento o recargo de la venta.');
            }

            /** @var \Illuminate\Database\Eloquent\Model $modelo Descuento o recargo sin consultar. */
            $modelo = new $clase();

            $modelo->setRelation('pivot', (new Pivot())->forceFill(['percentage' => $ajuste['percentage']]));

            $coleccion->push($modelo);
        }

        return $coleccion;
    }
}
