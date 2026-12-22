<?php

namespace App\Models;

use App\Http\Controllers\Helpers\sale\CobrosPorEntregarHelper;
use App\Http\Controllers\Helpers\sale\CotizacionPorArticuloHelper;

use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\sale\DescuentoAutomaticoDelTicketHelper;
use App\Http\Controllers\Helpers\sale\DescuentosEnPreciosEsquemaHelper;
use App\Http\Controllers\Helpers\sale\RecargosEnPreciosEsquemaHelper;
use App\Models\Relations\RenglonesDeVenta;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Venta del sistema (remito / facturación asociada).
 *
 * @property int|null $dias_alerta_venta_no_cobrada_personalizado Días hasta mostrar alerta de cobro pendiente; null usa la jerarquía global de usuarios.
 */
class Sale extends Model
{
    use SoftDeletes;

    /**
     * Expresion SQL de la fecha por la que se fecha una venta cuando el comercio reporta por fecha
     * de pedido.
     *
     * 🔴 El COALESCE no es decorativo: una venta SIN `fecha_entrega` cargada tiene que seguir
     * cayendo en algun periodo (el de su carga) y no desaparecer del listado. Truvari tiene 1 asi
     * en agosto de 2026 sobre 299 ventas; sacar el COALESCE la borraria de la pantalla.
     *
     * Va calificada con `sales.` porque estos reportes viajan con joins y subqueries encima
     * (`whereHas('articles', ...)`, por ejemplo) y `created_at` a secas seria ambigua.
     */
    const EXPRESION_FECHA_DE_PEDIDO = 'COALESCE(sales.fecha_entrega, sales.created_at)';

    /**
     * Condicion SQL de "venta en pesos": todo lo que no es dolares.
     *
     * 🔴 Decision de Lucas (30/9/2026): una venta con `moneda_id` NULL (o 0) se trata SIEMPRE como
     * pesos. Es lo que ya hacia el Estado de Resultados (`ContabilidadRepository`: "solo
     * `moneda_id = 2` es USD; 0, NULL y 1 son pesos"); el listado de Ventas, en cambio, comparaba
     * `moneda_id = 1` y una venta sin moneda no sumaba en ninguno de los dos chips. Un `= 1` pelado
     * sobre `sales.moneda_id` es la forma de reintroducir ese defecto: usar esta constante.
     *
     * Va calificada con `sales.` por el mismo motivo que EXPRESION_FECHA_DE_PEDIDO.
     */
    const EXPRESION_EN_PESOS = '(sales.moneda_id IS NULL OR sales.moneda_id <> 2)';

    protected $guarded = [];

    protected $dates = ['fecha_entrega'];

    /**
     * Toda venta nace con moneda: si quien la crea no la manda (o la manda vacia o en 0), es pesos.
     *
     * Solo `creating` y `updating` con `moneda_id` tocado, y NO un `saving` a secas: un `saving`
     * corre en cada `->save()` de un Sale, y un modelo cargado con `select('id', 'total')` tiene
     * `moneda_id` ausente; ahi el hook escribiria 1 encima de una venta en dolares. `creating` ve un
     * modelo nuevo entero, y en `updating` solo se mira cuando alguien asigno `moneda_id` a proposito.
     *
     * @return void
     */
    protected static function booted()
    {
        static::creating(function ($sale) {

            if (empty($sale->moneda_id)) {
                $sale->moneda_id = 1;
            }
        });

        static::updating(function ($sale) {

            if ($sale->isDirty('moneda_id') && empty($sale->moneda_id)) {
                $sale->moneda_id = 1;
            }
        });
    }

    /**
     * Casts de atributos serializados para exponer tipos consistentes en API.
     */
    protected $casts = [
        // Bitácora detallada de auditoría enviada desde el módulo vender.
        'log' => 'array',
        'ajustes_consolidados_en_renglones' => 'boolean',
        // Venta creada por una subida desde el equipo (modo offline): la usa el distintivo "Offline" del listado.
        'guardada_offline' => 'boolean',
    ];

    public function attributesToArray()
    {
        $atributos = parent::attributesToArray();
        if (!empty($atributos['ajustes_consolidados_en_renglones']) && array_key_exists('forzar_total_monto', $atributos)) {
            // Las SPA instaladas todavía suman el campo original como ajuste pendiente.
            $atributos['forzar_total_monto_historico'] = $atributos['forzar_total_monto'];
            $atributos['forzar_total_monto'] = null;
        }
        unset($atributos['ajustes_consolidados_en_renglones']);

        return $atributos;
    }

    public function current_acount_payment_methods(){
        // Las columnas informativas `auto_*` (descuento automático del ticket) se piden sólo si la base las tiene.
        return $this->belongsToMany(CurrentAcountPaymentMethod::class)->withPivot(
            DescuentoAutomaticoDelTicketHelper::columnas_pivot(['amount', 'discount_percentage', 'discount_amount', 'caja_id', 'amount_cotizado', 'cotizacion', 'moneda_id', 'cuota_id'])
        );
    }

    function article_purchases() {
        return $this->hasMany(ArticlePurchase::class);
    }

    function moneda() {
        return $this->belongsTo(Moneda::class);
    }

    function stock_movements() {
        return $this->hasMany(StockMovement::class);
    }

    public function actualizandose_por() {
        return $this->belongsTo(User::class, 'actualizandose_por_id');
    }

    public function afip_tipo_comprobante() {
        return $this->belongsTo(AfipTipoComprobante::class);
    }

    public function impressions() {
        return $this->hasMany('App\Models\Impression');
    }

    function scopeWithAll($query) {
        $query->with('client.iva_condition', 'client.price_type', 'client.credit_accounts', 'client.location.provincia', 'buyer.comercio_city_client', 'articles.article_variants', 'articles.price_types', 'articles.addresses', 'impressions', 'discounts', 'surchages', 'afip_tickets.afip_errors', 'afip_tickets.afip_observations', 'nota_credito_afip_tickets', 'afip_tickets.nota_credito_afip.afip_errors', 'combos.articles', 'order.cupon', 'services', 'employee', 'budget.articles', 'budget.client', 'budget.discounts', 'budget.surchages', 'current_acount_payment_method', 'order_production.client', 'order_production.articles', 'afip_errors', 'afip_observations', 'current_acount', 'current_acount_payment_methods', 'price_type', 'sale_modifications', 'sale_deletion_records', 'sale_delivery_info', 'sale_sender_info', 'seller_commissions', 'promocion_vinotecas.articles', 'afip_information.iva_condition', 'meli_order')
        ->withCount(['sale_modifications', 'devoluciones']);
    }

    /**
     * Imágenes de artículos de la venta (opt-in vía SaleArticlesEagerLoadHelper).
     */
    public function scopeWithSaleArticlesImages($query)
    {
        return $query->with(['articles.images']);
    }

    function meli_order() {
        return $this->belongsTo(MeliOrder::class);
    }

    function sale_modifications() {
        return $this->hasMany(SaleModification::class);
    }

    /**
     * Devoluciones de la venta: las notas de crédito (`current_acounts.status = 'nota_credito'`) que tienen
     * artículos devueltos. Una nota de monto libre (sin renglones) no es una devolución de mercadería.
     *
     * 🔴 La condición va como `whereRaw` con LITERALES, sin bindings: esta relación se cuenta con
     * `withCount` en `scopeWithAll()`, y un binding dentro de un subselect del SELECT se corre de lugar en
     * cualquier `->pluck()` / `->get([columnas])` / `->first([columnas])` posterior (Laravel cambia las
     * columnas pero conserva los bindings de select). Con literales no hay binding que correr.
     *
     * El EXISTS usa `cc_sale_id_idx` (current_acounts.sale_id) y `aca_current_acount_idx`
     * (article_current_acount.current_acount_id).
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function devoluciones() {
        return $this->hasMany(CurrentAcount::class)
            ->whereRaw("current_acounts.status = 'nota_credito'")
            ->whereRaw('EXISTS (SELECT 1 FROM article_current_acount WHERE article_current_acount.current_acount_id = current_acounts.id)');
    }

    /**
     * Motivo elegido de la lista al eliminar la venta (aunque el motivo se haya borrado de la lista después).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function sale_deletion_reason() {
        return $this->belongsTo(SaleDeletionReason::class)->withTrashed();
    }

    /**
     * Usuario que eliminó la venta.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function deleted_by() {
        return $this->belongsTo(User::class, 'deleted_by_user_id');
    }

    /**
     * Historial de bajas (y restauraciones) de la venta, de la más vieja a la más nueva.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function sale_deletion_records() {
        return $this->hasMany(SaleDeletionRecord::class)->orderBy('id');
    }

    /**
     * Datos de envío personalizados para la etiqueta; opcional (1:1).
     */
    public function sale_delivery_info() {
        return $this->hasOne(SaleDeliveryInfo::class);
    }

    /**
     * Remitente preferido para la etiqueta (cabecera del negocio en el PDF).
     */
    public function sale_sender_info() {
        return $this->belongsTo(SaleSenderInfo::class);
    }

    public function price_type() {
        return $this->belongsTo(PriceType::class);
    }

    public function address() {
        return $this->belongsTo('App\Models\Address');
    }

    function afip_errors() {
        return $this->hasMany(AfipError::class);
    }

    function afip_observations() {
        return $this->hasMany(AfipObservation::class);
    }

    public function budget() {
        return $this->belongsTo('App\Models\Budget');
    }

    public function order_production() {
        return $this->belongsTo('App\Models\OrderProduction');
    }

    public function sale_type() {
        return $this->belongsTo('App\Models\SaleType');
    }

    public function afip_information() {
        return $this->belongsTo('App\Models\AfipInformation');
    }

    public function afip_tickets() {
        return $this->hasMany('App\Models\AfipTicket');
    }

    /**
     * Id del primer ticket de AFIP de la venta que tiene CAE (la factura autorizada), o null si no hay.
     * Mismo criterio que la detección automática de SaleController@pdf (origen tienda): orden por id
     * ascendente. Sirve para armar el link del PDF con `afip_ticket_id` y que salga la factura y no
     * el comprobante X (error #172 de Ferretotal).
     *
     * @return int|null
     */
    public function id_de_factura_autorizada()
    {
        $ticket = $this->afip_tickets()
            ->whereNotNull('cae')
            ->where('cae', '!=', '')
            ->orderBy('id', 'asc')
            ->first();

        return is_null($ticket) ? null : (int) $ticket->id;
    }

    public function nota_credito_afip_tickets() {
        return $this->hasMany('App\Models\AfipTicket', 'sale_nota_credito_id');
    }

    public function user() {
        return $this->belongsTo('App\Models\User', 'user_id');
    }

    public function employee() {
        return $this->belongsTo('App\Models\User', 'employee_id');
    }

    public function current_acount() {
        return $this->hasOne('App\Models\CurrentAcount');
    }

    public function current_acounts() {
        return $this->hasMany('App\Models\CurrentAcount');
    }

    public function order() {
        return $this->belongsTo('App\Models\Order');
    }

    public function tienda_nube_order() {
        return $this->belongsTo(TiendaNubeOrder::class);
    }

    public function discounts() {
        return $this->belongsToMany('App\Models\Discount')->withTrashed()->withPivot('percentage');
    }

    public function surchages() {
        return $this->belongsToMany('App\Models\Surchage')->withTrashed()->withPivot('percentage');
    }

    protected function newBelongsToMany(Builder $query, Model $parent, $table, $foreignPivotKey, $relatedPivotKey,
                                        $parentKey, $relatedKey, $relationName = null)
    {
        if (in_array($table, RenglonesDeVenta::TABLAS, true)) {
            return (new RenglonesDeVenta($query, $parent, $table, $foreignPivotKey, $relatedPivotKey,
                $parentKey, $relatedKey, $relationName))->con_precio_consolidado();
        }

        return parent::newBelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey,
            $parentKey, $relatedKey, $relationName);
    }

    /*
        🔴 LAS CUATRO RELACIONES DE RENGLONES PIDEN `price_sin_recargos_de_venta` POR LA GUARDA DE
        ESQUEMA, NUNCA A MANO (mision recargos-en-precios-editable, 28/9/2026).

        Un deploy sube los archivos ANTES de migrar. Si la columna se escribiera pelada en el
        `withPivot()`, en esa ventana Eloquent la nombraria en el SELECT de CADA carga de renglones
        y se caeria abrir cualquier venta, el listado, los PDF, la factura y la cuenta corriente —no
        solo el alta—. `RecargosEnPreciosEsquemaHelper::columnas_pivot()` la agrega solo si la
        tabla ya la tiene. Ver el encabezado de ese helper.

        🔴 LO MISMO VALE PARA `price_sin_descuentos_de_venta` (mision
        descuentos-aplicar-al-precio-del-articulo, 8/10/2026): entra por
        `DescuentosEnPreciosEsquemaHelper::columnas_pivot()`, anidado con el de recargos, y nunca
        pelada en el `withPivot()`. Son DOS columnas con DOS memos: si una se escribe a mano, en la
        ventana del deploy se cae la lectura de toda venta.
    */
    public function articles() {
        return $this->belongsToMany('App\Models\Article')->withTrashed()->withPivot(CotizacionPorArticuloHelper::columnas(DescuentosEnPreciosEsquemaHelper::columnas_pivot(RecargosEnPreciosEsquemaHelper::columnas_pivot(['id', 'amount', 'cost', 'price', 'returned_amount', 'delivered_amount', 'discount', 'with_dolar', 'checked_amount', 'variant_description', 'name', 'article_variant_id', 'price_type_personalizado_id', 'ganancia', 'fecha_agregado', 'iva_percentage', 'price_sin_iva'], 'article_sale'), 'article_sale'), 'article_sale'))->withTrashed();
    }

    public function combos() {
        return $this->belongsToMany('App\Models\Combo')->withPivot(DescuentosEnPreciosEsquemaHelper::columnas_pivot(RecargosEnPreciosEsquemaHelper::columnas_pivot(['amount', 'price', 'cost'], 'combo_sale'), 'combo_sale'))->withTrashed();
    }

    public function promocion_vinotecas() {
        return $this->belongsToMany(PromocionVinoteca::class)->withPivot(DescuentosEnPreciosEsquemaHelper::columnas_pivot(RecargosEnPreciosEsquemaHelper::columnas_pivot(['amount', 'price'], 'promocion_vinoteca_sale'), 'promocion_vinoteca_sale'))->withTrashed();
    }

    public function services() {
        return $this->belongsToMany('App\Models\Service')->withPivot(DescuentosEnPreciosEsquemaHelper::columnas_pivot(RecargosEnPreciosEsquemaHelper::columnas_pivot(['discount', 'amount', 'price', 'returned_amount'], 'sale_service'), 'sale_service'));
    }

    public function client() {
        return $this->belongsTo('App\Models\Client')->withTrashed();
    }

    /**
     * Remitos de la venta (mision remitos-entregas, a3a). Solo tiene sentido en una venta con
     * `uses_delivery_notes = 1`; nunca se carga en `withAll`, para que una venta comun no ejecute
     * ninguna consulta de remitos.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function delivery_notes() {
        return $this->hasMany(DeliveryNote::class);
    }

    public function buyer() {
        return $this->belongsTo('App\Models\Buyer');
    }

    public function current_acount_payment_method() {
        return $this->belongsTo('App\Models\CurrentAcountPaymentMethod');
    }

    public function seller_commissions() {
        return $this->hasMany('App\Models\SellerCommission');
    }

    public function seller() {
        return $this->belongsTo(Seller::class);
    }

    /**
     * Relación hacia la venta consolidada que agrupa esta venta original.
     * Nulo si la venta no fue incluida en ninguna consolidación de facturación.
     */
    public function consolidacion_facturacion() {
        return $this->belongsTo(Sale::class, 'consolidacion_facturacion_id');
    }

    /**
     * Ventas individuales (originales) que fueron agrupadas bajo esta venta consolidada.
     * Solo aplica cuando is_consolidacion_facturacion = 1.
     */
    public function ventas_consolidadas() {
        return $this->hasMany(Sale::class, 'consolidacion_facturacion_id');
    }

    /**
     * Scope: excluye las ventas contenedoras de facturación de los reportes de ventas reales
     * (ver `ConsolidarFacturacionHelper`). Usar en todos los queries que calculen totales,
     * rendimiento, caja o performance.
     *
     * 🔴 Las dos columnas van calificadas con `sales.` a propósito (17/9/2026): sin eso, cualquier
     * query que joinee otra vez la tabla `sales` —por ejemplo `ContabilidadRepository::ventas_brutas()`,
     * que joinea la venta contenedora para prorratear su IVA— revienta con
     * "Column 'is_consolidacion_facturacion' in where clause is ambiguous". Calificar no cambia el
     * resultado de ningún uso existente: el scope es de `Sale` y siempre corre sobre `sales`.
     *
     * @param  \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeSoloVentasReales($query) {
        return $query->where(function($q) {
            $q->whereNull('sales.is_consolidacion_facturacion')
              ->orWhere('sales.is_consolidacion_facturacion', 0);
        });
    }

    /**
     * Scope: incluye solo las ventas que son contenedoras de facturación AFIP.
     * Útil para listar consolidaciones emitidas.
     */
    public function scopeConsolidacionesFacturacion($query) {
        return $query->where('is_consolidacion_facturacion', 1);
    }

    /**
     * Scope: las ventas que pertenecen al módulo Ventas — terminadas y sin estado de venta.
     *
     * Es el criterio con el que la pantalla de Ventas arma su listado del día
     * (`SaleController::index`, `modulo == 'ventas'`): una venta sin terminar vive en Depósito /
     * Por entregar, y una con `sale_status_id` vive en Por estado. Ninguna de las dos se ve en
     * Ventas.
     *
     * 🔴 EL LISTADO Y LOS EXCEL DE VENTAS TIENEN QUE MOVERSE JUNTOS (5/10/2026). Hasta esta fecha
     * el listado filtraba esto a mano y los Excel no: en la demo el día tenía 8 ventas en pantalla
     * ($167.890,04) y el Excel traía 9 ($175.890,04), con una venta sin terminar que el dueño nunca
     * vio en el listado. Por eso el criterio vive acá y lo consumen los dos; si alguien lo vuelve a
     * copiar en un solo lado, el Excel vuelve a sumar plata que la pantalla no muestra.
     *
     * Columnas calificadas con `sales.` por el mismo motivo que `scopeSoloVentasReales()`: un
     * query que joinee otra vez `sales` no puede quedar con una columna ambigua. Para el listado
     * de siempre es el mismo SQL que tenía escrito a mano, solo cambia la calificación.
     *
     * Con la opción del comercio `cobros_por_entregar_en_fecha_de_cobro` prendida, también entran las
     * ventas pendientes de entrega (ver `CobrosPorEntregarHelper`); apagada es el mismo SQL de siempre.
     *
     * @param  \Illuminate\Database\Eloquent\Builder $query
     * @param  \App\Models\User|int|null $user Usuario del reporte; null usa el de la sesión.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeDelModuloVentas($query, $user = null) {
        return CobrosPorEntregarHelper::aplicar_filtro_de_terminada($query, $user, 'sales')
                     ->where(function ($q) {
                         $q->whereNull('sales.sale_status_id')
                           ->orWhere('sales.sale_status_id', 0);
                     });
    }

    /**
     * Indica si el comercio fecha sus ventas por FECHA DE PEDIDO en vez de por fecha de carga.
     *
     * La preferencia (`users.fechar_ventas_por_fecha_de_entrega`) es del comercio, no de cada
     * vendedor: siempre se resuelve al usuario dueño, igual que `UserHelper::uses_listas_de_precio()`.
     *
     * Devuelve `false` —el camino de siempre— cuando no hay usuario resoluble o cuando la columna
     * todavia no existe en esa base (Eloquent devuelve null para un atributo que no vino del SELECT).
     *
     * @param  \App\Models\User|int|null $user Usuario, id de usuario, o null para el de la sesion.
     * @return bool
     */
    public static function fechaDeReportePorPedido($user = null)
    {
        if (is_null($user)) {
            $user = UserHelper::user(true);
        } else if (is_numeric($user)) {
            $user = User::find($user);
        }

        if (is_null($user)) {
            return false;
        }

        if ($user->owner_id) {
            $user = User::find($user->owner_id);

            if (is_null($user)) {
                return false;
            }
        }

        return (bool) $user->fechar_ventas_por_fecha_de_entrega;
    }

    /**
     * Scope: acota un reporte de ventas a un rango de fechas, por el criterio del comercio.
     *
     * 🔴 UN SOLO LUGAR DECIDE EL CRITERIO Y TODOS LOS REPORTES DE VENTAS LO CONSUMEN. Si el listado,
     * los dos Excel, el grafico y Rendimiento no se mueven juntos, el comercio ve el mismo mes con
     * dos numeros distintos segun por donde entre. Con el scope eso deja de depender de la
     * disciplina de la proxima sesion: se mueven juntos por construccion, y el proximo reporte de
     * ventas que alguien escriba usando el scope ya viene bien.
     *
     * 🔴 CON LA PREFERENCIA APAGADA LAS FILAS SON LAS MISMAS DE SIEMPRE, PERO LA FORMA DEL SQL
     * CAMBIO A PROPOSITO (14/9/2026). Hasta entonces el camino apagado emitia `DATE(created_at) = ?`
     * (el `whereDate()` de siempre), y una funcion sobre la columna deja al optimizador sin poder
     * usar `sales_user_id_created_at_idx` (migracion 2026_09_01_180000): MySQL recorria todas las
     * ventas del usuario y le aplicaba DATE() a cada una. Ahora un dia se pide como el rango
     * semiabierto `created_at >= 'X 00:00:00' AND created_at < 'X+1 00:00:00'` (y un rango A..B
     * como `>= 'A 00:00:00' AND < 'B+1 00:00:00'`), que es la forma para la que el indice sirve.
     * Son las MISMAS filas: cada timestamp del dia X, incluido `23:59:59`, cae adentro, y el
     * `00:00:00` del dia siguiente queda afuera. Solo cambia la forma; si alguien vuelve a poner
     * `whereDate()` "porque es mas corto", vuelve el barrido. Son ~40 comercios que no pidieron
     * nada y no ven ninguna diferencia salvo que el listado del dia carga mas rapido.
     *
     * El camino que compara el datetime completo (`$comparar_solo_la_fecha = false`, el grafico)
     * sigue igual que siempre; el prendido usa la expresion de fecha de pedido.
     *
     * @param  \Illuminate\Database\Eloquent\Builder $query
     * @param  string|\DateTimeInterface|null $from_date  Inicio del rango; null o '' no filtra nada.
     * @param  string|\DateTimeInterface|null $until_date Fin del rango; null o '' = un solo dia.
     * @param  \App\Models\User|int|null      $user       Usuario del reporte; null usa el de la sesion.
     * @param  bool $comparar_solo_la_fecha  true (default) compara solo la parte fecha, que es lo
     *                                       que hacen el listado, los Excel y Rendimiento (antes
     *                                       via whereDate, hoy via los limites del dia);
     *                                       false compara el datetime completo, que es lo que hace
     *                                       el grafico de ventas. Se respeta el que ya usaba cada
     *                                       sitio para no cambiarle las filas a ningun reporte.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeEnRangoDeFechas($query, $from_date, $until_date = null, $user = null, $comparar_solo_la_fecha = true)
    {
        if (is_null($from_date) || $from_date === '') {
            return $query;
        }

        $hay_rango = !is_null($until_date) && $until_date !== '';

        if (!self::fechaDeReportePorPedido($user)) {

            if ($hay_rango) {

                if ($comparar_solo_la_fecha) {
                    /* Mismas filas que `DATE(created_at) BETWEEN A AND B`, con el indice usable. */
                    $limites = self::limites_del_dia($from_date, $until_date);

                    return $query->where('created_at', '>=', $limites[0])
                                 ->where('created_at', '<', $limites[1]);
                }

                /* Camino del grafico, tal cual estaba escrito antes de la mision del scope. */
                return $query->where('created_at', '>=', $from_date)
                             ->where('created_at', '<=', $until_date);
            }

            if ($comparar_solo_la_fecha) {
                /* Mismas filas que `DATE(created_at) = X`, con el indice usable. */
                $limites = self::limites_del_dia($from_date);

                return $query->where('created_at', '>=', $limites[0])
                             ->where('created_at', '<', $limites[1]);
            }

            return $query->where('created_at', $from_date);
        }

        $columna = self::EXPRESION_FECHA_DE_PEDIDO;

        if ($comparar_solo_la_fecha) {
            $columna = 'DATE('.$columna.')';
        }

        if ($hay_rango) {
            return $query->whereRaw($columna.' >= ?', [self::fecha_para_bind($from_date, $comparar_solo_la_fecha)])
                         ->whereRaw($columna.' <= ?', [self::fecha_para_bind($until_date, $comparar_solo_la_fecha)]);
        }

        return $query->whereRaw($columna.' = ?', [self::fecha_para_bind($from_date, $comparar_solo_la_fecha)]);
    }

    /**
     * Normaliza el valor que va al bind del whereRaw del scope.
     *
     * `whereDate()` sabe formatear un Carbon solo; un `whereRaw()` no, y un objeto en el bind
     * revienta en PDO. `PerformanceHelper` pasa Carbon (`mes_inicio` / `mes_fin`) y los controllers
     * pasan strings, asi que las dos formas tienen que entrar por aca.
     *
     * @param  string|\DateTimeInterface $fecha
     * @param  bool $comparar_solo_la_fecha
     * @return string
     */
    private static function fecha_para_bind($fecha, $comparar_solo_la_fecha)
    {
        if ($fecha instanceof \DateTimeInterface) {
            return $fecha->format($comparar_solo_la_fecha ? 'Y-m-d' : 'Y-m-d H:i:s');
        }

        return $fecha;
    }

    /**
     * Limites del dia (o del rango de dias) con los que el camino apagado reemplaza a
     * `DATE(created_at) = X` / `DATE(created_at) BETWEEN A AND B`, listos para el bind:
     * `['A 00:00:00', 'B+1 00:00:00']`. El primero va con `>=` y el segundo con `<`.
     *
     * Con `<` sobre el arranque del dia siguiente y no con `<= 'B 23:59:59'` porque `created_at` es
     * un timestamp de MySQL y podria tener fraccion de segundo en alguna base; el semiabierto no
     * deja ningun instante del dia afuera.
     *
     * Entra un string `Y-m-d` (los controllers) o un Carbon/DateTime (`PerformanceHelper` pasa
     * `mes_inicio` / `mes_fin`, que ya traen hora), y las dos formas se normalizan con Carbon: lo
     * que se compara es siempre el arranque del dia, sin importar la hora que traiga la entrada.
     * `Carbon::instance()` copia, asi que no se muta lo que mando el llamador.
     *
     * @param  string|\DateTimeInterface      $desde
     * @param  string|\DateTimeInterface|null $hasta  null = un solo dia (`$desde`).
     * @return string[]  [inicio inclusive, fin exclusivo], los dos en `Y-m-d H:i:s`.
     */
    private static function limites_del_dia($desde, $hasta = null)
    {
        if (is_null($hasta)) {
            $hasta = $desde;
        }

        $inicio = $desde instanceof \DateTimeInterface ? Carbon::instance($desde) : Carbon::parse($desde);
        $fin = $hasta instanceof \DateTimeInterface ? Carbon::instance($hasta) : Carbon::parse($hasta);

        return [
            $inicio->startOfDay()->format('Y-m-d H:i:s'),
            $fin->startOfDay()->addDay()->format('Y-m-d H:i:s'),
        ];
    }

}
