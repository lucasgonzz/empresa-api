<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Factura agrupada de remitos (mision remitos-factura-agrupada, a3b).
 *
 * Agrega a las tablas de remitos (a3a) lo necesario para saber que remito esta en que factura:
 *  - `delivery_notes.invoice_sale_id`: la venta contenedora que lo factura (null = sin facturar).
 *  - `delivery_notes.invoiced_services`: 1 si este remito llevo a su factura los servicios de su venta.
 *  - `delivery_note_items.invoiced_amount`: cantidad facturada de ese renglon (puede ser menor que
 *    `amount` si hubo devoluciones antes de facturar).
 *
 * Sin foreign keys (tienda-api comparte la base), con default o null, indice de nombre corto e
 * idempotente: cada columna se agrega solo si falta.
 */
class AddInvoiceColumnsToDeliveryNotes extends Migration
{
    /**
     * Agrega las columnas que falten.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('delivery_notes')) {

            if (!Schema::hasColumn('delivery_notes', 'invoice_sale_id')) {
                Schema::table('delivery_notes', function (Blueprint $table) {
                    // Venta contenedora que factura este remito.
                    $table->integer('invoice_sale_id')->nullable();
                    $table->index('invoice_sale_id', 'dn_inv_idx');
                });
            }

            if (!Schema::hasColumn('delivery_notes', 'invoiced_services')) {
                Schema::table('delivery_notes', function (Blueprint $table) {
                    // 1 = los servicios de la venta salieron en la factura de este remito.
                    $table->tinyInteger('invoiced_services')->default(0);
                });
            }
        }

        if (Schema::hasTable('delivery_note_items') && !Schema::hasColumn('delivery_note_items', 'invoiced_amount')) {
            Schema::table('delivery_note_items', function (Blueprint $table) {
                // Cantidad de este renglon que salio en la factura.
                $table->decimal('invoiced_amount', 12, 2)->nullable();
            });
        }
    }

    /**
     * Saca las columnas agregadas.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasTable('delivery_notes')) {

            if (Schema::hasColumn('delivery_notes', 'invoice_sale_id')) {
                Schema::table('delivery_notes', function (Blueprint $table) {
                    $table->dropIndex('dn_inv_idx');
                    $table->dropColumn('invoice_sale_id');
                });
            }

            if (Schema::hasColumn('delivery_notes', 'invoiced_services')) {
                Schema::table('delivery_notes', function (Blueprint $table) {
                    $table->dropColumn('invoiced_services');
                });
            }
        }

        if (Schema::hasTable('delivery_note_items') && Schema::hasColumn('delivery_note_items', 'invoiced_amount')) {
            Schema::table('delivery_note_items', function (Blueprint $table) {
                $table->dropColumn('invoiced_amount');
            });
        }
    }
}
