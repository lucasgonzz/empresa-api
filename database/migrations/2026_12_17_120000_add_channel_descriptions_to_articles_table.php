<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Misión descripcion-articulo-por-canal: descripciones por canal en `articles`.
 *
 * Todo nullable y sin default obligatorio (el código viejo sigue funcionando sin conocer las columnas),
 * sin foreign keys y sin índices nuevos. Idempotente: cada columna se crea sólo si falta, así que se
 * puede volver a correr (o correr sobre una base donde alguien ya la agregó a mano) sin error.
 *
 *  - general_description         HTML de Categoría (el catálogo y el buscador interno).
 *  - online_store_description    HTML de Tienda online.
 *  - meli_description_html       HTML de Mercado Libre para el editor (`meli_descripcion` sigue siendo su texto plano).
 *  - general_description_backup  Texto plano de Categoría anterior que las filas ocultaban. Interno: va en
 *                                Article::$hidden y nunca se publica.
 *  - general_description_source  null = legado (se leen las filas de `descriptions`), 'rows' = Categoría es la
 *                                proyección de las filas, 'manual' = la editó o vació una persona.
 */
class AddChannelDescriptionsToArticlesTable extends Migration
{
    /**
     * Columnas MEDIUMTEXT nullable que se agregan.
     *
     * @var array<int, string>
     */
    private $mediumtext_columns = [
        'general_description',
        'online_store_description',
        'meli_description_html',
        'general_description_backup',
    ];

    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        foreach ($this->mediumtext_columns as $column) {
            if (! Schema::hasColumn('articles', $column)) {
                Schema::table('articles', function (Blueprint $table) use ($column) {
                    $table->mediumText($column)->nullable();
                });
            }
        }

        if (! Schema::hasColumn('articles', 'general_description_source')) {
            Schema::table('articles', function (Blueprint $table) {
                $table->string('general_description_source', 20)->nullable();
            });
        }

        $this->widen_existing_text_columns();
    }

    /**
     * Pasa `descripcion` y `meli_descripcion` (TEXT, 64 KiB) a MEDIUMTEXT (16 MiB), siguen nullable: la
     * unificación concatena todas las filas de un artículo y puede pasar los 64 KiB (MySQL en modo
     * estricto rechazaría el UPDATE). Sin doctrine/dbal: ALTER directo, sólo en MySQL/MariaDB. Idempotente
     * (modificar a MEDIUMTEXT una columna que ya lo es no cambia nada) y no toca los datos existentes.
     *
     * @return void
     */
    private function widen_existing_text_columns()
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (['descripcion', 'meli_descripcion'] as $column) {
            if (Schema::hasColumn('articles', $column)) {
                DB::statement('ALTER TABLE `articles` MODIFY `'.$column.'` MEDIUMTEXT NULL');
            }
        }
    }

    /**
     * Reverse the migrations.
     *
     * No se borran columnas: pueden tener ediciones y el respaldo del texto anterior (nada se pierde
     * por un rollback). Es la misma convención que las migraciones de columnas anteriores de `articles`.
     *
     * @return void
     */
    public function down()
    {
        //
    }
}
