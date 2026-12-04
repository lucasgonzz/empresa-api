<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuentas por unidad (mision cuentas-por-unidad, c3, ronda 4): `users.multiempresa_desde`, la fecha en que el dueño creo su primera
 * unidad de negocio. Es el corte desde el cual la unidad de una venta o compra se deduce de su sucursal; lo anterior queda "Sin
 * unidad". Se graba una sola vez y nunca se mueve (la cache no sirve: cada actualizacion de cliente la vacia). Columna nullable al
 * final de una tabla chica, sin indice ni foreign key, con guarda hasColumn para poder correr dos veces.
 */
class AddMultiempresaDesdeToUsersTable extends Migration
{
    /**
     * Agrega la columna si falta.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'multiempresa_desde')) {
            Schema::table('users', function (Blueprint $table) {
                // Primera unidad de negocio del dueño (null = todavia no uso unidades, o dato previo que se completa al leerlo).
                $table->timestamp('multiempresa_desde')->nullable();
            });
        }
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'multiempresa_desde')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('multiempresa_desde');
            });
        }
    }
}
