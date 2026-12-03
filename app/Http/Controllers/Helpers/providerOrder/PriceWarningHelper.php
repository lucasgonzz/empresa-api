<?php

namespace App\Http\Controllers\Helpers\providerOrder;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\Article;
use App\Models\Iva;
use App\Models\Provider;
use App\Models\ProviderOrder;
use Illuminate\Support\Facades\DB;

/**
 * Vista previa del aviso de precio en compras (misión aviso-precio-compras).
 *
 * Por cada renglón de una compra (cargada a mano o leída de una factura escaneada) compara el costo
 * nuevo contra el costo actual del artículo y contra el último costo que se le pagó a ese proveedor, y
 * dice si la variación supera el umbral que eligió el dueño. Es SÓLO LECTURA: no escribe nada.
 *
 * Reglas (fijadas por tests/Feature/AvisoPrecioCompras):
 *  - Todo se compara en PESOS: lo que está en dólares se multiplica por `users.dollar` del dueño.
 *  - El costo nuevo es NETO, con el mismo back-out de IVA que hace `NewProviderOrderHelper::update_cost`.
 *  - Consultas acotadas: una a artículos (con su IVA), una a ofertas del proveedor y una a fórmulas (sólo
 *    con la extensión `formulas_produccion`). Nunca una por renglón.
 */
class PriceWarningHelper
{
    /** Máximo de renglones por pedido. */
    const MAXIMO_DE_RENGLONES = 300;

    /** Cuántos nombres de fórmulas se devuelven por insumo. */
    const MAXIMO_DE_FORMULAS = 3;

    /** Umbral por defecto (%) si el dueño no tiene uno guardado. */
    const UMBRAL_POR_DEFECTO = 10;

    /**
     * Arma la respuesta de la vista previa.
     *
     * @param \App\Models\User $owner Dueño del comercio.
     * @param bool $can_see_cost Si el usuario autenticado puede ver costos (si no, los importes van en null).
     * @param array $datos Entrada: provider_order_id, provider_id, precios_incluyen_iva, moneda_id, update_prices, rows.
     * @return array {umbral, update_prices, can_see_cost, rows: [...]}
     */
    public static function build($owner, $can_see_cost, $datos)
    {
        // Cabecera tal como la mandó el formulario.
        $provider_id          = !empty($datos['provider_id']) ? (int) $datos['provider_id'] : null;
        $precios_incluyen_iva = !empty($datos['precios_incluyen_iva']);
        $moneda_id            = !empty($datos['moneda_id']) ? (int) $datos['moneda_id'] : 1;
        $update_prices        = !empty($datos['update_prices']);
        $compra_id            = null;

        // Una compra ya guardada del dueño manda sobre la cabecera del formulario.
        if (!empty($datos['provider_order_id'])) {

            $compra = ProviderOrder::where('id', $datos['provider_order_id'])
                ->where('user_id', $owner->id)
                ->first();

            if (!is_null($compra)) {
                $compra_id            = (int) $compra->id;
                $provider_id          = $compra->provider_id ? (int) $compra->provider_id : null;
                $precios_incluyen_iva = (bool) $compra->precios_incluyen_iva;
                $moneda_id            = $compra->moneda_id ? (int) $compra->moneda_id : 1;
                $update_prices        = (bool) $compra->update_prices;
            }
        }

        $renglones = isset($datos['rows']) && is_array($datos['rows']) ? $datos['rows'] : [];

        // Ids de artículos pedidos, sin repetir.
        $article_ids = [];

        foreach ($renglones as $renglon) {
            if (!empty($renglon['article_id'])) {
                $article_ids[(int) $renglon['article_id']] = (int) $renglon['article_id'];
            }
        }

        $article_ids = array_values($article_ids);

        // UNA consulta a artículos del dueño (con su IVA): los ajenos no aparecen.
        $articulos = empty($article_ids)
            ? collect()
            : Article::where('user_id', $owner->id)->whereIn('id', $article_ids)->with(['iva', 'provider'])->get()->keyBy('id');

        $ofertas  = self::ofertas_por_articulo($owner, $provider_id, array_keys($articulos->all()), $compra_id);
        $formulas = self::formulas_por_insumo($owner, array_keys($articulos->all()));

        $umbral = (float) $owner->umbral_aviso_precio_porcentaje;

        if ($umbral <= 0) {
            $umbral = self::UMBRAL_POR_DEFECTO;
        }

        // Cotización del dólar como la hace el sistema (ArticleHelper::cotizar y get_total_article): primero el
        // dólar del PROVEEDOR si tiene uno mayor a 0 y, si no, el del dueño. Para el costo nuevo y las ofertas
        // manda el proveedor de la compra; para el costo actual, el del artículo (ver `fila`).
        $proveedor_de_la_compra = is_null($provider_id) ? null : Provider::where('id', $provider_id)->where('user_id', $owner->id)->first();
        $cotizacion = self::cotizacion($proveedor_de_la_compra, $owner);
        $en_dolares_la_compra = $moneda_id === 2;
        $costo_cargado_es_bruto = ArticlePricesHelper::el_costo_cargado_es_bruto($owner, $precios_incluyen_iva);

        // IVA que manda el renglón (el mismo `iva_id` que usa update_article): UNA consulta, sólo si hace falta.
        $ivas_de_renglones = [];

        if ($costo_cargado_es_bruto) {

            $iva_ids = [];

            foreach ($renglones as $renglon) {
                if (!empty($renglon['iva_id'])) {
                    $iva_ids[(int) $renglon['iva_id']] = (int) $renglon['iva_id'];
                }
            }

            if (!empty($iva_ids)) {
                $ivas_de_renglones = Iva::whereIn('id', array_values($iva_ids))->get()->keyBy('id');
            }
        }

        $filas = [];

        foreach ($renglones as $renglon) {

            $article_id = !empty($renglon['article_id']) ? (int) $renglon['article_id'] : 0;

            if (!isset($articulos[$article_id])) {
                continue;
            }

            $filas[] = self::fila(
                $articulos[$article_id],
                $renglon,
                isset($ofertas[$article_id]) ? $ofertas[$article_id] : ['otras' => null, 'propia' => null],
                isset($formulas[$article_id]) ? $formulas[$article_id] : [],
                [
                    'umbral'                 => $umbral,
                    'cotizacion'             => $cotizacion,
                    'dolar_del_duenio'       => (float) $owner->dollar,
                    'ivas_de_renglones'      => $ivas_de_renglones,
                    'en_dolares_la_compra'   => $en_dolares_la_compra,
                    'costo_cargado_es_bruto' => $costo_cargado_es_bruto,
                    'can_see_cost'           => $can_see_cost,
                ]
            );
        }

        return [
            'umbral'       => $umbral,
            'update_prices' => $update_prices,
            'can_see_cost' => $can_see_cost,
            'rows'         => $filas,
        ];
    }

    /**
     * Cotización del dólar para un proveedor: el suyo si es mayor a 0 y, si no, el del dueño.
     *
     * @param \App\Models\Provider|null $proveedor
     * @param \App\Models\User $owner
     * @return float 0 si no hay ninguna cotización.
     */
    protected static function cotizacion($proveedor, $owner)
    {
        // Sólo vale el dólar de un proveedor del dueño: uno de otro comercio nunca influye.
        if (!is_null($proveedor) && (int) $proveedor->user_id === (int) $owner->id
            && !is_null($proveedor->dolar) && (float) $proveedor->dolar > 0) {
            return (float) $proveedor->dolar;
        }

        return (float) $owner->dollar;
    }

    /**
     * Última oferta de compra de cada artículo a este proveedor (que no sea la de esta compra) y la
     * oferta propia de esta compra. UNA sola consulta.
     *
     * @param \App\Models\User $owner
     * @param int|null $provider_id
     * @param array $article_ids
     * @param int|null $compra_id Compra que se está editando (null si es una nueva).
     * @return array [article_id => ['otras' => fila|null, 'propia' => fila|null]]
     */
    protected static function ofertas_por_articulo($owner, $provider_id, $article_ids, $compra_id)
    {
        $resultado = [];

        if (is_null($provider_id) || empty($article_ids)) {
            return $resultado;
        }

        $ofertas = DB::table('provider_price_offers')
            ->where('user_id', $owner->id)
            ->where('provider_id', $provider_id)
            ->where('origen', 'compra')
            ->whereIn('article_id', $article_ids)
            ->orderBy('fecha', 'DESC')
            ->orderBy('id', 'DESC')
            ->get();

        foreach ($ofertas as $oferta) {

            $id = (int) $oferta->article_id;

            if (!isset($resultado[$id])) {
                $resultado[$id] = ['otras' => null, 'propia' => null];
            }

            $es_de_esta_compra = !is_null($compra_id) && (int) $oferta->referencia_id === $compra_id;

            if ($es_de_esta_compra) {

                if (is_null($resultado[$id]['propia'])) {
                    $resultado[$id]['propia'] = $oferta;
                }
            } elseif (is_null($resultado[$id]['otras'])) {
                $resultado[$id]['otras'] = $oferta;
            }
        }

        return $resultado;
    }

    /**
     * Nombres de los productos cuya fórmula (ruta por defecto) usa cada insumo. UNA consulta, y sólo si el
     * dueño tiene la extensión `formulas_produccion`.
     *
     * @param \App\Models\User $owner
     * @param array $article_ids
     * @return array [article_id => [nombre, ...]] (sin repetir)
     */
    protected static function formulas_por_insumo($owner, $article_ids)
    {
        $resultado = [];

        if (empty($article_ids) || !UserHelper::hasExtencion('formulas_produccion', $owner)) {
            return $resultado;
        }

        $filas = DB::table('article_recipe_route as arr')
            ->join('recipe_routes as rr', 'rr.id', '=', 'arr.recipe_route_id')
            ->join('recipes as r', 'r.id', '=', 'rr.recipe_id')
            ->join('articles as producto', 'producto.id', '=', 'r.article_id')
            ->where('rr.is_default', 1)
            ->whereNotNull('arr.formula_unit')
            ->where('r.user_id', $owner->id)
            ->whereIn('arr.article_id', $article_ids)
            ->orderBy('producto.name')
            ->select('arr.article_id', 'producto.name')
            ->get();

        foreach ($filas as $fila) {

            $id = (int) $fila->article_id;

            if (!isset($resultado[$id])) {
                $resultado[$id] = [];
            }

            if (!in_array($fila->name, $resultado[$id], true)) {
                $resultado[$id][] = $fila->name;
            }
        }

        return $resultado;
    }

    /**
     * Calcula la fila de un renglón.
     *
     * @param \App\Models\Article $articulo
     * @param array $renglon {article_id, cost, cost_in_dollars}
     * @param array $ofertas {otras, propia}
     * @param array $formulas Nombres de productos que usan el insumo.
     * @param array $contexto umbral, cotizacion, en_dolares_la_compra, costo_cargado_es_bruto, can_see_cost
     * @return array
     */
    protected static function fila($articulo, $renglon, $ofertas, $formulas, $contexto)
    {
        // Dólar de la compra (costo nuevo y ofertas) y dólar del proveedor del artículo (costo actual).
        $cotizacion_compra   = $contexto['cotizacion'];
        $cotizacion_articulo = self::cotizacion($articulo->provider, (object) ['id' => $articulo->user_id, 'dollar' => $contexto['dolar_del_duenio']]);

        // Costo nuevo, neto y en la moneda en que se cargó.
        $costo_cargado = isset($renglon['cost']) && $renglon['cost'] !== '' ? $renglon['cost'] : null;
        $nuevo_en_dolares = !empty($renglon['cost_in_dollars']) || $contexto['en_dolares_la_compra'];

        $nuevo = null;

        if (!is_null($costo_cargado)) {

            $nuevo = (float) $costo_cargado;

            // Mismo back-out que NewProviderOrderHelper::update_cost, pero con el IVA ya cargado.
            // El IVA del renglón (si viene) manda sobre el del catálogo, igual que en update_article.
            $iva = $articulo->iva;

            if (!empty($renglon['iva_id']) && isset($contexto['ivas_de_renglones'][(int) $renglon['iva_id']])) {
                $iva = $contexto['ivas_de_renglones'][(int) $renglon['iva_id']];
            }

            if ($contexto['costo_cargado_es_bruto'] && !is_null($iva)
                && $iva->percentage != '0' && $iva->percentage != 'Exento' && $iva->percentage != 'No Gravado') {
                $nuevo = $nuevo / (1 + ((float) $iva->percentage / 100));
            }
        }

        // Costo actual del artículo: si esta compra ya lo actualizó, el de antes de ella.
        $actual = is_null($articulo->cost) ? null : (float) $articulo->cost;
        $propia = $ofertas['propia'];

        if (!is_null($propia) && (int) $propia->updated_article_cost === 1 && !is_null($propia->previous_article_cost)) {
            $actual = (float) $propia->previous_article_cost;
        }

        $actual_en_dolares = (bool) $articulo->cost_in_dollars;

        // Último costo pagado a este proveedor (otra compra).
        $otra = $ofertas['otras'];
        $ultimo = is_null($otra) ? null : (float) $otra->cost;
        $ultimo_en_dolares = !is_null($otra) && (int) $otra->moneda_id === 2;

        // Conversión a pesos; sin cotización no se puede comparar lo que esté en dólares.
        $sin_cotizacion = false;

        $a_pesos = function ($valor, $en_dolares, $cotizacion) use (&$sin_cotizacion) {

            if (is_null($valor) || !$en_dolares) {
                return $valor;
            }

            if ($cotizacion <= 0) {
                $sin_cotizacion = true;
                return null;
            }

            return $valor * $cotizacion;
        };

        $nuevo_pesos  = $a_pesos($nuevo, $nuevo_en_dolares, $cotizacion_compra);
        $actual_pesos = $a_pesos($actual, $actual_en_dolares, $cotizacion_articulo);
        $ultimo_pesos = $a_pesos($ultimo, $ultimo_en_dolares, $cotizacion_compra);

        $variacion = null;
        $variacion_proveedor = null;
        $motivo = null;

        if (is_null($nuevo)) {
            $motivo = 'sin_costo_nuevo';
        } elseif ($sin_cotizacion && (is_null($nuevo_pesos) || is_null($actual_pesos))) {
            $motivo = 'sin_cotizacion';
        } elseif (is_null($actual_pesos) || $actual_pesos <= 0) {
            $motivo = 'sin_costo_anterior';
        } else {
            $variacion = round(($nuevo_pesos - $actual_pesos) / $actual_pesos * 100, 2);
        }

        if (!is_null($nuevo_pesos) && !is_null($ultimo_pesos) && $ultimo_pesos > 0) {
            $variacion_proveedor = round(($nuevo_pesos - $ultimo_pesos) / $ultimo_pesos * 100, 2);
        }

        $sentido = 'igual';

        if (!is_null($variacion) && $variacion > 0) {
            $sentido = 'sube';
        } elseif (!is_null($variacion) && $variacion < 0) {
            $sentido = 'baja';
        }

        $ver = $contexto['can_see_cost'];

        return [
            'article_id'                     => (int) $articulo->id,
            'costo_nuevo'                    => $ver && !is_null($nuevo_pesos) ? round($nuevo_pesos, 2) : null,
            'costo_actual'                   => $ver && !is_null($actual_pesos) ? round($actual_pesos, 2) : null,
            'ultimo_costo_proveedor'         => $ver && !is_null($ultimo_pesos) ? round($ultimo_pesos, 2) : null,
            'ultima_compra_fecha'            => is_null($otra) ? null : $otra->fecha,
            'variacion_porcentaje'           => $variacion,
            'variacion_proveedor_porcentaje' => $variacion_proveedor,
            'sentido'                        => $sentido,
            'supera_umbral'                  => !is_null($variacion) && abs($variacion) > $contexto['umbral'],
            'motivo_sin_variacion'           => $motivo,
            'formulas'                       => array_slice($formulas, 0, self::MAXIMO_DE_FORMULAS),
            'formulas_total'                 => count($formulas),
        ];
    }
}
