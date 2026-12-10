<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Motivos de eliminación de ventas, por negocio (misión ventas-eliminadas-y-devoluciones).
 *
 * Cada negocio arranca con tres motivos («Se canceló la venta», «Se cargó mal», «El cliente se
 * arrepintió») y puede crear los que quiera. Se borran con soft delete: un motivo borrado de la lista
 * sigue nombrando a las ventas que ya se eliminaron con él.
 *
 * Sin foreign keys (regla del proyecto): `user_id` es el dueño del negocio, con índice normal.
 */
class CreateSaleDeletionReasonsTable extends Migration
{
    /**
     * Crea la tabla si todavía no existe (idempotente frente a bases a medio migrar).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('sale_deletion_reasons')) {
            return;
        }

        Schema::create('sale_deletion_reasons', function (Blueprint $table) {
            $table->increments('id');
            // Dueño del negocio al que pertenece el motivo.
            $table->unsignedInteger('user_id')->nullable()->index('sdr_user_idx');
            // Texto del motivo, tal cual lo ve el usuario.
            $table->string('name', 120);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('sale_deletion_reasons');
    }
}
