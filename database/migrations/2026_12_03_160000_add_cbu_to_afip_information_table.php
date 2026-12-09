<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CBU y alias de la razón social emisora, para la Factura de Crédito Electrónica MiPyME.
 * Antes el CBU viajaba fijo en el código; ahora lo carga cada negocio. Sin FK, default null.
 */
class AddCbuToAfipInformationTable extends Migration
{
    /**
     * Agrega `cbu` (22 dígitos) y `cbu_alias` (6 a 20 caracteres) si todavía no existen.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('afip_information', function (Blueprint $table) {
            if (!Schema::hasColumn('afip_information', 'cbu')) {
                $table->string('cbu', 22)->nullable()->default(null);
            }
            if (!Schema::hasColumn('afip_information', 'cbu_alias')) {
                $table->string('cbu_alias', 30)->nullable()->default(null);
            }
        });
    }

    /**
     * Quita las dos columnas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('afip_information', function (Blueprint $table) {
            $table->dropColumn(['cbu', 'cbu_alias']);
        });
    }
}
