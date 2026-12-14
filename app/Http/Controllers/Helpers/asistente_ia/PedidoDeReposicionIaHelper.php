<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use Illuminate\Support\Facades\DB;

/**
 * Herramienta `exportar_pedido_de_reposicion` (misión asistente-diario-20261214-b, Q1): el pedido a los proveedores armado con lo
 * VENDIDO en un período, un Excel por proveedor, con las filas escritas por el SERVIDOR.
 *
 * 🔴 EL CASO REAL (Servian, 13/12, conv 4): el dueño pidió «armame el pedido para comprar a un proveedor en base a los artículos
 * vendidos» de noviembre, para TODOS los proveedores, «un Excel para cada proveedor» con la cantidad vendida. Ninguna herramienta
 * armaba eso: el asistente pidió el proveedor de más, listó los artículos en texto (cortado por largo, con MAX_TOKENS = 1500), prometió
 * los Excel con «seguí» y terminó diciendo que no podía. Las filas tienen que salir del servidor, nunca del modelo.
 *
 * Qué hace:
 *  - Cuenta lo vendido CON EL MISMO CRITERIO que `consultar_articulos_mas_vendidos` (`ConsultasSistemaIaHelper::mas_vendidos()`): suma
 *    `article_purchases.amount` por artículo del dueño, con la venta no borrada y que no sea una consolidación de facturación, dentro
 *    del rango de días (semiabierto) sobre `article_purchases.created_at`. Una sola consulta SQL de ventas por llamada.
 *  - Agrupa por el ID del proveedor de la FICHA del artículo (`articles.provider_id`): dos proveedores con el mismo nombre salen en
 *    archivos distintos, con su número en el título; sin proveedor (o con uno borrado) va a «Sin proveedor».
 *  - Arma un archivo por proveedor con `ArchivosDelAgenteIaHelper::guardar_tabla_en_excel` (mismo canal y misma seguridad del link).
 *  - Devuelve de a MAX_PROVEEDORES_POR_PAGINA proveedores; el resto se pide con `pagina`.
 *
 * Los artículos cuyas unidades netas dan 0 o menos (devoluciones como renglones negativos) quedan afuera del pedido.
 *
 * PHP 7.4: sin match, nullsafe, str_contains ni argumentos nombrados.
 */
class PedidoDeReposicionIaHelper
{
    /** Cuántos proveedores (con su archivo) se arman por llamada: 15 links caben en un WhatsApp y en la salida del modelo. */
    const MAX_PROVEEDORES_POR_PAGINA = 15;

    /** El grupo de los artículos que no tienen proveedor vivo en la ficha. */
    const SIN_PROVEEDOR = 'Sin proveedor';

    /** Criterio de cantidad: pedir lo vendido (por defecto, lo que pide el dueño). */
    const CANTIDAD_VENDIDA = 'vendida';

    /** Criterio de cantidad: pedir lo vendido menos lo que hay en stock. */
    const CANTIDAD_VENDIDA_MENOS_STOCK = 'vendida_menos_stock';

    /**
     * Arma los Excel del pedido de reposición.
     *
     * @param  int  $owner_id  Dueño (nunca Auth): todo se acota por él (bases compartidas).
     * @param  AiConversation|null  $conversation  La conversación.
     * @param  AiMessage|null  $assistant_message  El mensaje del asistente que pidió los archivos.
     * @param  array  $input  desde, hasta (AAAA-MM-DD, obligatorios), proveedor, cantidad, pagina.
     * @return array<string, mixed>  El resumen por proveedor con su link; o la respuesta negativa.
     */
    public static function exportar($owner_id, $conversation, $assistant_message, array $input): array
    {
        $owner_id = (int) $owner_id;

        // El período: los dos días, bien escritos y en orden.
        $desde = self::fecha_pedida($input, 'desde');
        $hasta = self::fecha_pedida($input, 'hasta');

        if (is_null($desde) || is_null($hasta)) {

            return RespuestaDeCargaIa::error('Necesito el período: desde y hasta, los dos como AAAA-MM-DD (por ejemplo 2026-11-01 y 2026-11-30).');
        }

        if ($desde > $hasta) {

            return RespuestaDeCargaIa::error('La fecha «desde» es posterior a «hasta»: revisá el período.');
        }

        // El criterio de la cantidad a pedir: sólo dos valores; cualquier otro (o ninguno) es «vendida».
        $cantidad_pedida = (isset($input['cantidad']) && trim((string) $input['cantidad']) === self::CANTIDAD_VENDIDA_MENOS_STOCK)
            ? self::CANTIDAD_VENDIDA_MENOS_STOCK
            : self::CANTIDAD_VENDIDA;

        // La página (desde 1).
        $pagina = isset($input['pagina']) ? (int) $input['pagina'] : 1;

        if ($pagina < 1) {

            $pagina = 1;
        }

        // Un proveedor opcional: se resuelve sin adivinar (si hay dudas, la respuesta negativa vuelve tal cual).
        $proveedor_id = null;

        if (isset($input['proveedor']) && trim((string) $input['proveedor']) !== '') {

            $proveedor = FiltroDeArticulosIaHelper::resolver_relacion($owner_id, 'proveedor', $input['proveedor']);

            if (RespuestaDeCargaIa::es_negativa($proveedor)) {

                return $proveedor;
            }

            $proveedor_id = (int) $proveedor->id;
        }

        // Lo vendido por artículo, con el proveedor de la ficha: la ÚNICA consulta de ventas de la llamada.
        $vendidos = self::articulos_vendidos($owner_id, $desde, $hasta, $proveedor_id);

        if (!count($vendidos)) {

            return RespuestaDeCargaIa::error('No hubo ventas entre el ' . $desde . ' y el ' . $hasta . ($proveedor_id ? ' de ese proveedor' : '') . ': no armé ningún pedido. Decíselo a la persona.');
        }

        // Agrupa por proveedor y calcula las cantidades a pedir.
        $grupos = self::agrupar($vendidos, $cantidad_pedida);

        // Los totales son de TODOS los grupos, no sólo de la página.
        $totales = [
            'proveedores_en_total' => count($grupos),
            'articulos'            => 0,
            'unidades_vendidas'    => 0.0,
            'unidades_a_pedir'     => 0.0,
        ];

        foreach ($grupos as $grupo) {

            $totales['articulos']         += count($grupo['filas']);
            $totales['unidades_vendidas'] += $grupo['unidades_vendidas'];
            $totales['unidades_a_pedir']  += $grupo['unidades_a_pedir'];
        }

        $totales['unidades_vendidas'] = round($totales['unidades_vendidas'], 2);
        $totales['unidades_a_pedir']  = round($totales['unidades_a_pedir'], 2);

        // La página pedida.
        $de_la_pagina = array_slice($grupos, ($pagina - 1) * self::MAX_PROVEEDORES_POR_PAGINA, self::MAX_PROVEEDORES_POR_PAGINA);

        if (!count($de_la_pagina)) {

            return RespuestaDeCargaIa::error('No hay una página ' . $pagina . ': en total son ' . count($grupos) . ' proveedores (de a ' . self::MAX_PROVEEDORES_POR_PAGINA . ' por vez).');
        }

        $proveedores = [];
        $vence       = null;

        foreach ($de_la_pagina as $grupo) {

            $nombre_del_archivo = 'pedido-' . $grupo['proveedor'] . '-' . $desde . '-al-' . $hasta;

            $tabla = [
                'titulo'   => 'Pedido a ' . $grupo['proveedor'],
                'columnas' => [
                    ['clave' => 'articulo', 'etiqueta' => 'Artículo', 'formato' => 'texto'],
                    ['clave' => 'codigo', 'etiqueta' => 'Código de barras', 'formato' => 'texto'],
                    ['clave' => 'codigo_de_proveedor', 'etiqueta' => 'Código de proveedor', 'formato' => 'texto'],
                    ['clave' => 'vendido', 'etiqueta' => 'Vendido en el período', 'formato' => 'numero'],
                    ['clave' => 'stock', 'etiqueta' => 'Stock actual', 'formato' => 'numero'],
                    ['clave' => 'stock_minimo', 'etiqueta' => 'Stock mínimo', 'formato' => 'numero'],
                    ['clave' => 'a_pedir', 'etiqueta' => 'A pedir', 'formato' => 'numero'],
                ],
                'filas'    => $grupo['filas'],
            ];

            $respuesta = ArchivosDelAgenteIaHelper::guardar_tabla_en_excel(
                $owner_id,
                $conversation instanceof AiConversation ? $conversation : null,
                $assistant_message instanceof AiMessage ? $assistant_message : null,
                $tabla,
                $nombre_del_archivo
            );

            // Si un archivo falla se devuelve esa negativa tal cual (los ya armados vencen solos).
            if (empty($respuesta['ok'])) {

                return $respuesta;
            }

            $vence = $respuesta['vence'];

            $proveedores[] = [
                'proveedor'         => $grupo['proveedor'],
                'articulos'         => count($grupo['filas']),
                'unidades_vendidas' => round($grupo['unidades_vendidas'], 2),
                'unidades_a_pedir'  => round($grupo['unidades_a_pedir'], 2),
                'link'              => $respuesta['link'],
                'nombre_archivo'    => $respuesta['nombre_archivo'],
            ];
        }

        $hay_mas = ($pagina * self::MAX_PROVEEDORES_POR_PAGINA) < count($grupos);

        return [
            'ok'          => true,
            'desde'       => $desde,
            'hasta'       => $hasta,
            'cantidad'    => $cantidad_pedida === self::CANTIDAD_VENDIDA_MENOS_STOCK
                ? 'lo vendido menos el stock actual (si el stock cubre lo vendido, 0)'
                : 'lo vendido en el período',
            'proveedores' => $proveedores,
            'totales'     => $totales,
            'pagina'      => $pagina,
            'hay_mas'     => $hay_mas,
            'vence'       => $vence,
            'nota'        => 'Hay un Excel por proveedor: pasá cada link TAL CUAL con el nombre de su proveedor, uno por renglón. No repitas los '
                . 'artículos en el texto. La cantidad a pedir es la vendida (o la vendida menos el stock, si así se pidió). Si aparece "'
                . self::SIN_PROVEEDOR . '", decí que esos artículos no tienen proveedor en la ficha. Si hay_mas, ofrecé la página siguiente.',
        ];
    }

    /**
     * Las unidades vendidas por artículo en el período, con el proveedor de la ficha.
     *
     * El criterio de lo vendido es EL MISMO que el de `ConsultasSistemaIaHelper::mas_vendidos()` (el ranking): renglones de venta de
     * artículos del dueño, venta no borrada, sin consolidaciones de facturación, rango semiabierto de días sobre
     * `article_purchases.created_at`. Si cambia allá, cambia acá (el test CA5 los ata).
     *
     * @param  int  $owner_id
     * @param  string  $desde  AAAA-MM-DD.
     * @param  string  $hasta  AAAA-MM-DD (inclusive).
     * @param  int|null  $proveedor_id  Sólo los artículos de ese proveedor, o null para todos.
     * @return array<int, object>  Una fila por artículo: id, name, bar_code, provider_code, stock, stock_min, vendida, proveedor_id, proveedor_nombre.
     */
    protected static function articulos_vendidos($owner_id, $desde, $hasta, $proveedor_id): array
    {
        $consulta = DB::table('article_purchases')
            ->join('articles', 'article_purchases.article_id', '=', 'articles.id')
            ->join('sales', 'article_purchases.sale_id', '=', 'sales.id')
            // El proveedor de la ficha, sólo si es del dueño y no está borrado (si no, el artículo va a «Sin proveedor»).
            ->leftJoin('providers', function ($union) use ($owner_id) {
                $union->on('providers.id', '=', 'articles.provider_id')
                    ->where('providers.user_id', '=', $owner_id)
                    ->whereNull('providers.deleted_at');
            })
            ->where('articles.user_id', $owner_id)
            ->whereNull('sales.deleted_at')
            ->where(function ($donde) {
                $donde->whereNull('sales.is_consolidacion_facturacion')
                    ->orWhere('sales.is_consolidacion_facturacion', 0);
            })
            ->where('article_purchases.created_at', '>=', $desde . ' 00:00:00')
            ->where('article_purchases.created_at', '<', date('Y-m-d', strtotime($hasta . ' +1 day')) . ' 00:00:00');

        if (!is_null($proveedor_id)) {

            $consulta->where('articles.provider_id', $proveedor_id);
        }

        return $consulta
            ->groupBy('articles.id', 'articles.name', 'articles.bar_code', 'articles.provider_code', 'articles.stock', 'articles.stock_min', 'providers.id', 'providers.name')
            ->havingRaw('SUM(article_purchases.amount) > 0')
            ->get([
                'articles.id',
                'articles.name',
                'articles.bar_code',
                'articles.provider_code',
                'articles.stock',
                'articles.stock_min',
                'providers.id as proveedor_id',
                'providers.name as proveedor_nombre',
                DB::raw('SUM(article_purchases.amount) as vendida'),
            ])
            ->all();
    }

    /**
     * Agrupa los artículos por proveedor y arma las filas del archivo de cada uno.
     *
     * Orden: los proveedores por unidades vendidas (de más a menos, desempate por nombre) y «Sin proveedor» siempre al final; dentro de
     * cada uno, los artículos por nombre.
     *
     * @param  array<int, object>  $vendidos  Lo que devuelve articulos_vendidos().
     * @param  string  $cantidad_pedida  CANTIDAD_VENDIDA o CANTIDAD_VENDIDA_MENOS_STOCK.
     * @return array<int, array<string, mixed>>  Cada grupo: id (0 = sin proveedor), proveedor, filas, unidades_vendidas, unidades_a_pedir.
     */
    protected static function agrupar(array $vendidos, $cantidad_pedida): array
    {
        // Se agrupa por el ID del proveedor (dos proveedores distintos pueden llamarse igual); 0 = sin proveedor vivo en la ficha.
        $por_proveedor = [];

        // Cuántos proveedores distintos usan cada nombre, para diferenciar los repetidos.
        $nombres_usados = [];

        foreach ($vendidos as $articulo) {

            $id_del_proveedor = (is_null($articulo->proveedor_id) || (int) $articulo->proveedor_id <= 0) ? 0 : (int) $articulo->proveedor_id;

            if (!isset($por_proveedor[$id_del_proveedor])) {

                $nombre_del_proveedor = ($id_del_proveedor === 0 || trim((string) $articulo->proveedor_nombre) === '')
                    ? self::SIN_PROVEEDOR
                    : trim((string) $articulo->proveedor_nombre);

                $por_proveedor[$id_del_proveedor] = ['id' => $id_del_proveedor, 'proveedor' => $nombre_del_proveedor, 'articulos' => []];

                $clave_del_nombre = mb_strtolower($nombre_del_proveedor);

                $nombres_usados[$clave_del_nombre] = isset($nombres_usados[$clave_del_nombre]) ? $nombres_usados[$clave_del_nombre] + 1 : 1;
            }

            $por_proveedor[$id_del_proveedor]['articulos'][] = $articulo;
        }

        // Los que comparten nombre con otro proveedor llevan su número al final (título, archivo y respuesta), así no se confunden.
        foreach ($por_proveedor as $id_del_proveedor => $datos) {

            if ($id_del_proveedor !== 0 && $nombres_usados[mb_strtolower($datos['proveedor'])] > 1) {

                $por_proveedor[$id_del_proveedor]['proveedor'] = $datos['proveedor'] . ' (n.º ' . $id_del_proveedor . ')';
            }
        }

        $grupos = [];

        foreach ($por_proveedor as $datos) {

            $articulos = $datos['articulos'];

            // Los artículos del proveedor, por nombre.
            usort($articulos, function ($a, $b) {
                return strcmp(mb_strtolower((string) $a->name), mb_strtolower((string) $b->name));
            });

            $filas             = [];
            $unidades_vendidas = 0.0;
            $unidades_a_pedir  = 0.0;

            foreach ($articulos as $articulo) {

                $vendida = round((float) $articulo->vendida, 2);

                // Stock vacío = 0 para el cálculo (un stock negativo suma: hay que reponer esa deuda).
                $stock_para_calcular = is_null($articulo->stock) ? 0.0 : (float) $articulo->stock;

                $a_pedir = $cantidad_pedida === self::CANTIDAD_VENDIDA_MENOS_STOCK
                    ? round(max(0.0, $vendida - $stock_para_calcular), 2)
                    : $vendida;

                $unidades_vendidas += $vendida;
                $unidades_a_pedir  += $a_pedir;

                $filas[] = [
                    'articulo'            => (string) $articulo->name,
                    'codigo'              => is_null($articulo->bar_code) ? '' : (string) $articulo->bar_code,
                    'codigo_de_proveedor' => is_null($articulo->provider_code) ? '' : (string) $articulo->provider_code,
                    'vendido'             => $vendida,
                    // El stock vacío va vacío; el mínimo vacío o en 0 también.
                    'stock'               => is_null($articulo->stock) ? null : round((float) $articulo->stock, 2),
                    'stock_minimo'        => (is_null($articulo->stock_min) || (float) $articulo->stock_min == 0.0) ? null : round((float) $articulo->stock_min, 2),
                    'a_pedir'             => $a_pedir,
                ];
            }

            $grupos[] = [
                'id'                => $datos['id'],
                'proveedor'         => $datos['proveedor'],
                'filas'             => $filas,
                'unidades_vendidas' => $unidades_vendidas,
                'unidades_a_pedir'  => $unidades_a_pedir,
            ];
        }

        // Más vendido primero; «Sin proveedor» siempre último.
        usort($grupos, function ($a, $b) {

            $a_sin = $a['id'] === 0;
            $b_sin = $b['id'] === 0;

            if ($a_sin !== $b_sin) {

                return $a_sin ? 1 : -1;
            }

            if ($a['unidades_vendidas'] != $b['unidades_vendidas']) {

                return $a['unidades_vendidas'] < $b['unidades_vendidas'] ? 1 : -1;
            }

            $por_nombre = strcmp(mb_strtolower($a['proveedor']), mb_strtolower($b['proveedor']));

            return $por_nombre !== 0 ? $por_nombre : ($a['id'] < $b['id'] ? -1 : 1);
        });

        return $grupos;
    }

    /**
     * Lee una fecha AAAA-MM-DD del input.
     *
     * @param  array  $input
     * @param  string  $clave
     * @return string|null  La fecha, o null si no vino o no es válida.
     */
    protected static function fecha_pedida(array $input, $clave)
    {
        $texto = isset($input[$clave]) ? trim((string) $input[$clave]) : '';

        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $texto, $partes)) {

            return null;
        }

        return checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1]) ? $texto : null;
    }
}
