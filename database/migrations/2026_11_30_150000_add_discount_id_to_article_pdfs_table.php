<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vínculo explícito entre la plantilla del PDF de ofertas y un descuento general (misión
 * soporte-t173-m52, ticket 173 de La Martina).
 *
 * `article_pdfs.discount_id` guarda el id del `Discount` cuyo porcentaje usa el cartel en el recuadro
 * "pagando en efectivo o transferencia". NULL = sin vínculo (el cartel usa las reglas por medio de
 * pago, como hasta ahora). Sin clave foránea ni índice (regla del proyecto; se lee junto con la
 * plantilla por su clave primaria) y con guard por columna: correrla dos veces no rompe.
 */
class AddDiscountIdToArticlePdfsTable extends Migration
{
    /**
     * Agrega la columna nullable si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('article_pdfs', function (Blueprint $table) {
            if (!Schema::hasColumn('article_pdfs', 'discount_id')) {
                // Descuento general vinculado al cartel; NULL = sin vínculo.
                $table->unsignedBigInteger('discount_id')->nullable()->default(null)->after('mostrar_precio_efectivo');
            }
        });
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('article_pdfs', function (Blueprint $table) {
            if (Schema::hasColumn('article_pdfs', 'discount_id')) {
                $table->dropColumn('discount_id');
            }
        });
    }
}
