<?php

namespace App\Http\Controllers\Helpers\contabilidad;

use App\Http\Controllers\Helpers\NotaCreditoHelper;
use App\Http\Controllers\Helpers\Afip\AfipWsHelper;
use App\Http\Controllers\Helpers\Afip\FechaFiscalDeComprobanteHelper;
use App\Http\Controllers\Helpers\ReportPaymentMethodHelper;
use App\Http\Controllers\Helpers\sale\CostoDeVentaHelper;
use App\Http\Controllers\Helpers\sale\IvaDeVentaHelper;
use App\Models\AfipInformation;
use App\Models\AfipTicket;
use App\Models\CurrentAcount;
use App\Models\Expense;
use App\Models\ExpenseConcept;
use App\Models\MovimientoCaja;
use App\Models\ProviderOrderAfipTicket;
use App\Models\RetencionImpuesto;
use App\Models\RetencionSufrida;
use App\Models\Sale;
use App\Models\SaleTax;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Capa fina de lectura contable (Grupo 224, Prompt 01).
 *
 * Es el ÚNICO lugar del sistema que sabe *dónde* viven los datos contables (ventas, devoluciones/NC,
 * IVA débito, IVA crédito, percepciones, retenciones, cobranzas, pagos a proveedores, gastos). Todo
 * el módulo de reportes nuevo (grupos 225, 226, 227) tiene que consultar EXCLUSIVAMENTE a través de
 * esta clase y nunca armar queries contra las tablas directamente.
 *
 * Por qué existe: el plan original del refactor (Grupo C — tabla `comprobantes` unificadora +
 * reestructuración de cuentas corrientes) quedó pospuesto para priorizar tesorería y reportes
 * (decisión de Lucas, 25/7/2026). Reportes se construye leyendo la estructura ACTUAL (`sales`,
 * `current_acounts`, `afip_tickets`, `provider_order_afip_tickets`, `expenses`,
 * `article_sale`/`article_current_acount`, más `promocion_vinoteca_sale` y `combo_sale` para el costo
 * de lo vendido). El día que se haga el Grupo C, solo hay que cambiar las
 * entrañas de esta clase (marcadas con comentarios `// FUENTE ACTUAL:`) y todo reportes queda intacto.
 *
 * Contrato de la clase:
 * - Todos los métodos reciben ($user_id, $desde, $hasta) más los parámetros específicos.
 * - Devuelven SIEMPRE arrays planos, floats o Collections de arrays — NUNCA modelos Eloquent (eso
 *   filtraría la estructura actual hacia afuera y rompería el propósito de la capa).
 * - Cada método "total" tiene un gemelo `*_detalle(...)` que devuelve los registros individuales que
 *   lo componen, paginado en SQL (nunca en PHP), con `id`, `fecha`, `descripcion`, `monto`,
 *   `link_tipo` y `link_id` (este último SIEMPRE apunta al comprobante real — venta o cuenta
 *   corriente —, nunca al id de una fila de pivot).
 * - `$filtros` es un array asociativo opcional con claves `moneda_id`, `address_id`, `employee_id`,
 *   `price_type_id`. Los métodos que no soportan un filtro puntual lo ignoran silenciosamente.
 * - Convención de moneda (igual que `PerformanceHelper::procesar_gastos()`): SOLO
 *   `(int) moneda_id === 2` es USD. `0`, `null` y `1` son pesos. Los totales en pesos y en USD van
 *   siempre separados, nunca sumados. Si no se pasa `moneda_id` en `$filtros`, se asume pesos.
 *
 * Este prompt reemplaza un intento anterior que falló el checker por: clonar un query builder
 * DESPUÉS de un `groupBy()` (arrastra el GROUP BY y duplica gastos multi-método), paginar `_detalle`
 * recortando en memoria un listado ya materializado (OOM con períodos grandes), `link_id` apuntando
 * al id del pivot en vez del comprobante, inconsistencia de filtro de moneda entre un total y su
 * detalle, y no replicar el mapeo `null|0 -> 3` de método de pago legacy. Los comentarios de cada
 * método marcados con 🔴 documentan cómo se evita cada uno de esos errores.
 */
class ContabilidadRepository
{
    /**
     * Cantidad de filas que se leen por vez al armar las hojas de detalle del Excel de la posición
     * fiscal: el período no se carga entero en una sola consulta.
     */
    const TANDA_FILAS_EXCEL = 500;

    /**
     * Costo de una línea de promoción vendida. El pivote `promocion_vinoteca_sale` no guarda costo:
     * es el de la promoción (`promocion_vinotecas.cost`), igual que en `set_total_cost()`.
     */
    const COSTO_DE_LINEA_DE_PROMO = '(promocion_vinotecas.cost * promocion_vinoteca_sale.amount)';

    /** Costo de una línea de combo vendido (`combo_sale.cost` queda congelado al vender). */
    const COSTO_DE_LINEA_DE_COMBO = '(combo_sale.cost * combo_sale.amount)';

    /**
     * Normaliza el rango de fechas del período a Carbon, inclusive en ambos extremos (regla 03 del
     * prompt): `$desde` al inicio del día, `$hasta` al final del día.
     *
     * @param  string|\Carbon\Carbon $desde
     * @param  string|\Carbon\Carbon $hasta
     * @return array{0: \Carbon\Carbon, 1: \Carbon\Carbon}
     */
    private static function rango($desde, $hasta)
    {
        return [
            Carbon::parse($desde)->startOfDay(),
            Carbon::parse($hasta)->endOfDay(),
        ];
    }

    /**
     * Filtro de moneda estándar (ventas, gastos): se escribe una sola vez y se reusa en cada total y
     * su detalle correspondiente (regla 08 del prompt), para que nunca puedan divergir.
     *
     * Solo `moneda_id = 2` es USD; `0`, `null` y `1` son pesos. Si `$filtros['moneda_id']` no viene
     * seteado, se asume pesos (comportamiento por default del dashboard actual).
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
     * @param  array $filtros  Puede incluir `moneda_id`.
     * @param  string $columna Nombre calificado de la columna moneda_id (ej. `sales.moneda_id`).
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    private static function aplicar_filtro_moneda($query, $filtros, $columna = 'moneda_id')
    {
        // moneda_id pedido por el caller; default 1 (pesos) si no vino en $filtros
        $moneda_id = isset($filtros['moneda_id']) ? (int) $filtros['moneda_id'] : 1;

        if ($moneda_id === 2) {
            $query->where($columna, 2);
        } else {
            $query->where(function ($sub) use ($columna) {
                $sub->whereNull($columna)->orWhereIn($columna, [0, 1]);
            });
        }

        return $query;
    }

    /**
     * Filtro de moneda para `current_acounts`: la moneda "efectiva" de una fila puede venir de su
     * propia columna `moneda_id`, o si esa vino null (registros viejos), de la `credit_account`
     * asociada (mismo criterio que `CurrentAcount::getMonedaIdAttribute()`). Requiere que el query ya
     * tenga el `leftJoin` a `credit_accounts` armado por el caller.
     *
     * @param  \Illuminate\Database\Query\Builder $query
     * @param  array $filtros Puede incluir `moneda_id`.
     * @return \Illuminate\Database\Query\Builder
     */
    private static function aplicar_filtro_moneda_current_acount($query, $filtros)
    {
        $moneda_id = isset($filtros['moneda_id']) ? (int) $filtros['moneda_id'] : 1;

        if ($moneda_id === 2) {
            $query->where(function ($sub) {
                $sub->where('current_acounts.moneda_id', 2)
                    ->orWhere(function ($sub2) {
                        $sub2->whereNull('current_acounts.moneda_id')
                             ->where('credit_accounts.moneda_id', 2);
                    });
            });
        } else {
            $query->where(function ($sub) {
                $sub->whereIn('current_acounts.moneda_id', [0, 1])
                    ->orWhere(function ($sub2) {
                        $sub2->whereNull('current_acounts.moneda_id')
                             ->where(function ($sub3) {
                                 $sub3->whereNull('credit_accounts.moneda_id')
                                      ->orWhereIn('credit_accounts.moneda_id', [0, 1]);
                             });
                    });
            });
        }

        return $query;
    }

    // =========================================================================================
    // FILTROS FISCALES (misión iva-posicion-fiscal-pv): moneda de la operación y punto de venta
    // =========================================================================================

    /**
     * Moneda de la operación pedida en `$filtros_fiscales['moneda_operacion']`.
     *
     * 🔴 Es una clave DISTINTA de `moneda_id` a propósito: `aplicar_filtro_moneda()` asume pesos si
     * falta `moneda_id`, así que reusarla cambiaría el número de todo llamador que hoy no la pasa.
     * Acá, ausente o `null` significa CONSOLIDADO (todas las operaciones, sin filtrar).
     *
     * @param  array $filtros_fiscales Puede incluir `moneda_operacion` (null | 1 pesos | 2 dólares).
     * @return int|null null = todas; 1 = pesos (moneda NULL, 0 o 1); 2 = dólares.
     */
    private static function moneda_operacion($filtros_fiscales)
    {
        if (!isset($filtros_fiscales['moneda_operacion']) || $filtros_fiscales['moneda_operacion'] === '') {
            return null;
        }

        return ((int) $filtros_fiscales['moneda_operacion']) === 2 ? 2 : 1;
    }

    /**
     * Filtra por la moneda de la operación sobre una columna `moneda_id` propia de la query
     * (`sales.moneda_id`, `expenses.moneda_id`). Sin `moneda_operacion` no toca la query.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
     * @param  array $filtros_fiscales
     * @param  string $columna Columna calificada (ej. `sales.moneda_id`).
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    private static function aplicar_moneda_operacion($query, $filtros_fiscales, $columna)
    {
        $moneda = self::moneda_operacion($filtros_fiscales);

        if (!is_null($moneda)) {
            self::aplicar_filtro_moneda($query, ['moneda_id' => $moneda], $columna);
        }

        return $query;
    }

    /**
     * Filtra una query de `afip_tickets` por punto de venta (y, si viene, por CUIT del emisor).
     *
     * El punto de venta se compara como número (`CAST ... AS UNSIGNED`) porque la columna es texto y
     * ARCA lo informa con ceros a la izquierda ("0007"). El CUIT se compara sin guiones, espacios ni
     * puntos: un negocio puede tener dos razones sociales con el mismo número de punto de venta, y
     * por eso la clave del punto de venta es CUIT + número.
     *
     * Solo aplica a débito y notas de crédito: compras, gastos, percepciones y retenciones no
     * tienen punto de venta propio y NUNCA llaman a esto.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
     * @param  array $filtros_fiscales Puede incluir `punto_venta` (int) y `cuit` (11 dígitos).
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    private static function aplicar_punto_venta($query, $filtros_fiscales)
    {
        if (isset($filtros_fiscales['punto_venta']) && $filtros_fiscales['punto_venta'] !== '') {
            $query->whereRaw('CAST(afip_tickets.punto_venta AS UNSIGNED) = ?', [(int) $filtros_fiscales['punto_venta']]);
        }

        if (!empty($filtros_fiscales['cuit'])) {
            $query->whereRaw(self::expresion_cuit_negocio().' = ?', [preg_replace('/\D/', '', (string) $filtros_fiscales['cuit'])]);
        }

        return $query;
    }

    /**
     * Expresión SQL del CUIT del emisor del ticket sin guiones, espacios ni puntos.
     *
     * @return string
     */
    private static function expresion_cuit_negocio()
    {
        return "REPLACE(REPLACE(REPLACE(afip_tickets.cuit_negocio, '-', ''), ' ', ''), '.', '')";
    }

    /**
     * Filtra por la moneda de la operación las facturas de compra (`provider_order_afip_tickets`):
     * la moneda es la de la compra (`provider_orders.moneda_id`). Va por `whereExists` (igual que
     * `deCompraExistente()`) y no con un join, porque `provider_orders` repite nombres de columna
     * (`user_id`, `id`) que las queries de compras usan sin calificar.
     *
     * @param  \Illuminate\Database\Eloquent\Builder $query Query de `ProviderOrderAfipTicket`.
     * @param  array $filtros_fiscales
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function aplicar_moneda_de_compra($query, $filtros_fiscales)
    {
        $moneda = self::moneda_operacion($filtros_fiscales);

        if (is_null($moneda)) {
            return $query;
        }

        $query->whereExists(function ($sub) use ($moneda) {
            $sub->select(DB::raw(1))
                ->from('provider_orders')
                ->whereColumn('provider_orders.id', 'provider_order_afip_tickets.provider_order_id');

            self::aplicar_filtro_moneda($sub, ['moneda_id' => $moneda], 'provider_orders.moneda_id');
        });

        return $query;
    }

    /**
     * Filtra por la moneda de la operación los certificados de retención: la moneda es la del cobro
     * donde se cargaron (`current_acounts.moneda_id` o, si es NULL, la de su `credit_account`). Una
     * retención sin cobro (fila que trajo la migración de datos) no tiene moneda propia y cuenta
     * como pesos. Va por `whereExists` y no con un join: `retenciones_sufridas` y `current_acounts`
     * comparten nombres de columna (`user_id`, `id`) que las queries de retenciones usan sin calificar.
     *
     * @param  \Illuminate\Database\Eloquent\Builder $query Query de `RetencionSufrida`.
     * @param  array $filtros_fiscales
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function aplicar_moneda_de_retencion($query, $filtros_fiscales)
    {
        $moneda = self::moneda_operacion($filtros_fiscales);

        if (is_null($moneda)) {
            return $query;
        }

        // Cobro en dólares de la retención (la moneda efectiva sigue el criterio de CurrentAcount).
        $cobro_en_dolares = function ($sub) {
            $sub->select(DB::raw(1))
                ->from('current_acounts')
                ->leftJoin('credit_accounts', 'credit_accounts.id', '=', 'current_acounts.credit_account_id')
                ->whereColumn('current_acounts.id', 'retenciones_sufridas.current_acount_id')
                ->where(function ($moneda_del_cobro) {
                    $moneda_del_cobro->where('current_acounts.moneda_id', 2)
                        ->orWhere(function ($sin_moneda_propia) {
                            $sin_moneda_propia->whereNull('current_acounts.moneda_id')
                                              ->where('credit_accounts.moneda_id', 2);
                        });
                });
        };

        if ($moneda === 2) {
            $query->whereExists($cobro_en_dolares);
        } else {
            // Pesos = todo lo que no es un cobro en dólares (incluye las retenciones sin cobro).
            $query->whereNotExists($cobro_en_dolares);
        }

        return $query;
    }

    // =========================================================================================
    // VENTAS BRUTAS
    // =========================================================================================

    /**
     * Query base de ventas brutas del período (sin descontar devoluciones). Se reusa tal cual entre
     * el total y el detalle (regla 08).
     *
     * FUENTE ACTUAL: tabla `sales` (campos `total`, `moneda_id`, `created_at`, `terminada`,
     * `is_consolidacion_facturacion` vía el scope `soloVentasReales`), neteada del IVA declarado de
     * cada venta vía `afip_tickets` (ver `IvaDeVentaHelper` y `ventas_brutas()`).
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon $desde
     * @param  \Carbon\Carbon $hasta
     * @param  array $filtros `moneda_id`, `address_id`, `employee_id`, `price_type_id`.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_ventas_brutas($user_id, $desde, $hasta, $filtros)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = Sale::query()
            ->soloVentasReales() // excluye ventas contenedoras de facturación
            ->where('sales.user_id', $user_id)
            ->where('sales.terminada', 1)
            ->where('sales.created_at', '>=', $desde)
            ->where('sales.created_at', '<=', $hasta);

        // Joins del IVA declarado por venta. Ninguno multiplica filas (ver aplicar_joins_de_iva()),
        // así que el `count()` de `ventas_brutas_detalle()` sigue contando ventas, no comprobantes.
        //
        // 🔴 El cliente y el período van adentro de las subqueries, no sólo afuera: sin eso MySQL
        // materializa un derivado con GROUP BY sobre `afip_tickets` entera, dos veces por query, en
        // cada Estado de Resultados y en cada página del drill-down. Son los MISMOS `$desde`/`$hasta`
        // que filtran este query, ya normalizados por `rango()`.
        IvaDeVentaHelper::aplicar_joins_de_iva($query, $user_id, $desde, $hasta);

        self::aplicar_filtro_moneda($query, $filtros, 'sales.moneda_id');

        if (!empty($filtros['address_id'])) {
            $query->where('sales.address_id', $filtros['address_id']);
        }

        if (!empty($filtros['employee_id'])) {
            $query->where('sales.employee_id', $filtros['employee_id']);
        }

        if (!empty($filtros['price_type_id'])) {
            $query->where('sales.price_type_id', $filtros['price_type_id']);
        }

        return $query;
    }

    /**
     * Total vendido del período, SIN descontar devoluciones/NC y NETO del IVA que cada venta
     * declaró ante ARCA.
     *
     * 🔴 Por qué va neto de IVA (misión saneo-ganancia-ventas, 17/9/2026): este renglón es el
     * numerador del margen bruto y el minuendo del costo de mercadería vendida, que sale de
     * `article_sale.cost` y es NETO. Sumando `sales.total` a secas se comparaba precio CON IVA
     * contra costo SIN IVA, y el "margen bruto %" del Estado de Resultados salía inflado en el IVA
     * débito completo. Además el renglón que se arma con esto se llama "Ventas netas", que en
     * contabilidad significa justamente sin IVA: un ingreso por ventas nunca incluye el IVA, que
     * no es del negocio.
     *
     * 🔴 El IVA sale del COMPROBANTE, no de la condición fiscal (ver `IvaDeVentaHelper`): las
     * ventas sin comprobante no declaran nada y quedan enteras, que es lo correcto.
     *
     * 🔴 Diferencia deliberada con `iva_debito()`: allá el IVA se imputa por `afip_fecha_emision`
     * (es un renglón FISCAL y el período lo manda la emisión); acá se imputa a la fecha de la
     * VENTA, porque el renglón es la venta. Una factura emitida el 2 de agosto por una venta del
     * 31 de julio netea la venta de julio y paga IVA en agosto: las dos cosas son correctas, cada
     * reporte fechea por lo que mide.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return float
     */
    public static function ventas_brutas($user_id, $desde, $hasta, $filtros = [])
    {
        return (float) self::query_ventas_brutas($user_id, $desde, $hasta, $filtros)
            ->sum(DB::raw(IvaDeVentaHelper::expresion_total_neto_de_iva()));
    }

    /**
     * Ventas netas del período agrupadas por sucursal (misión unidades-de-negocio, c1). Es EXACTAMENTE el mismo query
     * que `ventas_brutas()` (mismos filtros, mismo neto de IVA, pesos por defecto) con un `groupBy` por sucursal, de
     * modo que la suma de las filas es, por construcción, `ventas_brutas()` sin filtro de sucursal.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return array  [address_id => total]; la clave 0 junta las ventas sin sucursal.
     */
    public static function ventas_brutas_por_sucursal($user_id, $desde, $hasta, $filtros = [])
    {
        $filas = self::query_ventas_brutas($user_id, $desde, $hasta, $filtros)
            ->selectRaw('sales.address_id as sucursal_id, SUM('.IvaDeVentaHelper::expresion_total_neto_de_iva().') as total')
            ->groupBy('sales.address_id')
            ->get();

        $por_sucursal = [];

        foreach ($filas as $fila) {
            $clave = is_null($fila->sucursal_id) ? 0 : (int) $fila->sucursal_id;
            $por_sucursal[$clave] = (isset($por_sucursal[$clave]) ? $por_sucursal[$clave] : 0) + (float) $fila->total;
        }

        return $por_sucursal;
    }

    /**
     * Cuántas ventas del período tienen un comprobante AUTORIZADO cuyo `importe_iva` nunca se
     * midió, y que por lo tanto entran ENTERAS (sin netear) en `ventas_brutas()`.
     *
     * 🔴 Existe por el mismo motivo que `notas_credito_sin_medir()`: que un renglón que quedó
     * sobrevaluado no se confunda con uno medido. Un `importe_iva` en null no es un IVA de cero —
     * es un dato que falta, y hay que medirlo aparte (ver el PHPDoc de `IvaDeVentaHelper`: el
     * comando que existía para eso está roto en `develop`). Medido el 17/9/2026: 53 comprobantes
     * así en ferretotal y 8 en golonorte. Mientras tanto la venta suma con IVA adentro y el margen
     * bruto de ese período queda un poco alto.
     *
     * 🔴 La EXPORTACIÓN queda afuera, con el mismo criterio que `IvaDeVentaHelper`: una Factura E no
     * tiene IVA (WSFEX ni siquiera tiene campo para declararlo), así que su `importe_iva` en null no
     * es un dato que falte — es un cero que hasta el 17/9/2026 nadie escribía. Sin esta exclusión,
     * cada exportación aparecería acá como un renglón "sin medir" que nunca se puede saldar.
     *
     * No se filtra por moneda ni por sucursal: es un aviso de integridad del dato, no un renglón
     * del reporte.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @return int
     */
    public static function ventas_con_iva_sin_medir($user_id, $desde, $hasta)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        return (int) Sale::query()
            ->soloVentasReales()
            ->where('sales.user_id', $user_id)
            ->where('sales.terminada', 1)
            ->where('sales.created_at', '>=', $desde)
            ->where('sales.created_at', '<=', $hasta)
            ->whereExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('afip_tickets')
                    ->whereNull('afip_tickets.deleted_at')
                    ->where('afip_tickets.resultado', 'A')
                    ->whereNull('afip_tickets.importe_iva')
                    ->whereNotIn('afip_tickets.cbte_tipo', AfipWsHelper::codigos_de_exportacion())
                    ->whereRaw('(afip_tickets.sale_id = sales.id OR afip_tickets.sale_id = sales.consolidacion_facturacion_id)');
            })
            ->count();
    }

    /**
     * Detalle paginado (en SQL) de las ventas que componen `ventas_brutas()`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function ventas_brutas_detalle($user_id, $desde, $hasta, $filtros = [], $page = 1, $per_page = 50)
    {
        // Factory: devuelve un builder fresco cada vez que se invoca, nunca clonado (regla 05).
        $base = function () use ($user_id, $desde, $hasta, $filtros) {
            return self::query_ventas_brutas($user_id, $desde, $hasta, $filtros);
        };

        // Count separado sobre la base sin limit (regla 06)
        $total = $base()->count();

        // 🔴 `monto` es el total YA NETO del IVA declarado, con la misma expresión que suma la
        // tarjeta: si acá volviera `sales.total` pelado, el drill-down sumaría más que el renglón
        // que abrió, que es exactamente la divergencia tarjeta/detalle que este módulo persigue.
        $rows = $base()
            ->orderBy('sales.created_at', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get([
                'sales.id',
                'sales.created_at',
                'sales.num',
                DB::raw(IvaDeVentaHelper::expresion_total_neto_de_iva().' as total_neto_de_iva'),
            ]);

        $registros = [];

        foreach ($rows as $sale) {
            $registros[] = [
                'id'          => $sale->id,
                'fecha'       => $sale->created_at,
                'descripcion' => 'Venta N° '.$sale->num,
                'monto'       => (float) $sale->total_neto_de_iva,
                'link_tipo'   => 'sale',
                'link_id'     => $sale->id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // DEVOLUCIONES / NOTAS DE CREDITO
    // =========================================================================================

    /**
     * Subquery agregada por nota de crédito: el IVA que cada una canceló ante ARCA.
     *
     * Es el mismo criterio que `query_iva_notas_credito()` (`resultado = 'A'`, `importe_iva`,
     * `nota_credito_id`), en forma de subquery para poder netear cada devolución en SQL. Va por
     * `DB::table()`, así que el `whereNull('deleted_at')` del soft delete está escrito a mano —
     * igual que en `IvaDeVentaHelper::subquery_por_venta()`, y por el mismo motivo.
     *
     * Devuelve un builder NUEVO en cada llamada, nunca uno clonado (regla 05).
     *
     * @return \Illuminate\Database\Query\Builder
     */
    private static function subquery_iva_por_nota_credito()
    {
        return DB::table('afip_tickets')
            ->select([
                'afip_tickets.nota_credito_id',
                DB::raw('SUM(COALESCE(afip_tickets.importe_iva, 0)) as iva_declarado'),
            ])
            ->whereNotNull('afip_tickets.nota_credito_id')
            ->whereNull('afip_tickets.deleted_at')
            ->where('afip_tickets.resultado', 'A')
            ->groupBy('afip_tickets.nota_credito_id');
    }

    /**
     * Expresión SQL del `haber` de una nota de crédito YA NETO del IVA que canceló. Requiere que el
     * query haya pasado por el `leftJoinSub` de `query_devoluciones()`.
     *
     * @return string
     */
    private static function expresion_devolucion_neta_de_iva()
    {
        return '(current_acounts.haber - COALESCE(iva_nota_credito.iva_declarado, 0))';
    }

    /**
     * Query base de devoluciones (notas de crédito) del período.
     *
     * FUENTE ACTUAL: tabla `current_acounts` (`status = 'nota_credito'`, campo `haber`), con
     * `leftJoin` a `credit_accounts` para resolver la moneda efectiva cuando `current_acounts.moneda_id`
     * viene null (registros viejos), neteada del IVA de la nota de crédito vía `afip_tickets`.
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon $desde
     * @param  \Carbon\Carbon $hasta
     * @param  array $filtros `moneda_id`, `employee_id`.
     * @return \Illuminate\Database\Query\Builder
     */
    private static function query_devoluciones($user_id, $desde, $hasta, $filtros)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = CurrentAcount::query()
            ->leftJoin('credit_accounts', 'credit_accounts.id', '=', 'current_acounts.credit_account_id')
            ->leftJoinSub(self::subquery_iva_por_nota_credito(), 'iva_nota_credito', function ($join) {
                $join->on('iva_nota_credito.nota_credito_id', '=', 'current_acounts.id');
            })
            ->where('current_acounts.user_id', $user_id)
            ->where('current_acounts.status', 'nota_credito')
            ->whereNotNull('current_acounts.haber')
            /*
                Solo devoluciones de VENTA: una nota de crédito a PROVEEDOR (provider_id cargado,
                misión devoluciones-compras-y-rediseno, 1/10/2026) es plata que el proveedor le
                devuelve al comercio, no una devolución de un cliente. Toda NC a proveedor nace con
                provider_id, también la que no va a cuenta corriente (NotaCreditoProveedorHelper).
            */
            ->whereNull('current_acounts.provider_id')
            ->where('current_acounts.created_at', '>=', $desde)
            ->where('current_acounts.created_at', '<=', $hasta);

        // La devolución de una venta eliminada no cuenta (vuelve a contar si se restaura).
        NotaCreditoHelper::excluir_notas_de_ventas_eliminadas($query);

        self::aplicar_filtro_moneda_current_acount($query, $filtros);

        if (!empty($filtros['employee_id'])) {
            $query->where('current_acounts.employee_id', $filtros['employee_id']);
        }

        return $query;
    }

    /**
     * Total de notas de crédito / devoluciones del período, NETO del IVA que esas notas de crédito
     * cancelaron ante ARCA.
     *
     * 🔴 Va neto por la misma razón que `ventas_brutas()`, y tiene que ir junto con aquélla: las
     * dos arman el renglón "Ventas netas". Si las ventas se netearan de IVA y las devoluciones no,
     * el renglón restaría un importe CON IVA a uno SIN IVA y quedaría subvaluado — la misma mezcla
     * de bases que este cambio vino a sacar, cambiada de signo.
     *
     * 🔴 Una nota de crédito sin `importe_iva` medido queda ENTERA (el `COALESCE` la deja como
     * estaba). Toda nota de crédito anterior al 1/9/2026 está en esa situación hasta que se corra
     * `php artisan set_iva_notas_credito`, y `notas_credito_sin_medir()` es el contador que existe
     * justamente para que ese hueco no pase por medido.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return float
     */
    public static function devoluciones($user_id, $desde, $hasta, $filtros = [])
    {
        return (float) self::query_devoluciones($user_id, $desde, $hasta, $filtros)
            ->sum(DB::raw(self::expresion_devolucion_neta_de_iva()));
    }

    /**
     * Detalle paginado de las notas de crédito que componen `devoluciones()`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function devoluciones_detalle($user_id, $desde, $hasta, $filtros = [], $page = 1, $per_page = 50)
    {
        $base = function () use ($user_id, $desde, $hasta, $filtros) {
            return self::query_devoluciones($user_id, $desde, $hasta, $filtros);
        };

        $total = $base()->count();

        // `monto` neto de IVA, con la misma expresión que suma la tarjeta (ver devoluciones()).
        $rows = $base()
            ->orderBy('current_acounts.created_at', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get([
                'current_acounts.id',
                'current_acounts.created_at',
                'current_acounts.description',
                DB::raw(self::expresion_devolucion_neta_de_iva().' as haber_neto_de_iva'),
            ]);

        $registros = [];

        foreach ($rows as $row) {
            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->created_at,
                'descripcion' => $row->description ?: 'Nota de crédito',
                'monto'       => (float) $row->haber_neto_de_iva,
                // link_id es el id de la propia nota de crédito (current_acounts.id): es el
                // comprobante real en la estructura actual, no un pivot.
                'link_tipo'   => 'current_acount',
                'link_id'     => $row->id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // COSTO DE MERCADERIA VENDIDA / DEVUELTA (Capa 1 del motor de precios)
    // =========================================================================================

    /**
     * Ventas del período que aportan costo de mercadería vendida, con todos sus filtros y todavía
     * sin las líneas. Es la base común de las tres fuentes (artículos, promociones y combos): al
     * escribirse una sola vez, ninguna puede filtrar distinto que las otras.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros `moneda_id`, `address_id`, `employee_id`, `price_type_id`.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_ventas_con_costo($user_id, $desde, $hasta, $filtros)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = Sale::query()
            ->soloVentasReales()
            ->where('sales.user_id', $user_id)
            ->where('sales.terminada', 1)
            ->where('sales.created_at', '>=', $desde)
            ->where('sales.created_at', '<=', $hasta);

        self::aplicar_filtro_moneda($query, $filtros, 'sales.moneda_id');

        if (!empty($filtros['address_id'])) {
            $query->where('sales.address_id', $filtros['address_id']);
        }

        if (!empty($filtros['employee_id'])) {
            $query->where('sales.employee_id', $filtros['employee_id']);
        }

        if (!empty($filtros['price_type_id'])) {
            $query->where('sales.price_type_id', $filtros['price_type_id']);
        }

        return $query;
    }

    /**
     * Query base de costo de mercadería vendida de ARTÍCULOS (join `sales` + `article_sale`).
     *
     * FUENTE ACTUAL: el costo de lo vendido sale de TRES pivots, los mismos que suma
     * `SaleTotalesHelper::set_total_cost()` en `sales.total_cost`: `article_sale` (esta query),
     * `promocion_vinoteca_sale` (`query_costo_promos_vendidas()`) y `combo_sale`
     * (`query_costo_combos_vendidos()`).
     *
     * El campo `article_sale.cost` es el costo real dejado por el refactor de precios (Capa 1,
     * prompts 260-264): ya viene sin mezclar bonificaciones de proveedor (ver `ArticlePricesHelper`).
     *
     * 🔴 Lo que NO siempre es cierto es que ese costo venga NETO, y por eso el `SUM()` ya no suma
     * `cost * amount` pelado: en una cuenta legacy con `aplicar_iva_al_costo` prendida el costo está
     * guardado BRUTO, y ese IVA de compra es crédito fiscal recuperable. Ver
     * `CostoDeVentaHelper::expresion_costo_neto_de_linea()`, que es la que decide y la que agrega
     * los joins cuando hacen falta (en una cuenta con el costo neto no agrega ninguno).
     *
     * @see costo_neto_de_linea()
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros `moneda_id`, `address_id`, `employee_id`, `price_type_id`.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_costo_mercaderia_vendida($user_id, $desde, $hasta, $filtros)
    {
        return self::query_ventas_con_costo($user_id, $desde, $hasta, $filtros)
            ->join('article_sale', 'article_sale.sale_id', '=', 'sales.id');
    }

    /**
     * Query base de las líneas de PROMOCIONES vendidas, unidas a su promoción para saber el costo.
     *
     * El join es directo contra la tabla (sin el scope de `SoftDeletes` del modelo) a propósito:
     * una promoción borrada después de venderse sigue siendo costo de esa venta, igual que en
     * `set_total_cost()`, cuya relación usa `withTrashed()`.
     *
     * No hay neteo de IVA: la promoción no tiene alícuota propia (mismo criterio que
     * `sales.ganancia`, ver `CostoDeVentaHelper`).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros `moneda_id`, `address_id`, `employee_id`, `price_type_id`.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_costo_promos_vendidas($user_id, $desde, $hasta, $filtros)
    {
        return self::query_ventas_con_costo($user_id, $desde, $hasta, $filtros)
            ->join('promocion_vinoteca_sale', 'promocion_vinoteca_sale.sale_id', '=', 'sales.id')
            ->join('promocion_vinotecas', 'promocion_vinotecas.id', '=', 'promocion_vinoteca_sale.promocion_vinoteca_id');
    }

    /**
     * Query base de las líneas de COMBOS vendidos.
     *
     * El join con `combos` es sólo para el nombre del detalle y va como `leftJoin`: el costo está en
     * `combo_sale.cost` y tiene que sumar aunque el combo ya no exista. Sin neteo de IVA, por lo
     * mismo que las promociones.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros `moneda_id`, `address_id`, `employee_id`, `price_type_id`.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_costo_combos_vendidos($user_id, $desde, $hasta, $filtros)
    {
        return self::query_ventas_con_costo($user_id, $desde, $hasta, $filtros)
            ->join('combo_sale', 'combo_sale.sale_id', '=', 'sales.id')
            ->leftJoin('combos', 'combos.id', '=', 'combo_sale.combo_id');
    }

    /**
     * Columnas de un renglón del detalle del costo de mercadería vendida, iguales y en el mismo
     * orden para las tres fuentes, que es lo que exige el `UNION ALL`.
     *
     * El nombre y la cantidad se convierten a texto con una colación explícita: así la cantidad
     * conserva el formato de su columna (el `UNION` no la lleva a la escala de las otras) y dos
     * tablas con colaciones distintas no rompen la consulta.
     *
     * @param  string $linea Tabla del pivote (`article_sale`, `promocion_vinoteca_sale` o `combo_sale`).
     * @param  string $columna_nombre Columna calificada con el nombre de lo vendido.
     * @param  string $monto Expresión SQL del costo de la línea.
     * @param  int $orden_fuente 1 artículo, 2 promoción, 3 combo.
     * @return string
     */
    private static function columnas_detalle_de_costo($linea, $columna_nombre, $monto, $orden_fuente)
    {
        $texto = function ($columna) {
            return 'CONVERT('.$columna.' USING utf8mb4) COLLATE utf8mb4_unicode_ci';
        };

        return $linea.'.id as id, sales.created_at as fecha, sales.id as sale_id, sales.num as sale_num, '
            .$texto($columna_nombre).' as nombre, '
            .$texto($linea.'.amount').' as amount, '
            .$monto.' as monto, '
            .(int) $orden_fuente.' as orden_fuente';
    }

    /**
     * Expresión SQL del costo NETO de una línea de pivot, con los joins que necesite ya puestos en
     * el `$query`. Es el único punto de este archivo que sabe del costo bruto (misión
     * saneo-ganancia-ventas, 17/9/2026).
     *
     * 🔴 El `User` se resuelve por `$user_id` y NUNCA por `auth()`: el Estado de Resultados lo corre
     * también el cron `SetCompanyPerformances`, sin sesión HTTP. Y la query vive acá, en el
     * repository, que es donde `EstadoResultadosHelper` tiene permitido que se consulte la base.
     *
     * @param  mixed $query
     * @param  string $tabla `article_sale` o `article_current_acount`.
     * @param  int $user_id
     * @return string
     */
    private static function costo_neto_de_linea($query, $tabla, $user_id)
    {
        return CostoDeVentaHelper::expresion_costo_neto_de_linea(
            $query,
            $tabla,
            CostoDeVentaHelper::user_por_id($user_id)
        );
    }

    /**
     * Costo real (Capa 1) de la mercadería vendida en el período, NETO del IVA de compra que el
     * negocio recupera.
     *
     * Suma las tres fuentes de `sales.total_cost`: artículos, promociones y combos. Sólo los
     * artículos se netean (promociones y combos no tienen alícuota). Un costo NULL no suma.
     *
     * 🔴 Por qué el neteo tiene que estar acá y no se podía dejar para después: desde esta misma
     * misión `ventas_brutas()` sale NETA del IVA declarado. Si el costo se siguiera sumando bruto,
     * el "resultado bruto" de una cuenta legacy quedaría subvaluado en el 21 % del costo — y peor
     * que antes, porque antes las dos puntas estaban igual de brutas y el error se cancelaba solo.
     *
     * ⚠️ El reporte se calcula en el momento, así que refleja siempre el criterio de HOY. Si la
     * tilde `aplicar_iva_al_costo` se cambió en algún momento (algo que el sistema no registra en
     * ninguna tabla, ver el guard de `set_sales_ganancia`), un período anterior a ese cambio se
     * netea con el criterio actual. A diferencia de `sales.ganancia`, acá no se persiste nada: el
     * número se recalcula entero cada vez que se abre el reporte.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return float
     */
    public static function costo_mercaderia_vendida($user_id, $desde, $hasta, $filtros = [])
    {
        $query = self::query_costo_mercaderia_vendida($user_id, $desde, $hasta, $filtros);

        $costo_neto = self::costo_neto_de_linea($query, 'article_sale', $user_id);

        /** Cada fuente con la expresión del costo de su línea; se suman por separado. */
        $fuentes = [
            [$query, $costo_neto],
            [self::query_costo_promos_vendidas($user_id, $desde, $hasta, $filtros), self::COSTO_DE_LINEA_DE_PROMO],
            [self::query_costo_combos_vendidos($user_id, $desde, $hasta, $filtros), self::COSTO_DE_LINEA_DE_COMBO],
        ];

        $total = 0.0;

        foreach ($fuentes as $fuente) {
            list($query_de_la_fuente, $costo_de_linea) = $fuente;

            $row = $query_de_la_fuente
                ->selectRaw('SUM('.$costo_de_linea.') as total')
                ->first();

            $total += (float) ($row ? $row->total : 0);
        }

        return $total;
    }

    /**
     * Detalle paginado de las líneas de venta que componen `costo_mercaderia_vendida()`: artículos,
     * promociones y combos, unidos (`UNION ALL`) y ordenados y paginados en SQL.
     *
     * 🔴 `link_id` es el id de la VENTA (`sales.id`), nunca el de la línea del pivote (regla 07).
     * El `id` devuelto en cada registro es el de la línea en SU pivote (`article_sale`,
     * `promocion_vinoteca_sale` o `combo_sale`), así que puede repetirse entre fuentes.
     *
     * 🔴 El `monto` sale de la MISMA expresión que la tarjeta y ya no de `cost * amount` en PHP: si
     * la tarjeta netea y el drill-down no, el usuario ve dos números distintos para lo mismo y no
     * hay forma de que cierren. Los `count()` corren sobre las queries SIN los joins de alícuota,
     * que es lo que garantiza que la cantidad de renglones no cambie (los joins tampoco la cambiarían —van
     * contra PK—, pero no agregarlos lo vuelve imposible por construcción).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function costo_mercaderia_vendida_detalle($user_id, $desde, $hasta, $filtros = [], $page = 1, $per_page = 50)
    {
        /** Cantidad de renglones: la suma de las líneas de las tres fuentes. */
        $total = self::query_costo_mercaderia_vendida($user_id, $desde, $hasta, $filtros)->count()
            + self::query_costo_promos_vendidas($user_id, $desde, $hasta, $filtros)->count()
            + self::query_costo_combos_vendidos($user_id, $desde, $hasta, $filtros)->count();

        $query_articulos = self::query_costo_mercaderia_vendida($user_id, $desde, $hasta, $filtros);

        $costo_neto = self::costo_neto_de_linea($query_articulos, 'article_sale', $user_id);

        $articulos = $query_articulos->toBase()->selectRaw(
            self::columnas_detalle_de_costo('article_sale', 'article_sale.name', $costo_neto, 1)
        );

        $promos = self::query_costo_promos_vendidas($user_id, $desde, $hasta, $filtros)->toBase()->selectRaw(
            self::columnas_detalle_de_costo('promocion_vinoteca_sale', 'promocion_vinotecas.name', self::COSTO_DE_LINEA_DE_PROMO, 2)
        );

        $combos = self::query_costo_combos_vendidos($user_id, $desde, $hasta, $filtros)->toBase()->selectRaw(
            self::columnas_detalle_de_costo('combo_sale', 'combos.name', self::COSTO_DE_LINEA_DE_COMBO, 3)
        );

        /*
         * Después de la fecha, el orden desempata por venta, fuente y línea: los renglones de una
         * misma venta comparten fecha, y sin desempate la paginación podría repetir o saltear.
         */
        $rows = $articulos
            ->unionAll($promos)
            ->unionAll($combos)
            ->orderBy('fecha', 'ASC')
            ->orderBy('sale_id', 'ASC')
            ->orderBy('orden_fuente', 'ASC')
            ->orderBy('id', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get();

        /** Texto a mostrar cuando lo vendido no tiene nombre, según la fuente. */
        $nombres_por_defecto = [1 => 'Artículo', 2 => 'Promoción', 3 => 'Combo'];

        $registros = [];

        foreach ($rows as $row) {
            $nombre = $row->nombre ?: $nombres_por_defecto[(int) $row->orden_fuente];

            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->fecha,
                'descripcion' => $nombre.' x'.$row->amount.' — Venta N° '.$row->sale_num,
                'monto'       => (float) $row->monto,
                'link_tipo'   => 'sale',
                // Regla 07: id de la venta, no de la línea del pivote.
                'link_id'     => $row->sale_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    /**
     * Query base de costo de mercadería devuelta (join `current_acounts` + `article_current_acount`).
     *
     * FUENTE ACTUAL: pivot `article_current_acount` (campos `cost`, `amount`), unido a
     * `current_acounts` (`status = 'nota_credito'`) y `credit_accounts` para la moneda efectiva.
     *
     * Acá no hay promociones ni combos que sumar: las notas de crédito sólo persisten artículos y
     * servicios (`CurrentAcountHelper`), no existe un pivote de promo o combo devuelto.
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon $desde
     * @param  \Carbon\Carbon $hasta
     * @param  array $filtros `moneda_id`, `employee_id`.
     * @return \Illuminate\Database\Query\Builder
     */
    private static function query_costo_mercaderia_devuelta($user_id, $desde, $hasta, $filtros)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = CurrentAcount::query()
            ->join('article_current_acount', 'article_current_acount.current_acount_id', '=', 'current_acounts.id')
            ->leftJoin('credit_accounts', 'credit_accounts.id', '=', 'current_acounts.credit_account_id')
            ->where('current_acounts.user_id', $user_id)
            ->where('current_acounts.status', 'nota_credito')
            /*
                Solo devoluciones de VENTA (misión devoluciones-compras-y-rediseno, 1/10/2026). Una
                nota de crédito a PROVEEDOR también adjunta artículos con costo a
                article_current_acount: sin este filtro, devolverle mercadería al proveedor
                restaba ese costo del costo de mercadería vendida, como si un cliente la hubiera
                devuelto.
            */
            ->whereNull('current_acounts.provider_id')
            ->where('current_acounts.created_at', '>=', $desde)
            ->where('current_acounts.created_at', '<=', $hasta);

        // La devolución de una venta eliminada no cuenta (vuelve a contar si se restaura).
        NotaCreditoHelper::excluir_notas_de_ventas_eliminadas($query);

        self::aplicar_filtro_moneda_current_acount($query, $filtros);

        if (!empty($filtros['employee_id'])) {
            $query->where('current_acounts.employee_id', $filtros['employee_id']);
        }

        return $query;
    }

    /**
     * Costo de la mercadería devuelta en el período, para netear contra `costo_mercaderia_vendida()`.
     *
     * 🔴 Se netea con el MISMO criterio que el CMV, y no es opcional: `article_current_acount.cost`
     * es una copia del `cost` de la línea de venta original (ver
     * `CurrentAcountHelper::attachNotaCreditoArticles()`), o sea que arrastra el mismo costo bruto —
     * y su `iva_percentage` es también el de la venta original. Netear una punta sin la otra dejaría
     * el renglón mestizo: el costo neto de mercadería es una resta entre las dos, y la devolución
     * le quedaría restando de más un 21 %.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return float
     */
    public static function costo_mercaderia_devuelta($user_id, $desde, $hasta, $filtros = [])
    {
        $query = self::query_costo_mercaderia_devuelta($user_id, $desde, $hasta, $filtros);

        $costo_neto = self::costo_neto_de_linea($query, 'article_current_acount', $user_id);

        $row = $query
            ->selectRaw('SUM('.$costo_neto.') as total')
            ->first();

        return (float) ($row ? $row->total : 0);
    }

    /**
     * Detalle paginado de las líneas de devolución que componen `costo_mercaderia_devuelta()`.
     *
     * 🔴 `link_id` es el id de la nota de crédito (`current_acounts.id`), nunca el de la línea
     * `article_current_acount` (regla 07).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function costo_mercaderia_devuelta_detalle($user_id, $desde, $hasta, $filtros = [], $page = 1, $per_page = 50)
    {
        $base = function () use ($user_id, $desde, $hasta, $filtros) {
            return self::query_costo_mercaderia_devuelta($user_id, $desde, $hasta, $filtros);
        };

        $total = $base()->count();

        $query = $base();

        $costo_neto = self::costo_neto_de_linea($query, 'article_current_acount', $user_id);

        $rows = $query
            ->orderBy('current_acounts.created_at', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get([
                'article_current_acount.id as id',
                'current_acounts.created_at as fecha',
                'current_acounts.id as current_acount_id',
                'article_current_acount.amount as amount',
                DB::raw($costo_neto.' as monto'),
            ]);

        $registros = [];

        foreach ($rows as $row) {
            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->fecha,
                'descripcion' => 'Costo devuelto x'.$row->amount,
                'monto'       => (float) $row->monto,
                'link_tipo'   => 'current_acount',
                // Regla 07: id de la nota de crédito, no de la línea article_current_acount.
                'link_id'     => $row->current_acount_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // GASTOS POR CATEGORIA (concepto)
    // =========================================================================================

    /**
     * Query base de gastos del período, con el filtro de moneda ya aplicado.
     *
     * FUENTE ACTUAL: tabla `expenses`.
     *
     * 🔴 Grupo 225 · Prompt 01, tarea 00(d): excluye los gastos que en realidad son comisiones de
     * cobro (`movimiento_cajas.comision_expense_id`, ver `query_ids_expenses_comision()`). Esos
     * gastos SÍ existen como fila real en `expenses` (el grupo 223 los crea con
     * `Expense::create()`), pero en el Estado de Resultados van en la línea "Impuestos y costos
     * financieros" (`comisiones_de_cobro()`), no en "Gastos operativos". Como
     * `gastos_por_categoria()` y `gastos_por_categoria_detalle()` (y sus consumidores) salen los
     * dos de este método, la exclusión les llega a los dos de una sola vez y los buckets quedan
     * disjuntos: ni un gasto se cuenta dos veces, ni falta ninguno.
     *
     * No afecta a `gastos_pagados()` / `gastos_pagados_detalle()`: esos arman su propio builder
     * (no pasan por acá) porque en el flujo de caja (grupo 226) la comisión sí tiene que seguir
     * apareciendo dentro de gastos pagados.
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon $desde
     * @param  \Carbon\Carbon $hasta
     * @param  array $filtros `moneda_id`.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_gastos($user_id, $desde, $hasta, $filtros)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = Expense::query()
            ->where('expenses.user_id', $user_id)
            ->where('expenses.created_at', '>=', $desde)
            ->where('expenses.created_at', '<=', $hasta)
            ->whereNotIn('expenses.id', self::query_ids_expenses_comision());

        self::aplicar_filtro_moneda($query, $filtros, 'expenses.moneda_id');

        // Filtro opcional por categoría (Grupo 226, Prompt 02 — drill-down genérico
        // `concepto=gastos&categoria=<expense_concept_id>`): reusado tanto por gastos_por_categoria()
        // (total) como por gastos_por_categoria_detalle() (detalle), para que nunca puedan divergir
        // (regla 04/08 de la clase). Sin este filtro en $filtros, el comportamiento es idéntico al
        // de siempre (todas las categorías).
        if (!empty($filtros['expense_concept_id'])) {
            $query->where('expenses.expense_concept_id', $filtros['expense_concept_id']);
        }

        return $query;
    }

    // =========================================================================================
    // COMISIONES DE COBRO (retenidas por el medio de cobro sobre cada cobro, grupo 223)
    // =========================================================================================

    /**
     * Subquery de ids de `expenses` que en realidad son comisiones de cobro automáticas (grupo
     * 223), identificadas por ser el `Expense` referenciado desde
     * `movimiento_cajas.comision_expense_id`.
     *
     * 🔴 Único lugar del sistema donde vive este criterio (regla 08 de la clase): tanto
     * `comisiones_de_cobro()`/`comisiones_de_cobro_detalle()` (que SUMAN estos ids) como
     * `query_gastos()` (que los EXCLUYE) llaman a este mismo método, así que total, detalle y
     * exclusión nunca pueden divergir entre sí.
     *
     * 🔴 Fuente prohibida: NO usar `current_acount_payment_method.discount_amount` /
     * `sales.discount_amount` (eso es el recargo por medio de pago, Capa 3 del motor de precios, ya
     * reflejado en `ventas_brutas()`), ni las clases `App\Http\Controllers\Helpers\comisiones\*`
     * (comisiones de VENDEDORES, otra cosa), ni `caja_liquidacion_configs.comision_porcentaje`
     * (configuración, no movimiento real).
     *
     * @return \Illuminate\Database\Query\Builder Subquery de `movimiento_cajas.comision_expense_id`.
     */
    private static function query_ids_expenses_comision()
    {
        return MovimientoCaja::query()
            ->whereNotNull('comision_expense_id')
            ->select('comision_expense_id');
    }

    /**
     * Total de comisiones de cobro (Mercado Pago, tarjetas, etc.) retenidas en el período.
     *
     * FUENTE ACTUAL: `expenses.amount` de los gastos automáticos que el grupo 223 crea por cada
     * cobro con comisión, identificados vía `query_ids_expenses_comision()`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros `moneda_id`.
     * @return float
     */
    public static function comisiones_de_cobro($user_id, $desde, $hasta, $filtros = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = Expense::query()
            ->where('expenses.user_id', $user_id)
            ->where('expenses.created_at', '>=', $desde)
            ->where('expenses.created_at', '<=', $hasta)
            ->whereIn('expenses.id', self::query_ids_expenses_comision());

        self::aplicar_filtro_moneda($query, $filtros, 'expenses.moneda_id');

        return (float) $query->sum('expenses.amount');
    }

    /**
     * Detalle paginado (en SQL) de las comisiones que componen `comisiones_de_cobro()`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function comisiones_de_cobro_detalle($user_id, $desde, $hasta, $filtros = [], $page = 1, $per_page = 50)
    {
        $base = function () use ($user_id, $desde, $hasta, $filtros) {
            list($desde, $hasta) = self::rango($desde, $hasta);

            $query = Expense::query()
                ->where('expenses.user_id', $user_id)
                ->where('expenses.created_at', '>=', $desde)
                ->where('expenses.created_at', '<=', $hasta)
                ->whereIn('expenses.id', self::query_ids_expenses_comision());

            self::aplicar_filtro_moneda($query, $filtros, 'expenses.moneda_id');

            return $query;
        };

        $total = $base()->count();

        $rows = $base()
            ->orderBy('expenses.created_at', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get(['expenses.id', 'expenses.created_at', 'expenses.amount', 'expenses.observations']);

        $registros = [];

        foreach ($rows as $expense) {
            $registros[] = [
                'id'          => $expense->id,
                'fecha'       => $expense->created_at,
                'descripcion' => $expense->observations ?: ('Comisión de cobro #'.$expense->id),
                'monto'       => (float) $expense->amount,
                'link_tipo'   => 'expense',
                'link_id'     => $expense->id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    /**
     * Indexa los `expense_concepts` del usuario por id => nombre, para resolver descripciones sin
     * hacer una query por fila.
     *
     * @param  int $user_id
     * @return array<int, string>
     */
    private static function get_expense_concepts_indexados($user_id)
    {
        return ExpenseConcept::where('user_id', $user_id)->pluck('name', 'id')->toArray();
    }

    /**
     * Gastos del período agrupados por concepto (`expense_concept_id`).
     *
     * 🔴 Usa exactamente el mismo filtro de moneda que `gastos_por_categoria_detalle()`
     * (`query_gastos()` + `aplicar_filtro_moneda()`), para que total y detalle nunca diverjan
     * (regla 08).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return array<int, array{expense_concept_id: int|null, concepto: string, total: float}>
     */
    public static function gastos_por_categoria($user_id, $desde, $hasta, $filtros = [])
    {
        $rows = self::query_gastos($user_id, $desde, $hasta, $filtros)
            ->selectRaw('expenses.expense_concept_id as expense_concept_id, SUM(expenses.amount) as total')
            ->groupBy('expenses.expense_concept_id')
            ->get();

        $conceptos = self::get_expense_concepts_indexados($user_id);

        $resultado = [];

        foreach ($rows as $row) {
            $concept_id = $row->expense_concept_id;
            $nombre = isset($conceptos[$concept_id]) ? $conceptos[$concept_id] : 'Sin concepto';

            $resultado[] = [
                'expense_concept_id' => $concept_id,
                'concepto'           => $nombre,
                'total'              => (float) $row->total,
            ];
        }

        return $resultado;
    }

    /**
     * Detalle paginado de los gastos que componen `gastos_por_categoria()`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function gastos_por_categoria_detalle($user_id, $desde, $hasta, $filtros = [], $page = 1, $per_page = 50)
    {
        $base = function () use ($user_id, $desde, $hasta, $filtros) {
            return self::query_gastos($user_id, $desde, $hasta, $filtros);
        };

        $total = $base()->count();

        $rows = $base()
            ->orderBy('expenses.created_at', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get(['expenses.id', 'expenses.created_at', 'expenses.amount', 'expenses.expense_concept_id', 'expenses.observations']);

        $conceptos = self::get_expense_concepts_indexados($user_id);

        $registros = [];

        foreach ($rows as $expense) {
            $nombre = isset($conceptos[$expense->expense_concept_id]) ? $conceptos[$expense->expense_concept_id] : 'Sin concepto';

            $registros[] = [
                'id'          => $expense->id,
                'fecha'       => $expense->created_at,
                'descripcion' => $nombre.($expense->observations ? ' — '.$expense->observations : ''),
                'monto'       => (float) $expense->amount,
                'link_tipo'   => 'expense',
                'link_id'     => $expense->id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // IVA DEBITO
    // =========================================================================================

    /**
     * Query base de IVA débito (comprobantes de venta autorizados) del período.
     *
     * FUENTE ACTUAL: tabla `afip_tickets` (`resultado = 'A'`, campo `importe_iva`), unida a `sales`
     * para filtrar por usuario.
     *
     * 🔴 Regla 02: filtra por la FECHA FISCAL del comprobante (`FechaFiscalDeComprobanteHelper`:
     * `afip_fecha_emision` y, si es NULL, el día de `created_at`), no solo por `created_at`. Antes
     * `procesar_facturas()` filtraba por `created_at` mientras que el IVA comprado ya filtraba por
     * `issued_at`, y por eso las dos puntas de la posición IVA no cerraban (ver `reportes.md`).
     * 🔴 Misión iva-posicion-fiscal-pv: antes filtraba SOLO por `afip_fecha_emision`, y un ticket con
     * esa columna NULL (histórico, camino legado o importado) quedaba fuera de cualquier período: la
     * Posición Fiscal daba cero. No lo vuelvas a "solo emisión".
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon $desde
     * @param  \Carbon\Carbon $hasta
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion`, `punto_venta` y `cuit`. Sin él, idéntico a antes.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_iva_debito($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = AfipTicket::query()
            ->join('sales', 'sales.id', '=', 'afip_tickets.sale_id')
            ->where('sales.user_id', $user_id)
            ->where('afip_tickets.resultado', 'A');

        FechaFiscalDeComprobanteHelper::aplicar_rango($query, $desde, $hasta);

        // La moneda de una factura de venta es la de la venta; el punto de venta, el del ticket.
        self::aplicar_moneda_operacion($query, $filtros_fiscales, 'sales.moneda_id');
        self::aplicar_punto_venta($query, $filtros_fiscales);

        return $query;
    }

    /**
     * IVA débito (de comprobantes de venta autorizados) del período.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion`, `punto_venta` y `cuit`. Sin él, idéntico a antes.
     * @return float
     */
    public static function iva_debito($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        return (float) self::query_iva_debito($user_id, $desde, $hasta, $filtros_fiscales)->sum('afip_tickets.importe_iva');
    }

    /**
     * Detalle paginado de los comprobantes que componen `iva_debito()`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  int $page
     * @param  int $per_page
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion`, `punto_venta` y `cuit`. Sin él, idéntico a antes.
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function iva_debito_detalle($user_id, $desde, $hasta, $page = 1, $per_page = 50, $filtros_fiscales = [])
    {
        $base = function () use ($user_id, $desde, $hasta, $filtros_fiscales) {
            return self::query_iva_debito($user_id, $desde, $hasta, $filtros_fiscales);
        };

        $total = $base()->count();

        // `fecha` es la fecha fiscal del comprobante (la misma con la que entró al período).
        $rows = $base()
            ->orderByRaw(FechaFiscalDeComprobanteHelper::expresion_sql().' ASC')
            ->orderBy('afip_tickets.id', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get(['afip_tickets.id', DB::raw(FechaFiscalDeComprobanteHelper::expresion_sql().' as fecha'), 'afip_tickets.cbte_numero', 'afip_tickets.importe_iva', 'afip_tickets.sale_id']);

        $registros = [];

        foreach ($rows as $row) {
            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->fecha,
                'descripcion' => 'Comprobante N° '.$row->cbte_numero,
                'monto'       => (float) $row->importe_iva,
                'link_tipo'   => 'sale',
                'link_id'     => $row->sale_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // IVA DE NOTAS DE CREDITO EMITIDAS (debito fiscal cancelado)
    // =========================================================================================

    /**
     * Query base de las notas de crédito emitidas y autorizadas por ARCA en el período.
     *
     * FUENTE ACTUAL: tabla `afip_tickets` (`resultado = 'A'`, campo `importe_iva`), unida a
     * `current_acounts` por `nota_credito_id` para filtrar por usuario.
     *
     * 🔴 Por qué el join va contra `current_acounts` y no contra `sales`: `nota_credito_id` es el
     * campo que DEFINE que un `afip_ticket` es una nota de crédito (`AfipNotaCreditoHelper::
     * create_afip_ticket()` lo escribe y ninguna factura de venta lo tiene), así que el inner join
     * hace estructuralmente imposible que este renglón cuente una factura de venta. Además es el
     * mismo scope de tenant que ya usa `query_devoluciones()` sobre esas mismas notas de crédito:
     * si acá se usara otra fuente, los dos renglones podrían divergir de dueño en silencio.
     *
     * 🔴 No puede duplicar filas: `afip_tickets.nota_credito_id` apunta a la PK de
     * `current_acounts`, así que cada ticket matchea como máximo una fila (no hay fan-out).
     *
     * 🔴 No filtra por `cbte_tipo` a propósito. Una lista blanca de tipos (3, 8, 13, 21, 203, 208,
     * 213) sería un segundo criterio que puede divergir del primero: el día que ARCA habilite otro
     * tipo de nota de crédito, la lista vieja haría DESAPARECER notas de crédito reales del
     * renglón — o sea, subdeclarar el IVA cancelado y pagar de más. Y `cbte_tipo` es `string` en
     * base, así que un `whereIn` con enteros dependería de la coerción de MySQL. Un filtro que
     * puede fallar en silencio hacia el lado de "más impuesto" no va en un reporte fiscal.
     *
     * 🔴 Regla 02: fechado por la FECHA FISCAL (`afip_fecha_emision` o, si falta, `created_at`),
     * igual que `query_iva_debito()`. Las dos puntas del mismo saldo tienen que fechar igual o el
     * neteo no cierra.
     *
     * 🔴 Misión iva-posicion-fiscal-pv: la moneda de una nota de crédito es la de su movimiento de
     * cuenta corriente (o la de su `credit_account` si el movimiento no la tiene), por eso el
     * `leftJoin` a `credit_accounts` (a lo sumo una fila por movimiento: no hay fan-out).
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon $desde
     * @param  \Carbon\Carbon $hasta
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion`, `punto_venta` y `cuit`. Sin él, idéntico a antes.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_iva_notas_credito($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = AfipTicket::query()
            ->join('current_acounts', 'current_acounts.id', '=', 'afip_tickets.nota_credito_id')
            ->leftJoin('credit_accounts', 'credit_accounts.id', '=', 'current_acounts.credit_account_id')
            ->whereNotNull('afip_tickets.nota_credito_id')
            ->where('current_acounts.user_id', $user_id)
            ->where('afip_tickets.resultado', 'A');

        FechaFiscalDeComprobanteHelper::aplicar_rango($query, $desde, $hasta);

        self::aplicar_moneda_de_nota_de_credito($query, $filtros_fiscales);
        self::aplicar_punto_venta($query, $filtros_fiscales);

        return $query;
    }

    /**
     * Filtra por la moneda de la operación una query de notas de crédito (`afip_tickets` unido a
     * `current_acounts` y `credit_accounts`). Reusa `aplicar_filtro_moneda_current_acount()`, que
     * resuelve la moneda efectiva del movimiento.
     *
     * @param  \Illuminate\Database\Eloquent\Builder $query
     * @param  array $filtros_fiscales
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function aplicar_moneda_de_nota_de_credito($query, $filtros_fiscales)
    {
        $moneda = self::moneda_operacion($filtros_fiscales);

        if (!is_null($moneda)) {
            self::aplicar_filtro_moneda_current_acount($query, ['moneda_id' => $moneda]);
        }

        return $query;
    }

    /**
     * IVA de las notas de crédito emitidas en el período: el débito fiscal que se cancela con las
     * notas de crédito ya facturadas ante ARCA.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion`, `punto_venta` y `cuit`. Sin él, idéntico a antes.
     * @return float
     */
    public static function iva_notas_credito($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        return (float) self::query_iva_notas_credito($user_id, $desde, $hasta, $filtros_fiscales)->sum('afip_tickets.importe_iva');
    }

    /**
     * Cuántas notas de crédito autorizadas por ARCA todavía NO tienen su IVA medido.
     *
     * 🔴 Existe para que un cero del renglón "IVA de notas de crédito emitidas" no pueda
     * confundirse con un cero medido. Hasta el 1/9/2026 el IVA de las notas de crédito no se
     * persistía (ver `AfipNotaCreditoHelper::update_afip_ticket()`), así que TODA nota de crédito
     * anterior a ese cambio tiene `importe_iva` en null hasta que se corra
     * `php artisan set_iva_notas_credito`. Sin este contador, un comercio que en agosto emitió
     * $40.000 de IVA en notas de crédito abre el reporte y ve un $0 con la misma cara que un mes
     * sin ninguna devolución — y paga $40.000 de más creyendo que el sistema se lo midió.
     *
     * 🔴 Fechea por `created_at` y NO por `afip_fecha_emision`, que es justo lo contrario de lo que
     * hace el resto de este bloque. El motivo: una nota de crédito sin `importe_iva` tampoco tiene
     * `afip_fecha_emision` (las dos columnas se escriben juntas, ver el comando de backfill), así
     * que filtrar por emisión las dejaría afuera a todas y el contador daría 0 siempre — justo el
     * silencio que este método existe para romper. `created_at` es el mismo proxy que usa el
     * backfill para reconstruir la fecha de emisión, y por el mismo motivo: la fila la crea
     * `AfipNotaCreditoHelper::create_afip_ticket()` en la misma request en la que se le declara el
     * `CbteFch` a ARCA.
     *
     * Acotarlo al período pedido importa: sin eso, el aviso aparecería incluso en un período
     * enteramente posterior al cambio, donde todo está medido. Un aviso que sale siempre se
     * convierte en ruido y deja de leerse, que es la forma más silenciosa de perder una advertencia.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion`, `punto_venta` y `cuit`. Sin él, idéntico a antes.
     * @return int
     */
    public static function notas_credito_sin_medir($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = AfipTicket::query()
            ->join('current_acounts', 'current_acounts.id', '=', 'afip_tickets.nota_credito_id')
            ->leftJoin('credit_accounts', 'credit_accounts.id', '=', 'current_acounts.credit_account_id')
            ->whereNotNull('afip_tickets.nota_credito_id')
            ->where('current_acounts.user_id', $user_id)
            ->where('afip_tickets.resultado', 'A')
            ->whereNull('afip_tickets.importe_iva')
            ->where('afip_tickets.created_at', '>=', $desde)
            ->where('afip_tickets.created_at', '<=', $hasta);

        // Mismos filtros fiscales que el renglón de IVA de notas de crédito: el aviso tiene que
        // hablar de las mismas notas que el número que acompaña.
        self::aplicar_moneda_de_nota_de_credito($query, $filtros_fiscales);
        self::aplicar_punto_venta($query, $filtros_fiscales);

        return (int) $query->count();
    }

    /**
     * Detalle paginado de los comprobantes que componen `iva_notas_credito()`.
     *
     * `link_tipo` es `current_acount` y `link_id` es el `nota_credito_id`: el comprobante real que
     * el usuario quiere abrir es el movimiento de la nota de crédito, no el `afip_ticket` (mismo
     * criterio que `devoluciones_detalle()`, y `current_acount` ya está mapeado en el modal de
     * detalle de la SPA).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  int $page
     * @param  int $per_page
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion`, `punto_venta` y `cuit`. Sin él, idéntico a antes.
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function iva_notas_credito_detalle($user_id, $desde, $hasta, $page = 1, $per_page = 50, $filtros_fiscales = [])
    {
        $base = function () use ($user_id, $desde, $hasta, $filtros_fiscales) {
            return self::query_iva_notas_credito($user_id, $desde, $hasta, $filtros_fiscales);
        };

        $total = $base()->count();

        // Las columnas van calificadas con `afip_tickets.`: con el join a `current_acounts` en el
        // medio, un `id` pelado traería la PK del movimiento de cuenta corriente y `link_id`
        // apuntaría al comprobante equivocado.
        $rows = $base()
            ->orderByRaw(FechaFiscalDeComprobanteHelper::expresion_sql().' ASC')
            ->orderBy('afip_tickets.id', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get([
                'afip_tickets.id',
                DB::raw(FechaFiscalDeComprobanteHelper::expresion_sql().' as fecha'),
                'afip_tickets.cbte_numero',
                'afip_tickets.importe_iva',
                'afip_tickets.nota_credito_id',
            ]);

        $registros = [];

        foreach ($rows as $row) {
            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->fecha,
                'descripcion' => 'Nota de crédito N° '.$row->cbte_numero,
                'monto'       => (float) $row->importe_iva,
                'link_tipo'   => 'current_acount',
                'link_id'     => $row->nota_credito_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // IVA CREDITO (facturas de compra + IVA de gastos)
    // =========================================================================================

    /**
     * Query base de facturas de compra con IVA (una de las dos fuentes de `iva_credito`).
     *
     * FUENTE ACTUAL: tabla `provider_order_afip_tickets` (campo `total_iva`), fechada por `issued_at`
     * (fecha de emisión, consistente con `iva_debito`).
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon|string $desde
     * @param  \Carbon\Carbon|string $hasta
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion` (esta fuente no tiene punto de venta: lo ignora). Sin él, idéntico a antes.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_iva_credito_compras($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        // Los filtros de abajo comparan contra la columna cruda (sin `date()`, para no anular el
        // índice), así que dependen de que `$hasta` traiga la hora del final del día. Hoy todos los
        // llamadores ya la pasan por `rango()`, pero eso es una garantía del contexto: normalizar
        // acá la vuelve local. `rango()` es idempotente, así que volver a llamarla no cambia nada.
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = ProviderOrderAfipTicket::query()
            // Sin las facturas de compras borradas ni las que nunca llegaron a colgar de una
            // compra (misión factura-compra-tres-defectos, 9/10/2026): ver el scope en el modelo.
            ->deCompraExistente()
            ->where('user_id', $user_id)
            ->whereNotNull('total_iva')
            ->where('issued_at', '>=', $desde)
            ->where('issued_at', '<=', $hasta);

        // La moneda de una factura de compra es la de su compra (misión iva-posicion-fiscal-pv).
        return self::aplicar_moneda_de_compra($query, $filtros_fiscales);
    }

    /**
     * Query base de gastos con IVA (segunda fuente de `iva_credito`).
     *
     * FUENTE ACTUAL: tabla `expenses` (campo `importe_iva`), fechada por `created_at` (los gastos no
     * tienen un campo de fecha de emisión separado).
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon|string $desde
     * @param  \Carbon\Carbon|string $hasta
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion` (esta fuente no tiene punto de venta: lo ignora). Sin él, idéntico a antes.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_iva_credito_gastos($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        // Ver el comentario de `query_iva_credito_compras()`: el rango se normaliza acá para que el
        // filtro sobre la columna cruda no dependa de que el llamador ya lo haya hecho.
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = Expense::query()
            ->where('user_id', $user_id)
            ->whereNotNull('importe_iva')
            ->where('created_at', '>=', $desde)
            ->where('created_at', '<=', $hasta);

        // Un gasto tiene su propia moneda (misión iva-posicion-fiscal-pv).
        return self::aplicar_moneda_operacion($query, $filtros_fiscales, 'expenses.moneda_id');
    }

    /**
     * IVA crédito del período: IVA de facturas de compra + IVA de gastos.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion` (esta fuente no tiene punto de venta: lo ignora). Sin él, idéntico a antes.
     * @return float
     */
    public static function iva_credito($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $total_compras = (float) self::query_iva_credito_compras($user_id, $desde, $hasta, $filtros_fiscales)->sum('total_iva');
        $total_gastos = (float) self::query_iva_credito_gastos($user_id, $desde, $hasta, $filtros_fiscales)->sum('importe_iva');

        return $total_compras + $total_gastos;
    }

    /**
     * Detalle paginado de `iva_credito()`: une (UNION ALL en SQL) las dos fuentes —facturas de
     * compra y gastos— para poder paginar sobre el conjunto combinado sin traer todo a memoria
     * (regla 06). No se usa `groupBy()` en ningún punto, así que reusar el builder para `count()` y
     * luego `get()` es seguro (regla 05 aplica a clonar DESPUES de un groupBy, no a esto).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  int $page
     * @param  int $per_page
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion` (esta fuente no tiene punto de venta: lo ignora). Sin él, idéntico a antes.
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function iva_credito_detalle($user_id, $desde, $hasta, $page = 1, $per_page = 50, $filtros_fiscales = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $base_union = function () use ($user_id, $desde, $hasta, $filtros_fiscales) {

            $compras = self::query_iva_credito_compras($user_id, $desde, $hasta, $filtros_fiscales)
                ->selectRaw("id, issued_at as fecha, CONCAT('Factura de compra ', COALESCE(code, id)) as descripcion, total_iva as monto, 'provider_order' as link_tipo, provider_order_id as link_id");

            $gastos = self::query_iva_credito_gastos($user_id, $desde, $hasta, $filtros_fiscales)
                ->selectRaw("id, created_at as fecha, CONCAT('IVA de gasto #', id) as descripcion, importe_iva as monto, 'expense' as link_tipo, id as link_id");

            return $compras->unionAll($gastos);
        };

        $total = $base_union()->count();

        $rows = $base_union()
            ->orderBy('fecha', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get();

        $registros = [];

        foreach ($rows as $row) {
            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->fecha,
                'descripcion' => $row->descripcion,
                'monto'       => (float) $row->monto,
                'link_tipo'   => $row->link_tipo,
                'link_id'     => $row->link_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // PERCEPCIONES Y RETENCIONES SUFRIDAS (como comprador, en facturas de compra)
    // =========================================================================================

    /**
     * Percepciones sufridas (IVA e IIBB) en facturas de compra del período.
     *
     * FUENTE ACTUAL: tabla `provider_order_afip_tickets` (campos `percepcion_iva`,
     * `percepcion_iibb`), fechada por `issued_at`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion` (esta fuente no tiene punto de venta: lo ignora). Sin él, idéntico a antes.
     * @return array{iva: float, iibb: float}
     */
    public static function percepciones_sufridas($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = ProviderOrderAfipTicket::query()
            // Sin las facturas de compras borradas ni las que nunca llegaron a colgar de una
            // compra (misión factura-compra-tres-defectos, 9/10/2026): ver el scope en el modelo.
            ->deCompraExistente()
            ->where('user_id', $user_id)
            ->where('issued_at', '>=', $desde)
            ->where('issued_at', '<=', $hasta);

        // La moneda de una percepción es la de la compra de la que sale (misión iva-posicion-fiscal-pv).
        $row = self::aplicar_moneda_de_compra($query, $filtros_fiscales)
            ->selectRaw('SUM(percepcion_iva) as iva, SUM(percepcion_iibb) as iibb')
            ->first();

        return [
            'iva'  => $row ? (float) $row->iva : 0.0,
            'iibb' => $row ? (float) $row->iibb : 0.0,
        ];
    }

    /**
     * Detalle paginado de las percepciones que componen `percepciones_sufridas()`. Una misma factura
     * puede aportar hasta dos registros (uno por impuesto) si tiene ambas percepciones cargadas.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function percepciones_sufridas_detalle($user_id, $desde, $hasta, $page = 1, $per_page = 50)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $base = function () use ($user_id, $desde, $hasta) {
            return ProviderOrderAfipTicket::query()
                // Sin las facturas de compras borradas ni las que nunca llegaron a colgar de una
                // compra (misión factura-compra-tres-defectos, 9/10/2026): ver el scope en el modelo.
                ->deCompraExistente()
                ->where('user_id', $user_id)
                ->where('issued_at', '>=', $desde)
                ->where('issued_at', '<=', $hasta)
                ->where(function ($q) {
                    $q->where('percepcion_iva', '>', 0)->orWhere('percepcion_iibb', '>', 0);
                });
        };

        $total = $base()->count();

        $rows = $base()
            ->orderBy('issued_at', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get(['id', 'issued_at', 'code', 'percepcion_iva', 'percepcion_iibb', 'provider_order_id']);

        $registros = [];

        foreach ($rows as $row) {

            if ((float) $row->percepcion_iva > 0) {
                $registros[] = [
                    'id'          => $row->id.'-iva',
                    'fecha'       => $row->issued_at,
                    'descripcion' => 'Percepción IVA — Comprobante '.$row->code,
                    'monto'       => (float) $row->percepcion_iva,
                    'link_tipo'   => 'provider_order',
                    'link_id'     => $row->provider_order_id,
                ];
            }

            if ((float) $row->percepcion_iibb > 0) {
                $registros[] = [
                    'id'          => $row->id.'-iibb',
                    'fecha'       => $row->issued_at,
                    'descripcion' => 'Percepción IIBB — Comprobante '.$row->code,
                    'monto'       => (float) $row->percepcion_iibb,
                    'link_tipo'   => 'provider_order',
                    'link_id'     => $row->provider_order_id,
                ];
            }
        }

        return [
            'registros' => $registros,
            // Total de FILAS de detalle (no de facturas): puede diferir del count() de la query base
            // si alguna factura aporta 2 registros; se calcula sobre el array ya materializado de esta
            // página más las páginas restantes estimadas no aplica acá — se deja el count() de filas
            // de la tabla origen como aproximación, documentado como deuda baja (ver reporte final).
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    /**
     * Detalle paginado de las percepciones de IVA sufridas que componen
     * `percepciones_sufridas()['iva']` (Grupo 226, Prompt 02 — drill-down `concepto=percepciones_iva`).
     *
     * 🔴 A diferencia de `percepciones_sufridas_detalle()` (que mezcla filas de IVA e IIBB en el
     * mismo listado, pensado para una vista humana que muestra ambas), acá el filtro
     * `percepcion_iva > 0` se aplica en SQL antes de paginar, para que el drill-down de la tarjeta
     * de IVA nunca traiga una fila de IIBB (regla 04 del prompt: el total tiene que cerrar exacto).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  int $page
     * @param  int $per_page
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion` (esta fuente no tiene punto de venta: lo ignora). Sin él, idéntico a antes.
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function percepciones_iva_detalle($user_id, $desde, $hasta, $page = 1, $per_page = 50, $filtros_fiscales = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $base = function () use ($user_id, $desde, $hasta, $filtros_fiscales) {
            $query = ProviderOrderAfipTicket::query()
                // Sin las facturas de compras borradas ni las que nunca llegaron a colgar de una
                // compra (misión factura-compra-tres-defectos, 9/10/2026): ver el scope en el modelo.
                ->deCompraExistente()
                ->where('user_id', $user_id)
                ->where('issued_at', '>=', $desde)
                ->where('issued_at', '<=', $hasta)
                ->where('percepcion_iva', '>', 0);

            return self::aplicar_moneda_de_compra($query, $filtros_fiscales);
        };

        $total = $base()->count();

        $rows = $base()
            ->orderBy('issued_at', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get(['id', 'issued_at', 'code', 'percepcion_iva', 'provider_order_id']);

        $registros = [];

        foreach ($rows as $row) {
            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->issued_at,
                'descripcion' => 'Percepción IVA — Comprobante '.$row->code,
                'monto'       => (float) $row->percepcion_iva,
                'link_tipo'   => 'provider_order',
                'link_id'     => $row->provider_order_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    /**
     * Detalle paginado de las percepciones de IIBB sufridas que componen
     * `percepciones_sufridas()['iibb']` (Grupo 226, Prompt 02 — drill-down `concepto=percepciones_iibb`).
     * Mismo criterio que `percepciones_iva_detalle()`: filtra `percepcion_iibb > 0` en SQL antes de
     * paginar, para no mezclar filas de IVA.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function percepciones_iibb_detalle($user_id, $desde, $hasta, $page = 1, $per_page = 50)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $base = function () use ($user_id, $desde, $hasta) {
            return ProviderOrderAfipTicket::query()
                // Sin las facturas de compras borradas ni las que nunca llegaron a colgar de una
                // compra (misión factura-compra-tres-defectos, 9/10/2026): ver el scope en el modelo.
                ->deCompraExistente()
                ->where('user_id', $user_id)
                ->where('issued_at', '>=', $desde)
                ->where('issued_at', '<=', $hasta)
                ->where('percepcion_iibb', '>', 0);
        };

        $total = $base()->count();

        $rows = $base()
            ->orderBy('issued_at', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get(['id', 'issued_at', 'code', 'percepcion_iibb', 'provider_order_id']);

        $registros = [];

        foreach ($rows as $row) {
            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->issued_at,
                'descripcion' => 'Percepción IIBB — Comprobante '.$row->code,
                'monto'       => (float) $row->percepcion_iibb,
                'link_tipo'   => 'provider_order',
                'link_id'     => $row->provider_order_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    /**
     * Retenciones sufridas (IVA, IIBB, Ganancias) del período.
     *
     * FUENTE ACTUAL: tabla `retenciones_sufridas` (un registro por CERTIFICADO), fechada por
     * `fecha` — la del certificado, que es la que decide en qué período fiscal entra la retención.
     *
     * 🔴 CAMBIÓ LA FUENTE EL 17/9/2026 (misión compras-factura-manual-alicuotas). Hasta ese día
     * esto leía `provider_order_afip_tickets.retencion_*`, o sea la factura de COMPRA. Estaba en el
     * lugar equivocado: una retención la practica el CLIENTE cuando te paga, no el proveedor cuando
     * te factura, así que ahora se carga en el cobro de la cuenta corriente. Las retenciones que ya
     * estaban cargadas en las facturas las trajo la migración de datos
     * `migrar_retenciones_de_facturas_de_compra` (con `origen = migracion_factura_compra`), así que
     * ningún período viejo cambia de número. Las columnas viejas siguen ahí, sin leerse.
     *
     * Las fórmulas de PosicionFiscalHelper NO cambiaron: siguen restando exactamente lo mismo.
     *
     * 🔴 `otros` Y `otros_detalle` (misión retenciones-abm-impuestos, 8/10/2026) son los
     * certificados de los impuestos propios del comercio (`imp_<id>`). Van APARTE de
     * `iva`/`iibb`/`ganancias`, que se calculan con la query de siempre y no cambian ni un peso: un
     * impuesto nuevo es INFORMATIVO, no resta contra ningún saldo. `otros` es la suma de todos y
     * `otros_detalle` un renglón por impuesto (`impuesto`, `nombre`, `monto`), solo los de monto
     * distinto de cero y ordenados por nombre. Un valor de `impuesto` que no sea ninguno de los tres
     * ni un `imp_<id>` no entra en ningún lado (como antes de esta misión).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion` (esta fuente no tiene punto de venta: lo ignora). Sin él, idéntico a antes.
     * @return array{iva: float, iibb: float, ganancias: float, otros: float, otros_detalle: array}
     */
    public static function retenciones_sufridas($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = RetencionSufrida::query()
            ->where('user_id', $user_id)
            ->whereDate('fecha', '>=', $desde)
            ->whereDate('fecha', '<=', $hasta);

        // La moneda de una retención es la de su cobro (misión iva-posicion-fiscal-pv).
        $row = self::aplicar_moneda_de_retencion($query, $filtros_fiscales)
            ->selectRaw("SUM(CASE WHEN impuesto = 'iva' THEN importe ELSE 0 END) as iva")
            ->selectRaw("SUM(CASE WHEN impuesto = 'iibb' THEN importe ELSE 0 END) as iibb")
            ->selectRaw("SUM(CASE WHEN impuesto = 'ganancias' THEN importe ELSE 0 END) as ganancias")
            ->first();

        $otros_detalle = self::retenciones_sufridas_de_otros_impuestos($user_id, $desde, $hasta, $filtros_fiscales);

        $otros = 0.0;

        foreach ($otros_detalle as $renglon) {

            $otros += $renglon['monto'];
        }

        return [
            'iva'           => $row ? (float) $row->iva : 0.0,
            'iibb'          => $row ? (float) $row->iibb : 0.0,
            'ganancias'     => $row ? (float) $row->ganancias : 0.0,
            'otros'         => $otros,
            'otros_detalle' => $otros_detalle,
        ];
    }

    /**
     * Las retenciones sufridas del período de los impuestos propios del comercio (`imp_<id>`), uno
     * por impuesto. Es la mitad "otros" de retenciones_sufridas().
     *
     * Se agrupa por el texto de `impuesto` y se filtra en PHP con la misma lectura estricta de
     * RetencionImpuesto::id_de_clave(): son pocas filas (un renglón por impuesto del comercio) y así
     * no se depende de cómo escapa un LIKE cada motor. Lo que ya es iva/iibb/ganancias se deja afuera
     * en la query, de modo que ningún certificado puede contarse en las dos mitades.
     *
     * @param  int $user_id
     * @param  string $desde Ya normalizado por rango().
     * @param  string $hasta Ya normalizado por rango().
     * @param  array $filtros_fiscales `moneda_operacion` (misión iva-posicion-fiscal-pv): la mitad "otros"
     *                                 se filtra igual que `iva`/`iibb`/`ganancias` para que el total y el
     *                                 detalle de la tarjeta de retenciones sigan cerrando.
     * @return array<int, array{impuesto: string, nombre: string, monto: float}> Ordenado por nombre.
     */
    private static function retenciones_sufridas_de_otros_impuestos($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        $query = RetencionSufrida::query()
            ->where('user_id', $user_id)
            ->whereDate('fecha', '>=', $desde)
            ->whereDate('fecha', '<=', $hasta)
            ->whereNotIn('impuesto', RetencionSufrida::IMPUESTOS);

        $rows = self::aplicar_moneda_de_retencion($query, $filtros_fiscales)
            ->groupBy('impuesto')
            ->selectRaw('impuesto, SUM(importe) as monto')
            ->get();

        $montos = [];

        foreach ($rows as $row) {

            $impuesto_id = RetencionImpuesto::id_de_clave($row->impuesto);

            if ($impuesto_id > 0 && (float) $row->monto != 0.0) {

                $montos[$impuesto_id] = (float) $row->monto;
            }
        }

        if (count($montos) == 0) {

            return [];
        }

        $nombres = RetencionImpuesto::where('user_id', $user_id)
                                    ->whereIn('id', array_keys($montos))
                                    ->pluck('name', 'id')
                                    ->all();

        $detalle = [];

        foreach ($montos as $impuesto_id => $monto) {

            $detalle[] = [
                'impuesto' => RetencionImpuesto::clave($impuesto_id),
                'nombre'   => RetencionSufrida::nombre_impuesto(RetencionImpuesto::clave($impuesto_id), $user_id, $nombres),
                'monto'    => $monto,
            ];
        }

        usort($detalle, function ($a, $b) {

            $por_nombre = strcmp(mb_strtolower($a['nombre'], 'UTF-8'), mb_strtolower($b['nombre'], 'UTF-8'));

            return $por_nombre != 0 ? $por_nombre : strcmp($a['impuesto'], $b['impuesto']);
        });

        return $detalle;
    }

    /**
     * Detalle paginado de las retenciones que componen `retenciones_sufridas()`. Un registro por
     * certificado (antes una misma factura aportaba hasta tres).
     *
     * 🔴 EL DRILL-DOWN CAMBIÓ DE DESTINO. Antes toda fila llevaba a la compra (`provider_order`),
     * porque ahí vivía el dato. Ahora el comprobante de origen de una retención es el COBRO, así
     * que va a `current_acount` — el mismo `link_tipo` que ya usan cobranzas y notas de crédito, y
     * que la SPA tiene montado. Las filas que trajo la migración de datos no tienen cobro: esas
     * siguen llevando a la compra de la que salieron, para que el histórico se pueda auditar igual.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  int $page
     * @param  int $per_page
     * @param  array $filtros_fiscales Opcional (misión iva-posicion-fiscal-pv): `moneda_operacion` (esta fuente no tiene punto de venta: lo ignora). Sin él, idéntico a antes.
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function retenciones_sufridas_detalle($user_id, $desde, $hasta, $page = 1, $per_page = 50, $filtros_fiscales = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $base = function () use ($user_id, $desde, $hasta, $filtros_fiscales) {
            $query = RetencionSufrida::query()
                ->where('retenciones_sufridas.user_id', $user_id)
                ->whereDate('retenciones_sufridas.fecha', '>=', $desde)
                ->whereDate('retenciones_sufridas.fecha', '<=', $hasta)
                /*
                 * `!= 0` y no `> 0`: el total de arriba es un SUM() que incluye los importes
                 * negativos (un ajuste), así que filtrarlos acá dejaría un detalle que no suma su
                 * propio total. Es la clase de discrepancia que hace que alguien audite el renglón
                 * y no encuentre la diferencia.
                 */
                ->where('retenciones_sufridas.importe', '!=', 0);

            // La moneda de una retención es la de su cobro (misión iva-posicion-fiscal-pv).
            return self::aplicar_moneda_de_retencion($query, $filtros_fiscales);
        };

        $total = $base()->count();

        $rows = $base()
            /*
             * El join es para el drill-down de las filas migradas: la compra a la que hay que
             * llevar es la del ticket, y guardar acá el `provider_order_id` denormalizado sería un
             * segundo lugar donde el mismo dato se puede desincronizar. `left` porque la factura de
             * origen puede haberse borrado, y ahí la fila igual tiene que listarse (sin link).
             */
            ->leftJoin('provider_order_afip_tickets', 'provider_order_afip_tickets.id', '=', 'retenciones_sufridas.provider_order_afip_ticket_id')
            ->leftJoin('clients', 'clients.id', '=', 'retenciones_sufridas.client_id')
            ->orderBy('retenciones_sufridas.fecha', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get([
                'retenciones_sufridas.id as id',
                'retenciones_sufridas.fecha as fecha',
                'retenciones_sufridas.impuesto as impuesto',
                'retenciones_sufridas.numero_certificado as numero_certificado',
                'retenciones_sufridas.importe as importe',
                'retenciones_sufridas.current_acount_id as current_acount_id',
                'clients.name as client_name',
                'provider_order_afip_tickets.provider_order_id as provider_order_id',
            ]);

        /*
         * Los nombres de los impuestos propios de esta página, en UNA consulta: el listado no puede
         * hacer una por fila.
         */
        $ids_de_impuestos = [];

        foreach ($rows as $row) {

            $impuesto_id = RetencionImpuesto::id_de_clave($row->impuesto);

            if ($impuesto_id > 0) {

                $ids_de_impuestos[] = $impuesto_id;
            }
        }

        $nombres = [];

        if (count($ids_de_impuestos) > 0) {

            $nombres = RetencionImpuesto::where('user_id', $user_id)
                                        ->whereIn('id', array_unique($ids_de_impuestos))
                                        ->pluck('name', 'id')
                                        ->all();
        }

        $registros = [];

        foreach ($rows as $row) {

            list($link_tipo, $link_id) = self::link_de_retencion($row);

            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->fecha,
                'descripcion' => self::descripcion_de_retencion($row, $nombres),
                'monto'       => (float) $row->importe,
                'link_tipo'   => $link_tipo,
                'link_id'     => $link_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    /**
     * A qué comprobante lleva una fila del detalle de retenciones: al cobro donde se cargó el
     * certificado, o —si es una fila que trajo la migración de datos— a la compra de la que salió.
     * Sin ninguno de los dos, no hay link (la SPA ya no dibuja el clic cuando `link_id` viene nulo).
     *
     * @param  object $row Fila del `get()` de retenciones_sufridas_detalle().
     * @return array{0: string|null, 1: int|null}
     */
    private static function link_de_retencion($row)
    {
        if (!is_null($row->current_acount_id)) {

            return ['current_acount', $row->current_acount_id];
        }

        if (!is_null($row->provider_order_id)) {

            return ['provider_order', $row->provider_order_id];
        }

        return [null, null];
    }

    /**
     * Texto de una fila del detalle: impuesto + de quién vino (el cliente que retuvo) + número de
     * certificado, con los dos últimos solo si están cargados.
     *
     * @param  object $row
     * @param  array  $nombres Mapa `[id => nombre]` de los impuestos propios de la página.
     * @return string
     */
    private static function descripcion_de_retencion($row, $nombres = [])
    {
        $descripcion = 'Retención '.RetencionSufrida::nombre_impuesto($row->impuesto, null, $nombres);

        if (!is_null($row->client_name) && $row->client_name !== '') {

            $descripcion .= ' — '.$row->client_name;
        }

        if (!is_null($row->numero_certificado) && $row->numero_certificado !== '') {

            $descripcion .= ' — Certificado '.$row->numero_certificado;
        }

        return $descripcion;
    }

    // =========================================================================================
    // IIBB DETERMINADO (desde sale_taxes)
    // =========================================================================================

    /**
     * IIBB devengado en el período, reconstruido desde `sale_taxes`.
     *
     * FUENTE ACTUAL: tabla `sale_taxes` (config de impuestos sobre ventas, Capa 2 del motor de
     * precios) + `article_sale` (líneas vendidas).
     *
     * ⚠️ LIMITACION CONOCIDA (deuda técnica MEDIA, no se resuelve en este prompt): el sistema no
     * persiste un snapshot histórico del monto de IIBB efectivamente cobrado en cada línea de venta
     * — `sale_taxes` es una tabla de CONFIGURACION de alícuotas (se usa para calcular el precio de
     * etiqueta en `ArticlePricesHelper::aplicar_sale_taxes()`), no un libro de movimientos como
     * `article_sale.iva_percentage` (que sí persiste el % de IVA vigente al momento de la venta).
     * Este método hace una reconstrucción BEST-EFFORT: aplica la alícuota ACTUAL de cada `sale_tax`
     * activo sobre el `price_sin_iva` de las líneas vendidas en el período a las que ese impuesto le
     * aplica (`apply_to_all`, o vínculo puntual vía `article_sale_tax`). Si el usuario cambió el
     * porcentaje del impuesto durante el período consultado, el número no va a coincidir
     * exactamente con lo efectivamente trasladado en ventas viejas. Si esto se vuelve un problema
     * real (reportes fiscales que necesiten exactitud retroactiva), habría que agregar una columna
     * de snapshot en `article_sale` análoga a `iva_percentage`, igual que hizo el prompt 261 con el
     * IVA.
     *
     * Fórmula (derivada de la fórmula de división que usa `aplicar_sale_taxes()`,
     * `precio_final = precio_base / (1 - alicuota/100)`): el monto del impuesto trasladado es
     * `precio_final * alicuota / 100`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @return float
     */
    public static function iibb_determinado($user_id, $desde, $hasta)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $sale_taxes = SaleTax::where('user_id', $user_id)->where('activo', 1)->get();

        if ($sale_taxes->isEmpty()) {
            return 0.0;
        }

        $total = 0.0;

        foreach ($sale_taxes as $sale_tax) {

            $query = self::query_lineas_para_sale_tax($user_id, $desde, $hasta, $sale_tax);

            $row = $query->selectRaw('SUM(article_sale.price_sin_iva * article_sale.amount) as base')->first();

            $base_gravada = $row ? (float) $row->base : 0.0;

            // monto = precio_final * alicuota/100 (ver derivacion en el PHPDoc del metodo)
            $total += $base_gravada * ((float) $sale_tax->percentage / 100);
        }

        return $total;
    }

    /**
     * Query base de líneas vendidas alcanzadas por un `sale_tax` puntual (todas si `apply_to_all`,
     * o solo las vinculadas vía `article_sale_tax` si no).
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon|string $desde
     * @param  \Carbon\Carbon|string $hasta
     * @param  \App\Models\SaleTax $sale_tax
     * @return \Illuminate\Database\Query\Builder
     */
    private static function query_lineas_para_sale_tax($user_id, $desde, $hasta, $sale_tax)
    {
        // Ver el comentario de `query_iva_credito_compras()`: el rango se normaliza acá para que el
        // filtro sobre la columna cruda no dependa de que el llamador ya lo haya hecho.
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = DB::table('article_sale')
            ->join('sales', 'sales.id', '=', 'article_sale.sale_id')
            ->where('sales.user_id', $user_id)
            ->where('sales.terminada', 1)
            ->whereNull('sales.deleted_at')
            ->where(function ($sub) {
                // Equivalente al scope Sale::scopeSoloVentasReales, hecho en query builder plano
                // porque acá se parte de DB::table (no de un modelo Eloquent).
                $sub->whereNull('sales.is_consolidacion_facturacion')
                    ->orWhere('sales.is_consolidacion_facturacion', 0);
            })
            ->where('sales.created_at', '>=', $desde)
            ->where('sales.created_at', '<=', $hasta);

        if (!$sale_tax->apply_to_all) {
            $query->whereIn('article_sale.article_id', function ($sub) use ($sale_tax) {
                $sub->select('article_id')
                    ->from('article_sale_tax')
                    ->where('sale_tax_id', $sale_tax->id);
            });
        }

        return $query;
    }

    /**
     * Detalle paginado (best-effort, ver limitación en `iibb_determinado()`) de las líneas que
     * componen el IIBB determinado del período. Arma un `UNION ALL` en SQL —uno por cada `sale_tax`
     * activo, cada uno con su propia alícuota ya aplicada en la query— para paginar sobre el
     * conjunto combinado sin traer todo a memoria (regla 06).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function iibb_determinado_detalle($user_id, $desde, $hasta, $page = 1, $per_page = 50)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $sale_taxes = SaleTax::where('user_id', $user_id)->where('activo', 1)->get();

        if ($sale_taxes->isEmpty()) {
            return [
                'registros' => [],
                'total'     => 0,
                'page'      => (int) $page,
                'per_page'  => (int) $per_page,
            ];
        }

        $base_union = function () use ($user_id, $desde, $hasta, $sale_taxes) {

            $union = null;

            foreach ($sale_taxes as $sale_tax) {

                // Alicuota y nombre del impuesto, ligados por bindings al selectRaw (no interpolados
                // directamente en el string SQL).
                $percentage = (float) $sale_tax->percentage;
                $nombre = $sale_tax->name;

                $q = self::query_lineas_para_sale_tax($user_id, $desde, $hasta, $sale_tax)
                    ->selectRaw(
                        "article_sale.id as id,
                         sales.created_at as fecha,
                         CONCAT(?, ' — Venta N° ', sales.num) as descripcion,
                         (article_sale.price_sin_iva * article_sale.amount * ? / 100) as monto,
                         'sale' as link_tipo,
                         sales.id as link_id",
                        [$nombre, $percentage]
                    );

                $union = is_null($union) ? $q : $union->unionAll($q);
            }

            return $union;
        };

        $total = $base_union()->count();

        $rows = $base_union()
            ->orderBy('fecha', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get();

        $registros = [];

        foreach ($rows as $row) {
            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->fecha,
                'descripcion' => $row->descripcion,
                'monto'       => (float) $row->monto,
                'link_tipo'   => $row->link_tipo,
                'link_id'     => $row->link_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // COBRANZAS (plata efectivamente entrada: mostrador + cuenta corriente)
    // =========================================================================================

    /**
     * Query base de ventas cobradas en el mostrador (sin pasar por cuenta corriente): ventas sin
     * cliente, o con `omitir_en_cuenta_corriente` activo.
     *
     * FUENTE ACTUAL: tabla `sales`.
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon $desde
     * @param  \Carbon\Carbon $hasta
     * @param  array $filtros `moneda_id`, `address_id`, `employee_id`, `price_type_id`.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_cobranzas_mostrador($user_id, $desde, $hasta, $filtros)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = Sale::query()
            ->soloVentasReales()
            ->where('sales.user_id', $user_id);

        // Con la opción de cobros por entregar prendida, cuentan también las ventas de contado
        // pendientes de entrega (apagada: el `terminada = 1` de siempre).
        \App\Http\Controllers\Helpers\sale\CobrosPorEntregarHelper::aplicar_filtro_de_terminada($query, $user_id, 'sales');

        $query->where(function ($q) {
                $q->whereNull('sales.client_id')->orWhere('sales.omitir_en_cuenta_corriente', 1);
            })
            ->where('sales.created_at', '>=', $desde)
            ->where('sales.created_at', '<=', $hasta);

        self::aplicar_filtro_moneda($query, $filtros, 'sales.moneda_id');

        if (!empty($filtros['address_id'])) {
            $query->where('sales.address_id', $filtros['address_id']);
        }

        if (!empty($filtros['employee_id'])) {
            $query->where('sales.employee_id', $filtros['employee_id']);
        }

        if (!empty($filtros['price_type_id'])) {
            $query->where('sales.price_type_id', $filtros['price_type_id']);
        }

        // Filtro por caja (Grupo 226, Flujo de Caja): `sales.caja_id` existe en la tabla, a
        // diferencia de `current_acounts` (ver deuda técnica documentada en los métodos de CC).
        if (!empty($filtros['caja_id'])) {
            $query->where('sales.caja_id', $filtros['caja_id']);
        }

        return $query;
    }

    /**
     * Query base de cobranzas de cuenta corriente (pagos de clientes).
     *
     * FUENTE ACTUAL: tabla `current_acounts` (`status = 'pago_from_client'`, `client_id` no nulo).
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon $desde
     * @param  \Carbon\Carbon $hasta
     * @param  array $filtros `moneda_id`, `employee_id`.
     * @return \Illuminate\Database\Query\Builder
     */
    private static function query_cobranzas_cuenta_corriente($user_id, $desde, $hasta, $filtros)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = CurrentAcount::query()
            ->leftJoin('credit_accounts', 'credit_accounts.id', '=', 'current_acounts.credit_account_id')
            ->where('current_acounts.user_id', $user_id)
            ->where('current_acounts.status', 'pago_from_client')
            ->whereNotNull('current_acounts.client_id')
            ->whereNotNull('current_acounts.haber')
            ->where('current_acounts.created_at', '>=', $desde)
            ->where('current_acounts.created_at', '<=', $hasta);

        self::aplicar_filtro_moneda_current_acount($query, $filtros);

        if (!empty($filtros['employee_id'])) {
            $query->where('current_acounts.employee_id', $filtros['employee_id']);
        }

        return $query;
    }

    /**
     * Plata efectivamente entrada en el período (mostrador + cobranzas de cuenta corriente).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return float
     */
    public static function cobranzas($user_id, $desde, $hasta, $filtros = [])
    {
        $mostrador = (float) self::query_cobranzas_mostrador($user_id, $desde, $hasta, $filtros)->sum('sales.total');
        $cuenta_corriente = (float) self::query_cobranzas_cuenta_corriente($user_id, $desde, $hasta, $filtros)->sum('current_acounts.haber');

        return $mostrador + $cuenta_corriente;
    }

    /**
     * Detalle paginado de `cobranzas()`: UNION ALL en SQL de las dos fuentes (mostrador + cuenta
     * corriente), paginado sobre el conjunto combinado (regla 06).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function cobranzas_detalle($user_id, $desde, $hasta, $filtros = [], $page = 1, $per_page = 50)
    {
        $base_union = function () use ($user_id, $desde, $hasta, $filtros) {

            $mostrador = self::query_cobranzas_mostrador($user_id, $desde, $hasta, $filtros)
                ->selectRaw("sales.id as id, sales.created_at as fecha, CONCAT('Venta mostrador N° ', sales.num) as descripcion, sales.total as monto, 'sale' as link_tipo, sales.id as link_id");

            $cc = self::query_cobranzas_cuenta_corriente($user_id, $desde, $hasta, $filtros)
                ->selectRaw("current_acounts.id as id, current_acounts.created_at as fecha, CONCAT('Cobranza CC — ', COALESCE(current_acounts.description, '')) as descripcion, current_acounts.haber as monto, 'current_acount' as link_tipo, current_acounts.id as link_id");

            return $mostrador->unionAll($cc);
        };

        $total = $base_union()->count();

        $rows = $base_union()
            ->orderBy('fecha', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get();

        $registros = [];

        foreach ($rows as $row) {
            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->fecha,
                'descripcion' => $row->descripcion,
                'monto'       => (float) $row->monto,
                'link_tipo'   => $row->link_tipo,
                'link_id'     => $row->link_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // PAGOS A PROVEEDORES (plata efectivamente salida)
    // =========================================================================================

    /**
     * Query base de pagos a proveedores hechos vía cuenta corriente.
     *
     * FUENTE ACTUAL: tabla `current_acounts` (`status = 'pago_from_client'`, `provider_id` no nulo
     * — el status legacy se llama así aunque en este caso el pago es HACIA un proveedor).
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon $desde
     * @param  \Carbon\Carbon $hasta
     * @param  array $filtros `moneda_id`, `employee_id`.
     * @return \Illuminate\Database\Query\Builder
     */
    private static function query_pagos_a_proveedores_cc($user_id, $desde, $hasta, $filtros)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = CurrentAcount::query()
            ->leftJoin('credit_accounts', 'credit_accounts.id', '=', 'current_acounts.credit_account_id')
            ->where('current_acounts.user_id', $user_id)
            ->where('current_acounts.status', 'pago_from_client')
            ->whereNotNull('current_acounts.provider_id')
            ->whereNotNull('current_acounts.haber')
            ->where('current_acounts.created_at', '>=', $desde)
            ->where('current_acounts.created_at', '<=', $hasta);

        self::aplicar_filtro_moneda_current_acount($query, $filtros);

        if (!empty($filtros['employee_id'])) {
            $query->where('current_acounts.employee_id', $filtros['employee_id']);
        }

        return $query;
    }

    /**
     * Query base de compras a proveedores que NO generan cuenta corriente (se pagan de una, fuera
     * del circuito de cuentas corrientes).
     *
     * FUENTE ACTUAL: tabla `provider_orders` (`generate_current_acount = 0`).
     *
     * Deuda técnica BAJA (no se resuelve acá): a diferencia de
     * `PerformanceHelper::set_pagos_a_proveedores_de_pedidos_sin_cc()`, que recalcula el total con
     * `ProviderOrderHelper::getTotal()` cuando `provider_orders.total` viene null, acá se usa
     * directamente la columna persistida (0 si es null). Es una simplificación aceptable para una
     * capa de lectura — si en la práctica aparecen muchas ordenes con `total` null, hay que traer
     * ese fallback acá también.
     *
     * @param  int $user_id
     * @param  \Carbon\Carbon $desde
     * @param  \Carbon\Carbon $hasta
     * @param  array $filtros `moneda_id`.
     * @return \Illuminate\Database\Query\Builder
     */
    private static function query_pagos_a_proveedores_sin_cc($user_id, $desde, $hasta, $filtros)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $moneda_id = isset($filtros['moneda_id']) ? (int) $filtros['moneda_id'] : 1;

        $query = DB::table('provider_orders')
            ->where('user_id', $user_id)
            ->where('generate_current_acount', 0)
            ->where('created_at', '>=', $desde)
            ->where('created_at', '<=', $hasta);

        if ($moneda_id === 2) {
            $query->where('moneda_id', 2);
        } else {
            $query->where(function ($q) {
                $q->whereNull('moneda_id')->orWhereIn('moneda_id', [0, 1]);
            });
        }

        return $query;
    }

    /**
     * Plata efectivamente pagada a proveedores en el período (cuenta corriente + compras sin CC).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return float
     */
    public static function pagos_a_proveedores($user_id, $desde, $hasta, $filtros = [])
    {
        $cc = (float) self::query_pagos_a_proveedores_cc($user_id, $desde, $hasta, $filtros)->sum('current_acounts.haber');
        $sin_cc = (float) self::query_pagos_a_proveedores_sin_cc($user_id, $desde, $hasta, $filtros)->sum('total');

        return $cc + $sin_cc;
    }

    /**
     * Detalle paginado de `pagos_a_proveedores()`: UNION ALL en SQL de las dos fuentes.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function pagos_a_proveedores_detalle($user_id, $desde, $hasta, $filtros = [], $page = 1, $per_page = 50)
    {
        $base_union = function () use ($user_id, $desde, $hasta, $filtros) {

            $cc = self::query_pagos_a_proveedores_cc($user_id, $desde, $hasta, $filtros)
                ->selectRaw("current_acounts.id as id, current_acounts.created_at as fecha, CONCAT('Pago a proveedor — ', COALESCE(current_acounts.description, '')) as descripcion, current_acounts.haber as monto, 'current_acount' as link_tipo, current_acounts.id as link_id");

            $sin_cc = self::query_pagos_a_proveedores_sin_cc($user_id, $desde, $hasta, $filtros)
                ->selectRaw("id, created_at as fecha, CONCAT('Compra sin CC N° ', id) as descripcion, COALESCE(total, 0) as monto, 'provider_order' as link_tipo, id as link_id");

            return $cc->unionAll($sin_cc);
        };

        $total = $base_union()->count();

        $rows = $base_union()
            ->orderBy('fecha', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get();

        $registros = [];

        foreach ($rows as $row) {
            $registros[] = [
                'id'          => $row->id,
                'fecha'       => $row->fecha,
                'descripcion' => $row->descripcion,
                'monto'       => (float) $row->monto,
                'link_tipo'   => $row->link_tipo,
                'link_id'     => $row->link_id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // GASTOS PAGADOS (por caja y método de pago)
    // =========================================================================================

    /**
     * Gastos del período agrupados por caja y método de pago.
     *
     * FUENTE ACTUAL: tabla `expenses` + pivot `expense_current_acount_payment_method` (cuando el
     * gasto se pagó con más de un método).
     *
     * 🔴 Regla 05: NUNCA se clona un query builder después de un `groupBy()`. Acá `$base` es una
     * factory (closure) que arma un builder fresco y SIN agrupar cada vez que se invoca; la query de
     * ids (`has('current_acount_payment_methods')`) y la query agregada (`groupBy`) son dos builders
     * completamente independientes, no un clon el uno del otro.
     *
     * 🔴 Regla 09: replica exactamente el mapeo de `PerformanceHelper::sumar_gasto_en_metodos_de_pago()`
     * (línea ~1257): si el gasto tiene filas en el pivot, se distribuye por `pivot->amount` de cada
     * método SIN fallback (los montos <= 0 se saltean); si no tiene filas en el pivot, se usa
     * `current_acount_payment_method_id`, y si ese valor es `null` o `0`, se mapea a `3`. Sin ese
     * mapeo, los gastos sin método asignado desaparecen del desglose y el total no cierra contra el
     * reporte actual.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros `moneda_id`.
     * @return array<int, array{current_acount_payment_method_id: int, caja_id: int|null, total: float}>
     */
    public static function gastos_pagados($user_id, $desde, $hasta, $filtros = [])
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        // Id al que va lo que no tiene método: Efectivo (3) si existe, si no el bucket Otros (0). Ticket 177.
        $id_sin_metodo = (int) ReportPaymentMethodHelper::legacy_default_method_id();

        // Factory: builder fresco y SIN GROUP BY en cada invocación (regla 05).
        $base = function () use ($user_id, $desde, $hasta, $filtros) {
            $query = Expense::query()
                ->where('expenses.user_id', $user_id)
                ->where('expenses.created_at', '>=', $desde)
                ->where('expenses.created_at', '<=', $hasta);

            self::aplicar_filtro_moneda($query, $filtros, 'expenses.moneda_id');

            return $query;
        };

        // Ids de gastos con mas de un metodo de pago (se procesan aparte, rama "multi" mas abajo)
        $ids_multi_metodo = $base()->has('current_acount_payment_methods')->pluck('expenses.id');

        // Rama 1 (legacy, un solo metodo o ninguno): builder fresco, agrupado por metodo mapeado + caja.
        $legacy = $base()
            ->whereNotIn('expenses.id', $ids_multi_metodo)
            ->selectRaw('
                CASE
                    WHEN expenses.current_acount_payment_method_id IS NULL OR expenses.current_acount_payment_method_id = 0 THEN ' . $id_sin_metodo . '
                    ELSE expenses.current_acount_payment_method_id
                END as current_acount_payment_method_id,
                expenses.caja_id as caja_id,
                SUM(expenses.amount) as total
            ')
            ->groupBy('current_acount_payment_method_id', 'expenses.caja_id')
            ->get();

        // Rama 2 (multi-metodo): builder fresco, sin agrupar, se distribuye en PHP por pivot->amount.
        $multi = $base()
            ->whereIn('expenses.id', $ids_multi_metodo)
            ->with('current_acount_payment_methods')
            ->get();

        $resultado = [];

        foreach ($legacy as $row) {
            // normalizar_caja_id(): misma convención dual 0/null que combinar_desglose_caja_metodo()
            // (ver su PHPDoc) — acá el 0 lo pone ExpenseController.php:91/161/122 y la migración
            // 2025_11_29_153444_..., que maneja explícitamente null→0 al migrar datos históricos.
            $caja_id = self::normalizar_caja_id($row->caja_id);
            $key = $row->current_acount_payment_method_id.'-'.$caja_id;

            if (!isset($resultado[$key])) {
                $resultado[$key] = [
                    'current_acount_payment_method_id' => (int) $row->current_acount_payment_method_id,
                    'caja_id'                            => $caja_id,
                    'total'                               => 0.0,
                ];
            }

            $resultado[$key]['total'] += (float) $row->total;
        }

        foreach ($multi as $expense) {
            foreach ($expense->current_acount_payment_methods as $payment_method) {

                // Sin fallback (regla 09): un monto <= 0 en un gasto multi-metodo se saltea.
                $monto = (float) $payment_method->pivot->amount;

                if ($monto <= 0) {
                    continue;
                }

                // normalizar_caja_id() DESPUES del fallback pivot->caja_id ?: expense->caja_id: el
                // fallback elige CUAL caja_id crudo usar, la normalizacion decide si ese resultado
                // cuenta como "sin caja" (mismo criterio que combinar_desglose_caja_metodo()).
                $caja_id = self::normalizar_caja_id($payment_method->pivot->caja_id ?: $expense->caja_id);
                $key = $payment_method->id.'-'.$caja_id;

                if (!isset($resultado[$key])) {
                    $resultado[$key] = [
                        'current_acount_payment_method_id' => $payment_method->id,
                        'caja_id'                            => $caja_id,
                        'total'                               => 0.0,
                    ];
                }

                $resultado[$key]['total'] += $monto;
            }
        }

        return array_values($resultado);
    }

    /**
     * Detalle paginado (a nivel gasto, no a nivel método de pago) de los gastos que componen
     * `gastos_pagados()`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @param  int $page
     * @param  int $per_page
     * @return array{registros: array, total: int, page: int, per_page: int}
     */
    public static function gastos_pagados_detalle($user_id, $desde, $hasta, $filtros = [], $page = 1, $per_page = 50)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $base = function () use ($user_id, $desde, $hasta, $filtros) {
            $query = Expense::query()
                ->where('expenses.user_id', $user_id)
                ->where('expenses.created_at', '>=', $desde)
                ->where('expenses.created_at', '<=', $hasta);

            self::aplicar_filtro_moneda($query, $filtros, 'expenses.moneda_id');

            return $query;
        };

        $total = $base()->count();

        $rows = $base()
            ->orderBy('expenses.created_at', 'ASC')
            ->skip(($page - 1) * $per_page)
            ->take($per_page)
            ->get(['expenses.id', 'expenses.created_at', 'expenses.amount', 'expenses.caja_id', 'expenses.observations']);

        $registros = [];

        foreach ($rows as $expense) {
            $registros[] = [
                'id'          => $expense->id,
                'fecha'       => $expense->created_at,
                'descripcion' => $expense->observations ?: ('Gasto #'.$expense->id),
                'monto'       => (float) $expense->amount,
                'link_tipo'   => 'expense',
                'link_id'     => $expense->id,
            ];
        }

        return [
            'registros' => $registros,
            'total'     => $total,
            'page'      => (int) $page,
            'per_page'  => (int) $per_page,
        ];
    }

    // =========================================================================================
    // FLUJO DE CAJA PERCIBIDO (Grupo 226, Prompt 01) — cobranzas/pagos desglosados por caja y
    // método de pago, y gastos pagados por categoría SIN excluir la comisión de cobro (a
    // diferencia de gastos_por_categoria(), que la excluye para el Estado de Resultados).
    // =========================================================================================

    /**
     * Combina una fila "legacy" (un solo método de pago) y una colección "multi" (varios métodos
     * de pago vía pivot) en un único array indexado por `metodo-caja`, sumando los montos que
     * caen en la misma combinación. Mismo criterio de mapeo que `gastos_pagados()` (regla 09 de
     * ese método): un método null/0 se mapea a `3` (efectivo, convención legacy del sistema).
     *
     * @param  \Illuminate\Support\Collection $legacy Filas ya agrupadas por método+caja (con
     *                                                  `current_acount_payment_method_id`, `caja_id`, `total`).
     * @param  \Illuminate\Support\Collection $multi Modelos con relación `current_acount_payment_methods`
     *                                                 cargada (pivot `amount`, `caja_id`).
     * @return array<string, array{current_acount_payment_method_id: int, caja_id: int|null, total: float}>
     */
    private static function combinar_desglose_caja_metodo($legacy, $multi)
    {
        $resultado = [];

        foreach ($legacy as $row) {
            $caja_id = self::normalizar_caja_id($row->caja_id);
            $key = $row->current_acount_payment_method_id.'-'.$caja_id;

            if (!isset($resultado[$key])) {
                $resultado[$key] = [
                    'current_acount_payment_method_id' => (int) $row->current_acount_payment_method_id,
                    'caja_id'                            => $caja_id,
                    'total'                               => 0.0,
                ];
            }

            $resultado[$key]['total'] += (float) $row->total;
        }

        foreach ($multi as $modelo) {
            foreach ($modelo->current_acount_payment_methods as $payment_method) {

                // Sin fallback (mismo criterio que gastos_pagados()): un monto <= 0 se saltea.
                $monto = (float) $payment_method->pivot->amount;

                if ($monto <= 0) {
                    continue;
                }

                $caja_id = self::normalizar_caja_id(
                    isset($payment_method->pivot->caja_id) ? $payment_method->pivot->caja_id : null
                );
                $key = $payment_method->id.'-'.$caja_id;

                if (!isset($resultado[$key])) {
                    $resultado[$key] = [
                        'current_acount_payment_method_id' => $payment_method->id,
                        'caja_id'                            => $caja_id,
                        'total'                               => 0.0,
                    ];
                }

                $resultado[$key]['total'] += $monto;
            }
        }

        return $resultado;
    }

    /**
     * Normaliza `caja_id` para el agrupamiento del desglose caja/método: en este sistema "sin
     * caja" se guarda a veces como `NULL` (cuenta corriente, que no tiene columna propia de caja;
     * o el selector manual de la SPA) y a veces como `0` (cuando `caja_por_defecto.js` no
     * encuentra una caja candidata). Sin esta normalización, `combinar_desglose_caja_metodo()`
     * arma claves distintas ("3-0" vs "3-") para lo que es la misma fila de "sin caja asignada",
     * y el desglose termina repitiendo el mismo método con montos parciales en vez de fundirlos.
     *
     * @param  int|string|null $caja_id
     * @return int|string|null
     */
    private static function normalizar_caja_id($caja_id)
    {
        if (is_null($caja_id) || (int) $caja_id === 0) {
            return null;
        }

        return $caja_id;
    }

    /**
     * Funde dos desgloses (arrays indexados por `metodo-caja`, forma de `combinar_desglose_caja_metodo()`)
     * en uno solo, sumando los totales de las claves repetidas.
     *
     * @param  array $a
     * @param  array $b
     * @return array<int, array{current_acount_payment_method_id: int, caja_id: int|null, total: float}>
     */
    private static function fusionar_desgloses($a, $b)
    {
        foreach ($b as $key => $fila) {
            if (!isset($a[$key])) {
                $a[$key] = $fila;
            } else {
                $a[$key]['total'] += $fila['total'];
            }
        }

        return array_values($a);
    }

    /**
     * Total de ventas cobradas en el mostrador (misma fuente que `cobranzas()`, separada para que
     * el Flujo de Caja pueda mostrarla como línea propia dentro de "Ingresos").
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return float
     */
    public static function cobranzas_mostrador($user_id, $desde, $hasta, $filtros = [])
    {
        return (float) self::query_cobranzas_mostrador($user_id, $desde, $hasta, $filtros)->sum('sales.total');
    }

    /**
     * Total de cobranzas de cuenta corriente (misma fuente que `cobranzas()`, separada para que
     * el Flujo de Caja pueda mostrarla como línea propia dentro de "Ingresos").
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return float
     */
    public static function cobranzas_cuenta_corriente($user_id, $desde, $hasta, $filtros = [])
    {
        return (float) self::query_cobranzas_cuenta_corriente($user_id, $desde, $hasta, $filtros)->sum('current_acounts.haber');
    }

    /**
     * Desglose por caja y método de pago de las ventas cobradas en el mostrador.
     *
     * FUENTE: `sales` (legacy, un solo método vía `sales.current_acount_payment_method_id` +
     * `sales.caja_id`) y pivot `current_acount_payment_method_sale` (multi-método, con su propio
     * `amount` y `caja_id` por fila) cuando la venta se cobró con más de un método.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return array<int, array{current_acount_payment_method_id: int, caja_id: int|null, total: float}>
     */
    public static function cobranzas_mostrador_por_caja_metodo($user_id, $desde, $hasta, $filtros = [])
    {
        // Id al que va lo que no tiene método: Efectivo (3) si existe, si no el bucket Otros (0). Ticket 177.
        $id_sin_metodo = (int) ReportPaymentMethodHelper::legacy_default_method_id();

        $base = function () use ($user_id, $desde, $hasta, $filtros) {
            return self::query_cobranzas_mostrador($user_id, $desde, $hasta, $filtros);
        };

        // Ventas con más de un método de pago cargado: se procesan aparte (rama "multi").
        $ids_multi = $base()->has('current_acount_payment_methods')->pluck('sales.id');

        $legacy = $base()
            ->whereNotIn('sales.id', $ids_multi)
            ->selectRaw('
                CASE
                    WHEN sales.current_acount_payment_method_id IS NULL OR sales.current_acount_payment_method_id = 0 THEN ' . $id_sin_metodo . '
                    ELSE sales.current_acount_payment_method_id
                END as current_acount_payment_method_id,
                sales.caja_id as caja_id,
                SUM(sales.total) as total
            ')
            ->groupBy('current_acount_payment_method_id', 'sales.caja_id')
            ->get();

        $multi = $base()
            ->whereIn('sales.id', $ids_multi)
            ->with('current_acount_payment_methods')
            ->get();

        return array_values(self::combinar_desglose_caja_metodo($legacy, $multi));
    }

    /**
     * Desglose por caja y método de pago de las cobranzas de cuenta corriente.
     *
     * FUENTE: `current_acounts` (legacy, un solo método vía `current_acount_payment_method_id`,
     * sin caja asociada porque esa columna legacy no la registra) y pivot
     * `current_acount_current_acount_payment_method` (multi-método, con su propio `amount` y
     * `caja_id` por fila) cuando el cobro se hizo con más de un método.
     *
     * ⚠️ Deuda técnica BAJA: las cobranzas de CC con un solo método de pago "legacy" no tienen
     * columna de caja en `current_acounts` (a diferencia de `sales`, que sí tiene `caja_id`
     * propio) — esas filas quedan con `caja_id = null` en el desglose. Si esto se vuelve un
     * problema real, habría que agregar esa columna a `current_acounts` igual que ya existe en
     * `sales` y en el pivot multi-método.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return array<int, array{current_acount_payment_method_id: int, caja_id: int|null, total: float}>
     */
    public static function cobranzas_cuenta_corriente_por_caja_metodo($user_id, $desde, $hasta, $filtros = [])
    {
        // Id al que va lo que no tiene método: Efectivo (3) si existe, si no el bucket Otros (0). Ticket 177.
        $id_sin_metodo = (int) ReportPaymentMethodHelper::legacy_default_method_id();

        $base = function () use ($user_id, $desde, $hasta, $filtros) {
            return self::query_cobranzas_cuenta_corriente($user_id, $desde, $hasta, $filtros);
        };

        $ids_multi = $base()->has('current_acount_payment_methods')->pluck('current_acounts.id');

        $legacy = $base()
            ->whereNotIn('current_acounts.id', $ids_multi)
            ->selectRaw('
                CASE
                    WHEN current_acounts.current_acount_payment_method_id IS NULL OR current_acounts.current_acount_payment_method_id = 0 THEN ' . $id_sin_metodo . '
                    ELSE current_acounts.current_acount_payment_method_id
                END as current_acount_payment_method_id,
                SUM(current_acounts.haber) as total
            ')
            ->groupBy('current_acount_payment_method_id')
            ->get()
            // Sin columna de caja para la rama legacy (ver PHPDoc): se agrega null a mano para
            // que combinar_desglose_caja_metodo() reciba la misma forma que el resto.
            ->map(function ($row) {
                $row->caja_id = null;
                return $row;
            });

        // 🔴 `select('current_acounts.*')` explícito acá, NO en `query_cobranzas_cuenta_corriente()`:
        // esa query base hace `leftJoin` a `credit_accounts`, que también tiene columna `id` -- sin
        // un select calificado, Eloquent hidrata cada modelo con el `id` de `credit_accounts` (la
        // última columna `id` que trae el resultset), no el de `current_acounts`. El `with()` de
        // abajo hace el eager-load buscando por esos ids ya corrompidos, así que la cobranza de
        // cuenta corriente desaparece del desglose aunque sí entra al total (`cobranzas_cuenta_corriente()`
        // usa `sum()`, que no hidrata modelos y por eso no se nota ahí). Va acá y no en la query
        // compartida porque la rama "legacy" de arriba usa `selectRaw()` + `groupBy()` sobre la
        // misma query base, y un `select('current_acounts.*')` ahí rompería el agrupamiento SQL
        // (columnas fuera del GROUP BY). Hallazgo grupo 321 · prompt 06, 3/8/2026.
        $multi = $base()
            ->whereIn('current_acounts.id', $ids_multi)
            ->select('current_acounts.*')
            ->with('current_acount_payment_methods')
            ->get();

        return array_values(self::combinar_desglose_caja_metodo($legacy, $multi));
    }

    /**
     * Desglose combinado de TODOS los ingresos percibidos del período (mostrador + cuenta
     * corriente) por caja y método de pago, para el Flujo de Caja (Grupo 226).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return array<int, array{current_acount_payment_method_id: int, caja_id: int|null, total: float}>
     */
    public static function ingresos_por_caja_metodo($user_id, $desde, $hasta, $filtros = [])
    {
        $mostrador = self::indexar_desglose(self::cobranzas_mostrador_por_caja_metodo($user_id, $desde, $hasta, $filtros));
        $cc = self::indexar_desglose(self::cobranzas_cuenta_corriente_por_caja_metodo($user_id, $desde, $hasta, $filtros));

        return self::fusionar_desgloses($mostrador, $cc);
    }

    /**
     * Re-indexa un desglose ya "aplanado" (array de filas) por su clave `metodo-caja`, para poder
     * pasarlo a `fusionar_desgloses()` (que espera arrays indexados, misma forma que devuelve
     * `combinar_desglose_caja_metodo()` antes de aplanar).
     *
     * @param  array $filas
     * @return array<string, array{current_acount_payment_method_id: int, caja_id: int|null, total: float}>
     */
    private static function indexar_desglose($filas)
    {
        $indexado = [];

        foreach ($filas as $fila) {
            $key = $fila['current_acount_payment_method_id'].'-'.$fila['caja_id'];
            $indexado[$key] = $fila;
        }

        return $indexado;
    }

    /**
     * Desglose por caja y método de pago de los pagos a proveedores hechos vía cuenta corriente.
     *
     * FUENTE: `current_acounts` (`provider_id` no nulo), mismo criterio legacy/multi que
     * `cobranzas_cuenta_corriente_por_caja_metodo()` (misma deuda técnica de caja ausente en la
     * rama legacy, documentada ahí).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return array<int, array{current_acount_payment_method_id: int, caja_id: int|null, total: float}>
     */
    public static function pagos_a_proveedores_por_caja_metodo($user_id, $desde, $hasta, $filtros = [])
    {
        // Id al que va lo que no tiene método: Efectivo (3) si existe, si no el bucket Otros (0). Ticket 177.
        $id_sin_metodo = (int) ReportPaymentMethodHelper::legacy_default_method_id();

        $base = function () use ($user_id, $desde, $hasta, $filtros) {
            return self::query_pagos_a_proveedores_cc($user_id, $desde, $hasta, $filtros);
        };

        $ids_multi = $base()->has('current_acount_payment_methods')->pluck('current_acounts.id');

        $legacy = $base()
            ->whereNotIn('current_acounts.id', $ids_multi)
            ->selectRaw('
                CASE
                    WHEN current_acounts.current_acount_payment_method_id IS NULL OR current_acounts.current_acount_payment_method_id = 0 THEN ' . $id_sin_metodo . '
                    ELSE current_acounts.current_acount_payment_method_id
                END as current_acount_payment_method_id,
                SUM(current_acounts.haber) as total
            ')
            ->groupBy('current_acount_payment_method_id')
            ->get()
            ->map(function ($row) {
                $row->caja_id = null;
                return $row;
            });

        // 🔴 `select('current_acounts.*')` explícito acá: mismo hallazgo que
        // `cobranzas_cuenta_corriente_por_caja_metodo()` (grupo 321 · prompt 06, 3/8/2026) --
        // `query_pagos_a_proveedores_cc()` hace `leftJoin` a `credit_accounts` (con su propia
        // columna `id`), y sin este select el `with()` de abajo hidrata cada modelo con el `id`
        // equivocado, así que el pago a proveedor desaparece del desglose por caja/método aunque
        // sí entra al total.
        $multi = $base()
            ->whereIn('current_acounts.id', $ids_multi)
            ->select('current_acounts.*')
            ->with('current_acount_payment_methods')
            ->get();

        $desglose_cc = self::combinar_desglose_caja_metodo($legacy, $multi);

        // Compras a proveedores sin cuenta corriente: `provider_orders` no tiene columna de caja
        // ni de método de pago (se pagan "de una", fuera del circuito de caja/CC — mismo
        // criterio de la deuda técnica BAJA ya documentada en query_pagos_a_proveedores_sin_cc()).
        // Se agrupan bajo el método por defecto (Efectivo si existe, si no Otros) y caja_id null.
        $sin_cc_total = (float) self::query_pagos_a_proveedores_sin_cc($user_id, $desde, $hasta, $filtros)->sum('total');

        if ($sin_cc_total > 0) {
            $key = $id_sin_metodo . '-';
            if (!isset($desglose_cc[$key])) {
                $desglose_cc[$key] = [
                    'current_acount_payment_method_id' => $id_sin_metodo,
                    'caja_id'                            => null,
                    'total'                               => 0.0,
                ];
            }
            $desglose_cc[$key]['total'] += $sin_cc_total;
        }

        return array_values($desglose_cc);
    }

    /**
     * Desglose combinado de TODOS los egresos percibidos del período (pagos a proveedores +
     * gastos pagados) por caja y método de pago, para el Flujo de Caja (Grupo 226).
     *
     * 🔴 Reusa `gastos_pagados()` tal cual (incluye la comisión de cobro, a diferencia de
     * `gastos_por_categoria()`/`gastos_pagados_por_categoria()` — ver PHPDoc de esta última):
     * acá la comisión SÍ tiene que aparecer, es la única línea de gasto donde debe hacerlo.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros
     * @return array<int, array{current_acount_payment_method_id: int, caja_id: int|null, total: float}>
     */
    public static function egresos_por_caja_metodo($user_id, $desde, $hasta, $filtros = [])
    {
        $proveedores = self::indexar_desglose(self::pagos_a_proveedores_por_caja_metodo($user_id, $desde, $hasta, $filtros));
        $gastos = self::indexar_desglose(self::gastos_pagados($user_id, $desde, $hasta, $filtros));

        return self::fusionar_desgloses($proveedores, $gastos);
    }

    /**
     * Gastos del período agrupados por concepto, SIN excluir la comisión de cobro automática
     * (a diferencia de `gastos_por_categoria()`, pensado para el Estado de Resultados devengado).
     *
     * 🔴 Por qué existe esta variante (tarea 06 del prompt 226/01): en el Flujo de Caja la
     * comisión de cobro es un egreso real de caja como cualquier otro gasto pagado — no tiene una
     * línea propia separada como en el Estado de Resultados ("Impuestos y costos financieros").
     * Excluirla acá la haría desaparecer del reporte (nunca se sumaría en ningún lado), así que
     * esta variante usa el `Expense` query SIN el `whereNotIn` de `query_gastos()`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros `moneda_id`.
     * @return array<int, array{expense_concept_id: int|null, concepto: string, total: float}>
     */
    public static function gastos_pagados_por_categoria($user_id, $desde, $hasta, $filtros = [])
    {
        list($desde_carbon, $hasta_carbon) = self::rango($desde, $hasta);

        $query = Expense::query()
            ->where('expenses.user_id', $user_id)
            ->where('expenses.created_at', '>=', $desde_carbon)
            ->where('expenses.created_at', '<=', $hasta_carbon);

        self::aplicar_filtro_moneda($query, $filtros, 'expenses.moneda_id');

        // Filtro por caja (Grupo 226, Flujo de Caja): `expenses.caja_id` existe en la tabla.
        if (!empty($filtros['caja_id'])) {
            $query->where('expenses.caja_id', $filtros['caja_id']);
        }

        $rows = $query
            ->selectRaw('expenses.expense_concept_id as expense_concept_id, SUM(expenses.amount) as total')
            ->groupBy('expenses.expense_concept_id')
            ->get();

        $conceptos = self::get_expense_concepts_indexados($user_id);

        $resultado = [];

        foreach ($rows as $row) {
            $concept_id = $row->expense_concept_id;
            $nombre = isset($conceptos[$concept_id]) ? $conceptos[$concept_id] : 'Sin concepto';

            $resultado[] = [
                'expense_concept_id' => $concept_id,
                'concepto'           => $nombre,
                'total'              => (float) $row->total,
            ];
        }

        return $resultado;
    }

    // =========================================================================================
    // POSICIÓN FISCAL POR PUNTO DE VENTA Y EXCEL (misión iva-posicion-fiscal-pv)
    //
    // Todo lo que sigue reusa LOS MISMOS `query_*` de arriba (mismo dueño, misma fecha fiscal,
    // mismos filtros): así el total de cada hoja del Excel es, por construcción, el número que
    // muestra la pantalla con los mismos parámetros. Devuelven arrays planos, nunca modelos.
    // =========================================================================================

    /**
     * Cantidad de comprobantes de venta autorizados del período que NO discriminan IVA
     * (`importe_iva` en 0 o NULL, por ejemplo facturas C de un monotributista).
     *
     * Existe para que un IVA débito en cero se pueda explicar ("emitiste N comprobantes sin IVA")
     * en vez de quedar como un cero mudo.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales `moneda_operacion`, `punto_venta`, `cuit`.
     * @return int
     */
    public static function comprobantes_sin_iva($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        return (int) self::query_iva_debito($user_id, $desde, $hasta, $filtros_fiscales)
            ->whereRaw('COALESCE(afip_tickets.importe_iva, 0) = 0')
            ->count();
    }

    /**
     * Total facturado del período (suma del `importe_total` de las facturas de venta autorizadas),
     * con IVA o sin él. `importe_total` es texto en la base: se castea a decimal para sumarlo.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales `moneda_operacion`, `punto_venta`, `cuit`.
     * @return float
     */
    public static function total_facturado($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        $row = self::query_iva_debito($user_id, $desde, $hasta, $filtros_fiscales)
            ->selectRaw('SUM(CAST(afip_tickets.importe_total AS DECIMAL(30,2))) as total')
            ->first();

        return $row ? (float) $row->total : 0.0;
    }

    /**
     * Total de las notas de crédito emitidas del período (suma de su `importe_total`).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales `moneda_operacion`, `punto_venta`, `cuit`.
     * @return float
     */
    public static function total_notas_credito_emitidas($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        $row = self::query_iva_notas_credito($user_id, $desde, $hasta, $filtros_fiscales)
            ->selectRaw('SUM(CAST(afip_tickets.importe_total AS DECIMAL(30,2))) as total')
            ->first();

        return $row ? (float) $row->total : 0.0;
    }

    /**
     * Lo facturado en el período agrupado por punto de venta (CUIT del emisor + número).
     *
     * 🔴 Cada agrupación sale de un builder NUEVO de `query_iva_debito()` / `query_iva_notas_credito()`:
     * nunca se clona una query después de un `groupBy()` (arrastra el GROUP BY y duplica filas, ver
     * el PHPDoc de clase). La unión de las dos mitades se hace en PHP por la clave `cuit-pv`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales `moneda_operacion` (y, si se quiere acotar, `punto_venta`/`cuit`).
     * @return array<int, array{cuit: string, punto_venta: int, comprobantes: int, total_facturado: float,
     *               iva_debito: float, total_notas_credito: float, iva_notas_credito: float}>
     *         Ordenado por punto de venta y CUIT.
     */
    public static function facturado_por_punto_de_venta($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        $expresion_cuit = self::expresion_cuit_negocio();
        $expresion_pv = 'CAST(afip_tickets.punto_venta AS UNSIGNED)';

        $facturas = self::query_iva_debito($user_id, $desde, $hasta, $filtros_fiscales)
            ->selectRaw($expresion_cuit.' as pv_cuit, '.$expresion_pv.' as pv_numero, COUNT(*) as comprobantes, '
                .'SUM(CAST(afip_tickets.importe_total AS DECIMAL(30,2))) as total, SUM(afip_tickets.importe_iva) as iva')
            ->groupByRaw($expresion_cuit.', '.$expresion_pv)
            ->get();

        $notas = self::query_iva_notas_credito($user_id, $desde, $hasta, $filtros_fiscales)
            ->selectRaw($expresion_cuit.' as pv_cuit, '.$expresion_pv.' as pv_numero, '
                .'SUM(CAST(afip_tickets.importe_total AS DECIMAL(30,2))) as total, SUM(afip_tickets.importe_iva) as iva')
            ->groupByRaw($expresion_cuit.', '.$expresion_pv)
            ->get();

        $por_clave = [];

        // Fila vacía de un punto de venta: se completa con las facturas y las notas de crédito.
        $nuevo = function ($cuit, $punto_venta) {
            return [
                'cuit'                => (string) $cuit,
                'punto_venta'         => (int) $punto_venta,
                'comprobantes'        => 0,
                'total_facturado'     => 0.0,
                'iva_debito'          => 0.0,
                'total_notas_credito' => 0.0,
                'iva_notas_credito'   => 0.0,
            ];
        };

        foreach ($facturas as $fila) {

            $clave = $fila->pv_cuit.'-'.(int) $fila->pv_numero;

            if (!isset($por_clave[$clave])) {
                $por_clave[$clave] = $nuevo($fila->pv_cuit, $fila->pv_numero);
            }

            $por_clave[$clave]['comprobantes'] += (int) $fila->comprobantes;
            $por_clave[$clave]['total_facturado'] += (float) $fila->total;
            $por_clave[$clave]['iva_debito'] += (float) $fila->iva;
        }

        foreach ($notas as $fila) {

            $clave = $fila->pv_cuit.'-'.(int) $fila->pv_numero;

            if (!isset($por_clave[$clave])) {
                $por_clave[$clave] = $nuevo($fila->pv_cuit, $fila->pv_numero);
            }

            $por_clave[$clave]['total_notas_credito'] += (float) $fila->total;
            $por_clave[$clave]['iva_notas_credito'] += (float) $fila->iva;
        }

        $filas = array_values($por_clave);

        usort($filas, function ($a, $b) {
            return $a['punto_venta'] === $b['punto_venta'] ? strcmp($a['cuit'], $b['cuit']) : $a['punto_venta'] - $b['punto_venta'];
        });

        return $filas;
    }

    /**
     * Puntos de venta del negocio: la unión (sin repetir) de los emisores configurados
     * (`afip_information`) y de los pares CUIT + punto de venta que aparecen en comprobantes
     * autorizados del dueño, para que un punto de venta que ya no está configurado pero tiene
     * facturas viejas se pueda elegir igual. Nunca trae puntos de venta de otro dueño.
     *
     * Los comprobantes del dueño se resuelven por `sales.user_id` (facturas) y por
     * `current_acounts.user_id` (notas de crédito), igual que el IVA débito y el de notas de crédito.
     *
     * @param  int $user_id Dueño (owner).
     * @return array<int, array{clave: string, cuit: string, punto_venta: int, nombre: string|null, etiqueta: string, configurado: bool}>
     *         Ordenado por punto de venta y CUIT.
     */
    public static function puntos_de_venta_del_negocio($user_id)
    {
        $expresion_cuit = self::expresion_cuit_negocio();
        $expresion_pv = 'CAST(afip_tickets.punto_venta AS UNSIGNED)';

        $por_clave = [];

        // 1) Emisores configurados del dueño.
        $emisores = AfipInformation::where('user_id', $user_id)->orderBy('id', 'ASC')->get();

        foreach ($emisores as $emisor) {

            $punto_venta = (int) $emisor->punto_venta;
            $cuit = preg_replace('/\D/', '', (string) $emisor->cuit);

            if ($punto_venta <= 0) {
                continue;
            }

            $clave = $cuit.'-'.$punto_venta;

            if (!isset($por_clave[$clave])) {
                $por_clave[$clave] = [
                    'clave'       => $clave,
                    'cuit'        => $cuit,
                    'punto_venta' => $punto_venta,
                    'nombre'      => !empty($emisor->razon_social) ? $emisor->razon_social : null,
                    'configurado' => true,
                ];
            }
        }

        // 2) Pares vistos en comprobantes autorizados (facturas y notas de crédito) del dueño.
        $vistos_facturas = AfipTicket::query()
            ->join('sales', 'sales.id', '=', 'afip_tickets.sale_id')
            ->where('sales.user_id', $user_id)
            ->where('afip_tickets.resultado', 'A')
            ->selectRaw($expresion_cuit.' as pv_cuit, '.$expresion_pv.' as pv_numero')
            ->distinct()
            ->get();

        $vistos_notas = AfipTicket::query()
            ->join('current_acounts', 'current_acounts.id', '=', 'afip_tickets.nota_credito_id')
            ->whereNotNull('afip_tickets.nota_credito_id')
            ->where('current_acounts.user_id', $user_id)
            ->where('afip_tickets.resultado', 'A')
            ->selectRaw($expresion_cuit.' as pv_cuit, '.$expresion_pv.' as pv_numero')
            ->distinct()
            ->get();

        foreach ([$vistos_facturas, $vistos_notas] as $vistos) {

            foreach ($vistos as $visto) {

                $punto_venta = (int) $visto->pv_numero;
                $cuit = preg_replace('/\D/', '', (string) $visto->pv_cuit);

                if ($punto_venta <= 0) {
                    continue;
                }

                $clave = $cuit.'-'.$punto_venta;

                if (!isset($por_clave[$clave])) {
                    $por_clave[$clave] = [
                        'clave'       => $clave,
                        'cuit'        => $cuit,
                        'punto_venta' => $punto_venta,
                        'nombre'      => null,
                        'configurado' => false,
                    ];
                }
            }
        }

        $puntos = array_values($por_clave);

        usort($puntos, function ($a, $b) {
            return $a['punto_venta'] === $b['punto_venta'] ? strcmp($a['cuit'], $b['cuit']) : $a['punto_venta'] - $b['punto_venta'];
        });

        // La etiqueta suma el nombre (o el CUIT) solo cuando el negocio tiene más de un CUIT: con
        // uno solo sería ruido repetido en cada ítem.
        $cuits_distintos = [];

        foreach ($puntos as $punto) {
            $cuits_distintos[$punto['cuit']] = true;
        }

        foreach ($puntos as $indice => $punto) {

            $etiqueta = 'Punto de venta '.str_pad((string) $punto['punto_venta'], 4, '0', STR_PAD_LEFT);

            if (count($cuits_distintos) > 1) {
                $etiqueta .= ' · '.(!is_null($punto['nombre']) ? $punto['nombre'] : $punto['cuit']);
            }

            $puntos[$indice]['etiqueta'] = $etiqueta;
        }

        return $puntos;
    }

    /**
     * Filas de cada factura de venta autorizada del período (hoja "IVA débito" del Excel): las que
     * componen `iva_debito()`, con el cliente y los importes que se declararon a ARCA.
     *
     * Los `imp_*_enviado` pueden ser NULL en tickets viejos (anteriores al snapshot de importes): se
     * devuelven como null, no como 0.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales `moneda_operacion`, `punto_venta`, `cuit`.
     * @return array<int, array<string, mixed>> Ordenadas por fecha fiscal e id.
     */
    public static function iva_debito_filas($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        $filas = [];

        self::query_iva_debito($user_id, $desde, $hasta, $filtros_fiscales)
            ->leftJoin('clients', 'clients.id', '=', 'sales.client_id')
            ->orderByRaw(FechaFiscalDeComprobanteHelper::expresion_sql().' ASC')
            ->orderBy('afip_tickets.id', 'ASC')
            ->select([
                'afip_tickets.id',
                DB::raw(FechaFiscalDeComprobanteHelper::expresion_sql().' as fecha'),
                'afip_tickets.cbte_tipo',
                'afip_tickets.cbte_letra',
                'afip_tickets.punto_venta',
                'afip_tickets.cbte_numero',
                'afip_tickets.cae',
                'afip_tickets.sale_id',
                'sales.num as venta_num',
                'sales.moneda_id as venta_moneda_id',
                'sales.valor_dolar as venta_valor_dolar',
                // Facturar a terceros: si el comprobante es a un tercero, manda la razón social de su foto.
                DB::raw('COALESCE(afip_tickets.receptor_name, clients.name) as cliente'),
                'afip_tickets.cuit_cliente',
                'afip_tickets.iva_cliente',
                'afip_tickets.imp_neto_enviado',
                'afip_tickets.imp_tot_conc_enviado',
                'afip_tickets.imp_op_ex_enviado',
                'afip_tickets.importe_iva',
                'afip_tickets.importe_total',
            ])
            ->chunk(self::TANDA_FILAS_EXCEL, function ($rows) use (&$filas) {

            foreach ($rows as $row) {

                $filas[] = [
                    'id'               => $row->id,
                    'fecha'            => substr((string) $row->fecha, 0, 10),
                    'cbte_tipo'        => $row->cbte_tipo,
                    'cbte_letra'       => $row->cbte_letra,
                    'punto_venta'      => $row->punto_venta,
                    'cbte_numero'      => $row->cbte_numero,
                    'cae'              => $row->cae,
                    'venta_id'         => $row->sale_id,
                    'venta_num'        => $row->venta_num,
                    'cliente'          => $row->cliente,
                    'cuit_cliente'     => $row->cuit_cliente,
                    'iva_cliente'      => $row->iva_cliente,
                    'neto_gravado'     => is_null($row->imp_neto_enviado) ? null : (float) $row->imp_neto_enviado,
                    'no_gravado'       => is_null($row->imp_tot_conc_enviado) ? null : (float) $row->imp_tot_conc_enviado,
                    'exento'           => is_null($row->imp_op_ex_enviado) ? null : (float) $row->imp_op_ex_enviado,
                    'iva'              => (float) $row->importe_iva,
                    'total'            => (float) $row->importe_total,
                    'moneda_id'        => $row->venta_moneda_id,
                    'cotizacion'       => $row->venta_valor_dolar,
                ];
            }

            });

        return $filas;
    }

    /**
     * Filas de cada nota de crédito autorizada del período (hoja "NC emitidas" del Excel): las que
     * componen `iva_notas_credito()`. El cliente y la cotización salen de la venta acreditada.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales `moneda_operacion`, `punto_venta`, `cuit`.
     * @return array<int, array<string, mixed>> Ordenadas por fecha fiscal e id.
     */
    public static function iva_notas_credito_filas($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        $filas = [];

        self::query_iva_notas_credito($user_id, $desde, $hasta, $filtros_fiscales)
            ->leftJoin('sales as venta_origen', 'venta_origen.id', '=', 'afip_tickets.sale_nota_credito_id')
            ->leftJoin('clients', 'clients.id', '=', 'venta_origen.client_id')
            ->orderByRaw(FechaFiscalDeComprobanteHelper::expresion_sql().' ASC')
            ->orderBy('afip_tickets.id', 'ASC')
            ->select([
                'afip_tickets.id',
                DB::raw(FechaFiscalDeComprobanteHelper::expresion_sql().' as fecha'),
                'afip_tickets.cbte_tipo',
                'afip_tickets.cbte_letra',
                'afip_tickets.punto_venta',
                'afip_tickets.cbte_numero',
                'afip_tickets.cae',
                'afip_tickets.sale_nota_credito_id',
                'venta_origen.num as venta_num',
                'venta_origen.valor_dolar as venta_valor_dolar',
                'current_acounts.num_receipt as nota_credito_num',
                'current_acounts.id as nota_credito_id',
                DB::raw('COALESCE(current_acounts.moneda_id, credit_accounts.moneda_id) as nota_moneda_id'),
                // Facturar a terceros: si el comprobante es a un tercero, manda la razón social de su foto.
                DB::raw('COALESCE(afip_tickets.receptor_name, clients.name) as cliente'),
                'afip_tickets.cuit_cliente',
                'afip_tickets.iva_cliente',
                'afip_tickets.imp_neto_enviado',
                'afip_tickets.imp_tot_conc_enviado',
                'afip_tickets.imp_op_ex_enviado',
                'afip_tickets.importe_iva',
                'afip_tickets.importe_total',
            ])
            ->chunk(self::TANDA_FILAS_EXCEL, function ($rows) use (&$filas) {

            foreach ($rows as $row) {

                $filas[] = [
                    'id'                => $row->id,
                    'fecha'             => substr((string) $row->fecha, 0, 10),
                    'cbte_tipo'         => $row->cbte_tipo,
                    'cbte_letra'        => $row->cbte_letra,
                    'punto_venta'       => $row->punto_venta,
                    'cbte_numero'       => $row->cbte_numero,
                    'cae'               => $row->cae,
                    'nota_credito_num'  => !empty($row->nota_credito_num) ? $row->nota_credito_num : $row->nota_credito_id,
                    'venta_id'          => $row->sale_nota_credito_id,
                    'venta_num'         => $row->venta_num,
                    'cliente'           => $row->cliente,
                    'cuit_cliente'      => $row->cuit_cliente,
                    'iva_cliente'       => $row->iva_cliente,
                    'neto_gravado'      => is_null($row->imp_neto_enviado) ? null : (float) $row->imp_neto_enviado,
                    'no_gravado'        => is_null($row->imp_tot_conc_enviado) ? null : (float) $row->imp_tot_conc_enviado,
                    'exento'            => is_null($row->imp_op_ex_enviado) ? null : (float) $row->imp_op_ex_enviado,
                    'iva'               => (float) $row->importe_iva,
                    'total'             => (float) $row->importe_total,
                    'moneda_id'         => $row->nota_moneda_id,
                    'cotizacion'        => $row->venta_valor_dolar,
                ];
            }

            });

        return $filas;
    }

    /**
     * Filas del IVA crédito del período (hoja "IVA crédito" del Excel): las facturas de compra con
     * IVA y los gastos con IVA, las dos fuentes de `iva_credito()`, mezcladas y ordenadas por fecha.
     *
     * El neto gravado de una factura de compra es la suma de `provider_order_afip_ticket_ivas.neto`
     * (subconsulta agregada: sin fan-out). Los gastos no tienen neto desglosado (null).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales `moneda_operacion` (las compras no tienen punto de venta).
     * @return array<int, array<string, mixed>>
     */
    public static function iva_credito_filas($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        $filas = [];

        // Las facturas de compra, leídas en tandas (no se carga todo el período de una vez).
        self::query_iva_credito_compras($user_id, $desde, $hasta, $filtros_fiscales)
            ->with('provider_order.provider')
            ->withSum('provider_order_afip_ticket_ivas as neto_gravado', 'neto')
            ->orderBy('issued_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->chunk(self::TANDA_FILAS_EXCEL, function ($compras) use (&$filas) {

                foreach ($compras as $compra) {

                    $orden = $compra->provider_order;
                    $proveedor = $orden ? $orden->provider : null;

                    $filas[] = [
                        'origen'      => 'Factura de compra',
                        'fecha'       => substr((string) $compra->issued_at, 0, 10),
                        'comprobante' => $compra->code,
                        'proveedor'   => $proveedor ? $proveedor->name : $compra->emisor_razon_social,
                        'cuit'        => !empty($compra->emisor_cuit) ? $compra->emisor_cuit : ($proveedor ? $proveedor->cuit : null),
                        'numero'      => $orden ? (!empty($orden->num) ? $orden->num : $orden->id) : $compra->provider_order_id,
                        'neto'        => is_null($compra->neto_gravado) ? null : (float) $compra->neto_gravado,
                        'iva'         => (float) $compra->total_iva,
                        'total'       => is_null($compra->total) ? null : (float) $compra->total,
                        'moneda_id'   => $orden ? $orden->moneda_id : null,
                        '_orden'      => 0,
                        '_id'         => $compra->id,
                    ];
                }
            });

        // Los gastos con IVA, también en tandas.
        self::query_iva_credito_gastos($user_id, $desde, $hasta, $filtros_fiscales)
            ->with('expense_concept')
            ->orderBy('created_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->chunk(self::TANDA_FILAS_EXCEL, function ($gastos) use (&$filas) {

                foreach ($gastos as $gasto) {

                    $filas[] = [
                        'origen'      => 'Gasto',
                        'fecha'       => substr((string) $gasto->created_at, 0, 10),
                        'comprobante' => 'Gasto #'.$gasto->id,
                        'proveedor'   => $gasto->expense_concept ? $gasto->expense_concept->name : null,
                        'cuit'        => null,
                        'numero'      => $gasto->id,
                        'neto'        => null,
                        'iva'         => (float) $gasto->importe_iva,
                        'total'       => is_null($gasto->amount) ? null : (float) $gasto->amount,
                        'moneda_id'   => $gasto->moneda_id,
                        '_orden'      => 1,
                        '_id'         => $gasto->id,
                    ];
                }
            });

        usort($filas, function ($a, $b) {
            if ($a['fecha'] !== $b['fecha']) {
                return strcmp($a['fecha'], $b['fecha']);
            }

            return $a['_orden'] === $b['_orden'] ? $a['_id'] - $b['_id'] : $a['_orden'] - $b['_orden'];
        });

        return $filas;
    }

    /**
     * Filas de percepciones de IVA sufridas del período (hoja "Percepciones IVA" del Excel): las
     * facturas de compra con `percepcion_iva` distinta de cero, que son las que suman en
     * `percepciones_sufridas()['iva']` (`!= 0` y no `> 0`, para que la hoja cierre exacto con el total
     * aunque haya un importe negativo).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales `moneda_operacion` (las compras no tienen punto de venta).
     * @return array<int, array<string, mixed>>
     */
    public static function percepciones_iva_filas($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        $filas = [];

        self::query_percepciones_iva_filas($user_id, $desde, $hasta, $filtros_fiscales)
            ->with('provider_order.provider')
            ->orderBy('issued_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->chunk(self::TANDA_FILAS_EXCEL, function ($compras) use (&$filas) {

                foreach ($compras as $compra) {

                    $orden = $compra->provider_order;
                    $proveedor = $orden ? $orden->provider : null;

                    $filas[] = [
                        'fecha'       => substr((string) $compra->issued_at, 0, 10),
                        'comprobante' => $compra->code,
                        'proveedor'   => $proveedor ? $proveedor->name : $compra->emisor_razon_social,
                        'cuit'        => !empty($compra->emisor_cuit) ? $compra->emisor_cuit : ($proveedor ? $proveedor->cuit : null),
                        'numero'      => $orden ? (!empty($orden->num) ? $orden->num : $orden->id) : $compra->provider_order_id,
                        'percepcion'  => (float) $compra->percepcion_iva,
                        'total'       => is_null($compra->total) ? null : (float) $compra->total,
                        'moneda_id'   => $orden ? $orden->moneda_id : null,
                    ];
                }
            });

        return $filas;
    }

    /**
     * Query base de las percepciones de IVA del Excel: las facturas de compra con `percepcion_iva`
     * distinta de cero del período (con el filtro de moneda de la compra). La usan las filas de la
     * hoja y su conteo previo, para que los dos hablen del mismo universo.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_percepciones_iva_filas($user_id, $desde, $hasta, $filtros_fiscales)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = ProviderOrderAfipTicket::query()
            ->deCompraExistente()
            ->where('user_id', $user_id)
            ->where('issued_at', '>=', $desde)
            ->where('issued_at', '<=', $hasta)
            ->where('percepcion_iva', '!=', 0);

        return self::aplicar_moneda_de_compra($query, $filtros_fiscales);
    }

    /**
     * Filas de retenciones de IVA sufridas del período (hoja "Retenciones IVA" del Excel): los
     * certificados de impuesto `iva` con importe distinto de cero, que son los que suman en
     * `retenciones_sufridas()['iva']`.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales `moneda_operacion` (las retenciones no tienen punto de venta).
     * @return array<int, array<string, mixed>>
     */
    public static function retenciones_iva_filas($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        $filas = [];

        self::query_retenciones_iva_filas($user_id, $desde, $hasta, $filtros_fiscales)
            ->with('client', 'current_acount.credit_account')
            ->orderBy('fecha', 'ASC')
            ->orderBy('id', 'ASC')
            ->chunk(self::TANDA_FILAS_EXCEL, function ($certificados) use (&$filas) {

                foreach ($certificados as $certificado) {

                    $cobro = $certificado->current_acount;

                    $filas[] = [
                        'fecha'            => substr((string) $certificado->fecha, 0, 10),
                        'certificado'      => $certificado->numero_certificado,
                        'cliente'          => $certificado->client ? $certificado->client->name : null,
                        'cuit_cliente'     => $certificado->client ? $certificado->client->cuit : null,
                        'regimen'          => $certificado->regimen,
                        'base_imponible'   => is_null($certificado->base_imponible) ? null : (float) $certificado->base_imponible,
                        'alicuota'         => is_null($certificado->alicuota) ? null : (float) $certificado->alicuota,
                        'importe'          => (float) $certificado->importe,
                        // Sin cobro (fila migrada) la retención cuenta como pesos.
                        'moneda_id'        => $cobro ? $cobro->moneda_id : null,
                    ];
                }
            });

        return $filas;
    }

    /**
     * Query base de las retenciones de IVA del Excel: los certificados de impuesto `iva` con importe
     * distinto de cero del período (con el filtro de moneda del cobro). La usan las filas de la hoja
     * y su conteo previo.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private static function query_retenciones_iva_filas($user_id, $desde, $hasta, $filtros_fiscales)
    {
        list($desde, $hasta) = self::rango($desde, $hasta);

        $query = RetencionSufrida::query()
            ->where('user_id', $user_id)
            ->where('impuesto', 'iva')
            ->whereDate('fecha', '>=', $desde)
            ->whereDate('fecha', '<=', $hasta)
            ->where('importe', '!=', 0);

        return self::aplicar_moneda_de_retencion($query, $filtros_fiscales);
    }

    /**
     * Cantidad TOTAL de filas de detalle que tendría el Excel de la posición fiscal (las cinco hojas de
     * detalle sumadas), contada con las mismas queries que arman las filas y sin traerlas. El
     * controlador la usa antes de generar el libro para rechazar un período demasiado grande.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_fiscales `moneda_operacion`, `punto_venta`, `cuit`.
     * @return int
     */
    public static function contar_filas_detalle_iva($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        return self::query_iva_debito($user_id, $desde, $hasta, $filtros_fiscales)->count()
            + self::query_iva_notas_credito($user_id, $desde, $hasta, $filtros_fiscales)->count()
            + self::query_iva_credito_compras($user_id, $desde, $hasta, $filtros_fiscales)->count()
            + self::query_iva_credito_gastos($user_id, $desde, $hasta, $filtros_fiscales)->count()
            + self::query_percepciones_iva_filas($user_id, $desde, $hasta, $filtros_fiscales)->count()
            + self::query_retenciones_iva_filas($user_id, $desde, $hasta, $filtros_fiscales)->count();
    }
}
