<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPrimerRecorridoToPruebaConfig extends Migration
{
    /** Conserva la URL del alta y el avance del dueño en la fila de su prueba. */
    public function up()
    {
        $falta_url = !Schema::hasColumn('prueba_config', 'primer_recorrido_url');
        $falta_progreso = !Schema::hasColumn('prueba_config', 'primer_recorrido_progreso');

        if ($falta_url || $falta_progreso) {
            Schema::table('prueba_config', function (Blueprint $table) use ($falta_url, $falta_progreso) {
                if ($falta_url) {
                    $table->string('primer_recorrido_url', 500)->nullable();
                }

                if ($falta_progreso) {
                    $table->json('primer_recorrido_progreso')->nullable();
                }
            });
        }
    }

    /** Retira los campos optativos que agregó el recorrido. */
    public function down()
    {
        $columnas = [];
        foreach (['primer_recorrido_url', 'primer_recorrido_progreso'] as $columna) {
            if (Schema::hasColumn('prueba_config', $columna)) {
                $columnas[] = $columna;
            }
        }

        if ($columnas) {
            Schema::table('prueba_config', function (Blueprint $table) use ($columnas) {
                $table->dropColumn($columnas);
            });
        }
    }
}
