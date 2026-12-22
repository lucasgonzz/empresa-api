<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión agente-empleados-horario-laboral (22/12/2026): las dos tildes del agente en la ficha del empleado.
 *
 * Son columnas y no permisos a propósito: un permiso nuevo («tildado = puede») no lo tendría ningún empleado
 * existente, y `admin_access` lo saltearía. Los defaults dejan a todos como estaban: pueden hablar, a cualquier hora.
 */
class AddAgentChatAccessToUsersTable extends Migration
{
    /**
     * Agrega las dos columnas si faltan.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('users', 'agent_chat_enabled')) {
            Schema::table('users', function (Blueprint $table) {
                // «Puede hablarle al agente personal».
                $table->boolean('agent_chat_enabled')->default(true);
            });
        }

        if (!Schema::hasColumn('users', 'agent_chat_only_business_hours')) {
            Schema::table('users', function (Blueprint $table) {
                // «Sólo dentro del horario laboral».
                $table->boolean('agent_chat_only_business_hours')->default(false);
            });
        }
    }

    /**
     * Saca las dos columnas si existen.
     *
     * @return void
     */
    public function down()
    {
        foreach (['agent_chat_enabled', 'agent_chat_only_business_hours'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
}
