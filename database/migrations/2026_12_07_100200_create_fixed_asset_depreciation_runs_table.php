<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bienes de uso (mision bienes-de-uso, d2): corrida de amortizacion, el documento contable (un asiento por
 * corrida). Unica por (dueño, periodo): un int y un char(7), no un unique largo de strings. Idempotente.
 */
class CreateFixedAssetDepreciationRunsTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('fixed_asset_depreciation_runs')) {
            return;
        }

        Schema::create('fixed_asset_depreciation_runs', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            // 'AAAA-MM' de la corrida.
            $table->char('period', 7);
            // Fecha del asiento (fin de mes, o cierre del ejercicio si es anual).
            $table->date('entry_date');
            // 'monthly' | 'annual', congelada al crear la corrida.
            $table->string('frequency', 10)->default('monthly');
            $table->timestamps();

            $table->unique(['user_id', 'period'], 'fadr_user_per_uq');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('fixed_asset_depreciation_runs');
    }
}
