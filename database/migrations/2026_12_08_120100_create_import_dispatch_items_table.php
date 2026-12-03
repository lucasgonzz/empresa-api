<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Importaciones (mision importaciones-despachos, d3): renglones del despacho (insumo, cantidad, FOB unitario en la
 * moneda del despacho, peso, lote). `allocated_cost` y `unit_cost` se graban al liquidar. Sin foreign keys. Idempotente.
 */
class CreateImportDispatchItemsTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('import_dispatch_items')) {
            return;
        }

        Schema::create('import_dispatch_items', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            $table->integer('import_dispatch_id')->nullable();
            $table->integer('article_id')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            // FOB unitario en la moneda del despacho.
            $table->decimal('fob_unit', 18, 4)->default(0);
            // Kilos por unidad (se precarga de articles.peso); null = sin dato.
            $table->decimal('unit_weight', 12, 4)->nullable();
            $table->string('lot_code', 60)->nullable();
            $table->date('lot_expiration_date')->nullable();
            // 1 = al liquidar se actualiza el costo del articulo.
            $table->tinyInteger('update_cost')->default(1);
            // Gasto asignado y costo unitario puesto, en pesos: se graban al liquidar.
            $table->decimal('allocated_cost', 18, 2)->nullable();
            $table->decimal('unit_cost', 18, 4)->nullable();
            $table->timestamps();

            $table->index('import_dispatch_id', 'idisp_item_disp_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('import_dispatch_items');
    }
}
