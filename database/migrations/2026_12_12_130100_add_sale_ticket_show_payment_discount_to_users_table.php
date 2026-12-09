<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t221-m60 (ticket de soporte #221): opción por negocio para mostrar en el ticket de
 * venta una línea informativa con el descuento automático por medio de pago. Apagada por defecto.
 */
class AddSaleTicketShowPaymentDiscountToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada (false) para todos los negocios existentes y nuevos.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'sale_ticket_show_payment_discount')) {
                $table->boolean('sale_ticket_show_payment_discount')->default(false);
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
        if (Schema::hasColumn('users', 'sale_ticket_show_payment_discount')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('sale_ticket_show_payment_discount');
            });
        }
    }
}
