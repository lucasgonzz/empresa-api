<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\sale\ListadoVentasHelper;
use App\Models\AiConversation;
use App\Models\User;
use Carbon\Carbon;

/**
 * Los permisos de LECTURA del asistente (misión asistente-empleados, 3/12/2026, §D5 del plan).
 *
 * 🔴 QUÉ RESUELVE. Hasta esta misión al asistente sólo entraban el dueño y los administradores, así que
 * las herramientas de lectura (unas treinta) no chequean permiso: quien pregunta ve todo. Con el
 * empleado hablando por WhatsApp, lo que un empleado no ve en la pantalla (ventas, clientes, compras,
 * costos, ventas de días anteriores…) no lo puede sacar preguntándole al asistente. Las ESCRITURAS ya
 * chequean el permiso de la persona; esto cierra las lecturas.
 *
 * Se engancha en `AsistenteIaService::execute_tool_calls()`, antes de despachar la herramienta:
 * `rechazo()` devuelve el motivo o null, y `entrada_sin_costos()` saca las columnas de costo de los
 * campos que una consulta devuelve por defecto.
 *
 * Quién queda afuera de todo esto: el dueño, el administrador (`admin_access`) y un turno sin persona
 * (procesos automáticos). Nada cambia para ellos.
 *
 * Lo que NO se chequea acá (deuda declarada en el plan): los permisos de alcance `*.only_your` y
 * `*.all` (sólo lo suyo, su sucursal), y los días anteriores de las consultas que usan `client.index`.
 *
 * IMPORTANTE: código compatible con PHP 7.4 (sin match, sin nullsafe, sin str_contains ni argumentos nombrados).
 */
class PermisosDeLecturaIaHelper
{
    /**
     * Permiso de ver los costos de los artículos (el slug real; `articles.cost` no existe).
     */
    const PERMISO_COSTO = 'article.cost';

    /** Permiso de ver ventas de días anteriores (sin esto sólo ve las de hoy). */
    const PERMISO_VENTAS_DIAS_ANTERIORES = 'sale.index.previus_days';

    /** Permiso de ver movimientos entre cajas de días anteriores. */
    const PERMISO_CAJAS_DIAS_ANTERIORES = 'movimiento_entre_caja.index.previus_days';

    /**
     * Qué permiso(s) pide cada herramienta de lectura. Alcanza con tener UNO de los slugs. Cada entrada
     * es [slugs que alcanzan, qué ve (para el motivo)]. Una herramienta que no figura acá (ni es
     * genérica) queda libre: ya recorta por persona o no muestra datos sensibles.
     *
     * Sólo están las herramientas que existen en `registro_de_lectura()` (enmienda E2).
     *
     * @var array<string, array{0: array<int, string>, 1: string}>
     */
    const PERMISOS_POR_HERRAMIENTA = [
        // Artículos.
        'consultar_stock_de_articulos'         => [['article.index'], 'artículos'],
        'consultar_stock_por_deposito'         => [['article.index'], 'artículos'],
        'consultar_faltantes'                  => [['article.index'], 'artículos'],
        'consultar_historial_de_articulo'      => [['article.index'], 'artículos'],
        // Misión asistente-diario-20261208 (D1): los movimientos de stock de un artículo.
        'consultar_movimientos_de_stock'       => [['article.index'], 'artículos'],
        'consultar_ofertas_activas'            => [['article.index'], 'artículos'],
        'mostrar_imagenes_de_articulos'        => [['article.index'], 'artículos'],
        'buscar_producto_por_codigo_de_barras' => [['article.index'], 'artículos'],
        'consultar_articulos_sin_rotacion'     => [['article.index'], 'artículos'],
        'contar_articulos_por_filtro'          => [['article.index'], 'artículos'],
        // La agenda del negocio (tareas pendientes).
        'consultar_tareas'                     => [['pending.index'], 'la agenda'],
        'exportar_articulos_excel'             => [['article.excel.export'], 'la exportación de artículos'],
        // Proveedores y compras.
        'consultar_precios_de_proveedores'     => [['provider.index'], 'precios de proveedores'],
        'consultar_proveedores'                => [['provider.index', 'provider_order.index'], 'proveedores'],
        // Misión asistente-diario-20261218 (X1): ver los proveedores borrados pide poder ver proveedores.
        'consultar_proveedores_borrados'       => [['provider.index'], 'proveedores'],
        'consultar_compras_de_un_articulo'     => [['provider_order.index'], 'compras'],
        'consultar_compras_a_un_proveedor'     => [['provider_order.index'], 'compras'],
        'consultar_rendimiento_de_compras'     => [['provider_order.index'], 'compras'],
        // Clientes y sus cuentas corrientes.
        'consultar_clientes'                   => [['client.index'], 'clientes'],
        // El permiso real depende del `tipo` (cliente o proveedor): ver `slugs_de_cuentas_corrientes()`.
        'consultar_cuentas_corrientes'         => [['client.index', 'provider.index'], 'cuentas corrientes'],
        'consultar_actividad_de_un_cliente'    => [['client.index'], 'clientes'],
        'consultar_interesados_en_un_articulo' => [['client.index'], 'clientes'],
        'consultar_ventas_impagas_de_un_cliente' => [['client.index'], 'clientes'],
        'consultar_movimientos_de_cuenta_corriente' => [['client.index'], 'cuentas corrientes'],
        // Ventas.
        'consultar_articulos_mas_vendidos'     => [['sale.index'], 'ventas'],
        'consultar_quien_compro_un_articulo'   => [['sale.index'], 'ventas'],
        'consultar_resumen_de_ventas'          => [['sale.index'], 'ventas'],
        // Misión asistente-diario-20261208 (D6): el Excel de ventas. Además el helper exige ser dueño o administrador (como la pantalla).
        'exportar_ventas_excel'                => [['sale.index'], 'ventas'],
        // Misión asistente-diario-20261214-b (Q1): el pedido a proveedores con lo vendido (mismo permiso que el ranking; sin costos ni precios).
        'exportar_pedido_de_reposicion'        => [['sale.index'], 'ventas'],
        // Misión asistente-diario-20261215 (U1): el Excel de compras, una fila por renglón (sin article.cost sale sin costos: lo resuelve el helper).
        'exportar_compras_excel'               => [['provider_order.index'], 'compras'],
        // Misión asistente-diario-20261209 (J3): verificar cómo quedó una actualización masiva de artículos.
        'consultar_actualizacion_masiva'       => [['article.index'], 'artículos'],
        // Misión asistente-diario-20261216 (T3): equivalentes, descripción completa y vehículos compatibles de un artículo.
        'consultar_equivalentes_y_vehiculos'   => [['article.index'], 'artículos'],
        // Misión asistente-diario-20261223 (AB2): los carritos de la tienda, con el mismo permiso que pide `consultar_datos` para `carts`.
        'consultar_carritos_abiertos'          => [['order.index'], 'la tienda online'],
        // `consultar_permisos_de_empleados` no figura a propósito: sólo la usa el dueño y el helper lo exige él mismo (con su mensaje).
        // Contabilidad.
        'consultar_reporte_contable'           => [['contabilidad.index'], 'contabilidad'],
    ];

    /**
     * Las herramientas genéricas: leen cualquier entidad del esquema y el permiso sale del módulo de
     * la entidad pedida.
     *
     * @var array<int, string>
     */
    const HERRAMIENTAS_GENERICAS = ['consultar_datos', 'resumir_datos'];

    /**
     * Columnas de costo y margen que se rechazan siempre por nombre, además del patrón
     * (`COLUMNAS_DE_COSTO_PATRON`). Es la lista explícita de lo que la revisión pidió cubrir.
     *
     * @var array<int, string>
     */
    const COLUMNAS_DE_COSTO = [
        'cost', 'costo_real', 'cost_in_dollars', 'provider_cost_in_dollars', 'costo_neto_de_vinculacion',
        'costo_mano_de_obra', 'base_margen', 'base_margen_final', 'percentage_gain', 'percentage_gain_blanco',
        'apply_provider_percentage_gain', 'costo_total', 'ganancia_estimada', 'ganancia', 'total_cost',
        'moneda_base_costo',
    ];

    /**
     * Patrón de nombre de columna de costo, ganancia o margen: cubre las que el catálogo de datos
     * (`EsquemaDeDatosIaHelper`, que sale de information_schema) agregue mañana sin que nadie toque esta clase.
     */
    const COLUMNAS_DE_COSTO_PATRON = '/cost|costo|ganancia|margen|percentage_gain/';

    /**
     * Columnas que casan con el patrón pero NO son el costo ni el margen del negocio (un impuesto, el envío
     * que paga el comprador, una casilla de diseño): se dejan pasar.
     *
     * @var array<int, string>
     */
    const COLUMNAS_QUE_NO_SON_COSTO = [
        'retencion_ganancias', 'shipping_cost', 'costo_a_convenir', 'show_total_costs', 'provider_order_extra_cost_id',
    ];

    /**
     * Claves que se sacan de la RESPUESTA del resumen de ventas para quien no ve costos.
     *
     * @var array<int, string>
     */
    const CLAVES_DE_COSTO_DEL_RESUMEN_DE_VENTAS = [
        'costo', 'ganancia', 'sin_costo', 'renglones_sin_costo', 'costo_del_periodo', 'ganancia_del_periodo',
        'renglones_sin_costo_del_periodo', 'vendido_sin_costo_del_periodo', 'aviso_de_orden',
    ];

    /**
     * Claves que se sacan de la RESPUESTA del conteo de artículos por filtro: con un filtro por lista, la
     * muestra por lista trae el `margen` y el `precio` de cada artículo en cada lista, y con los dos se deduce el costo.
     *
     * @var array<int, string>
     */
    const CLAVES_DE_COSTO_DEL_CONTEO_DE_ARTICULOS = ['margen'];

    /**
     * Columnas que son costo o margen SÓLO en una tabla puntual (no se vuelven patrón global): el margen de la
     * lista de precios es `price_types.percentage`, pero `percentage` en otras tablas (un IVA, por ejemplo) no lo es.
     *
     * @var array<string, array<int, string>>
     */
    const COLUMNAS_DE_COSTO_POR_TABLA = [
        'price_types' => ['percentage'],
    ];

    /**
     * Claves que se sacan de la RESPUESTA de los artículos sin rotación para quien no ve costos.
     *
     * @var array<int, string>
     */
    const CLAVES_DE_COSTO_DE_SIN_ROTACION = ['valor_a_costo', 'valor_inmovilizado'];

    /**
     * Las tablas del módulo `ventas` que son movimientos (llevan fecha de operación): sin el permiso de
     * días anteriores sólo se ven las de hoy. Los presupuestos, las hojas de ruta y las tablas de
     * configuración quedan afuera a propósito.
     *
     * @var array<int, string>
     */
    const TABLAS_DE_VENTAS_CON_FECHA = [
        'sales', 'article_sale', 'sale_taxes', 'seller_commissions', 'venta_terminada_commissions',
        'payment_plans', 'payment_plan_cuotas', 'cuotas',
    ];

    /**
     * El motivo por el que la persona del turno no puede usar la herramienta, o null si puede.
     *
     * @param  \App\Models\AiConversation  $conversation  La conversación del turno (`auth_user_id` es la persona).
     * @param  string  $tool  Nombre de la herramienta.
     * @param  array  $input  Lo que pidió el modelo.
     * @return string|null  El texto del motivo (para el `sin_permiso`), o null si no hay rechazo.
     */
    public static function rechazo(AiConversation $conversation, $tool, array $input)
    {
        /** La persona restringida (empleado sin acceso de administrador) o null si puede todo. */
        $persona = self::persona_restringida($conversation);

        if (is_null($persona)) {

            return null;
        }

        $tool = (string) $tool;

        // Herramientas con un permiso propio.
        if (isset(self::PERMISOS_POR_HERRAMIENTA[$tool])) {

            return self::rechazo_de_herramienta($persona, $tool, $input);
        }

        // Herramientas genéricas: el permiso sale de la entidad.
        if (in_array($tool, self::HERRAMIENTAS_GENERICAS, true)) {

            return self::rechazo_de_generica($persona, $tool, $input);
        }

        return null;
    }

    /**
     * Las entradas de una consulta genérica sin las columnas de costo, para quien no puede verlas.
     *
     * 🔴 `consultar_datos` sin `campos` devuelve los campos por defecto de la entidad, y en `article` uno
     * de ellos es `cost`. Sin esto un empleado con `article.index` pero sin `article.cost` vería el costo
     * sin nombrarlo. Se arma una lista explícita de campos igual a la de por defecto menos los costos.
     * Para el dueño, el administrador o quien tiene `article.cost` devuelve el input intacto.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $tool
     * @param  array  $input
     * @return array  El input, con `campos` acotado si hacía falta.
     */
    public static function entrada_sin_costos(AiConversation $conversation, $tool, array $input)
    {
        if ((string) $tool !== 'consultar_datos') {

            return $input;
        }

        $persona = self::persona_restringida($conversation);

        if (is_null($persona) || PermisosIaHelper::puede($persona, self::PERMISO_COSTO)) {

            return $input;
        }

        // Con campos explícitos no hay nada que acotar: si nombran un costo, `rechazo()` ya cortó.
        if (!empty($input['campos']) && is_array($input['campos'])) {

            return $input;
        }

        $declaracion = EsquemaDeDatosIaHelper::declaracion(isset($input['entidad']) ? (string) $input['entidad'] : '');

        if (is_null($declaracion) || empty($declaracion['campos_por_defecto'])) {

            return $input;
        }

        /** Campos por defecto menos las columnas de costo. */
        $campos = [];

        foreach ($declaracion['campos_por_defecto'] as $campo) {

            if (!self::es_columna_de_costo($campo, (string) $declaracion['tabla'])) {

                $campos[] = $campo;
            }
        }

        if (count($campos) !== count($declaracion['campos_por_defecto'])) {

            $input['campos'] = $campos;
        }

        return $input;
    }

    /**
     * La persona del turno cuando NO es dueño ni administrador, o null si puede todo (dueño,
     * administrador o turno sin persona).
     *
     * @param  \App\Models\AiConversation  $conversation
     * @return \App\Models\User|null
     */
    protected static function persona_restringida(AiConversation $conversation)
    {
        if (empty($conversation->auth_user_id)) {

            return null;
        }

        /** Quien escribe: el dueño o uno de sus empleados. */
        $persona = User::find((int) $conversation->auth_user_id);

        if (is_null($persona) || PermisosIaHelper::es_admin($persona)) {

            return null;
        }

        return $persona;
    }

    /**
     * true si la persona tiene alguno de los slugs.
     *
     * @param  \App\Models\User  $persona
     * @param  array<int, string>  $slugs
     * @return bool
     */
    protected static function tiene_alguno(User $persona, array $slugs)
    {
        foreach ($slugs as $slug) {

            if (PermisosIaHelper::puede($persona, $slug)) {

                return true;
            }
        }

        return false;
    }

    /**
     * El rechazo de una herramienta con permiso propio: primero el de ver, después costos y días
     * anteriores.
     *
     * @param  \App\Models\User  $persona
     * @param  string  $tool
     * @param  array  $input
     * @return string|null
     */
    protected static function rechazo_de_herramienta(User $persona, $tool, array $input)
    {
        $regla = self::PERMISOS_POR_HERRAMIENTA[$tool];

        /** Slugs que alcanzan: los de la tabla, salvo en las cuentas corrientes, donde manda el `tipo`. */
        $slugs = $tool === 'consultar_cuentas_corrientes' ? self::slugs_de_cuentas_corrientes($input) : $regla[0];

        if (!self::tiene_alguno($persona, $slugs)) {

            return PermisosIaHelper::mensaje_sin_permiso_de_lectura($regla[1]);
        }

        // Contar artículos por costo o margen también muestra el costo: se pide el mismo permiso.
        if ($tool === 'contar_articulos_por_filtro'
            && !PermisosIaHelper::puede($persona, self::PERMISO_COSTO)
            && self::nombra_un_costo($input)) {

            return PermisosIaHelper::mensaje_sin_permiso_de_lectura('los costos ni los márgenes');
        }

        // El resumen de ventas con ganancia o margen pide el permiso de costos.
        if ($tool === 'consultar_resumen_de_ventas'
            && !PermisosIaHelper::puede($persona, self::PERMISO_COSTO)
            && self::pide_ganancia_o_margen($input)) {

            return PermisosIaHelper::mensaje_sin_permiso_de_lectura('los costos ni los márgenes');
        }

        return self::rechazo_de_dias_de_herramienta($persona, $tool, $input);
    }

    /**
     * Los slugs que alcanzan para leer una cuenta corriente: los de clientes si el `tipo` es cliente, los de
     * proveedores si es proveedor, y cualquiera de los dos si no se sabe.
     *
     * @param  array  $input
     * @return array<int, string>
     */
    protected static function slugs_de_cuentas_corrientes(array $input)
    {
        $tipo = isset($input['tipo']) ? mb_strtolower(trim((string) $input['tipo'])) : '';

        if ($tipo === 'cliente') {

            return ['client.index'];
        }

        if ($tipo === 'proveedor') {

            return ['provider.index'];
        }

        return ['client.index', 'provider.index'];
    }

    /**
     * true si el resumen de ventas pide ordenar por ganancia o margen.
     *
     * @param  array  $input
     * @return bool
     */
    protected static function pide_ganancia_o_margen(array $input)
    {
        /** Lo que se ordena, en minúsculas. */
        $orden = isset($input['orden']) && is_string($input['orden']) ? mb_strtolower(trim($input['orden'])) : '';

        return in_array($orden, ['ganancia', 'margen'], true);
    }

    /**
     * La regla de días anteriores de las tres herramientas de ventas que miran un rango de fechas.
     * Sólo corre después de haber comprobado `sale.index`.
     *
     * @param  \App\Models\User  $persona
     * @param  string  $tool
     * @param  array  $input
     * @return string|null
     */
    protected static function rechazo_de_dias_de_herramienta(User $persona, $tool, array $input)
    {
        if (!in_array($tool, ['consultar_resumen_de_ventas', 'consultar_articulos_mas_vendidos', 'consultar_quien_compro_un_articulo'], true)) {

            return null;
        }

        if (!ListadoVentasHelper::solo_hoy_permitido($persona)) {

            return null;
        }

        /*
         * Quién compró un artículo: con `dias` (o sin fechas, que es toda la historia) se rechaza siempre. Misión
         * asistente-diario-20261208 (I2): también acepta `desde` y `hasta`, y con los dos en hoy NO se rechaza (igual que el
         * resumen y los más vendidos): «¿quién vendió cemento hoy?» no se podía pedir y el asistente tenía que usar «últimos 7 días».
         */
        // Resumen, más vendidos y quién compró: los dos extremos tienen que ser hoy.
        $hoy = Carbon::today()->toDateString();

        // La misma normalización que usa la consulta (una fecha con hora cuenta como su día; lo que no se entiende queda en null y se rechaza).
        $desde = \App\Http\Controllers\Helpers\ConsultasSistemaIaHelper::fecha_del_rango(isset($input['desde']) ? $input['desde'] : '');
        $hasta = \App\Http\Controllers\Helpers\ConsultasSistemaIaHelper::fecha_del_rango(isset($input['hasta']) ? $input['hasta'] : '');

        if ($desde === $hoy && $hasta === $hoy) {

            return null;
        }

        return PermisosIaHelper::mensaje_sin_permiso_de_dias_anteriores('ventas');
    }

    /**
     * El rechazo de `consultar_datos` y `resumir_datos`: permiso del módulo de la entidad, costos y
     * días anteriores.
     *
     * @param  \App\Models\User  $persona
     * @param  string  $tool
     * @param  array  $input
     * @return string|null
     */
    protected static function rechazo_de_generica(User $persona, $tool, array $input)
    {
        $entidad = isset($input['entidad']) ? trim((string) $input['entidad']) : '';

        $declaracion = EsquemaDeDatosIaHelper::declaracion($entidad);

        // Una entidad que no existe la contesta el handler con su propio error.
        if (is_null($declaracion)) {

            return null;
        }

        $tabla = (string) $declaracion['tabla'];

        /** Slug que alcanza para ver la entidad, o null si es sólo del dueño o un administrador. */
        $slug = self::slug_de_la_entidad($declaracion);

        if (is_null($slug) || !PermisosIaHelper::puede($persona, $slug)) {

            return PermisosIaHelper::mensaje_sin_permiso_de_lectura(self::que_es_la_entidad($declaracion));
        }

        // Costos: ninguna columna de costo en campos, filtros, orden, agrupación ni métricas.
        if (!PermisosIaHelper::puede($persona, self::PERMISO_COSTO) && self::nombra_un_costo($input)) {

            return PermisosIaHelper::mensaje_sin_permiso_de_lectura('los costos ni los márgenes');
        }

        // Días anteriores de ventas.
        if (in_array($tabla, self::TABLAS_DE_VENTAS_CON_FECHA, true)
            && ListadoVentasHelper::solo_hoy_permitido($persona)
            && !self::acota_a_hoy($declaracion, $input)) {

            return PermisosIaHelper::mensaje_sin_permiso_de_dias_anteriores('ventas');
        }

        // Días anteriores de movimientos entre cajas.
        if ($tabla === 'movimiento_entre_cajas'
            && !PermisosIaHelper::puede($persona, self::PERMISO_CAJAS_DIAS_ANTERIORES)
            && !self::acota_a_hoy($declaracion, $input)) {

            return PermisosIaHelper::mensaje_sin_permiso_de_dias_anteriores('movimientos entre cajas');
        }

        return null;
    }

    /**
     * El slug que alcanza para ver una entidad, según su módulo (y su tabla, cuando el módulo mezcla
     * permisos). Null para configuración, stock y todo módulo sin permiso propio: sólo el dueño o un
     * administrador.
     *
     * @param  array  $declaracion  La declaración de la entidad (`EsquemaDeDatosIaHelper::declaracion`).
     * @return string|null
     */
    protected static function slug_de_la_entidad(array $declaracion)
    {
        $modulo = isset($declaracion['modulo']) ? (string) $declaracion['modulo'] : 'otros';
        $tabla = (string) $declaracion['tabla'];

        switch ($modulo) {
            case 'articulos':
                return 'article.index';

            case 'ventas':
                if (in_array($tabla, ['budgets', 'article_budget'], true)) {

                    return 'budget.index';
                }

                return $tabla === 'road_maps' ? 'road_map.index' : 'sale.index';

            case 'clientes':
                return 'client.index';

            case 'proveedores y compras':
                return $tabla === 'providers' ? 'provider.index' : 'provider_order.index';

            case 'caja y tesoreria':
                return $tabla === 'cheques' ? 'reportes.cheques' : 'caja.index';

            case 'gastos':
                return 'expense.index';

            case 'agenda':
                return 'pending.index';

            case 'tienda online':
                return $tabla === 'buyers' ? 'buyer.index' : 'order.index';

            case 'facturacion':
                return 'comprobantes.index';

            case 'produccion':
                return 'produccion.index';
        }

        return null;
    }

    /**
     * Cómo se nombra la entidad en el motivo del rechazo.
     *
     * @param  array  $declaracion
     * @return string
     */
    protected static function que_es_la_entidad(array $declaracion)
    {
        return !empty($declaracion['etiqueta']) ? (string) $declaracion['etiqueta'] : 'esos datos';
    }

    /**
     * true si el pedido nombra una columna de costo en campos, filtros, orden, agrupación o métricas.
     *
     * @param  array  $input
     * @return bool
     */
    protected static function nombra_un_costo(array $input)
    {
        /** Todos los nombres de campo que el pedido menciona. */
        $nombres = [];

        if (!empty($input['campos']) && is_array($input['campos'])) {

            foreach ($input['campos'] as $campo) {

                $nombres[] = $campo;
            }
        }

        foreach (['filtros', 'agrupar_por', 'metricas'] as $lista) {

            if (empty($input[$lista]) || !is_array($input[$lista])) {

                continue;
            }

            foreach ($input[$lista] as $item) {

                if (is_array($item) && isset($item['campo'])) {

                    $nombres[] = $item['campo'];
                }
            }
        }

        if (!empty($input['orden']) && is_array($input['orden'])) {

            foreach (['campo', 'por'] as $clave) {

                if (isset($input['orden'][$clave])) {

                    $nombres[] = $input['orden'][$clave];
                }
            }
        }

        /** Tabla de la entidad pedida (para las columnas que son costo sólo en una tabla). */
        $declaracion = isset($input['entidad']) ? EsquemaDeDatosIaHelper::declaracion((string) $input['entidad']) : null;
        $tabla = is_null($declaracion) ? null : (string) $declaracion['tabla'];

        foreach ($nombres as $nombre) {

            if (is_string($nombre) && self::es_columna_de_costo($nombre, $tabla)) {

                return true;
            }
        }

        return false;
    }

    /**
     * true si el nombre es una columna de costo, ganancia o margen: está en la lista explícita o casa con el
     * patrón por nombre, salvo las excepciones declaradas. Acepta alias de métrica (`suma_cost`).
     *
     * @param  string  $nombre  Nombre de columna o alias de métrica.
     * @param  string|null  $tabla  Tabla de la entidad, para las columnas que son costo sólo ahí (`price_types.percentage`).
     * @return bool
     */
    public static function es_columna_de_costo($nombre, $tabla = null)
    {
        /** El nombre en minúsculas y sin el prefijo del alias de una métrica (suma_, promedio_…). */
        $completo = mb_strtolower(trim((string) $nombre));
        $base = preg_replace('/^(suma|promedio|minimo|maximo)_/', '', $completo);

        foreach ([$completo, $base] as $candidato) {

            if (!is_null($tabla) && isset(self::COLUMNAS_DE_COSTO_POR_TABLA[$tabla])
                && in_array($candidato, self::COLUMNAS_DE_COSTO_POR_TABLA[$tabla], true)) {

                return true;
            }

            if (in_array($candidato, self::COLUMNAS_QUE_NO_SON_COSTO, true)) {

                return false;
            }

            if (in_array($candidato, self::COLUMNAS_DE_COSTO, true) || preg_match(self::COLUMNAS_DE_COSTO_PATRON, $candidato)) {

                return true;
            }
        }

        return false;
    }

    /**
     * Saca de la respuesta de una herramienta lo que muestra costo o ganancia, para el empleado que no tiene
     * `article.cost` (recorte en lugar de rechazo: el resto de la respuesta le corresponde). Para el dueño, un
     * administrador, quien tiene `article.cost` o una herramienta sin costos devuelve los datos intactos.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $tool
     * @param  mixed  $datos  Lo que devolvió el handler.
     * @return mixed
     */
    public static function recortar_costos(AiConversation $conversation, $tool, $datos)
    {
        if (!is_array($datos)) {

            return $datos;
        }

        /** Claves a sacar según la herramienta. */
        $claves = [];

        if ((string) $tool === 'consultar_resumen_de_ventas') {

            $claves = self::CLAVES_DE_COSTO_DEL_RESUMEN_DE_VENTAS;

        } elseif ((string) $tool === 'contar_articulos_por_filtro') {

            $claves = self::CLAVES_DE_COSTO_DEL_CONTEO_DE_ARTICULOS;

        } elseif ((string) $tool === 'consultar_articulos_sin_rotacion') {

            $claves = self::CLAVES_DE_COSTO_DE_SIN_ROTACION;

        } else {

            return $datos;
        }

        $persona = self::persona_restringida($conversation);

        if (is_null($persona) || PermisosIaHelper::puede($persona, self::PERMISO_COSTO)) {

            return $datos;
        }

        return self::sin_claves($datos, $claves);
    }

    /**
     * Saca de una consulta vacía la OTRA entidad que la persona del turno no puede leer: `clientes_que_coinciden` de
     * `consultar_proveedores` sin `client.index`, y `proveedores_que_coinciden` de `consultar_clientes` sin `provider.index`.
     * También quita de la nota la mención a esa clave. El dueño y el administrador no pierden nada.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $tool
     * @param  mixed  $datos  Lo que devolvió el handler.
     * @return mixed
     */
    public static function recortar_otra_entidad(AiConversation $conversation, $tool, $datos)
    {
        if (! is_array($datos)) {

            return $datos;
        }

        if ((string) $tool === 'consultar_proveedores') {

            $clave = 'clientes_que_coinciden';
            $slug  = 'client.index';

        } elseif ((string) $tool === 'consultar_clientes') {

            $clave = 'proveedores_que_coinciden';
            $slug  = 'provider.index';

        } else {

            return $datos;
        }

        $persona = self::persona_restringida($conversation);

        if (is_null($persona) || PermisosIaHelper::puede($persona, $slug)) {

            return $datos;
        }

        unset($datos[$clave]);

        foreach (['nota', 'nota_de_la_otra_entidad'] as $campo_de_nota) {

            if (isset($datos[$campo_de_nota]) && is_string($datos[$campo_de_nota])) {
                $datos[$campo_de_nota] = str_replace(' y ' . $clave, '', $datos[$campo_de_nota]);
            }
        }

        return $datos;
    }

    /**
     * La estructura sin esas claves, a cualquier profundidad.
     *
     * @param  array  $datos
     * @param  array<int, string>  $claves
     * @return array
     */
    protected static function sin_claves(array $datos, array $claves)
    {
        $limpio = [];

        foreach ($datos as $clave => $valor) {

            if (is_string($clave) && in_array($clave, $claves, true)) {

                continue;
            }

            $limpio[$clave] = is_array($valor) ? self::sin_claves($valor, $claves) : $valor;
        }

        return $limpio;
    }

    /**
     * true si la persona del turno es un empleado sin acceso de administrador (la que el gate restringe).
     * Lo usa el prompt para no mostrarle la memoria privada del dueño.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @return bool
     */
    public static function es_persona_restringida(AiConversation $conversation)
    {
        return !is_null(self::persona_restringida($conversation));
    }

    /**
     * true si los filtros dejan sólo el día de hoy (o de hoy en adelante) sobre el campo de fecha de la
     * entidad: `igual hoy` o `desde hoy`. El campo es `created_at`, salvo el renglón de venta, que usa
     * `fecha_venta` (la fecha de la venta). Si la entidad no declara ese campo, no se puede acotar.
     *
     * @param  array  $declaracion
     * @param  array  $input
     * @return bool
     */
    protected static function acota_a_hoy(array $declaracion, array $input)
    {
        /** Campo de fecha de la operación. */
        $campo_fecha = (string) $declaracion['tabla'] === 'article_sale' ? 'fecha_venta' : 'created_at';

        if (empty($declaracion['campos'][$campo_fecha]) || empty($input['filtros']) || !is_array($input['filtros'])) {

            return false;
        }

        $hoy = Carbon::today()->toDateString();

        foreach ($input['filtros'] as $filtro) {

            if (!is_array($filtro) || !isset($filtro['campo'], $filtro['operador'], $filtro['valor'])) {

                continue;
            }

            if ((string) $filtro['campo'] !== $campo_fecha) {

                continue;
            }

            /** Día pedido, sin la hora. */
            $dia = substr(trim((string) $filtro['valor']), 0, 10);

            // Una fecha mal escrita no acota nada.
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia)) {

                continue;
            }

            if ($filtro['operador'] === 'igual' && $dia === $hoy) {

                return true;
            }

            // "Desde hoy" (o desde un día futuro) no deja ver nada anterior.
            if ($filtro['operador'] === 'desde' && $dia >= $hoy) {

                return true;
            }
        }

        return false;
    }
}
