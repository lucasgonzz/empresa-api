<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad por partida doble (mision contabilidad-nucleo, b1): los renglones de cada asiento.
 *
 * Cada renglon lleva a una cuenta por el debe o por el haber. Guarda el `role` con que se genero
 * (para poder explicarlo) y, si la operacion fue en otra moneda, la moneda, la cotizacion y el
 * importe original. `cost_center_id` queda para el bloque d.
 *
 * Sin foreign keys (regla del proyecto).
 */
class CreateJournalEntryLinesTable extends Migration
{
    /**
     * Crea la tabla si no existe (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('journal_entry_lines')) {
            return;
        }

        Schema::create('journal_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->unsignedBigInteger('accounting_account_id')->nullable();
            $table->decimal('debit', 18, 2)->default(0);
            $table->decimal('credit', 18, 2)->default(0);
            // Rol con que se genero el renglon (null en los manuales).
            $table->string('role', 50)->nullable();
            $table->string('reference_type', 40)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            // Datos de la moneda original cuando no es pesos.
            $table->integer('currency_id')->nullable();
            $table->decimal('exchange_rate', 18, 6)->nullable();
            $table->decimal('currency_amount', 18, 2)->nullable();
            // Centro de costo (bloque d): siempre null en b1.
            $table->unsignedBigInteger('cost_center_id')->nullable();
            $table->string('detail', 255)->nullable();
            $table->timestamps();

            $table->index('journal_entry_id', 'jel_entry_idx');
            $table->index(['accounting_account_id', 'journal_entry_id'], 'jel_account_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('journal_entry_lines');
    }
}
