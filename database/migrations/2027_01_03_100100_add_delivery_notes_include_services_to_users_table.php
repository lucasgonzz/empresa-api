<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t251-m88 (ticket 251): opción por negocio «Remitir también los servicios de las ventas que se
 * entregan por remitos». Apagada por defecto (false) para todos los negocios, existentes y nuevos. Sin FK ni índice.
 */
class AddDeliveryNotesIncludeServicesToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada si falta.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('users', 'delivery_notes_include_services')) {
            Schema::table('users', function (Blueprint $table) {
                // Sólo la prende el dueño (General → Remitos y entregas).
                $table->boolean('delivery_notes_include_services')->default(false);
            });
        }
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('users', 'delivery_notes_include_services')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('delivery_notes_include_services');
            });
        }
    }
}
