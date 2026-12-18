<?php

namespace App\Http\Controllers\Helpers\providerOrder;

use App\Models\CreditAccount;
use App\Models\ProviderOrderAfipTicket;
use App\Models\ProviderOrderAfipTicketIva;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reparación de las facturas de compra que el formulario reubicó sin querer en otra compra
 * (misión soporte-t243-m79, ticket 243, Ferretotal).
 *
 * El defecto: el `model_id` obsoleto del formulario (la compra de la última alta) movía una factura
 * ya vinculada a otra compra, y la compra de origen quedaba sin su factura y en $0. Este helper
 * recorre `audit_logs`, separa con certeza las facturas que se pueden devolver de las dudosas, y las
 * devuelve a su compra con respaldo en JSON, una sola transacción y recálculo de dominio de TODAS
 * las compras involucradas (`FacturaDeCompraHelper::recalcular_compra`: totales, IVA, movimiento de
 * cuenta corriente y cadena de saldos).
 *
 * Reglas de oro:
 *  - La simulación NO escribe nada (solo SELECT).
 *  - Nunca borra facturas ni alícuotas: las alícuotas cuelgan del id de la factura y viajan con ella.
 *  - Es idempotente: una factura que ya está en su compra de origen se informa como YA_EN_ORIGEN.
 *  - Es reversible: el respaldo guarda el estado de antes y `revert()` lo deshace.
 *  - Ante la duda NO repara: la factura queda AMBIGUO con su motivo, y se confirma con el comprobante.
 *
 * El comando de consola (`RepairMovedPurchaseInvoices`) es solo la cáscara: opciones y salida.
 *
 * Código compatible con PHP 7.4 (producción).
 */
class MovedPurchaseInvoiceRepairHelper
{
    /** Clase de la factura de compra tal como la guarda `audit_logs.auditable_type`. */
    const TICKET_TYPE = 'App\Models\ProviderOrderAfipTicket';

    /** Clase de la alícuota de la factura tal como la guarda `audit_logs.auditable_type`. */
    const TICKET_IVA_TYPE = 'App\Models\ProviderOrderAfipTicketIva';

    /** Versión del formato del respaldo JSON. */
    const BACKUP_VERSION = 1;

    /** Campos de la factura cuyo cambio posterior a la reubicación hace dudoso el importe. */
    const AMOUNT_KEYS = ['total', 'total_iva', 'percepcion_iibb', 'percepcion_iva', 'code'];

    /** Cantidad de filas de auditoría que se leen por vez. */
    const CHUNK_SIZE = 500;

    /**
     * Normaliza un id de compra de auditoría: vacío o null es "sin compra".
     *
     * @param  mixed  $value
     * @return int|null
     */
    protected static function normalize_id($value)
    {
        if (is_null($value) || $value === '') {
            return null;
        }

        return (int) $value;
    }

    /**
     * Decodifica una columna JSON de `audit_logs` (`old_values` o `new_values`).
     *
     * @param  string|null  $json
     * @return array  Vacío si la columna es null o no es un JSON válido.
     */
    protected static function decode_values($json)
    {
        if (is_null($json) || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Solo los dígitos de un CUIT, para comparar sin guiones ni espacios.
     *
     * @param  string|null  $cuit
     * @return string
     */
    protected static function cuit_digits($cuit)
    {
        return preg_replace('/\D/', '', (string) $cuit);
    }

    /**
     * Huella SHA-256 de lo reparable: la que imprime la simulación y exige `--aplicar`.
     *
     * @param  array  $reparable_cases  Casos REPARABLE (cada uno con factura_id, audit_log_id, origen, destino, total).
     * @return string  64 caracteres hexadecimales.
     */
    public static function fingerprint(array $reparable_cases)
    {
        $list = [];

        foreach ($reparable_cases as $case) {
            $list[] = [
                (int) $case['factura_id'],
                (int) $case['audit_log_id'],
                self::normalize_id($case['origen']),
                self::normalize_id($case['destino']),
                (string) $case['total'],
            ];
        }

        // Orden estable por factura: la misma simulación da siempre la misma huella.
        usort($list, function ($a, $b) {
            return $a[0] <=> $b[0];
        });

        return hash('sha256', json_encode($list));
    }

    /**
     * Simulación (solo lectura) de un dueño: lee la auditoría de sus facturas y clasifica cada
     * factura que tuvo una reubicación.
     *
     * Una fila de auditoría de la factura cuenta como:
     *  - vínculo inicial: `provider_order_id` pasó de vacío a una compra (alta temporal, legítimo);
     *  - reubicación: pasó de una compra a otra distinta o a vacío (el candidato a reparar).
     *
     * @param  int          $owner_id    Dueño (users.owner_id IS NULL).
     * @param  string|null  $from        AAAA-MM-DD, primer día a revisar (audit_logs.created_at).
     * @param  string|null  $to          AAAA-MM-DD, último día, inclusive.
     * @param  array        $ticket_ids  Ids de facturas a revisar; vacío = todas.
     * @return array  Informe: rows_read, initial_links, relocations, first_wrong_movement, cases, counts.
     */
    public static function simulate($owner_id, $from = null, $to = null, array $ticket_ids = [])
    {
        // Lo que se acumula mientras se leen las filas de auditoría.
        $rows_read      = 0;
        $initial_links  = 0;
        $relocations    = 0;
        $first_wrong    = null;
        $moves_by_ticket = [];

        $query = DB::table('audit_logs')
            ->where('user_id', $owner_id)
            ->where('auditable_type', self::TICKET_TYPE)
            ->where('event', 'updated')
            ->where('new_values', 'like', '%provider_order_id%');

        if (!is_null($from) && $from !== '') {
            $query->where('created_at', '>=', $from . ' 00:00:00');
        }

        if (!is_null($to) && $to !== '') {
            $query->where('created_at', '<=', $to . ' 23:59:59');
        }

        if (count($ticket_ids) > 0) {
            $query->whereIn('auditable_id', $ticket_ids);
        }

        $query->chunkById(self::CHUNK_SIZE, function ($rows) use (&$rows_read, &$initial_links, &$relocations, &$first_wrong, &$moves_by_ticket) {

            foreach ($rows as $row) {

                $rows_read++;

                $new_values = self::decode_values($row->new_values);

                if (!array_key_exists('provider_order_id', $new_values)) {
                    continue;
                }

                $old_values = self::decode_values($row->old_values);

                $old = self::normalize_id(isset($old_values['provider_order_id']) ? $old_values['provider_order_id'] : null);
                $new = self::normalize_id($new_values['provider_order_id']);

                if (is_null($old) && !is_null($new)) {

                    $initial_links++;

                } elseif (!is_null($old) && $new !== $old) {

                    $relocations++;

                    if (is_null($first_wrong) || strcmp($row->created_at, $first_wrong) < 0) {
                        $first_wrong = $row->created_at;
                    }

                    $moves_by_ticket[(int) $row->auditable_id][] = [
                        'audit_log_id' => (int) $row->id,
                        'old'          => $old,
                        'new'          => $new,
                        'created_at'   => $row->created_at,
                        'origin'       => $row->origin,
                        'source'       => $row->source,
                    ];
                }
            }
        }, 'id');

        ksort($moves_by_ticket);

        // Clasificación de cada factura candidata.
        $cases  = [];
        $counts = [
            'REPARABLE' => 0, 'YA_EN_ORIGEN' => 0, 'FACTURA_BORRADA' => 0, 'AMBIGUO' => 0, 'motivos' => [],
        ];

        foreach ($moves_by_ticket as $ticket_id => $moves) {

            $case = self::classify_case($owner_id, $ticket_id, $moves);

            $cases[] = $case;

            if (strpos($case['estado'], 'AMBIGUO:') === 0) {

                $counts['AMBIGUO']++;

                $reason = substr($case['estado'], strlen('AMBIGUO:'));
                $counts['motivos'][$reason] = isset($counts['motivos'][$reason]) ? $counts['motivos'][$reason] + 1 : 1;

            } else {

                $counts[$case['estado']]++;
            }
        }

        $reparable = self::reparable_cases($cases);

        return [
            'owner_id'             => (int) $owner_id,
            'rows_read'            => $rows_read,
            'initial_links'        => $initial_links,
            'relocations'          => $relocations,
            'first_wrong_movement' => $first_wrong,
            'cases'                => $cases,
            'counts'               => $counts,
            'huella'               => self::fingerprint($reparable),
        ];
    }

    /**
     * Solo los casos REPARABLE de una lista de casos.
     *
     * @param  array  $cases
     * @return array
     */
    public static function reparable_cases(array $cases)
    {
        $reparable = [];

        foreach ($cases as $case) {
            if ($case['estado'] === 'REPARABLE') {
                $reparable[] = $case;
            }
        }

        return $reparable;
    }

    /**
     * Clasifica una factura que tuvo reubicaciones. Los estados se evalúan en el orden de la tabla
     * del plan (§2.5); manda el primero que aplica.
     *
     * @param  int    $owner_id   Dueño.
     * @param  int    $ticket_id  Id de la factura.
     * @param  array  $moves      Reubicaciones de la factura dentro del rango, por id de auditoría ascendente.
     * @return array  Caso con su estado y todo lo que la salida y el respaldo necesitan.
     */
    protected static function classify_case($owner_id, $ticket_id, array $moves)
    {
        // La primera reubicación del rango da el ORIGEN: de dónde salió la factura.
        $first_move = $moves[0];
        $origen     = $first_move['old'];

        // Historia completa de la factura (sin cortar por rango).
        $history = self::ticket_history($owner_id, $ticket_id);

        // Reubicaciones de toda la historia y la última fila que tocó provider_order_id.
        $history_relocations = 0;
        $destino             = $first_move['new'];

        foreach ($history as $entry) {

            if ($entry['event'] !== 'updated' || !array_key_exists('provider_order_id', $entry['new'])) {
                continue;
            }

            $old = self::normalize_id(isset($entry['old']['provider_order_id']) ? $entry['old']['provider_order_id'] : null);
            $new = self::normalize_id($entry['new']['provider_order_id']);

            if (!is_null($old) && $new !== $old) {
                $history_relocations++;
            }

            $destino = $new;
        }

        // Estado actual de la factura y de las dos compras.
        $ticket         = DB::table('provider_order_afip_tickets')->where('id', $ticket_id)->first();
        $origen_order   = DB::table('provider_orders')->where('id', $origen)->first();
        $destino_order  = is_null($destino) ? null : DB::table('provider_orders')->where('id', $destino)->first();

        $case = [
            'estado'          => '',
            'factura_id'      => (int) $ticket_id,
            'code'            => is_null($ticket) ? null : $ticket->code,
            'total'           => is_null($ticket) ? null : (is_null($ticket->total) ? null : (string) $ticket->total),
            'origen'          => $origen,
            'destino'         => $destino,
            'origen_num'      => self::order_number($origen, $origen_order),
            'destino_num'     => is_null($destino) ? '-' : self::order_number($destino, $destino_order),
            'origen_proveedor'  => self::provider_name($origen_order),
            'destino_proveedor' => self::provider_name($destino_order),
            'audit_log_id'    => $first_move['audit_log_id'],
            'fecha'           => $first_move['created_at'],
        ];

        // Estado 1 y 2: ya devuelta, o la factura ya no existe (nunca se recrea).
        if (!is_null($ticket) && self::normalize_id($ticket->provider_order_id) === $origen) {
            return self::with_state($case, 'YA_EN_ORIGEN');
        }

        if (is_null($ticket)) {
            return self::with_state($case, 'FACTURA_BORRADA');
        }

        $actual = self::normalize_id($ticket->provider_order_id);

        if ($history_relocations > 1) {
            return self::with_state($case, 'AMBIGUO:varios_movimientos');
        }

        if ($actual !== $destino) {
            return self::with_state($case, 'AMBIGUO:ya_no_esta_en_el_destino');
        }

        if (is_null($origen_order)) {
            return self::with_state($case, 'AMBIGUO:origen_inexistente');
        }

        if (!self::all_belong_to_owner($owner_id, $ticket, $origen_order, $destino_order)) {
            return self::with_state($case, 'AMBIGUO:otro_dueno');
        }

        if ($first_move['origin'] !== 'PUT api/provider-order-afip-ticket/' . $ticket_id || $first_move['source'] !== 'http') {
            return self::with_state($case, 'AMBIGUO:no_fue_el_formulario');
        }

        if (self::amount_changed_after($ticket_id, $first_move['audit_log_id'], $history)) {
            return self::with_state($case, 'AMBIGUO:importe_cambiado_despues');
        }

        if (self::origin_received_another_ticket($ticket_id, $origen, $first_move['created_at'])) {
            return self::with_state($case, 'AMBIGUO:origen_recibio_otra_factura');
        }

        // CUIT del emisor del comprobante contra el del proveedor de la compra de origen.
        $origen_cuit = is_null($origen_order) ? '' : (string) DB::table('providers')->where('id', $origen_order->provider_id)->value('cuit');
        $emisor_cuit = self::cuit_digits($ticket->emisor_cuit);
        $cuit_matches = $emisor_cuit !== '' && $emisor_cuit === self::cuit_digits($origen_cuit);

        if ($emisor_cuit !== '' && !$cuit_matches) {
            return self::with_state($case, 'AMBIGUO:proveedor_no_coincide');
        }

        if (!$cuit_matches && !self::has_recorded_link_to($history, $origen)) {
            return self::with_state($case, 'AMBIGUO:origen_sin_registro_de_alta');
        }

        if (self::missing_current_acount($origen_order) || self::missing_current_acount($destino_order)) {
            return self::with_state($case, 'AMBIGUO:sin_cuenta_corriente');
        }

        if (self::current_acount_in_other_account($origen_order) || self::current_acount_in_other_account($destino_order)) {
            return self::with_state($case, 'AMBIGUO:cuenta_corriente_en_otra_cuenta');
        }

        if (self::is_automatic_mode($origen_order) || self::is_automatic_mode($destino_order)) {
            return self::with_state($case, 'AMBIGUO:modo_automatico');
        }

        if (is_null($ticket->total)) {
            return self::with_state($case, 'AMBIGUO:sin_importe');
        }

        return self::with_state($case, 'REPARABLE');
    }

    /**
     * Devuelve el caso con su estado.
     *
     * @param  array   $case
     * @param  string  $state
     * @return array
     */
    protected static function with_state(array $case, $state)
    {
        $case['estado'] = $state;

        return $case;
    }

    /**
     * Número que ve el usuario de una compra: `num`, o el id si no tiene (o "?" si no existe).
     *
     * @param  int|null    $id
     * @param  object|null $order  Fila de provider_orders.
     * @return string
     */
    protected static function order_number($id, $order)
    {
        if (is_null($order)) {
            return '?';
        }

        return (string) (is_null($order->num) ? $order->id : $order->num);
    }

    /**
     * Nombre del proveedor de una compra, para la salida.
     *
     * @param  object|null  $order  Fila de provider_orders.
     * @return string
     */
    protected static function provider_name($order)
    {
        if (is_null($order)) {
            return '-';
        }

        $name = DB::table('providers')->where('id', $order->provider_id)->value('name');

        return is_null($name) ? '-' : (string) $name;
    }

    /**
     * Historia de auditoría de una factura, con sus valores ya decodificados, por id ascendente.
     *
     * @param  int  $owner_id
     * @param  int  $ticket_id
     * @return array  Cada entrada: id, event, old, new, created_at, origin, source.
     */
    protected static function ticket_history($owner_id, $ticket_id)
    {
        $rows = DB::table('audit_logs')
            ->where('auditable_type', self::TICKET_TYPE)
            ->where('auditable_id', $ticket_id)
            ->orderBy('id')
            ->get();

        $history = [];

        foreach ($rows as $row) {
            $history[] = [
                'id'         => (int) $row->id,
                'event'      => $row->event,
                'old'        => self::decode_values($row->old_values),
                'new'        => self::decode_values($row->new_values),
                'created_at' => $row->created_at,
                'origin'     => $row->origin,
                'source'     => $row->source,
            ];
        }

        return $history;
    }

    /**
     * ¿La factura, la compra de origen y la de destino son del dueño?
     *
     * @param  int          $owner_id
     * @param  object       $ticket         Fila de la factura.
     * @param  object       $origen_order   Fila de la compra de origen.
     * @param  object|null  $destino_order  Fila de la compra de destino (null = desvinculación).
     * @return bool
     */
    protected static function all_belong_to_owner($owner_id, $ticket, $origen_order, $destino_order)
    {
        // La factura puede no tener user_id (anteriores a la columna): ahí vale el de su compra actual.
        $ticket_owner = $ticket->user_id;

        if (is_null($ticket_owner) && !is_null($destino_order)) {
            $ticket_owner = $destino_order->user_id;
        }

        if (!is_null($ticket_owner) && (int) $ticket_owner !== (int) $owner_id) {
            return false;
        }

        if ((int) $origen_order->user_id !== (int) $owner_id) {
            return false;
        }

        if (!is_null($destino_order) && (int) $destino_order->user_id !== (int) $owner_id) {
            return false;
        }

        return true;
    }

    /**
     * ¿Hay auditoría posterior a la reubicación que cambie de VERDAD el importe de la factura o de
     * sus alícuotas actuales?
     *
     * Una fila posterior solo cuenta si el valor viejo y el nuevo difieren. El PUT real del defecto
     * deja una segunda fila de `guardar_totales()` con total y total_iva de igual valor y distinta
     * representación ("124000.00" contra 124000): eso NO es un cambio de importe (misión
     * soporte-t243-m79, ronda 2). Las alícuotas borradas o agregadas después sí cuentan; las
     * `updated` solo si algún valor cambió.
     *
     * @param  int    $ticket_id
     * @param  int    $move_audit_id  Id de la fila de auditoría de la reubicación.
     * @param  array  $history        Historia de la factura (`ticket_history`).
     * @return bool
     */
    protected static function amount_changed_after($ticket_id, $move_audit_id, array $history)
    {
        foreach ($history as $entry) {

            if ($entry['id'] <= $move_audit_id || $entry['event'] !== 'updated') {
                continue;
            }

            foreach (self::AMOUNT_KEYS as $key) {

                if (!array_key_exists($key, $entry['new']) && !array_key_exists($key, $entry['old'])) {
                    continue;
                }

                $old_value = array_key_exists($key, $entry['old']) ? $entry['old'][$key] : null;
                $new_value = array_key_exists($key, $entry['new']) ? $entry['new'][$key] : null;

                if (self::value_really_differs($key, $old_value, $new_value)) {
                    return true;
                }
            }
        }

        $iva_ids = ProviderOrderAfipTicketIva::where('provider_order_afip_ticket_id', $ticket_id)->pluck('id')->all();

        if (count($iva_ids) === 0) {
            return false;
        }

        $iva_rows = DB::table('audit_logs')
            ->where('auditable_type', self::TICKET_IVA_TYPE)
            ->whereIn('auditable_id', $iva_ids)
            ->where('id', '>', $move_audit_id)
            ->get();

        foreach ($iva_rows as $row) {

            // Alta o baja de una alícuota después de la reubicación: cambia el desglose.
            if ($row->event !== 'updated') {
                return true;
            }

            $old_values = self::decode_values($row->old_values);
            $new_values = self::decode_values($row->new_values);

            foreach (array_unique(array_merge(array_keys($old_values), array_keys($new_values))) as $key) {

                $old_value = array_key_exists($key, $old_values) ? $old_values[$key] : null;
                $new_value = array_key_exists($key, $new_values) ? $new_values[$key] : null;

                if (self::value_really_differs($key, $old_value, $new_value)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * ¿El valor viejo y el nuevo de una columna auditada son realmente distintos?
     *
     * Los importes se comparan como números redondeados a 2 decimales (la precisión de las columnas
     * `decimal(x,2)`): "124000.00" y 124000 son lo mismo. Decisión: para un importe, null y 0 se
     * consideran iguales (no hay plata de por medio; `total` nace null y pasa a 0 sin que cambie el
     * importe). `code` se compara como texto exacto, y null como vacío. Cualquier otra columna (por
     * ejemplo `iva_id` de una alícuota) se compara como texto, salvo que ambos lados sean números.
     *
     * @param  string  $key
     * @param  mixed   $old_value
     * @param  mixed   $new_value
     * @return bool
     */
    protected static function value_really_differs($key, $old_value, $new_value)
    {
        if ($key === 'code') {
            return (string) $old_value !== (string) $new_value;
        }

        $old_is_number = is_null($old_value) || $old_value === '' || is_numeric($old_value);
        $new_is_number = is_null($new_value) || $new_value === '' || is_numeric($new_value);

        if ($old_is_number && $new_is_number) {
            return round((float) $old_value, 2) !== round((float) $new_value, 2);
        }

        return (string) (is_array($old_value) ? json_encode($old_value) : $old_value) !== (string) (is_array($new_value) ? json_encode($new_value) : $new_value);
    }

    /**
     * ¿La compra de origen recibió otra factura después de la reubicación? El usuario pudo haberla
     * recargado, y devolver la original la duplicaría.
     *
     * @param  int     $ticket_id
     * @param  int     $origen
     * @param  string  $moved_at  Fecha de la reubicación.
     * @return bool
     */
    protected static function origin_received_another_ticket($ticket_id, $origen, $moved_at)
    {
        return DB::table('provider_order_afip_tickets')
            ->where('provider_order_id', $origen)
            ->where('id', '!=', $ticket_id)
            ->where('created_at', '>', $moved_at)
            ->exists();
    }

    /**
     * ¿La historia de la factura registra que alguna vez quedó en la compra de origen (alta o
     * vínculo)? Es la prueba de que el origen está acreditado.
     *
     * @param  array  $history
     * @param  int    $origen
     * @return bool
     */
    protected static function has_recorded_link_to(array $history, $origen)
    {
        foreach ($history as $entry) {

            if (array_key_exists('provider_order_id', $entry['new'])
                && self::normalize_id($entry['new']['provider_order_id']) === $origen) {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿La compra genera cuenta corriente pero no tiene su movimiento? Recalcular desde consola
     * crearía el movimiento con el usuario equivocado (no hay sesión), así que no se toca.
     *
     * @param  object|null  $order  Fila de provider_orders.
     * @return bool
     */
    protected static function missing_current_acount($order)
    {
        if (is_null($order) || (int) $order->generate_current_acount !== 1) {
            return false;
        }

        return !DB::table('current_acounts')->where('provider_order_id', $order->id)->exists();
    }

    /**
     * ¿El movimiento de cuenta corriente de la compra está en OTRA cuenta de crédito que la que le
     * toca (proveedor y moneda de la compra)? Es la condición en la que `check_cambio_moneda()`, dentro
     * del recálculo, borra el movimiento y crea uno nuevo con `UserHelper::userId()` (sin sesión es
     * `config('app.USER_ID')`, el dueño equivocado). Se replica la misma consulta de solo lectura:
     * la cuenta esperada es la de `set_credit_account()` y el movimiento tiene que estar en ella; si
     * la cuenta ni existe, el recálculo fallaría. Solo aplica a compras que generan cuenta corriente
     * (y que ya tienen movimiento: sin él manda `sin_cuenta_corriente`).
     *
     * @param  object|null  $order  Fila de provider_orders.
     * @return bool
     */
    protected static function current_acount_in_other_account($order)
    {
        if (is_null($order) || (int) $order->generate_current_acount !== 1) {
            return false;
        }

        $expected = CreditAccount::where('model_name', 'provider')
                                    ->where('model_id', $order->provider_id)
                                    ->where('moneda_id', $order->moneda_id)
                                    ->first();

        if (is_null($expected)) {
            return true;
        }

        return !DB::table('current_acounts')
                    ->where('provider_order_id', $order->id)
                    ->where('credit_account_id', $expected->id)
                    ->exists();
    }

    /**
     * ¿La compra factura en modo automático? Ese modo regenera sus facturas solo.
     *
     * @param  object|null  $order  Fila de provider_orders.
     * @return bool
     */
    protected static function is_automatic_mode($order)
    {
        return !is_null($order) && $order->modo_facturacion === ModoFacturacionHelper::AUTOMATICO;
    }

    /**
     * Una línea de texto por caso, para la salida del comando. Empieza con el estado.
     *
     * @param  array  $case
     * @return string
     */
    public static function case_line(array $case)
    {
        return $case['estado']
            . ' factura=' . $case['factura_id']
            . ' código=' . (is_null($case['code']) ? '-' : $case['code'])
            . ' importe=' . (is_null($case['total']) ? '-' : $case['total'])
            . ' origen=N°' . $case['origen_num'] . ' (' . $case['origen_proveedor'] . ')'
            . ' destino=N°' . $case['destino_num'] . ' (' . $case['destino_proveedor'] . ')'
            . ' auditoría=' . $case['audit_log_id']
            . ' fecha=' . $case['fecha'];
    }

    /**
     * Foto de una compra (total, IVA) y de su movimiento de cuenta corriente (debe, saldo).
     *
     * @param  int|null  $order_id
     * @return array  ['compra' => [...]|null, 'current_acount' => [...]|null]
     */
    public static function order_snapshot($order_id)
    {
        if (is_null($order_id)) {
            return ['compra' => null, 'current_acount' => null];
        }

        $order = DB::table('provider_orders')->where('id', $order_id)->first(['id', 'total', 'total_iva']);

        $movement = DB::table('current_acounts')->where('provider_order_id', $order_id)->orderBy('id')->first(['id', 'debe', 'saldo']);

        return [
            'compra' => is_null($order) ? null : [
                'id' => (int) $order->id, 'total' => (string) $order->total, 'total_iva' => is_null($order->total_iva) ? null : (string) $order->total_iva,
            ],
            'current_acount' => is_null($movement) ? null : [
                'id' => (int) $movement->id, 'debe' => (string) $movement->debe, 'saldo' => is_null($movement->saldo) ? null : (string) $movement->saldo,
            ],
        ];
    }

    /**
     * Arma el respaldo (estado de antes de escribir) de los casos reparables.
     *
     * @param  int     $owner_id
     * @param  string  $huella
     * @param  array   $reparable_cases
     * @return array
     */
    public static function build_backup($owner_id, $huella, array $reparable_cases)
    {
        $cases = [];

        foreach ($reparable_cases as $case) {

            $ticket = DB::table('provider_order_afip_tickets')->where('id', $case['factura_id'])->first();

            $origen_snapshot  = self::order_snapshot($case['origen']);
            $destino_snapshot = self::order_snapshot($case['destino']);

            $cases[] = [
                'factura_id'     => (int) $case['factura_id'],
                'audit_log_id'   => (int) $case['audit_log_id'],
                'origen'         => self::normalize_id($case['origen']),
                'destino'        => self::normalize_id($case['destino']),
                'factura'        => [
                    'provider_order_id' => self::normalize_id($ticket->provider_order_id),
                    'total'             => (string) $ticket->total,
                    'total_iva'         => is_null($ticket->total_iva) ? null : (string) $ticket->total_iva,
                ],
                'compras'        => ['origen' => $origen_snapshot['compra'], 'destino' => $destino_snapshot['compra']],
                'current_acounts' => ['origen' => $origen_snapshot['current_acount'], 'destino' => $destino_snapshot['current_acount']],
            ];
        }

        return [
            'version' => self::BACKUP_VERSION,
            'comando' => 'soporte:reparar-facturas-de-compra-movidas',
            'negocio' => (int) $owner_id,
            'huella'  => $huella,
            'creado'  => date('Y-m-d H:i:s'),
            'casos'   => $cases,
        ];
    }

    /**
     * Escribe el respaldo (permisos 0600) y lo vuelve a leer para comprobar que quedó completo.
     *
     * @param  string  $path    Ruta absoluta que todavía no existe.
     * @param  array   $backup
     * @return void
     *
     * @throws \RuntimeException Si no se pudo escribir o el archivo releído no coincide.
     */
    public static function write_backup($path, array $backup)
    {
        $json = json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        if ($json === false || @file_put_contents($path, $json, LOCK_EX) === false) {
            throw new RuntimeException('No se pudo escribir el respaldo en ' . $path . '. No se modificó nada.');
        }

        @chmod($path, 0600);

        $reread = json_decode((string) @file_get_contents($path), true);

        if (!is_array($reread) || !isset($reread['casos']) || count($reread['casos']) !== count($backup['casos'])) {
            throw new RuntimeException('El respaldo escrito en ' . $path . ' no se pudo verificar. No se modificó nada.');
        }
    }

    /**
     * Lee un respaldo y valida versión, negocio y que su huella corresponda a sus casos.
     *
     * @param  string    $path
     * @param  int|null  $expected_owner_id  Si no es null, el negocio del archivo tiene que ser este.
     * @return array
     *
     * @throws \RuntimeException Si el archivo no es un respaldo válido de este comando.
     */
    public static function read_backup($path, $expected_owner_id = null)
    {
        $backup = json_decode((string) @file_get_contents($path), true);

        if (!is_array($backup) || !isset($backup['version'], $backup['negocio'], $backup['huella'], $backup['casos'])
            || (int) $backup['version'] !== self::BACKUP_VERSION || !is_array($backup['casos'])) {
            throw new RuntimeException('El archivo --respaldo no es un respaldo válido de este comando. No se modificó nada.');
        }

        if (!is_null($expected_owner_id) && (int) $backup['negocio'] !== (int) $expected_owner_id) {
            throw new RuntimeException('El respaldo es de otro negocio (' . $backup['negocio'] . '). No se modificó nada.');
        }

        $as_cases = [];

        foreach ($backup['casos'] as $case) {
            $as_cases[] = [
                'factura_id'   => $case['factura_id'],
                'audit_log_id' => $case['audit_log_id'],
                'origen'       => $case['origen'],
                'destino'      => $case['destino'],
                'total'        => $case['factura']['total'],
            ];
        }

        if (!hash_equals((string) $backup['huella'], self::fingerprint($as_cases))) {
            throw new RuntimeException('La huella del respaldo no coincide con sus casos: el archivo fue modificado. No se modificó nada.');
        }

        return $backup;
    }

    /**
     * Devuelve las facturas reparables a su compra de origen, en UNA transacción: re-comprueba cada
     * factura bajo `lockForUpdate`, la reasigna con Eloquent (queda auditado con source=console) y
     * recalcula TODAS las compras involucradas con el helper de dominio.
     *
     * @param  array  $reparable_cases
     * @return array  Antes y después por compra: [id => ['antes' => snapshot, 'despues' => snapshot]].
     *
     * @throws \RuntimeException Si una factura ya no está donde la simulación la vio (rollback total).
     */
    public static function apply_cases(array $reparable_cases)
    {
        $moves = [];

        foreach ($reparable_cases as $case) {
            $moves[] = ['factura_id' => (int) $case['factura_id'], 'desde' => self::normalize_id($case['destino']), 'hasta' => self::normalize_id($case['origen'])];
        }

        return self::move_tickets($moves);
    }

    /**
     * Mueve facturas de una compra a otra con las garantías del comando (transacción, candado,
     * re-comprobación y recálculo de todas las compras involucradas).
     *
     * @param  array  $moves  Cada uno: factura_id, desde (compra donde tiene que estar hoy), hasta (compra nueva).
     * @return array  Antes y después por compra.
     *
     * @throws \RuntimeException Si alguna factura no está en `desde` (rollback total).
     */
    protected static function move_tickets(array $moves)
    {
        // Compras involucradas, sin repetir y sin vacías.
        $order_ids = [];

        foreach ($moves as $move) {
            foreach ([$move['desde'], $move['hasta']] as $order_id) {
                if (!is_null($order_id)) {
                    $order_ids[$order_id] = $order_id;
                }
            }
        }

        $before = [];

        foreach ($order_ids as $order_id) {
            $before[$order_id] = self::order_snapshot($order_id);
        }

        DB::transaction(function () use ($moves, $order_ids) {

            foreach ($moves as $move) {

                $ticket = ProviderOrderAfipTicket::lockForUpdate()->find($move['factura_id']);

                if (is_null($ticket) || self::normalize_id($ticket->provider_order_id) !== $move['desde']) {
                    throw new RuntimeException('La factura ' . $move['factura_id'] . ' ya no está donde la simulación la vio. Se deshizo todo: volvé a simular.');
                }

                $ticket->provider_order_id = $move['hasta'];
                $ticket->save();
            }

            foreach ($order_ids as $order_id) {
                FacturaDeCompraHelper::recalcular_compra($order_id);
            }
        });

        $result = [];

        foreach ($order_ids as $order_id) {
            $result[$order_id] = ['antes' => $before[$order_id], 'despues' => self::order_snapshot($order_id)];
        }

        return $result;
    }

    /**
     * Qué haría la reversión de un respaldo, caso por caso (solo lectura).
     *
     * Por caso: la factura está en el origen y la compra de destino sigue existiendo y es del dueño
     * del respaldo -> vuelve al destino ('revertir'); ya está en el destino -> 'ya_revertido'; en
     * cualquier otro lado, borrada, o con el destino borrado o ajeno -> 'no_se_toca' (con su `motivo`).
     *
     * @param  array  $backup  Respaldo ya validado.
     * @return array  Cada entrada: factura_id, accion, origen, destino, actual, motivo.
     */
    public static function revert_plan(array $backup)
    {
        $plan = [];

        foreach ($backup['casos'] as $case) {

            $ticket = DB::table('provider_order_afip_tickets')->where('id', $case['factura_id'])->first();
            $actual = is_null($ticket) ? null : self::normalize_id($ticket->provider_order_id);
            $origen = self::normalize_id($case['origen']);
            $destino = self::normalize_id($case['destino']);
            $reason = '';

            if (is_null($ticket)) {
                $action = 'no_se_toca';
                $reason = 'la factura ya no existe';
            } elseif ($actual === $origen) {

                // Devolverla al destino solo si esa compra sigue existiendo y es del dueño.
                if (!is_null($destino) && !self::order_belongs_to_owner($destino, $backup['negocio'])) {
                    $action = 'no_se_toca';
                    $reason = 'la compra de destino ' . $destino . ' ya no existe o no es del dueño del respaldo';
                } else {
                    $action = 'revertir';
                }

            } elseif ($actual === $destino) {
                $action = 'ya_revertido';
            } else {
                $action = 'no_se_toca';
                $reason = 'no está ni en el origen ni en el destino del respaldo';
            }

            $plan[] = [
                'factura_id' => (int) $case['factura_id'],
                'accion'     => $action,
                'origen'     => $origen,
                'destino'    => $destino,
                'actual'     => $actual,
                'motivo'     => $reason,
            ];
        }

        return $plan;
    }

    /**
     * ¿La compra existe y es de este dueño?
     *
     * @param  int  $order_id
     * @param  int  $owner_id
     * @return bool
     */
    protected static function order_belongs_to_owner($order_id, $owner_id)
    {
        return DB::table('provider_orders')
                    ->where('id', $order_id)
                    ->where('user_id', (int) $owner_id)
                    ->exists();
    }

    /**
     * Después de una falla al aplicar: ¿ninguna de las facturas se movió? (Cada una sigue en el destino
     * donde la simulación la vio.) Si es así la transacción se deshizo entera y el respaldo no
     * corresponde a nada aplicado.
     *
     * @param  array  $reparable_cases
     * @return bool
     */
    public static function nothing_was_applied(array $reparable_cases)
    {
        foreach ($reparable_cases as $case) {

            $current = DB::table('provider_order_afip_tickets')->where('id', $case['factura_id'])->value('provider_order_id');

            if (self::normalize_id($current) !== self::normalize_id($case['destino'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Deshace una reparación aplicada: las facturas que siguen en el origen vuelven al destino, con
     * las mismas garantías que aplicar. Si no hay nada para revertir no escribe nada.
     *
     * @param  array  $plan  Resultado de `revert_plan`.
     * @return array  Antes y después por compra (vacío si no se cambió nada).
     */
    public static function apply_revert(array $plan)
    {
        $moves = [];

        foreach ($plan as $item) {
            if ($item['accion'] === 'revertir') {
                $moves[] = ['factura_id' => $item['factura_id'], 'desde' => $item['origen'], 'hasta' => $item['destino']];
            }
        }

        if (count($moves) === 0) {
            return [];
        }

        return self::move_tickets($moves);
    }
}
