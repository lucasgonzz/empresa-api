<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Importaciones (mision importaciones-despachos, d3): cabecera del despacho de importacion (proveedor del exterior,
 * moneda, tipo de cambio, metodo de reparto de los gastos y estado). Sin foreign keys. Idempotente.
 */
class CreateImportDispatchesTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('import_dispatches')) {
            return;
        }

        Schema::create('import_dispatches', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            // Numero oficial del despacho (el de la aduana).
            $table->string('number', 40)->default('');
            $table->date('dispatch_date')->nullable();
            // Proveedor del exterior.
            $table->integer('provider_id')->nullable();
            // 1 = pesos, 2 = dolares.
            $table->integer('moneda_id')->default(2);
            // Un solo tipo de cambio por despacho (pesos por unidad de la moneda del despacho).
            $table->decimal('exchange_rate', 14, 4)->default(1);
            // 'value' (por valor FOB) | 'weight' (por peso).
            $table->string('allocation_method', 10)->default('value');
            // Deposito destino.
            $table->integer('address_id')->nullable();
            // 'in_transit' | 'settled'.
            $table->string('status', 20)->default('in_transit');
            // Compra al proveedor que genera el despacho.
            $table->integer('provider_order_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'dispatch_date'], 'idisp_user_date_idx');
            $table->index('provider_order_id', 'idisp_po_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('import_dispatches');
    }
}
