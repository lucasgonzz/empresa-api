<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transferencias entre unidades (c2): bitacora de cada diferencia de una transferencia y de su resolucion (faltante, merma,
 * devolucion, llego, sobrante). La merma es la fuente del asiento contable. Sin foreign keys, indices cortos. Idempotente.
 */
class CreateDepositMovementDifferencesTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('deposit_movement_differences')) {
            return;
        }

        Schema::create('deposit_movement_differences', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            $table->integer('deposit_movement_id');
            $table->integer('deposit_movement_line_id')->nullable();
            // faltante | merma | devolucion | llego | sobrante
            $table->string('kind', 20);
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('unit_cost', 18, 4)->nullable();
            // 1 si resuelve un faltante anterior.
            $table->tinyInteger('from_missing')->default(0);
            $table->integer('stock_movement_id')->nullable();
            $table->text('notes')->nullable();
            $table->integer('created_by_user_id')->nullable();
            $table->timestamps();

            $table->index('deposit_movement_id', 'dmd_dm_idx');
            $table->index(['user_id', 'kind'], 'dmd_user_kind_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('deposit_movement_differences');
    }
}
