<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t205-m70: opción por negocio para incluir el cliente y el número de venta en el nombre
 * sugerido del PDF de comprobante interno de una venta a cuenta corriente. Apagada por defecto (false)
 * para todos los negocios, existentes y nuevos. Sin FK ni índice.
 */
class AddCurrentAcountSalePdfNameWithClientAndNumToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada (false) para los negocios existentes y nuevos.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'current_acount_sale_pdf_name_with_client_and_num')) {
                $table->boolean('current_acount_sale_pdf_name_with_client_and_num')->default(false);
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
        if (Schema::hasColumn('users', 'current_acount_sale_pdf_name_with_client_and_num')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('current_acount_sale_pdf_name_with_client_and_num');
            });
        }
    }
}
