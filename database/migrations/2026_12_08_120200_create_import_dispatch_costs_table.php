<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Importaciones (mision importaciones-despachos, d3): gastos del despacho (flete, seguro, derechos, tasa de
 * estadistica, despachante). El neto es costo; el IVA y las percepciones son credito fiscal. Sin foreign keys.
 * Idempotente.
 */
class CreateImportDispatchCostsTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('import_dispatch_costs')) {
            return;
        }

        Schema::create('import_dispatch_costs', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            $table->integer('import_dispatch_id')->nullable();
            // freight | insurance | duties | statistics_fee | customs_broker | other
            $table->string('type', 30)->default('other');
            $table->string('description', 120)->nullable();
            // Quien cobra el gasto (informativo).
            $table->integer('provider_id')->nullable();
            // Moneda del gasto: 1 pesos, 2 dolares (se pasa a pesos con el tipo de cambio del despacho).
            $table->integer('moneda_id')->default(1);
            // Neto: ES costo.
            $table->decimal('amount', 18, 2)->default(0);
            $table->decimal('vat', 18, 2)->default(0);
            $table->decimal('vat_perception', 18, 2)->default(0);
            $table->decimal('income_tax_perception', 18, 2)->default(0);
            $table->decimal('iibb_perception', 18, 2)->default(0);
            $table->timestamps();

            $table->index('import_dispatch_id', 'idisp_cost_disp_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('import_dispatch_costs');
    }
}
