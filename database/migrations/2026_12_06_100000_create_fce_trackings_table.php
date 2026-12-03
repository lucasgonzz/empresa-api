<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme).
 *
 * Crea `fce_trackings`: una fila por Factura de Crédito Electrónica autorizada (201/206/211) del dueño, con lo que
 * el usuario registra a mano (aceptada / rechazada / transmitida al agente de depósito colectivo / cobro manual) y
 * las fechas de vencimiento. El resto (aceptación tácita, cobro, anulación, alertas) se calcula al leer.
 *
 * Solo CREA una tabla: no altera ninguna existente. Sin foreign keys (tienda-api comparte la base), el único
 * unique es de UNA columna int e índices de nombre corto. Idempotente.
 */
class CreateFceTrackingsTable extends Migration
{
    /**
     * Crea la tabla si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('fce_trackings')) {
            return;
        }

        Schema::create('fce_trackings', function (Blueprint $table) {
            $table->id();
            // Dueño del comercio.
            $table->integer('user_id')->nullable();
            // Comprobante FCE autorizado (afip_tickets.id): una sola fila por comprobante.
            $table->integer('afip_ticket_id');
            // Venta y cliente de la factura (para filtrar y enlazar sin joins).
            $table->integer('sale_id')->nullable();
            $table->integer('client_id')->nullable();
            // Estado registrado frente al comprador: 'pending' | 'accepted' | 'rejected' (la tácita se calcula).
            $table->string('acceptance_status', 20)->default('pending');
            $table->date('acceptance_status_date')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            // Transmitida a un agente de depósito colectivo (Caja de Valores u otro).
            $table->tinyInteger('transferred_to_agent')->default(0);
            $table->date('transferred_at')->nullable();
            $table->string('agent_name', 120)->nullable();
            // Vencimiento de pago (leído del pedido a ARCA, o estimado) y plazo de aceptación.
            $table->date('payment_due_date')->nullable();
            $table->tinyInteger('payment_due_date_estimated')->default(0);
            $table->date('acceptance_deadline')->nullable();
            // Cobro marcado a mano (solo para facturas sin cuenta corriente).
            $table->date('manual_collected_at')->nullable();
            $table->text('notes')->nullable();
            // 'local' = lo anotó el usuario; reservado 'arca' para la sincronización con WSFECRED.
            $table->string('origin', 10)->default('local');
            $table->integer('employee_id')->nullable();
            $table->timestamps();

            $table->unique('afip_ticket_id', 'fcet_ticket_uq');
            $table->index(['user_id', 'payment_due_date'], 'fcet_user_due_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('fce_trackings');
    }
}
