<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión centros-de-costo (d1): distribución de un gasto o una compra entre centros (porcentaje O importe
 * por renglón). Sin foreign keys. Idempotente.
 */
class CreateCostCenterAllocationsTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('cost_center_allocations')) {
            return;
        }

        Schema::create('cost_center_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            // 'expense' | 'provider_order'.
            $table->string('allocatable_type', 40)->default('');
            $table->unsignedBigInteger('allocatable_id')->default(0);
            $table->unsignedBigInteger('cost_center_id')->default(0);
            // Lo que cargó el usuario: porcentaje O importe (el otro queda en null).
            $table->decimal('percentage', 8, 4)->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->timestamps();

            $table->index(['allocatable_type', 'allocatable_id'], 'cca_alloc_idx');
            $table->index('cost_center_id', 'cca_center_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('cost_center_allocations');
    }
}
