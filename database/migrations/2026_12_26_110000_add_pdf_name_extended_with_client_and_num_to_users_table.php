<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t205-m76: opción por negocio para extender el nombre sugerido del PDF (cliente + tipo +
 * número) a ventas de contado y a cuenta corriente, presupuestos y facturas. Apagada por defecto (false)
 * para todos los negocios, existentes y nuevos. Sin FK ni índice. No toca la opción previa de m70.
 */
class AddPdfNameExtendedWithClientAndNumToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada (false) para los negocios existentes y nuevos.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'pdf_name_extended_with_client_and_num')) {
                $table->boolean('pdf_name_extended_with_client_and_num')->default(false);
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
        if (Schema::hasColumn('users', 'pdf_name_extended_with_client_and_num')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('pdf_name_extended_with_client_and_num');
            });
        }
    }
}
