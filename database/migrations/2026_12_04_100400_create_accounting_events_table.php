<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad por partida doble (mision contabilidad-nucleo, b1): la bandeja de eventos.
 *
 * Los observers de ventas, compras, cobros, gastos y caja NO arman asientos: solo dejan aca UNA fila
 * ("este documento cambio") dentro de la misma transaccion del negocio (outbox transaccional). Un
 * comando aparte las procesa. `pending_key` ("<tipo>:<id>") es unico mientras la fila esta
 * pendiente, asi varios cambios del mismo documento se colapsan en un solo evento; al procesarla
 * vuelve a null y un cambio nuevo puede entrar de nuevo.
 *
 * Sin foreign keys (regla del proyecto).
 */
class CreateAccountingEventsTable extends Migration
{
    /**
     * Crea la tabla si no existe (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('accounting_events')) {
            return;
        }

        Schema::create('accounting_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            // Nombre de la tabla del documento (sales, expenses...).
            $table->string('source_type', 40)->default('');
            $table->unsignedBigInteger('source_id')->default(0);
            // created | updated | deleted | restored | reconcile
            $table->string('reason', 20)->default('updated');
            // "<tipo>:<id>" mientras esta pendiente; null al procesarse.
            $table->string('pending_key', 80)->nullable();
            $table->dateTime('processed_at')->nullable();
            $table->integer('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique('pending_key', 'aev_pending_uq');
            $table->index(['processed_at', 'id'], 'aev_pend_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('accounting_events');
    }
}
