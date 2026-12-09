<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plantillas de PDF de ofertas: opción «texto negro» (misión soporte-t221-m58, ticket 221 de La Martina).
 *
 * Con la opción prendida, el cartel SUPER OFERTA imprime en negro el texto que hoy sale en azul marino.
 * El precio del recuadro amarillo sigue rojo y nada más cambia. Sin foreign keys ni índices: es un
 * booleano que se lee junto con la plantilla. Default 0: las plantillas existentes no cambian.
 */
class AddTextoNegroToArticlePdfsTable extends Migration
{
    /**
     * Agrega la columna `texto_negro` (apagada por defecto).
     *
     * @return void
     */
    public function up()
    {
        Schema::table('article_pdfs', function (Blueprint $table) {
            $table->boolean('texto_negro')->default(0)->after('mostrar_precio_efectivo');
        });
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('article_pdfs', function (Blueprint $table) {
            $table->dropColumn('texto_negro');
        });
    }
}
