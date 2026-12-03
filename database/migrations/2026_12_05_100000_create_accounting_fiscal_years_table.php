<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad, cierre de ejercicio (mision contabilidad-libros-cierre, b2): los ejercicios contables.
 *
 * Un ejercicio es un rango de fechas (normalmente un año) con su estado (`open` | `closed`). Al cerrarlo se
 * guarda el resultado que se refundio (`result_amount`), quien y cuando lo cerro y el cierre de fechas que
 * habia antes (`previous_locked_until`) para devolverlo al reabrirlo. `journal_entries.fiscal_year_id` (que
 * b1 dejo sin uso) apunta a esta tabla en los asientos del cierre.
 *
 * Sin foreign keys (regla del proyecto): las columnas *_id son enteros sueltos.
 */
class CreateAccountingFiscalYearsTable extends Migration
{
    /**
     * Crea la tabla si no existe (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('accounting_fiscal_years')) {
            return;
        }

        Schema::create('accounting_fiscal_years', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            // Unidad de negocio (bloque c): siempre null en b2.
            $table->unsignedBigInteger('business_unit_id')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            // open | closed
            $table->string('status', 15)->default('open');
            $table->dateTime('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by_employee_id')->nullable();
            // Cierre de fechas que habia antes de cerrar el ejercicio (se restaura al reabrirlo).
            $table->date('previous_locked_until')->nullable();
            // Resultado refundido al cerrar (ganancia positiva, perdida negativa).
            $table->decimal('result_amount', 18, 2)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'start_date'], 'afy_user_start_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('accounting_fiscal_years');
    }
}
