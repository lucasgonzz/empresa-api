<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caja receptora de transferencias de empleados (soporte t249, misión m84).
 *
 * Agrega a `cajas` la marca `recibe_transferencias_de_empleados`: el dueño (o un administrador) la tilda para que
 * los empleados puedan transferir A esa caja desde las cajas que ya ven, sin ver su saldo ni usarla para otra cosa.
 * Viene apagada (false) en todas las cajas existentes y nuevas. Sin claves foráneas ni índices.
 */
class AddRecibeTransferenciasDeEmpleadosToCajasTable extends Migration
{
    /**
     * Agrega la columna con default false; la guarda evita fallar si ya existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasColumn('cajas', 'recibe_transferencias_de_empleados')) {
            return;
        }

        Schema::table('cajas', function (Blueprint $table) {
            $table->boolean('recibe_transferencias_de_empleados')->default(false);
        });
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (!Schema::hasColumn('cajas', 'recibe_transferencias_de_empleados')) {
            return;
        }

        Schema::table('cajas', function (Blueprint $table) {
            $table->dropColumn('recibe_transferencias_de_empleados');
        });
    }
}
