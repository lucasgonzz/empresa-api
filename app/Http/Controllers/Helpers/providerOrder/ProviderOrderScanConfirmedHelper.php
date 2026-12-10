<?php

namespace App\Http\Controllers\Helpers\providerOrder;

use App\Models\Article;
use App\Models\Iva;
use App\Models\Provider;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderScan;

/**
 * Lo que el escaneo de una factura de compra sabe de los proveedores de sus artículos y de su
 * propia confirmación (misión escaneo-proveedor-historial).
 *
 * Tiene tres trabajos, todos de lectura o de armado de datos (nada acá escribe en la base):
 *
 *  1. provider_snapshots(): foto del proveedor y del código actuales de unos artículos. Sirve para
 *     el "Hoy: ..." de la revisión y para guardar el "antes" y el "después" al confirmar.
 *  2. attach_record(): suma a cada ítem confirmado la clave `asentado` (qué había antes, qué quedó).
 *  3. confirmed_view(): rearma un escaneo ya confirmado con la forma que lee el modal de revisión,
 *     para poder volver a verlo en sólo lectura desde el historial.
 *
 * 🔴 `provider_code` se lee CRUDO de articles (toBase), no por el modelo: es el código principal
 * que tiene el artículo hoy, y es justo lo que se quiere mostrar y guardar.
 */
class ProviderOrderScanConfirmedHelper
{
    /**
     * Foto del proveedor principal y del código actual de cada artículo pedido.
     *
     * Los proveedores borrados (soft delete) también se resuelven, porque el artículo puede seguir
     * apuntando a uno. Todo se filtra por el dueño del comercio.
     *
     * @param  int    $owner_id     Dueño del comercio (articles.user_id).
     * @param  array  $article_ids  Ids de artículos (se ignoran vacíos y repetidos).
     * @return array  [article_id => ['id' => int|null, 'nombre' => string|null, 'codigo' => string|null]]
     */
    public static function provider_snapshots($owner_id, array $article_ids)
    {
        // Ids limpios y sin repetir; con la lista vacía no hay nada que consultar.
        $ids = array_values(array_unique(array_filter($article_ids)));

        if (!$ids) {
            return [];
        }

        // Proveedor y código principal tal cual están en la tabla de artículos.
        $filas = Article::withTrashed()
            ->where('user_id', $owner_id)
            ->whereIn('id', $ids)
            ->toBase()
            ->get(['id', 'provider_id', 'provider_code']);

        // Nombres de los proveedores involucrados.
        $provider_ids = [];
        foreach ($filas as $fila) {
            if ($fila->provider_id) {
                $provider_ids[] = $fila->provider_id;
            }
        }

        $nombres = [];
        if ($provider_ids) {
            $nombres = Provider::withTrashed()
                ->where('user_id', $owner_id)
                ->whereIn('id', array_unique($provider_ids))
                ->pluck('name', 'id')
                ->all();
        }

        $fotos = [];
        foreach ($filas as $fila) {
            $provider_id = $fila->provider_id ? (int) $fila->provider_id : null;
            $codigo      = ($fila->provider_code === null || $fila->provider_code === '') ? null : (string) $fila->provider_code;

            $fotos[(int) $fila->id] = [
                'id'     => $provider_id,
                'nombre' => $provider_id && isset($nombres[$provider_id]) ? $nombres[$provider_id] : null,
                'codigo' => $codigo,
            ];
        }

        return $fotos;
    }

    /**
     * Suma a cada ítem confirmado la clave `asentado` con lo que pasó con su proveedor.
     *
     * Los ítems que no se asentaron (saltados) quedan como vinieron. El resto del ítem no se toca:
     * lo siguen leyendo otros (el asistente de IA lee `article_id`, `update_provider`, etc.).
     *
     * @param  array  $articulos_request  Ítems confirmados, tal como los mandó la SPA.
     * @param  array  $registros          [indice del ítem => ['article_id' => int, 'creado' => bool,
     *                                    'proveedor_antes' => foto|null, 'proveedor_despues' => foto|null]]
     * @return array  Los mismos ítems, con `asentado` donde corresponde.
     */
    public static function attach_record(array $articulos_request, array $registros)
    {
        foreach ($registros as $indice => $registro) {
            if (isset($articulos_request[$indice]) && is_array($articulos_request[$indice])) {
                $articulos_request[$indice]['asentado'] = $registro;
            }
        }

        return $articulos_request;
    }

    /**
     * Rearma el `resultado` de un escaneo confirmado con la forma de la revisión.
     *
     * Contrato (lo que recibe el modal en sólo lectura):
     *  - `articulos[i]`: fila, incluir, la coincidencia con el artículo (id y nombre en el catálogo) y `decision_proveedor`.
     *  - `factura`: la factura que leyó la IA mezclada con la que se confirmó, con los IVA normalizados.
     * Las demás claves del resultado (columnas_detectadas, avisos, version...) se conservan.
     *
     * @param  \App\Models\ProviderOrderScan  $scan
     * @param  \App\Models\ProviderOrder|null $provider_order  Compra del escaneo (puede faltar).
     * @return array
     */
    public static function confirmed_view(ProviderOrderScan $scan, $provider_order = null)
    {
        $resultado = is_array($scan->resultado) ? $scan->resultado : [];

        // Proveedor de la compra: contra él se decide si el artículo "pasó" o "siguió".
        $provider_id_compra = $provider_order ? (int) $provider_order->provider_id : 0;

        // Sólo los ítems que son arrays, en orden.
        $items = [];
        if (isset($resultado['articulos']) && is_array($resultado['articulos'])) {
            foreach ($resultado['articulos'] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
        }

        // Ids de artículos para traer el nombre vigente de una sola consulta.
        $ids = [];
        foreach ($items as $item) {
            $id = self::article_id_of($item);
            if ($id) {
                $ids[] = $id;
            }
        }

        $nombres = [];
        if ($ids) {
            $nombres = Article::withTrashed()
                ->where('user_id', $scan->user_id)
                ->whereIn('id', array_unique($ids))
                ->pluck('name', 'id')
                ->all();
        }

        $articulos = [];
        foreach ($items as $indice => $item) {
            $articulos[] = self::view_item($item, $indice + 1, $provider_id_compra, $nombres);
        }

        $resultado['articulos'] = $articulos;
        $resultado['factura']   = self::merged_invoice($resultado);

        return $resultado;
    }

    /**
     * Id del artículo que se asentó en un ítem: el del registro `asentado` o, si no hay, el del pedido.
     *
     * @param  array  $item
     * @return int|null
     */
    protected static function article_id_of(array $item)
    {
        if (isset($item['asentado']['article_id']) && $item['asentado']['article_id']) {
            return (int) $item['asentado']['article_id'];
        }

        if (isset($item['article_id']) && $item['article_id']) {
            return (int) $item['article_id'];
        }

        return null;
    }

    /**
     * Un renglón confirmado con la forma de un renglón de revisión.
     *
     * @param  array  $item                Ítem tal como quedó guardado al confirmar.
     * @param  int    $fila                Número de fila (base 1).
     * @param  int    $provider_id_compra  Proveedor de la compra (0 si no se conoce).
     * @param  array  $nombres             [article_id => nombre vigente en el catálogo].
     * @return array
     */
    protected static function view_item(array $item, $fila, $provider_id_compra, array $nombres)
    {
        // Registro de lo asentado (no existe en escaneos confirmados antes de esta versión).
        $asentado = isset($item['asentado']) && is_array($item['asentado']) ? $item['asentado'] : null;
        $article_id = self::article_id_of($item);
        $creado = $asentado && !empty($asentado['creado']);

        $despues = $asentado && isset($asentado['proveedor_despues']) && is_array($asentado['proveedor_despues'])
            ? $asentado['proveedor_despues']
            : null;

        $criterio = null;
        if ($creado) {
            $criterio = 'creado';
        } elseif ($article_id) {
            $criterio = 'manual';
        }

        $vista = $item;
        unset($vista['asentado']);

        $vista['fila']                 = $fila;
        $vista['pagina']               = null;
        $vista['incluir']              = true;
        $vista['bar_code']             = isset($item['bar_code']) ? $item['bar_code'] : null;
        $vista['codigo_proveedor']     = isset($item['codigo_proveedor']) ? $item['codigo_proveedor'] : null;
        $vista['nombre']               = isset($item['nombre']) ? $item['nombre'] : null;
        $vista['cantidad']             = isset($item['cantidad']) ? $item['cantidad'] : null;
        $vista['costo_unitario']       = isset($item['costo_unitario']) ? $item['costo_unitario'] : null;
        $vista['descuento_porcentaje'] = isset($item['descuento_porcentaje']) ? $item['descuento_porcentaje'] : null;
        $vista['iva_id']               = isset($item['iva_id']) ? $item['iva_id'] : null;
        $vista['notas']                = isset($item['notas']) ? $item['notas'] : null;
        $vista['crear_en_catalogo']    = !empty($item['crear_en_catalogo']) && filter_var($item['crear_en_catalogo'], FILTER_VALIDATE_BOOLEAN);
        $vista['total_linea']          = null;
        $vista['campos_dudosos']       = [];
        $vista['match'] = [
            'estado'             => $article_id ? 'encontrado' : 'sin_match',
            'article_id'         => $article_id,
            'criterio'           => $criterio,
            'nombre_en_catalogo' => $article_id && isset($nombres[$article_id]) ? $nombres[$article_id] : null,
            'provider_id'        => $despues && isset($despues['id']) ? $despues['id'] : null,
            'candidatos'         => [],
        ];
        $vista['decision_proveedor'] = self::provider_decision($item, $asentado, $provider_id_compra);

        return $vista;
    }

    /**
     * Qué pasó con el proveedor de un artículo al confirmar: pasó al de la compra, siguió con el suyo o
     * no hay nada que decir (null).
     *
     * @param  array       $item                Ítem confirmado.
     * @param  array|null  $asentado            Registro de lo asentado, si lo hay.
     * @param  int         $provider_id_compra  Proveedor de la compra.
     * @return array|null  ['estado' => 'paso'|'siguio', 'antes' => foto|null, 'despues' => foto|null]
     */
    protected static function provider_decision(array $item, $asentado, $provider_id_compra)
    {
        // Escaneo confirmado con esta versión: se compara el antes con el proveedor de la compra.
        if ($asentado !== null) {
            $antes   = isset($asentado['proveedor_antes']) && is_array($asentado['proveedor_antes']) ? $asentado['proveedor_antes'] : null;
            $despues = isset($asentado['proveedor_despues']) && is_array($asentado['proveedor_despues']) ? $asentado['proveedor_despues'] : null;

            $antes_id = $antes && !empty($antes['id']) ? (int) $antes['id'] : 0;

            // Sin proveedor anterior (artículo nuevo o sin proveedor) o ya del proveedor de la compra: no hubo decisión.
            if ($antes_id <= 0 || $antes_id === (int) $provider_id_compra) {
                return null;
            }

            $despues_id = $despues && !empty($despues['id']) ? (int) $despues['id'] : 0;

            return [
                'estado'  => $despues_id === (int) $provider_id_compra ? 'paso' : 'siguio',
                'antes'   => $antes,
                'despues' => $despues,
            ];
        }

        // Escaneo confirmado antes de esta versión: sólo se sabe lo que el usuario eligió.
        if (!isset($item['update_provider'])) {
            return null;
        }

        $eligio = filter_var($item['update_provider'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($eligio === null) {
            return null;
        }

        return ['estado' => $eligio ? 'paso' : 'siguio', 'antes' => null, 'despues' => null];
    }

    /**
     * Factura de la vista: la que leyó la IA completada con la que se confirmó, con los IVA normalizados.
     *
     * @param  array  $resultado  Resultado guardado del escaneo.
     * @return array
     */
    protected static function merged_invoice(array $resultado)
    {
        $leida      = isset($resultado['factura_leida']) && is_array($resultado['factura_leida']) ? $resultado['factura_leida'] : [];
        $confirmada = isset($resultado['factura']) && is_array($resultado['factura']) ? $resultado['factura'] : [];

        $factura = array_merge($leida, $confirmada);

        if (isset($factura['ivas']) && is_array($factura['ivas'])) {
            // Porcentajes de las alícuotas usadas, de una sola consulta.
            $iva_ids = [];
            foreach ($factura['ivas'] as $iva) {
                if (is_array($iva) && !empty($iva['iva_id'])) {
                    $iva_ids[] = $iva['iva_id'];
                }
            }
            $porcentajes = $iva_ids ? Iva::whereIn('id', array_unique($iva_ids))->pluck('percentage', 'id')->all() : [];

            $normalizadas = [];
            foreach ($factura['ivas'] as $iva) {
                if (!is_array($iva)) {
                    continue;
                }

                $iva_id = isset($iva['iva_id']) ? $iva['iva_id'] : null;

                if (!isset($iva['importe']) && isset($iva['iva_importe'])) {
                    $iva['importe'] = $iva['iva_importe'];
                }
                if (!isset($iva['porcentaje']) && $iva_id !== null && isset($porcentajes[$iva_id])) {
                    $iva['porcentaje'] = $porcentajes[$iva_id];
                }

                $normalizadas[] = $iva;
            }

            $factura['ivas'] = $normalizadas;
        }

        return $factura;
    }
}
