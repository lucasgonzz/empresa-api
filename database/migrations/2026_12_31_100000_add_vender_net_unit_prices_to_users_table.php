<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t251-m83: opción por negocio para cargar y ver en Vender los precios unitarios SIN IVA
 * (Factura A y presupuestos a responsables inscriptos). Apagada por defecto (false) para todos los negocios,
 * existentes y nuevos. Sin FK ni índice.
 */
class AddVenderNetUnitPricesToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada (false) para los negocios existentes y nuevos.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'vender_net_unit_prices')) {
                $table->boolean('vender_net_unit_prices')->default(false);
            }
        });
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasColumn('users', 'vender_net_unit_prices')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('vender_net_unit_prices');
            });
        }
    }
}
