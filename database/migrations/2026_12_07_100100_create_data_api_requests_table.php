<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2): el registro de uso de las claves.
 *
 * Una fila por consulta con clave valida (dataset, formato, filas devueltas, estado HTTP, IP y duracion). No hay
 * ninguna columna donde pueda quedar la clave, una URL o un header: sirve para detectar una clave filtrada (IP
 * nueva, volumen raro) sin guardar el secreto. Se poda al listar las claves (mas de 90 dias).
 *
 * Sin foreign keys. Idempotente.
 */
class CreateDataApiRequestsTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('data_api_requests')) {
            return;
        }

        Schema::create('data_api_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('data_api_key_id')->nullable();
            $table->string('dataset', 40)->nullable();
            // json | csv
            $table->string('format', 4)->nullable();
            $table->unsignedInteger('rows')->default(0);
            $table->unsignedSmallInteger('status')->default(200);
            $table->string('ip', 45)->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('created_at')->nullable();

            $table->index(['data_api_key_id', 'created_at'], 'dar_key_created_idx');
            $table->index(['user_id', 'created_at'], 'dar_user_created_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('data_api_requests');
    }
}
