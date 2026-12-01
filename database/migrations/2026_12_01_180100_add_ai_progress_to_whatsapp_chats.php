<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión whatsapp-progreso-modo-inicial: progreso de la respuesta del agente, persistido en el chat.
 *
 * Es lo que permite mostrar la viñeta «Esperando N s antes de responder» / «Armando la respuesta…» aunque el
 * operador abra la conversación a mitad del turno o recargue la página:
 *  - `ai_progress_state`: 'esperando' | 'generando' | NULL (sin turno en curso).
 *  - `ai_progress_at`: en 'esperando', la hora prevista en que arranca la generación; en 'generando', cuándo arrancó.
 *  - `ai_progress_token`: el `ai_schedule_token` del turno que escribió el estado. Sólo cuenta como progreso si sigue
 *    siendo el token vigente del chat; así el final de un turno viejo nunca borra ni revive uno nuevo.
 *
 * Todas nullable, sin default, sin índices ni FK: nada se vuelve obligatorio y un job anterior al despliegue sigue
 * andando.
 */
class AddAiProgressToWhatsappChats extends Migration
{
    /**
     * Agrega las tres columnas que falten.
     *
     * @return void
     */
    public function up()
    {
        $falta_estado = ! Schema::hasColumn('whatsapp_chats', 'ai_progress_state');
        $falta_hora = ! Schema::hasColumn('whatsapp_chats', 'ai_progress_at');
        $falta_token = ! Schema::hasColumn('whatsapp_chats', 'ai_progress_token');

        if ($falta_estado || $falta_hora || $falta_token) {
            Schema::table('whatsapp_chats', function (Blueprint $table) use ($falta_estado, $falta_hora, $falta_token) {
                if ($falta_estado) {
                    $table->string('ai_progress_state', 12)->nullable();
                }

                if ($falta_hora) {
                    $table->timestamp('ai_progress_at')->nullable();
                }

                if ($falta_token) {
                    $table->unsignedInteger('ai_progress_token')->nullable();
                }
            });
        }
    }

    /**
     * Quita las columnas del progreso que existan.
     *
     * @return void
     */
    public function down()
    {
        $columnas = [];
        foreach (['ai_progress_state', 'ai_progress_at', 'ai_progress_token'] as $columna) {
            if (Schema::hasColumn('whatsapp_chats', $columna)) {
                $columnas[] = $columna;
            }
        }

        if ($columnas) {
            Schema::table('whatsapp_chats', function (Blueprint $table) use ($columnas) {
                $table->dropColumn($columnas);
            });
        }
    }
}
