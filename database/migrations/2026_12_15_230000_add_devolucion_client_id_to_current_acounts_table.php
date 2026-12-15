<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión historial-devoluciones-cliente: columna informativa `devolucion_client_id` en `current_acounts`.
 *
 * Guarda el cliente elegido en una devolución de mercadería SIN venta y SIN cuenta corriente, para que el
 * historial de devoluciones del cliente pueda encontrarla. NO mueve saldos: el cliente contable sigue siendo
 * `client_id`. Null en todas las notas existentes (las anteriores sin ningún vínculo no son atribuibles).
 *
 * Sin foreign key y con un índice de nombre corto.
 */
class AddDevolucionClientIdToCurrentAcountsTable extends Migration
{
    /**
     * Agrega la columna y su índice si faltan.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('current_acounts') && !Schema::hasColumn('current_acounts', 'devolucion_client_id')) {
            Schema::table('current_acounts', function (Blueprint $table) {
                // Cliente informativo de una devolución sin venta ni cuenta corriente (null = sin vínculo).
                $table->unsignedBigInteger('devolucion_client_id')->nullable();

                $table->index('devolucion_client_id', 'ca_devol_client_idx');
            });
        }
    }

    /**
     * Quita el índice y la columna si existen.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasTable('current_acounts') && Schema::hasColumn('current_acounts', 'devolucion_client_id')) {
            Schema::table('current_acounts', function (Blueprint $table) {
                $table->dropIndex('ca_devol_client_idx');
                $table->dropColumn('devolucion_client_id');
            });
        }
    }
}
