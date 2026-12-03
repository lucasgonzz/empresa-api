<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad por partida doble (mision contabilidad-nucleo, b1): "a que cuenta va cada operacion".
 *
 * Cada fila dice que un ROL de operacion (`sales`, `receivables`, `cash`...) se asienta en una
 * cuenta del plan. Un rol puede tener una referencia (`reference_type` + `reference_id`): por
 * ejemplo el rol `cash` de la caja 7 apunta a la subcuenta "Banco Nacion". Cambiar la cuenta de un
 * rol afecta solo a los asientos que se generen despues.
 *
 * Sin foreign keys (regla del proyecto).
 */
class CreateAccountingAccountRolesTable extends Migration
{
    /**
     * Crea la tabla si no existe (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('accounting_account_roles')) {
            return;
        }

        Schema::create('accounting_account_roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            // Unidad de negocio (bloque c): siempre null en b1.
            $table->unsignedBigInteger('business_unit_id')->nullable();
            $table->string('role', 50)->default('');
            // Tipo de referencia ('caja', 'expense_concept') o null para el rol general.
            $table->string('reference_type', 40)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->unsignedBigInteger('accounting_account_id')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'role'], 'acr_user_role_idx');
            $table->index(['reference_type', 'reference_id'], 'acr_ref_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('accounting_account_roles');
    }
}
