<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddAgenteInformesPorWhatsappToUsersTable extends Migration
{
    /**
     * Misión asistente-diario-20261220 (Y3): la preferencia del dueño de recibir (o no) por WhatsApp los informes
     * diarios del mostrador (rendimiento, caja, tienda…).
     *
     *  - `agente_informes_por_whatsapp`: boolean, default 1 (true) = el comportamiento de siempre para todos.
     *  - `agente_informes_desde`: desde cuándo vale (se sella al volver a prender, para que no salgan de golpe los
     *    informes atrasados de los últimos días). Nullable.
     *
     * Sin foreign keys ni índices. Con guarda hasColumn. La tienda comparte esta tabla: son columnas nuevas con
     * default, no cambian ninguna consulta de tienda-api.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('users', 'agente_informes_por_whatsapp')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('agente_informes_por_whatsapp')->default(true);
            });
        }

        if (!Schema::hasColumn('users', 'agente_informes_desde')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('agente_informes_desde')->nullable();
            });
        }
    }

    /**
     * Quita las columnas.
     *
     * @return void
     */
    public function down()
    {
        foreach (['agente_informes_por_whatsapp', 'agente_informes_desde'] as $columna) {
            if (Schema::hasColumn('users', $columna)) {
                Schema::table('users', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
