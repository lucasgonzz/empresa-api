<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad, libros de IVA (mision contabilidad-libros-cierre, b2): datos fiscales del libro de compras.
 *
 * Una factura de compra guarda su numero como texto libre y un gasto no guarda ningun dato del comprobante,
 * pero el Libro IVA Digital pide tipo, punto de venta, numero, documento y denominacion del vendedor. Esos
 * datos que completa el usuario viven aca (una fila por comprobante de origen) y NO en las tablas de compras
 * ni de gastos: quien no usa la extension de contabilidad no recibe ninguna columna nueva. `excluded` saca el
 * comprobante del libro y del TXT.
 *
 * Sin foreign keys (regla del proyecto): `source_id` es un entero suelto; el indice es normal, no unico.
 */
class CreateAccountingVatBookDocumentsTable extends Migration
{
    /**
     * Crea la tabla si no existe (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('accounting_vat_book_documents')) {
            return;
        }

        Schema::create('accounting_vat_book_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            // Comprobante de origen: 'provider_order_afip_tickets' o 'expenses'.
            $table->string('source_type', 40)->default('');
            $table->unsignedBigInteger('source_id')->default(0);
            // Datos del comprobante (null = se usa lo que se deduce del documento).
            $table->smallInteger('cbte_tipo')->nullable();
            $table->integer('punto_venta')->nullable();
            $table->unsignedBigInteger('cbte_numero')->nullable();
            $table->smallInteger('doc_tipo')->nullable();
            $table->string('doc_numero', 20)->nullable();
            $table->string('denominacion', 120)->nullable();
            // Desglose de un gasto: neto gravado y codigo de alicuota de ARCA (5 = 21%).
            $table->decimal('net_amount', 18, 2)->nullable();
            $table->smallInteger('vat_rate_code')->nullable();
            // 1 = el usuario lo saco del libro y del TXT.
            $table->tinyInteger('excluded')->default(0);
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'source_type', 'source_id'], 'avbd_src_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('accounting_vat_book_documents');
    }
}
