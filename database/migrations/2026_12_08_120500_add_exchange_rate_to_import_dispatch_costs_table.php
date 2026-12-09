<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Importaciones (mision importaciones-despachos, d3, ronda 2): tipo de cambio propio de cada gasto. Un gasto en
 * dolares de un despacho en PESOS necesita el suyo (el despacho no tiene ninguno); en un despacho en dolares el gasto
 * puede traer el suyo o usar el del despacho. Columna nullable, sin foreign keys. Idempotente.
 */
class AddExchangeRateToImportDispatchCostsTable extends Migration
{
    /**
     * Agrega la columna si falta.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('import_dispatch_costs') && !Schema::hasColumn('import_dispatch_costs', 'exchange_rate')) {

            Schema::table('import_dispatch_costs', function (Blueprint $table) {
                $table->decimal('exchange_rate', 14, 4)->nullable()->default(null);
            });
        }
    }

    /**
     * Saca la columna.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('import_dispatch_costs', 'exchange_rate')) {

            Schema::table('import_dispatch_costs', function (Blueprint $table) {
                $table->dropColumn('exchange_rate');
            });
        }
    }
}
