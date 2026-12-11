<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión lamartina-punto-fiscal-por-medio-pago: opción por negocio para elegir el punto de venta
 * fiscal según el medio de pago de la venta. Apagada por defecto (false) para todos los negocios.
 */
class AddAutoAfipInformationByPaymentMethodToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada (false) para los negocios existentes y nuevos.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'auto_afip_information_by_payment_method')) {
                $table->boolean('auto_afip_information_by_payment_method')->default(false);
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
        if (Schema::hasColumn('users', 'auto_afip_information_by_payment_method')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('auto_afip_information_by_payment_method');
            });
        }
    }
}
