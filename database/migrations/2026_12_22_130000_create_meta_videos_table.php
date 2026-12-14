<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los videos que el dueño grabó y sube para que ComercioCity los edite (misión meta-campanas-agente, 14/12/2026, etapa E4).
 *
 * El ERP es un RELÉ: el video crudo viaja por partes al admin y el editado queda allá. Acá sólo vive la fila que une al dueño con
 * el uuid del video en el admin, su estado y lo que hace falta para anunciarlo (id del video en la cuenta publicitaria de Meta).
 *
 * Aditiva, sin claves foráneas, con defaults y con guarda por tabla (correrla dos veces no rompe).
 */
class CreateMetaVideosTable extends Migration
{
    /**
     * Crea la tabla si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('meta_videos')) {
            return;
        }

        Schema::create('meta_videos', function (Blueprint $table) {
            $table->increments('id');

            /* El dueño del negocio (owner). */
            $table->unsignedBigInteger('owner_id');

            /* El identificador del video, el mismo en el ERP y en el admin (lo genera la SPA). */
            $table->string('uuid', 36);

            /* El guion con el que se grabó (opcional). */
            $table->unsignedBigInteger('meta_guion_id')->nullable();

            $table->string('nombre_archivo', 200);

            $table->string('mime', 50)->nullable();

            /* Tamaño del crudo y plan de partes que fijó el admin. */
            $table->unsignedBigInteger('bytes')->default(0);
            $table->unsignedInteger('parte_bytes')->default(0);
            $table->unsignedInteger('partes_totales')->default(0);

            /* subiendo | en_cola | editando | editado | rechazado | abandonado */
            $table->string('estado', 20)->default('subiendo');

            /* frio | remarketing | carrito | contenido */
            $table->string('etapa', 20)->nullable();

            /* El motivo cuando Lucas lo rechaza, o un aviso. */
            $table->text('nota')->nullable();

            /* Lo que informa el admin cuando el editado está listo. */
            $table->unsignedBigInteger('editado_bytes')->nullable();
            $table->unsignedInteger('editado_duracion_segundos')->nullable();

            /* El id del video en la cuenta publicitaria de Meta, si ya se subió para anunciar. */
            $table->string('meta_ad_video_id', 40)->nullable();

            $table->timestamps();

            $table->index('owner_id', 'mvi_owner_idx');
            $table->index('uuid', 'mvi_uuid_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('meta_videos');
    }
}
