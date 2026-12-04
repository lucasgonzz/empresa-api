<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unidades de negocio (mision unidades-de-negocio, c1): una fila por unidad de cada dueño. Sin foreign keys, con un
 * indice de nombre corto y strings acotados. Idempotente: si la tabla ya existe no hace nada.
 */
class CreateBusinessUnitsTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('business_units')) {
            return;
        }

        Schema::create('business_units', function (Blueprint $table) {
            $table->id();
            // Dueño del comercio.
            $table->integer('user_id')->nullable();
            // Nombre de la unidad (unico por dueño, lo valida el helper).
            $table->string('name', 120);
            // Color del punto en el tablero ("#rrggbb"), opcional.
            $table->string('color', 20)->nullable();
            $table->timestamps();

            $table->index('user_id', 'bu_user_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('business_units');
    }
}
