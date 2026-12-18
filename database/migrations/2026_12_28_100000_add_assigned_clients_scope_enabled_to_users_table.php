<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t241-m78: opción por negocio para limitar a los empleados con el permiso
 * `client.index.only_assigned` a consultar sólo los clientes asignados a su «Perfil de Vendedor».
 * Apagada por defecto (false) para todos los negocios, existentes y nuevos. Sin FK ni índice.
 */
class AddAssignedClientsScopeEnabledToUsersTable extends Migration
{
    /**
     * Agrega la columna apagada (false) para los negocios existentes y nuevos.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'assigned_clients_scope_enabled')) {
                $table->boolean('assigned_clients_scope_enabled')->default(false);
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
        if (Schema::hasColumn('users', 'assigned_clients_scope_enabled')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('assigned_clients_scope_enabled');
            });
        }
    }
}
