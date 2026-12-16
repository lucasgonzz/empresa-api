<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Metadatos opcionales del canal Tienda online, en la base compartida con la tienda. */
class AddOnlineStoreSeoFields extends Migration
{
    /**
     * Agrega los campos sin alterar metadatos existentes ni los campos de Tienda Nube.
     *
     * @return void
     */
    public function up()
    {
        // Permite volver a correr la migración después de un rollback que conserva textos.
        $article_fields = ['online_store_seo_title' => 70, 'online_store_seo_description' => 160];
        foreach ($article_fields as $column => $length) {
            if (!Schema::hasColumn('articles', $column)) {
                Schema::table('articles', function (Blueprint $table) use ($column, $length) {
                    $table->string($column, $length)->nullable();
                });
            }
        }

        // El alta de artículos habilita su edición SEO al leer el soporte en la configuración de portada.
        // La columna de portada se agrega al final para que ese soporte sólo aparezca con la ficha lista.
        if (!Schema::hasColumn('online_configurations', 'home_seo_title')) {
            Schema::table('online_configurations', function (Blueprint $table) {
                $table->string('home_seo_title', 70)->nullable();
            });
        }
    }

    /**
     * Conserva los textos que pudo cargar el comercio en un rollback del código.
     *
     * @return void
     */
    public function down()
    {
        //
    }
}
