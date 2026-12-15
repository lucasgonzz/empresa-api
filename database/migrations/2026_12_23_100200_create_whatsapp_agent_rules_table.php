<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión aprendizajes-agente-wpp: reglas que el agente de WhatsApp «aprendió» de las correcciones del equipo.
 *
 * - `user_id`: dueño del negocio. Las reglas son por negocio.
 * - `text`: la regla en una línea (hasta 300 caracteres).
 * - `classification`: estilo | politica.
 * - `status`: propuesta | activa | rechazada | desactivada. Sólo las activas entran al prompt del agente.
 * - `times_corrected`: cuántas veces se corrigió lo mismo («lo corregiste N veces»).
 * - `proposed_by_user_id` / `decided_by_user_id` / `decided_at`: quién la originó y quién la aceptó o rechazó.
 * - `source_correction_id`: la corrección que la originó.
 * - Sin foreign keys; índice corto.
 */
class CreateWhatsappAgentRulesTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('whatsapp_agent_rules')) {
            return;
        }

        Schema::create('whatsapp_agent_rules', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('text', 300);
            $table->string('classification', 20)->default('estilo');
            $table->string('status', 20)->default('propuesta');
            $table->unsignedInteger('times_corrected')->default(1);
            $table->unsignedBigInteger('proposed_by_user_id')->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedBigInteger('source_correction_id')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'war_user_status_idx');
        });
    }

    /**
     * Elimina la tabla si existe.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('whatsapp_agent_rules');
    }
}
