<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega la opción `cobros_por_entregar_en_fecha_de_cobro` a users (misión soporte-t211-m85).
 *
 * Es la preferencia del COMERCIO (vive en el usuario dueño): con la opción prendida, lo cobrado de
 * una venta pendiente de entrega cuenta en la caja del día en que se recibe el dinero, y no recién
 * cuando la venta se marca como entregada.
 *
 * Default 0 y NOT NULL a propósito: los comercios existentes siguen midiendo exactamente igual
 * hasta que el dueño la prenda desde Configuración.
 *
 * Aditiva y compatible con `tienda` (comparte la base): tienda-api no lee esta columna.
 * Guarda `hasColumn`: hay bases de clientes en estados de esquema distintos.
 */
class AddCobrosPorEntregarEnFechaDeCobroToUsersTable extends Migration
{
    /**
     * Agrega la columna si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasColumn('users', 'cobros_por_entregar_en_fecha_de_cobro')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('cobros_por_entregar_en_fecha_de_cobro')->default(0)->nullable(false);
        });
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (!Schema::hasColumn('users', 'cobros_por_entregar_en_fecha_de_cobro')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('cobros_por_entregar_en_fecha_de_cobro');
        });
    }
}
