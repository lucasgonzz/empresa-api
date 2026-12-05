<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mensaje citado por el cliente (misión asistente-diario-20261205, unidad U5, problema F4).
 *
 * Cuando el cliente usa el «Responder» de WhatsApp sobre una foto o un mensaje, el webhook trae `message.context.id`
 * con el wamid del mensaje citado. Esa columna lo guarda en la fila ENTRANTE para que el agente sepa de qué habla
 * («este cuál es?»). Los mensajes de antes y los que no citan nada quedan en null.
 *
 * Sin foreign key (regla del proyecto: el wamid se resuelve en el helper) y sin índice nuevo: se consulta sólo por
 * `wa_message_id`, que ya tiene el suyo (`wcm_wa_message_id_idx`).
 */
class AddReplyToWaMessageIdToWhatsappChatMessagesTable extends Migration
{
    /**
     * Agrega `reply_to_wa_message_id` (string de 128, nullable) si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('whatsapp_chat_messages', 'reply_to_wa_message_id')) {
            Schema::table('whatsapp_chat_messages', function (Blueprint $table) {
                // wamid del mensaje que el cliente está respondiendo (context.id del webhook de Meta/Kapso).
                $table->string('reply_to_wa_message_id', 128)->nullable();
            });
        }
    }

    /**
     * Revierte la migración: borra la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('whatsapp_chat_messages', 'reply_to_wa_message_id')) {
            Schema::table('whatsapp_chat_messages', function (Blueprint $table) {
                $table->dropColumn('reply_to_wa_message_id');
            });
        }
    }
}
