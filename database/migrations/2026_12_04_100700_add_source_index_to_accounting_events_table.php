<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad (mision contabilidad-nucleo, b1, ronda 4): indice por documento en la bandeja de eventos.
 * La conciliacion, los pendientes y la purga buscan eventos por (tipo, id) de documento.
 */
class AddSourceIndexToAccountingEventsTable extends Migration
{
    /**
     * Agrega el indice si falta (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasTable('accounting_events')) {
            return;
        }

        if (count(DB::select("SHOW INDEX FROM accounting_events WHERE Key_name = 'aev_src_idx'")) > 0) {
            return;
        }

        Schema::table('accounting_events', function (Blueprint $table) {
            $table->index(['source_type', 'source_id'], 'aev_src_idx');
        });
    }

    /**
     * Quita el indice.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasTable('accounting_events') && count(DB::select("SHOW INDEX FROM accounting_events WHERE Key_name = 'aev_src_idx'")) > 0) {
            Schema::table('accounting_events', function (Blueprint $table) {
                $table->dropIndex('aev_src_idx');
            });
        }
    }
}
