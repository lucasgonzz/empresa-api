<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión asistente-diario-20261219 (Z2): agrega `whatsapp_chats.follow_up_avisado_at`, el momento en que el asistente
 * personal le avisó al dueño que este chat espera respuesta (seguimiento sin atender hace más de 2 horas). Es lo que
 * permite avisar como mucho una vez por chat y por día. NULL = nunca se avisó (así quedan todos los chats existentes).
 *
 * Sin foreign key y sin índice propio: la consulta del aviso filtra primero por `follow_up` (ya tiene `wc_follow_up_idx`).
 */
class AddFollowUpAvisadoAtToWhatsappChatsTable extends Migration
{
    /**
     * Agrega la columna nullable (default null) si todavía no existe.
     *
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_chats') && !Schema::hasColumn('whatsapp_chats', 'follow_up_avisado_at')) {
            Schema::table('whatsapp_chats', function (Blueprint $table) {
                $table->timestamp('follow_up_avisado_at')->nullable()->default(null);
            });
        }
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasTable('whatsapp_chats') && Schema::hasColumn('whatsapp_chats', 'follow_up_avisado_at')) {
            Schema::table('whatsapp_chats', function (Blueprint $table) {
                $table->dropColumn('follow_up_avisado_at');
            });
        }
    }
}
