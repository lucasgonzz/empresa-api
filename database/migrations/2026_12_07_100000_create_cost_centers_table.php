<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión centros-de-costo (d1): tabla de centros de costo del dueño. Sin foreign keys y sin unique
 * compuesto (la unicidad del código por dueño se valida en CostCenterHelper). Idempotente.
 */
class CreateCostCentersTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('cost_centers')) {
            return;
        }

        Schema::create('cost_centers', function (Blueprint $table) {
            $table->id();
            // Dueño del centro.
            $table->unsignedBigInteger('user_id')->nullable();
            // Reservado para la misión de unidades de negocio (c1); sin uso todavía.
            $table->unsignedBigInteger('business_unit_id')->nullable();
            $table->string('code', 30)->default('');
            $table->string('name', 120)->default('');
            // 1 = se ofrece en imputaciones nuevas; 0 = desactivado (conserva las existentes).
            $table->tinyInteger('is_active')->default(1);
            $table->timestamps();

            $table->index(['user_id', 'code'], 'cc_user_code_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('cost_centers');
    }
}
