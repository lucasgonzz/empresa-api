<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\Helpers\puntos\PuntosAcumulacionHelper;
use App\Models\ArticlePurchase;
use App\Models\Client;
use App\Models\CurrentAcount;
use App\Models\DeliveryNote;
use App\Models\PaymentPlan;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * CAMBIAR O AGREGAR SÓLO EL CLIENTE de una venta ya cobrada de contado (misión
 * venta-cobrada-cambiar-cliente, 10/12/2026; caso Ferre Total, venta N° 66040).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  POR QUÉ EXISTE
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  `SaleHelper::motivo_por_el_que_no_se_puede_editar()` no deja editar una venta que ya movió una
 *  caja ("La venta ya movio una caja y no se puede modificar"): `SaleController::update` rehace
 *  renglones, métodos de pago y stock, y con la plata ya en la caja eso no es seguro. Pero agregarle
 *  el cliente que se olvidaron no toca nada de eso. Este helper es el camino ACOTADO: cambia
 *  únicamente `client_id` (y deja la venta marcada como "de contado con cliente"), sin tocar
 *  renglones, importes, métodos de pago, caja ni ARCA. La regla general NO se modificó.
 *
 *  Una sola fuente de verdad: el controller (`SaleController::update_client`) y el asistente
 *  (`PropuestaAccionDePantallaIaHelper::armar_tarjeta`) llaman a `motivo()`.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUÉ SE MANTIENE CONSISTENTE Y QUÉ SE RECHAZA
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  - `omitir_en_cuenta_corriente = 1` SIEMPRE junto con el `client_id`. 🔴 No lo "simplifiques": una
 *    venta de contado sin cliente puede tener `omitir_en_cuenta_corriente = 0`; si se le pone cliente
 *    sin marcarla, el resto del sistema pasa a leerla como venta a cuenta corriente.
 *  - `article_purchases.client_id` (historial de compras del cliente) viaja con la venta.
 *  - Los puntos ganados se reconcilian con `PuntosAcumulacionHelper::reconciliar_venta()`.
 *  - Se RECHAZA lo que guarda el cliente viejo y no se puede mudar: factura (ticket AFIP), venta
 *    consolidada, cuenta corriente, canje de puntos, plan de pago y remitos.
 *  - Presupuesto y pedido de la tienda de origen no se tocan (documentos de origen, historia).
 *
 *  Forma de cada rechazo:
 *  `['status' => 409|422, 'body' => ['message' => ..., 'cambio_de_cliente_rechazado' => true, 'motivo' => código]]`.
 */
class CambioDeClienteDeVentaCobradaHelper
{
    /**
     * Códigos de `motivo` que puede devolver el rechazo (contrato con la SPA y el asistente).
     * 422 (el cliente pedido no sirve): cliente_requerido, cliente_inexistente, cliente_ajeno, mismo_cliente.
     * 409 (la venta no se puede): facturada, factura_sin_resolver, consolidada, cerrada,
     * cuenta_corriente, sin_cobro, canje_de_puntos, plan_de_pago, remitos.
     *
     * @var array<int, string>
     */
    const MOTIVOS = [
        'facturada',
        'factura_sin_resolver',
        'consolidada',
        'cerrada',
        'cuenta_corriente',
        'sin_cobro',
        'canje_de_puntos',
        'plan_de_pago',
        'remitos',
        'cliente_requerido',
        'cliente_inexistente',
        'cliente_ajeno',
        'mismo_cliente',
    ];

    /**
     * Arma el rechazo con la forma del contrato.
     *
     * @param  int  $status  409 (la venta) o 422 (el cliente).
     * @param  string  $motivo  Uno de self::MOTIVOS.
     * @param  string  $message  Texto para leer.
     * @return array
     */
    protected static function rechazo($status, $motivo, $message)
    {
        return [
            'status' => $status,
            'body' => [
                'message' => $message,
                'cambio_de_cliente_rechazado' => true,
                'motivo' => $motivo,
            ],
        ];
    }

    /**
     * Por qué la VENTA no admite el cambio de cliente (el primero que aplica), o null si lo admite.
     *
     * @param  \App\Models\Sale  $sale
     * @return array|null  El rechazo (status + body) o null.
     */
    static function motivo_de_la_venta(Sale $sale)
    {
        // 1 y 2 — Factura: cualquier ticket AFIP congela el cliente (un ticket sin CAE puede ser una
        // respuesta de ARCA que todavía no llegó, y guarda el CUIT del cliente viejo).
        $tickets = $sale->afip_tickets()->get();

        foreach ($tickets as $ticket) {

            if (!is_null($ticket->cae) && trim((string) $ticket->cae) !== '') {

                return self::rechazo(409, 'facturada', 'La venta ya fue facturada: con comprobante AFIP emitido no se le puede cambiar el cliente.');
            }
        }

        if ($tickets->count() > 0) {

            return self::rechazo(409, 'factura_sin_resolver', 'La venta tiene un intento de factura sin resolver. Resolvelo o eliminalo desde la venta antes de cambiarle el cliente.');
        }

        // 3 — Consolidada: la contenedora, o una incluida en una contenedora todavía viva.
        $esta_incluida_en_una_consolidacion = !empty($sale->consolidacion_facturacion_id)
            && !is_null(Sale::find($sale->consolidacion_facturacion_id));

        if (!empty($sale->is_consolidacion_facturacion) || $esta_incluida_en_una_consolidacion) {

            return self::rechazo(409, 'consolidada', 'La venta forma parte de una facturación consolidada: esa factura salió con el cliente que tiene la venta, así que no se le puede cambiar el cliente.');
        }

        // 4 — Cerrada.
        if (!empty($sale->is_cerrada)) {

            return self::rechazo(409, 'cerrada', 'La venta está cerrada: no se le puede cambiar el cliente.');
        }

        // 5 — Cuenta corriente: con cliente y sin "omitir", o con cualquier movimiento ligado a la venta.
        $esta_en_cuenta_corriente = (!is_null($sale->client_id) && empty($sale->omitir_en_cuenta_corriente))
            || CurrentAcount::where('sale_id', $sale->id)->exists();

        if ($esta_en_cuenta_corriente) {

            $mensaje = 'La venta está en la cuenta corriente del cliente: para pasarla a otro cliente usá «Actualizar venta».';

            // Si tampoco se puede editar entera, no hay salida desde la pantalla.
            if (!is_null(\App\Http\Controllers\Helpers\SaleHelper::motivo_por_el_que_no_se_puede_editar($sale))) {

                $mensaje = 'La venta está en la cuenta corriente del cliente y como no se puede editar, eliminala y volvé a cargarla.';
            }

            return self::rechazo(409, 'cuenta_corriente', $mensaje);
        }

        // 6 — Sin cobro registrado: no es el caso de este camino (se cambia desde «Actualizar venta»).
        if ($sale->current_acount_payment_methods()->count() < 1) {

            return self::rechazo(409, 'sin_cobro', 'La venta no tiene un cobro registrado: el cliente se cambia desde «Actualizar venta».');
        }

        // 7 — Canje de puntos: el canje gastó lotes del cliente que tiene.
        if ((float) $sale->puntos_canjeados > 0) {

            return self::rechazo(409, 'canje_de_puntos', 'La venta usó puntos del cliente que tiene: no se le puede cambiar el cliente.');
        }

        // 8 — Plan de pago en cuotas: las cuotas guardan el cliente.
        if (PaymentPlan::where('sale_id', $sale->id)->exists()) {

            return self::rechazo(409, 'plan_de_pago', 'La venta tiene un plan de pago en cuotas a nombre del cliente que tiene: no se le puede cambiar el cliente.');
        }

        // 9 — Remitos: el papel ya salió con el cliente viejo.
        if (DeliveryNote::where('sale_id', $sale->id)->exists()) {

            return self::rechazo(409, 'remitos', 'La venta tiene remitos emitidos a nombre del cliente que tiene: no se le puede cambiar.');
        }

        return null;
    }

    /**
     * Por qué el CLIENTE pedido no sirve para esta venta, o null si sirve.
     *
     * @param  \App\Models\Sale  $sale
     * @param  mixed  $client_id  Lo que llegó en el cuerpo.
     * @return array|null
     */
    static function motivo_del_cliente(Sale $sale, $client_id)
    {
        if (!is_numeric($client_id) || (int) $client_id <= 0) {

            return self::rechazo(422, 'cliente_requerido', 'Elegí el cliente al que se le pasa la venta.');
        }

        // Client::find() no trae a los borrados.
        $cliente = Client::find((int) $client_id);

        if (is_null($cliente)) {

            return self::rechazo(422, 'cliente_inexistente', 'El cliente elegido no existe o fue eliminado. Elegí otro.');
        }

        if ((int) $cliente->user_id !== (int) $sale->user_id) {

            Log::warning('CambioDeClienteDeVentaCobradaHelper: la venta '.$sale->id.' (dueño '.$sale->user_id.') se quiso pasar al cliente '.$cliente->id.' del dueño '.$cliente->user_id.'.');

            return self::rechazo(422, 'cliente_ajeno', 'El cliente elegido no es de este comercio.');
        }

        if ((int) $sale->client_id === (int) $cliente->id) {

            return self::rechazo(422, 'mismo_cliente', 'La venta ya es de ese cliente: no hay nada que cambiar.');
        }

        return null;
    }

    /**
     * El rechazo completo: primero la venta, después el cliente. Lo usan el controller y el asistente.
     *
     * @param  \App\Models\Sale  $sale
     * @param  mixed  $client_id
     * @return array|null
     */
    static function motivo(Sale $sale, $client_id)
    {
        $de_la_venta = self::motivo_de_la_venta($sale);

        if (!is_null($de_la_venta)) {

            return $de_la_venta;
        }

        return self::motivo_del_cliente($sale, $client_id);
    }

    /**
     * Cambia el cliente de la venta. Asume que `motivo()` ya devolvió null. Sólo escribe `client_id` y
     * `omitir_en_cuenta_corriente`; el historial de compras y los puntos acompañan al cliente nuevo.
     *
     * @param  \App\Models\Sale  $sale
     * @param  \App\Models\Client  $cliente_nuevo
     * @param  \App\Http\Controllers\Controller  $instance  Para las notificaciones (sendAddModelNotification).
     * @return \App\Models\Sale
     */
    static function cambiar(Sale $sale, Client $cliente_nuevo, $instance)
    {
        // Cliente que tenía (null si la venta no tenía), para avisarle también a su pantalla.
        $cliente_anterior = $sale->client_id;

        DB::transaction(function () use ($sale, $cliente_nuevo) {

            // Eloquent (no DB::table) para que la contabilidad vea el cambio igual que en update.
            $sale->client_id = $cliente_nuevo->id;
            // 🔴 De contado con cliente: sin esto se leería como venta a cuenta corriente.
            $sale->omitir_en_cuenta_corriente = 1;
            $sale->save();

            // El historial de compras del cliente acompaña a la venta.
            ArticlePurchase::where('sale_id', $sale->id)->update(['client_id' => $cliente_nuevo->id]);

            // Los puntos ganados pasan al cliente nuevo (o nacen si no tenía).
            PuntosAcumulacionHelper::reconciliar_venta($sale);
        });

        Log::info('cambio de cliente de venta cobrada: venta '.$sale->id.' N° '.$sale->num.', cliente '.(is_null($cliente_anterior) ? 'ninguno' : $cliente_anterior).' -> '.$cliente_nuevo->id.', usuario '.$instance->userId(false));

        // Después del commit: avisar a las pantallas abiertas.
        $instance->sendAddModelNotification('Sale', $sale->id);
        $instance->sendAddModelNotification('Client', $cliente_nuevo->id);

        if (!is_null($cliente_anterior)) {

            $instance->sendAddModelNotification('Client', $cliente_anterior);
        }

        return $sale;
    }
}
