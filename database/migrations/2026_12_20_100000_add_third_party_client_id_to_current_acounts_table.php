<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión pago-terceros-cc: columna `third_party_client_id` (null = "pago del propio titular") en `current_acounts`.
 * Guarda el cliente TERCERO que hizo el pago de una cuenta corriente de cliente. Es sólo una referencia: no mueve saldos.
 *
 * Sin foreign key y SIN índice, a propósito: es una columna nullable al final de la tabla más grande y hoy no se consulta
 * por ella (la lista de movimientos filtra antes por `credit_account_id`, que ya tiene índice). Con guarda hasColumn para
 * poder correr dos veces. `tienda-api` comparte la base pero no lee esta columna.
 */
class AddThirdPartyClientIdToCurrentAcountsTable extends Migration
{
    /**
     * Agrega la columna si falta.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('current_acounts') && !Schema::hasColumn('current_acounts', 'third_party_client_id')) {
            Schema::table('current_acounts', function (Blueprint $table) {
                // Cliente tercero que hizo el pago (null = lo pagó el titular de la cuenta).
                $table->unsignedBigInteger('third_party_client_id')->nullable();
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
        if (Schema::hasTable('current_acounts') && Schema::hasColumn('current_acounts', 'third_party_client_id')) {
            Schema::table('current_acounts', function (Blueprint $table) {
                $table->dropColumn('third_party_client_id');
            });
        }
    }
}
