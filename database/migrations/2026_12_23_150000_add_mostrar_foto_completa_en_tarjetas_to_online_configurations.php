<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t234-m72 (ticket de soporte #234): opción por negocio de Configuración Online
 * «Mostrar la foto completa en las tarjetas» (plantilla ComercioCity de la tienda).
 *
 * Boolean NOT NULL con default 0 (apagada): las tarjetas siguen recortando la foto como hoy para todos
 * los negocios hasta que el dueño la prenda; las filas existentes quedan en 0. Sin foreign keys ni
 * índices. Con guarda `hasColumn` para poder correrse dos veces sin fallar. La tienda-api comparte la
 * base y la lee desde online_configuration, sin cambios propios.
 */
class AddMostrarFotoCompletaEnTarjetasToOnlineConfigurations extends Migration
{
    /**
     * Agrega la columna `mostrar_foto_completa_en_tarjetas` si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('online_configurations', 'mostrar_foto_completa_en_tarjetas')) {
            Schema::table('online_configurations', function (Blueprint $table) {
                $table->boolean('mostrar_foto_completa_en_tarjetas')->default(0);
            });
        }
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('online_configurations', 'mostrar_foto_completa_en_tarjetas')) {
            Schema::table('online_configurations', function (Blueprint $table) {
                $table->dropColumn('mostrar_foto_completa_en_tarjetas');
            });
        }
    }
}
