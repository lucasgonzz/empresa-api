<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historial de bajas de ventas (misión ventas-eliminadas-y-devoluciones): una fila por cada eliminación.
 *
 * Los nombres (del motivo y de quien eliminó / restauró) van como foto de ese momento: no cambian si
 * después alguien renombra un motivo o un empleado. Al restaurar la venta sus columnas de motivo se
 * limpian y este historial conserva todo. Sin foreign keys.
 */
class CreateSaleDeletionRecordsTable extends Migration
{
    /**
     * Crea la tabla si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('sale_deletion_records')) {
            return;
        }

        Schema::create('sale_deletion_records', function (Blueprint $table) {
            $table->increments('id');
            // Dueño del negocio.
            $table->unsignedInteger('user_id')->nullable();
            // Venta dada de baja (índice para abrir su historial).
            $table->unsignedInteger('sale_id')->nullable()->index('sdrec_sale_idx');
            // Motivo de la lista, si se eligió uno.
            $table->unsignedInteger('sale_deletion_reason_id')->nullable();
            // Texto ya resuelto: nombre del motivo, o el texto libre, o ambos; null si no hubo.
            $table->string('motivo', 255)->nullable();
            // Quién eliminó (id y nombre como estaba ese día).
            $table->unsignedInteger('deleted_by_user_id')->nullable();
            $table->string('deleted_by_name', 120)->nullable();
            $table->timestamp('deleted_at')->nullable();
            // Si la venta se restauró: cuándo y quién.
            $table->timestamp('restored_at')->nullable();
            $table->unsignedInteger('restored_by_user_id')->nullable();
            $table->string('restored_by_name', 120)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('sale_deletion_records');
    }
}
