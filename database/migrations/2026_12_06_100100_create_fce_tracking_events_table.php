<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme).
 *
 * Crea `fce_tracking_events`: el historial de cada acción que el usuario registra sobre una FCE (quién, qué y de
 * qué estado a cuál). Sin foreign keys e índice de nombre corto. Idempotente.
 */
class CreateFceTrackingEventsTable extends Migration
{
    /**
     * Crea la tabla si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('fce_tracking_events')) {
            return;
        }

        Schema::create('fce_tracking_events', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            $table->integer('fce_tracking_id');
            // Acción registrada: accept, reject, reset_pending, transfer_to_agent, undo_transfer, mark_collected, ...
            $table->string('action', 30);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->string('detail', 255)->nullable();
            // Usuario (empleado o dueño) que la registró.
            $table->integer('employee_id')->nullable();
            $table->timestamps();

            $table->index('fce_tracking_id', 'fcete_trk_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('fce_tracking_events');
    }
}
