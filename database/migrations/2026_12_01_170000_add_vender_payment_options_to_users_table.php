<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Agrega dos preferencias optativas al perfil del negocio. */
class AddVenderPaymentOptionsToUsersTable extends Migration
{
    /** Los negocios existentes conservan el comportamiento anterior al migrar. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Verificar cada columna por separado permite reintentar después de una migración parcial.
            if (!Schema::hasColumn('users', 'recargos_en_precios_personalizados')) {
                $table->boolean('recargos_en_precios_personalizados')->default(false);
            }

            if (!Schema::hasColumn('users', 'cuenta_corriente_como_medio_de_pago')) {
                $table->boolean('cuenta_corriente_como_medio_de_pago')->default(false);
            }
        });
    }

    /** Retira las preferencias al revertir la migración. */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['recargos_en_precios_personalizados', 'cuenta_corriente_como_medio_de_pago']);
        });
    }
}
