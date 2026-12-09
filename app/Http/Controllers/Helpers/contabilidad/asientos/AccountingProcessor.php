<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Procesa la bandeja `accounting_events` (mision contabilidad-nucleo, b1): por cada evento pendiente
 * sincroniza el asiento del documento con `JournalEntryService`.
 *
 * Un evento que falla suma un intento y guarda un mensaje legible; a los 5 intentos deja de
 * reintentarse y queda visible en "Pendientes de contabilizar" hasta que se corrija el dato y la
 * conciliacion lo vuelva a encolar.
 */
class AccountingProcessor
{
    /** Intentos maximos por evento. */
    const MAX_ATTEMPTS = 5;

    /**
     * Procesa eventos pendientes.
     *
     * @param int|null $owner_id  Si se indica, solo los de ese dueño (o sin dueño conocido).
     * @param int $limit          Cantidad maxima de eventos de esta pasada.
     * @return int  Eventos tomados.
     */
    public static function process_pending($owner_id = null, $limit = 500)
    {
        AccountingEventRecorder::forget_recorded();

        $query = DB::table('accounting_events')
            ->whereNull('processed_at')
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->orderBy('id')
            ->limit($limit);

        if (!is_null($owner_id)) {
            // Los eventos sin dueño se atribuyen recien al procesarlos: se miran y se saltean los de otro.
            $query->where(function ($sub) use ($owner_id) {
                $sub->where('user_id', $owner_id)->orWhereNull('user_id');
            });
        }

        $events = $query->get();
        $taken = 0;

        foreach ($events as $event) {

            if (!is_null($owner_id) && is_null($event->user_id)
                && self::owner_of($event->source_type, $event->source_id, null) !== (int) $owner_id) {
                continue;
            }

            self::process_event($event);
            $taken++;
        }

        return $taken;
    }

    /**
     * Cantidad de eventos que esperan (sin procesar y que todavia se reintentan).
     *
     * @param int|null $owner_id
     * @return int
     */
    public static function pending_count($owner_id = null)
    {
        $query = DB::table('accounting_events')->whereNull('processed_at')->where('attempts', '<', self::MAX_ATTEMPTS);

        if (!is_null($owner_id)) {
            $query->where('user_id', $owner_id);
        }

        return (int) $query->count();
    }

    /**
     * Procesa un evento.
     *
     * @param object $event
     * @return void
     */
    protected static function process_event($event)
    {
        // Libera la clave pendiente: un cambio nuevo del documento vuelve a entrar a la bandeja.
        DB::table('accounting_events')->where('id', $event->id)->update(['pending_key' => null]);

        $owner_id = null;

        try {
            $owner_id = self::owner_of($event->source_type, $event->source_id, $event->user_id);

            if (!is_null($owner_id) && AccountingGate::owner_enabled($owner_id)) {
                OpeningBalanceHelper::ensure_activated($owner_id);
                JournalEntryService::sync($owner_id, $event->source_type, $event->source_id);
            }

            $now = date('Y-m-d H:i:s');

            // Un evento procesado cierra tambien a sus repetidos pendientes.
            DB::table('accounting_events')
                ->where('source_type', $event->source_type)
                ->where('source_id', $event->source_id)
                ->whereNull('processed_at')
                ->where('id', '<=', $event->id)
                ->update(['processed_at' => $now, 'error' => null, 'pending_key' => null, 'updated_at' => $now]);

        } catch (\Throwable $e) {

            $attempts = (int) $event->attempts + 1;

            if (!($e instanceof \DomainException)) {
                Log::warning('Contabilidad: error procesando '.$event->source_type.':'.$event->source_id.': '.$e->getMessage());
            }

            $update = [
                'user_id'     => $owner_id,
                'source_hash' => self::fingerprint($event->source_type, $event->source_id, $owner_id),
                'attempts'    => $attempts,
                'error'      => mb_substr($e->getMessage(), 0, 1000),
                'updated_at' => date('Y-m-d H:i:s'),
            ];

            if ($attempts < self::MAX_ATTEMPTS) {
                $update['pending_key'] = $event->source_type.':'.$event->source_id;
            }

            try {
                DB::table('accounting_events')->where('id', $event->id)->update($update);
            } catch (\Throwable $duplicate) {
                // Ya hay otro evento pendiente del mismo documento: este queda como esta, sin la clave.
                unset($update['pending_key']);
                DB::table('accounting_events')->where('id', $event->id)->update($update);
            }
        }
    }

    /**
     * Dueño de un documento: el del evento si lo trae, si no el de la fila del documento y, si ya no
     * existe, el de su ultimo asiento.
     *
     * @param string $type
     * @param int $id
     * @param int|null $event_owner_id
     * @return int|null
     */
    public static function owner_of($type, $id, $event_owner_id = null)
    {
        if (!is_null($event_owner_id) && (int) $event_owner_id > 0) {
            return (int) $event_owner_id;
        }

        $owner_id = null;

        switch ($type) {
            case 'sales':
            case 'current_acounts':
            case 'provider_orders':
            case 'expenses':
            case 'cheques':
            case 'movimiento_entre_cajas':
            case 'delivery_notes':
            case 'import_dispatches':
            case 'import_dispatch_settlements':
                $owner_id = DB::table($type)->where('id', $id)->value('user_id');
                break;

            case 'credit_account_fx':
                $owner_id = DB::table('credit_accounts')->where('id', $id)->value('user_id');
                break;

            case 'afip_tickets':
                $ticket = DB::table('afip_tickets')->where('id', $id)->first();
                if (!is_null($ticket)) {
                    if (!empty($ticket->nota_credito_id)) {
                        $owner_id = DB::table('current_acounts')->where('id', $ticket->nota_credito_id)->value('user_id');
                    } elseif (!empty($ticket->sale_id)) {
                        $owner_id = DB::table('sales')->where('id', $ticket->sale_id)->value('user_id');
                    }
                }
                break;

            case 'provider_order_afip_tickets':
                $order_id = DB::table('provider_order_afip_tickets')->where('id', $id)->value('provider_order_id');
                $owner_id = is_null($order_id) ? null : DB::table('provider_orders')->where('id', $order_id)->value('user_id');
                break;

            case 'movimiento_cajas':
                $caja_id = DB::table('movimiento_cajas')->where('id', $id)->value('caja_id');
                $owner_id = is_null($caja_id) ? null : DB::table('cajas')->where('id', $caja_id)->value('user_id');
                break;
        }

        if (is_null($owner_id)) {
            $owner_id = DB::table('journal_entries')->where('source_type', $type)->where('source_id', $id)->orderBy('id', 'DESC')->value('user_id');
        }

        return is_null($owner_id) ? null : (int) $owner_id;
    }

    /**
     * Huella del estado de un documento (su fila, sus medios de pago y la ultima cotizacion registrada del
     * dueño). Si no cambia, volver a procesarlo daria el mismo error.
     *
     * @param string $type
     * @param int $id
     * @param int|null $owner_id
     * @return string  md5.
     */
    public static function fingerprint($type, $id, $owner_id)
    {
        $table = $type === 'credit_account_fx' ? 'credit_accounts' : $type;
        $parts = [json_encode(DB::table($table)->where('id', $id)->first())];

        $children = [
            'sales'           => [['article_sale', 'sale_id'], ['current_acount_payment_method_sale', 'sale_id'], ['current_acounts', 'sale_id']],
            'expenses'        => [['expense_current_acount_payment_method', 'expense_id']],
            'current_acounts' => [['current_acount_current_acount_payment_method', 'current_acount_id']],
            'provider_orders' => [['current_acounts', 'provider_order_id']],
            'delivery_notes'  => [['delivery_note_items', 'delivery_note_id']],
        ];

        if (isset($children[$type])) {
            foreach ($children[$type] as $child) {
                $parts[] = json_encode(DB::table($child[0])->where($child[1], $id)->orderBy('id')->get());
            }
        }

        if (!is_null($owner_id)) {
            $parts[] = (string) DB::table('dolar_cotizacion_registros')->where('user_id', $owner_id)->max('id');
        }

        return md5(implode('|', $parts));
    }

    /** Dias que se conservan los eventos ya procesados sin error. */
    const RETENTION_DAYS = 7;

    /**
     * Borra los eventos procesados sin error de hace mas de `RETENTION_DAYS` dias (la bandeja no puede
     * crecer sin limite con la conciliacion nocturna). Los que tienen error o siguen pendientes se
     * conservan.
     *
     * @param int $days
     * @return int  Filas borradas.
     */
    public static function purge_processed($days = self::RETENTION_DAYS)
    {
        $cutoff = \Carbon\Carbon::now()->subDays($days)->format('Y-m-d H:i:s');
        $deleted = 0;

        do {
            $count = DB::table('accounting_events')
                ->whereNotNull('processed_at')
                ->whereNull('error')
                ->where('processed_at', '<', $cutoff)
                ->limit(5000)
                ->delete();

            $deleted += $count;
        } while ($count >= 5000);

        // Errores repetidos de un mismo documento: queda solo el ultimo.
        $duplicates = DB::table('accounting_events as a')
            ->join('accounting_events as b', function ($join) {
                $join->on('b.source_type', '=', 'a.source_type')->on('b.source_id', '=', 'a.source_id')->on('b.id', '>', 'a.id');
            })
            ->whereNotNull('a.error')
            ->whereNull('a.processed_at')
            ->distinct()
            ->pluck('a.id')
            ->all();

        foreach (array_chunk($duplicates, 1000) as $chunk) {
            $deleted += DB::table('accounting_events')->whereIn('id', $chunk)->delete();
        }

        return $deleted;
    }
}
