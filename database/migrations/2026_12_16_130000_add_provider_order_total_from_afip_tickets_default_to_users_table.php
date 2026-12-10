<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión total-facturas-por-defecto: preferencia por negocio para que una compra nueva arranque con
 * «Total de las facturas» activado. Apagada por defecto: nadie cambia de comportamiento al migrar.
 */
class AddProviderOrderTotalFromAfipTicketsDefaultToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada (false) para todos los negocios existentes y nuevos.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'provider_order_total_from_afip_tickets_default')) {
                $table->boolean('provider_order_total_from_afip_tickets_default')->default(false);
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
        if (Schema::hasColumn('users', 'provider_order_total_from_afip_tickets_default')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('provider_order_total_from_afip_tickets_default');
            });
        }
    }
}
