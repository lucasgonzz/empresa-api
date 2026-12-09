<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuentas por unidad (mision cuentas-por-unidad, c3): columna `business_unit_id` (null = "sin unidad") en
 * `current_acounts`. Solo la graban los movimientos que no tienen documento con sucursal (cobros y pagos, notas de credito
 * y de debito, saldo inicial); la unidad de una venta o de una compra se deduce de su sucursal al leer.
 *
 * Sin foreign key y SIN indice, a proposito: es una columna nullable al final de una tabla grande, y asi el ALTER es
 * instantaneo en MariaDB >= 10.3 / MySQL >= 8.0.12. Toda lectura por unidad filtra antes por `credit_account_id`, que ya
 * tiene indice. Con guarda hasColumn para poder correr dos veces (MigracionesIdempotentesTest). `tienda-api` comparte la
 * base pero no lee esta columna.
 */
class AddBusinessUnitIdToCurrentAcountsTable extends Migration
{
    /**
     * Agrega la columna si falta.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('current_acounts') && !Schema::hasColumn('current_acounts', 'business_unit_id')) {
            Schema::table('current_acounts', function (Blueprint $table) {
                // Unidad de negocio del movimiento (null = se deduce de la sucursal de su venta o compra, o "sin unidad").
                $table->unsignedBigInteger('business_unit_id')->nullable();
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
        if (Schema::hasTable('current_acounts') && Schema::hasColumn('current_acounts', 'business_unit_id')) {
            Schema::table('current_acounts', function (Blueprint $table) {
                $table->dropColumn('business_unit_id');
            });
        }
    }
}
