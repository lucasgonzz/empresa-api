<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Escribe en la bandeja `accounting_events` (mision contabilidad-nucleo, b1): "este documento
 * cambio, hay que revisar su asiento".
 *
 * Es lo UNICO que la contabilidad hace dentro de la request del negocio: una sentencia
 * `INSERT IGNORE` por documento y por request, en la misma transaccion del documento (si la venta
 * hace rollback, el evento desaparece con ella). El `pending_key` unico ("<tipo>:<id>") colapsa los
 * eventos repetidos mientras el documento espera.
 *
 * Un problema contable NUNCA rompe la operacion: cualquier error se registra en el log y se sigue
 * (la conciliacion nocturna recupera lo que falte).
 */
class AccountingEventRecorder
{
    /**
     * Documentos ya anotados en este proceso/request: "<tipo>:<id>" => true.
     *
     * @var array
     */
    protected static $recorded = [];

    /**
     * Olvida lo anotado (al terminar la request, al procesar la bandeja o al cambiar de job).
     *
     * @return void
     */
    public static function forget_recorded()
    {
        self::$recorded = [];
    }

    /**
     * Anota el evento de un documento, una sola vez por request.
     *
     * @param string $source_type  Nombre de la tabla del documento.
     * @param int $source_id       Id del documento.
     * @param int|null $owner_id   Dueño si se conoce, null si hay que deducirlo despues.
     * @param string $reason       created | updated | deleted | restored | reconcile
     * @return void
     */
    public static function record($source_type, $source_id, $owner_id, $reason)
    {
        $key = $source_type.':'.$source_id;

        if (isset(self::$recorded[$key])) {
            return;
        }

        self::$recorded[$key] = true;

        try {
            $now = date('Y-m-d H:i:s');

            DB::table('accounting_events')->insertOrIgnore([[
                'user_id'      => is_null($owner_id) ? null : (int) $owner_id,
                'source_type'  => $source_type,
                'source_id'    => (int) $source_id,
                'reason'       => $reason,
                'pending_key'  => $key,
                'processed_at' => null,
                'attempts'     => 0,
                'error'        => null,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]]);
        } catch (\Throwable $e) {
            Log::warning('Contabilidad: no se pudo anotar el evento de '.$key.': '.$e->getMessage());
        }
    }

    /**
     * Anota varios eventos de un golpe (la conciliacion), ignorando los que ya estan pendientes.
     *
     * @param array $rows  Cada uno con user_id, source_type y source_id.
     * @return void
     */
    public static function record_many(array $rows)
    {
        if (count($rows) === 0) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $insert = [];

        foreach ($rows as $row) {
            $insert[] = [
                'user_id'      => $row['user_id'],
                'source_type'  => $row['source_type'],
                'source_id'    => (int) $row['source_id'],
                'reason'       => 'reconcile',
                'pending_key'  => $row['source_type'].':'.$row['source_id'],
                'processed_at' => null,
                'attempts'     => 0,
                'error'        => null,
                'created_at'   => $now,
                'updated_at'   => $now,
            ];
        }

        foreach (array_chunk($insert, 500) as $chunk) {
            DB::table('accounting_events')->insertOrIgnore($chunk);
        }
    }
}
