<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad por partida doble (mision contabilidad-nucleo, b1): el plan de cuentas.
 *
 * Una cuenta pertenece a un dueño (`user_id`), tiene un codigo jerarquico ("1.1.01.01"), un tipo
 * (`asset|liability|equity|income|expense`) y puede colgar de otra (`parent_id`). Las cuentas padre
 * no son imputables (`is_postable` = 0): solo agrupan. `is_system` marca las que algun rol de
 * operacion necesita y por eso no se borran. `business_unit_id` queda preparada para las unidades
 * de negocio (bloque c) y en b1 siempre es null.
 *
 * Sin foreign keys (regla del proyecto): las columnas *_id son enteros sueltos.
 */
class CreateAccountingAccountsTable extends Migration
{
    /**
     * Crea la tabla si no existe (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('accounting_accounts')) {
            return;
        }

        Schema::create('accounting_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            // Unidad de negocio (bloque c): siempre null en b1.
            $table->unsignedBigInteger('business_unit_id')->nullable();
            // Codigo jerarquico, por ejemplo "1.1.01.01".
            $table->string('code', 30)->default('');
            $table->string('name', 120)->default('');
            // asset | liability | equity | income | expense
            $table->string('type', 20)->default('asset');
            $table->unsignedBigInteger('parent_id')->nullable();
            // 0 = cuenta padre (solo agrupa), 1 = recibe movimientos.
            $table->tinyInteger('is_postable')->default(1);
            $table->tinyInteger('is_active')->default(1);
            // 1 = algun rol de operacion la necesita: no se borra.
            $table->tinyInteger('is_system')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'code'], 'acc_user_code_idx');
            $table->index('parent_id', 'acc_parent_idx');
            $table->index('business_unit_id', 'acc_bu_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('accounting_accounts');
    }
}
