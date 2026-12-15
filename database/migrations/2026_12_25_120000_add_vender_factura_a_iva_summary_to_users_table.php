<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t205-m75: opción por negocio para mostrar en Vender el resumen fiscal (subtotal sin IVA,
 * IVA por alícuota y total con IVA) mientras se carga una Factura A. Apagada por defecto (false) para
 * todos los negocios, existentes y nuevos. Sin FK ni índice.
 */
class AddVenderFacturaAIvaSummaryToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada (false) para los negocios existentes y nuevos.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'vender_factura_a_iva_summary')) {
                $table->boolean('vender_factura_a_iva_summary')->default(false);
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
        if (Schema::hasColumn('users', 'vender_factura_a_iva_summary')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('vender_factura_a_iva_summary');
            });
        }
    }
}
