<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad (mision contabilidad-nucleo, b1, ronda 6): clave de fuente dentro de un mismo origen. Un
 * origen puede tener VARIOS asientos vigentes a la vez distinguidos por su clave (el ajuste por
 * diferencia de cambio de una cuenta corriente tiene uno por cada cierre en cero, clave "tipo:id" del
 * documento que la cerro). Null para todo lo demas.
 */
class AddSourceKeyToJournalEntriesTable extends Migration
{
    /**
     * Agrega la columna si falta (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('journal_entries') && !Schema::hasColumn('journal_entries', 'source_key')) {
            Schema::table('journal_entries', function (Blueprint $table) {
                $table->string('source_key', 60)->nullable();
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
        if (Schema::hasColumn('journal_entries', 'source_key')) {
            Schema::table('journal_entries', function (Blueprint $table) {
                $table->dropColumn('source_key');
            });
        }
    }
}
