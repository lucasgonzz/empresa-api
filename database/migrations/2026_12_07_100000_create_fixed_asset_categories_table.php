<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bienes de uso (mision bienes-de-uso, d2): rubros de bienes de uso de cada dueño (Rodados, Maquinarias...).
 * Sin foreign keys, indice de nombre corto y strings acotados. Idempotente: si la tabla ya existe no hace nada.
 */
class CreateFixedAssetCategoriesTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('fixed_asset_categories')) {
            return;
        }

        Schema::create('fixed_asset_categories', function (Blueprint $table) {
            $table->id();
            // Dueño del comercio.
            $table->integer('user_id')->nullable();
            // Nombre del rubro.
            $table->string('name', 80);
            // Vida util sugerida (meses) al cargar un bien del rubro.
            $table->integer('default_useful_life_months')->default(60);
            $table->timestamps();

            $table->index('user_id', 'fac_user_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('fixed_asset_categories');
    }
}
