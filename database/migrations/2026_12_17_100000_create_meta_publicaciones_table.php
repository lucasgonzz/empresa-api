<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El historial de publicaciones en Facebook e Instagram que el agente hace por el dueño (misión
 * meta-conexion-clientes, 10/12/2026), tanto las inmediatas como las programadas.
 *
 * Una fila por tarjeta confirmada: nace `pendiente` (programada) o `publicando` (ya), y termina `publicada`,
 * `parcial` (Facebook sí, Instagram no), `fallida` o `cancelada`. El comando `meta:publicar-programadas` toma
 * las `pendiente` cuya hora ya venció. Facebook tiene `scheduled_publish_time` e Instagram no: se programa
 * acá, igual para los dos, para poder cancelar y mostrar el estado.
 *
 * Aditiva, sin claves foráneas y con guarda por tabla (correrla dos veces no rompe).
 */
class CreateMetaPublicacionesTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('meta_publicaciones')) {
            return;
        }

        Schema::create('meta_publicaciones', function (Blueprint $table) {
            $table->increments('id');

            /* El dueño del negocio (owner): una publicación es del comercio, no de quien la pidió. */
            $table->unsignedInteger('user_id');

            /* La tarjeta del asistente que la originó. Única: confirmar dos veces la misma tarjeta no publica dos veces. */
            $table->unsignedBigInteger('ai_message_action_id')->nullable();

            /* facebook | instagram | facebook,instagram */
            $table->string('destinos', 30);

            $table->text('texto');

            /* https:// pública: Meta la descarga. */
            $table->string('imagen_url', 2000)->nullable();

            /* Hora de la app (America/Argentina/Buenos_Aires). null = se publicó (o se publica) ya. */
            $table->dateTime('programada_para')->nullable();

            /* pendiente | publicando | publicada | parcial | fallida | cancelada */
            $table->string('estado', 20)->default('pendiente');

            $table->string('facebook_post_id', 80)->nullable();

            $table->string('instagram_media_id', 80)->nullable();

            /* Intentos de publicar fallidos (con 3 la programada queda `fallida`). */
            $table->unsignedTinyInteger('intentos')->default(0);

            $table->string('error', 500)->nullable();

            $table->dateTime('publicada_at')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'estado', 'programada_para'], 'mpu_owner_estado_idx');
            $table->unique('ai_message_action_id', 'mpu_accion_uq');
        });
    }

    public function down()
    {
        Schema::dropIfExists('meta_publicaciones');
    }
}
