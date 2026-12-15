<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ensancha a 191 las columnas que guardan un wamid (id de mensaje de WhatsApp/Meta).
 *
 * Misión wamid-largo-chat-whatsapp (15/12/2026). Meta manda ids entrantes de 82 a 106 caracteres y
 * `whatsapp_chat_messages.wa_message_id` era varchar(80): el INSERT fallaba (SQLSTATE 22001) y el chat quedaba sin el
 * mensaje. Se ensanchan también `reply_to_wa_message_id` (128) y `ai_messages.whatsapp_message_id` (128) por el mismo
 * riesgo. 191 es el máximo que entra en un índice con utf8mb4 aun en motores viejos.
 *
 * Sin foreign keys. Los índices (`wcm_wa_message_id_idx`, `ai_messages_wamid_idx`) se conservan: cambiar el largo de la
 * columna con `->change()` no los toca. Idempotente (`hasColumn`) y sin pérdida de datos (sólo se agranda).
 */
class WidenWamidColumnsInWhatsappTables extends Migration
{
    /**
     * Columnas a ensanchar: tabla => columnas.
     *
     * @return array
     */
    protected function columnas()
    {
        return [
            'whatsapp_chat_messages' => ['wa_message_id', 'reply_to_wa_message_id'],
            'ai_messages'            => ['whatsapp_message_id'],
        ];
    }

    /**
     * Pasa cada columna a string(191) nullable.
     *
     * @return void
     */
    public function up()
    {
        foreach ($this->columnas() as $tabla => $columnas) {
            foreach ($columnas as $columna) {
                if (Schema::hasTable($tabla) && Schema::hasColumn($tabla, $columna)) {
                    Schema::table($tabla, function (Blueprint $table) use ($columna) {
                        $table->string($columna, 191)->nullable()->change();
                    });
                }
            }
        }
    }

    /**
     * No se revierte: achicar las columnas truncaría ids reales (y volvería a romper el guardado).
     *
     * @return void
     */
    public function down()
    {
        // Intencionalmente vacío.
    }
}
