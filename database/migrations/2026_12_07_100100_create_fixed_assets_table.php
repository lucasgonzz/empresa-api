<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bienes de uso (mision bienes-de-uso, d2): el bien con sus datos de amortizacion lineal y, si se dio de baja,
 * los datos de la baja o venta. Sin foreign keys, indices de nombre corto. Idempotente.
 */
class CreateFixedAssetsTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('fixed_assets')) {
            return;
        }

        Schema::create('fixed_assets', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            // Unidad de negocio (bloque c): hoy siempre null.
            $table->integer('business_unit_id')->nullable();
            $table->integer('fixed_asset_category_id')->nullable();
            $table->string('name', 120);
            // Patente, numero de serie, etc.
            $table->string('identification', 60)->nullable();
            // Fecha de alta: el mes completo se amortiza.
            $table->date('acquired_at');
            $table->decimal('origin_value', 18, 2)->default(0);
            $table->integer('useful_life_months')->default(60);
            $table->decimal('residual_value', 18, 2)->default(0);
            // Metodo de amortizacion: hoy solo 'linear'.
            $table->string('method', 15)->default('linear');
            // Baja o venta.
            $table->date('disposed_at')->nullable();
            $table->string('disposal_type', 10)->nullable();
            $table->decimal('disposal_price', 18, 2)->nullable();
            $table->text('disposal_notes')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('user_id', 'fa_user_idx');
            $table->index('fixed_asset_category_id', 'fa_cat_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('fixed_assets');
    }
}
