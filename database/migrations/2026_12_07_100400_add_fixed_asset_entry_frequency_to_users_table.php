<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bienes de uso (mision bienes-de-uso, d2): frecuencia de los asientos de amortizacion del comercio
 * ('monthly' | 'annual'). Idempotente: si la columna ya existe no hace nada.
 */
class AddFixedAssetEntryFrequencyToUsersTable extends Migration
{
    /**
     * Agrega la columna con su default.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasColumn('users', 'fixed_asset_entry_frequency')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('fixed_asset_entry_frequency', 10)->default('monthly');
        });
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('users', 'fixed_asset_entry_frequency')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('fixed_asset_entry_frequency');
            });
        }
    }
}
