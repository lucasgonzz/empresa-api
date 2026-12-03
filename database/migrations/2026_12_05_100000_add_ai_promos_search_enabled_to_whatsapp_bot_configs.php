<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega a `whatsapp_bot_configs` la opción `ai_promos_search_enabled` (misión soporte-t190-m51, ticket 190).
 *
 * Qué prende: con la opción PRENDIDA, cuando el cliente pregunta por un mix o combo el agente de WhatsApp usa sólo
 * promos de vinoteca vigentes y elegibles, prioriza la coincidencia por nombre, pregunta cuál si hay varias y maneja
 * el stock sin revelar el total (`WhatsappAgentPromosHelper`). Con la opción APAGADA todo queda como siempre.
 *
 * 🔴 EL DEFAULT `false` NO SE CAMBIA: correr esta migración sola no puede alterar lo que el agente le dice a ningún
 * cliente. La opción se prende de a un negocio.
 *
 * Tabla usada sólo por empresa. Sin foreign keys y con guards `Schema::hasColumn` en `up()` y `down()` para poder
 * re-correrla sin romper nada.
 */
class AddAiPromosSearchEnabledToWhatsappBotConfigs extends Migration
{
    /**
     * Agrega la columna nueva si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('whatsapp_bot_configs', 'ai_promos_search_enabled')) {
            Schema::table('whatsapp_bot_configs', function (Blueprint $table) {
                $table->boolean('ai_promos_search_enabled')->default(false);
            });
        }
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('whatsapp_bot_configs', 'ai_promos_search_enabled')) {
            Schema::table('whatsapp_bot_configs', function (Blueprint $table) {
                $table->dropColumn('ai_promos_search_enabled');
            });
        }
    }
}
