<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega a `whatsapp_bot_configs` la columna `shipping_rule` (misión asistente-diario-20261128-envio).
 *
 * Qué guarda: la regla de envío que escribe el dueño del comercio, en sus palabras (por ejemplo «Envío sin cargo
 * en Córdoba capital con compras desde $80.000.»). El agente de WhatsApp la copia tal cual cuando el cliente
 * pregunta por el envío; sin regla sigue derivando al equipo.
 *
 * 🔴 NULL = sin regla: correr esta migración sola no cambia lo que el agente le dice a ningún cliente. MySQL no
 * admite default en columnas text, por eso es nullable.
 *
 * Tabla usada sólo por empresa (tienda no la lee). Sin foreign keys ni índices, y con guards `Schema::hasColumn`
 * en `up()` y `down()` para poder re-correrla sin romper nada.
 */
class AddShippingRuleToWhatsappBotConfigs extends Migration
{
    /**
     * Agrega la columna nueva si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('whatsapp_bot_configs', 'shipping_rule')) {
            Schema::table('whatsapp_bot_configs', function (Blueprint $table) {
                $table->text('shipping_rule')->nullable();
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
        if (Schema::hasColumn('whatsapp_bot_configs', 'shipping_rule')) {
            Schema::table('whatsapp_bot_configs', function (Blueprint $table) {
                $table->dropColumn('shipping_rule');
            });
        }
    }
}
