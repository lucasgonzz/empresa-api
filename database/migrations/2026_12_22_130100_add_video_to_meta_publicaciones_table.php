<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las publicaciones del agente ahora pueden ser un reel (misión meta-campanas-agente, 14/12/2026, etapa E4): `tipo_contenido`
 * dice si es `imagen` (todo lo de antes, por defecto) o `reel`, y `meta_video_uuid` apunta al video editado del admin.
 *
 * Aditiva, sin claves foráneas y con guarda por columna.
 */
class AddVideoToMetaPublicacionesTable extends Migration
{
    /**
     * Suma las dos columnas.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('meta_publicaciones', function (Blueprint $table) {

            if (!Schema::hasColumn('meta_publicaciones', 'tipo_contenido')) {
                $table->string('tipo_contenido', 10)->default('imagen');
            }

            if (!Schema::hasColumn('meta_publicaciones', 'meta_video_uuid')) {
                $table->string('meta_video_uuid', 36)->nullable();
            }
        });
    }

    /**
     * Saca las dos columnas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('meta_publicaciones', function (Blueprint $table) {

            if (Schema::hasColumn('meta_publicaciones', 'tipo_contenido')) {
                $table->dropColumn('tipo_contenido');
            }

            if (Schema::hasColumn('meta_publicaciones', 'meta_video_uuid')) {
                $table->dropColumn('meta_video_uuid');
            }
        });
    }
}
