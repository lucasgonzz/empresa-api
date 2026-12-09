<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Propiedad «alertar stock mínimo» de los artículos (misión stock-minimo-alertas-e-import, cliente 17).
 *
 * - `alertar_stock_minimo`: boolean NOT NULL con default 1. Con default constante MySQL 8 agrega la
 *   columna sin reescribir la tabla, y todos los artículos que ya existen quedan prendidos (siguen
 *   avisando como hasta hoy). Sólo los que el usuario apague desde la solapa de stock mínimo o desde
 *   la ficha dejan de avisar.
 * - Sin foreign key y sin índice: sólo se filtra por join contra artículos ya acotados por id y dueño.
 * - Con guarda por columna para que sea segura de re-ejecutar; el down() es reversible.
 */
class AddAlertarStockMinimoToArticlesTable extends Migration
{
    /**
     * Agrega la columna si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasColumn('articles', 'alertar_stock_minimo')) {
            return;
        }

        Schema::table('articles', function (Blueprint $table) {
            /* Si es false el artículo no entra en las alertas de stock mínimo (solapa, aviso, Excel, reporte). */
            $table->boolean('alertar_stock_minimo')->default(true);
        });
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (!Schema::hasColumn('articles', 'alertar_stock_minimo')) {
            return;
        }

        Schema::table('articles', function (Blueprint $table) {
            $table->dropColumn('alertar_stock_minimo');
        });
    }
}
