<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t205-m77: opción por negocio para que la columna «Precio» de los PDF de ventas, presupuestos
 * y facturas muestre el precio unitario con el descuento del renglón. Apagada por defecto (false) para todos
 * los negocios, existentes y nuevos. Sin FK ni índice.
 */
class AddPdfUnitPriceWithLineDiscountToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada (false) para los negocios existentes y nuevos.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'pdf_unit_price_with_line_discount')) {
                $table->boolean('pdf_unit_price_with_line_discount')->default(false);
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
        if (Schema::hasColumn('users', 'pdf_unit_price_with_line_discount')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('pdf_unit_price_with_line_discount');
            });
        }
    }
}
