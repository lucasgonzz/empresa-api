<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formulas y produccion (mision formulas-produccion-lotes, sub-bloque a2a).
 *
 * Crea `production_batch_inputs`: cada insumo que consumio una orden de produccion simple, con la
 * cantidad en la unidad de la formula, la cantidad exacta (6 decimales), la cantidad que se
 * descontó del stock (2 decimales), el costo real y el movimiento de stock que lo descontó
 * (de ahi sale la firma de lotes). Sin foreign keys, indices cortos. Idempotente.
 */
class CreateProductionBatchInputsTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('production_batch_inputs')) {
            return;
        }

        Schema::create('production_batch_inputs', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            // Orden (production_batches.id) a la que pertenece.
            $table->integer('production_batch_id')->nullable();
            $table->integer('article_id')->nullable();
            // Deposito del que salio el insumo.
            $table->integer('address_id')->nullable();
            // Lo que dice la formula, tal cual, para esta orden.
            $table->decimal('formula_amount', 18, 4)->nullable();
            $table->string('formula_unit', 10)->nullable();
            // Cantidad exacta en unidad de stock, antes de redondear.
            $table->decimal('exact_amount', 18, 6)->nullable();
            // Cantidad descontada del stock (decimal(12,2), como el stock).
            $table->decimal('amount', 12, 2)->default(0);
            // Costo real del insumo consumido.
            $table->decimal('cost', 18, 2)->nullable();
            $table->integer('stock_movement_id')->nullable();
            $table->timestamps();

            $table->index('production_batch_id', 'pbi_batch_idx');
            $table->index('stock_movement_id', 'pbi_sm_idx');
            $table->index('user_id', 'pbi_user_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('production_batch_inputs');
    }
}
