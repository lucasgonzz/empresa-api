<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columnas de «por qué y quién eliminó la venta» en `sales` (misión ventas-eliminadas-y-devoluciones).
 *
 * Las tres son nullable: una venta viva no las tiene, y las bajas anteriores a esta misión quedan en null
 * (el reporte las muestra como «Sin motivo cargado»). `deleted_at` ya existe por el soft delete.
 * Sin foreign keys. Cada columna se agrega sólo si falta, así la migración se puede reintentar.
 */
class AddDeletionColumnsToSalesTable extends Migration
{
    /**
     * Agrega las tres columnas que falten.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('sales', function (Blueprint $table) {
            // Motivo elegido de la lista del negocio.
            if (!Schema::hasColumn('sales', 'sale_deletion_reason_id')) {
                $table->unsignedInteger('sale_deletion_reason_id')->nullable();
            }
            // Motivo escrito a mano («Otro motivo»).
            if (!Schema::hasColumn('sales', 'deletion_reason_text')) {
                $table->string('deletion_reason_text', 255)->nullable();
            }
            // Usuario (dueño o empleado) que eliminó la venta.
            if (!Schema::hasColumn('sales', 'deleted_by_user_id')) {
                $table->unsignedInteger('deleted_by_user_id')->nullable();
            }
        });
    }

    /**
     * Quita las columnas que agregó esta migración.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('sales', function (Blueprint $table) {
            foreach (['sale_deletion_reason_id', 'deletion_reason_text', 'deleted_by_user_id'] as $columna) {
                if (Schema::hasColumn('sales', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
}
