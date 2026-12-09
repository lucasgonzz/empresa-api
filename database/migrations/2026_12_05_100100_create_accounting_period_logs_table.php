<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad, cierre de ejercicio (mision contabilidad-libros-cierre, b2): historial de los cierres y
 * reaperturas de periodo.
 *
 * Cada vez que se mueve el cierre de fechas (`lock`, `unlock`) o se cierra o reabre un ejercicio (`close`,
 * `reopen`) se deja una fila con el cierre de fechas de antes y de despues, quien lo hizo y un detalle (el motivo
 * en una reapertura). b1 solo guardaba el ultimo valor, sin historia.
 *
 * Sin foreign keys (regla del proyecto): las columnas *_id son enteros sueltos.
 */
class CreateAccountingPeriodLogsTable extends Migration
{
    /**
     * Crea la tabla si no existe (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('accounting_period_logs')) {
            return;
        }

        Schema::create('accounting_period_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('fiscal_year_id')->nullable();
            // lock | unlock | close | reopen
            $table->string('action', 20)->default('lock');
            $table->date('locked_until_before')->nullable();
            $table->date('locked_until_after')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('detail', 255)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'id'], 'apl_user_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('accounting_period_logs');
    }
}
