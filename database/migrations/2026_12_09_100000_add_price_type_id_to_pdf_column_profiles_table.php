<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPriceTypeIdToPdfColumnProfilesTable extends Migration
{
    /**
     * Lista de precios fija de un diseño de PDF de "Lista de artículos" (misión
     * pdf-articulos-listas-cc, ticket #179 de Gol al Norte, 9/12/2026).
     *
     * - price_type_id: id de `price_types` (la lista del dueño) a la que está atado el diseño.
     *   NULL = el diseño de siempre: el menú de impresión sigue ofreciendo "Plantilla — Lista" y el
     *   PDF se comporta exactamente como hasta hoy. Por eso la columna no se rellena con ningún
     *   seeder ni comando: todos los diseños existentes quedan en NULL.
     *
     * Guarda el ID y no el nombre: renombrar la lista no rompe el diseño. Sin foreign key (regla
     * del proyecto) y sin índice (nunca se busca un diseño por su lista): la lectura ignora una
     * lista que ya no existe y trata el diseño como uno sin lista.
     *
     * Va en el perfil y no en el pivot `pdf_column_option_profile` por la misma razón que
     * `bold_columns`: una columna nueva en el perfil (`select *`) no rompe nada en los minutos
     * entre subir el código y correr `migrate`.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('pdf_column_profiles', 'price_type_id')) {
            Schema::table('pdf_column_profiles', function (Blueprint $table) {
                $table->unsignedBigInteger('price_type_id')->nullable()->default(null)->after('bold_columns');
            });
        }
    }

    /**
     * Revierte la columna si existe (rollback seguro en entornos desalineados).
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('pdf_column_profiles', 'price_type_id')) {
            Schema::table('pdf_column_profiles', function (Blueprint $table) {
                $table->dropColumn('price_type_id');
            });
        }
    }
}
