<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remitos y entregas (mision remitos-entregas, sub-bloque a3a).
 *
 * Crea `delivery_notes`: el remito como documento numerado. Una venta que se entrega por remitos
 * (`sales.uses_delivery_notes = 1`) puede tener varios (entrega parcial); una muestra es un remito
 * sin venta (`type = 'sample'`). Cada remito lleva su propia numeracion por dueño (`num`), el
 * deposito del que sale la mercaderia y si se imprime con o sin precios.
 *
 * Sin foreign keys (tienda-api comparte la base), indices de nombre corto y strings acotados.
 * Idempotente: si la tabla ya existe no hace nada.
 */
class CreateDeliveryNotesTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('delivery_notes')) {
            return;
        }

        Schema::create('delivery_notes', function (Blueprint $table) {
            $table->id();
            // Dueño del comercio (la serie `num` es por dueño).
            $table->integer('user_id')->nullable();
            // Numero correlativo del remito dentro del dueño (compartido entre entregas y muestras).
            $table->integer('num')->nullable();
            // 'delivery' = entrega de una venta; 'sample' = muestra sin valor comercial.
            $table->string('type', 20)->default('delivery');
            // Venta que se entrega (null en una muestra).
            $table->integer('sale_id')->nullable();
            // Cliente destinatario (en una muestra puede ser null si hay `recipient_name`).
            $table->integer('client_id')->nullable();
            // Destinatario de una muestra que no es cliente (por ejemplo una feria).
            $table->string('recipient_name', 120)->nullable();
            // Deposito del que sale la mercaderia.
            $table->integer('address_id')->nullable();
            // 1 = se imprime con precios; 0 = sin precios.
            $table->tinyInteger('with_prices')->default(1);
            // Quien emitio el remito (el usuario autenticado, empleado o dueño).
            $table->integer('employee_id')->nullable();
            $table->text('observations')->nullable();
            // Token que manda la SPA para que un doble clic no cree dos remitos.
            $table->string('client_token', 60)->nullable();
            // Marca de anulacion: el remito no se borra, queda anulado.
            $table->timestamp('annulled_at')->nullable();
            $table->integer('annulled_by')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'num'], 'dn_user_num_idx');
            $table->index('sale_id', 'dn_sale_idx');
            $table->index('client_id', 'dn_client_idx');
            $table->index(['user_id', 'client_token'], 'dn_user_tok_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('delivery_notes');
    }
}
