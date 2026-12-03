<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad (mision contabilidad-nucleo, b1, ronda 3): huella del documento cuando su evento
 * termino con error. La conciliacion nocturna no reencola un documento cuyo ultimo evento fallo y que
 * no cambio desde entonces (misma huella), asi un documento sin cotizar no se repite cada noche.
 */
class AddSourceHashToAccountingEventsTable extends Migration
{
    /**
     * Agrega la columna si falta (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('accounting_events') && !Schema::hasColumn('accounting_events', 'source_hash')) {
            Schema::table('accounting_events', function (Blueprint $table) {
                $table->string('source_hash', 32)->nullable();
            });
        }
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('accounting_events', 'source_hash')) {
            Schema::table('accounting_events', function (Blueprint $table) {
                $table->dropColumn('source_hash');
            });
        }
    }
}
