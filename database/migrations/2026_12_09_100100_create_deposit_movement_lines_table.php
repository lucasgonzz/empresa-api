<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transferencias entre unidades (c2): un renglon por articulo, variante y lote de lo enviado. Ahi vive lo que esta "en
 * camino". Sin foreign keys, indices cortos. Idempotente: si la tabla ya existe no hace nada.
 */
class CreateDepositMovementLinesTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('deposit_movement_lines')) {
            return;
        }

        Schema::create('deposit_movement_lines', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            $table->integer('deposit_movement_id');
            $table->integer('article_id');
            $table->integer('article_variant_id')->nullable();
            // Lote enviado (null en un articulo sin lotes).
            $table->integer('article_lot_id')->nullable();
            $table->decimal('sent_amount', 12, 2)->default(0);
            // Null hasta que se recibe.
            $table->decimal('received_amount', 12, 2)->nullable();
            // Faltante pendiente de resolver.
            $table->decimal('missing_amount', 12, 2)->default(0);
            // Costo unitario al enviar (del lote, o del articulo).
            $table->decimal('unit_cost', 18, 4)->nullable();
            $table->timestamps();

            $table->index('deposit_movement_id', 'dml_dm_idx');
            $table->index('user_id', 'dml_user_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('deposit_movement_lines');
    }
}
