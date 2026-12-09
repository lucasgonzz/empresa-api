<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

use App\Http\Controllers\Helpers\fixed_assets\FixedAssetGate;
use App\Http\Controllers\Helpers\import_dispatches\ImportDispatchGate;
use App\Http\Controllers\Helpers\unit_transfers\UnitTransferGate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Conciliacion y regeneracion de asientos (mision contabilidad-nucleo, b1).
 *
 * Reencola los documentos del dueño con fecha reciente (o modificados desde la ultima conciliacion) y
 * los asientos vigentes cuyo documento ya no existe, y despues procesa la bandeja. Recupera lo que
 * escapa a los observers (escrituras con el query builder, importaciones) y es idempotente: correrla
 * dos veces no duplica nada porque cada asiento se compara por hash.
 */
class AccountingReconciler
{
    /** Dias hacia atras que revisa por defecto. */
    const DEFAULT_DAYS = 45;

    /**
     * Concilia a un dueño.
     *
     * @param int $owner_id
     * @param string|null $since  'Y-m-d' desde donde revisar; null = ultimos 45 dias.
     * @return int  Documentos reencolados.
     */
    public static function reconcile($owner_id, $since = null)
    {
        $settings = OpeningBalanceHelper::ensure_activated($owner_id);

        $since = is_null($since) ? Carbon::now()->subDays(self::DEFAULT_DAYS)->format('Y-m-d') : $since;
        $last = empty($settings->last_reconciled_at) ? null : (string) $settings->last_reconciled_at;

        $queued = 0;

        foreach (self::sources($owner_id) as $type => $source) {

            $rows = [];

            // Tabla del documento (el ajuste de cambio se apoya en credit_accounts).
            $table = isset($source['table']) ? $source['table'] : $type;

            $query = DB::table($table)->select($table.'.id');
            $source['scope']($query, $owner_id);

            $query->where(function ($q) use ($table, $source, $since, $last) {
                $q->where($source['date'], '>=', $since)->orWhere($table.'.updated_at', '>=', $since);

                if (!is_null($last)) {
                    $q->orWhere($table.'.updated_at', '>=', $last);
                }
            });

            // Documentos cuyo ultimo evento termino con error: no se reencolan si no cambiaron.
            $failed = DB::table('accounting_events')
                ->where('source_type', $type)
                ->where('user_id', $owner_id)
                ->whereNull('processed_at')
                ->whereNotNull('error')
                ->whereNotNull('source_hash')
                ->orderBy('id')
                ->pluck('source_hash', 'source_id')
                ->all();

            foreach ($query->pluck($table.'.id') as $id) {

                if (isset($failed[$id]) && $failed[$id] === AccountingProcessor::fingerprint($type, $id, $owner_id)) {
                    continue;
                }

                $rows[] = ['user_id' => $owner_id, 'source_type' => $type, 'source_id' => $id];
            }

            // Asientos vigentes de documentos que ya no existen o salieron del universo.
            $orphans = DB::table('journal_entries')
                ->where('user_id', $owner_id)
                ->where('source_type', $type)
                ->where('status', 'active')
                ->whereNotExists(function ($sub) use ($table, $source) {
                    $sub->select(DB::raw(1))->from($table)->whereColumn($table.'.id', 'journal_entries.source_id');
                    if ($source['soft_delete']) {
                        $sub->whereNull($table.'.deleted_at');
                    }
                })
                ->pluck('source_id');

            foreach ($orphans as $id) {
                $rows[] = ['user_id' => $owner_id, 'source_type' => $type, 'source_id' => $id];
            }

            AccountingEventRecorder::record_many($rows);
            $queued += count($rows);
        }

        // Procesa la bandeja de a lotes; sigue solo mientras el lote venga lleno (un evento que falla
        // no se reintenta en la misma pasada).
        $guard = 0;

        while (AccountingProcessor::process_pending($owner_id, 500) >= 500 && $guard++ < 200) {
            // Cada pasada toma otro lote de pendientes.
        }

        // La bandeja no crece sin limite: se purgan los eventos procesados viejos.
        AccountingProcessor::purge_processed();

        DB::table('accounting_settings')->where('id', $settings->id)->update(['last_reconciled_at' => date('Y-m-d H:i:s')]);

        return $queued;
    }

    /**
     * Como encontrar los documentos de un dueño en cada tabla: su filtro, la columna de fecha y si
     * la tabla borra con SoftDeletes.
     *
     * @return array
     */
    protected static function sources($owner_id = null)
    {
        $sources = [
            'sales' => [
                'date' => 'sales.created_at', 'soft_delete' => true,
                'scope' => function ($q, $owner) {
                    $q->where('sales.user_id', $owner)->whereNull('sales.deleted_at');
                },
            ],
            'afip_tickets' => [
                'date' => 'afip_tickets.created_at', 'soft_delete' => true,
                'scope' => function ($q, $owner) {
                    $q->whereNull('afip_tickets.deleted_at')->where(function ($w) use ($owner) {
                        $w->whereIn('afip_tickets.sale_id', function ($s) use ($owner) {
                            $s->select('id')->from('sales')->where('user_id', $owner);
                        })->orWhereIn('afip_tickets.nota_credito_id', function ($s) use ($owner) {
                            $s->select('id')->from('current_acounts')->where('user_id', $owner);
                        });
                    });
                },
            ],
            'current_acounts' => [
                'date' => 'current_acounts.created_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('current_acounts.user_id', $owner);
                },
            ],
            'provider_orders' => [
                'date' => 'provider_orders.created_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('provider_orders.user_id', $owner);
                },
            ],
            'provider_order_afip_tickets' => [
                'date' => 'provider_order_afip_tickets.created_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->whereIn('provider_order_afip_tickets.provider_order_id', function ($s) use ($owner) {
                        $s->select('id')->from('provider_orders')->where('user_id', $owner);
                    });
                },
            ],
            'expenses' => [
                'date' => 'expenses.created_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('expenses.user_id', $owner);
                },
            ],
            'cheques' => [
                'date' => 'cheques.created_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('cheques.user_id', $owner)->whereNotNull('cheques.estado_manual');
                },
            ],
            'movimiento_cajas' => [
                'date' => 'movimiento_cajas.created_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->whereIn('movimiento_cajas.caja_id', function ($s) use ($owner) {
                        $s->select('id')->from('cajas')->where('user_id', $owner);
                    })
                    ->whereNull('movimiento_cajas.sale_id')
                    ->whereNull('movimiento_cajas.expense_id')
                    ->whereNotIn('movimiento_cajas.concepto_movimiento_caja_id', [1, 2, 3, 4, 5, 7, 8, 9, 10]);
                },
            ],
            // Ajuste por diferencia de cambio: una "fuente" por cuenta corriente en moneda extranjera.
            'credit_account_fx' => [
                'table' => 'credit_accounts', 'date' => 'credit_accounts.created_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('credit_accounts.user_id', $owner)->where('credit_accounts.moneda_id', '>', 1);
                },
            ],
            'movimiento_entre_cajas' => [
                'date' => 'movimiento_entre_cajas.created_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('movimiento_entre_cajas.user_id', $owner);
                },
            ],
            // Remitos de muestra (a3a): la entrega de una venta no genera asiento propio.
            'delivery_notes' => [
                'date' => 'delivery_notes.created_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('delivery_notes.user_id', $owner)->where('delivery_notes.type', 'sample');
                },
            ],
        ];

        // Bienes de uso (d2): la corrida anual no se vuelve a pedir sola cuando llega su fecha, y la baja puede
        // quedar sin asiento. Solo para quien tiene la extension (el resto no suma ni una consulta).
        if (FixedAssetGate::owner_enabled($owner_id)) {

            $sources['fixed_asset_depreciation_runs'] = [
                'date' => 'fixed_asset_depreciation_runs.entry_date', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('fixed_asset_depreciation_runs.user_id', $owner);
                },
            ];

            $sources['fixed_assets'] = [
                'date' => 'fixed_assets.disposed_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('fixed_assets.user_id', $owner)->whereNotNull('fixed_assets.disposed_at');
                },
            ];
        }

        // Importaciones (d3): el registro de los gastos y la liquidacion de cada despacho. Solo para quien tiene la
        // extension (el resto no suma ni una consulta).
        if (ImportDispatchGate::owner_enabled($owner_id)) {

            $sources['import_dispatches'] = [
                'date' => 'import_dispatches.dispatch_date', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('import_dispatches.user_id', $owner);
                },
            ];

            $sources['import_dispatch_settlements'] = [
                'date' => 'import_dispatch_settlements.settled_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('import_dispatch_settlements.user_id', $owner);
                },
            ];
        }

        // Mermas de las transferencias entre unidades (c2): el faltante, el sobrante y la devolucion no asientan. Solo para
        // quien tiene `multiempresa` (el resto no consulta ni la tabla: puede no existir todavia en su base).
        if (UnitTransferGate::owner_enabled($owner_id)) {

            $sources['deposit_movement_differences'] = [
                'date' => 'deposit_movement_differences.created_at', 'soft_delete' => false,
                'scope' => function ($q, $owner) {
                    $q->where('deposit_movement_differences.user_id', $owner)->where('deposit_movement_differences.kind', 'merma');
                },
            ];
        }

        return $sources;
    }
}
