<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bienes de uso (mision bienes-de-uso, d2): cuota de amortizacion de un bien en un mes. Unica por (bien, periodo):
 * es la garantia real contra el doble clic y contra el comando mas el boton a la vez. Idempotente.
 */
class CreateFixedAssetDepreciationsTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('fixed_asset_depreciations')) {
            return;
        }

        Schema::create('fixed_asset_depreciations', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            $table->integer('fixed_asset_id');
            $table->integer('fixed_asset_depreciation_run_id')->nullable();
            // 'AAAA-MM' de la cuota.
            $table->char('period', 7);
            $table->decimal('amount', 18, 2)->default(0);
            $table->timestamps();

            $table->unique(['fixed_asset_id', 'period'], 'fad_asset_per_uq');
            $table->index('fixed_asset_depreciation_run_id', 'fad_run_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('fixed_asset_depreciations');
    }
}
