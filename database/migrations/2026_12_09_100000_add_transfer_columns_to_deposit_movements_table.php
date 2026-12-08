<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transferencias entre unidades (mision transferencias-entre-unidades, c2): columnas de transferencia en
 * `deposit_movements`. Todas nulas (los movimientos de siempre no las llenan) y sin foreign keys. Idempotente: cada
 * columna y el indice se agregan solo si faltan.
 */
class AddTransferColumnsToDepositMovementsTable extends Migration
{
    /**
     * Columnas que agrega: nombre => definicion (closure que la crea sobre el Blueprint).
     *
     * @return array
     */
    protected function columnas()
    {
        return [
            // pedido | en_transito | recibido | recibido_con_diferencias | rechazado. Null = movimiento comun.
            'transfer_status'       => function (Blueprint $table) { $table->string('transfer_status', 30)->nullable(); },
            // Foto de la unidad de cada deposito al crear (para mostrar y para la contabilidad por unidad de c3).
            'from_business_unit_id' => function (Blueprint $table) { $table->integer('from_business_unit_id')->nullable(); },
            'to_business_unit_id'   => function (Blueprint $table) { $table->integer('to_business_unit_id')->nullable(); },
            // Numeros correlativos por dueño de los remitos de salida y de recepcion.
            'shipping_note_number'  => function (Blueprint $table) { $table->integer('shipping_note_number')->nullable(); },
            'receipt_note_number'   => function (Blueprint $table) { $table->integer('receipt_note_number')->nullable(); },
            'sent_at'               => function (Blueprint $table) { $table->timestamp('sent_at')->nullable(); },
            'sent_user_id'          => function (Blueprint $table) { $table->integer('sent_user_id')->nullable(); },
            'transfer_received_at'  => function (Blueprint $table) { $table->timestamp('transfer_received_at')->nullable(); },
            'received_user_id'      => function (Blueprint $table) { $table->integer('received_user_id')->nullable(); },
            'shipping_notes'        => function (Blueprint $table) { $table->text('shipping_notes')->nullable(); },
            'receipt_notes'         => function (Blueprint $table) { $table->text('receipt_notes')->nullable(); },
        ];
    }

    /**
     * Agrega las columnas y el indice que falten.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasTable('deposit_movements')) {
            return;
        }

        foreach ($this->columnas() as $nombre => $definicion) {

            if (!Schema::hasColumn('deposit_movements', $nombre)) {
                Schema::table('deposit_movements', $definicion);
            }
        }

        $indices = array_map(function ($indice) {
            return $indice->Key_name;
        }, \Illuminate\Support\Facades\DB::select('SHOW INDEX FROM deposit_movements'));

        if (!in_array('dm_user_tstat_idx', $indices, true)) {
            Schema::table('deposit_movements', function (Blueprint $table) {
                $table->index(['user_id', 'transfer_status'], 'dm_user_tstat_idx');
            });
        }
    }

    /**
     * Quita el indice y las columnas.
     *
     * @return void
     */
    public function down()
    {
        if (!Schema::hasTable('deposit_movements')) {
            return;
        }

        Schema::table('deposit_movements', function (Blueprint $table) {
            $table->dropIndex('dm_user_tstat_idx');
        });

        Schema::table('deposit_movements', function (Blueprint $table) {
            $table->dropColumn(array_keys($this->columnas()));
        });
    }
}
