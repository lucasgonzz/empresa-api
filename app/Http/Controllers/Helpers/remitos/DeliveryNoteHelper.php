<?php

namespace App\Http\Controllers\Helpers\remitos;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingEventRecorder;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Address;
use App\Models\Article;
use App\Models\ArticleLot;
use App\Models\ArticleVariant;
use App\Models\Client;
use App\Models\DeliveryNote;
use App\Models\DeliveryNoteItem;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Emision y anulacion de remitos (mision remitos-entregas, a3a).
 *
 * UNA SOLA REGLA DE STOCK: una venta con `uses_delivery_notes = 1` nace con `discount_stock = 0`, asi
 * que el stock sale con cada remito, por lo que se entrega. Cada renglon con stock genera un
 * `StockMovement` (concepto 'Remito', con el `sale_id` de la venta: asi el borrado de la venta, la
 * nota de credito, la reversa de lotes, el costo de lote y la trazabilidad lo ven sin tocarlos). Una
 * muestra es un remito sin venta (concepto 'Remito de muestra', sin `sale_id`). Anular devuelve la
 * mercaderia con el concepto 'Anulacion de remito' y, si el articulo usa lotes, a los MISMOS lotes
 * de los que salio (la firma `stock_movement_lots` del movimiento original, invertida).
 *
 * Todo corre en una transaccion con candado sobre la venta (o sobre el dueño en una muestra), asi
 * dos remitos simultaneos no se pisan, el numero correlativo no se repite y un doble clic (mismo
 * `client_token`) devuelve el remito que ya existe sin descontar dos veces. Un rechazo de negocio
 * lanza `InvalidArgumentException` con el texto que ve el usuario y no deja nada escrito.
 */
class DeliveryNoteHelper
{
    /** Concepto de stock del remito de entrega. */
    const CONCEPTO_REMITO = 'Remito';

    /** Concepto de stock del remito de muestra. */
    const CONCEPTO_MUESTRA = 'Remito de muestra';

    /** Concepto de stock de la anulacion de un remito. */
    const CONCEPTO_ANULACION = 'Anulacion de remito';

    /** Texto del 422 cuando la venta ya descontó stock al venderse. */
    const MENSAJE_VENTA_YA_DESCONTADA = 'Esta venta ya descontó stock al venderse: no se le pueden hacer remitos';

    /** Texto del 422 cuando la muestra no dice a donde va. */
    const MENSAJE_MUESTRA_SIN_DESTINO = 'Indicá el cliente o el destinatario de la muestra';

    /** Texto del 422 cuando la muestra no dice de que deposito sale. */
    const MENSAJE_MUESTRA_SIN_DEPOSITO = 'Elegí el depósito de donde sale la muestra';

    /** Texto del 422 cuando se remite un servicio y el comercio tiene la opcion apagada (soporte-t251-m88). */
    const MENSAJE_SERVICIOS_APAGADO = 'Este comercio no remite servicios: el dueño lo activa en General → Remitos y entregas.';

    /** Texto del 422 cuando una muestra lleva un servicio (soporte-t251-m88). */
    const MENSAJE_MUESTRA_CON_SERVICIOS = 'Un remito de muestra lleva sólo artículos.';

    /**
     * Cantidad para un mensaje: coma decimal y sin ceros de mas ("5", "12", "5,5").
     *
     * @param float $numero
     * @return string
     */
    public static function cantidad_corta($numero)
    {
        return rtrim(rtrim(number_format((float) $numero, 2, ',', ''), '0'), ',');
    }

    /**
     * Emite un remito (de entrega o de muestra). Un `client_token` ya usado devuelve el remito que
     * existia, sin tocar stock.
     *
     * @param array $data  Claves del payload: type, sale_id, client_id, recipient_name, address_id,
     *                     with_prices, observations, client_token e items (article_id,
     *                     article_variant_id, amount y lots opcionales).
     * @param int $owner_id  Dueño del comercio.
     * @param \App\Http\Controllers\Controller $controller  Para el numero correlativo (`num()`).
     * @return array  [\App\Models\DeliveryNote $remito, bool $creado (false = ya existia)].
     *
     * @throws \InvalidArgumentException  Con el texto que ve el usuario (nada se escribe).
     */
    public static function emitir($data, $owner_id, $controller)
    {
        $es_muestra = isset($data['type']) && $data['type'] === 'sample';

        $renglones = self::normalizar_renglones(isset($data['items']) ? $data['items'] : []);

        return DB::transaction(function () use ($data, $owner_id, $controller, $es_muestra, $renglones) {

            // Candado de la venta primero (como la edicion) y del dueño despues (lo toma `num()`).
            $venta = null;

            if (!$es_muestra) {
                $venta = self::venta_del_dueno(isset($data['sale_id']) ? $data['sale_id'] : null, $owner_id);
            }

            DB::table('users')->where('id', $owner_id)->lockForUpdate()->first();

            $token = isset($data['client_token']) ? trim((string) $data['client_token']) : '';

            if ($token !== '') {

                $existente = DeliveryNote::where('user_id', $owner_id)->where('client_token', $token)->first();

                if (!is_null($existente)) {
                    return [$existente, false];
                }
            }

            if (empty($renglones)) {
                throw new InvalidArgumentException('El remito no tiene renglones.');
            }

            // Renglones de servicio (soporte-t251-m88): sólo una entrega, y sólo si el dueño prendio la opcion.
            $renglones_servicio = self::renglones_de_servicio($renglones);

            if (!empty($renglones_servicio)) {

                if ($es_muestra) {
                    throw new InvalidArgumentException(self::MENSAJE_MUESTRA_CON_SERVICIOS);
                }

                if (!DeliveryNotePendingHelper::remite_servicios($owner_id)) {
                    throw new InvalidArgumentException(self::MENSAJE_SERVICIOS_APAGADO);
                }
            }

            // Desde aca `$renglones_articulo` son los renglones que mueven stock; los de servicio no lo tocan.
            $renglones_articulo = array_values(array_filter($renglones, function ($renglon) {
                return is_null($renglon['service_id']);
            }));

            $address_id = self::resolver_deposito($data, $owner_id, $venta, $es_muestra);

            $client_id = null;
            $recipient_name = null;

            if ($es_muestra) {
                list($client_id, $recipient_name) = self::resolver_destino_de_muestra($data, $owner_id);
            } else {
                $client_id = $venta->client_id;
                self::validar_contra_pedido($venta, $renglones_articulo);
                self::validar_servicios_contra_pedido($venta, $renglones_servicio, $owner_id);
            }

            $articulos = self::cargar_articulos($renglones_articulo, $owner_id);

            self::validar_lotes($renglones_articulo, $articulos, $address_id);

            $remito = DeliveryNote::create([
                'user_id'        => $owner_id,
                'num'            => $controller->num('delivery_notes', $owner_id),
                'type'           => $es_muestra ? 'sample' : 'delivery',
                'sale_id'        => $es_muestra ? null : $venta->id,
                'client_id'      => $client_id,
                'recipient_name' => $recipient_name,
                'address_id'     => $address_id,
                // Una muestra no lleva precios; la entrega va con precios salvo que se pida lo contrario.
                'with_prices'    => $es_muestra ? 0 : (array_key_exists('with_prices', $data) && !is_null($data['with_prices']) ? ((int) filter_var($data['with_prices'], FILTER_VALIDATE_BOOLEAN)) : 1),
                'employee_id'    => UserHelper::userId(false),
                'observations'   => isset($data['observations']) && $data['observations'] !== '' ? $data['observations'] : null,
                'client_token'   => $token === '' ? null : $token,
            ]);

            $precios = $es_muestra ? [] : self::precios_de_venta($venta->id);

            // Precio ya guardado en la venta de cada servicio (sólo si el remito lleva alguno).
            $precios_servicio = empty($renglones_servicio) ? [] : self::precios_de_servicios($venta->id);

            $motor = new StockMovementController();

            foreach ($renglones as $renglon) {

                // Renglon de servicio: queda registrado con su cantidad y el precio de la venta, sin stock,
                // sin costo y sin movimientos (el servicio no se descuenta de ningun deposito).
                if (!is_null($renglon['service_id'])) {

                    DeliveryNoteItem::create([
                        'delivery_note_id'   => $remito->id,
                        'article_id'         => null,
                        'service_id'         => $renglon['service_id'],
                        'article_variant_id' => null,
                        'amount'             => $renglon['amount'],
                        'price'              => isset($precios_servicio[$renglon['service_id']]) ? $precios_servicio[$renglon['service_id']] : null,
                        'unit_cost'          => null,
                        'stock_movement_id'  => null,
                    ]);

                    continue;
                }

                $articulo = $articulos[$renglon['article_id']];

                $movimiento = self::descontar($motor, $remito, $venta, $articulo, $renglon, $address_id);

                DeliveryNoteItem::create([
                    'delivery_note_id'   => $remito->id,
                    'article_id'         => $articulo->id,
                    'article_variant_id' => $renglon['article_variant_id'],
                    'amount'             => $renglon['amount'],
                    'price'              => $es_muestra ? null : (isset($precios[DeliveryNotePendingHelper::key($articulo->id, $renglon['article_variant_id'])]) ? $precios[DeliveryNotePendingHelper::key($articulo->id, $renglon['article_variant_id'])] : null),
                    'unit_cost'          => self::costo_unitario($articulo, $movimiento, $renglon['amount']),
                    'stock_movement_id'  => is_null($movimiento) ? null : $movimiento->id,
                ]);
            }

            self::avisar_a_contabilidad($venta, $owner_id);

            return [$remito, true];
        });
    }

    /**
     * Anula un remito: devuelve la mercaderia al deposito (y a los mismos lotes) y lo marca anulado.
     *
     * @param int $remito_id
     * @param int $owner_id  Dueño del comercio.
     * @return \App\Models\DeliveryNote  El remito anulado.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException  Si no es de este dueño.
     * @throws \InvalidArgumentException  Con el texto que ve el usuario (nada se mueve).
     */
    public static function anular($remito_id, $owner_id)
    {
        return DB::transaction(function () use ($remito_id, $owner_id) {

            $visible = DeliveryNote::where('id', $remito_id)->where('user_id', $owner_id)->firstOrFail();

            // Mismo orden de candados que al emitir: la venta primero, el remito despues.
            if (!is_null($visible->sale_id)) {
                Sale::where('id', $visible->sale_id)->lockForUpdate()->first();
            }

            $remito = DeliveryNote::where('id', $remito_id)->where('user_id', $owner_id)->lockForUpdate()->firstOrFail();

            if (!is_null($remito->annulled_at)) {
                throw new InvalidArgumentException('El remito N° '.$remito->num.' ya está anulado');
            }

            // Un remito facturado no se anula: la factura se corrige con una nota de credito.
            $factura = DeliveryNoteInvoiceHelper::factura_viva_de_remito($remito);

            if (!is_null($factura)) {
                throw new InvalidArgumentException('El remito N° '.$remito->num.' está en la factura de remitos N° '.(!is_null($factura->num) ? $factura->num : $factura->id).': para corregirla hacé una nota de crédito sobre esa factura');
            }

            $motor = new StockMovementController();

            foreach (DeliveryNoteItem::where('delivery_note_id', $remito->id)->orderBy('id')->get() as $renglon) {

                if (is_null($renglon->stock_movement_id)) {
                    continue;
                }

                $vuelta = self::devolver($motor, $remito, $renglon);

                // Sin movimiento (la NC ya repuso todo): el renglon se anula sin mover stock.
                if (!is_null($vuelta)) {
                    $renglon->annul_stock_movement_id = $vuelta->id;
                    $renglon->save();
                }
            }

            $remito->annulled_at = Carbon::now();
            $remito->annulled_by = UserHelper::userId(false);
            $remito->save();

            self::avisar_a_contabilidad(is_null($remito->sale_id) ? null : Sale::find($remito->sale_id), $owner_id);

            return $remito;
        });
    }

    /**
     * Anula los remitos vigentes de una venta que se esta borrando, SIN mover stock: el borrado de la
     * venta ya repone el neto de sus movimientos (los del remito llevan su `sale_id`), y anularlos
     * con movimientos propios devolveria la mercaderia dos veces.
     *
     * @param \App\Models\Sale $sale
     * @return void
     */
    public static function anular_por_borrado_de_venta($sale)
    {
        DeliveryNote::where('sale_id', $sale->id)
            ->whereNull('annulled_at')
            ->update([
                'annulled_at'  => Carbon::now(),
                'annulled_by'  => UserHelper::userId(false),
                'observations' => DB::raw("CONCAT(COALESCE(CONCAT(observations, ' - '), ''), 'Venta eliminada')"),
            ]);
    }

    /**
     * Listado de remitos del dueño con filtros.
     *
     * @param array $filtros  from, until (fechas), type, client_id, sale_id, per_page.
     * @param int $owner_id
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public static function listar($filtros, $owner_id)
    {
        $consulta = DeliveryNote::where('user_id', $owner_id)->with('items.article', 'items.service:id,name', 'client', 'sale:id,num', 'invoice:id,num', 'invoice.afip_tickets:id,sale_id,cae,resultado,cbte_numero');

        if (!empty($filtros['from'])) {
            $consulta->whereDate('created_at', '>=', $filtros['from']);
        }

        if (!empty($filtros['until'])) {
            $consulta->whereDate('created_at', '<=', $filtros['until']);
        }

        foreach (['type', 'client_id', 'sale_id'] as $campo) {
            if (!empty($filtros[$campo])) {
                $consulta->where($campo, $filtros[$campo]);
            }
        }

        return $consulta->orderBy('num', 'DESC')->paginate((int) (isset($filtros['per_page']) ? $filtros['per_page'] : 50));
    }

    // ------------------------------------------------------------------------------------------
    // Validaciones
    // ------------------------------------------------------------------------------------------

    /**
     * Normaliza los renglones del payload: articulo, variante, cantidad redondeada y lotes.
     *
     * @param mixed $items
     * @return array  Lista de ['article_id', 'service_id', 'article_variant_id', 'amount', 'lots'] (uno de los dos ids es null).
     *
     * @throws \InvalidArgumentException  Si un renglon no trae articulo o su cantidad no es mayor a cero.
     */
    protected static function normalizar_renglones($items)
    {
        $renglones = [];

        foreach ((array) $items as $item) {

            if (!is_array($item)) {
                throw new InvalidArgumentException('Cada renglón del remito tiene que indicar un artículo.');
            }

            // Un renglon es de articulo o de servicio (soporte-t251-m88), nunca de los dos.
            $lleva_articulo = !empty($item['article_id']);
            $lleva_servicio = !empty($item['service_id']);

            if ($lleva_articulo && $lleva_servicio) {
                throw new InvalidArgumentException('Cada renglón del remito tiene que indicar un artículo o un servicio, no los dos.');
            }

            if (!$lleva_articulo && !$lleva_servicio) {
                throw new InvalidArgumentException('Cada renglón del remito tiene que indicar un artículo.');
            }

            $cantidad = round((float) (isset($item['amount']) ? $item['amount'] : 0), 2);

            if ($cantidad <= 0) {
                throw new InvalidArgumentException('La cantidad de cada renglón tiene que ser mayor a cero.');
            }

            $lotes = [];

            if (!empty($item['lots']) && is_array($item['lots'])) {

                foreach ($item['lots'] as $lote) {

                    if (is_array($lote) && !empty($lote['article_lot_id']) && round((float) (isset($lote['amount']) ? $lote['amount'] : 0), 2) > 0) {
                        $lotes[] = ['article_lot_id' => (int) $lote['article_lot_id'], 'amount' => round((float) $lote['amount'], 2)];
                    }
                }
            }

            // Renglon de servicio: sin variante ni lotes.
            if ($lleva_servicio) {
                $renglones[] = [
                    'article_id'         => null,
                    'service_id'         => (int) $item['service_id'],
                    'article_variant_id' => null,
                    'amount'             => $cantidad,
                    'lots'               => [],
                ];

                continue;
            }

            $variante = isset($item['article_variant_id']) && (int) $item['article_variant_id'] > 0 ? (int) $item['article_variant_id'] : null;

            $renglones[] = [
                'article_id'         => (int) $item['article_id'],
                'service_id'         => null,
                'article_variant_id' => $variante,
                'amount'             => $cantidad,
                'lots'               => $lotes,
            ];
        }

        return $renglones;
    }

    /**
     * La venta que se entrega, bloqueada, del dueño y por remitos.
     *
     * @param int|null $sale_id
     * @param int $owner_id
     * @return \App\Models\Sale
     *
     * @throws \InvalidArgumentException
     */
    protected static function venta_del_dueno($sale_id, $owner_id)
    {
        $venta = empty($sale_id) ? null : Sale::where('id', $sale_id)->where('user_id', $owner_id)->lockForUpdate()->first();

        if (is_null($venta)) {
            throw new InvalidArgumentException('La venta no existe o ya fue eliminada.');
        }

        if (empty($venta->uses_delivery_notes)) {
            throw new InvalidArgumentException(self::MENSAJE_VENTA_YA_DESCONTADA);
        }

        return $venta;
    }

    /**
     * Deposito del que sale la mercaderia: el pedido, o el de la venta; una muestra tiene que elegirlo
     * si el comercio tiene depositos.
     *
     * @param array $data
     * @param int $owner_id
     * @param \App\Models\Sale|null $venta
     * @param bool $es_muestra
     * @return int|null
     *
     * @throws \InvalidArgumentException
     */
    protected static function resolver_deposito($data, $owner_id, $venta, $es_muestra)
    {
        $address_id = !empty($data['address_id']) ? (int) $data['address_id'] : null;

        if (is_null($address_id) && !$es_muestra && !empty($venta->address_id)) {
            $address_id = (int) $venta->address_id;
        }

        if (!is_null($address_id)) {

            if (!Address::sucursales_de($owner_id)->where('id', $address_id)->exists()) {
                throw new InvalidArgumentException('El depósito elegido no existe.');
            }

            return $address_id;
        }

        if ($es_muestra && Address::sucursales_de($owner_id)->exists()) {
            throw new InvalidArgumentException(self::MENSAJE_MUESTRA_SIN_DEPOSITO);
        }

        return null;
    }

    /**
     * Cliente o destinatario de una muestra.
     *
     * @param array $data
     * @param int $owner_id
     * @return array  [client_id|null, recipient_name|null]
     *
     * @throws \InvalidArgumentException  Si no hay ni cliente ni destinatario, o el cliente no es del dueño.
     */
    protected static function resolver_destino_de_muestra($data, $owner_id)
    {
        $client_id = !empty($data['client_id']) ? (int) $data['client_id'] : null;
        $recipient_name = isset($data['recipient_name']) ? trim((string) $data['recipient_name']) : '';

        if (!is_null($client_id) && !Client::where('id', $client_id)->where('user_id', $owner_id)->exists()) {
            throw new InvalidArgumentException('El cliente elegido no existe.');
        }

        if (is_null($client_id) && $recipient_name === '') {
            throw new InvalidArgumentException(self::MENSAJE_MUESTRA_SIN_DESTINO);
        }

        return [$client_id, $recipient_name === '' ? null : mb_substr($recipient_name, 0, 120)];
    }

    /**
     * Cada articulo tiene que estar en la venta y no pasarse de lo que queda por remitir.
     *
     * @param \App\Models\Sale $venta
     * @param array $renglones  Renglones normalizados.
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    protected static function validar_contra_pedido($venta, $renglones)
    {
        $pendiente = [];

        foreach (DeliveryNotePendingHelper::items_de_venta($venta->id) as $fila) {
            $pendiente[DeliveryNotePendingHelper::key($fila['article_id'], $fila['article_variant_id'])] = $fila;
        }

        // Lo que pide este remito por articulo (un articulo puede venir en dos renglones).
        $pedido_ahora = [];

        foreach ($renglones as $renglon) {

            $clave = DeliveryNotePendingHelper::key($renglon['article_id'], $renglon['article_variant_id']);

            if (!isset($pendiente[$clave])) {
                throw new InvalidArgumentException('El artículo '.self::nombre_de_articulo($renglon['article_id']).' no está en la venta.');
            }

            $pedido_ahora[$clave] = (isset($pedido_ahora[$clave]) ? $pedido_ahora[$clave] : 0.0) + $renglon['amount'];

            if (round($pedido_ahora[$clave], 2) > $pendiente[$clave]['pending']) {
                throw new InvalidArgumentException(
                    'Del artículo '.self::nombre_de_articulo($renglon['article_id']).' quedan '.self::cantidad_corta($pendiente[$clave]['pending'])
                    .' por remitir y el remito lleva '.self::cantidad_corta($pedido_ahora[$clave])
                );
            }
        }
    }

    /**
     * Renglones de servicio de una lista de renglones normalizados.
     *
     * @param array $renglones  Renglones normalizados (articulo o servicio).
     * @return array  Sólo los que llevan `service_id`.
     */
    protected static function renglones_de_servicio($renglones)
    {
        return array_values(array_filter($renglones, function ($renglon) {
            return !is_null($renglon['service_id']);
        }));
    }

    /**
     * Cada servicio tiene que estar en la venta y no pasarse de lo que queda por remitir (misión
     * soporte-t251-m88). Un servicio puede venir en dos renglones: se suman.
     *
     * @param \App\Models\Sale $venta
     * @param array $renglones_servicio  Renglones normalizados de servicio.
     * @param int $owner_id  Dueño (sólo para nombrar un servicio que no es de la venta).
     * @return void
     *
     * @throws \InvalidArgumentException  Con el texto que ve el usuario.
     */
    protected static function validar_servicios_contra_pedido($venta, $renglones_servicio, $owner_id)
    {
        if (empty($renglones_servicio)) {
            return;
        }

        $pendiente = [];

        foreach (DeliveryNotePendingHelper::servicios_de_venta($venta->id) as $fila) {
            $pendiente[$fila['service_id']] = $fila;
        }

        // Lo que pide este remito por servicio.
        $pedido_ahora = [];

        foreach ($renglones_servicio as $renglon) {

            $service_id = $renglon['service_id'];

            if (!isset($pendiente[$service_id])) {

                $nombre = \App\Models\Service::where('id', $service_id)->where('user_id', $owner_id)->value('name');

                throw new InvalidArgumentException('El servicio '.(is_null($nombre) ? 'N° '.$service_id : $nombre).' no está en la venta.');
            }

            $pedido_ahora[$service_id] = (isset($pedido_ahora[$service_id]) ? $pedido_ahora[$service_id] : 0.0) + $renglon['amount'];

            if (round($pedido_ahora[$service_id], 2) > $pendiente[$service_id]['pending']) {
                throw new InvalidArgumentException(
                    'Del servicio '.$pendiente[$service_id]['service_name'].' quedan '.self::cantidad_corta($pendiente[$service_id]['pending'])
                    .' por remitir y el remito lleva '.self::cantidad_corta($pedido_ahora[$service_id])
                );
            }
        }
    }

    /**
     * Precio unitario de cada servicio de la venta (el ponderado ya guardado en ella).
     *
     * @param int $sale_id
     * @return array  service_id => precio.
     */
    protected static function precios_de_servicios($sale_id)
    {
        $precios = [];

        foreach (DeliveryNotePendingHelper::servicios_de_venta($sale_id) as $fila) {
            $precios[$fila['service_id']] = $fila['price'];
        }

        return $precios;
    }

    /**
     * Articulos de los renglones por id.
     *
     * @param array $renglones
     * @param int $owner_id  Dueño de la sesion: solo sus articulos se pueden remitir.
     * @return array  article_id => \App\Models\Article
     *
     * @throws \InvalidArgumentException  Si algun articulo no existe o es de otro comercio, o una variante no es del articulo.
     */
    protected static function cargar_articulos($renglones, $owner_id)
    {
        $ids = [];

        foreach ($renglones as $renglon) {
            $ids[$renglon['article_id']] = true;
        }

        $articulos = [];

        // Solo articulos del dueño de la sesion: uno ajeno es lo mismo que uno que no existe.
        foreach (Article::withTrashed()->where('user_id', $owner_id)->whereIn('id', array_keys($ids))->get() as $articulo) {
            $articulos[(int) $articulo->id] = $articulo;
        }

        foreach (array_keys($ids) as $article_id) {
            if (!isset($articulos[$article_id])) {
                throw new InvalidArgumentException('El artículo N° '.$article_id.' no existe.');
            }
        }

        // La variante tiene que ser del articulo del renglon.
        foreach ($renglones as $renglon) {
            if (!is_null($renglon['article_variant_id'])
                && !ArticleVariant::where('id', $renglon['article_variant_id'])->where('article_id', $renglon['article_id'])->exists()) {
                throw new InvalidArgumentException('La variante elegida no es del artículo '.$articulos[$renglon['article_id']]->name.'.');
            }
        }

        return $articulos;
    }

    /**
     * Valida los lotes elegidos por renglon: del articulo, que sumen la cantidad y con saldo
     * suficiente en el deposito. Un renglon sin lotes elegidos lo reparte el motor (FEFO).
     *
     * @param array $renglones
     * @param array $articulos  article_id => Article.
     * @param int|null $address_id
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    protected static function validar_lotes($renglones, $articulos, $address_id)
    {
        // Lo ya pedido de cada lote dentro de este mismo remito (dos renglones pueden usar el mismo).
        $pedido_por_lote = [];

        foreach ($renglones as $renglon) {

            $articulo = $articulos[$renglon['article_id']];

            if (empty($renglon['lots']) || !$articulo->usa_lotes) {
                continue;
            }

            $suma = 0.0;

            foreach ($renglon['lots'] as $pedido) {

                $lote = ArticleLot::where('id', $pedido['article_lot_id'])->first();

                // El articulo ya es del dueño (cargar_articulos): un lote de ese articulo tambien.
                if (is_null($lote) || (int) $lote->article_id !== (int) $articulo->id) {
                    throw new InvalidArgumentException('El lote elegido no es del artículo '.$articulo->name.'.');
                }

                $suma += $pedido['amount'];

                $pedido_por_lote[$lote->id] = (isset($pedido_por_lote[$lote->id]) ? $pedido_por_lote[$lote->id] : 0.0) + $pedido['amount'];
            }

            if (round($suma, 2) != round($renglon['amount'], 2)) {
                throw new InvalidArgumentException('Los lotes del renglón suman '.self::cantidad_corta($suma).' y el renglón lleva '.self::cantidad_corta($renglon['amount']));
            }
        }

        foreach ($pedido_por_lote as $lote_id => $pedido) {

            $consulta = DB::table('article_lot_address')->where('article_lot_id', $lote_id);

            if (!is_null($address_id)) {
                $consulta->where('address_id', $address_id);
            }

            $saldo = round((float) $consulta->lockForUpdate()->sum('amount'), 2);

            if ($saldo < round($pedido, 2)) {

                $codigo = ArticleLot::where('id', $lote_id)->value('code');

                throw new InvalidArgumentException('El lote '.$codigo.' tiene '.self::cantidad_corta($saldo).' en el depósito y el renglón pide '.self::cantidad_corta($pedido));
            }
        }
    }

    /**
     * Nombre de un articulo para los mensajes.
     *
     * @param int $article_id
     * @return string
     */
    protected static function nombre_de_articulo($article_id)
    {
        $nombre = Article::withTrashed()->where('id', $article_id)->value('name');

        return is_null($nombre) ? 'N° '.$article_id : $nombre;
    }

    // ------------------------------------------------------------------------------------------
    // Stock
    // ------------------------------------------------------------------------------------------

    /**
     * Descuenta del stock lo que sale en un renglon. Un articulo que no lleva stock no genera
     * movimiento.
     *
     * @param \App\Http\Controllers\Stock\StockMovementController $motor
     * @param \App\Models\DeliveryNote $remito
     * @param \App\Models\Sale|null $venta
     * @param \App\Models\Article $articulo
     * @param array $renglon
     * @param int|null $address_id
     * @return \App\Models\StockMovement|null
     *
     * @throws \InvalidArgumentException  Si el motor no pudo mover el stock.
     */
    protected static function descontar($motor, $remito, $venta, $articulo, $renglon, $address_id)
    {
        if (is_null($articulo->stock)) {
            return null;
        }

        $es_muestra = is_null($venta);

        $data = [
            'model_id'                     => $articulo->id,
            'amount'                       => -$renglon['amount'],
            'concepto_stock_movement_name' => $es_muestra ? self::CONCEPTO_MUESTRA : self::CONCEPTO_REMITO,
            'observations'                 => $es_muestra ? 'Remito de muestra N° '.$remito->num : 'Remito N° '.$remito->num.' - Venta N° '.$venta->num,
            'article_variant_id'           => $renglon['article_variant_id'],
        ];

        if (!is_null($address_id)) {
            $data['from_address_id'] = $address_id;
        }

        if (!$es_muestra) {
            $data['sale_id'] = $venta->id;
        }

        if ($articulo->usa_lotes && !empty($renglon['lots'])) {
            $data['lots'] = $renglon['lots'];
        }

        $movimiento = $motor->crear($data);

        if (is_null($movimiento)) {
            throw new InvalidArgumentException('No se pudo descontar el stock de '.$articulo->name.' del depósito elegido.');
        }

        return $movimiento;
    }

    /**
     * Devuelve al stock lo que un renglon habia sacado, a los mismos lotes.
     *
     * @param \App\Http\Controllers\Stock\StockMovementController $motor
     * @param \App\Models\DeliveryNote $remito
     * @param \App\Models\DeliveryNoteItem $renglon
     * @return \App\Models\StockMovement|null  null si no habia nada que devolver.
     *
     * @throws \InvalidArgumentException  Si el motor no pudo mover el stock.
     */
    protected static function devolver($motor, $remito, $renglon)
    {
        $articulo = Article::withTrashed()->find($renglon->article_id);

        // Lo que se devuelve nunca pasa de lo que todavia falta reponer de la venta para ese
        // articulo/variante: una nota de credito sobre la misma venta ya repuso parte (o todo).
        $a_devolver = (float) $renglon->amount;

        if (!is_null($remito->sale_id)) {
            $a_devolver = min($a_devolver, self::neto_por_reponer($remito->sale_id, $renglon->article_id, $renglon->article_variant_id));
        }

        $a_devolver = round($a_devolver, 2);

        if ($a_devolver <= 0) {
            return null;
        }

        $data = [
            'model_id'                     => $renglon->article_id,
            'amount'                       => $a_devolver,
            'concepto_stock_movement_name' => self::CONCEPTO_ANULACION,
            'observations'                 => 'Anulación del remito N° '.$remito->num,
            'article_variant_id'           => $renglon->article_variant_id,
        ];

        if (!is_null($remito->address_id)) {
            $data['to_address_id'] = $remito->address_id;
        }

        if (!is_null($remito->sale_id)) {
            $data['sale_id'] = $remito->sale_id;
        }

        // La firma del movimiento original, invertida: la mercaderia vuelve al lote del que salio.
        if (!is_null($articulo) && $articulo->usa_lotes) {

            $firma = DB::table('stock_movement_lots')
                ->where('stock_movement_id', $renglon->stock_movement_id)
                ->where('amount', '<', 0)
                ->orderBy('id')
                ->get();

            // Firma invertida, limitada a lo que de verdad se devuelve.
            $falta = $a_devolver;

            foreach ($firma as $parte) {

                $cantidad = min(abs((float) $parte->amount), $falta);

                if ($cantidad <= 0) {
                    break;
                }

                $data['lots'][] = ['article_lot_id' => (int) $parte->article_lot_id, 'amount' => round($cantidad, 2)];
                $falta = round($falta - $cantidad, 2);
            }
        }

        $movimiento = $motor->crear($data);

        if (is_null($movimiento)) {
            throw new InvalidArgumentException('No se pudo devolver el stock del artículo N° '.$renglon->article_id.' al depósito.');
        }

        return $movimiento;
    }

    /**
     * Unidades de un articulo (y variante) que la venta todavia tiene afuera del stock segun su libro:
     * lo descontado (remitos) menos lo repuesto (notas de credito, otras anulaciones). Es el tope de
     * lo que puede devolver la anulacion de un remito.
     *
     * @param int $sale_id
     * @param int $article_id
     * @param int|null $article_variant_id
     * @return float  Nunca negativo.
     */
    protected static function neto_por_reponer($sale_id, $article_id, $article_variant_id)
    {
        $consulta = DB::table('stock_movements')->where('sale_id', $sale_id)->where('article_id', $article_id);

        if (is_null($article_variant_id)) {
            $consulta->where(function ($donde) {
                $donde->whereNull('article_variant_id')->orWhere('article_variant_id', 0);
            });
        } else {
            $consulta->where('article_variant_id', $article_variant_id);
        }

        return max(0.0, -round((float) $consulta->sum('amount'), 2));
    }

    /**
     * Foto del costo unitario al emitir: si el movimiento salio de lotes con costo, ese costo para la
     * cantidad que explica la firma; el resto (y todo si no hay lotes con costo) al costo del articulo.
     *
     * @param \App\Models\Article $articulo
     * @param \App\Models\StockMovement|null $movimiento
     * @param float $cantidad
     * @return float
     */
    protected static function costo_unitario($articulo, $movimiento, $cantidad)
    {
        $costo_articulo = (float) $articulo->cost;

        if (is_null($movimiento) || !$articulo->usa_lotes || $cantidad <= 0) {
            return round($costo_articulo, 4);
        }

        $partes = DB::table('stock_movement_lots as l')
            ->join('article_lots as a', 'a.id', '=', 'l.article_lot_id')
            ->where('l.stock_movement_id', $movimiento->id)
            ->whereNotNull('a.cost')
            ->get(['l.amount', 'a.cost']);

        $cubierto = 0.0;
        $importe = 0.0;

        foreach ($partes as $parte) {
            $cubierto += abs((float) $parte->amount);
            $importe += abs((float) $parte->amount) * (float) $parte->cost;
        }

        $cubierto = min($cubierto, (float) $cantidad);

        if ($cubierto <= 0) {
            return round($costo_articulo, 4);
        }

        return round(($importe + ($cantidad - $cubierto) * $costo_articulo) / $cantidad, 4);
    }

    /**
     * Precio unitario de la venta por (articulo, variante), ponderado por cantidad.
     *
     * @param int $sale_id
     * @return array  clave de `DeliveryNotePendingHelper::key` => precio con 2 decimales.
     */
    protected static function precios_de_venta($sale_id)
    {
        $precios = [];

        foreach (DeliveryNotePendingHelper::items_de_venta($sale_id) as $fila) {
            $precios[DeliveryNotePendingHelper::key($fila['article_id'], $fila['article_variant_id'])] = $fila['price'];
        }

        return $precios;
    }

    // ------------------------------------------------------------------------------------------
    // Contabilidad
    // ------------------------------------------------------------------------------------------

    /**
     * Si el dueño usa contabilidad, anota que el asiento de la venta hay que revisarlo (el costo de
     * ventas de una venta por remitos sigue a lo remitido). Un problema contable nunca rompe el
     * remito: el registrador ya atrapa sus errores.
     *
     * @param \App\Models\Sale|null $venta
     * @param int $owner_id
     * @return void
     */
    protected static function avisar_a_contabilidad($venta, $owner_id)
    {
        if (is_null($venta) || !AccountingGate::owner_enabled($owner_id)) {
            return;
        }

        AccountingEventRecorder::record('sales', $venta->id, $owner_id, 'updated');
    }
}
