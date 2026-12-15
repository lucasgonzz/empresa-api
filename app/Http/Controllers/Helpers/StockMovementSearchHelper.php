<?php

namespace App\Http\Controllers\Helpers;

use App\Models\StockMovement;
use DateInterval;
use DateTime;

/**
 * Búsqueda avanzada en el historial de movimientos de stock de un artículo (misión
 * filtros-movimientos-stock).
 *
 * Filtros opcionales (todos se combinan con AND entre sí y con el concepto):
 *  - address_id: entero > 0; movimientos con esa sucursal de origen O de destino.
 *  - fecha_desde / fecha_hasta: AAAA-MM-DD, día completo inclusivo (hora local de la app).
 *  - cantidad_min / cantidad_max: sobre `amount` CON SIGNO (ventas negativas), tal como se muestra.
 *  - stock_resultante_min / stock_resultante_max: según stock_resultante_en:
 *      'global'   (por defecto): sobre la columna `stock_resultante`.
 *      'deposito': sobre el `resultante` del renglón de `address_id` en el bloque `articulo` de la
 *                  foto `stock_por_deposito`; los movimientos sin foto o sin ese depósito no cuentan.
 *
 * Un parámetro vacío, ausente o inválido se IGNORA (sin errores de validación). El límite "últimos N"
 * se aplica DESPUÉS de filtrar.
 *
 * Compatible con PHP 7.4.
 */
class StockMovementSearchHelper
{
    /**
     * Cantidad de movimientos que se leen por lote al filtrar por resultante en un depósito.
     */
    const TAMANO_LOTE = 500;

    /**
     * Devuelve los últimos N movimientos del artículo que cumplen los filtros, del más nuevo al más viejo.
     *
     * @param int|string $article_id  Artículo del que se piden los movimientos.
     * @param int|string $ultimos_movimientos  Cantidad máxima de movimientos a devolver.
     * @param int|string $concepto_id  0 = todos los conceptos.
     * @param array $input  Query string crudo (se normaliza acá).
     * @return \Illuminate\Support\Collection  Movimientos con `article_variant` y `sale` cargados.
     */
    static function search($article_id, $ultimos_movimientos, $concepto_id, $input)
    {
        $filtros = self::normalizar_filtros(is_array($input) ? $input : []);
        $limite = (int) $ultimos_movimientos;

        // Consulta base: artículo, concepto y los filtros que se resuelven en SQL.
        $query = self::query_base($article_id, $concepto_id, $filtros);

        if (self::filtra_resultante_por_deposito($filtros)) {
            $models = self::recorrer_por_deposito($query, $limite, $filtros);
        } else {
            $models = $query->take($limite)->get();
        }

        // Mismas relaciones que devolvía el endpoint antes de los filtros.
        $models->load('article_variant', 'sale');

        return $models;
    }

    /**
     * Deja sólo los filtros válidos del query string, con su valor ya tipado.
     *
     * @param array $input
     * @return array  Claves posibles: address_id (int), fecha_desde y fecha_hasta (string AAAA-MM-DD),
     *                cantidad_min/max y stock_resultante_min/max (float como string numérico),
     *                stock_resultante_en ('global'|'deposito').
     */
    static function normalizar_filtros($input)
    {
        $filtros = [];

        // Sucursal: entero positivo (sólo dígitos, con tope de largo para no desbordar).
        if (isset($input['address_id']) && is_string($input['address_id'])
            && ctype_digit($input['address_id']) && strlen($input['address_id']) <= 10
            && (int) $input['address_id'] > 0) {
            $filtros['address_id'] = (int) $input['address_id'];
        }

        // Fechas: formato estricto y fecha real (rechaza 2026-02-31).
        foreach (['fecha_desde', 'fecha_hasta'] as $clave) {
            if (isset($input[$clave]) && self::fecha_valida($input[$clave])) {
                $filtros[$clave] = $input[$clave];
            }
        }

        // Límites numéricos (con punto decimal, pueden ser negativos).
        foreach (['cantidad_min', 'cantidad_max', 'stock_resultante_min', 'stock_resultante_max'] as $clave) {
            if (isset($input[$clave]) && is_string($input[$clave]) && is_numeric($input[$clave])) {
                $filtros[$clave] = trim($input[$clave]);
            }
        }

        // Dónde se mide el resultante: sólo 'deposito' cambia el comportamiento.
        $filtros['stock_resultante_en'] = (isset($input['stock_resultante_en']) && $input['stock_resultante_en'] === 'deposito')
            ? 'deposito'
            : 'global';

        return $filtros;
    }

    /**
     * Indica si hay que evaluar el resultante contra la foto de un depósito: pide 'deposito', hay al menos
     * un límite y hay sucursal válida (sin sucursal el rango de resultante se ignora).
     *
     * @param array $filtros  Filtros ya normalizados.
     * @return bool
     */
    static function filtra_resultante_por_deposito($filtros)
    {
        return $filtros['stock_resultante_en'] === 'deposito'
            && isset($filtros['address_id'])
            && (isset($filtros['stock_resultante_min']) || isset($filtros['stock_resultante_max']));
    }

    /**
     * Valida una fecha AAAA-MM-DD real.
     *
     * @param mixed $valor
     * @return bool
     */
    protected static function fecha_valida($valor)
    {
        if (!is_string($valor)) {
            return false;
        }

        $fecha = DateTime::createFromFormat('Y-m-d', $valor);

        return $fecha !== false && $fecha->format('Y-m-d') === $valor;
    }

    /**
     * Arma la consulta con todos los filtros que se resuelven en SQL, ordenada del más nuevo al más viejo.
     *
     * @param int|string $article_id
     * @param int|string $concepto_id
     * @param array $filtros  Filtros normalizados.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected static function query_base($article_id, $concepto_id, $filtros)
    {
        $query = StockMovement::where('article_id', $article_id);

        if ($concepto_id != 0) {
            $query->where('concepto_stock_movement_id', $concepto_id);
        }

        // Sucursal: origen o destino, agrupado para no romper los otros AND.
        if (isset($filtros['address_id'])) {
            $address_id = $filtros['address_id'];
            $query->where(function ($grupo) use ($address_id) {
                $grupo->where('from_address_id', $address_id)
                      ->orWhere('to_address_id', $address_id);
            });
        }

        // Fechas como texto local, sin whereDate, para que el índice por fecha siga sirviendo.
        if (isset($filtros['fecha_desde'])) {
            $query->where('created_at', '>=', $filtros['fecha_desde'].' 00:00:00');
        }
        if (isset($filtros['fecha_hasta'])) {
            $dia_siguiente = DateTime::createFromFormat('Y-m-d', $filtros['fecha_hasta']);
            $dia_siguiente->add(new DateInterval('P1D'));
            $query->where('created_at', '<', $dia_siguiente->format('Y-m-d').' 00:00:00');
        }

        // Cantidad con signo.
        if (isset($filtros['cantidad_min'])) {
            $query->where('amount', '>=', $filtros['cantidad_min']);
        }
        if (isset($filtros['cantidad_max'])) {
            $query->where('amount', '<=', $filtros['cantidad_max']);
        }

        // Resultante global (en SQL). El de depósito se evalúa en PHP más abajo.
        if ($filtros['stock_resultante_en'] === 'global') {
            if (isset($filtros['stock_resultante_min'])) {
                $query->where('stock_resultante', '>=', $filtros['stock_resultante_min']);
            }
            if (isset($filtros['stock_resultante_max'])) {
                $query->where('stock_resultante', '<=', $filtros['stock_resultante_max']);
            }
        }

        return $query->orderBy('id', 'DESC');
    }

    /**
     * Recorre los movimientos por lotes (del más nuevo al más viejo, paginando por id) y se queda con los
     * que cumplen el rango de resultante en el depósito, hasta juntar el límite o agotar el artículo.
     * Un prefiltro LIKE sobre el texto de la foto descarta en SQL los que no mencionan el depósito.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query  Consulta base (ya ordenada por id DESC).
     * @param int $limite  Cantidad máxima de movimientos a devolver.
     * @param array $filtros  Filtros normalizados (con address_id y algún límite de resultante).
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected static function recorrer_por_deposito($query, $limite, $filtros)
    {
        $query->whereNotNull('stock_por_deposito')
              ->where('stock_por_deposito', 'like', '%"address_id":'.(int) $filtros['address_id'].',%');

        $elegidos = [];
        $ultimo_id = null;

        while (count($elegidos) < $limite) {
            $lote_query = clone $query;
            if (!is_null($ultimo_id)) {
                $lote_query->where('id', '<', $ultimo_id);
            }

            $lote = $lote_query->limit(self::TAMANO_LOTE)->get();

            if ($lote->isEmpty()) {
                break;
            }

            foreach ($lote as $movimiento) {
                if (count($elegidos) >= $limite) {
                    break;
                }
                if (self::cumple_resultante_en_deposito($movimiento, $filtros)) {
                    $elegidos[] = $movimiento;
                }
            }

            $ultimo_id = $lote->last()->id;

            // Un lote incompleto significa que no quedan más movimientos.
            if ($lote->count() < self::TAMANO_LOTE) {
                break;
            }
        }

        return $query->getModel()->newCollection($elegidos);
    }

    /**
     * Evalúa el rango de resultante contra el renglón del depósito en el bloque `articulo` de la foto.
     *
     * @param \App\Models\StockMovement $movimiento  Con `stock_por_deposito` ya casteado a array.
     * @param array $filtros  Filtros normalizados.
     * @return bool  false si no hay foto o no hay renglón de ese depósito.
     */
    protected static function cumple_resultante_en_deposito($movimiento, $filtros)
    {
        $foto = $movimiento->stock_por_deposito;

        if (!is_array($foto) || !isset($foto['articulo']) || !is_array($foto['articulo'])) {
            return false;
        }

        foreach ($foto['articulo'] as $renglon) {
            if (!is_array($renglon) || !isset($renglon['address_id']) || (int) $renglon['address_id'] !== (int) $filtros['address_id']) {
                continue;
            }
            if (!isset($renglon['resultante']) || !is_numeric($renglon['resultante'])) {
                return false;
            }

            $resultante = round((float) $renglon['resultante'], 2);

            if (isset($filtros['stock_resultante_min']) && $resultante < (float) $filtros['stock_resultante_min']) {
                return false;
            }
            if (isset($filtros['stock_resultante_max']) && $resultante > (float) $filtros['stock_resultante_max']) {
                return false;
            }

            return true;
        }

        return false;
    }
}
