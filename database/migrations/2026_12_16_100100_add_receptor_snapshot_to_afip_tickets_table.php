<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Foto del receptor en el comprobante (misión facturar-a-terceros).
 *
 * Cuando una factura se emite a un tercero, el ticket guarda una foto de a quién se facturó, para que el PDF,
 * la reimpresión, la nota de crédito y los libros IVA muestren al tercero aunque después se edite o se borre de
 * la lista. El documento y la condición IVA de la foto siguen en las columnas que ya existían
 * (`cuit_cliente` e `iva_cliente`).
 *
 * - `billing_third_party_id`: tercero al que se facturó (sin foreign key).
 * - `receptor_doc_type`: tipo de documento de ARCA del receptor (80, 86, 96). No nulo = comprobante a un tercero.
 * - `receptor_name`: razón social o nombre del receptor.
 * - `receptor_address`: domicilio del receptor.
 * Todas nullable: sin tercero quedan NULL y todo se resuelve desde el cliente, como siempre.
 * Con guard por columna para que sea segura de re-ejecutar.
 */
class AddReceptorSnapshotToAfipTicketsTable extends Migration
{
    /**
     * Agrega las columnas que falten.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('afip_tickets', function (Blueprint $table) {
            if (!Schema::hasColumn('afip_tickets', 'billing_third_party_id')) {
                $table->unsignedBigInteger('billing_third_party_id')->nullable()->index('at_btp_idx');
            }
            if (!Schema::hasColumn('afip_tickets', 'receptor_doc_type')) {
                $table->string('receptor_doc_type', 3)->nullable();
            }
            if (!Schema::hasColumn('afip_tickets', 'receptor_name')) {
                $table->string('receptor_name', 255)->nullable();
            }
            if (!Schema::hasColumn('afip_tickets', 'receptor_address')) {
                $table->string('receptor_address', 255)->nullable();
            }
        });
    }

    /**
     * Quita las columnas si existen.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('afip_tickets', function (Blueprint $table) {
            if (Schema::hasColumn('afip_tickets', 'billing_third_party_id')) {
                $table->dropIndex('at_btp_idx');
                $table->dropColumn('billing_third_party_id');
            }
            foreach (['receptor_doc_type', 'receptor_name', 'receptor_address'] as $columna) {
                if (Schema::hasColumn('afip_tickets', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
}
