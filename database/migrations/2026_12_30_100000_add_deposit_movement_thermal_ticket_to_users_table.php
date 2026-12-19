<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t249-m80 (ticket de soporte #249): opción por negocio para habilitar el botón
 * «Imprimir ticket» en los movimientos de depósito guardados (ticket térmico de control para la
 * recepción, sin precios). Apagada por defecto; la prende el dueño desde Configuración.
 */
class AddDepositMovementThermalTicketToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada (false) para todos los negocios existentes y nuevos.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'deposit_movement_thermal_ticket')) {
                $table->boolean('deposit_movement_thermal_ticket')->default(false);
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
        if (Schema::hasColumn('users', 'deposit_movement_thermal_ticket')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('deposit_movement_thermal_ticket');
            });
        }
    }
}
