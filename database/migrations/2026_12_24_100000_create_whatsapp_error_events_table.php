<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión errores-whatsapp-resumen: tabla `whatsapp_error_events`, el registro de lo que falla en el módulo
 * de WhatsApp (mensajes que no se guardaron, envíos que no salieron, entregas rechazadas por Meta, respuestas
 * del agente que se cayeron, adjuntos que no bajaron y problemas de conexión del webhook).
 *
 * Origen: un cliente (Ferretotal) estuvo dos semanas sin guardar entrantes y nadie se enteró porque el webhook
 * sólo dejaba una línea en el log. Esta tabla alimenta el grupo «Errores» del Resumen de WhatsApp.
 *
 * Una fila agrupa las ocurrencias repetidas del mismo problema (mismo dueño, tipo y teléfono dentro de una
 * ventana corta), por eso lleva `occurrences` y las fechas de primera y última ocurrencia.
 *
 * Reglas de migración del proyecto: sin foreign keys (`user_id`, `whatsapp_chat_id` y `resolved_by_user_id`
 * son enteros sueltos), índices con nombre corto y columnas string acotadas, y defaults en todo lo que no es
 * obligatorio. Con guarda `hasTable` para poder correrse dos veces sin fallar.
 */
class CreateWhatsappErrorEventsTable extends Migration
{
    /**
     * Crea la tabla si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('whatsapp_error_events')) {
            return;
        }

        Schema::create('whatsapp_error_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            // Dueño del comercio (`users.id` con owner_id null): todo se filtra por esta columna.
            $table->unsignedBigInteger('user_id');
            // Uno de los seis tipos fijos de WhatsappErrorEventHelper (mensaje_no_guardado, envio_fallido, ...).
            $table->string('type', 40);
            // Texto en español de qué pasó, ya sin secretos y cortado a 255.
            $table->string('message', 255);
            // Chat vinculado si se conoce (no es FK a propósito).
            $table->unsignedBigInteger('whatsapp_chat_id')->nullable();
            // Teléfono del contacto, sólo dígitos; null en problemas de conexión.
            $table->string('phone', 30)->nullable();
            // JSON con las claves de la lista blanca (direction, canal, http_status, ...).
            $table->text('context')->nullable();
            // Cuántas veces se repitió dentro de la ventana de agrupación.
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('first_occurred_at')->nullable();
            $table->timestamp('last_occurred_at')->nullable();
            // Null = nadie lo vio todavía (suma al número rojo del menú).
            $table->timestamp('seen_at')->nullable();
            // Null = sigue pendiente. Los resueltos se purgan a los 60 días.
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'type', 'resolved_at'], 'wee_user_type_idx');
            $table->index(['user_id', 'last_occurred_at'], 'wee_user_last_idx');
        });
    }

    /**
     * Borra la tabla si existe.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('whatsapp_error_events');
    }
}
