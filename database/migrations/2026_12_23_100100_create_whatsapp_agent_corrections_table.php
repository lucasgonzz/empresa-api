<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión aprendizajes-agente-wpp: una fila por cada vez que alguien del negocio corrigió al agente de WhatsApp.
 *
 * - `user_id`: dueño del negocio (aísla por comercio, aunque corrija un empleado).
 * - `created_by_user_id`: la persona (dueño o empleado) que corrigió.
 * - `kind`: edicion | descarte | correccion.  `scope`: siempre | caso («sólo este caso» no genera aprendizaje).
 * - `agent_text` / `human_text`: el «antes» (lo que dijo el agente) y el «después» (lo que escribió la persona).
 * - `status`: esperando_respuesta | sin_respuesta | solo_este_caso | pendiente | destilando | error | destilada.
 * - `classification`: estilo | politica | dato | puntual (la decide la IA al destilar).
 * - `data_notice*`: aviso «corregí este dato en el sistema» y cuándo el dueño lo dio por resuelto.
 * - `whatsapp_agent_rule_id`: regla a la que quedó asociada la corrección (nueva o agrupada).
 * - Sin foreign keys; índices cortos.
 */
class CreateWhatsappAgentCorrectionsTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('whatsapp_agent_corrections')) {
            return;
        }

        Schema::create('whatsapp_agent_corrections', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->unsignedBigInteger('whatsapp_chat_id')->nullable();
            $table->unsignedBigInteger('whatsapp_chat_message_id')->nullable();
            $table->string('kind', 20)->default('edicion');
            $table->string('scope', 10)->default('siempre');
            $table->text('customer_text')->nullable();
            $table->text('agent_text')->nullable();
            $table->text('human_text')->nullable();
            $table->string('status', 30)->default('pendiente');
            $table->string('classification', 20)->nullable();
            $table->text('data_notice')->nullable();
            $table->timestamp('data_notice_resolved_at')->nullable();
            $table->unsignedBigInteger('whatsapp_agent_rule_id')->nullable();
            $table->unsignedInteger('distill_attempts')->default(0);
            $table->text('distill_error')->nullable();
            $table->timestamp('distilled_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'wac_user_status_idx');
            $table->index(['whatsapp_chat_id', 'status'], 'wac_chat_status_idx');
        });
    }

    /**
     * Elimina la tabla si existe.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('whatsapp_agent_corrections');
    }
}
