<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t251-m88 (ticket 251): los renglones de un remito pueden ser de un servicio de la venta.
 *
 * Agrega `delivery_note_items.service_id` (nullable, sin FK): un renglón de artículo lo deja en null y uno de
 * servicio lo completa (con `article_id` en null). Los remitos existentes quedan igual.
 */
class AddServiceIdToDeliveryNoteItemsTable extends Migration
{
    /**
     * Agrega la columna y su índice corto si faltan.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('delivery_note_items', 'service_id')) {
            Schema::table('delivery_note_items', function (Blueprint $table) {
                // Servicio de la venta que se remite en este renglón (null en los renglones de artículo).
                $table->integer('service_id')->nullable();
                $table->index('service_id', 'dni_srv_idx');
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
        if (Schema::hasColumn('delivery_note_items', 'service_id')) {
            Schema::table('delivery_note_items', function (Blueprint $table) {
                $table->dropIndex('dni_srv_idx');
                $table->dropColumn('service_id');
            });
        }
    }
}
