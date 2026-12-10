<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Terceros de facturación de un cliente (misión facturar-a-terceros, pedido de Servian).
 *
 * Cuando una venta de un cliente se factura a nombre de otra persona o empresa (un «tercero»), sus datos
 * fiscales quedan guardados en el cliente para elegirlos de una lista la próxima vez. El tercero NO es un
 * cliente: no tiene deuda ni cuenta corriente, sólo define el receptor fiscal de la factura.
 *
 * - `user_id`: dueño del comercio (aísla por comercio, aunque lo cargue un empleado).
 * - `client_id`: cliente al que pertenece el tercero.
 * - `doc_type`: tipo de documento de ARCA (80 CUIT, 86 CUIL, 96 DNI).
 * - `doc_number`: número de documento, sólo dígitos.
 * - `name`: razón social o nombre.
 * - `iva_condition_id`: condición frente al IVA del tercero.
 * - `last_used_at`: última vez que se facturó a este tercero (ordena la lista).
 * - `created_by_user_id`: usuario de la sesión que lo cargó (dueño o empleado).
 * - Sin foreign keys y sin unique: el duplicado por cliente y documento se controla en el helper (entre los no
 *   borrados); acá sólo hay índices comunes de nombre corto.
 * - Con guard por tabla para que sea segura de re-ejecutar.
 */
class CreateBillingThirdPartiesTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('billing_third_parties')) {
            return;
        }

        Schema::create('billing_third_parties', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->nullable()->index('btp_user_idx');
            $table->unsignedBigInteger('client_id')->nullable();
            $table->unsignedSmallInteger('doc_type')->default(80);
            $table->string('doc_number', 20)->nullable();
            $table->string('name', 255)->nullable();
            $table->unsignedBigInteger('iva_condition_id')->nullable();
            $table->string('address', 255)->nullable();
            $table->string('email', 120)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['client_id', 'doc_number'], 'btp_client_doc_idx');
        });
    }

    /**
     * Elimina la tabla si existe.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('billing_third_parties');
    }
}
