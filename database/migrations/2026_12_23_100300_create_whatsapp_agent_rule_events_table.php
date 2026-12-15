<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión aprendizajes-agente-wpp: historial (quién, qué y cuándo) de cada regla aprendida por el agente.
 *
 * Append-only: no tiene `updated_at`.
 * - `action`: propuesta | agrupada | aceptada | editada | rechazada | desactivada | reactivada.
 * - `previous_text` / `new_text`: sólo en las ediciones.
 * - Sin foreign keys; índices cortos.
 */
class CreateWhatsappAgentRuleEventsTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('whatsapp_agent_rule_events')) {
            return;
        }

        Schema::create('whatsapp_agent_rule_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->nullable()->index('ware_user_idx');
            $table->unsignedBigInteger('whatsapp_agent_rule_id')->nullable()->index('ware_rule_idx');
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('action', 20);
            $table->text('previous_text')->nullable();
            $table->text('new_text')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    /**
     * Elimina la tabla si existe.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('whatsapp_agent_rule_events');
    }
}
