<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega a `whatsapp_bot_configs` la columna `sales_rule` (misión agente-regla-de-venta).
 *
 * Qué guarda: la regla de venta que escribe el dueño del comercio, en sus palabras (por ejemplo «En todo lo que se
 * refiere a vinos y espumantes, los comercializamos por caja cerrada únicamente.»). Cuando el cliente pregunta cómo
 * se vende un producto, el sistema le copia este texto tal cual al final de la respuesta.
 *
 * 🔴 NULL = sin regla: correr esta migración sola no cambia lo que el agente le dice a ningún cliente. MySQL no
 * admite default en columnas text, por eso es nullable.
 *
 * Tabla usada sólo por empresa (tienda no la lee). Sin foreign keys ni índices, y con guards `Schema::hasColumn`
 * en `up()` y `down()` para poder re-correrla sin romper nada.
 */
class AddSalesRuleToWhatsappBotConfigs extends Migration
{
    /**
     * Agrega la columna nueva si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('whatsapp_bot_configs', 'sales_rule')) {
            Schema::table('whatsapp_bot_configs', function (Blueprint $table) {
                $table->text('sales_rule')->nullable();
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
        if (Schema::hasColumn('whatsapp_bot_configs', 'sales_rule')) {
            Schema::table('whatsapp_bot_configs', function (Blueprint $table) {
                $table->dropColumn('sales_rule');
            });
        }
    }
}
