<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remitos y entregas (mision remitos-entregas, sub-bloque a3a).
 *
 * Crea `delivery_note_items`: los renglones de cada remito. Guarda la cantidad entregada, la foto
 * del precio del renglon de la venta (null en una muestra), la foto del costo al emitir (de ahi sale
 * el asiento de la muestra y el costo de ventas por lo remitido) y los movimientos de stock que
 * descontaron y, si se anulo, devolvieron la mercaderia.
 *
 * Sin foreign keys, indices de nombre corto. Idempotente.
 */
class CreateDeliveryNoteItemsTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('delivery_note_items')) {
            return;
        }

        Schema::create('delivery_note_items', function (Blueprint $table) {
            $table->id();
            // Remito (delivery_notes.id) al que pertenece el renglon.
            $table->integer('delivery_note_id')->nullable();
            $table->integer('article_id')->nullable();
            $table->integer('article_variant_id')->nullable();
            // Cantidad entregada (decimal(12,2), igual que el stock).
            $table->decimal('amount', 12, 2)->default(0);
            // Foto del precio unitario de la venta; null en una muestra.
            $table->decimal('price', 18, 2)->nullable();
            // Foto del costo unitario al emitir (lote con costo o costo del articulo).
            $table->decimal('unit_cost', 18, 4)->nullable();
            // Movimiento de stock que descontó la mercaderia (null si el articulo no lleva stock).
            $table->integer('stock_movement_id')->nullable();
            // Movimiento de stock que la devolvio al anular el remito.
            $table->integer('annul_stock_movement_id')->nullable();
            $table->timestamps();

            $table->index('delivery_note_id', 'dni_note_idx');
            $table->index('stock_movement_id', 'dni_sm_idx');
            $table->index('annul_stock_movement_id', 'dni_asm_idx');
            $table->index('article_id', 'dni_art_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('delivery_note_items');
    }
}
