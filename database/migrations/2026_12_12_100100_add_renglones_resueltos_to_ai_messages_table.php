<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Renglones de un presupuesto en armado que ya quedaron resueltos (misión asistente-diario-20261205, unidad U6, F5).
 *
 * Cuando `proponer_presupuesto` sale con `faltan` (por ejemplo, cuál de dos rejillas), los renglones que sí se
 * resolvieron se guardan en el mensaje del asistente para que el turno siguiente los mande con su `articulo_id` y el
 * modelo no vuelva a preguntar por ellos ni cambie de artículo al repetir el nombre. Sigue el molde de
 * `busquedas_de_productos`: JSON nullable, oculto en la serialización.
 *
 * Sin foreign key ni índice. `ADD COLUMN` nullable es instantáneo en MariaDB 10.x.
 */
class AddRenglonesResueltosToAiMessagesTable extends Migration
{
    /**
     * Agrega `renglones_resueltos` (JSON nullable) si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('ai_messages', 'renglones_resueltos')) {
            Schema::table('ai_messages', function (Blueprint $table) {
                // Renglones ya resueltos del presupuesto en armado: [{renglon, articulo_id, articulo, cantidad}].
                $table->json('renglones_resueltos')->nullable();
            });
        }
    }

    /**
     * Revierte la migración: borra la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('ai_messages', 'renglones_resueltos')) {
            Schema::table('ai_messages', function (Blueprint $table) {
                $table->dropColumn('renglones_resueltos');
            });
        }
    }
}
