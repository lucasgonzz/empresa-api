<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\IaImagenPedido;
use App\Models\SerperUsageEvent;
use App\Services\ProductFacts\SerperUsageService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * El detalle del consumo del plan de IA que ve el dueño en Configuración del asistente → «Uso del plan» (misión
 * config-asistente-consumo-plan, 14/12/2026). Lo sirve GET api/mi-consumo-ia/detalle
 * (AsistenteConfigController::mi_consumo_detalle) y lo muestran las siete secciones del modal.
 *
 * 🔴 NO TIENE REGLAS PROPIAS. Todo número sale de TopeDeTokensHelper (tokens por proceso, gasto del período, imágenes,
 * costo de Serper, tope vigente) y de SerperUsageService (la regla de «consulta cobrada»): así lo que el dueño ve es
 * exactamente lo que mide el corte del agente (`plan.gastado_usd` == TopeDeTokensHelper::gasto_del_mes() y los cinco
 * rubros suman ese gasto). Este helper sólo agrupa, nombra en español y pagina.
 *
 * 🔴 EL DUEÑO VE DÓLARES, NUNCA TARIFAS: no sale `plan_ia_precios`, ni el precio por token o por consulta de Serper,
 * ni el nombre de ningún modelo. Sólo costos ya calculados.
 *
 * Contrato (claves en español, como mi-consumo-ia, que lee el mismo SPA):
 *
 *   { periodo, es_mes_actual, periodos_disponibles: [..], costos_disponibles,
 *     plan: {nombre, saldo_usd, gastado_usd, restante_usd, porcentaje, supero},
 *     rubros: [{clave, nombre, costo_usd}],
 *     tokens: {asistente_personal: {tokens, costo_usd, procesos: [{proceso, nombre, tokens, costo_usd}]},
 *              agente_whatsapp: {...}},
 *     embeddings: {tokens, costo_usd, indexar: {tokens, costo_usd}, busqueda: {tokens, costo_usd}},
 *     busquedas: {consultas_cobradas, costo_usd, por_origen: [{clave, nombre, consultas_cobradas, costo_usd}],
 *                 lista: {data: [{fecha, persona, consulta, origen, origen_nombre, consultas_cobradas, ok}],
 *                         pagina, ultima_pagina, total}},
 *     imagenes: {cantidad, costo_usd, lista: [{fecha, descripcion, estado, costo_usd}]} }
 *
 * Un costo en null quiere decir «no se puede costear» (sin tabla de precios en el dueño, sin precio de Serper): el
 * SPA muestra «—». Los costos son floats con hasta seis decimales; el SPA los formatea.
 *
 * ⚠️ Un mes anterior se costea con la tabla de precios de HOY (no hay historia de tarifas ni del plan): es una cota, y
 * por eso en meses anteriores no hay saldo.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe ni argumentos nombrados.
 */
class PlanUsageDetailHelper
{
    /** Cuántos meses se pueden consultar: el actual y los 5 anteriores. */
    const MESES_DISPONIBLES = 6;

    /** Renglones por página de la lista de búsquedas de Serper. */
    const BUSQUEDAS_POR_PAGINA = 25;

    /** Máximo de imágenes que trae la lista del mes. */
    const MAXIMO_DE_IMAGENES = 50;

    /** Largo máximo de la descripción (el prompt) de una imagen en la lista. */
    const LARGO_DE_LA_DESCRIPCION = 140;

    /** Origen de Serper: lo que el agente busca cuando se lo pide al asistente personal. */
    const ORIGEN_ASISTENTE = 'asistente';

    /** Origen de Serper: las imágenes automáticas que el dueño dispara desde el módulo de listado. */
    const ORIGEN_IMAGENES_LISTADO = 'imagenes_listado';

    /** Origen de Serper: el resto de las funciones que buscan (descripción con IA, medidas, ficha de producto, enlaces). */
    const ORIGEN_OTROS = 'otros';

    /**
     * El nombre en español de cada proceso de IA (de ai_token_usages), copiado tal cual de
     * admin-spa/src/components/client/tokens/procesos_ia.js: lo que Lucas ve en el admin y lo que ve el dueño dicen
     * lo mismo. Un proceso que no esté acá sale con su código legible (nombre_de_proceso()).
     *
     * @var array<string, string>
     */
    const NOMBRES_DE_PROCESO = [
        'chat_mensaje'                => 'Chat con el asistente',
        'chat_titulo'                 => 'Título de conversación del chat',
        'chat_hilo'                   => 'Agrupar chat por tema',
        'chat_transcripcion_foto'     => 'Leer fotos en el chat',
        'transcripcion_audio'         => 'Transcribir audios',
        'agente_sueno'                => 'Memoria del asistente (consolidación)',
        'whatsapp_respuesta'          => 'Respuestas del agente de WhatsApp',
        'whatsapp_sugerencia'         => 'Sugerencias de respuesta de WhatsApp',
        'whatsapp_simulacion_prueba'  => 'Simulación de WhatsApp (prueba)',
        'whatsapp_resumen'            => 'Resumen de chat de WhatsApp',
        'whatsapp_aprendizaje'        => 'Aprendizajes del agente de WhatsApp',
        'embeddings_articulos'        => 'Embeddings: indexar catálogo',
        'embeddings_busqueda'         => 'Embeddings: búsqueda',
        'import_excel_articulos'      => 'Importar artículos desde Excel',
        'import_excel_clientes'       => 'Importar clientes desde Excel',
        'import_excel_proveedores'    => 'Importar proveedores desde Excel',
        'import_excel_relaciones'     => 'Importar Excel: relaciones parecidas',
        'import_pdf_articulos'        => 'Importar artículos desde PDF',
        'escaneo_factura_compra'      => 'Escanear factura de compra',
        'validacion_imagen_articulo'  => 'Validar imagen de artículo',
        'validacion_imagen_categoria' => 'Validar imagen de categoría',
        'descripcion_articulo'        => 'Descripción de artículo',
        'ficha_articulo_extraccion'   => 'Ficha de artículo: extracción web',
        'maridaje_extraccion'         => 'Maridaje: extracción web',
        'ficha_producto_extraccion'   => 'Ficha de producto: extracción',
        'ficha_producto_categoria'    => 'Ficha de producto: categoría',
        'paleta_logo'                 => 'Paleta de colores del logo',
        'busqueda_medidas'            => 'Búsqueda de medidas',
        'busqueda_codigo_barras'      => 'Búsqueda por código de barras',
        'busqueda_codigo_barras_off'  => 'Búsqueda por código de barras (Open Food Facts)',
        'actividad_cliente'           => 'Resumen de actividad de clientes',
        'sugerencia_oferta'           => 'Sugerencia de ofertas a clientes',
        'resumen_sugerencia_compra'   => 'Resumen de sugerencia de compra',
        'resumen_sugerencia_stock'    => 'Resumen de sugerencia de stock',
    ];

    /**
     * A qué origen pertenece cada proceso de `serper_usage_events` (columna `process`). Lo que no figura acá es
     * ORIGEN_OTROS. Procesos medidos en el código: `imagenes_<origen>` del motor de asignación de imágenes (origen
     * `asistente`, `seleccion` o `catalogo`), `imagenes` y `ficha_articulo_web` (los dos sólo los llama el asistente),
     * `descripcion_articulo`, `ficha_producto_busqueda`, `medidas_busqueda`, `medidas_scrape` y
     * `serper_resolver_enlaces` (gratis).
     *
     * @var array<string, string>
     */
    const ORIGEN_POR_PROCESO_DE_SERPER = [
        'imagenes_asistente' => self::ORIGEN_ASISTENTE,
        'imagenes'           => self::ORIGEN_ASISTENTE,
        'ficha_articulo_web' => self::ORIGEN_ASISTENTE,
        'imagenes_seleccion' => self::ORIGEN_IMAGENES_LISTADO,
        'imagenes_catalogo'  => self::ORIGEN_IMAGENES_LISTADO,
    ];

    /**
     * El nombre de cada origen de Serper, en el orden en que se devuelven.
     *
     * @var array<string, string>
     */
    const NOMBRES_DE_ORIGEN_DE_SERPER = [
        self::ORIGEN_ASISTENTE        => 'Pedidas al asistente',
        self::ORIGEN_IMAGENES_LISTADO => 'Imágenes automáticas del listado',
        self::ORIGEN_OTROS            => 'Otras funciones',
    ];

    /**
     * El nombre en español de cada proceso de Serper, para la columna «Origen» de la lista de búsquedas.
     *
     * @var array<string, string>
     */
    const NOMBRES_DE_PROCESO_SERPER = [
        'imagenes_asistente'      => 'Imagen pedida al asistente',
        'imagenes'                => 'Búsqueda de imagen del asistente',
        'ficha_articulo_web'      => 'Ficha web de un artículo (asistente)',
        'imagenes_seleccion'      => 'Imágenes automáticas (selección del listado)',
        'imagenes_catalogo'       => 'Imágenes automáticas (todo el catálogo)',
        'descripcion_articulo'    => 'Generar descripción con IA',
        'ficha_producto_busqueda' => 'Ficha de producto',
        'medidas_busqueda'        => 'Búsqueda de medidas',
        'medidas_scrape'          => 'Lectura de medidas en una página',
        'serper_resolver_enlaces' => 'Abrir enlaces (gratis)',
    ];

    /**
     * Arma el detalle del consumo del dueño en un período (el contrato está en el docblock de la clase).
     *
     * El período que no sea `YYYY-MM` válido, o que no esté entre los seis disponibles, se resuelve al mes actual:
     * se degrada en vez de dar 422 (el repo valida en el front y no usa `$request->validate()`).
     *
     * @param  \App\Models\User  $owner  El dueño (quien llama ya resolvió a un empleado a su dueño).
     * @param  string|null  $periodo  `YYYY-MM` pedido; null o inválido = el mes actual.
     * @param  int  $pagina_busquedas  Página de la lista de búsquedas de Serper (desde 1).
     * @return array  La respuesta del endpoint.
     */
    public static function detail_for($owner, $periodo, $pagina_busquedas)
    {
        $periodos_disponibles = self::periodos_disponibles();
        $periodo = self::periodo_valido($periodo, $periodos_disponibles);
        $es_mes_actual = $periodo === TopeDeTokensHelper::periodo_actual();

        list($desde, $hasta) = TopeDeTokensHelper::rango_del_periodo($periodo);

        /* La única consulta de tokens: la misma que usa el corte, agrupada por proceso. */
        $desglose = TopeDeTokensHelper::desglose_de_tokens($owner, $desde, $hasta);
        $costos_disponibles = $desglose['costos_disponibles'];

        $tokens_del_asistente = self::rubro_de_tokens($desglose['procesos'], TopeDeTokensHelper::RUBRO_ASISTENTE, $costos_disponibles);
        $tokens_de_whatsapp = self::rubro_de_tokens($desglose['procesos'], TopeDeTokensHelper::RUBRO_WHATSAPP, $costos_disponibles);
        $embeddings = self::embeddings($desglose['procesos'], $costos_disponibles);

        $busquedas = self::busquedas($owner, $desde, $hasta, $pagina_busquedas);
        $imagenes = self::imagenes($owner, $periodo, $desde, $hasta);

        return [
            'periodo'              => $periodo,
            'es_mes_actual'        => $es_mes_actual,
            'periodos_disponibles' => $periodos_disponibles,
            'costos_disponibles'   => $costos_disponibles,
            'plan'                 => self::plan($owner, $periodo, $es_mes_actual, $costos_disponibles),
            'rubros'               => [
                ['clave' => TopeDeTokensHelper::RUBRO_ASISTENTE, 'nombre' => 'Asistente personal', 'costo_usd' => $tokens_del_asistente['costo_usd']],
                ['clave' => TopeDeTokensHelper::RUBRO_WHATSAPP, 'nombre' => 'Agente de WhatsApp', 'costo_usd' => $tokens_de_whatsapp['costo_usd']],
                ['clave' => TopeDeTokensHelper::RUBRO_EMBEDDINGS, 'nombre' => 'Embeddings de artículos', 'costo_usd' => $embeddings['costo_usd']],
                ['clave' => 'busquedas', 'nombre' => 'Búsquedas en internet', 'costo_usd' => $busquedas['costo_usd']],
                ['clave' => 'imagenes', 'nombre' => 'Imágenes generadas', 'costo_usd' => $imagenes['costo_usd']],
            ],
            'tokens'               => [
                TopeDeTokensHelper::RUBRO_ASISTENTE => $tokens_del_asistente,
                TopeDeTokensHelper::RUBRO_WHATSAPP  => $tokens_de_whatsapp,
            ],
            'embeddings'           => $embeddings,
            'busquedas'            => $busquedas,
            'imagenes'             => $imagenes,
        ];
    }

    /**
     * El nombre en español de un proceso de IA. Uno que todavía no está en la lista no rompe: su código con los
     * guiones bajos como espacios y la primera letra en mayúscula («algo_nuevo» → «Algo nuevo»).
     *
     * @param  string|null  $proceso
     * @return string
     */
    public static function nombre_de_proceso($proceso)
    {
        $proceso = trim((string) $proceso);

        if ($proceso === '') {

            return '(sin acción)';
        }

        if (isset(self::NOMBRES_DE_PROCESO[$proceso])) {

            return self::NOMBRES_DE_PROCESO[$proceso];
        }

        return ucfirst(str_replace('_', ' ', $proceso));
    }

    /**
     * Los meses que se pueden consultar: el actual y los cinco anteriores, `YYYY-MM`, del más nuevo al más viejo.
     *
     * @return array<int, string>
     */
    protected static function periodos_disponibles()
    {
        $periodos = [];
        $mes = Carbon::now()->startOfMonth();

        for ($i = 0; $i < self::MESES_DISPONIBLES; $i++) {
            $periodos[] = $mes->copy()->subMonthsNoOverflow($i)->format('Y-m');
        }

        return $periodos;
    }

    /**
     * El período pedido si tiene el formato `YYYY-MM` y está entre los disponibles; si no, el mes actual.
     *
     * @param  mixed  $periodo
     * @param  array  $disponibles
     * @return string
     */
    protected static function periodo_valido($periodo, array $disponibles)
    {
        if (is_string($periodo) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodo) === 1 && in_array($periodo, $disponibles, true)) {

            return $periodo;
        }

        return TopeDeTokensHelper::periodo_actual();
    }

    /**
     * El saldo del plan del período: saldo, gastado, restante, porcentaje y si se superó.
     *
     * El saldo es el tope de HOY y sólo se informa en el mes actual: no hay historia del plan y compararlo contra un
     * mes viejo mentiría. `gastado_usd` es gasto_del_periodo(), el mismo número que corta al agente, y es null si el
     * dueño no tiene tabla de precios (no se puede costear). El porcentaje es el de mi-consumo-ia
     * (porcentaje_del_plan(): para abajo, de 0 a 100).
     *
     * @param  \App\Models\User  $owner
     * @param  string  $periodo
     * @param  bool  $es_mes_actual
     * @param  bool  $costos_disponibles
     * @return array
     */
    protected static function plan($owner, $periodo, $es_mes_actual, $costos_disponibles)
    {
        $saldo = $es_mes_actual ? TopeDeTokensHelper::tope_de_gasto_vigente($owner) : null;
        $gastado = $costos_disponibles ? TopeDeTokensHelper::gasto_del_periodo($owner, $periodo) : null;
        $tiene_saldo_y_gasto = ! is_null($saldo) && ! is_null($gastado);

        return [
            'nombre'       => is_null($owner->plan_ia_nombre) ? null : (string) $owner->plan_ia_nombre,
            'saldo_usd'    => $saldo,
            'gastado_usd'  => $gastado,
            'restante_usd' => $tiene_saldo_y_gasto ? round(max(0.0, $saldo - $gastado), 6) : null,
            'porcentaje'   => $tiene_saldo_y_gasto
                ? TopeDeTokensHelper::porcentaje_del_plan(['consumo_usd' => $gastado, 'tope_usd' => $saldo])
                : null,
            'supero'       => $tiene_saldo_y_gasto && $gastado >= $saldo,
        ];
    }

    /**
     * Tokens, costo y procesos (con nombre en español) de un rubro de tokens (asistente o agente de WhatsApp), de
     * mayor a menor cantidad de tokens.
     *
     * @param  array  $procesos  `desglose_de_tokens()['procesos']`.
     * @param  string  $rubro  Una de TopeDeTokensHelper::RUBRO_*.
     * @param  bool  $costos_disponibles  Si el dueño tiene tabla de precios; si no, los costos van null.
     * @return array{tokens: int, costo_usd: float|null, procesos: array}
     */
    protected static function rubro_de_tokens(array $procesos, $rubro, $costos_disponibles)
    {
        $lista = [];
        $tokens = 0;
        $costo = 0.0;

        foreach ($procesos as $proceso => $datos) {
            if (TopeDeTokensHelper::rubro_de_proceso($proceso) !== $rubro) {
                continue;
            }

            $tokens += $datos['tokens'];
            $costo += (float) $datos['costo_usd'];

            $lista[] = [
                'proceso'   => (string) $proceso,
                'nombre'    => self::nombre_de_proceso($proceso),
                'tokens'    => $datos['tokens'],
                'costo_usd' => $datos['costo_usd'],
            ];
        }

        usort($lista, function ($a, $b) {
            return $b['tokens'] <=> $a['tokens'];
        });

        return [
            'tokens'    => $tokens,
            'costo_usd' => $costos_disponibles ? round($costo, 6) : null,
            'procesos'  => $lista,
        ];
    }

    /**
     * Los embeddings del dueño: total y la separación entre indexar el catálogo (`embeddings_articulos`) y buscar
     * (`embeddings_busqueda`). Un proceso `embeddings_*` que todavía no tenga lugar propio suma en el total.
     *
     * @param  array  $procesos  `desglose_de_tokens()['procesos']`.
     * @param  bool  $costos_disponibles  Si el dueño tiene tabla de precios; si no, los costos van null.
     * @return array{tokens: int, costo_usd: float|null, indexar: array, busqueda: array}
     */
    protected static function embeddings(array $procesos, $costos_disponibles)
    {
        $total = self::rubro_de_tokens($procesos, TopeDeTokensHelper::RUBRO_EMBEDDINGS, $costos_disponibles);
        $por_proceso = [];

        foreach ($total['procesos'] as $proceso) {
            $por_proceso[$proceso['proceso']] = ['tokens' => $proceso['tokens'], 'costo_usd' => $proceso['costo_usd']];
        }

        $vacio = ['tokens' => 0, 'costo_usd' => $costos_disponibles ? 0.0 : null];

        return [
            'tokens'    => $total['tokens'],
            'costo_usd' => $total['costo_usd'],
            'indexar'   => isset($por_proceso['embeddings_articulos']) ? $por_proceso['embeddings_articulos'] : $vacio,
            'busqueda'  => isset($por_proceso['embeddings_busqueda']) ? $por_proceso['embeddings_busqueda'] : $vacio,
        ];
    }

    /**
     * Las búsquedas de Serper del dueño en el rango: consultas cobradas y su costo, el desglose por origen y la lista
     * paginada de TODAS las filas (también las que no se cobran: fallidas y enlaces gratis). La regla de «consulta
     * cobrada» es SerperUsageService::SQL_CONSULTAS_COBRADAS, la misma que mide el corte. Nunca lanza: ante un error
     * devuelve las secciones vacías y deja un warning (misma regla que el gasto).
     *
     * @param  \App\Models\User  $owner
     * @param  \Carbon\Carbon  $desde
     * @param  \Carbon\Carbon  $hasta
     * @param  int  $pagina  Página pedida (se acota a la última).
     * @return array
     */
    protected static function busquedas($owner, Carbon $desde, Carbon $hasta, $pagina)
    {
        $usd_por_consulta_conocido = ! is_null(TopeDeTokensHelper::costo_de_serper($owner, $desde, $hasta));
        $por_origen = [];

        foreach (self::NOMBRES_DE_ORIGEN_DE_SERPER as $clave => $nombre) {
            $por_origen[$clave] = ['clave' => $clave, 'nombre' => $nombre, 'consultas_cobradas' => 0, 'costo_usd' => null];
        }

        $respuesta = [
            'consultas_cobradas' => 0,
            'costo_usd'          => null,
            'por_origen'         => array_values($por_origen),
            'lista'              => ['data' => [], 'pagina' => 1, 'ultima_pagina' => 1, 'total' => 0],
        ];

        try {
            $base = SerperUsageEvent::where('user_id', (int) $owner->id)->whereBetween('occurred_at', [$desde, $hasta]);

            /* Consultas cobradas por proceso, y de ahí por origen. */
            $filas_por_proceso = (clone $base)
                ->groupBy('process')
                ->selectRaw('process, COALESCE(SUM(' . SerperUsageService::SQL_CONSULTAS_COBRADAS . '), 0) as consultas')
                ->get();

            $consultas_cobradas = 0.0;

            foreach ($filas_por_proceso as $fila) {
                $origen = self::origen_de_serper($fila->process);
                $por_origen[$origen]['consultas_cobradas'] += (float) $fila->consultas;
                $consultas_cobradas += (float) $fila->consultas;
            }

            /* El costo sale de costo_de_serper (consultas × precio), una sola vez; los orígenes, con el mismo precio. */
            $costo_total = TopeDeTokensHelper::costo_de_serper($owner, $desde, $hasta);
            $usd_por_consulta = ($consultas_cobradas > 0 && ! is_null($costo_total)) ? $costo_total / $consultas_cobradas : null;

            foreach ($por_origen as $clave => $origen) {
                $por_origen[$clave]['costo_usd'] = self::costo_por_consultas($origen['consultas_cobradas'], $usd_por_consulta, $usd_por_consulta_conocido, $costo_total);
                $por_origen[$clave]['consultas_cobradas'] = self::numero_limpio($origen['consultas_cobradas']);
            }

            $total = (int) (clone $base)->count();
            $ultima_pagina = max(1, (int) ceil($total / self::BUSQUEDAS_POR_PAGINA));
            $pagina = min(max(1, (int) $pagina), $ultima_pagina);

            $eventos = (clone $base)
                ->orderBy('occurred_at', 'desc')
                ->orderBy('id', 'desc')
                ->skip(($pagina - 1) * self::BUSQUEDAS_POR_PAGINA)
                ->take(self::BUSQUEDAS_POR_PAGINA)
                ->selectRaw('occurred_at, auth_user_name, query, process, ok, ' . SerperUsageService::SQL_CONSULTAS_COBRADAS . ' as consultas_cobradas')
                ->get();

            $data = [];

            foreach ($eventos as $evento) {
                $data[] = [
                    'fecha'              => $evento->occurred_at->toIso8601String(),
                    'persona'            => is_null($evento->auth_user_name) ? null : (string) $evento->auth_user_name,
                    'consulta'           => (string) $evento->query,
                    'origen'             => self::origen_de_serper($evento->process),
                    'origen_nombre'      => self::nombre_de_proceso_de_serper($evento->process),
                    'consultas_cobradas' => self::numero_limpio((float) $evento->consultas_cobradas),
                    'ok'                 => (bool) $evento->ok,
                ];
            }

            $respuesta = [
                'consultas_cobradas' => self::numero_limpio($consultas_cobradas),
                'costo_usd'          => is_null($costo_total) ? null : round($costo_total, 6),
                'por_origen'         => array_values($por_origen),
                'lista'              => ['data' => $data, 'pagina' => $pagina, 'ultima_pagina' => $ultima_pagina, 'total' => $total],
            ];
        } catch (\Throwable $e) {
            Log::warning('PlanUsageDetailHelper: no se pudieron leer las búsquedas de Serper; se muestran vacías.', [
                'owner_id' => (int) $owner->id,
                'error'    => get_class($e),
            ]);
        }

        return $respuesta;
    }

    /**
     * El costo de un origen de Serper: sus consultas por el precio por consulta (que no sale de acá: sólo el
     * resultado). null si no hay precio. Con 0 consultas cobradas y precio conocido es 0.
     *
     * @param  float  $consultas  Consultas cobradas del origen.
     * @param  float|null  $usd_por_consulta  Precio derivado del costo total (null si no hubo consultas o no hay precio).
     * @param  bool  $precio_conocido  Si el admin mandó el precio.
     * @param  float|null  $costo_total  Costo de todas las consultas del rango (null sin precio).
     * @return float|null
     */
    protected static function costo_por_consultas($consultas, $usd_por_consulta, $precio_conocido, $costo_total)
    {
        if (! $precio_conocido || is_null($costo_total)) {

            return null;
        }

        if ($consultas <= 0 || is_null($usd_por_consulta)) {

            return 0.0;
        }

        return round($consultas * $usd_por_consulta, 6);
    }

    /**
     * Las imágenes generadas del período: cantidad y costo de las que tienen consumo registrado en ese período (la
     * misma condición que TopeDeTokensHelper::gasto_de_imagenes()), y la lista (las más nuevas primero, hasta 50)
     * con esas más las creadas en el período sin consumo informado (fallidas, pendientes: «Sin cargo»).
     * Nunca lanza.
     *
     * @param  \App\Models\User  $owner
     * @param  string  $periodo
     * @param  \Carbon\Carbon  $desde
     * @param  \Carbon\Carbon  $hasta
     * @return array{cantidad: int, costo_usd: float, lista: array}
     */
    protected static function imagenes($owner, $periodo, Carbon $desde, Carbon $hasta)
    {
        $respuesta = ['cantidad' => 0, 'costo_usd' => 0.0, 'lista' => []];

        try {
            $con_consumo = DB::table('ia_imagen_pedidos')
                ->where('user_id', (int) $owner->id)
                ->whereNotNull('consumo_registrado_en')
                ->where('consumo_periodo', $periodo);

            $cantidad = (int) (clone $con_consumo)->count();

            $pedidos = IaImagenPedido::where('user_id', (int) $owner->id)
                ->where(function ($consulta) use ($periodo, $desde, $hasta) {
                    $consulta->where(function ($con) use ($periodo) {
                        $con->whereNotNull('consumo_registrado_en')->where('consumo_periodo', $periodo);
                    })->orWhere(function ($sin) use ($desde, $hasta) {
                        $sin->whereNull('consumo_registrado_en')->whereBetween('created_at', [$desde, $hasta]);
                    });
                })
                ->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc')
                ->take(self::MAXIMO_DE_IMAGENES)
                ->get();

            $lista = [];

            foreach ($pedidos as $pedido) {
                $lista[] = [
                    'fecha'       => $pedido->created_at->toIso8601String(),
                    'descripcion' => self::recortar((string) $pedido->prompt),
                    'estado'      => (string) $pedido->estado,
                    'costo_usd'   => (is_null($pedido->consumo_registrado_en) || is_null($pedido->costo_usd)) ? null : round((float) $pedido->costo_usd, 6),
                ];
            }

            $respuesta = [
                'cantidad'  => $cantidad,
                'costo_usd' => TopeDeTokensHelper::gasto_de_imagenes($owner, $periodo),
                'lista'     => $lista,
            ];
        } catch (\Throwable $e) {
            Log::warning('PlanUsageDetailHelper: no se pudieron leer las imágenes del período; se muestran vacías.', [
                'owner_id' => (int) $owner->id,
                'error'    => get_class($e),
            ]);
        }

        return $respuesta;
    }

    /**
     * El origen (asistente, imágenes del listado u otros) de un proceso de Serper.
     *
     * @param  string|null  $proceso
     * @return string  Una de ORIGEN_*.
     */
    protected static function origen_de_serper($proceso)
    {
        $proceso = (string) $proceso;

        return isset(self::ORIGEN_POR_PROCESO_DE_SERPER[$proceso]) ? self::ORIGEN_POR_PROCESO_DE_SERPER[$proceso] : self::ORIGEN_OTROS;
    }

    /**
     * El nombre en español de un proceso de Serper (columna «Origen» de la lista); uno desconocido, con su código
     * legible.
     *
     * @param  string|null  $proceso
     * @return string
     */
    protected static function nombre_de_proceso_de_serper($proceso)
    {
        $proceso = (string) $proceso;

        if (isset(self::NOMBRES_DE_PROCESO_SERPER[$proceso])) {

            return self::NOMBRES_DE_PROCESO_SERPER[$proceso];
        }

        return self::nombre_de_proceso($proceso);
    }

    /**
     * Un texto recortado a LARGO_DE_LA_DESCRIPCION caracteres, con puntos suspensivos si se cortó.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function recortar($texto)
    {
        if (mb_strlen($texto) <= self::LARGO_DE_LA_DESCRIPCION) {

            return $texto;
        }

        return mb_substr($texto, 0, self::LARGO_DE_LA_DESCRIPCION) . '…';
    }

    /**
     * Un número de consultas sin «.0» de más: entero si no tiene decimales (una consulta puede valer créditos
     * fraccionarios, ver `credits decimal`), float si los tiene.
     *
     * @param  float  $valor
     * @return int|float
     */
    protected static function numero_limpio($valor)
    {
        return floor($valor) == $valor ? (int) $valor : round($valor, 6);
    }
}
