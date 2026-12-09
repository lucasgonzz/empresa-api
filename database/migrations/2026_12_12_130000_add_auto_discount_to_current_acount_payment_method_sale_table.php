<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t221-m60 (ticket de soporte #221): dos columnas INFORMATIVAS en el pivot de medios
 * de pago de la venta, para conservar el descuento automático que se aplicó en un pago mixto.
 *
 * Nadie las suma ni las resta: caja, cobros, rendimiento y facturación siguen leyendo `amount` y
 * `discount_amount` como siempre. Sólo las lee el ticket para imprimir la línea informativa.
 */
class AddAutoDiscountToCurrentAcountPaymentMethodSaleTable extends Migration
{
    /**
     * Agrega las dos columnas nulas por defecto (sin FK ni índices). Cada una se verifica por
     * separado para poder reintentar después de una migración parcial.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('current_acount_payment_method_sale', function (Blueprint $table) {
            // Importe del descuento automático del medio, tal como lo calculó la venta.
            if (!Schema::hasColumn('current_acount_payment_method_sale', 'auto_discount_amount')) {
                $table->decimal('auto_discount_amount', 20, 2)->nullable()->default(null);
            }

            // Porcentaje de la regla vigente al momento de vender.
            if (!Schema::hasColumn('current_acount_payment_method_sale', 'auto_discount_percentage')) {
                $table->decimal('auto_discount_percentage', 20, 2)->nullable()->default(null);
            }
        });
    }

    /**
     * Quita las columnas que existan.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['auto_discount_amount', 'auto_discount_percentage'] as $columna) {
            if (Schema::hasColumn('current_acount_payment_method_sale', $columna)) {
                Schema::table('current_acount_payment_method_sale', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
