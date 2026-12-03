<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddUmbralAvisoPrecioPorcentajeToUsersTable extends Migration
{
    /**
     * Misión aviso-precio-compras: porcentaje de variación del costo (hacia arriba o hacia abajo) a partir
     * del cual una compra resalta el renglón. Default 10. Con guarda hasColumn.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('users', 'umbral_aviso_precio_porcentaje')) {
            Schema::table('users', function (Blueprint $table) {
                $table->decimal('umbral_aviso_precio_porcentaje', 8, 2)->default(10);
            });
        }
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('users', 'umbral_aviso_precio_porcentaje')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('umbral_aviso_precio_porcentaje');
            });
        }
    }
}
