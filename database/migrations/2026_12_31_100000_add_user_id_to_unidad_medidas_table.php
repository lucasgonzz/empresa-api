<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unidades de medida por familia (mision unidades-medida-familias).
 *
 * Suma a `unidad_medidas` el dueño de la unidad: NULL = unidad del sistema, compartida por toda la
 * base y que nadie edita; con valor = unidad propia de ese comercio. Las filas existentes quedan en
 * NULL (pasan a ser del sistema), que es lo seguro en una base compartida. Idempotente, sin foreign
 * keys y sin modificar filas.
 */
class AddUserIdToUnidadMedidasTable extends Migration
{
    /**
     * Agrega la columna y su indice si todavia no existen.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('unidad_medidas', 'user_id')) {
            Schema::table('unidad_medidas', function (Blueprint $table) {
                // Dueño de la unidad (null = del sistema).
                $table->integer('user_id')->nullable();
                $table->index('user_id', 'um_user_idx');
            });
        }
    }

    /**
     * Retira la columna que agrego up().
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('unidad_medidas', 'user_id')) {
            Schema::table('unidad_medidas', function (Blueprint $table) {
                $table->dropIndex('um_user_idx');
                $table->dropColumn('user_id');
            });
        }
    }
}
