<?php

namespace App\Http\Controllers\Helpers\import_dispatches;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\ChequeHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingEventRecorder;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use App\Http\Controllers\Helpers\currentAcount\CuentaCorrienteLock;
use App\Http\Controllers\Helpers\ProviderPriceOfferHelper;
use App\Http\Controllers\Helpers\providerOrder\ModoFacturacionHelper;
use App\Http\Controllers\Helpers\providerOrder\NewProviderOrderHelper;
use App\Http\Controllers\Helpers\providerOrder\PriceWarningHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\Address;
use App\Models\Article;
use App\Models\ImportDispatch;
use App\Models\ImportDispatchCost;
use App\Models\ImportDispatchItem;
use App\Models\Provider;
use App\Models\ProviderOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Logica de negocio de los despachos de importacion (mision importaciones-despachos, d3): alta (con la compra al
 * proveedor del exterior), edicion, borrado, vista previa del reparto y la guarda de la compra generada. La
 * liquidacion y su deshacer viven en `ImportDispatchSettlementHelper`; el calculo, en
 * `ImportDispatchAllocationCalculator`.
 *
 * Los errores son `\DomainException` con el texto exacto que ve el usuario (422); un despacho, proveedor, articulo o
 * deposito ajeno es 404 (codigo 404 de la excepcion).
 */
class ImportDispatchHelper
{
    /** Estado de un despacho registrado cuya mercaderia todavia no entro al stock. */
    const STATUS_IN_TRANSIT = 'in_transit';

    /** Estado de un despacho liquidado. */
    const STATUS_SETTLED = 'settled';

    /** Tipos de gasto validos. */
    const COST_TYPES = ['freight', 'insurance', 'duties', 'statistics_fee', 'customs_broker', 'other'];

    /** Textos exactos de los 422. */
    const MESSAGE_FIXED_ITEMS = 'Los artículos, las cantidades y el FOB no se cambian en un despacho registrado: borralo y cargalo de nuevo.';
    const MESSAGE_SETTLED_EDIT = 'El despacho está liquidado: deshacé la liquidación para modificarlo.';
    const MESSAGE_SETTLED_DELETE = 'Deshacé la liquidación antes de borrar el despacho.';
    const MESSAGE_NO_PROVIDER = 'Elegí el proveedor del exterior.';
    const MESSAGE_NO_RATE = 'Cargá el tipo de cambio del despacho.';
    const MESSAGE_NO_ITEMS = 'Agregá al menos un artículo.';

    /**
     * Bandera para que la baja de la compra generada pase la guarda de `ProviderOrderController`: solo el borrado del
     * despacho la prende, y la apaga en un `finally`.
     *
     * @var bool
     */
    public static $compra_en_baja = false;

    // ------------------------------------------------------------------------------------------
    // Lectura
    // ------------------------------------------------------------------------------------------

    /**
     * Despacho del dueño (404 si no existe o es de otro).
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\ImportDispatch
     *
     * @throws \DomainException  404.
     */
    public static function own_dispatch($owner_id, $id)
    {
        $dispatch_id = ChequeHelper::id_del_dueno(ImportDispatch::class, $id, $owner_id);

        if (is_null($dispatch_id)) {
            throw new \DomainException('El despacho no existe o no es de tu cuenta.', 404);
        }

        return ImportDispatch::find($dispatch_id);
    }

    /**
     * Listado de despachos del dueño, del mas nuevo al mas viejo.
     *
     * @param int $owner_id
     * @param string|null $status  'in_transit' | 'settled' | null (todos).
     * @param string|null $from  'Y-m-d' desde (fecha del despacho).
     * @param string|null $until  'Y-m-d' hasta.
     * @return array  ['models' => [...]] con cada despacho, sus renglones, gastos y proveedor.
     */
    public static function listing($owner_id, $status = null, $from = null, $until = null)
    {
        $query = ImportDispatch::where('user_id', $owner_id)->withAll();

        if (!empty($status)) {
            $query->where('status', $status);
        }

        if (!empty($from)) {
            $query->where('dispatch_date', '>=', $from);
        }

        if (!empty($until)) {
            $query->where('dispatch_date', '<=', $until);
        }

        return ['models' => $query->orderBy('dispatch_date', 'DESC')->orderBy('id', 'DESC')->get()];
    }

    // ------------------------------------------------------------------------------------------
    // Alta
    // ------------------------------------------------------------------------------------------

    /**
     * Da de alta un despacho y la compra al proveedor del exterior que genera, todo en una transaccion y bajo el
     * candado de la cuenta corriente del proveedor.
     *
     * La compra nace en la moneda del despacho, SIN mover stock ni precios (`update_stock = 0`, `update_prices = 0`) y
     * con la deuda en la cuenta corriente del proveedor. No se usa `ProviderOrderAltaHelper::crear` porque ese camino
     * le copia a la compra las bonificaciones del proveedor (`precargar_bonificaciones_proveedor`) y bajaria la deuda:
     * el importe FOB del despacho es lo que se debe. El resto del camino es el mismo (create, attach, procesar).
     *
     * @param int $owner_id
     * @param array $data  Cuerpo del alta (ver `ImportacionesTestCase`).
     * @return \App\Models\ImportDispatch
     *
     * @throws \DomainException  404 si algo es de otro dueño; 422 con el texto exacto si falta un dato.
     */
    public static function store($owner_id, array $data)
    {
        $items = self::clean_items(self::list_value($data, 'items'));
        $costs = self::clean_costs(self::list_value($data, 'costs'));

        self::assert_own_references($owner_id, $data, $items, $costs);
        self::assert_header($data, $items);
        self::assert_items_have_amount_and_fob($owner_id, $items);
        self::assert_costs_have_rate(['moneda_id' => ((int) self::value($data, 'moneda_id', 2) === 1) ? 1 : 2, 'exchange_rate' => self::value($data, 'exchange_rate', 0)], $costs);

        $moneda_id = ((int) self::value($data, 'moneda_id', 2) === 1) ? 1 : 2;
        $rate = $moneda_id === 2 ? (float) $data['exchange_rate'] : 1.0;

        $dispatch = DB::transaction(function () use ($owner_id, $data, $items, $costs, $moneda_id, $rate) {

            // Candado de la cuenta corriente del proveedor como primera sentencia: la compra entra a su cadena de saldos.
            CuentaCorrienteLock::bloquear('provider', (int) $data['provider_id']);

            $dispatch = ImportDispatch::create([
                'user_id'           => $owner_id,
                'number'            => trim((string) self::value($data, 'number', '')),
                'dispatch_date'     => self::value($data, 'dispatch_date', date('Y-m-d')),
                'provider_id'       => (int) $data['provider_id'],
                'moneda_id'         => $moneda_id,
                'exchange_rate'     => $rate,
                'allocation_method' => self::value($data, 'allocation_method') === 'weight' ? 'weight' : 'value',
                'address_id'        => !empty($data['address_id']) ? (int) $data['address_id'] : null,
                'status'            => self::STATUS_IN_TRANSIT,
                'notes'             => self::value($data, 'notes'),
            ]);

            foreach ($items as $item) {
                ImportDispatchItem::create(array_merge($item, ['user_id' => $owner_id, 'import_dispatch_id' => $dispatch->id]));
            }

            foreach ($costs as $cost) {
                ImportDispatchCost::create(array_merge($cost, ['user_id' => $owner_id, 'import_dispatch_id' => $dispatch->id]));
            }

            $order = self::create_provider_order($owner_id, $dispatch, $items);

            $dispatch->provider_order_id = $order->id;
            $dispatch->save();

            DB::table('provider_orders')->where('id', $order->id)->update(['import_dispatch_id' => $dispatch->id]);

            return $dispatch;
        });

        self::notify($owner_id, 'provider_orders', $dispatch->provider_order_id, 'created');
        self::notify($owner_id, 'import_dispatches', $dispatch->id, 'created');

        return $dispatch->fresh();
    }

    /**
     * Crea y procesa la compra al proveedor del exterior (sin stock, sin precios, con deuda en su cuenta corriente).
     *
     * @param int $owner_id
     * @param \App\Models\ImportDispatch $dispatch
     * @param array $items  Renglones ya limpios.
     * @return \App\Models\ProviderOrder
     */
    protected static function create_provider_order($owner_id, ImportDispatch $dispatch, array $items)
    {
        $controller = new Controller();

        $articles = [];

        foreach ($items as $item) {

            $article = Article::find($item['article_id']);

            // Renglon de la compra con el FOB en la moneda del despacho (la compra de dolares guarda dolares).
            $articles[] = [
                'id'            => $article->id,
                'bar_code'      => $article->bar_code,
                'provider_code' => $article->provider_code,
                'pivot'         => [
                    'cost'            => $item['fob_unit'],
                    'amount'          => $item['amount'],
                    'received'        => $item['amount'],
                    'price'           => null,
                    'discount'        => 0,
                    'iva_id'          => null,
                    'cost_in_dollars' => 0,
                    'update_provider' => 0,
                ],
            ];
        }

        $order = ProviderOrder::create([
            'num'                                    => $controller->num('provider_orders', $owner_id),
            'modo_facturacion'                       => ModoFacturacionHelper::MANUAL,
            'total_with_iva'                         => 0,
            'total_from_provider_order_afip_tickets' => 0,
            'provider_id'                            => $dispatch->provider_id,
            'provider_order_status_id'               => 1,
            'update_stock'                           => 0,
            'update_prices'                          => 0,
            'precios_incluyen_iva'                   => 0,
            'moneda_id'                              => $dispatch->moneda_id,
            'generate_current_acount'                => 1,
            'address_id'                             => $dispatch->address_id,
            'numero_comprobante'                     => 'Despacho '.$dispatch->number,
            'user_id'                                => $owner_id,
            'created_at'                             => $dispatch->dispatch_date,
        ]);

        $helper = new NewProviderOrderHelper($order, $articles);
        $helper->catalogar_costo_del_proveedor = false;
        $helper->attach_articles();

        ModoFacturacionHelper::check_modo_facturacion($order, $helper);

        $helper->procesar_pedido();

        return $order;
    }

    // ------------------------------------------------------------------------------------------
    // Edicion
    // ------------------------------------------------------------------------------------------

    /**
     * Edita un despacho en transito: cabecera (numero, fecha, tipo de cambio, metodo, deposito, notas), gastos (la
     * lista REEMPLAZA a la actual) y lote, peso y "actualizar costo" de cada renglon. Los articulos, las cantidades y el
     * FOB no se cambian, ni se agregan o sacan renglones.
     *
     * @param int $owner_id
     * @param int $id
     * @param array $data  Mismo cuerpo que el alta; los renglones llevan su `id`.
     * @return \App\Models\ImportDispatch
     *
     * @throws \DomainException  404 si es ajeno; 422 si esta liquidado o se tocan los renglones.
     */
    public static function update($owner_id, $id, array $data)
    {
        $dispatch = self::own_dispatch($owner_id, $id);

        if ($dispatch->status === self::STATUS_SETTLED) {
            throw new \DomainException(self::MESSAGE_SETTLED_EDIT);
        }

        $payload_items = self::list_value($data, 'items');
        $costs = self::clean_costs(self::list_value($data, 'costs'));

        self::assert_own_references($owner_id, ['provider_id' => $dispatch->provider_id, 'address_id' => self::value($data, 'address_id')], [], $costs);

        $current_items = ImportDispatchItem::where('import_dispatch_id', $dispatch->id)->where('user_id', $owner_id)->get();

        self::assert_same_items($current_items, $payload_items);
        self::assert_costs_have_rate(['moneda_id' => $dispatch->moneda_id, 'exchange_rate' => $dispatch->moneda_id == 2 && !empty($data['exchange_rate']) ? $data['exchange_rate'] : $dispatch->exchange_rate], $costs);

        $rate_or_date_changed = false;

        DB::transaction(function () use ($owner_id, $dispatch, $data, $payload_items, $costs, $current_items, &$rate_or_date_changed) {

            // Candado del despacho: dos ediciones o una edicion y una liquidacion no se pisan.
            $locked = ImportDispatch::where('id', $dispatch->id)->lockForUpdate()->first();

            if ($locked->status === self::STATUS_SETTLED) {
                throw new \DomainException(self::MESSAGE_SETTLED_EDIT);
            }

            $new_rate = $locked->moneda_id == 2 && isset($data['exchange_rate']) ? (float) $data['exchange_rate'] : (float) $locked->exchange_rate;
            $new_date = !empty($data['dispatch_date']) ? substr((string) $data['dispatch_date'], 0, 10) : substr((string) $locked->dispatch_date, 0, 10);

            $rate_or_date_changed = abs($new_rate - (float) $locked->exchange_rate) > 0.00001
                || $new_date !== substr((string) $locked->dispatch_date, 0, 10);

            $locked->number = trim((string) self::value($data, 'number', $locked->number));
            $locked->dispatch_date = $new_date;
            $locked->exchange_rate = $new_rate;
            $locked->allocation_method = self::value($data, 'allocation_method', $locked->allocation_method) === 'weight' ? 'weight' : 'value';
            $locked->address_id = !empty($data['address_id']) ? (int) $data['address_id'] : $locked->address_id;
            $locked->notes = self::value($data, 'notes', $locked->notes);
            $locked->save();

            // Renglones: solo lote, peso y "actualizar costo".
            $by_id = [];

            foreach ($payload_items as $payload) {
                $by_id[(int) $payload['id']] = $payload;
            }

            foreach ($current_items as $item) {

                $payload = $by_id[(int) $item->id];

                $item->unit_weight = (isset($payload['unit_weight']) && $payload['unit_weight'] !== '') ? (float) $payload['unit_weight'] : null;
                $item->lot_code = (isset($payload['lot_code']) && trim((string) $payload['lot_code']) !== '') ? trim((string) $payload['lot_code']) : null;
                $item->lot_expiration_date = !empty($payload['lot_expiration_date']) ? substr((string) $payload['lot_expiration_date'], 0, 10) : null;
                $item->update_cost = array_key_exists('update_cost', $payload) ? ((int) !empty($payload['update_cost'])) : $item->update_cost;
                $item->save();
            }

            // Gastos: la lista reemplaza a la actual (con id = se actualiza; sin id = nuevo; el que no viene se borra).
            $kept = [];

            foreach ($costs as $cost) {

                $existing = !empty($cost['id'])
                    ? ImportDispatchCost::where('id', (int) $cost['id'])->where('import_dispatch_id', $locked->id)->where('user_id', $owner_id)->first()
                    : null;

                $fields = $cost;
                unset($fields['id']);

                if (is_null($existing)) {
                    $existing = ImportDispatchCost::create(array_merge($fields, ['user_id' => $owner_id, 'import_dispatch_id' => $locked->id]));
                } else {
                    $existing->update($fields);
                }

                $kept[] = (int) $existing->id;
            }

            ImportDispatchCost::where('import_dispatch_id', $locked->id)->where('user_id', $owner_id)->whereNotIn('id', $kept)->delete();

            // La compra generada sigue al despacho: fecha, deposito y numero de comprobante.
            if (!is_null($locked->provider_order_id)) {

                DB::table('provider_orders')
                    ->where('id', $locked->provider_order_id)
                    ->where('user_id', $owner_id)
                    ->update([
                        'created_at'         => $locked->dispatch_date,
                        'address_id'         => $locked->address_id,
                        'numero_comprobante' => 'Despacho '.$locked->number,
                        'updated_at'         => date('Y-m-d H:i:s'),
                    ]);
            }
        });

        // Un cambio de tipo de cambio o de fecha cambia el asiento de la compra (la cotizacion sale del despacho).
        if ($rate_or_date_changed && !is_null($dispatch->provider_order_id)) {
            self::notify($owner_id, 'provider_orders', $dispatch->provider_order_id, 'updated');
        }

        self::notify($owner_id, 'import_dispatches', $dispatch->id, 'updated');

        return $dispatch->fresh();
    }

    // ------------------------------------------------------------------------------------------
    // Borrado
    // ------------------------------------------------------------------------------------------

    /**
     * Borra un despacho en transito junto con la compra que genero (por el mismo camino que borrar una compra: devuelve
     * la deuda de la cuenta corriente del proveedor).
     *
     * @param int $owner_id
     * @param int $id
     * @return void
     *
     * @throws \DomainException  404 si es ajeno; 422 si esta liquidado.
     */
    public static function destroy($owner_id, $id)
    {
        $dispatch = self::own_dispatch($owner_id, $id);

        if ($dispatch->status === self::STATUS_SETTLED) {
            throw new \DomainException(self::MESSAGE_SETTLED_DELETE);
        }

        $order_id = $dispatch->provider_order_id;

        DB::transaction(function () use ($owner_id, $dispatch, $order_id) {

            $locked = ImportDispatch::where('id', $dispatch->id)->lockForUpdate()->first();

            if ($locked->status === self::STATUS_SETTLED) {
                throw new \DomainException(self::MESSAGE_SETTLED_DELETE);
            }

            if (!is_null($order_id)) {

                self::$compra_en_baja = true;

                try {
                    $response = app(\App\Http\Controllers\ProviderOrderController::class)->destroy($order_id);
                } finally {
                    self::$compra_en_baja = false;
                }

                if (method_exists($response, 'getStatusCode') && $response->getStatusCode() >= 400) {

                    $body = json_decode($response->getContent(), true);

                    throw new \DomainException(is_array($body) && isset($body['message']) ? $body['message'] : 'No se pudo borrar la compra del despacho.');
                }
            }

            ImportDispatchItem::where('import_dispatch_id', $locked->id)->where('user_id', $owner_id)->delete();
            ImportDispatchCost::where('import_dispatch_id', $locked->id)->where('user_id', $owner_id)->delete();
            $locked->delete();
        });

        if (!is_null($order_id)) {
            self::notify($owner_id, 'provider_orders', $order_id, 'deleted');
        }

        self::notify($owner_id, 'import_dispatches', $dispatch->id, 'deleted');
    }

    // ------------------------------------------------------------------------------------------
    // Vista previa
    // ------------------------------------------------------------------------------------------

    /**
     * Vista previa del reparto (solo lectura): por renglon el FOB en pesos, el gasto asignado, el total y el unitario
     * puestos y el costo actual del articulo; los totales; los creditos fiscales y, si el dueño tiene
     * `aviso_precio_compras`, el aviso de precio contra el FOB unitario en pesos.
     *
     * @param int $owner_id
     * @param int $id
     * @return array  ['rows', 'totals', 'credits', 'price_warnings'].
     *
     * @throws \DomainException  404 si es ajeno; 422 si falta el peso para repartir por peso.
     */
    public static function preview($owner_id, $id)
    {
        $dispatch = self::own_dispatch($owner_id, $id);

        $calculation = self::calculate($owner_id, $dispatch);

        $rows = [];
        $fob_total = 0.0;
        $warning_rows = [];
        $rate = $dispatch->moneda_id == 2 ? (float) $dispatch->exchange_rate : 1.0;

        foreach ($calculation['rows'] as $index => $row) {

            $item = $calculation['items'][$index];

            $article = Article::where('id', $item['article_id'])->where('user_id', $owner_id)->first();

            $rows[] = [
                'article_id'        => (int) $row['article_id'],
                'amount'            => $row['amount'],
                'fob_pesos'         => $row['fob_pesos'],
                'allocated_by_type' => $row['allocated_by_type'],
                'allocated_cost'    => $row['allocated_cost'],
                'total_cost'        => $row['total_cost'],
                'unit_cost'         => $row['unit_cost'],
                'current_cost'      => is_null($article) ? null : (float) $article->cost,
            ];

            $fob_total += $row['fob_pesos'];

            // Aviso de precio: el costo nuevo es el FOB unitario en pesos (sin gastos), como cargaria una compra comun.
            $warning_rows[] = ['article_id' => (int) $row['article_id'], 'cost' => round((float) $item['fob_unit'] * $rate, 4), 'cost_in_dollars' => 0];
        }

        $allocated = array_sum(array_map(function ($row) {
            return $row['allocated_cost'];
        }, $calculation['rows']));

        return [
            'rows'           => $rows,
            'totals'         => [
                'fob_pesos'      => round($fob_total, 2),
                'allocated_cost' => round($allocated, 2),
                'total_cost'     => round($fob_total + $allocated, 2),
            ],
            'credits'        => $calculation['credits'],
            'price_warnings' => self::price_warnings($owner_id, $dispatch, $warning_rows),
        ];
    }

    /**
     * Arma el calculo del reparto de un despacho con sus renglones (con nombre y peso) y gastos.
     *
     * @param int $owner_id
     * @param \App\Models\ImportDispatch $dispatch
     * @return array  ['rows', 'credits', 'cost_to_allocate', 'items'].
     *
     * @throws \DomainException  422 si falta el peso para repartir por peso.
     */
    public static function calculate($owner_id, ImportDispatch $dispatch)
    {
        $items = [];

        foreach (ImportDispatchItem::where('import_dispatch_id', $dispatch->id)->where('user_id', $owner_id)->orderBy('id')->get() as $item) {

            $article = Article::where('id', $item->article_id)->where('user_id', $owner_id)->first();

            $items[] = [
                'article_id'  => (int) $item->article_id,
                'name'        => is_null($article) ? '#'.$item->article_id : $article->name,
                'amount'      => (float) $item->amount,
                'fob_unit'    => (float) $item->fob_unit,
                'unit_weight' => is_null($item->unit_weight) ? null : (float) $item->unit_weight,
            ];
        }

        $costs = ImportDispatchCost::where('import_dispatch_id', $dispatch->id)->where('user_id', $owner_id)->orderBy('id')->get()->toArray();

        $owner = User::find($owner_id);

        // Una cuenta que NO recupera IVA lleva el IVA de importacion al costo.
        $vat_is_cost = !ArticlePricesHelper::el_iva_participa_del_precio($owner);

        // La liquidacion sale de la misma base que el asiento de la compra: total de la compra x tipo de cambio.
        $order_total = DB::table('provider_orders')->where('id', $dispatch->provider_order_id)->where('user_id', $owner_id)->value('total');

        $fob_total_pesos = is_null($order_total) ? null : round((float) $order_total * ($dispatch->moneda_id == 2 ? (float) $dispatch->exchange_rate : 1.0), 2);

        $calculation = ImportDispatchAllocationCalculator::calculate(
            ['moneda_id' => $dispatch->moneda_id, 'exchange_rate' => $dispatch->exchange_rate, 'allocation_method' => $dispatch->allocation_method],
            $items,
            $costs,
            $vat_is_cost,
            $fob_total_pesos
        );

        $calculation['items'] = $items;

        return $calculation;
    }

    /**
     * Aviso de precio de compras (f1) del despacho, o null si el dueño no tiene la extension `aviso_precio_compras`.
     * No se pasa `provider_order_id`: la compra guardada mandaria sobre la cabecera (moneda en dolares) y el aviso se
     * pide en pesos.
     *
     * @param int $owner_id
     * @param \App\Models\ImportDispatch $dispatch
     * @param array $rows  [['article_id', 'cost', 'cost_in_dollars'], ...] con el FOB unitario en pesos.
     * @return array|null  Las `rows` del aviso.
     */
    protected static function price_warnings($owner_id, ImportDispatch $dispatch, array $rows)
    {
        $has_extension = DB::table('extencion_empresa_user')
            ->join('extencion_empresas', 'extencion_empresas.id', '=', 'extencion_empresa_user.extencion_empresa_id')
            ->where('extencion_empresa_user.user_id', $owner_id)
            ->where('extencion_empresas.slug', 'aviso_precio_compras')
            ->exists();

        if (!$has_extension) {
            return null;
        }

        $result = PriceWarningHelper::build(
            User::find($owner_id),
            ProviderPriceOfferHelper::can_see_cost(UserHelper::user(false)),
            [
                'provider_id'          => $dispatch->provider_id,
                'moneda_id'            => 1,
                'precios_incluyen_iva' => 0,
                'update_prices'        => 1,
                'rows'                 => $rows,
            ]
        );

        return isset($result['rows']) ? $result['rows'] : [];
    }

    // ------------------------------------------------------------------------------------------
    // Guarda de la compra generada
    // ------------------------------------------------------------------------------------------

    /**
     * Si la compra la genero un despacho, devuelve el texto del 422 (la compra se modifica desde Proveedores ->
     * Importaciones); si no, null. Pasa libre mientras el despacho borra su propia compra.
     *
     * @param int $order_id
     * @return string|null
     */
    public static function guard_message_for_order($order_id)
    {
        if (self::$compra_en_baja) {
            return null;
        }

        $dispatch_id = DB::table('provider_orders')->where('id', (int) $order_id)->value('import_dispatch_id');

        if (empty($dispatch_id)) {
            return null;
        }

        $number = DB::table('import_dispatches')->where('id', $dispatch_id)->value('number');

        return 'Esta compra es del despacho de importación N° '.$number.': se modifica desde Proveedores → Importaciones.';
    }

    // ------------------------------------------------------------------------------------------
    // Utilitarios
    // ------------------------------------------------------------------------------------------

    /**
     * Avisa al motor contable que cambio un documento (solo si el dueño tiene contabilidad).
     *
     * @param int $owner_id
     * @param string $table  Nombre de la tabla del documento.
     * @param int $id
     * @param string $reason  created | updated | deleted
     * @return void
     */
    public static function notify($owner_id, $table, $id, $reason)
    {
        if (!is_null($id) && AccountingGate::owner_enabled($owner_id)) {
            AccountingEventRecorder::record($table, $id, $owner_id, $reason);
        }
    }

    /**
     * Valida la cabecera del alta con los textos exactos de la SPA.
     *
     * @param array $data
     * @param array $items
     * @return void
     *
     * @throws \DomainException
     */
    protected static function assert_header(array $data, array $items)
    {
        if (empty($data['provider_id'])) {
            throw new \DomainException(self::MESSAGE_NO_PROVIDER);
        }

        if ((int) self::value($data, 'moneda_id', 2) !== 1 && (float) self::value($data, 'exchange_rate', 0) <= 0) {
            throw new \DomainException(self::MESSAGE_NO_RATE);
        }

        if (count($items) === 0) {
            throw new \DomainException(self::MESSAGE_NO_ITEMS);
        }
    }

    /**
     * Cada renglon necesita cantidad y FOB mayores a cero (un renglon vacio genera una compra y un costo en cero).
     *
     * @param int $owner_id
     * @param array $items  Renglones ya limpios.
     * @return void
     *
     * @throws \DomainException  422 con el nombre del articulo.
     */
    protected static function assert_items_have_amount_and_fob($owner_id, array $items)
    {
        foreach ($items as $item) {

            if ($item['amount'] <= 0 || $item['fob_unit'] <= 0) {

                $name = Article::where('id', $item['article_id'])->where('user_id', $owner_id)->value('name');

                throw new \DomainException($name.': la cantidad y el FOB tienen que ser mayores a cero.');
            }
        }
    }

    /**
     * Cada gasto en dolares necesita un tipo de cambio: el propio o, en un despacho en dolares, el del despacho.
     *
     * @param array $dispatch  ['moneda_id', 'exchange_rate'].
     * @param array $costs  Gastos ya limpios.
     * @return void
     *
     * @throws \DomainException  422 "Indicá el tipo de cambio del gasto en dólares «<tipo>»."
     */
    protected static function assert_costs_have_rate(array $dispatch, array $costs)
    {
        foreach ($costs as $cost) {
            ImportDispatchAllocationCalculator::cost_rate($dispatch, $cost);
        }
    }

    /**
     * Verifica que el proveedor, el deposito, los articulos de los renglones y el proveedor de los gastos sean del
     * dueño: si no, 404 sin escribir nada.
     *
     * @param int $owner_id
     * @param array $data  provider_id y address_id.
     * @param array $items
     * @param array $costs
     * @return void
     *
     * @throws \DomainException  404.
     */
    protected static function assert_own_references($owner_id, array $data, array $items, array $costs)
    {
        if (!empty($data['provider_id']) && is_null(ChequeHelper::id_del_dueno(Provider::class, $data['provider_id'], $owner_id))) {
            throw new \DomainException('El proveedor no existe o no es de tu cuenta.', 404);
        }

        if (!empty($data['address_id']) && is_null(ChequeHelper::id_del_dueno(Address::class, $data['address_id'], $owner_id))) {
            throw new \DomainException('El depósito no existe o no es de tu cuenta.', 404);
        }

        foreach ($items as $item) {

            if (is_null(ChequeHelper::id_del_dueno(Article::class, $item['article_id'], $owner_id))) {
                throw new \DomainException('El artículo no existe o no es de tu cuenta.', 404);
            }
        }

        foreach ($costs as $cost) {

            if (!empty($cost['provider_id']) && is_null(ChequeHelper::id_del_dueno(Provider::class, $cost['provider_id'], $owner_id))) {
                throw new \DomainException('El proveedor del gasto no existe o no es de tu cuenta.', 404);
            }
        }
    }

    /**
     * Verifica que la edicion mande EXACTAMENTE los mismos renglones (por id) con el mismo articulo, cantidad y FOB.
     *
     * @param \Illuminate\Support\Collection $current_items  Renglones guardados.
     * @param array $payload_items  Renglones del pedido.
     * @return void
     *
     * @throws \DomainException  422 con el texto de renglones fijos.
     */
    protected static function assert_same_items($current_items, array $payload_items)
    {
        if (count($payload_items) !== count($current_items)) {
            throw new \DomainException(self::MESSAGE_FIXED_ITEMS);
        }

        $by_id = [];

        foreach ($payload_items as $payload) {

            if (empty($payload['id'])) {
                throw new \DomainException(self::MESSAGE_FIXED_ITEMS);
            }

            $by_id[(int) $payload['id']] = $payload;
        }

        foreach ($current_items as $item) {

            if (!isset($by_id[(int) $item->id])) {
                throw new \DomainException(self::MESSAGE_FIXED_ITEMS);
            }

            $payload = $by_id[(int) $item->id];

            if ((int) self::value($payload, 'article_id', 0) !== (int) $item->article_id
                || abs((float) self::value($payload, 'amount', 0) - (float) $item->amount) > 0.00001
                || abs((float) self::value($payload, 'fob_unit', 0) - (float) $item->fob_unit) > 0.00001
            ) {
                throw new \DomainException(self::MESSAGE_FIXED_ITEMS);
            }
        }
    }

    /**
     * Renglones del pedido con solo las columnas que se guardan y los tipos correctos.
     *
     * @param array $items
     * @return array
     */
    protected static function clean_items(array $items)
    {
        $clean = [];

        foreach ($items as $item) {

            $clean[] = [
                'article_id'          => (int) self::value($item, 'article_id', 0),
                'amount'              => (float) self::value($item, 'amount', 0),
                'fob_unit'            => (float) self::value($item, 'fob_unit', 0),
                'unit_weight'         => (isset($item['unit_weight']) && $item['unit_weight'] !== '') ? (float) $item['unit_weight'] : null,
                'lot_code'            => (isset($item['lot_code']) && trim((string) $item['lot_code']) !== '') ? trim((string) $item['lot_code']) : null,
                'lot_expiration_date' => !empty($item['lot_expiration_date']) ? substr((string) $item['lot_expiration_date'], 0, 10) : null,
                'update_cost'         => array_key_exists('update_cost', $item) ? (int) !empty($item['update_cost']) : 1,
            ];
        }

        return $clean;
    }

    /**
     * Gastos del pedido con solo las columnas que se guardan y los tipos correctos (el `id` se conserva para la edicion).
     *
     * @param array $costs
     * @return array
     */
    protected static function clean_costs(array $costs)
    {
        $clean = [];

        foreach ($costs as $cost) {

            $type = (string) self::value($cost, 'type', 'other');

            $row = [
                'type'                  => in_array($type, self::COST_TYPES, true) ? $type : 'other',
                'description'           => self::value($cost, 'description'),
                'provider_id'           => !empty($cost['provider_id']) ? (int) $cost['provider_id'] : null,
                'moneda_id'             => ((int) self::value($cost, 'moneda_id', 1) === 2) ? 2 : 1,
                'exchange_rate'         => (isset($cost['exchange_rate']) && (float) $cost['exchange_rate'] > 0) ? (float) $cost['exchange_rate'] : null,
                'amount'                => (float) self::value($cost, 'amount', 0),
                'vat'                   => (float) self::value($cost, 'vat', 0),
                'vat_perception'        => (float) self::value($cost, 'vat_perception', 0),
                'income_tax_perception' => (float) self::value($cost, 'income_tax_perception', 0),
                'iibb_perception'       => (float) self::value($cost, 'iibb_perception', 0),
            ];

            if (!empty($cost['id'])) {
                $row['id'] = (int) $cost['id'];
            }

            $clean[] = $row;
        }

        return $clean;
    }

    /**
     * Valor de una clave del pedido, con un valor por defecto si no vino.
     *
     * @param array $data
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    protected static function value(array $data, $key, $default = null)
    {
        return array_key_exists($key, $data) && !is_null($data[$key]) ? $data[$key] : $default;
    }

    /**
     * Lista de una clave del pedido (un arreglo vacio si no vino o no es un arreglo).
     *
     * @param array $data
     * @param string $key
     * @return array
     */
    protected static function list_value(array $data, $key)
    {
        return (isset($data[$key]) && is_array($data[$key])) ? array_values($data[$key]) : [];
    }
}
