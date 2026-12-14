<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión meta-campanas-agente (14/12/2026), etapa E2, enmienda 17: los secretos de la API de conversiones de Meta en una
 * tabla propia.
 *
 * Motivo: la tienda publicada serializa `online_configurations` entera menos su `$hidden`, que no conoce columnas nuevas:
 * con el token ahí, empresa migrada y tienda vieja lo mostrarían en un endpoint público. La tienda vieja nunca lee esta tabla.
 *
 * Una fila por configuración online (se guarda con updateOrCreate por `online_configuration_id`):
 *   - `capi_token`        TEXT NULL — token de la API de conversiones, cifrado (`Crypt::encryptString`, cast `encrypted`).
 *   - `test_event_code`   VARCHAR(30) NULL — código de «eventos de prueba» de Meta.
 *
 * Sin claves foráneas, índices de nombre corto, con guarda por tabla (se puede correr dos veces).
 */
class CreateMetaConversionesCredencialesTable extends Migration
{
    /**
     * Crea la tabla si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('meta_conversiones_credenciales')) {
            return;
        }

        Schema::create('meta_conversiones_credenciales', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('online_configuration_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->text('capi_token')->nullable();
            $table->string('test_event_code', 30)->nullable();
            $table->timestamps();

            $table->index('online_configuration_id', 'mcc_oc_idx');
            $table->index('user_id', 'mcc_user_idx');
        });
    }

    /**
     * Borra la tabla si existe.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('meta_conversiones_credenciales');
    }
}
