<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajustes de la INSTANCIA que empuja el admin junto con el plan de IA (misión serper-cobro-por-negocio,
 * 9/12/2026): el precio por consulta de Serper (`serper_usd_por_consulta`) y la clave de Serper de ComercioCity
 * que respalda a los negocios sin clave propia (`serper_api_key_comerciocity`).
 *
 * 🔴 POR QUÉ UNA TABLA APARTE Y NO UNA COLUMNA DEL DUEÑO: la tienda online comparte la base de este sistema y
 * serializa a su dueño en algunas respuestas; una columna secreta nueva en la tabla del dueño llegaría a la
 * vidriera sin que el test de secretos de la tienda lo note (sólo detecta nombres con "key" o "token" al final
 * o al principio). Esta tabla no tiene modelo Eloquent (se lee y se escribe con DB::table), no tiene columna
 * `user_id` (el asistente no la ve), no genera filas de auditoría y la tienda no la modela.
 *
 * - `key`: string(80) con índice normal de nombre corto (no es unique: el helper hace el upsert).
 * - `value`: texto nullable.
 * - Sin foreign keys. Con guard por tabla para que sea segura de re-ejecutar.
 */
class CreateAdminSyncSettingsTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('admin_sync_settings')) {
            return;
        }

        Schema::create('admin_sync_settings', function (Blueprint $table) {
            $table->bigIncrements('id');
            /* Nombre del ajuste (por ejemplo `serper_usd_por_consulta`). */
            $table->string('key', 80)->index('ass_key_idx');
            /* Valor tal cual lo mandó el admin, como texto. */
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Elimina la tabla si existe.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('admin_sync_settings');
    }
}
