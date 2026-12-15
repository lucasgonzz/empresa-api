<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los guiones de los videos que el dueño tiene que grabar (misión meta-campanas-agente, 14/12/2026, etapa E3).
 *
 * El agente propone el guion de un video por etapa del embudo (frío, remarketing, carrito o contenido) con el método de
 * grabación de ComercioCity; el dueño lo graba, lo sube por el circuito del video crudo y Lucas lo edita.
 *
 * Aditiva, sin claves foráneas y con guarda por tabla (correrla dos veces no rompe).
 */
class CreateMetaGuionesTable extends Migration
{
    /**
     * Crea la tabla si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('meta_guiones')) {
            return;
        }

        Schema::create('meta_guiones', function (Blueprint $table) {
            $table->increments('id');

            /* El dueño del negocio (owner). */
            $table->unsignedBigInteger('owner_id');

            /* frio | remarketing | carrito | contenido */
            $table->string('etapa', 20);

            $table->string('titulo', 150);

            $table->text('texto');

            /* pendiente_de_grabar → grabado (cuando se sube un video con este guion). */
            $table->string('estado', 30)->default('pendiente_de_grabar');

            $table->timestamps();

            $table->index('owner_id', 'mgu_owner_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('meta_guiones');
    }
}
