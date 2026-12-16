<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Regla de puntos aplicada a cada venta (misión masquito-puntos-por-metodo-de-pago).
 *
 * Una fila por venta (unique `sale_id`), creada sólo para las ventas que nacen con el filtro por
 * medio de pago activo. Congela con qué reglas se vendió: el tramo (`puntos_cada`), la tasa general
 * (`puntos_por_tramo`), los medios elegidos con su tasa efectiva ya resuelta (`medios`) y el
 * reparto de lo cobrado al emitir (`porciones`). Así un cambio de tasa en el programa rige sólo
 * hacia adelante y reconciliar una venta sin cambios no reescribe nada.
 *
 * `cobro_current_acount_id` apunta al pago de cuenta corriente que registró el "cobro al vender"
 * (null si la venta no tuvo). Sin foreign keys: se valida por código que el pago siga existiendo.
 */
class CreatePuntosReglasDeVentaTable extends Migration
{
    /**
     * Crea la tabla, con guard hasTable para que sea segura de re-ejecutar.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('puntos_reglas_de_venta')) {
            return;
        }

        Schema::create('puntos_reglas_de_venta', function (Blueprint $table) {

            /* Clave primaria autoincremental */
            $table->id();

            /* El comercio dueño; `users.id` es int unsigned. */
            $table->unsignedInteger('user_id');

            /* `sales.id` es bigint unsigned. Unique: una regla por venta. */
            $table->unsignedBigInteger('sale_id');

            /* El programa con el que se capturó la regla. */
            $table->unsignedBigInteger('sistema_de_puntos_id');

            /* Tramo y tasa general congelados al capturar. */
            $table->decimal('puntos_cada', 20, 2)->default(1000.00);
            $table->decimal('puntos_por_tramo', 20, 2)->default(1.00);

            /* [{current_acount_payment_method_id, puntos_por_tramo}] con la tasa efectiva. */
            $table->text('medios')->nullable();

            /* [{current_acount_payment_method_id, importe, origen}] de lo cobrado al emitir. */
            $table->text('porciones')->nullable();

            /* Pago de cuenta corriente del cobro al vender (null = sin cobro al vender). */
            $table->unsignedBigInteger('cobro_current_acount_id')->nullable();

            $table->timestamps();

            $table->unique('sale_id', 'prv_sale_unique');
            $table->index(['user_id'], 'prv_user_idx');
            $table->index(['cobro_current_acount_id'], 'prv_cobro_idx');
        });
    }

    /**
     * Elimina la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('puntos_reglas_de_venta');
    }
}
