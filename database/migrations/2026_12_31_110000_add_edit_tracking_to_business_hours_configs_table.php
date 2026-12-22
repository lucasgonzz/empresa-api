<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión agente-empleados-horario-laboral (22/12/2026): el horario también se edita desde el sistema, así que hay que
 * saber cuándo fue la última edición humana (gana la última) y si falta mandarla al admin.
 */
class AddEditTrackingToBusinessHoursConfigsTable extends Migration
{
    /**
     * Agrega las dos columnas si faltan.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('business_hours_configs', 'editado_en')) {
            Schema::table('business_hours_configs', function (Blueprint $table) {
                // Instante de la última edición humana, en cualquiera de las dos puntas (null = nunca se supo).
                $table->dateTime('editado_en')->nullable();
            });
        }

        if (!Schema::hasColumn('business_hours_configs', 'pendiente_admin')) {
            Schema::table('business_hours_configs', function (Blueprint $table) {
                // true = lo editado en el sistema todavía no lo confirmó el admin.
                $table->boolean('pendiente_admin')->default(false);
            });
        }
    }

    /**
     * Saca las dos columnas si existen.
     *
     * @return void
     */
    public function down()
    {
        foreach (['editado_en', 'pendiente_admin'] as $column) {
            if (Schema::hasColumn('business_hours_configs', $column)) {
                Schema::table('business_hours_configs', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
}
