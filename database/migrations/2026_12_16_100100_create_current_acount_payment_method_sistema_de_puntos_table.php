<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Medios de pago elegidos por un programa de puntos (misión masquito-puntos-por-metodo-de-pago).
 *
 * Pivot entre `sistemas_de_puntos` y `current_acount_payment_methods`. Con el filtro por medio de
 * pago prendido, sólo suman los medios que figuran acá. Cada fila puede traer una tasa propia
 * (`puntos_por_tramo`, en puntos por tramo ABSOLUTOS: no es un multiplicador) o null, que significa
 * "la tasa del programa".
 *
 * Sin foreign keys (regla del repo): los dos ids son bigint unsigned porque ambas fuentes lo son.
 */
class CreateCurrentAcountPaymentMethodSistemaDePuntosTable extends Migration
{
    /**
     * Crea la tabla, con guard hasTable para que sea segura de re-ejecutar.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('current_acount_payment_method_sistema_de_puntos')) {
            return;
        }

        Schema::create('current_acount_payment_method_sistema_de_puntos', function (Blueprint $table) {

            /* Clave primaria autoincremental */
            $table->id();

            /* `sistemas_de_puntos.id` es bigint unsigned */
            $table->unsignedBigInteger('sistema_de_puntos_id');

            /* `current_acount_payment_methods.id` es bigint unsigned */
            $table->unsignedBigInteger('current_acount_payment_method_id');

            /* Tasa propia del medio en puntos por tramo; null = la tasa del programa. */
            $table->decimal('puntos_por_tramo', 20, 2)->nullable();

            $table->timestamps();

            /* Un medio no puede estar dos veces en el mismo programa. */
            $table->unique(['sistema_de_puntos_id', 'current_acount_payment_method_id'], 'cap_sdp_unique');

            /* La pregunta al revés: "¿qué programas eligieron este medio?". */
            $table->index(['current_acount_payment_method_id'], 'cap_sdp_method_idx');
        });
    }

    /**
     * Elimina la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('current_acount_payment_method_sistema_de_puntos');
    }
}
