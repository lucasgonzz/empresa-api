<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad por partida doble (mision contabilidad-nucleo, b1): la configuracion de cada dueño.
 *
 * Una fila por dueño que activo la contabilidad. Guarda la fecha de arranque, las MARCAS DE AGUA
 * (maximo id de cada tipo de documento al activar: lo anterior no se re-asienta), el cierre de
 * periodo (`locked_until`), el ultimo numero de asiento y la ultima conciliacion. Su fila se bloquea
 * (`lockForUpdate`) para serializar la numeracion y el procesamiento de asientos.
 *
 * Sin foreign keys (regla del proyecto).
 */
class CreateAccountingSettingsTable extends Migration
{
    /**
     * Crea la tabla si no existe (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('accounting_settings')) {
            return;
        }

        Schema::create('accounting_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            // Unidad de negocio (bloque c): siempre null en b1.
            $table->unsignedBigInteger('business_unit_id')->nullable();
            $table->date('start_date')->nullable();
            $table->dateTime('activated_at')->nullable();
            // Maximo id por tipo de documento al activar: {"sales": 120, "expenses": 33, ...}
            $table->text('watermarks')->nullable();
            // Los periodos hasta esta fecha (inclusive) estan cerrados.
            $table->date('locked_until')->nullable();
            $table->unsignedBigInteger('locked_by_employee_id')->nullable();
            $table->integer('last_entry_num')->default(0);
            $table->dateTime('last_reconciled_at')->nullable();
            $table->timestamps();

            $table->index('user_id', 'aset_user_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('accounting_settings');
    }
}
