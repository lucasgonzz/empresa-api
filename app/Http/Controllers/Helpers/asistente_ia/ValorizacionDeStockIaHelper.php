<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Models\Article;
use App\Models\AiConversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «¿CUÁNTA PLATA HAY EN EL DEPÓSITO?» Y «PASAME LOS ARTÍCULOS EN UN EXCEL» — LAS CUENTAS LAS HACE EL
 * SERVIDOR (misión asistente-mejoras-4-dias, 16/11/2026, P5: V9 y V16 del análisis de los 4 días).
 *
 * 🔴 LOS CASOS REALES.
 *  - V9 (Pesca, conv 20 y 22): «cuánta plata hay de venta con todo el stock del depósito» y después
 *    «Si por favor» al Excel. El agente dijo «Genero el Excel con las 948 filas» y no llegó nada:
 *    exportar_excel exige que el MODELO escriba cada fila en la llamada, y con 948 filas se le acaba la
 *    respuesta. Tampoco había con qué sumar stock × precio: lo hacía de cabeza, sobre páginas.
 *  - V16 (Pesca, conv 18): «¿te fijás si todos los precios de Albatros están bien?». Revisó por páginas
 *    de 100 y cambió las cifras entre una respuesta y la otra (Okinawa 210: 50.638 y después 29.109).
 *
 * Desde esta misión hay dos herramientas de LECTURA, en los tres canales:
 *  - `valorizar_stock` (valorizar()): stock × costo y stock × precio en UNA consulta agregada (SUM en
 *    SQL, nunca artículo por artículo), en total y, si se pide, por rubro, proveedor o depósito. Con los
 *    mismos filtros que contar_articulos_por_filtro y con la auditoría de precios (cuántos con stock no
 *    tienen precio, no tienen costo o se venden a precio menor o igual al costo).
 *  - `exportar_articulos_excel` (exportar_excel()): el .xlsx lo arma el servidor desde un filtro. El
 *    modelo manda filtros y columnas; las filas las lee el servidor, por lotes (chunkById), y el archivo
 *    sale por el mismo canal de siempre (ArchivosDelAgenteIaHelper: disco privado, link con token, 7 días).
 *
 * LAS CUENTAS, igual que el informe de Inventario (InventoryPerformanceHelper::procesar_articulos()):
 *  - Solo los artículos ACTIVOS con stock MAYOR A CERO suman al valor (un stock negativo no es plata:
 *    se cuenta aparte, en `con_stock_negativo`).
 *  - El costo es el normalizado del Inventario (InventoryPerformanceHelper::costo_unitario_normalizado():
 *    × presentación y ÷ unidades individuales) y, si está en dólares, pasado a pesos con el dólar del
 *    proveedor o el de la cuenta (mismo criterio que RecolectorStock del Mostrador). Un artículo sin
 *    costo NO suma 0 a escondidas: queda afuera del valor a costo y se cuenta en `con_stock_sin_costo`.
 *  - El precio es el de HOY con el resolvedor único (ArticlePricesHelper::resolver_precio_de_venta()):
 *    sin listas, `final_price`; con listas, el de la lista de position más alta (desempate por id) y, si
 *    ese pivote no tiene precio, `final_price`. Acá va como subconsulta correlacionada, la misma cascada.
 *  - Con depósito, el stock es el de ese depósito (address_article.amount), no el total.
 *
 * 🔴 EL COSTO ES DEL QUE LO PUEDE VER. En la pantalla un empleado ve costos solo con el permiso
 * `article.cost` (o siendo administrador). Si quien pregunta no lo tiene, la respuesta no trae nada del
 * costo (ni el valor a costo, ni la columna en el Excel) y lo dice. Lo ven el dueño y el administrador
 * (también por su WhatsApp y por el MCP, que guardan la persona); sin persona comprobada, nadie.
 *
 * Es SOLO LECTURA: no toca ningún dato del negocio. Corre sin Auth (el dueño viene explícito).
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 */
class ValorizacionDeStockIaHelper
{
    /** Las agrupaciones de valorizar_stock. */
    const AGRUPACIONES = ['ninguna', 'rubro', 'proveedor', 'deposito'];

    /** Cuántos grupos viajan en la respuesta (los de más valor primero; el total es de todos). */
    const TOPE_GRUPOS = 40;

    /** Techo de filas del Excel armado por el servidor. Más que esto, se pide filtrar (nunca se corta callado). */
    const MAX_FILAS_DEL_EXCEL = 15000;

    /**
     * Techo de artículos que el Excel reparte en VARIAS partes (misión asistente-diario-20261215, U3). Pasado el techo de un archivo
     * (MAX_FILAS_DEL_EXCEL) y hasta éste, el servidor arma varios archivos; pasado éste, se ofrece `formato: "sistema"` o filtrar.
     */
    const MAX_ARTICULOS_EN_PARTES = 60000;

    /** Filas que como mucho tiene cada parte cuando el Excel sale en varios archivos (partes parejas: 15.043 son 7.522 + 7.521). */
    const FILAS_POR_PARTE = 10000;

    /** De a cuántos artículos se leen las filas del Excel. */
    const LOTE = 1000;

    /** El permiso de la pantalla para ver costos (PermissionsTableSeeder: «Ver costos de los articulos»). */
    const PERMISO_COSTO = 'article.cost';

    /** Los recortes de la auditoría de precios (V16) que también sirven de filtro del Excel. */
    const SOLO = ['con_stock', 'sin_stock', 'stock_negativo', 'sin_precio', 'sin_costo', 'precio_menor_o_igual_al_costo', 'precio_menor_al_costo', 'precio_igual_al_costo'];

    /**
     * Cuánto pueden diferir el precio y el costo (en pesos) para decir que el precio está «igual al costo».
     * Cubre los redondeos de centavos y a entero (un costo de 1000 vendido a 999,50 o a 1000,40 es «igual»).
     * «Por debajo del costo» es que el precio sea al menos esto MENOR que el costo. Misión
     * asistente-diario-20261207 (H2): el asistente contestó «por debajo» con el recorte «menor o igual», que
     * mezcla los dos casos, y después no tenía con qué separarlos.
     */
    const TOLERANCIA_IGUAL_AL_COSTO = 1.0;

    /**
     * Las columnas que se pueden pedir en el Excel: clave → [etiqueta, formato, de_costo].
     *
     * @var array<string, array{0: string, 1: string, 2: bool}>
     */
    const COLUMNAS_EXCEL = [
        'nombre'              => ['Artículo', 'texto', false],
        'codigo'              => ['Código de barras', 'texto', false],
        'codigo_de_proveedor' => ['Código de proveedor', 'texto', false],
        'rubro'               => ['Rubro', 'texto', false],
        'proveedor'           => ['Proveedor', 'texto', false],
        'marca'               => ['Marca', 'texto', false],
        'stock'               => ['Stock', 'numero', false],
        'costo'               => ['Costo (en pesos)', 'moneda', true],
        'precio'              => ['Precio', 'moneda', false],
        'valor_a_costo'       => ['Valor a costo', 'moneda', true],
        'valor_a_precio'      => ['Valor a precio', 'moneda', false],
        'en_tienda'           => ['En tienda', 'texto', false],
        /*
         * Misión asistente-diario-20261117 (parte B, M1). Truvari (conv. 36) pidió «costo, precio de venta y
         * qué margen de ganancia tiene cada artículo» y el Excel salió sin margen: no había columna. Las dos
         * son DE COSTO (sin el permiso `article.cost` no salen) y se calculan en columnas_de_margen().
         */
        'margen'              => ['Margen % sobre costo', 'porcentaje', true],
        'ganancia_por_unidad' => ['Ganancia por unidad', 'moneda', true],
        /*
         * Misión asistente-diario-20261119 (rama A, M2), AL FINAL para no mover las de antes. Ferre Total
         * (18/11, conv. 72, msgs 693-699) pidió el Excel de 145 artículos «y agregá categoría y subcategoría y
         * margen de ganancia»: este exportador no tenía subrubro, el asistente armó el archivo a mano con
         * exportar_excel leyendo `price` (el precio MANUAL, vacío en los 145: el de venta es `final_price`) y
         * el Excel salió con el precio en 0. Con estas dos ya no hace falta armarlo a mano:
         *  - `subrubro`: la subcategoría (sub_categories.name); `rubro` es la categoría.
         *  - `margen_cargado`: el % de ganancia CARGADO en el artículo (articles.percentage_gain), el número
         *    que el dueño ve en la ficha y llama «margen de ganancia». De costo, como las otras de margen.
         */
        'subrubro'            => ['Subrubro', 'texto', false],
        'margen_cargado'      => ['Margen de ganancia cargado %', 'porcentaje', true],
        /*
         * Misión asistente-diario-20261207 (U7, H13): el precio MANUAL del artículo (articles.price), vacío si no tiene (null o 0).
         * Pesca contó 570, 569 y 567 artículos con precio manual según qué herramienta usó el asistente: el Excel no tenía esta
         * columna y consultar_datos cuenta `price = 0` como cargado. No es de costo: es un precio de venta.
         */
        'precio_manual'       => ['Precio manual', 'moneda', false],
    ];

    /**
     * Las columnas si el modelo no pide otras. El margen y la ganancia van AL FINAL (M1, 17/11/2026) para
     * no correr de lugar las columnas que ya conocían quienes usaban este Excel.
     */
    const COLUMNAS_POR_DEFECTO = ['nombre', 'codigo', 'rubro', 'proveedor', 'stock', 'costo', 'precio', 'valor_a_costo', 'valor_a_precio', 'margen', 'ganancia_por_unidad'];

    /** Las columnas que necesitan el precio NETO de cada artículo (ver columnas_de_margen()). */
    const COLUMNAS_DE_MARGEN = ['margen', 'ganancia_por_unidad'];

    /**
     * Herramienta valorizar_stock.
     *
     * @param  int  $owner_id  Dueño. Nunca Auth.
     * @param  AiConversation|null  $conversation  Para saber QUIÉN pregunta (el costo).
     * @param  array  $input  filtros, deposito, agrupar_por.
     * @return array<string, mixed>
     */
    public static function valorizar($owner_id, $conversation, array $input): array
    {
        $preparado = self::preparar((int) $owner_id, $conversation, $input);

        if (isset($preparado['ok']) && $preparado['ok'] === false) {

            return $preparado;
        }

        $agrupar = isset($input['agrupar_por']) ? (string) $input['agrupar_por'] : 'ninguna';

        if (!in_array($agrupar, self::AGRUPACIONES, true)) {

            return RespuestaDeCargaIa::error('agrupar_por tiene que ser ' . implode(', ', self::AGRUPACIONES) . '.');
        }

        if ($agrupar === 'deposito' && $preparado['solo_su_sucursal']) {

            return RespuestaDeCargaIa::error('Quien pregunta solo puede ver el stock de su sucursal (' . $preparado['deposito']['nombre'] . '): no hay otros depósitos para comparar. Volvé a llamar sin agrupar por depósito.');
        }

        if ($agrupar === 'deposito' && !is_null($preparado['deposito'])) {

            return RespuestaDeCargaIa::error('Con un depósito elegido no hay nada que agrupar por depósito: sacá deposito o agrupá por rubro o proveedor.');
        }

        $ver_costo = $preparado['ver_costo'];

        $totales = self::agregado($preparado, null);

        $respuesta = [
            'ok'                  => true,
            'filtros_legibles'    => $preparado['legibles'],
            'deposito'            => is_null($preparado['deposito']) ? 'todos (stock total del artículo)' : $preparado['deposito']['nombre'],
            'articulos_con_stock' => (int) $totales->con_stock,
            'unidades_en_stock'   => round((float) $totales->unidades, 2),
            'valor_a_precio'      => round((float) $totales->valor_a_precio, 2),
            'con_stock_sin_precio' => (int) $totales->sin_precio,
        ];

        if ($ver_costo) {

            $respuesta['valor_a_costo'] = round((float) $totales->valor_a_costo, 2);
            $respuesta['con_stock_sin_costo'] = (int) $totales->sin_costo;
            $respuesta['con_stock_y_precio_menor_o_igual_al_costo'] = (int) $totales->precio_bajo;
            $respuesta['con_stock_y_precio_menor_al_costo'] = (int) $totales->precio_menor;
            $respuesta['con_stock_y_precio_igual_al_costo'] = (int) $totales->precio_igual;
            $respuesta['ganancia_potencial'] = round((float) $totales->valor_a_precio_con_costo - (float) $totales->valor_a_costo, 2);
        }

        $hallazgo_de_margen = false;

        if ($ver_costo) {

            $hallazgo_de_margen = self::agregar_hallazgo_de_margen_cero($respuesta, $totales);
        }

        $respuesta['con_stock_negativo'] = (int) $totales->negativos;

        // Misión asistente-diario-20261209 (J1): «sin stock» con UNA sola definición (la del Excel) y su desglose.
        $respuesta['sin_stock'] = self::desglose_sin_stock($preparado);

        if ($agrupar !== 'ninguna') {

            $grupos = self::grupos($preparado, $agrupar);

            $respuesta['agrupado_por'] = $agrupar;
            $respuesta['grupos_encontrados'] = count($grupos);
            $respuesta['grupos'] = array_slice($grupos, 0, self::TOPE_GRUPOS);
        }

        $promos = self::promociones($preparado);

        if (!is_null($promos)) {

            $respuesta['promociones_de_vinoteca'] = $promos;
        }

        // J2b: con listas de precio, el valor (y la ganancia) de cada una, no sólo el de la lista principal.
        $por_lista = $preparado['con_listas'] ? self::valor_por_lista($preparado, $ver_costo, (float) $totales->valor_a_costo) : [];

        if (count($por_lista)) {

            $respuesta['por_lista'] = $por_lista;
        }

        /*
         * Misión asistente-diario-20261220 (Y4): los contadores de ejes distintos (con stock, con precio, con costo) viajan CERRADOS y con el total
         * del catálogo, y el servidor arma la oración (`cuadre`): el modelo la dice tal cual y no suma contadores de ejes distintos.
         */
        $respuesta = array_merge($respuesta, self::contadores_que_cierran($preparado, $totales, $ver_costo, isset($input['filtros']) && is_array($input['filtros']) && count($input['filtros']) > 0));

        $respuesta['nota'] = self::nota_de_valorizar($ver_costo, $agrupar, !is_null($promos), $hallazgo_de_margen, count($por_lista) > 0);

        return $respuesta;
    }

    /** Los recortes de consultar_faltantes: sin stock, bajo el mínimo, o las dos cosas juntas (el default). */
    const SOLO_FALTANTES = ['faltantes', 'sin_stock', 'bajo_minimo'];

    /** Cuántas filas devuelve consultar_faltantes si no se pide otra cantidad. */
    const LIMITE_FALTANTES = 50;

    /** Tope de filas de consultar_faltantes (el total y la cantidad encontrada son siempre de todas). */
    const MAX_LIMITE_FALTANTES = 200;

    /** Cuántas filas trae consultar_faltantes sin proveedor ni depósito (el resumen general) si no se pide otra cantidad (L3). */
    const LIMITE_DEL_RESUMEN_GENERAL = 10;

    /** Cuántos proveedores lista el resumen general de consultar_faltantes como mucho (L3). */
    const MAX_PROVEEDORES_DEL_RESUMEN = 15;

    /**
     * Herramienta consultar_faltantes (misión asistente-diario-20261204, U1, problema E1).
     *
     * 🔴 EL CASO REAL (San Cayetano, conversación 11): «qué me falta de Lekons en la sucursal Pje. Carmen Frías».
     * No había una consulta de «qué falta de un proveedor en un depósito»: el modelo sumaba a mano sobre
     * páginas de otras herramientas y dio un total («23.356») que ningún dato respaldaba. Acá la lista y el
     * total los calcula el servidor, en una consulta, sobre TODOS los artículos que cumplen.
     *
     * Qué es «lo que falta» (`solo`):
     *  - `sin_stock`: stock vacío o en cero (sin fila en el depósito = sin stock en ese depósito).
     *  - `bajo_minimo`: hay un mínimo mayor a cero y el stock está por debajo. El mínimo es el del DEPÓSITO
     *    (`address_article.stock_min`) cuando se pregunta por un depósito, y el del artículo (`articles.stock_min`)
     *    cuando no: el mínimo global es del total, no de un local, así que con depósito no se usa.
     *  - `faltantes` (default): las dos cosas juntas.
     * `faltan` de cada fila es mínimo − stock (null si no hay mínimo con qué comparar) y `total_faltante` es la suma
     * de todos los `faltan`, también de los que no entran en el límite de filas.
     *
     * Sin costos ni precios: no necesita el gate del permiso de costo. Es SOLO LECTURA.
     *
     * @param  int  $owner_id  Dueño. Nunca Auth.
     * @param  AiConversation|null  $conversation  Para saber QUIÉN pregunta (el empleado de una sola sucursal).
     * @param  array  $input  proveedor, deposito, solo, limite.
     * @return array<string, mixed>
     */
    public static function faltantes($owner_id, $conversation, array $input): array
    {
        $proveedor = isset($input['proveedor']) ? trim((string) $input['proveedor']) : '';
        $deposito  = isset($input['deposito']) ? trim((string) $input['deposito']) : '';

        /*
         * L3 (asistente-diario-20261211, San Blas, conversación 140): «faltantes» / «artículos en falta» sin proveedor ni depósito ya NO es un
         * error. Antes se le exigía al dueño un filtro; ahora se da el RESUMEN GENERAL (cuántos faltan en total, los principales y cuántos por
         * proveedor) y se ofrece filtrar. Sacar la guarda no abre nada: el empleado de una sola sucursal sigue forzado a su depósito en preparar().
         */
        $es_el_resumen_general = $proveedor === '' && ($deposito === '' || mb_strtolower($deposito) === 'todos');

        $solo = isset($input['solo']) && trim((string) $input['solo']) !== '' ? (string) $input['solo'] : 'faltantes';

        if (!in_array($solo, self::SOLO_FALTANTES, true)) {

            return RespuestaDeCargaIa::error('solo tiene que ser ' . implode(', ', self::SOLO_FALTANTES) . '.');
        }

        // El resumen general trae pocos renglones (los principales) si no se pidió otra cantidad.
        $limite_por_defecto = $es_el_resumen_general ? self::LIMITE_DEL_RESUMEN_GENERAL : self::LIMITE_FALTANTES;

        $limite = isset($input['limite']) ? (int) $input['limite'] : $limite_por_defecto;
        $limite = max(1, min(self::MAX_LIMITE_FALTANTES, $limite > 0 ? $limite : $limite_por_defecto));

        // El proveedor entra como el mismo filtro de valorizar_stock (por nombre, sin adivinar si hay varios).
        $para_preparar = ['deposito' => $deposito];

        if ($proveedor !== '') {

            $para_preparar['filtros'] = [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => $proveedor]];
        }

        $preparado = self::preparar((int) $owner_id, $conversation, $para_preparar);

        if (isset($preparado['ok']) && $preparado['ok'] === false) {

            return $preparado;
        }

        // Stock y mínimo de lo que se mira: los del depósito elegido, o los del artículo.
        $stock  = 'COALESCE(' . self::expresion_stock($preparado) . ', 0)';
        $minimo = is_null($preparado['deposito']) ? 'articles.stock_min' : 'stock_del_deposito.stock_min';

        $sin_stock   = '(' . $stock . ' <= 0)';
        $bajo_minimo = '(' . $minimo . ' > 0 AND ' . $stock . ' < ' . $minimo . ')';
        $faltan      = '(CASE WHEN ' . $bajo_minimo . ' THEN ' . $minimo . ' - ' . $stock . ' ELSE 0 END)';

        $condiciones = [
            'sin_stock'   => $sin_stock,
            'bajo_minimo' => $bajo_minimo,
            'faltantes'   => '(' . $sin_stock . ' OR ' . $bajo_minimo . ')',
        ];

        // La base con los filtros del proveedor y el join del stock del depósito, sin ningún recorte de `solo`.
        $consulta = self::con_el_stock(clone $preparado['base_filtrada'], $preparado)
            ->whereRaw($condiciones[$solo]);

        $totales = (clone $consulta)->selectRaw('COUNT(*) as articulos, COALESCE(SUM(' . $faltan . '), 0) as total_faltante')->first();

        // U4 (misión asistente-diario-20261205, F3): cuántos artículos cumplen el filtro (proveedor y/o depósito) SIN el
        // recorte de `solo`: es «de cuántos artículos sale» el faltante, y la cifra con la que el modelo dice «tenés N
        // artículos de este proveedor» (antes la armaba con números de otras consultas y no conciliaban).
        $considerados = (int) self::con_el_stock(clone $preparado['base_filtrada'], $preparado)->count();

        /*
         * A10 (asistente-diario-20261217, W24): sobre TODOS los considerados (no sólo los de la lista ni los del recorte
         * `solo`), cuántos tienen un mínimo cargado, cuántos están por debajo de él y cuántos no tienen stock. «Sin stock»
         * no es «bajo el mínimo»: un artículo en cero sin mínimo cargado no está por debajo de nada.
         */
        $de_los_minimos = self::con_el_stock(clone $preparado['base_filtrada'], $preparado)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN ' . $minimo . ' > 0 THEN 1 ELSE 0 END), 0) as con_minimo_cargado,'
                . ' COALESCE(SUM(CASE WHEN ' . $bajo_minimo . ' THEN 1 ELSE 0 END), 0) as bajo_el_minimo,'
                . ' COALESCE(SUM(CASE WHEN ' . $sin_stock . ' THEN 1 ELSE 0 END), 0) as sin_stock'
            )
            ->first();

        $filas_crudas = (clone $consulta)
            ->selectRaw(
                'articles.id as id, articles.name as nombre, articles.bar_code as codigo, providers.name as proveedor,'
                . ' ' . $stock . ' as stock, ' . $minimo . ' as stock_minimo'
            )
            ->orderByRaw($faltan . ' DESC')
            ->orderBy('articles.name')
            ->limit($limite)
            ->get();

        $filas = [];

        foreach ($filas_crudas as $fila) {

            // Sin mínimo con qué comparar no hay «cuánto falta»: null, no 0 (no es lo mismo que «no falta nada»).
            $con_minimo = !is_null($fila->stock_minimo) && (float) $fila->stock_minimo > 0;

            $filas[] = [
                'articulo_id'  => (int) $fila->id,
                'articulo'     => (string) $fila->nombre,
                'codigo'       => is_null($fila->codigo) ? '' : (string) $fila->codigo,
                'proveedor'    => is_null($fila->proveedor) ? '' : (string) $fila->proveedor,
                'stock'        => round((float) $fila->stock, 2),
                'stock_minimo' => $con_minimo ? round((float) $fila->stock_minimo, 2) : null,
                'faltan'       => $con_minimo ? max(0, round((float) $fila->stock_minimo - (float) $fila->stock, 2)) : null,
            ];
        }

        $encontrados = (int) $totales->articulos;

        $respuesta = [
            'ok'               => true,
            'deposito'         => is_null($preparado['deposito']) ? 'todos (stock total del artículo)' : $preparado['deposito']['nombre'],
            'filtros_legibles' => $preparado['legibles'],
            'recorte'          => $solo,
            'articulos'        => $encontrados,
            'articulos_considerados' => $considerados,
            'total_faltante'   => round((float) $totales->total_faltante, 2),
            'hay_mas'          => $encontrados > count($filas),
            'faltantes'        => $filas,
            'nota'             => 'articulos y total_faltante son de TODOS los que cumplen, no solo de las filas que vienen. faltan es mínimo menos stock; es null cuando el artículo no tiene mínimo cargado'
                . (is_null($preparado['deposito']) ? ' (sin depósito se usa el mínimo del artículo)' : ' en ese depósito (el mínimo global del artículo no se usa para un depósito)')
                . '. Contestá con estos números, sin sumar ni recalcular. Decí siempre el alcance (deposito) y de cuántos artículos sale (articulos_considerados): la cantidad de artículos del proveedor es articulos_considerados, no la saques de otra consulta.'
                . ' Si preguntan por los mínimos, decí primero cuántos de los considerados tienen mínimo cargado (con_minimo_cargado) y cuáles están por debajo (bajo_el_minimo); sin stock no es bajo el mínimo (sin_stock se cuenta aparte).',
            // A10: los tres sobre todos los considerados.
            'con_minimo_cargado' => (int) $de_los_minimos->con_minimo_cargado,
            'bajo_el_minimo'     => (int) $de_los_minimos->bajo_el_minimo,
            'sin_stock'          => (int) $de_los_minimos->sin_stock,
        ];

        // L3: el resumen general suma cuántos artículos faltan por proveedor y dice qué hacer con él.
        if ($es_el_resumen_general) {

            $por_proveedor = [];

            $agrupado = (clone $consulta)
                ->selectRaw("COALESCE(providers.name, 'Sin proveedor') as proveedor, COUNT(*) as articulos, COALESCE(SUM(" . $faltan . "), 0) as faltan")
                ->groupBy(DB::raw("COALESCE(providers.name, 'Sin proveedor')"))
                ->orderByRaw('COUNT(*) DESC')
                ->orderByRaw("COALESCE(providers.name, 'Sin proveedor')")
                ->limit(self::MAX_PROVEEDORES_DEL_RESUMEN)
                ->get();

            foreach ($agrupado as $fila) {

                $por_proveedor[] = [
                    'proveedor' => (string) $fila->proveedor,
                    'articulos' => (int) $fila->articulos,
                    'faltan'    => round((float) $fila->faltan, 2),
                ];
            }

            $respuesta['por_proveedor'] = $por_proveedor;
            $respuesta['nota'] = 'Es el resumen general (sin proveedor ni depósito): decí cuántos artículos faltan en total (articulos), los principales (faltantes) y cuántos por proveedor (por_proveedor), '
                . 'y ofrecé filtrar por un proveedor o un depósito. No pidas el filtro antes de contestar. ' . $respuesta['nota'];
        }

        return $respuesta;
    }

    /**
     * El techo de filas de UN solo archivo. Con `static::` para poder bajarlo en un test sin sembrar miles de artículos.
     *
     * @return int
     */
    protected static function max_filas_de_un_archivo()
    {
        return self::MAX_FILAS_DEL_EXCEL;
    }

    /**
     * El techo de artículos que se reparten en varios archivos.
     *
     * @return int
     */
    protected static function max_articulos_en_partes()
    {
        return self::MAX_ARTICULOS_EN_PARTES;
    }

    /**
     * Cuántas filas como mucho tiene cada parte.
     *
     * @return int
     */
    protected static function filas_por_parte()
    {
        return self::FILAS_POR_PARTE;
    }

    /**
     * El memory_limit vigente en bytes (-1 = sin límite) después de intentar subir el piso a 512M con el mecanismo que ya usan los jobs de exportación
     * (`InstrumentaMemoria`: best effort, nunca lo baja). El turno corre en una cola cuyo límite puede ser 128 MB. Con `static::` para poder simularlo en un test.
     *
     * @return int
     */
    protected static function memoria_disponible()
    {
        $medidor = new class {
            use \App\Jobs\Concerns\InstrumentaMemoria;

            /** Sube el piso (si se puede) y devuelve el límite que quedó vigente. */
            public function vigente()
            {
                $this->asegurar_memoria_minima();

                return $this->memory_limit_bytes();
            }
        };

        return $medidor->vigente();
    }

    /**
     * Guarda UNA parte como Excel. Es el único lugar por donde pasa el guardado de las partes (un test lo reemplaza para provocar una falla).
     *
     * @param  int  $owner_id
     * @param  AiConversation|null  $conversation
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @param  array  $tabla
     * @param  string  $nombre  El nombre del archivo pedido (ya con «parte-N-de-M»).
     * @return array<string, mixed>  La respuesta de ArchivosDelAgenteIaHelper::guardar_tabla_en_excel().
     */
    protected static function guardar_parte($owner_id, $conversation, $assistant_message, array $tabla, $nombre)
    {
        return ArchivosDelAgenteIaHelper::guardar_tabla_en_excel((int) $owner_id, $conversation, $assistant_message, $tabla, $nombre);
    }

    /**
     * Herramienta exportar_articulos_excel: el .xlsx de los artículos que cumplen el filtro, armado en
     * el servidor (las filas nunca pasan por el modelo).
     *
     * @param  int  $owner_id
     * @param  AiConversation|null  $conversation
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @param  array  $input  filtros, deposito, solo, columnas, titulo, nombre_archivo, formato (resumen | sistema)
     * @return array<string, mixed>
     */
    public static function exportar_excel($owner_id, $conversation, $assistant_message, array $input): array
    {
        // Misión mcp-listas-excel: con formato "sistema" es el Excel del botón Exportar del Listado, en segundo plano.
        if (isset($input['formato']) && (string) $input['formato'] === 'sistema') {

            return ExportacionDelSistemaIaHelper::pedir($owner_id, $conversation, $input);
        }

        $preparado = self::preparar((int) $owner_id, $conversation, $input);

        if (isset($preparado['ok']) && $preparado['ok'] === false) {

            return $preparado;
        }

        $ver_costo = $preparado['ver_costo'];

        $columnas = self::columnas_pedidas(isset($input['columnas']) ? $input['columnas'] : null, $ver_costo);

        if (isset($columnas['ok']) && $columnas['ok'] === false) {

            return $columnas;
        }

        $total = (int) (clone $preparado['base'])->count();

        if ($total === 0) {

            return RespuestaDeCargaIa::error('Ningún artículo cumple ese filtro, así que no armé ningún Excel. Decíselo a la persona tal cual.');
        }

        /*
         * Misión asistente-diario-20261220 (Y4): «Pásame por acá esos artículos» (eran 2) y el asistente mandó otra vez un Excel (Pesca Mayorista,
         * conv 152). Con hasta TOPE_EN_EL_CHAT filas y la persona pidiendo verlo «por acá», no se arma archivo: las filas viajan para escribirlas.
         */
        $por_aca = self::pide_verlo_en_el_chat($conversation, $assistant_message);

        if ($por_aca && $total <= self::TOPE_EN_EL_CHAT) {

            return self::filas_para_el_chat($preparado, $columnas, $total);
        }

        $nota_lista_larga = $por_aca ? 'Son ' . $total . ': no entran en el chat, por eso va el Excel; decilo.' : null;

        // U3 de asistente-diario-20261215: pasado el techo de un archivo, el servidor reparte en varios (sin repetidos ni faltantes).
        if ($total > static::max_filas_de_un_archivo()) {

            $en_partes = static::exportar_en_partes((int) $owner_id, $conversation, $assistant_message, $input, $preparado, $columnas, $total);

            if (!is_null($nota_lista_larga) && !empty($en_partes['ok'])) {
                $en_partes['nota_lista_larga'] = $nota_lista_larga;
            }

            return $en_partes;
        }

        // El margen necesita el IVA y los impuestos de cada artículo: solo se cargan si se pidió (y se ve el costo).
        $con_margen = count(array_intersect(self::COLUMNAS_DE_MARGEN, $columnas)) > 0;

        $filas = self::filas_del_conjunto(self::consulta_de_filas($preparado), $preparado, $columnas, $con_margen);

        $titulo = isset($input['titulo']) && trim((string) $input['titulo']) !== '' ? trim((string) $input['titulo']) : 'Artículos';

        $tabla = [
            'titulo'   => mb_substr($titulo, 0, 120),
            'columnas' => array_map(function ($clave) {
                $def = self::COLUMNAS_EXCEL[$clave];

                return ['clave' => $clave, 'etiqueta' => $def[0], 'formato' => $def[1]];
            }, $columnas),
            'filas'    => $filas,
        ];

        $respuesta = ArchivosDelAgenteIaHelper::guardar_tabla_en_excel(
            (int) $owner_id,
            $conversation,
            $assistant_message,
            $tabla,
            isset($input['nombre_archivo']) ? $input['nombre_archivo'] : null
        );

        if (!empty($respuesta['ok'])) {

            $respuesta['filtros_legibles'] = $preparado['legibles'];

            // J1: si el recorte pedido habla de stock, la respuesta lleva el mismo desglose que valorizar_stock.
            if (in_array('sin_stock', $preparado['solo'], true) || in_array('stock_negativo', $preparado['solo'], true)) {

                $respuesta['sin_stock'] = self::desglose_sin_stock($preparado);
            }

            if (!$ver_costo) {

                $respuesta['sin_costos'] = 'Quien lo pidió no tiene permiso para ver costos: el Excel va sin costo ni valor a costo.';
            }

            // Y4: la persona pidió «por acá» y son demasiadas filas para el chat: se dice por qué va el Excel.
            if (!is_null($nota_lista_larga)) {

                $respuesta['nota_lista_larga'] = $nota_lista_larga;
            }
        }

        return $respuesta;
    }

    /** Y4: hasta cuántas filas se escriben en el chat cuando la persona pide verlas «por acá» (más va el Excel). */
    const TOPE_EN_EL_CHAT = 10;

    /**
     * true si el ÚLTIMO mensaje de la persona pide ver el listado «por acá» (en el chat) y no pide el Excel.
     *
     * «mandame el Excel por acá» pide el archivo (por este canal): sólo cuenta si además rechaza el Excel («sin Excel», «no me mandes un Excel»).
     *
     * @param  AiConversation|null  $conversation
     * @param  \App\Models\AiMessage|null  $assistant_message  El assistant del turno: se mira el mensaje de la persona anterior a él.
     * @return bool
     */
    protected static function pide_verlo_en_el_chat($conversation, $assistant_message)
    {
        if (is_null($conversation) || empty($conversation->id)) {

            return false;
        }

        $consulta = \App\Models\AiMessage::where('ai_conversation_id', $conversation->id)->where('rol', 'user');

        if (!is_null($assistant_message) && !empty($assistant_message->id)) {

            $consulta->where('id', '<', $assistant_message->id);
        }

        $ultimo = $consulta->orderBy('id', 'DESC')->first();

        if (is_null($ultimo)) {

            return false;
        }

        $n = VeracidadDelTurnoIaHelper::normalizar((string) $ultimo->contenido);

        $rechaza_el_excel = (bool) preg_match('/\b(?:sin excel|no me mandes (?:un |el )?excel|no quiero (?:un |el )?excel|no hace falta (?:un |el )?excel)\b/', $n);

        if (strpos($n, 'excel') !== false && !$rechaza_el_excel) {

            return false;
        }

        return $rechaza_el_excel || (bool) preg_match('/\b(?:por aca|por aqui|en el chat|por mensaje|por escrito|escribimelos|escribimelas|escribilos|escribilas)\b/', $n);
    }

    /**
     * La respuesta de exportar_articulos_excel cuando la lista entra en el chat: las filas, sin archivo ni link.
     *
     * @param  array  $preparado  Lo que devuelve preparar().
     * @param  array<int, string>  $columnas  Las columnas pedidas (o las de siempre).
     * @param  int  $total
     * @return array<string, mixed>
     */
    protected static function filas_para_el_chat(array $preparado, array $columnas, $total)
    {
        $ver_costo = $preparado['ver_costo'];

        // Las del chat primero (sin costo si quien pregunta no lo puede ver) y después las demás que se pidieron.
        $del_chat = array_merge(['nombre', 'codigo', 'stock'], $ver_costo ? ['costo'] : [], ['precio']);
        $columnas_del_chat = array_values(array_unique(array_merge($del_chat, $columnas)));

        $con_margen = count(array_intersect(self::COLUMNAS_DE_MARGEN, $columnas_del_chat)) > 0;

        $filas = self::filas_del_conjunto(self::consulta_de_filas($preparado), $preparado, $columnas_del_chat, $con_margen);

        return [
            'ok'               => true,
            'en_el_chat'       => true,
            'filas'            => array_values($filas),
            'total'            => (int) $total,
            'filtros_legibles' => $preparado['legibles'],
            'nota'             => 'La persona lo pidió por acá: escribí estas filas en el texto, una por renglón; no hay archivo ni link.',
        ];
    }

    /**
     * Lee las filas del Excel de un conjunto de artículos (por lotes) y las devuelve en el orden del listado: por nombre en minúscula y, a igual
     * nombre, por id (determinista: dos partes nunca discuten a quién le toca un artículo).
     *
     * @param  \Illuminate\Database\Query\Builder  $consulta  La de consulta_de_filas() (con o sin el recorte a una parte).
     * @param  array  $preparado  Lo que devuelve preparar().
     * @param  array<int, string>  $columnas
     * @param  bool  $con_margen
     * @return array<int, array<string, mixed>>  Las filas, sin las claves internas.
     */
    protected static function filas_del_conjunto($consulta, array $preparado, array $columnas, $con_margen): array
    {
        $filas = [];

        $consulta->chunkById(self::LOTE, function ($lote) use (&$filas, $columnas, $con_margen, $preparado) {

            $factores = $con_margen ? self::factores_netos($lote, $preparado['owner']) : [];

            foreach ($lote as $fila) {

                $factor = isset($factores[(int) $fila->id]) ? $factores[(int) $fila->id] : null;

                $armada = self::fila_del_excel($fila, $columnas, $factor);

                // El id sólo sirve para desempatar el orden: sale antes de armar la tabla.
                $armada['__id'] = (int) $fila->id;

                $filas[] = $armada;
            }

        }, 'articles.id', 'id');

        // El orden del listado: por nombre (los lotes vienen por id).
        usort($filas, function ($a, $b) {

            $por_nombre = strcmp(mb_strtolower((string) $a['__orden']), mb_strtolower((string) $b['__orden']));

            return $por_nombre !== 0 ? $por_nombre : ($a['__id'] < $b['__id'] ? -1 : 1);
        });

        foreach ($filas as $i => $fila) {
            unset($filas[$i]['__orden'], $filas[$i]['__id']);
        }

        return $filas;
    }

    /**
     * 🔴 Misión asistente-diario-20261215 (U3, R2). El Excel de artículos de un catálogo que pasa el techo de un archivo sale en PARTES.
     *
     * EL CASO REAL (Ferre Total, 14/12/2026, conv 169): con 15.043 artículos el asistente partió el pedido por «contiene la letra A» y
     * «contiene la letra B», con miles de repetidos, y afirmó que entre los dos estaban los 15.043 sin comprobarlo (los que no llevan ni A ni B
     * faltaban). Acá el reparto lo hace el servidor y no puede repetir ni perder: se lee UNA sola vez la lista de ids con su nombre, se ordena como el
     * listado (nombre en minúscula, desempate por id) y se corta en partes parejas; cada id está en una sola parte. Cada parte consulta sus ids
     * por lotes, arma su archivo y libera la memoria antes de seguir (el pico lo fija la parte más grande, no el total).
     *
     * Si una parte falla, el resultado es un error: no se entrega un listado incompleto como si estuviera completo. Si un artículo se borra entre la
     * lista y la lectura, esa parte sale con uno menos y las filas informadas son las reales.
     *
     * @param  int  $owner_id
     * @param  AiConversation|null  $conversation
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @param  array  $input
     * @param  array  $preparado  Lo que devuelve preparar().
     * @param  array<int, string>  $columnas
     * @param  int  $total  Cuántos artículos cumplen el filtro.
     * @return array<string, mixed>
     */
    protected static function exportar_en_partes($owner_id, $conversation, $assistant_message, array $input, array $preparado, array $columnas, $total): array
    {
        if ($total > static::max_articulos_en_partes()) {

            return RespuestaDeCargaIa::error(
                'Son ' . $total . ' artículos y ni en varios archivos entran (el tope es ' . static::max_articulos_en_partes() . '). No armé nada: '
                . 'ofrecele a la persona el Excel completo del sistema (llamá de nuevo con formato "sistema": es el del botón Exportar del Listado, se arma en segundo plano) '
                . 'o preguntale por qué filtrar (rubro, proveedor, con stock).'
            );
        }

        /*
         * La memoria: se sube el piso y, si el límite que queda no alcanza con margen, se corta ANTES de armar nada. Lo medido (PHP 7.4): unos 80 MB de base, unos
         * 9 KB por fila de la parte más grande (10.000 filas = 91 MB) y 0,5 KB por artículo de la lista completa; con el 85 % del límite como techo.
         */
        $limite_de_memoria = static::memoria_disponible();

        if ($limite_de_memoria > 0) {

            $filas_de_la_parte_mas_grande = (int) ceil($total / max(2, (int) ceil($total / max(1, static::filas_por_parte()))));
            $necesaria = 80 * 1048576 + $filas_de_la_parte_mas_grande * 9216 + $total * 512;

            if ($necesaria > (int) ($limite_de_memoria * 0.85)) {

                return RespuestaDeCargaIa::error(
                    'Son ' . $total . ' artículos y este servidor no tiene la memoria para armar el Excel en partes (' . (int) round($limite_de_memoria / 1048576) . ' MB; hacen falta unos '
                    . (int) round($necesaria / 0.85 / 1048576) . ' MB). No armé nada: ofrecele a la persona el Excel completo del sistema (llamá de nuevo con formato "sistema": es el del botón Exportar del Listado y se arma '
                    . 'en segundo plano) o preguntale por qué filtrar (rubro, proveedor, con stock).'
                );
            }
        }

        // La lista completa de ids con su nombre, una sola vez, en el orden del listado.
        $lista = (clone $preparado['base'])->get(['articles.id', 'articles.name'])->all();

        usort($lista, function ($a, $b) {

            $por_nombre = strcmp(mb_strtolower((string) $a->name), mb_strtolower((string) $b->name));

            return $por_nombre !== 0 ? $por_nombre : ((int) $a->id < (int) $b->id ? -1 : 1);
        });

        $cantidad = count($lista);
        $partes   = (int) max(2, ceil($cantidad / max(1, static::filas_por_parte())));

        // Partes parejas: el resto se reparte de a uno entre las primeras (15.043 en 2 = 7.522 + 7.521).
        $base_de_cada_una = intdiv($cantidad, $partes);
        $sobran           = $cantidad % $partes;

        $con_margen = count(array_intersect(self::COLUMNAS_DE_MARGEN, $columnas)) > 0;

        $titulo_base = isset($input['titulo']) && trim((string) $input['titulo']) !== '' ? mb_substr(trim((string) $input['titulo']), 0, 100) : 'Artículos';
        $nombre_base = isset($input['nombre_archivo']) && trim((string) $input['nombre_archivo']) !== '' ? (string) $input['nombre_archivo'] : $titulo_base;

        $columnas_de_la_tabla = array_map(function ($clave) {
            $def = self::COLUMNAS_EXCEL[$clave];

            return ['clave' => $clave, 'etiqueta' => $def[0], 'formato' => $def[1]];
        }, $columnas);

        $archivos = [];
        $vence    = null;
        $filas_en_total = 0;
        $desde_indice = 0;

        for ($numero = 1; $numero <= $partes; $numero++) {

            $largo = $base_de_cada_una + ($numero <= $sobran ? 1 : 0);
            $de_la_parte = array_slice($lista, $desde_indice, $largo);
            $desde_indice += $largo;

            $ids = [];

            foreach ($de_la_parte as $articulo) {
                $ids[] = (int) $articulo->id;
            }

            // La misma consulta de siempre, recortada a los ids de esta parte.
            $de_esta = $preparado;
            $de_esta['base'] = (clone $preparado['base'])->whereIn('articles.id', $ids);

            $filas = self::filas_del_conjunto(self::consulta_de_filas($de_esta), $de_esta, $columnas, $con_margen);

            if (!count($filas)) {

                return RespuestaDeCargaIa::error('La parte ' . $numero . ' de ' . $partes . ' quedó vacía (los artículos cambiaron mientras se armaba). No entregues el listado: pedilo de nuevo.');
            }

            $sufijo = 'parte-' . $numero . '-de-' . $partes;

            $respuesta = static::guardar_parte(
                $owner_id,
                $conversation,
                $assistant_message,
                [
                    'titulo'   => mb_substr($titulo_base . ' (parte ' . $numero . ' de ' . $partes . ')', 0, 120),
                    'columnas' => $columnas_de_la_tabla,
                    'filas'    => $filas,
                ],
                \Illuminate\Support\Str::slug($nombre_base) . '-' . $sufijo
            );

            if (empty($respuesta['ok'])) {

                return RespuestaDeCargaIa::error(
                    'No armé el listado completo: la parte ' . $numero . ' de ' . $partes . ' falló (' . (isset($respuesta['error']) ? $respuesta['error'] : 'sin detalle') . '). '
                    . 'No entregues los archivos que alcanzaron a salir como si fueran el listado: contale a la persona que falló y ofrecé volver a intentarlo.'
                );
            }

            $vence = $respuesta['vence'];
            $filas_en_total += count($filas);

            $archivos[] = [
                'link'           => $respuesta['link'],
                'nombre_archivo' => $respuesta['nombre_archivo'],
                'filas'          => count($filas),
                'desde'          => (string) $de_la_parte[0]->name,
                'hasta'          => (string) $de_la_parte[count($de_la_parte) - 1]->name,
            ];

            // La memoria se recupera entre partes: el pico lo fija la más grande.
            unset($filas, $de_esta, $ids, $de_la_parte);
        }

        $respuesta_final = [
            'ok'               => true,
            'partes'           => $partes,
            'filas'            => $filas_en_total,
            'archivos'         => $archivos,
            'vence'            => $vence,
            'filtros_legibles' => $preparado['legibles'],
            'nota'             => 'El catálogo es grande y salió en ' . $partes . ' archivos Excel, sin artículos repetidos ni faltantes: pasá TODOS los links tal cual, uno por renglón y con el rango '
                . '(desde → hasta) de cada uno, y decí cuántas filas tiene cada parte. Todos juntos son los ' . $filas_en_total . ' artículos. No los partas por letra ni vuelvas a pedirlos.',
        ];

        if (in_array('sin_stock', $preparado['solo'], true) || in_array('stock_negativo', $preparado['solo'], true)) {

            $respuesta_final['sin_stock'] = self::desglose_sin_stock($preparado);
        }

        if (!$preparado['ver_costo']) {

            $respuesta_final['sin_costos'] = 'Quien lo pidió no tiene permiso para ver costos: los Excel van sin costo ni valor a costo.';
        }

        return $respuesta_final;
    }

    /**
     * 🔴 Misión asistente-diario-20261209 (J1). «Sin stock» tiene UNA sola definición: stock vacío (NULL) o menor o igual a
     * cero (la del Excel de «sin stock» y la de consultar_faltantes). El caso real (San Blas, 08/12): el asistente dijo «463 en
     * cero» (`stock = 0`) y el Excel de sin stock trajo 599; la diferencia eran los negativos y los artículos con el stock sin
     * cargar. Acá se cuentan las tres partes y el total, sobre los artículos activos y no borrados que cumplen los filtros
     * (SIN ningún recorte de `solo`) y con el stock del depósito si se eligió uno (sin fila en el depósito = sin stock cargado).
     *
     * @param  array  $preparado  Lo que devuelve preparar().
     * @return array{en_cero: int, negativos: int, sin_stock_cargado: int, total_sin_stock: int}
     */
    public static function desglose_sin_stock(array $preparado)
    {
        $stock = self::expresion_stock($preparado);

        $fila = self::con_el_stock(clone $preparado['base_filtrada'], $preparado)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN ' . $stock . ' = 0 THEN 1 ELSE 0 END), 0) as en_cero,'
                . ' COALESCE(SUM(CASE WHEN ' . $stock . ' < 0 THEN 1 ELSE 0 END), 0) as negativos,'
                . ' COALESCE(SUM(CASE WHEN ' . $stock . ' IS NULL THEN 1 ELSE 0 END), 0) as sin_stock_cargado'
            )
            ->first();

        $en_cero = (int) $fila->en_cero;
        $negativos = (int) $fila->negativos;
        $sin_cargar = (int) $fila->sin_stock_cargado;

        return [
            'en_cero'           => $en_cero,
            'negativos'         => $negativos,
            'sin_stock_cargado' => $sin_cargar,
            'total_sin_stock'   => $en_cero + $negativos + $sin_cargar,
        ];
    }

    /**
     * El desglose de sin stock para `contar_articulos_por_filtro`: el de los MISMOS filtros menos los de stock (el desglose
     * ya abre el stock en sus tres partes). Si algún filtro no se puede armar devuelve null y el conteo sale sin desglose.
     *
     * @param  int  $owner_id
     * @param  array  $filtros  Los {campo, operador, valor} que pidió el modelo.
     * @return array|null
     */
    public static function desglose_para_filtros($owner_id, array $filtros)
    {
        // Sin los filtros sobre el stock: se desglosa justamente el stock.
        $sin_los_de_stock = array_values(array_filter($filtros, function ($filtro) {
            return !is_array($filtro) || !isset($filtro['campo']) || mb_strtolower(trim((string) $filtro['campo'])) !== 'stock';
        }));

        $preparado = self::preparar((int) $owner_id, null, ['filtros' => $sin_los_de_stock]);

        if (isset($preparado['ok']) && $preparado['ok'] === false) {

            return null;
        }

        return self::desglose_sin_stock($preparado);
    }

    /**
     * Lo común a las dos herramientas: el dueño, quién pregunta, los filtros traducidos y el depósito.
     *
     * @param  int  $owner_id
     * @param  AiConversation|null  $conversation
     * @param  array  $input
     * @return array  {base, legibles, deposito, ver_costo, owner, dolar, con_listas, solo} o la respuesta negativa.
     */
    protected static function preparar($owner_id, $conversation, array $input)
    {
        $owner = User::find($owner_id);

        if (is_null($owner)) {

            return RespuestaDeCargaIa::error('No se encontró el negocio.');
        }

        $filtros = isset($input['filtros']) ? $input['filtros'] : [];

        if (!is_array($filtros)) {

            return RespuestaDeCargaIa::error('filtros tiene que ser una lista de {campo, operador, valor}.');
        }

        $traducido = FiltroDeArticulosIaHelper::traducir(array_values($filtros), $owner_id, true);

        if (RespuestaDeCargaIa::es_negativa($traducido)) {

            return $traducido;
        }

        /*
         * 🔴 EL EMPLEADO QUE VE SOLO SU SUCURSAL (permiso article.stock_only_sucursal, el mismo recorte que
         * la ficha: FichaArticuloIaHelper::depositos()). Para él el stock es SIEMPRE el de su sucursal: no
         * puede pedir otro depósito ni el total del negocio.
         */
        $persona = self::persona($conversation);
        $solo_su_sucursal = !is_null($persona) && !PermisosIaHelper::es_admin($persona)
            && PermisosIaHelper::puede($persona, FichaArticuloIaHelper::SOLO_MI_SUCURSAL);

        $deposito = null;

        if (isset($input['deposito']) && trim((string) $input['deposito']) !== '' && mb_strtolower(trim((string) $input['deposito'])) !== 'todos') {

            $deposito = self::resolver_deposito($owner_id, (string) $input['deposito']);

            if (isset($deposito['ok']) && $deposito['ok'] === false) {

                return $deposito;
            }
        }

        if ($solo_su_sucursal) {

            $suya = is_null($persona->address_id) ? null : DB::table('addresses')
                ->where('id', (int) $persona->address_id)
                ->where('user_id', $owner_id)
                ->first(['id', 'street']);

            if (is_null($suya)) {

                return RespuestaDeCargaIa::error('Quien pregunta solo puede ver el stock de su sucursal y no tiene ninguna asignada. Decíselo tal cual: lo tiene que asignar el dueño.');
            }

            if (!is_null($deposito) && (int) $deposito['address_id'] !== (int) $suya->id) {

                return RespuestaDeCargaIa::error('Quien pregunta solo puede ver el stock de su sucursal (' . $suya->street . '), no el de ' . $deposito['nombre'] . '. Decíselo tal cual.');
            }

            $deposito = ['address_id' => (int) $suya->id, 'nombre' => (string) $suya->street];
        }

        $solo = isset($input['solo']) ? $input['solo'] : [];

        if (is_string($solo)) {
            $solo = [$solo];
        }

        if (!is_array($solo)) {

            return RespuestaDeCargaIa::error('solo tiene que ser una lista con ' . implode(', ', self::SOLO) . '.');
        }

        foreach ($solo as $recorte) {

            if (!in_array($recorte, self::SOLO, true)) {

                return RespuestaDeCargaIa::error('No conozco "' . $recorte . '" en solo. Valen: ' . implode(', ', self::SOLO) . '.');
            }
        }

        $ver_costo = self::puede_ver_costo($conversation);

        foreach (['sin_costo', 'precio_menor_o_igual_al_costo', 'precio_menor_al_costo', 'precio_igual_al_costo'] as $de_costo) {

            if (!$ver_costo && in_array($de_costo, $solo, true)) {

                return RespuestaDeCargaIa::error('Quien pregunta no tiene permiso para ver costos, así que no puedo filtrar por costo. Decíselo tal cual.');
            }
        }

        /*
         * Los ids que cumplen el filtro, como SUBCONSULTA (la de FiltroDeArticulosIaHelper::query(), la
         * misma de contar_articulos_por_filtro y de la masiva). Va por id y no mezclada con los joins de
         * abajo porque ColumnFiltersHelper escribe columnas sin tabla («name», «provider_id») que con
         * providers o categories al lado serían ambiguas.
         */
        $ids = FiltroDeArticulosIaHelper::query($owner_id, $traducido['filter_form'], $traducido['imagen'], $traducido['por_lista'])
            ->select('articles.id')
            ->toBase();

        $base = DB::table('articles')
            ->where('articles.user_id', $owner_id)
            ->whereNull('articles.deleted_at')
            ->where('articles.status', 'active')
            ->whereIn('articles.id', $ids);

        $preparado = [
            'owner'      => $owner,
            'owner_id'   => $owner_id,
            'legibles'   => $traducido['legibles'],
            'deposito'   => $deposito,
            'ver_costo'  => $ver_costo,
            'dolar'      => (float) $owner->dollar > 0 ? (float) $owner->dollar : null,
            'con_listas' => UserHelper::uses_listas_de_precio($owner),
            'solo'       => array_values(array_unique($solo)),
            'solo_su_sucursal' => $solo_su_sucursal,
        ];

        // La base SIN recortes queda guardada: por depósito se vuelven a aplicar con el stock de cada uno.
        $preparado['base_filtrada'] = $base;
        $preparado['base'] = self::con_los_recortes(clone $base, $preparado);

        return $preparado;
    }

    /**
     * true si quien pregunta puede ver costos. Ver el 🔴 del docblock de la clase.
     *
     * @param  AiConversation|null  $conversation
     * @return bool
     */
    public static function puede_ver_costo($conversation): bool
    {
        /*
         * 🔴 Revisión de P5 (16/11/2026): sin persona comprobada NO hay costos, igual que ContextoDeCargaIa
         * (persona null = sin permisos). Los canales del dueño ya traen la persona: el WhatsApp del dueño
         * (AsistenteCanalHelper::nueva_conversacion) y el MCP (McpSesionHelper) crean la conversación con
         * `auth_user_id`, y el dueño pasa por PermisosIaHelper::puede() como admin. Una llamada sin
         * conversación o una conversación sin `auth_user_id` no sabe quién pregunta: va sin costos.
         */
        return PermisosIaHelper::puede(self::persona($conversation), self::PERMISO_COSTO);
    }

    /**
     * Quien charla con el asistente, o null si es el canal del dueño (MCP o conversación sin persona).
     *
     * @param  AiConversation|null  $conversation
     * @return User|null
     */
    public static function persona($conversation)
    {
        if (!($conversation instanceof AiConversation) || empty($conversation->auth_user_id)) {

            return null;
        }

        return User::find((int) $conversation->auth_user_id);
    }

    /**
     * El depósito por su nombre (addresses.street, como lo nombra stock_por_deposito), entre las
     * sucursales del negocio (sin las direcciones de compradores de la tienda).
     *
     * @param  int  $owner_id
     * @param  string  $texto
     * @return array  {address_id, nombre} o la respuesta negativa.
     */
    public static function resolver_deposito($owner_id, $texto)
    {
        $sucursales = DB::table('addresses')
            ->where('user_id', $owner_id)
            ->whereNull('buyer_id')
            ->orderBy('id')
            ->get(['id', 'street']);

        // Sin tildes y sin puntuación: «Pje, Carmen Frías» encuentra «LOCAL (PJE CARMEN FRIAS)» (misión asistente-diario-20261204, U1).
        $pedido = self::sin_puntuacion($texto);

        $exactas = [];
        $parecidas = [];

        foreach ($sucursales as $sucursal) {

            $nombre = self::sin_puntuacion((string) $sucursal->street);

            if ($nombre === $pedido) {
                $exactas[] = $sucursal;
            } elseif ($nombre !== '' && $pedido !== '' && (mb_strpos($nombre, $pedido) !== false || mb_strpos($pedido, $nombre) !== false)) {
                $parecidas[] = $sucursal;
            }
        }

        $elegidas = count($exactas) ? $exactas : $parecidas;

        if (count($elegidas) === 1) {

            return ['address_id' => (int) $elegidas[0]->id, 'nombre' => (string) $elegidas[0]->street];
        }

        $opciones = [];

        foreach ($sucursales as $sucursal) {
            $opciones[] = (string) $sucursal->street;
        }

        if (!count($elegidas)) {

            return RespuestaDeCargaIa::error(
                'No encontré un depósito que se llame "' . $texto . '". ' . (count($opciones) ? 'Los del negocio son: ' . implode(', ', $opciones) . '.' : 'El negocio no tiene sucursales cargadas: sacá deposito.'),
                ['depositos' => $opciones]
            );
        }

        return RespuestaDeCargaIa::faltan(['cuál depósito: hay varios que encajan con "' . $texto . '"'], ['depositos' => $opciones]);
    }

    /**
     * Los recortes de `solo` (la auditoría de precios de V16 y el stock) sobre la consulta base.
     *
     * @param  \Illuminate\Database\Query\Builder  $base
     * @param  array  $preparado
     * @return \Illuminate\Database\Query\Builder
     */
    protected static function con_los_recortes($base, array $preparado)
    {
        $base = self::con_el_stock($base, $preparado);

        $stock = self::expresion_stock($preparado);

        foreach ($preparado['solo'] as $recorte) {

            if ($recorte === 'con_stock') {
                $base->whereRaw($stock . ' > 0');
            } elseif ($recorte === 'sin_stock') {
                $base->whereRaw('(' . $stock . ' IS NULL OR ' . $stock . ' <= 0)');
            } elseif ($recorte === 'stock_negativo') {
                $base->whereRaw($stock . ' < 0');
            } elseif ($recorte === 'sin_precio') {
                $base->whereRaw('COALESCE(' . self::expresion_precio($preparado) . ', 0) <= 0');
            } elseif ($recorte === 'sin_costo') {
                $base->where(function ($q) {
                    $q->whereNull('articles.cost')->orWhere('articles.cost', '<=', 0);
                });
            } elseif ($recorte === 'precio_menor_o_igual_al_costo') {
                $base->where('articles.cost', '>', 0)
                    ->whereRaw('COALESCE(' . self::expresion_precio($preparado) . ', 0) <= ' . self::expresion_costo_unitario($preparado), self::bindings_del_costo($preparado));
            } elseif ($recorte === 'precio_menor_al_costo') {
                // Por debajo del costo: el precio es al menos TOLERANCIA_IGUAL_AL_COSTO pesos menor.
                $base->where('articles.cost', '>', 0)
                    ->whereRaw(self::expresion_costo_unitario($preparado) . ' - COALESCE(' . self::expresion_precio($preparado) . ', 0) >= ' . self::TOLERANCIA_IGUAL_AL_COSTO, self::bindings_del_costo($preparado));
            } elseif ($recorte === 'precio_igual_al_costo') {
                // Igual al costo: la diferencia (en cualquier sentido) es menor a TOLERANCIA_IGUAL_AL_COSTO pesos.
                // Y4: sin precio no hay «precio igual al costo» (el mismo criterio que el contador de valorizar_stock).
                $base->where('articles.cost', '>', 0)
                    ->whereRaw('COALESCE(' . self::expresion_precio($preparado) . ', 0) > 0')
                    ->whereRaw('ABS(COALESCE(' . self::expresion_precio($preparado) . ', 0) - ' . self::expresion_costo_unitario($preparado) . ') < ' . self::TOLERANCIA_IGUAL_AL_COSTO, self::bindings_del_costo($preparado));
            }
        }

        return $base;
    }

    /**
     * Suma el join del proveedor (para el dólar del costo) y, con depósito, el del stock de ese
     * depósito. Siempre por LEFT JOIN: un artículo sin proveedor o sin fila en el depósito sigue estando.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     * @param  array  $preparado
     * @return \Illuminate\Database\Query\Builder
     */
    protected static function con_el_stock($query, array $preparado)
    {
        $query->leftJoin('providers', 'providers.id', '=', 'articles.provider_id');

        if (!is_null($preparado['deposito'])) {

            $address_id = (int) $preparado['deposito']['address_id'];

            $query->leftJoin('address_article as stock_del_deposito', function ($join) use ($address_id) {
                $join->on('stock_del_deposito.article_id', '=', 'articles.id')
                    ->where('stock_del_deposito.address_id', '=', $address_id);
            });
        }

        return $query;
    }

    /**
     * El stock que se valoriza: el del depósito elegido o el total del artículo.
     *
     * @param  array  $preparado
     * @return string
     */
    protected static function expresion_stock(array $preparado)
    {
        return is_null($preparado['deposito']) ? 'articles.stock' : 'stock_del_deposito.amount';
    }

    /**
     * El costo de UNA unidad de stock, en pesos: el normalizado del Inventario
     * (InventoryPerformanceHelper::costo_unitario_normalizado) por la cotización si está en dólares
     * (RecolectorStock). Lleva UN binding: el dólar de la cuenta (ver bindings_del_costo()).
     *
     * Pública desde la misión asistente-diario-20261116 (30/10 #11), igual que persona() y
     * resolver_deposito(): las reusa RendimientoDeComprasIaHelper para valorizar lo que no rotó con el
     * MISMO costo que valorizar_stock (un solo criterio de costo en el asistente). Necesita
     * `providers` unido a `articles` y `$preparado['dolar']`.
     *
     * @param  array  $preparado
     * @return string
     */
    public static function expresion_costo_unitario(array $preparado)
    {
        return '(articles.cost'
            . ' * (CASE WHEN articles.presentacion IS NULL THEN 1 ELSE articles.presentacion END)'
            . ' / (CASE WHEN articles.unidades_individuales > 0 THEN articles.unidades_individuales ELSE 1 END)'
            . ' * (CASE WHEN COALESCE(articles.cost_in_dollars, 0) = 1 THEN COALESCE(NULLIF(providers.dolar, 0), ?, 1) ELSE 1 END))';
    }

    /**
     * @param  array  $preparado
     * @return array<int, float|null>
     */
    protected static function bindings_del_costo(array $preparado)
    {
        return [$preparado['dolar']];
    }

    /**
     * El precio de venta de HOY, con la cascada de ArticlePricesHelper::resolver_precio_de_venta() (ver
     * el docblock de la clase). Sin bindings.
     *
     * @param  array  $preparado
     * @return string
     */
    protected static function expresion_precio(array $preparado)
    {
        if (!$preparado['con_listas']) {

            return 'articles.final_price';
        }

        /*
         * Revisión de P5 (16/11/2026): la lista «Precio final» (`price_types.es_precio_final = 1`) ES el precio
         * del artículo y el resolvedor contesta `articles.final_price`, no el pivote
         * (PriceTypeHelper::es_lista_precio_final). Acá la subconsulta devuelve NULL para esa lista y el
         * COALESCE cae en final_price; lo mismo que cuando el pivote elegido no tiene precio.
         */
        $del_pivote = self::hay_columna_precio_final()
            ? 'CASE WHEN COALESCE(pt_precio.es_precio_final, 0) = 1 THEN NULL ELSE apt_precio.final_price END'
            : 'apt_precio.final_price';

        return 'COALESCE((SELECT ' . $del_pivote . ' FROM article_price_type apt_precio'
            . ' JOIN price_types pt_precio ON pt_precio.id = apt_precio.price_type_id'
            . ' WHERE apt_precio.article_id = articles.id'
            . ' ORDER BY COALESCE(pt_precio.position, 0) DESC, pt_precio.id DESC LIMIT 1), articles.final_price)';
    }

    /**
     * true si `price_types.es_precio_final` existe en esta instalación.
     *
     * @return bool
     */
    protected static function hay_columna_precio_final()
    {
        static $hay = null;

        if (is_null($hay)) {
            try {
                $hay = Schema::hasColumn('price_types', 'es_precio_final');
            } catch (\Throwable $e) {
                $hay = false;
            }
        }

        return $hay;
    }

    /**
     * Los totales (o los de un grupo, con $agrupar) en UNA consulta: SUM y COUNT en SQL.
     *
     * @param  array  $preparado
     * @param  string|null  $columna_de_grupo  La expresión del grupo, o null para el total.
     * @return \stdClass|\Illuminate\Support\Collection
     */
    protected static function agregado(array $preparado, $columna_de_grupo)
    {
        $stock = self::expresion_stock($preparado);
        $costo = self::expresion_costo_unitario($preparado);
        $precio = self::expresion_precio($preparado);
        $dolar = $preparado['dolar'];

        $con_stock = $stock . ' > 0';
        $tiene_costo = 'articles.cost IS NOT NULL AND articles.cost > 0';

        $select = 'COALESCE(SUM(CASE WHEN ' . $con_stock . ' THEN 1 ELSE 0 END), 0) as con_stock,'
            . ' COALESCE(SUM(CASE WHEN ' . $con_stock . ' THEN ' . $stock . ' ELSE 0 END), 0) as unidades,'
            . ' COALESCE(SUM(CASE WHEN ' . $con_stock . ' THEN ' . $stock . ' * COALESCE(' . $precio . ', 0) ELSE 0 END), 0) as valor_a_precio,'
            . ' COALESCE(SUM(CASE WHEN ' . $con_stock . ' AND ' . $tiene_costo . ' THEN ' . $stock . ' * COALESCE(' . $precio . ', 0) ELSE 0 END), 0) as valor_a_precio_con_costo,'
            . ' COALESCE(SUM(CASE WHEN ' . $con_stock . ' AND ' . $tiene_costo . ' THEN ' . $stock . ' * ' . $costo . ' ELSE 0 END), 0) as valor_a_costo,'
            . ' COALESCE(SUM(CASE WHEN ' . $con_stock . ' AND (COALESCE(' . $precio . ', 0) <= 0) THEN 1 ELSE 0 END), 0) as sin_precio,'
            . ' COALESCE(SUM(CASE WHEN ' . $con_stock . ' AND NOT (' . $tiene_costo . ') THEN 1 ELSE 0 END), 0) as sin_costo,'
            . ' COALESCE(SUM(CASE WHEN ' . $con_stock . ' AND ' . $tiene_costo . ' AND COALESCE(' . $precio . ', 0) <= ' . $costo . ' THEN 1 ELSE 0 END), 0) as precio_bajo,'
            . ' COALESCE(SUM(CASE WHEN ' . $con_stock . ' AND ' . $tiene_costo . ' AND ' . $costo . ' - COALESCE(' . $precio . ', 0) >= ' . self::TOLERANCIA_IGUAL_AL_COSTO . ' THEN 1 ELSE 0 END), 0) as precio_menor,'
            . ' COALESCE(SUM(CASE WHEN ' . $con_stock . ' AND ' . $tiene_costo . ' AND COALESCE(' . $precio . ', 0) > 0 AND ABS(COALESCE(' . $precio . ', 0) - ' . $costo . ') < ' . self::TOLERANCIA_IGUAL_AL_COSTO . ' THEN 1 ELSE 0 END), 0) as precio_igual,'
            . ' COALESCE(SUM(CASE WHEN ' . $con_stock . ' AND ' . $tiene_costo . ' THEN 1 ELSE 0 END), 0) as con_stock_y_costo,'
            . ' COALESCE(SUM(CASE WHEN ' . $stock . ' < 0 THEN 1 ELSE 0 END), 0) as negativos';

        // El costo aparece CUATRO veces en el SELECT (valor_a_costo, precio_bajo, precio_menor y precio_igual): un binding (el dólar) por cada una.
        $bindings = [$dolar, $dolar, $dolar, $dolar];

        $query = clone $preparado['base'];

        if (is_null($columna_de_grupo)) {

            return $query->selectRaw($select, $bindings)->first();
        }

        return $query->selectRaw($columna_de_grupo . ' as grupo, ' . $select, $bindings)
            ->groupBy('grupo')
            ->get();
    }

    /**
     * Los grupos (rubro, proveedor o depósito), de mayor a menor valor a precio.
     *
     * @param  array  $preparado
     * @param  string  $agrupar
     * @return array<int, array<string, mixed>>
     */
    protected static function grupos(array $preparado, $agrupar)
    {
        if ($agrupar === 'deposito') {

            return self::grupos_por_deposito($preparado);
        }

        if ($agrupar === 'rubro') {

            $preparado['base'] = (clone $preparado['base'])->leftJoin('categories as grupo_categoria', 'grupo_categoria.id', '=', 'articles.category_id');
            $columna = "COALESCE(grupo_categoria.name, 'Sin rubro')";

        } else {

            $columna = "COALESCE(providers.name, 'Sin proveedor')";
        }

        $filas = self::agregado($preparado, $columna);

        $grupos = [];

        foreach ($filas as $fila) {

            if ((int) $fila->con_stock === 0 && (int) $fila->negativos === 0) {
                continue;
            }

            $grupos[] = self::fila_de_grupo($fila, $preparado['ver_costo']);
        }

        usort($grupos, function ($a, $b) {
            return $b['valor_a_precio'] <=> $a['valor_a_precio'];
        });

        return $grupos;
    }

    /**
     * Por depósito: una consulta agregada por cada sucursal del negocio (son pocas), con el stock de
     * ESA sucursal.
     *
     * @param  array  $preparado
     * @return array<int, array<string, mixed>>
     */
    protected static function grupos_por_deposito(array $preparado)
    {
        $sucursales = DB::table('addresses')
            ->where('user_id', $preparado['owner_id'])
            ->whereNull('buyer_id')
            ->orderBy('id')
            ->get(['id', 'street']);

        $grupos = [];

        foreach ($sucursales as $sucursal) {

            $por_deposito = $preparado;
            $por_deposito['deposito'] = ['address_id' => (int) $sucursal->id, 'nombre' => (string) $sucursal->street];

            /*
             * La base se rearma desde los ids filtrados con el join del stock de ESTE depósito, y los recortes
             * de `solo` (sin_stock, stock_negativo...) miran ese stock y no el total (revisión de P5, 16/11/2026).
             */
            $por_deposito['base'] = self::con_los_recortes(clone $preparado['base_filtrada'], $por_deposito);

            $fila = self::agregado($por_deposito, null);
            $fila->grupo = (string) $sucursal->street;

            if ((int) $fila->con_stock === 0 && (int) $fila->negativos === 0) {
                continue;
            }

            $grupos[] = self::fila_de_grupo($fila, $preparado['ver_costo']);
        }

        usort($grupos, function ($a, $b) {
            return $b['valor_a_precio'] <=> $a['valor_a_precio'];
        });

        return $grupos;
    }

    /**
     * Un grupo, como lo ve el modelo.
     *
     * @param  \stdClass  $fila
     * @param  bool  $ver_costo
     * @return array<string, mixed>
     */
    protected static function fila_de_grupo($fila, $ver_costo)
    {
        $grupo = [
            'nombre'              => (string) $fila->grupo,
            'articulos_con_stock' => (int) $fila->con_stock,
            'unidades_en_stock'   => round((float) $fila->unidades, 2),
            'valor_a_precio'      => round((float) $fila->valor_a_precio, 2),
            'con_stock_sin_precio' => (int) $fila->sin_precio,
            // Revisión de P5: el stock negativo también por grupo (por depósito, el de ESE depósito).
            'con_stock_negativo'  => (int) $fila->negativos,
        ];

        if ($ver_costo) {
            $grupo['valor_a_costo'] = round((float) $fila->valor_a_costo, 2);
            $grupo['con_stock_sin_costo'] = (int) $fila->sin_costo;
            $grupo['con_stock_y_precio_menor_o_igual_al_costo'] = (int) $fila->precio_bajo;
            $grupo['con_stock_y_precio_menor_al_costo'] = (int) $fila->precio_menor;
            $grupo['con_stock_y_precio_igual_al_costo'] = (int) $fila->precio_igual;
        }

        return $grupo;
    }

    /**
     * Las promociones de vinoteca con stock (el Inventario las suma: InventoryPerformanceHelper::
     * promocion_vinotecas()). Van APARTE de los artículos y solo sin filtros ni depósito (los filtros son
     * de artículos). Null si no hay ninguna.
     *
     * @param  array  $preparado
     * @return array|null
     */
    protected static function promociones(array $preparado)
    {
        if (count($preparado['legibles']) || count($preparado['solo']) || !is_null($preparado['deposito'])) {

            return null;
        }

        try {

            if (!Schema::hasTable('promocion_vinotecas')) {
                return null;
            }

            $fila = DB::table('promocion_vinotecas')
                ->where('user_id', $preparado['owner_id'])
                ->whereNull('deleted_at')
                ->where('stock', '>', 0)
                ->selectRaw('COUNT(*) as cuantas, COALESCE(SUM(stock), 0) as unidades, COALESCE(SUM(stock * COALESCE(final_price, 0)), 0) as valor_a_precio, COALESCE(SUM(stock * COALESCE(cost, 0)), 0) as valor_a_costo')
                ->first();

        } catch (\Throwable $e) {

            return null;
        }

        if (is_null($fila) || (int) $fila->cuantas === 0) {

            return null;
        }

        $promos = [
            'promociones_con_stock' => (int) $fila->cuantas,
            'unidades_en_stock'     => round((float) $fila->unidades, 2),
            'valor_a_precio'        => round((float) $fila->valor_a_precio, 2),
        ];

        if ($preparado['ver_costo']) {
            $promos['valor_a_costo'] = round((float) $fila->valor_a_costo, 2);
        }

        return $promos;
    }

    /**
     * Las columnas del Excel: las pedidas (válidas, sin repetir y en el orden pedido) o las de siempre.
     * Sin permiso de costo, las de costo se sacan.
     *
     * @param  mixed  $pedidas
     * @param  bool  $ver_costo
     * @return array<int, string>|array  O la respuesta negativa.
     */
    protected static function columnas_pedidas($pedidas, $ver_costo)
    {
        $columnas = [];

        if (is_array($pedidas) && count($pedidas)) {

            foreach ($pedidas as $clave) {

                $clave = (string) $clave;

                if (!isset(self::COLUMNAS_EXCEL[$clave])) {

                    return RespuestaDeCargaIa::error('No conozco la columna "' . $clave . '". Valen: ' . implode(', ', array_keys(self::COLUMNAS_EXCEL)) . '.');
                }

                if (!in_array($clave, $columnas, true)) {
                    $columnas[] = $clave;
                }
            }

        } else {

            $columnas = self::COLUMNAS_POR_DEFECTO;
        }

        if (!$ver_costo) {

            $columnas = array_values(array_filter($columnas, function ($clave) {
                return !self::COLUMNAS_EXCEL[$clave][2];
            }));
        }

        if (!count($columnas)) {

            return RespuestaDeCargaIa::error('No quedó ninguna columna para el Excel (las de costo necesitan permiso para ver costos).');
        }

        return $columnas;
    }

    /**
     * La consulta de las filas del Excel: lo que hace falta para TODAS las columnas posibles (son pocas
     * y vienen en la misma fila).
     *
     * @param  array  $preparado
     * @return \Illuminate\Database\Query\Builder
     */
    protected static function consulta_de_filas(array $preparado)
    {
        $stock = self::expresion_stock($preparado);

        // La base del margen (base_del_margen()): viaja en la misma fila, sin consultas por artículo.
        $de_la_base = self::hay_columnas_de_base_del_margen()
            ? ', articles.base_margen as base_margen, articles.costo_real as costo_real,'
                . ' articles.cost_in_dollars as costo_en_dolares, articles.unidades_individuales as unidades_individuales'
            : '';

        return (clone $preparado['base'])
            ->leftJoin('categories as fila_categoria', 'fila_categoria.id', '=', 'articles.category_id')
            ->leftJoin('brands as fila_marca', 'fila_marca.id', '=', 'articles.brand_id')
            // M2 (asistente-diario-20261119): la subcategoría, en la misma fila.
            ->leftJoin('sub_categories as fila_subcategoria', 'fila_subcategoria.id', '=', 'articles.sub_category_id')
            ->selectRaw(
                'articles.id as id, articles.name as nombre, articles.bar_code as codigo, articles.provider_code as codigo_de_proveedor,'
                . ' fila_categoria.name as rubro, fila_subcategoria.name as subrubro, articles.percentage_gain as margen_cargado, articles.price as precio_manual,'
                . ' providers.name as proveedor, fila_marca.name as marca, articles.online as en_tienda,'
                . ' ' . $stock . ' as stock, ' . self::expresion_precio($preparado) . ' as precio,'
                . ' CASE WHEN articles.cost IS NULL OR articles.cost <= 0 THEN NULL ELSE ' . self::expresion_costo_unitario($preparado) . ' END as costo'
                . $de_la_base,
                self::bindings_del_costo($preparado)
            );
    }

    /**
     * El factor que lleva el precio de venta de cada artículo del lote a su precio NETO de IVA y de impuestos
     * sobre ventas: ArticlePricesHelper::quitar_iva_y_sale_taxes() aplicado sobre 1 (es un producto de
     * escalares, igual que lo usa ArticleHelper::base_margen_en_precio_de_venta()).
     *
     * 🔴 POR QUÉ NETO (misión asistente-diario-20261117, M1): es el criterio del sistema para la ganancia de un
     * artículo. ArticlePricesHelper::aplicar_price_type_surchages() guarda `monto_ganancia` contra el precio
     * neto de IVA y de impuestos (tarea 9, aprobado por Lucas el 10/8/2026: una lista al 40 % sobre un costo
     * de 1000 mostraba $694 de ganancia cuando la real es $400), y la ficha (PercentageGainInput.vue) mide el
     * margen implícito de un precio contra una base del mismo lado del IVA. Comparar el precio final con el
     * costo tal cual inflaría el margen en el IVA entero.
     *
     * Tres consultas por lote (artículos, su IVA y sus impuestos), nunca una por artículo.
     *
     * @param  \Illuminate\Support\Collection  $lote  Filas de consulta_de_filas() (traen `id`).
     * @param  User  $owner
     * @return array<int, float>  article_id => factor (precio neto = precio × factor).
     */
    protected static function factores_netos($lote, User $owner)
    {
        $ids = [];

        foreach ($lote as $fila) {
            $ids[] = (int) $fila->id;
        }

        if (!count($ids)) {

            return [];
        }

        $articulos = Article::whereIn('id', $ids)
            ->where('user_id', (int) $owner->id)
            ->with(['iva', 'sale_taxes'])
            ->get(['id', 'user_id', 'iva_id', 'aplicar_iva']);

        $factores = [];

        foreach ($articulos as $articulo) {

            try {

                $factores[(int) $articulo->id] = (float) ArticlePricesHelper::quitar_iva_y_sale_taxes($articulo, 1, $owner);

            } catch (\Throwable $e) {

                // Sin factor el artículo va sin margen (celdas vacías): nunca un margen inventado.
                continue;
            }
        }

        return $factores;
    }

    /**
     * El margen y la ganancia de UNA unidad, con el criterio de factores_netos():
     *  - ganancia por unidad = precio de venta neto de IVA e impuestos − la BASE del margen (ver base_del_margen());
     *  - margen % = ganancia / base × 100.
     * Es la misma cuenta que el «margen implícito» de ArticleHelper::setFinalPrice_sin_historial()
     * ((precio neto − base_margen) / base_margen), así que coincide con el % de ganancia de la ficha.
     * Sin base, sin precio o sin factor: null (celda vacía), nunca 0.
     *
     * @param  float|null  $base  La base del margen (base_del_margen()).
     * @param  float|null  $precio
     * @param  float|null  $factor_neto
     * @return array  [margen en puntos (15 = 15 %) o null, ganancia por unidad o null]
     */
    public static function columnas_de_margen($base, $precio, $factor_neto)
    {
        if (is_null($base) || $base <= 0 || is_null($precio) || $precio <= 0 || is_null($factor_neto) || $factor_neto <= 0) {

            return [null, null];
        }

        $ganancia = ((float) $precio * (float) $factor_neto) - (float) $base;

        return [round($ganancia / (float) $base * 100, 2), round($ganancia, 2)];
    }

    /**
     * LA BASE DEL MARGEN de una fila: contra qué se mide la ganancia (revisión independiente de M1,
     * 17/11/2026). El sistema aplica `percentage_gain` sobre la base de ArticleHelper::calcular_base_antes_de_listas()
     * más los márgenes de proveedor y categoría, y la guarda en `articles.base_margen` cada vez que calcula el
     * precio. Esa base parte del `costo_real` (con los descuentos y recargos del artículo y, en cuentas con
     * «aplicar IVA al costo», con el IVA adentro), ya dividido por unidades individuales y cotizado. Medir contra
     * `articles.cost` daba 12,5 % con un descuento de proveedor del 10 % y 51,25 % con IVA al costo, sobre un
     * artículo cargado al 25 %.
     *
     * La cascada, de la más fiel a la menos:
     *  1. `base_margen` si es mayor que cero;
     *  2. `costo_real` ÷ unidades individuales, si es mayor que cero y el costo NO está en dólares (costo_real no
     *     está cotizado: en dólares se cae al paso 3, que sí cotiza);
     *  3. el costo de la columna Costo (normalizado en pesos de valorizar_stock).
     * La columna Costo del Excel no cambia: esto es solo para el margen y la ganancia.
     *
     * @param  \stdClass  $fila  Fila de consulta_de_filas().
     * @param  float|null  $costo  El de la columna Costo.
     * @return float|null
     */
    protected static function base_del_margen($fila, $costo)
    {
        if (isset($fila->base_margen) && !is_null($fila->base_margen) && (float) $fila->base_margen > 0) {

            return (float) $fila->base_margen;
        }

        if (isset($fila->costo_real) && !is_null($fila->costo_real) && (float) $fila->costo_real > 0
            && empty($fila->costo_en_dolares)) {

            $unidades = isset($fila->unidades_individuales) && (float) $fila->unidades_individuales > 0
                ? (float) $fila->unidades_individuales
                : 1.0;

            return (float) $fila->costo_real / $unidades;
        }

        return $costo;
    }

    /**
     * true si las columnas de la base del margen (`base_margen`, `costo_real`) existen en esta instalación.
     *
     * @return bool
     */
    protected static function hay_columnas_de_base_del_margen()
    {
        static $hay = null;

        if (is_null($hay)) {
            try {
                $hay = Schema::hasColumn('articles', 'base_margen') && Schema::hasColumn('articles', 'costo_real');
            } catch (\Throwable $e) {
                $hay = false;
            }
        }

        return $hay;
    }

    /**
     * Una fila del Excel con las columnas pedidas. Los números van como número; lo que falta, vacío.
     * El valor a costo y a precio son solo del stock positivo (igual que el total de valorizar_stock).
     *
     * @param  \stdClass  $fila
     * @param  array<int, string>  $columnas
     * @param  float|null  $factor_neto  El de factores_netos(), o null si no se pidió margen.
     * @return array<string, mixed>
     */
    protected static function fila_del_excel($fila, array $columnas, $factor_neto = null)
    {
        $stock = is_null($fila->stock) ? null : (float) $fila->stock;
        $precio = is_null($fila->precio) ? null : round((float) $fila->precio, 2);
        $costo = is_null($fila->costo) ? null : round((float) $fila->costo, 2);
        $positivo = !is_null($stock) && $stock > 0;

        list($margen, $ganancia) = self::columnas_de_margen(self::base_del_margen($fila, $costo), $precio, $factor_neto);

        $valores = [
            'nombre'              => (string) $fila->nombre,
            'codigo'              => is_null($fila->codigo) ? null : (string) $fila->codigo,
            'codigo_de_proveedor' => is_null($fila->codigo_de_proveedor) ? null : (string) $fila->codigo_de_proveedor,
            'rubro'               => is_null($fila->rubro) ? null : (string) $fila->rubro,
            'proveedor'           => is_null($fila->proveedor) ? null : (string) $fila->proveedor,
            'marca'               => is_null($fila->marca) ? null : (string) $fila->marca,
            'stock'               => $stock,
            'costo'               => $costo,
            'precio'              => $precio,
            'valor_a_costo'       => ($positivo && !is_null($costo)) ? round($stock * $costo, 2) : null,
            'valor_a_precio'      => ($positivo && !is_null($precio)) ? round($stock * $precio, 2) : null,
            'margen'              => $margen,
            'ganancia_por_unidad' => $ganancia,
            'en_tienda'           => (bool) $fila->en_tienda ? 'Sí' : 'No',
            // M2 (asistente-diario-20261119): sin dato, celda vacía (nunca 0).
            'subrubro'            => (isset($fila->subrubro) && !is_null($fila->subrubro)) ? (string) $fila->subrubro : null,
            'margen_cargado'      => (isset($fila->margen_cargado) && !is_null($fila->margen_cargado)) ? round((float) $fila->margen_cargado, 2) : null,
            // U7 (asistente-diario-20261207): el precio manual; un null o un 0 es «sin precio manual» y sale vacío (como en el filtro).
            'precio_manual'       => (isset($fila->precio_manual) && !is_null($fila->precio_manual) && (float) $fila->precio_manual > 0) ? round((float) $fila->precio_manual, 2) : null,
        ];

        $salida = ['__orden' => (string) $fila->nombre];

        foreach ($columnas as $clave) {
            $salida[$clave] = $valores[$clave];
        }

        return $salida;
    }

    /** J2b: desde qué proporción de artículos con precio igual al costo se avisa del margen 0 (la mitad). */
    const PROPORCION_DE_MARGEN_CERO = 0.5;

    /** J2b: una ganancia menor a esta proporción del valor a costo se considera «de centavos» (el 1 %). */
    const PROPORCION_DE_GANANCIA_DE_CENTAVOS = 0.01;

    /** J2b: tope de listas de precio que se valoran una por una. */
    const TOPE_DE_LISTAS = 10;

    /**
     * Los contadores de valorizar_stock que cierran entre sí y con el catálogo, y la oración que los dice (misión asistente-diario-20261220, Y4).
     *
     * 🔴 EL CASO REAL (Pesca Mayorista, conversación 152). El asistente dio 1.059 artículos con stock y después «1.056 de los 1.056» con precio igual al
     * costo más «2 sin precio»: no cierra (1.058). Los contadores son de EJES DISTINTOS (con stock, con costo, con precio) y el total del catálogo no
     * viajaba: preguntado si de todo el catálogo sólo 1.056 tenían stock, contestó que no lo había medido. Ahora viajan `con_stock_y_precio`, `con_stock_y_costo`
     * (sólo con permiso de costo), `total_articulos_activos` (el mismo filtro de activo del sistema: user_id, status active, sin borrados, y los filtros
     * pedidos) y `cuadre`, una oración armada por el servidor.
     *
     * @param  array  $preparado  Lo que devuelve preparar().
     * @param  \stdClass  $totales  El agregado total de valorizar().
     * @param  bool  $ver_costo
     * @param  bool  $con_filtros  true si la persona filtró: el cuadre dice que el total es «en ese filtro».
     * @return array<string, mixed>
     */
    protected static function contadores_que_cierran(array $preparado, $totales, $ver_costo, $con_filtros)
    {
        $con_stock = (int) $totales->con_stock;
        $sin_precio = (int) $totales->sin_precio;
        $con_precio = $con_stock - $sin_precio;
        $total_activos = (int) (clone $preparado['base_filtrada'])->count();

        $contadores = ['con_stock_y_precio' => $con_precio];

        $oracion = 'De ' . self::miles($con_stock) . ' artículos con stock: ' . self::miles($con_precio) . ' con precio y ' . self::miles($sin_precio) . ' sin precio';

        if ($ver_costo) {

            $con_costo = (int) $totales->con_stock_y_costo;

            $contadores['con_stock_y_costo'] = $con_costo;

            $oracion .= '; ' . self::miles($con_costo) . ' con costo y ' . self::miles((int) $totales->sin_costo) . ' sin costo';
        }

        $contadores['total_articulos_activos'] = $total_activos;
        $contadores['cuadre'] = $oracion . '. En total hay ' . self::miles($total_activos) . ' artículos activos' . ($con_filtros ? ' en ese filtro' : '') . '.';

        return $contadores;
    }

    /**
     * Un entero con puntos de miles («1.059»).
     *
     * @param  int  $numero
     * @return string
     */
    protected static function miles($numero)
    {
        return number_format((int) $numero, 0, ',', '.');
    }

    /**
     * 🔴 Misión asistente-diario-20261209 (J2b). Pesca (08/12) recibió «ganancia potencial de $4,53» sobre $152 millones de stock:
     * 942 de 1.053 artículos tienen el precio base IGUAL al costo (margen 0). La cifra era cierta y engañosa. Si al menos la mitad de
     * los artículos con stock y costo tienen el precio igual al costo, agrega `hallazgo_margen_cero` (cuántos, de cuántos y un texto
     * para decirlo) y, si la ganancia es menos del 1 % del valor a costo, `ganancia_potencial_es_de_centavos`.
     *
     * @param  array  $respuesta  La respuesta de valorizar(), por referencia (con `ganancia_potencial` y `valor_a_costo`).
     * @param  \stdClass  $totales  El agregado total.
     * @return bool  true si agregó el hallazgo.
     */
    protected static function agregar_hallazgo_de_margen_cero(array &$respuesta, $totales)
    {
        $con_costo = (int) $totales->con_stock_y_costo;
        $iguales = (int) $totales->precio_igual;

        if ($con_costo <= 0 || $iguales < self::PROPORCION_DE_MARGEN_CERO * $con_costo) {

            return false;
        }

        $respuesta['hallazgo_margen_cero'] = [
            'articulos' => $iguales,
            'de'        => $con_costo,
            'texto'     => $iguales . ' de ' . $con_costo . ' artículos con stock tienen el precio igual al costo (margen 0)'
                // Y4 (asistente-diario-20261220): el denominador es «con stock Y con costo»; se aclara de cuántos con stock habla (Pesca, conv 152).
                . ($con_costo < (int) $totales->con_stock
                    ? ' — contando los ' . $con_costo . ' que tienen costo cargado; de los ' . (int) $totales->con_stock . ' con stock, ' . (int) $totales->sin_costo . ' no tienen costo'
                    : ''),
        ];

        if (abs((float) $respuesta['ganancia_potencial']) < self::PROPORCION_DE_GANANCIA_DE_CENTAVOS * (float) $respuesta['valor_a_costo']) {

            $respuesta['ganancia_potencial_es_de_centavos'] = true;
        }

        return true;
    }

    /**
     * J2b: el valor del stock a precio de CADA lista de precio del dueño (de mayor a menor `position`, hasta TOPE_DE_LISTAS) y la
     * ganancia potencial de cada una (sólo con permiso de costo). La lista «Precio final» usa `articles.final_price`; un artículo sin
     * precio en la lista cae a su `final_price`, como el resolvedor de precios.
     *
     * @param  array  $preparado
     * @param  bool  $ver_costo
     * @param  float  $valor_a_costo  El valor a costo total (de los que tienen costo).
     * @return array<int, array{lista: string, valor_a_precio: float, ganancia_potencial?: float}>
     */
    protected static function valor_por_lista(array $preparado, $ver_costo, $valor_a_costo)
    {
        $listas = DB::table('price_types')
            ->where('user_id', $preparado['owner_id'])
            ->orderByRaw('COALESCE(position, 0) DESC')
            ->orderByDesc('id')
            ->limit(self::TOPE_DE_LISTAS)
            ->get();

        $stock = self::expresion_stock($preparado);
        $tiene_costo = 'articles.cost IS NOT NULL AND articles.cost > 0';

        $filas = [];

        foreach ($listas as $lista) {

            $es_final = self::hay_columna_precio_final() && (int) $lista->es_precio_final === 1;

            $precio = $es_final
                ? 'articles.final_price'
                : 'COALESCE((SELECT apt_l.final_price FROM article_price_type apt_l WHERE apt_l.article_id = articles.id AND apt_l.price_type_id = ' . (int) $lista->id . ' LIMIT 1), articles.final_price)';

            $fila = clone $preparado['base'];

            $suma = $fila->selectRaw(
                'COALESCE(SUM(CASE WHEN ' . $stock . ' > 0 THEN ' . $stock . ' * COALESCE(' . $precio . ', 0) ELSE 0 END), 0) as valor_a_precio,'
                . ' COALESCE(SUM(CASE WHEN ' . $stock . ' > 0 AND ' . $tiene_costo . ' THEN ' . $stock . ' * COALESCE(' . $precio . ', 0) ELSE 0 END), 0) as valor_a_precio_con_costo'
            )->first();

            $item = [
                'lista'          => (string) $lista->name,
                'valor_a_precio' => round((float) $suma->valor_a_precio, 2),
            ];

            if ($ver_costo) {

                $item['ganancia_potencial'] = round((float) $suma->valor_a_precio_con_costo - $valor_a_costo, 2);
            }

            $filas[] = $item;
        }

        return $filas;
    }

    /**
     * La nota para el modelo.
     *
     * @param  bool  $ver_costo
     * @param  string  $agrupar
     * @param  bool  $con_promos
     * @return string
     */
    protected static function nota_de_valorizar($ver_costo, $agrupar, $con_promos, $hallazgo_de_margen = false, $con_por_lista = false)
    {
        $nota = 'Cuentas hechas por el sistema sobre TODOS los artículos activos que cumplen el filtro (no es una muestra): contestá con estos números, sin recalcular. '
            . 'Solo suma el stock MAYOR A CERO; valor_a_precio es stock × precio de venta de hoy (con listas, el de la lista principal). '
            . 'con_stock_sin_precio son artículos con stock que no tienen precio: no suman al valor a precio, decilo si no es cero. ';

        if ($ver_costo) {
            $nota .= 'valor_a_costo es stock × costo (en pesos; el costo en dólares pasado con la cotización del proveedor o de la cuenta) y deja afuera a los con_stock_sin_costo. '
                . 'ganancia_potencial es lo que se ganaría vendiendo todo ese stock (solo los que tienen costo). '
                . 'Para revisar precios (por debajo del costo, igual al costo, sin precio, sin costo), los números están acá y la lista completa sale con exportar_articulos_excel y solo. '
                . '"Por debajo del costo" es con_stock_y_precio_menor_al_costo (el precio es al menos $' . self::TOLERANCIA_IGUAL_AL_COSTO . ' menor que el costo); "igual al costo" es con_stock_y_precio_igual_al_costo (diferencia menor a $' . self::TOLERANCIA_IGUAL_AL_COSTO . ', por redondeo); con_stock_y_precio_menor_o_igual_al_costo (precio <= costo) mezcla los dos casos: nunca contestes una con la otra. ';
        } else {
            $nota .= 'Quien pregunta NO tiene permiso para ver costos: no hay valor a costo ni ganancia, y no los estimes. ';
        }

        if ($agrupar !== 'ninguna') {
            $nota .= 'grupos viene de mayor a menor valor a precio (hasta ' . self::TOPE_GRUPOS . '; grupos_encontrados dice cuántos hay). ';
        }

        if ($con_promos) {
            $nota .= 'promociones_de_vinoteca va APARTE de los artículos (el informe de Inventario las suma al total): si preguntan por todo el stock, sumalas y decilo. ';
        }

        if ($hallazgo_de_margen) {
            $nota .= 'hallazgo_margen_cero: la mayoría de los artículos con stock tienen el precio igual al costo (margen 0), así que ganancia_potencial no es una ganancia real: no la presentes como ganancia, decí el hallazgo con sus números y ofrecé el Excel con solo precio_igual_al_costo. ';
        }

        if ($con_por_lista) {
            $nota .= 'por_lista valora el stock a cada lista de precio (de la principal a la última): valor_a_precio de arriba es el de la lista principal; si la persona vende por otra lista, usá la fila de esa lista. ';
        }

        // Y4 (asistente-diario-20261220): los contadores salen de ejes distintos; la oración armada por el servidor es la que cierra.
        $nota .= 'Para contar los números usá cuadre tal cual; no sumes contadores de ejes distintos. ';

        return trim($nota . 'Si quieren la lista artículo por artículo, ofrecé el Excel con exportar_articulos_excel (mismos filtros).');
    }

    /**
     * Como sin_tildes() y además sin la puntuación que separa palabras (. , ; : ( ) -): cada signo vale un espacio.
     * Sirve para comparar el nombre de un depósito con cómo lo dice una persona.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function sin_puntuacion($texto)
    {
        $limpio = (string) preg_replace('/[.,;:()\-]+/u', ' ', self::sin_tildes($texto));

        return trim((string) preg_replace('/\s+/u', ' ', $limpio));
    }

    /**
     * Minúsculas, sin tildes y con los espacios colapsados.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function sin_tildes($texto)
    {
        $texto = strtr(mb_strtolower(trim((string) $texto)), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        return trim((string) preg_replace('/\s+/u', ' ', $texto));
    }
}
