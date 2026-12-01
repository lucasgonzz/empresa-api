<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión whatsapp-progreso-modo-inicial: modo con el que nacen las conversaciones NUEVAS de WhatsApp.
 *
 * `whatsapp_bot_configs.ai_mode_default` guarda 'automatic' | 'semi_automatic' | 'manual', o NULL. NULL es el
 * comportamiento de siempre (el chat nuevo toma `ai_enabled_default` y queda en modo legacy), así que la columna
 * nace en NULL para todos los negocios y nadie cambia de comportamiento hasta que el dueño elige un modo.
 *
 * Sin default, sin índice y sin FK: la columna es opcional y compatible hacia atrás.
 */
class AddAiModeDefaultToWhatsappBotConfigs extends Migration
{
    /**
     * Agrega la columna del modo inicial si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('whatsapp_bot_configs', 'ai_mode_default')) {
            Schema::table('whatsapp_bot_configs', function (Blueprint $table) {
                $table->string('ai_mode_default', 16)->nullable();
            });
        }
    }

    /**
     * Quita la columna del modo inicial si existe.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('whatsapp_bot_configs', 'ai_mode_default')) {
            Schema::table('whatsapp_bot_configs', function (Blueprint $table) {
                $table->dropColumn('ai_mode_default');
            });
        }
    }
}
