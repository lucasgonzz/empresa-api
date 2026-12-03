<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2): las claves de acceso de solo lectura.
 *
 * La clave es del COMERCIO (`user_id` = el dueño), no de la persona que la creo (`created_by_user_id` es solo
 * auditoria): si se borra al empleado que la creo, la clave sigue andando. En la base NUNCA queda la clave en
 * claro: solo su sha256 (`token_hash`, unico) y los primeros caracteres (`token_prefix`) para mostrarla en el
 * listado. `scopes` es la lista explicita de datasets que la clave puede leer (JSON). `revoked_at` revoca sin
 * borrar la fila (auditoria).
 *
 * Sin foreign keys (regla del proyecto): las columnas *_id son enteros sueltos. Indices de nombre corto.
 * Idempotente: si la tabla ya existe (un intento anterior que quedo a medias) no la vuelve a crear.
 */
class CreateDataApiKeysTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('data_api_keys')) {
            return;
        }

        Schema::create('data_api_keys', function (Blueprint $table) {
            $table->id();
            // Dueño del comercio al que pertenece la clave.
            $table->unsignedBigInteger('user_id')->nullable();
            // Persona que la creo (auditoria).
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->string('name', 60)->nullable();
            // sha256 en hexa de la clave en claro.
            $table->char('token_hash', 64)->nullable();
            // Primeros 10 caracteres de la clave, para reconocerla en el listado.
            $table->string('token_prefix', 12)->nullable();
            // Lista JSON de slugs de datasets que la clave puede leer.
            $table->text('scopes')->nullable();
            $table->timestamp('last_used_at')->nullable();
            // Cabe una IPv6.
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique('token_hash', 'dak_hash_uq');
            $table->index('user_id', 'dak_user_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('data_api_keys');
    }
}
