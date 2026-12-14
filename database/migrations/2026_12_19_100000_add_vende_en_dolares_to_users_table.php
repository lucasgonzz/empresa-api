<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migración: la configuración «Vendo en dólares» del negocio (misión venta-en-dolares, 14/12/2026).
 *
 * Hasta esta misión «vender en dólares» era la EXTENSIÓN `ventas_en_dolares`, que además elegía el
 * motor de precios por moneda. Ahora es una preferencia del comercio, en el usuario dueño, que el
 * dueño prende y apaga desde Configuración → General:
 *
 *   NULL  -> todavía no migrado: se lee como la extensión de siempre (cuenta que tiene la fila de
 *            `extencion_empresa_user` = prendido; cuenta que no la tiene = apagado).
 *   1     -> el negocio vende en dólares.
 *   0     -> el negocio vende sólo en pesos.
 *
 * 🔴 NULLABLE y default NULL, NO 0, a propósito (mismo molde que `tickets_de_balanza`). El comando
 * `ventas-en-dolares:migrar` necesita distinguir «todavía no se migró» (lo pasa a 0/1 según lo que
 * el negocio ya hace en dólares) de «el dueño ya eligió» (no lo toca). Con default 0 esa diferencia
 * se pierde y una API nueva, sin el comando corrido, apagaría de golpe a los clientes que hoy venden
 * en dólares. Los negocios nuevos escriben 0 explícito al darse de alta.
 *
 * La base es compartida con `tienda`: `tienda-api` no lee esta columna y sigue andando sin ella. Es
 * aditiva; nada se renombra ni se saca.
 *
 * Guarda `hasColumn`: hay ~40 bases de clientes en estados de esquema distintos y una que ya tenga
 * la columna (parche a mano) no puede tumbar la migración.
 */
class AddVendeEnDolaresToUsersTable extends Migration
{
    /**
     * Agrega la columna si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasColumn('users', 'vende_en_dolares')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            // NULL = todavía no migrado (se lee como la extensión), 0 = sólo pesos, 1 = vende en dólares.
            $table->tinyInteger('vende_en_dolares')->nullable()->default(null);
        });
    }

    /**
     * Saca la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (!Schema::hasColumn('users', 'vende_en_dolares')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('vende_en_dolares');
        });
    }
}
