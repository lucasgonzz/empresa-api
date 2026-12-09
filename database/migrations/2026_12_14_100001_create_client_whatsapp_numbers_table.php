<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Números extra de WhatsApp de un cliente (misión whatsapp-numeros-del-cliente, pedido de Servian).
 *
 * Cada vez que el usuario manda un comprobante por WhatsApp a un número distinto del principal, el número
 * se guarda acá (normalizado, sin repetir) para ofrecerlo de nuevo en la lista del botón. No se toca
 * `clients.phone`.
 *
 * - `user_id`: dueño del comercio (aísla por comercio, aunque lo agregue un empleado).
 * - `client_id`: cliente al que pertenece el número.
 * - `phone`: número normalizado (sólo dígitos, string de 30).
 * - `last_used_at`: último envío a ese número (ordena la lista).
 * - `created_by_user_id`: usuario de la sesión que lo agregó (dueño o empleado).
 * - Sin foreign keys. El único (`client_id`, `phone`) es corto (un entero y un string de 30) y es la
 *   garantía de que dos Enter seguidos no dupliquen el número.
 * - Con guard por tabla para que sea segura de re-ejecutar.
 */
class CreateClientWhatsappNumbersTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('client_whatsapp_numbers')) {
            return;
        }

        Schema::create('client_whatsapp_numbers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->nullable()->index('cwn_user_idx');
            $table->unsignedBigInteger('client_id');
            $table->string('phone', 30);
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['client_id', 'phone'], 'cwn_client_phone_unq');
        });
    }

    /**
     * Elimina la tabla si existe.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('client_whatsapp_numbers');
    }
}
