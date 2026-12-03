<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t201-m55 (ticket de soporte #201): opción por negocio de Configuración Online
 * «Pedir que el cliente confirme la contraseña al registrarse».
 *
 * Boolean NOT NULL con default 0 (apagada): el registro de la tienda queda como hoy para todos los
 * negocios hasta que el dueño la prenda. Sin foreign keys ni índices. Con guarda `hasColumn` para
 * poder correrse dos veces sin fallar.
 */
class AddConfirmarPasswordAlRegistrarseToOnlineConfigurations extends Migration
{
    /**
     * Agrega la columna `confirmar_password_al_registrarse` si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('online_configurations', 'confirmar_password_al_registrarse')) {
            Schema::table('online_configurations', function (Blueprint $table) {
                $table->boolean('confirmar_password_al_registrarse')->default(0);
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
        if (Schema::hasColumn('online_configurations', 'confirmar_password_al_registrarse')) {
            Schema::table('online_configurations', function (Blueprint $table) {
                $table->dropColumn('confirmar_password_al_registrarse');
            });
        }
    }
}
