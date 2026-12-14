<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columna `origen` de `import_histories` (misión mcp-listas-excel).
 *
 * Una importación hecha por una automatización conectada al MCP no la hizo una persona sentada frente al
 * sistema: el Historial de importaciones tiene que poder decir "MCP: clave de <persona>" en la columna
 * "Realizado por". Para las importaciones de la pantalla la columna queda en null y el historial muestra
 * lo de siempre (el empleado).
 *
 * Aditiva y sin riesgo: columna de texto corto, nullable, con default null, sin índice ni clave foránea.
 * Idempotente: no falla si la columna ya existe.
 */
class AddOrigenToImportHistoriesTable extends Migration
{
    /**
     * Agrega la columna `origen` si todavía no está.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasTable('import_histories') || Schema::hasColumn('import_histories', 'origen')) {
            return;
        }

        Schema::table('import_histories', function (Blueprint $table) {
            // Quién o qué disparó la importación cuando no fue la pantalla (ej. "MCP: clave de Ana"). Null = pantalla.
            $table->string('origen', 120)->nullable()->default(null);
        });
    }

    /**
     * Quita la columna `origen`.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasTable('import_histories') && Schema::hasColumn('import_histories', 'origen')) {
            Schema::table('import_histories', function (Blueprint $table) {
                $table->dropColumn('origen');
            });
        }
    }
}
