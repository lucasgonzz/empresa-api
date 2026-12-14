<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión meta-campanas-agente (14/12/2026), etapa E2: la configuración por comercio del píxel de Meta y de la API
 * de conversiones de la tienda. empresa es dueña del esquema; tienda-api (misma base y misma APP_KEY) lo lee.
 *
 * Contrato (los nombres y tipos son EXACTOS, la tienda ya los consume), SÓLO lo público:
 *   - `meta_pixel_id`              VARCHAR(30) NULL — el id del píxel del dueño.
 *   - `meta_eventos_activos`       TINYINT(1) NOT NULL DEFAULT 0 — apagado hasta que el dueño lo prenda.
 *
 * 🔴 Enmienda 17: el token de la API de conversiones y el código de pruebas NO se guardan acá: la tienda ya publicada
 * serializa esta tabla entera salvo su `$hidden` y los mostraría. Viven en `meta_conversiones_credenciales`.
 *
 * Aditiva, con default y con guarda `hasColumn` por columna (se puede correr dos veces), sin claves foráneas ni
 * índices: ninguna instalación existente cambia de comportamiento (queda apagada).
 */
class AddMetaPixelToOnlineConfigurationsTable extends Migration
{
    /**
     * Agrega las dos columnas que todavía no existan.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('online_configurations', 'meta_pixel_id')) {
            Schema::table('online_configurations', function (Blueprint $table) {
                $table->string('meta_pixel_id', 30)->nullable();
            });
        }

        if (!Schema::hasColumn('online_configurations', 'meta_eventos_activos')) {
            Schema::table('online_configurations', function (Blueprint $table) {
                $table->boolean('meta_eventos_activos')->default(0);
            });
        }
    }

    /**
     * Quita las columnas que existan.
     *
     * @return void
     */
    public function down()
    {
        foreach (['meta_pixel_id', 'meta_eventos_activos'] as $columna) {
            if (Schema::hasColumn('online_configurations', $columna)) {
                Schema::table('online_configurations', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
