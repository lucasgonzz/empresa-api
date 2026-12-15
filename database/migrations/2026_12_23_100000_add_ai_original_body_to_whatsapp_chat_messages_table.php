<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión aprendizajes-agente-wpp: guarda el texto ORIGINAL que escribió el agente de WhatsApp.
 *
 * `ai_original_body` se llena la PRIMERA vez que una persona cambia el cuerpo de un borrador del agente
 * (hasta ahí, `update_pending_ai_message` pisaba `body` y el original se perdía). Con eso, al enviarse el
 * borrador editado se puede registrar la corrección «antes / después».
 *
 * - Columna nueva nullable (sin default necesario): los mensajes existentes quedan en null = «no se editó».
 * - Sin foreign keys. Con guarda por columna para que sea segura de re-ejecutar.
 */
class AddAiOriginalBodyToWhatsappChatMessagesTable extends Migration
{
    /**
     * Agrega la columna si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasTable('whatsapp_chat_messages') || Schema::hasColumn('whatsapp_chat_messages', 'ai_original_body')) {
            return;
        }

        Schema::table('whatsapp_chat_messages', function (Blueprint $table) {
            $table->text('ai_original_body')->nullable();
        });
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('whatsapp_chat_messages', 'ai_original_body')) {
            Schema::table('whatsapp_chat_messages', function (Blueprint $table) {
                $table->dropColumn('ai_original_body');
            });
        }
    }
}
