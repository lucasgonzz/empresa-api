<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Filtro por medio de pago del programa de puntos (misión masquito-puntos-por-metodo-de-pago).
 *
 * Agrega dos columnas a `sistemas_de_puntos`:
 *
 *   - `filtrar_por_medio_de_pago`: interruptor del filtro. APAGADO (0) por defecto, así que todos
 *     los programas que ya existen siguen acumulando exactamente igual que hoy.
 *   - `filtro_medio_de_pago_desde`: fecha en que el filtro se prendió por última vez. Se escribe
 *     now() cada vez que el filtro pasa de 0 a 1 y NO se borra al apagarlo: no-null significa
 *     "este programa usó el filtro alguna vez" y es el gate barato de toda lectura de reglas por
 *     venta (con null no se consulta ninguna tabla nueva). Además marca desde cuándo las ventas
 *     nacen con una regla aplicada.
 *
 * Sin foreign keys, con default y segura de re-ejecutar (guard hasColumn).
 */
class AddFiltroMedioDePagoToSistemasDePuntosTable extends Migration
{
    /**
     * Agrega las dos columnas si no están.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasTable('sistemas_de_puntos')) {
            return;
        }

        Schema::table('sistemas_de_puntos', function (Blueprint $table) {

            /* Interruptor del filtro: apagado por defecto en programas nuevos y existentes. */
            if (!Schema::hasColumn('sistemas_de_puntos', 'filtrar_por_medio_de_pago')) {
                $table->boolean('filtrar_por_medio_de_pago')->default(0);
            }

            /* Última vez que el filtro se prendió; null = nunca se usó. */
            if (!Schema::hasColumn('sistemas_de_puntos', 'filtro_medio_de_pago_desde')) {
                $table->timestamp('filtro_medio_de_pago_desde')->nullable();
            }
        });
    }

    /**
     * Quita las dos columnas.
     *
     * @return void
     */
    public function down()
    {
        if (!Schema::hasTable('sistemas_de_puntos')) {
            return;
        }

        Schema::table('sistemas_de_puntos', function (Blueprint $table) {

            if (Schema::hasColumn('sistemas_de_puntos', 'filtro_medio_de_pago_desde')) {
                $table->dropColumn('filtro_medio_de_pago_desde');
            }

            if (Schema::hasColumn('sistemas_de_puntos', 'filtrar_por_medio_de_pago')) {
                $table->dropColumn('filtrar_por_medio_de_pago');
            }
        });
    }
}
